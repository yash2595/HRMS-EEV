<?php

namespace App\Services\Drive;

use App\Models\User;
use App\Services\Employees\AuditHashChain;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Admin-managed Master Drive settings (Yash spec 2026-12-16).
 *
 * Stored in system_settings under drive.* keys; .env values are the
 * fallback until an Admin saves settings in the UI. The OAuth refresh
 * token is stored encrypted (APP_KEY) and is never returned by any API.
 * Access to these settings is Admin-only (enforced by controllers).
 *
 * Changing the master email/folder only affects NEW saves. Existing
 * employee folders/files in the old master are never deleted, moved or
 * altered (append-only); see the migration note in the Admin UI.
 */
class DriveSettings
{
    private const PREFIX = 'drive.';

    public function enabled(): bool
    {
        $stored = $this->get('enabled');

        return $stored === null
            ? (bool) config('google-drive.enabled', false)
            : (bool) $stored;
    }

    public function masterAdminEmail(): ?string
    {
        $stored = $this->get('master_admin_email');
        $email = is_string($stored) && trim($stored) !== ''
            ? trim($stored) : trim((string) config('google-drive.master_admin_email', ''));

        return $email !== '' ? mb_strtolower($email) : null;
    }

    public function masterFolderId(): ?string
    {
        $stored = $this->get('master_folder_id');
        $id = is_string($stored) && trim($stored) !== ''
            ? trim($stored) : trim((string) config('google-drive.master_folder_id', ''));

        return $id !== '' ? $id : null;
    }

    public function masterFolderLink(): ?string
    {
        $stored = $this->get('master_folder_link');
        if (is_string($stored) && trim($stored) !== '') {
            return trim($stored);
        }
        $envLink = config('google-drive.master_folder_link');
        if (is_string($envLink) && trim($envLink) !== '') {
            return trim($envLink);
        }
        $id = $this->masterFolderId();

        return $id !== null ? 'https://drive.google.com/drive/folders/'.$id : null;
    }

    public function oauthConnectedEmail(): ?string
    {
        $stored = $this->get('oauth_connected_email');

        return is_string($stored) && trim($stored) !== '' ? trim($stored) : null;
    }

    public function oauthRefreshToken(): ?string
    {
        $stored = $this->get('oauth_refresh_token_encrypted');
        if (is_string($stored) && $stored !== '') {
            try {
                return Crypt::decryptString($stored);
            } catch (\Throwable) {
                Log::warning('drive_sync.oauth_token_decrypt_failed');

                return null;
            }
        }
        $env = config('google-drive.oauth_refresh_token');

        return is_string($env) && trim($env) !== '' ? trim($env) : null;
    }

    public function oauthClientConfigured(): bool
    {
        return trim((string) config('google-drive.oauth_client_id', '')) !== ''
            && trim((string) config('google-drive.oauth_client_secret', '')) !== '';
    }

    public function serviceAccountEmail(): ?string
    {
        $inline = config('google-drive.service_account_json');
        $path = config('google-drive.service_account_json_path');
        $json = null;
        if (is_string($inline) && trim($inline) !== '') {
            $json = trim($inline);
        } elseif (is_string($path) && is_file($path) && is_readable($path)) {
            $json = (string) file_get_contents($path);
        }
        if ($json === null) {
            return null;
        }
        $decoded = json_decode($json, true);
        $email = is_array($decoded) ? ($decoded['client_email'] ?? null) : null;

        return is_string($email) && $email !== '' ? $email : null;
    }

    public function connectionMode(): string
    {
        if (config('google-drive.driver') === 'fake') {
            return 'fake';
        }
        if ($this->oauthRefreshToken() !== null) {
            return 'oauth';
        }
        if ($this->serviceAccountEmail() !== null
            || trim((string) config('google-drive.service_account_json_path', '')) !== ''
            || trim((string) config('google-drive.service_account_json', '')) !== '') {
            return 'service_account';
        }

        return 'not_connected';
    }

