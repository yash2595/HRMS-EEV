<?php

namespace App\Services\Drive;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Real Google Drive API v3 client over HTTPS.
 *
 * No google/apiclient package is installed in this codebase, so this uses
 * only existing dependencies (Laravel HTTP client/Guzzle + OpenSSL):
 *  - Service account (preferred): a signed RS256 JWT is exchanged at
 *    oauth2.googleapis.com/token for an access token. Share the master
 *    folder with the service account's client_email as Editor.
 *  - OAuth alternative: client id/secret + refresh token exchange.
 * Scope is drive.file + drive.metadata.readonly is NOT enough to write
 * into a pre-existing shared folder, so the full drive scope is used;
 * the account only ever sees what was shared with it.
 *
 * Credentials come from config/google-drive.php (.env only) and are
 * never logged or included in exception messages.
 */
class GoogleDriveClient implements DriveClient
{
    private const API = 'https://www.googleapis.com/drive/v3';

    private const UPLOAD_API = 'https://www.googleapis.com/upload/drive/v3';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const SCOPE = 'https://www.googleapis.com/auth/drive';

    private const FOLDER_MIME = 'application/vnd.google-apps.folder';

    public function ensureFolder(string $name, string $parentId): array
    {
        $existing = $this->findByName($name, $parentId, self::FOLDER_MIME);
        if ($existing !== null) {
            return $existing;
        }
        $response = $this->request('post', self::API.'/files?supportsAllDrives=true&fields=id,webViewLink', [
            'name' => $name,
            'mimeType' => self::FOLDER_MIME,
            'parents' => [$parentId],
        ]);

        return $this->idAndLink($response, 'create folder "'.$name.'"');
    }

    public function findFileByName(string $name, string $parentId): ?array
    {
        return $this->findByName($name, $parentId, null);
    }

    public function uploadFile(string $parentId, string $name, string $mimeType, string $contents): array
    {
        $response = $this->multipart(
            'post',
            self::UPLOAD_API.'/files?uploadType=multipart&supportsAllDrives=true&fields=id,webViewLink',
            ['name' => $name, 'parents' => [$parentId]],
            $mimeType,
            $contents,
        );

        return $this->idAndLink($response, 'upload "'.$name.'"');
    }

    public function getFileMetadata(string $fileId): array
    {
        $response = $this->request('get', self::API.'/files/'.rawurlencode($fileId).'?'.http_build_query([
            'fields' => 'id,name,webViewLink,mimeType,size,md5Checksum,capabilities(canAddChildren)',
            'supportsAllDrives' => 'true',
        ]));
        $id = $response->json('id');
        if (! is_string($id) || $id === '') {
            throw new DriveSyncException('Google Drive metadata returned no file id for '.$fileId.'.');
        }
        $size = $response->json('size');
        $canAdd = $response->json('capabilities.canAddChildren');

        return [
            'id' => $id,
            'name' => is_string($response->json('name')) ? $response->json('name') : null,
            'link' => $this->linkFor(['id' => $id, 'webViewLink' => $response->json('webViewLink')]),
            'mime_type' => is_string($response->json('mimeType')) ? $response->json('mimeType') : null,
            'size_bytes' => is_numeric($size) ? (int) $size : null,
            'md5' => is_string($response->json('md5Checksum')) ? $response->json('md5Checksum') : null,
            'can_add_children' => is_bool($canAdd) ? $canAdd : null,
        ];
    }

    public function share(string $fileId, ?string $email, ?string $domain, string $role): void
    {
        if ($email === null && $domain === null) {
            throw new DriveSyncException('Refusing to share without an explicit account or domain (public sharing is never allowed).');
        }
        $body = $email !== null
            ? ['type' => 'user', 'role' => $role, 'emailAddress' => $email]
            : ['type' => 'domain', 'role' => $role, 'domain' => $domain];
        $this->request(
            'post',
            self::API.'/files/'.rawurlencode($fileId).'/permissions?supportsAllDrives=true&sendNotificationEmail=false',
            $body,
        );
    }

