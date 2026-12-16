<?php

namespace App\Services\Drive;

/**
 * Minimal Google Drive surface the HRMS needs. Implemented by
 * GoogleDriveClient (real Drive API v3 over HTTPS, service-account JWT
 * or OAuth refresh token) and FakeDriveClient (tests/local, in-memory).
 *
 * APPEND-ONLY CONTRACT (Yash spec 2026-12-16): this interface has NO
 * delete, trash, move or overwrite/update method, by design. HRMS only
 * adds folders/files and restricted shares. A re-upload is always a new
 * versioned file; the old file remains. Deleting something in HRMS
 * never deletes its Drive copy.
 *
 * Privacy contract: implementations must never create an
 * "anyone with the link" permission. share() only accepts an explicit
 * user email or a Workspace domain.
 */
interface DriveClient
{
    /**
     * Find a folder by exact name under $parentId, creating it when absent.
     * Idempotent: a retry returns the same folder instead of a duplicate.
     *
     * @return array{id: string, link: string}
     */
    public function ensureFolder(string $name, string $parentId): array;

    /**
     * Find a file by exact name under $parentId (retry adoption after an
     * ambiguous upload failure).
     *
     * @return array{id: string, link: string, size_bytes: ?int, md5: ?string}|null
     */
    public function findFileByName(string $name, string $parentId): ?array;

    /**
     * Upload $contents as a NEW file under $parentId. Never overwrites.
     *
     * @return array{id: string, link: string}
     */
    public function uploadFile(string $parentId, string $name, string $mimeType, string $contents): array;

    /**
     * Read-only metadata for integrity verification / connection test.
     *
     * @return array{id: string, name: ?string, link: string, mime_type: ?string,
     *               size_bytes: ?int, md5: ?string, can_add_children: ?bool}
     */
    public function getFileMetadata(string $fileId): array;

    /**
     * Share with one explicit account or Workspace domain. Never public.
     * $role is reader|writer.
     */
    public function share(string $fileId, ?string $email, ?string $domain, string $role): void;
}