    public function isConfigured(): bool
    {
        return $this->masterFolderId() !== null && $this->connectionMode() !== 'not_connected';
    }

    /**
     * Admin settings payload. Admin-only endpoint; contains no secrets.
     *
     * @return array<string, mixed>
     */
    public function adminPayload(): array
    {
        return [
            'enabled' => $this->enabled(),
            'master_admin_email' => $this->masterAdminEmail(),
            'master_folder_id' => $this->masterFolderId(),
            'master_folder_link' => $this->masterFolderLink(),
            'configured' => $this->isConfigured(),
            'connection_mode' => $this->connectionMode(),
            'oauth_connected_email' => $this->oauthConnectedEmail(),
            'oauth_connect_available' => $this->oauthClientConfigured(),
            'service_account_email' => $this->serviceAccountEmail(),
            'driver' => (string) config('google-drive.driver', 'google'),
            'migration_note' => 'Changing the Master Drive email or folder only affects new saves. '
                .'Existing employee folders and files stay in the old master Drive and are never deleted, '
                .'moved or altered by HRMS (append-only). Copy them manually in Drive if you want them in the new master.',
            'append_only_note' => 'HRMS only adds files to Drive. It never deletes, trashes, moves or overwrites '
                .'Drive files; a re-upload is saved as a new versioned file and the old file remains. '
                .'Deleting something in HRMS never deletes its Drive copy.',
        ];
    }

    /**
     * Validate + save Admin settings. Exact validation errors.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(User $actor, array $input): array
    {
        $email = isset($input['master_admin_email']) && is_string($input['master_admin_email']) ? trim($input['master_admin_email']) : '';
        if ($email === '') {
            throw ValidationException::withMessages([
                'master_admin_email' => 'Enter the Master Drive admin email (the Google account that owns the master folder).',
            ]);
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessages([
                'master_admin_email' => 'Master Drive admin email is not a valid email address: '.$email,
            ]);
        }
        $folderInput = isset($input['master_folder_link']) && is_string($input['master_folder_link']) ? trim($input['master_folder_link']) : '';
        if ($folderInput === '') {
            throw ValidationException::withMessages([
                'master_folder_link' => 'Paste the master Drive folder link (open the folder in Drive and copy its URL).',
            ]);
        }
        $folderId = self::parseFolderId($folderInput);
        if ($folderId === null) {
            throw ValidationException::withMessages([
                'master_folder_link' => 'That is not a Google Drive folder link. It should look like '
                    .'https://drive.google.com/drive/folders/<folder-id> — open the master folder in Drive and copy the URL from the address bar.',
            ]);
        }
        // Security (2026-12-18): while Google is connected, the master
        // email must stay the connected account — otherwise records
        // would keep syncing through one account while settings claim
        // another. Migration path: Disconnect, change email/folder,
        // Connect again with the new master account.
        $connectedEmail = $this->oauthConnectedEmail();
        if ($connectedEmail !== null && mb_strtolower($email) !== mb_strtolower($connectedEmail)) {
            throw ValidationException::withMessages([
                'master_admin_email' => 'Google Drive is connected as '.$connectedEmail
                    .'. Disconnect Google Drive first, then change the Master Drive admin email '
                    .'and connect again with the new account.',
            ]);
        }
        $enabled = filter_var($input['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $before = [
            'master_admin_email' => $this->masterAdminEmail(),
            'master_folder_id' => $this->masterFolderId(),
            'enabled' => $this->enabled(),
        ];
        $this->put('master_admin_email', mb_strtolower($email), $actor);
        $this->put('master_folder_id', $folderId, $actor);
        $this->put('master_folder_link', 'https://drive.google.com/drive/folders/'.$folderId, $actor);
        $this->put('enabled', $enabled, $actor);
        $after = [
            'master_admin_email' => mb_strtolower($email),
            'master_folder_id' => $folderId,
            'enabled' => $enabled,
        ];
        $this->audit($actor, 'drive.settings.updated', $before, $after);

        return $this->adminPayload();
    }

    public function storeOauthConnection(User $actor, string $refreshToken, ?string $connectedEmail): void
    {
        $this->put('oauth_refresh_token_encrypted', Crypt::encryptString($refreshToken), $actor);
        $this->put('oauth_connected_email', $connectedEmail, $actor);
        $this->audit($actor, 'drive.oauth.connected', null, ['connected_email' => $connectedEmail]);
    }

    public function disconnectOauth(User $actor): void
    {
        $connectedEmail = $this->oauthConnectedEmail();
        $this->put('oauth_refresh_token_encrypted', null, $actor);
        $this->put('oauth_connected_email', null, $actor);
        // Disconnecting only removes the HRMS credential. No Drive file
        // or folder is deleted, moved or altered.
        $this->audit($actor, 'drive.oauth.disconnected', ['connected_email' => $connectedEmail], null);
    }

    /** Extract a Drive folder id from a folder URL or a raw id. */
    public static function parseFolderId(string $input): ?string
    {
        $input = trim($input);
        if (preg_match('#drive\.google\.com/drive/(?:u/\d+/)?folders/([A-Za-z0-9_-]{10,})#', $input, $matches) === 1) {
            return $matches[1];
        }
        if (preg_match('#drive\.google\.com/open\?id=([A-Za-z0-9_-]{10,})#', $input, $matches) === 1) {
            return $matches[1];
        }
        if (preg_match('/^[A-Za-z0-9_-]{10,}$/', $input) === 1 && ! str_contains($input, '.')) {
            return $input;
        }

        return null;
    }