    /** @return array{id: string, link: string}|null */
    private function findByName(string $name, string $parentId, ?string $mimeType): ?array
    {
        $query = "name = '".$this->escapeQueryValue($name)."'"
            ." and '".$this->escapeQueryValue($parentId)."' in parents"
            .' and trashed = false';
        if ($mimeType !== null) {
            $query .= " and mimeType = '".$mimeType."'";
        }
        $response = $this->request('get', self::API.'/files?'.http_build_query([
            'q' => $query,
            'fields' => 'files(id,name,webViewLink,size,md5Checksum)',
            'pageSize' => 10,
            'supportsAllDrives' => 'true',
            'includeItemsFromAllDrives' => 'true',
        ]));
        $files = $response->json('files');
        if (! is_array($files) || $files === [] || ! is_array($files[0]) || empty($files[0]['id'])) {
            return null;
        }

        $size = $files[0]['size'] ?? null;

        return ['id' => (string) $files[0]['id'], 'link' => $this->linkFor($files[0]),
            'size_bytes' => is_numeric($size) ? (int) $size : null,
            'md5' => is_string($files[0]['md5Checksum'] ?? null) ? $files[0]['md5Checksum'] : null];
    }

    /** @param array<string, mixed> $json */
    private function request(string $method, string $url, ?array $json = null): Response
    {
        $pending = Http::withToken($this->accessToken())
            ->timeout((int) config('google-drive.http_timeout_seconds', 30))
            ->acceptJson();
        $response = $json === null ? $pending->{$method}($url) : $pending->{$method}($url, $json);
        $this->assertOk($response, $method.' '.parse_url($url, PHP_URL_PATH));

        return $response;
    }

    /** @param array<string, mixed> $metadata */
    private function multipart(string $method, string $url, array $metadata, string $mimeType, string $contents): Response
    {
        $boundary = 'eev-drive-'.bin2hex(random_bytes(12));
        $body = '--'.$boundary."\r\n"
            ."Content-Type: application/json; charset=UTF-8\r\n\r\n"
            .json_encode($metadata, JSON_THROW_ON_ERROR)."\r\n"
            .'--'.$boundary."\r\n"
            .'Content-Type: '.$mimeType."\r\n\r\n"
            .$contents."\r\n"
            .'--'.$boundary."--\r\n";
        $response = Http::withToken($this->accessToken())
            ->timeout((int) config('google-drive.http_timeout_seconds', 30))
            ->withHeaders(['Content-Type' => 'multipart/related; boundary='.$boundary])
            ->withBody($body, 'multipart/related; boundary='.$boundary)
            ->{$method}($url);
        $this->assertOk($response, $method.' upload');

        return $response;
    }

    /** @return array{id: string, link: string} */
    private function idAndLink(Response $response, string $what): array
    {
        $id = $response->json('id');
        if (! is_string($id) || $id === '') {
            throw new DriveSyncException('Google Drive '.$what.' returned no file id (HTTP '.$response->status().').');
        }
        $link = $response->json('webViewLink');

        return ['id' => $id, 'link' => is_string($link) && $link !== '' ? $link : 'https://drive.google.com/file/d/'.$id.'/view'];
    }

    /** @param array<string, mixed> $file */
    private function linkFor(array $file): string
    {
        $link = $file['webViewLink'] ?? null;

        return is_string($link) && $link !== '' ? $link : 'https://drive.google.com/file/d/'.$file['id'].'/view';
    }

    private function assertOk(Response $response, string $what): void
    {
        if ($response->successful()) {
            return;
        }
        $message = $response->json('error.message');
        $detail = is_string($message) && $message !== '' ? ': '.mb_substr($message, 0, 500) : '';
        throw new DriveSyncException('Google Drive '.$what.' failed (HTTP '.$response->status().')'.$detail);
    }

