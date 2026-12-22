<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\EmployeeInvitation;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class EmployeeImportService
{
    public function __construct(
        private readonly EmployeeImportFileParser $parser,
        private readonly EmployeeProvisioningService $provisioning,
        private readonly EmployeeInvitationDelivery $invitationDelivery,
        private readonly EmployeeScopedAuthorization $scope,
        private readonly OrganizationAudit $audit,
    ) {}

    public function preview(User $actor, UploadedFile $file): array
    {
        $this->authorize($actor);
        $rows = $this->parser->parseUpload($file);
        $seenEmails = [];
        $seenEasyTimeProIds = [];
        $classified = [];
        foreach ($rows as $row) {
            $errors = [];
            try {
                $data = $this->provisioning->validateProvisioningInput($row['data']);
                $this->provisioning->assertReferencesAreCurrent($data);
                $email = mb_strtolower(trim($data['official_email']));
                if (isset($seenEmails[$email]) || User::withTrashed()->where('email', $email)->exists()) {
                    throw ValidationException::withMessages(['official_email' => 'duplicate_employee_identity']);
                }
                $seenEmails[$email] = true;
                $easyTimeProId = \App\Support\EasyTimeProId::identityKey((string) $data['easy_timepro_id']);
                if (isset($seenEasyTimeProIds[$easyTimeProId])) {
                    throw ValidationException::withMessages(['easy_timepro_id' => 'duplicate_employee_identity']);
                }
                $seenEasyTimeProIds[$easyTimeProId] = true;
            } catch (ValidationException $exception) {
                $errors = array_fill_keys(array_keys($exception->errors()), ['invalid_or_duplicate_value']);
            }
            $classified[] = [...$row, 'errors' => $errors];
        }

        $extension = strtolower($file->getClientOriginalExtension());
        $key = 'employee-imports/'.Str::uuid().'.'.$extension;
        $disk = Storage::disk('private');
        try {
            if ($disk->putFileAs(dirname($key), $file, basename($key), ['visibility' => 'private']) !== $key) {
                throw new \RuntimeException('The private import file could not be saved.');
            }
            $sha256 = hash_file('sha256', $disk->path($key));
            if (! is_string($sha256)) {
                throw new \RuntimeException('The private import file could not be verified.');
            }
            $batchId = DB::transaction(function () use ($actor, $classified, $key, $sha256, $extension): int {
                $id = DB::table('employee_import_batches')->insertGetId([
                    'issued_by_user_id' => $actor->id, 'storage_disk' => 'private', 'storage_key' => $key,
                    'original_filename' => 'employee-import.'.$extension, 'file_sha256' => $sha256,
                    'status' => 'queued', 'total_rows' => count($classified),
                    'rejected_rows' => count(array_filter($classified, static fn (array $row): bool => $row['errors'] !== [])),
                    'created_at' => now('UTC'), 'updated_at' => now('UTC'),
                ]);
                foreach ($classified as $row) {
                    DB::table('employee_import_rows')->insert([
                        'employee_import_batch_id' => $id, 'row_number' => $row['row_number'],
                        'source_row_sha256' => hash('sha256', json_encode($row['data'], JSON_THROW_ON_ERROR)),
                        'status' => $row['errors'] === [] ? 'pending' : 'rejected',
                        'validation_errors' => $row['errors'] === [] ? null : json_encode($row['errors'], JSON_THROW_ON_ERROR),
                        'created_at' => now('UTC'), 'updated_at' => now('UTC'),
                    ]);
                }
                $this->audit->record($actor, 'employee.import.previewed', 'employee_import_batch', $id, null, [
                    'total_rows' => count($classified),
                    'valid_rows' => count(array_filter($classified, static fn (array $row): bool => $row['errors'] === [])),
                    'rejected_rows' => count(array_filter($classified, static fn (array $row): bool => $row['errors'] !== [])),
                    'file_sha256' => $sha256,
                ]);

                return $id;
            }, 3);

            return $this->summary($batchId, $classified);
        } catch (\Throwable $exception) {
            try {
                $disk->delete($key);
            } catch (\Throwable) {
                report($exception);
            }
            throw $exception;
        }
    }

    public function confirm(User $actor, int $batchId): array
    {
        $this->authorize($actor);
        $this->invitationDelivery->assertAvailable();
        $batch = DB::table('employee_import_batches')->where('id', $batchId)
            ->where('issued_by_user_id', $actor->id)->first();
        abort_if($batch === null, 404);
        if (in_array($batch->status, ['completed', 'completed_with_errors'], true)) {
            return $this->result($batchId);
        }
        if (! in_array($batch->status, ['queued', 'processing'], true)) {
            throw new ConflictHttpException('This employee import cannot be confirmed.');
        }
        if ($batch->storage_disk !== 'private' || ! preg_match('#\Aemployee-imports/[a-f0-9-]{36}\.(csv|xlsx)\z#D', $batch->storage_key)) {
            throw new ConflictHttpException('The stored employee import needs administrative review.');
        }
        $disk = Storage::disk('private');
        if (! $disk->exists($batch->storage_key)) {
            throw new ConflictHttpException('The employee import file is no longer available.');
        }
        $path = $disk->path($batch->storage_key);
        $hash = hash_file('sha256', $path);
        if (! is_string($hash) || ! hash_equals($batch->file_sha256, $hash)) {
            throw new ConflictHttpException('The employee import file changed after its preview. Create a new preview.');
        }
        $rows = $this->parser->parsePath($path, pathinfo($batch->storage_key, PATHINFO_EXTENSION));
        $storedRows = DB::table('employee_import_rows')->where('employee_import_batch_id', $batchId)->orderBy('row_number')->get()->keyBy('row_number');
        if ($storedRows->count() !== count($rows)) {
            throw new ConflictHttpException('The employee import preview no longer matches its source file.');
        }
        foreach ($rows as $row) {
            $stored = $storedRows->get($row['row_number']);
            $sourceHash = hash('sha256', json_encode($row['data'], JSON_THROW_ON_ERROR));
            if ($stored === null || ! is_string($stored->source_row_sha256) || ! hash_equals($stored->source_row_sha256, $sourceHash)) {
                throw new ConflictHttpException('The employee import preview no longer matches its source file.');
            }
        }

        $lockName = 'eev_employee_import_'.$batchId;
        $lock = DB::selectOne('SELECT GET_LOCK(?, 10) AS acquired', [$lockName]);
        if ((int) ($lock->acquired ?? 0) !== 1) {
            throw new ConflictHttpException('This import is being confirmed by another authorized HR user. Retry shortly.');
        }
        try {
            $batch = DB::table('employee_import_batches')->where('id', $batchId)->first();
            if (in_array($batch->status, ['completed', 'completed_with_errors'], true)) {
                return $this->result($batchId);
            }
            DB::table('employee_import_batches')->where('id', $batchId)->update([
                'status' => 'processing', 'started_at_utc' => $batch->started_at_utc ?? now('UTC'), 'updated_at' => now('UTC'),
            ]);

            foreach ($rows as $row) {
                $stored = DB::table('employee_import_rows')->where('employee_import_batch_id', $batchId)
                    ->where('row_number', $row['row_number'])->first();
                if ($stored === null || $stored->status !== 'pending') {
                    continue;
                }
                try {
                    $this->provisioning->provision($actor, $row['data'], function (Employee $employee, User $provisionedUser, EmployeeInvitation $invitation) use ($batchId, $row): void {
                        DB::table('employee_import_rows')->where('employee_import_batch_id', $batchId)
                            ->where('row_number', $row['row_number'])->where('status', 'pending')->update([
                                'employee_id' => $employee->id, 'status' => 'created', 'validation_errors' => null,
                                'updated_at' => now('UTC'),
                            ]);
                    });
                } catch (ValidationException $exception) {
                    $errors = array_fill_keys(array_keys($exception->errors()), ['invalid_or_duplicate_value']);
                    DB::table('employee_import_rows')->where('employee_import_batch_id', $batchId)
                        ->where('row_number', $row['row_number'])->where('status', 'pending')->update([
                            'status' => 'rejected', 'validation_errors' => json_encode($errors, JSON_THROW_ON_ERROR),
                            'updated_at' => now('UTC'),
                        ]);
                } catch (\Throwable $exception) {
                    Log::error('Employee import row processing failed.', [
                        'batch_id' => $batchId, 'row_number' => $row['row_number'],
                        'exception_type' => $exception::class,
                    ]);
                    $errorCode = match (true) {
                        $exception instanceof AuthorizationException => 'authorization_denied',
                        $exception instanceof HttpResponseException => 'invitation_delivery_failed',
                        $exception instanceof QueryException => 'database_conflict',
                        $exception instanceof LogicException && str_contains($exception->getMessage(), 'structure lock') => 'structure_lock_changed',
                        $exception instanceof LogicException && str_contains($exception->getMessage(), 'Employee role') => 'employee_role_unavailable',
                        default => 'processing_failed',
                    };
                    DB::table('employee_import_rows')->where('employee_import_batch_id', $batchId)
                        ->where('row_number', $row['row_number'])->where('status', 'pending')->update([
                            'status' => 'rejected',
                            'validation_errors' => json_encode(['_row' => [$errorCode]], JSON_THROW_ON_ERROR),
                            'updated_at' => now('UTC'),
                        ]);
                }
            }
            $counts = DB::table('employee_import_rows')->where('employee_import_batch_id', $batchId)
                ->selectRaw("SUM(status = 'created') AS created_rows, SUM(status = 'rejected') AS rejected_rows, SUM(status = 'pending') AS pending_rows")
                ->first();
            if ((int) $counts->pending_rows > 0) {
                throw new ConflictHttpException('Some rows are still pending. Retry this import confirmation.');
            }
            $status = (int) $counts->rejected_rows > 0 ? 'completed_with_errors' : 'completed';
            DB::transaction(function () use ($actor, $batchId, $counts, $status): void {
                DB::table('employee_import_batches')->where('id', $batchId)->update([
                    'status' => $status, 'created_rows' => (int) $counts->created_rows,
                    'rejected_rows' => (int) $counts->rejected_rows,
                    'completed_at_utc' => now('UTC'), 'updated_at' => now('UTC'),
                ]);
                $this->audit->record($actor, 'employee.import.confirmed', 'employee_import_batch', $batchId, null, [
                    'status' => $status, 'created_rows' => (int) $counts->created_rows,
                    'rejected_rows' => (int) $counts->rejected_rows,
                ]);
            }, 3);

            return $this->result($batchId);
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
        }
    }

    public function show(User $actor, int $batchId): array
    {
        $this->authorize($actor);
        $batch = DB::table('employee_import_batches')->where('id', $batchId)
            ->where('issued_by_user_id', $actor->id)->first();
        abort_if($batch === null, 404);

        return $this->result($batchId);
    }

    private function result(int $batchId): array
    {
        $batch = DB::table('employee_import_batches')->where('id', $batchId)->first([
            'id', 'status', 'total_rows', 'created_rows', 'rejected_rows', 'failure_summary', 'created_at',
        ]);
        abort_if($batch === null, 404);
        $rows = DB::table('employee_import_rows')->where('employee_import_batch_id', $batchId)->orderBy('row_number')
            ->get(['row_number', 'employee_id', 'status', 'validation_errors'])
            ->map(fn (object $row): array => [
                'row_number' => (int) $row->row_number,
                'employee_id' => $row->employee_id === null ? null : (int) $row->employee_id,
                'status' => $row->status,
                'errors' => $row->validation_errors === null ? [] : json_decode($row->validation_errors, true),
            ])->all();

        return ['data' => (array) $batch, 'rows' => $rows];
    }

    private function summary(int $batchId, array $classified): array
    {
        return ['data' => ['id' => $batchId, 'status' => 'queued', 'total_rows' => count($classified),
            'valid_rows' => count(array_filter($classified, static fn (array $row): bool => $row['errors'] === [])),
            'rejected_rows' => count(array_filter($classified, static fn (array $row): bool => $row['errors'] !== []))],
            'rows' => array_map(static fn (array $row): array => [
                'row_number' => $row['row_number'], 'status' => $row['errors'] === [] ? 'pending' : 'rejected',
                'errors' => $row['errors'],
            ], $classified)];
    }

    private function authorize(User $actor): void
    {
        abort_unless($this->scope->hasPermission($actor, 'employees.import.confirm')
            && $this->scope->hasPermission($actor, 'employees.provision'), 403);
    }
}
