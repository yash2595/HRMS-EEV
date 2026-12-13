<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\EmployeeEducationRecord;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class EmployeeEducationRecordService
{
    public function create(Employee $employee, array $attributes): EmployeeEducationRecord
    {
        return DB::transaction(function () use ($employee, $attributes): EmployeeEducationRecord {
            $lockedEmployee = Employee::query()
                ->whereKey($employee->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $record = $lockedEmployee->educationRecords()->make($attributes);
            $record->verification_status = 'pending';
            $record->save();

            return $record;
        }, 3);
    }

    public function update(
        Employee $employee,
        EmployeeEducationRecord $record,
        array $attributes,
    ): EmployeeEducationRecord {
        return DB::transaction(function () use ($employee, $record, $attributes): EmployeeEducationRecord {
            $lockedEmployee = Employee::query()
                ->whereKey($employee->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $lockedRecord = $lockedEmployee->educationRecords()
                ->whereKey($record->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($lockedRecord->verification_status, ['pending', 'rejected'], true)) {
                throw new ConflictHttpException('This education record is no longer editable.');
            }

            $lockedRecord->fill($attributes);
            if ($lockedRecord->isDirty()) {
                foreach (['certificate_document_id', 'marksheet_document_id'] as $field) {
                    if ($lockedRecord->getAttribute($field) !== null) {
                        $lockedRecord->setAttribute($field, null);
                    }
                }
            }
            if ($lockedRecord->isDirty(['score_type', 'score_value']) && $lockedRecord->getAttribute('score_max') !== null) {
                $lockedRecord->setAttribute('score_max', null);
            }

            if ($lockedRecord->verification_status === 'rejected') {
                $lockedRecord->verification_status = 'pending';
            }

            $lockedRecord->save();

            return $lockedRecord;
        }, 3);
    }

    public function delete(Employee $employee, EmployeeEducationRecord $record): void
    {
        DB::transaction(function () use ($employee, $record): void {
            $lockedEmployee = Employee::query()
                ->whereKey($employee->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $lockedRecord = $lockedEmployee->educationRecords()
                ->whereKey($record->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedRecord->verification_status !== 'pending' || $lockedRecord->certificate_document_id !== null || $lockedRecord->getAttribute('marksheet_document_id') !== null) {
                throw new ConflictHttpException('Only pending education records without document links can be deleted.');
            }

            $lockedRecord->delete();
        }, 3);
    }
}