    private function escapeQueryValue(string $value): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $value);
    }

    private function accessToken(): string
    {
        $cacheKey = 'google-drive.access-token.'.hash('sha256', $this->tokenCacheIdentity());
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $form = $this->tokenRequestForm();
        $response = Http::asForm()
            ->timeout((int) config('google-drive.http_timeout_seconds', 30))
            ->post(self::TOKEN_URL, $form);
        if (! $response->successful()) {
            $message = $response->json('error_description') ?? $response->json('error');
            $detail = is_string($message) && $message !== '' ? ': '.mb_substr($message, 0, 300) : '';
            throw new DriveSyncException('Google Drive token exchange failed (HTTP '.$response->status().')'.$detail);
        }
        $token = $response->json('access_token');
        if (! is_string($token) || $token === '') {
            throw new DriveSyncException('Google Drive token exchange returned no access token.');
        }
        $ttl = max(60, (int) ($response->json('expires_in') ?? 3600) - 120);
        Cache::put($cacheKey, $token, $ttl);

        return $token;
    }

    private function tokenCacheIdentity(): string
    {
        $key = $this->serviceAccountKey();

        return $key !== null
            ? 'sa:'.(string) ($key['client_email'] ?? '')
            : 'oauth:'.(string) config('google-drive.oauth_client_id', '');
    }

    /** @return array<string, string> */
    private function tokenRequestForm(): array
    {
        $key = $this->serviceAccountKey();
        if ($key !== null) {
            return [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $this->serviceAccountJwt($key),
            ];
        }
        $clientId = (string) config('google-drive.oauth_client_id', '');
        $clientSecret = (string) config('google-drive.oauth_client_secret', '');
        $refreshToken = (string) (app(DriveSettings::class)->oauthRefreshToken() ?? '');
        if ($clientId !== '' && $clientSecret !== '' && $refreshToken !== '') {
            return [
                'grant_type' => 'refresh_token',
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'refresh_token' => $refreshToken,
            ];
        }

        throw new DriveSyncException(
            'Google Drive is not connected. Connect it in Admin settings (Master Drive), '
            .'or set GOOGLE_DRIVE_SERVICE_ACCOUNT_JSON_PATH in .env.'
        );
    }

    /** @return array<string, mixed>|null */
    private function serviceAccountKey(): ?array
    {
        $inline = config('google-drive.service_account_json');
        if (is_string($inline) && trim($inline) !== '') {
            $decoded = json_decode(trim($inline), true);
            if (! is_array($decoded) || empty($decoded['client_email']) || empty($decoded['private_key'])) {
                throw new DriveSyncException('GOOGLE_DRIVE_SERVICE_ACCOUNT_JSON is not a valid service-account key JSON.');
            }

            return $decoded;
        }
        $path = config('google-drive.service_account_json_path');
        if (is_string($path) && trim($path) !== '') {
            if (! is_file($path) || ! is_readable($path)) {
                throw new DriveSyncException('Service-account key file is not readable at GOOGLE_DRIVE_SERVICE_ACCOUNT_JSON_PATH.');
            }
            $decoded = json_decode((string) file_get_contents($path), true);
            if (! is_array($decoded) || empty($decoded['client_email']) || empty($decoded['private_key'])) {
                throw new DriveSyncException('Service-account key file is not a valid service-account key JSON.');
            }

            return $decoded;
        }

        return null;
    }

    /** @param array<string, mixed> $key */
    private function serviceAccountJwt(array $key): string
    {
        $now = time();
        $header = ['alg' => 'RS256', 'typ' => 'JWT'];
        $claims = [
            'iss' => (string) $key['client_email'],
            'scope' => self::SCOPE,
            'aud' => self::TOKEN_URL,
            'iat' => $now,
            'exp' => $now + 3600,
        ];
        $signingInput = $this->base64Url(json_encode($header, JSON_THROW_ON_ERROR))
            .'.'.$this->base64Url(json_encode($claims, JSON_THROW_ON_ERROR));
        $signature = '';
        if (! openssl_sign($signingInput, $signature, (string) $key['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new DriveSyncException('Could not sign the service-account JWT (check the private_key in the key JSON).');
        }

        return $signingInput.'.'.$this->base64Url($signature);
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
