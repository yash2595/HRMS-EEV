<?php

namespace App\Services\Drive;

/**
 * In-memory Drive driver for tests and local rehearsal
 * (GOOGLE_DRIVE_DRIVER=fake). Deterministic ids, full call log, and
 * failNext() fault injection so retry behaviour is testable without
 * touching a real Drive or real employee documents.
 */
class FakeDriveClient implements DriveClient
{
    /** @var array<string, array{id: string, name: string, parent_id: string, kind: string, mime: ?string, contents: ?string}> */
    public array $nodes = [];

    /** @var list<array{file_id: string, email: ?string, domain: ?string, role: string}> */
    public array $shares = [];

    /** @var list<string> */
    public array $calls = [];

    private int $sequence = 0;

    private int $failuresRemaining = 0;

    private bool $corruptNextUpload = false;

    private string $failureMessage = 'Fake Drive failure (injected).';

    public function failNext(int $times = 1, string $message = 'Fake Drive failure (injected).'): void
    {
        $this->failuresRemaining = $times;
        $this->failureMessage = $message;
    }

    /** Next upload stores truncated contents (partial-upload simulation). */
    public function corruptNextUpload(): void
    {
        $this->corruptNextUpload = true;
    }

    public function ensureFolder(string $name, string $parentId): array
    {
        $this->calls[] = 'ensureFolder:'.$name.'@'.$parentId;
        $this->maybeFail();
        foreach ($this->nodes as $node) {
            if ($node['kind'] === 'folder' && $node['name'] === $name && $node['parent_id'] === $parentId) {
                return ['id' => $node['id'], 'link' => $this->link($node['id'])];
            }
        }
        $id = $this->newId('folder');
        $this->nodes[$id] = ['id' => $id, 'name' => $name, 'parent_id' => $parentId,
            'kind' => 'folder', 'mime' => null, 'contents' => null];

        return ['id' => $id, 'link' => $this->link($id)];
    }

    public function findFileByName(string $name, string $parentId): ?array
    {
        $this->calls[] = 'findFileByName:'.$name.'@'.$parentId;
        $this->maybeFail();
        foreach ($this->nodes as $node) {
            if ($node['kind'] === 'file' && $node['name'] === $name && $node['parent_id'] === $parentId) {
                return ['id' => $node['id'], 'link' => $this->link($node['id']),
                    'size_bytes' => strlen((string) $node['contents']),
                    'md5' => md5((string) $node['contents'])];
            }
        }

        return null;
    }

    public function uploadFile(string $parentId, string $name, string $mimeType, string $contents): array
    {
        $this->calls[] = 'uploadFile:'.$name.'@'.$parentId;
        $this->maybeFail();
        if ($this->corruptNextUpload) {
            $this->corruptNextUpload = false;
            $contents = substr($contents, 0, max(1, intdiv(strlen($contents), 2)));
        }
        $id = $this->newId('file');
        $this->nodes[$id] = ['id' => $id, 'name' => $name, 'parent_id' => $parentId,
            'kind' => 'file', 'mime' => $mimeType, 'contents' => $contents];

        return ['id' => $id, 'link' => $this->link($id)];
    }

    public function getFileMetadata(string $fileId): array
    {
        $this->calls[] = 'getFileMetadata:'.$fileId;
        $this->maybeFail();
        $node = $this->nodes[$fileId] ?? null;
        if ($node === null) {
            throw new DriveSyncException('Fake Drive file not found: '.$fileId);
        }

        return [
            'id' => $node['id'], 'name' => $node['name'], 'link' => $this->link($node['id']),
            'mime_type' => $node['kind'] === 'folder' ? 'application/vnd.google-apps.folder' : $node['mime'],
            'size_bytes' => $node['kind'] === 'file' ? strlen((string) $node['contents']) : null,
            'md5' => $node['kind'] === 'file' ? md5((string) $node['contents']) : null,
            'can_add_children' => $node['kind'] === 'folder' ? true : null,
        ];
    }

    public function share(string $fileId, ?string $email, ?string $domain, string $role): void
    {
        $this->calls[] = 'share:'.$fileId.':'.($email ?? $domain ?? 'none').':'.$role;
        $this->maybeFail();
        if ($email === null && $domain === null) {
            throw new DriveSyncException('Refusing to share without an explicit account or domain (public sharing is never allowed).');
        }
        $this->shares[] = ['file_id' => $fileId, 'email' => $email, 'domain' => $domain, 'role' => $role];
    }

    /** @return list<array{id: string, name: string, parent_id: string, kind: string, mime: ?string, contents: ?string}> */
    public function foldersNamed(string $name): array
    {
        return array_values(array_filter($this->nodes,
            static fn (array $node): bool => $node['kind'] === 'folder' && $node['name'] === $name));
    }

    private function maybeFail(): void
    {
        if ($this->failuresRemaining > 0) {
            $this->failuresRemaining--;
            throw new DriveSyncException($this->failureMessage);
        }
    }

    private function newId(string $kind): string
    {
        return 'fake-'.$kind.'-'.(++$this->sequence);
    }

    private function link(string $id): string
    {
        return 'https://drive.google.com/drive/folders/'.$id;
    }
}
