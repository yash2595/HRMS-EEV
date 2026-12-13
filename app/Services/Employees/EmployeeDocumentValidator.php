<?php

namespace App\Services\Employees;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class EmployeeDocumentValidator
{
    /** @return array{extension: string, mime: string, bytes: int, hash: string} */
    public function inspect(UploadedFile $file, ?array $allowedExtensions = null): array
    {
        $name = $file->getClientOriginalName();
        $bytes = $file->getSize();
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $mime = $file->getMimeType();
        $allowed = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg'];
        if (! $file->isValid() || ! is_int($bytes) || $bytes < 1
            || $bytes > config('employee-documents.max_bytes')
            || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9 _-]{0,160}\.(pdf|png|jpe?g)$/iD', $name) !== 1
            || ! isset($allowed[$extension]) || $mime !== $allowed[$extension]
            || ($allowedExtensions !== null && ! in_array($extension, $allowedExtensions, true))) {
            $this->reject();
        }

        $content = file_get_contents($file->getRealPath());
        if ($content === false) {
            $this->reject();
        }
        if ($extension === 'pdf') {
            if (! str_starts_with($content, '%PDF-')
                || preg_match('/%%EOF\s*$/D', $content) !== 1
                || preg_match('/\/(JavaScript|JS|Launch|EmbeddedFile|OpenAction|AA|RichMedia|XFA|Encrypt)\b/i', $content)) {
                $this->reject();
            }
        } else {
            $image = @getimagesizefromstring($content);
            if (! $image || $image['mime'] !== $mime || $image[0] > 10000 || $image[1] > 10000
                || $image[0] * $image[1] > 25000000
                || ($mime === 'image/png' && (! str_starts_with($content, "\x89PNG\r\n\x1a\n") || ! str_ends_with($content, "\x00\x00\x00\x00IEND\xaeB\x60\x82")))
                || ($mime === 'image/jpeg' && (! str_starts_with($content, "\xff\xd8\xff") || ! str_ends_with($content, "\xff\xd9")))) {
                $this->reject();
            }
        }
        if (preg_match('/<\?(php|=)|<script|MZ.{0,128}PE\x00\x00/is', $content)) {
            $this->reject();
        }

        return ['extension' => $extension, 'mime' => $mime, 'bytes' => $bytes, 'hash' => hash('sha256', $content)];
    }

    /** @return array{extension: string, mime: string, bytes: int, hash: string, media_type: string, original_filename: string} */
    public function inspectPolicyMedia(UploadedFile $file): array
    {
        $name = $file->getClientOriginalName();
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($extension === 'pdf') {
            $info = $this->inspect($file);

            return [...$info, 'media_type' => 'pdf', 'original_filename' => $name];
        }

        $bytes = $file->getSize();
        $mime = $file->getMimeType();
        $maxBytes = (int) config('employee-documents.max_policy_video_bytes', 40 * 1024 * 1024);
        if (! $file->isValid() || $extension !== 'mp4' || ! in_array($mime, ['video/mp4', 'application/mp4'], true)
            || ! is_int($bytes) || $bytes < 12 || $bytes > $maxBytes
            || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9 _-]{0,160}\.mp4$/iD', $name) !== 1) {
            $this->rejectPolicyMedia();
        }

        $path = $file->getRealPath();
        if (! is_string($path)) {
            $this->rejectPolicyMedia();
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            $this->rejectPolicyMedia();
        }
        try {
            $header = fread($handle, 12);
        } finally {
            fclose($handle);
        }
        $hash = hash_file('sha256', $path);
        if (! is_string($header) || strlen($header) !== 12 || substr($header, 4, 4) !== 'ftyp' || ! is_string($hash)) {
            $this->rejectPolicyMedia();
        }

        return ['extension' => 'mp4', 'mime' => 'video/mp4', 'bytes' => $bytes,
            'hash' => $hash, 'media_type' => 'mp4', 'original_filename' => $name];
    }

    private function reject(): never
    {
        throw ValidationException::withMessages(['file' => 'Upload a valid PDF, PNG or JPEG document within the allowed size.']);
    }

    private function rejectPolicyMedia(): never
    {
        throw ValidationException::withMessages(['file' => 'Upload a valid PDF up to 5 MB or MP4 video up to 40 MB.']);
    }
}