    private function get(string $key): mixed
    {
        if (! Schema::hasTable('system_settings')) {
            return null;
        }
        $raw = DB::table('system_settings')->where('setting_key', self::PREFIX.$key)->value('setting_value');
        if ($raw === null) {
            return null;
        }
        $decoded = json_decode((string) $raw, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $raw;
    }

    private function put(string $key, mixed $value, ?User $actor): void
    {
        if (! Schema::hasTable('system_settings')) {
            throw new DriveSyncException('system_settings table is missing; run migrations first.');
        }
        $now = CarbonImmutable::now('UTC');
        $values = [
            'category' => 'drive',
            'setting_value' => $value === null ? null : json_encode($value, JSON_THROW_ON_ERROR),
            'external_secret_reference' => null,
            'description' => 'Master Drive sync setting (Admin only).',
            'updated_by_user_id' => $actor?->getKey(),
            'updated_at' => $now,
        ];
        $exists = DB::table('system_settings')->where('setting_key', self::PREFIX.$key)->exists();
        if ($exists) {
            DB::table('system_settings')->where('setting_key', self::PREFIX.$key)->update($values);
        } else {
            DB::table('system_settings')->insert($values + [
                'setting_key' => self::PREFIX.$key, 'created_at' => $now,
            ]);
        }
    }

    /** @param array<string, mixed>|null $before @param array<string, mixed>|null $after */
    private function audit(User $actor, string $action, ?array $before, ?array $after): void
    {
        try {
            if (! Schema::hasTable('audit_logs')) {
                return;
            }
            AuditHashChain::insertChained([
                'actor_user_id' => $actor->getKey(),
                'actor_role' => 'Admin',
                'action' => $action,
                'entity_type' => 'drive_settings',
                'entity_id' => null,
                'before_state' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
                'after_state' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR),
                'ip_address' => null,
                'occurred_at_utc' => CarbonImmutable::now('UTC'),
            ]);
        } catch (\Throwable $exception) {
            Log::warning('drive_sync.settings_audit_failed', ['action' => $action, 'error' => $exception->getMessage()]);
        }
    }
}
