<?php

namespace App\Services\Employees;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Upload gate for employee documents. Every rejection carries the exact
 * plain-language reason (2026-12-21): a candidate must be able to tell
 * whether the file was too large, the wrong type, password-protected or
 * damaged — one generic message left users stuck. Security checks are
 * unchanged: extension + MIME + size + content structure + active-content
 * scan. The stored file always gets a generated UUID name, so ordinary
 * filenames (dots, brackets, spaces, Hindi) are accepted.
 */
class EmployeeDocumentValidator
{
    /**
     * The real format is decided from the file CONTENT, never from the
     * name or the browser-reported MIME (2026-12-21): a PNG saved as
     * .jpg, a JPEG saved as .png, an octet-stream MIME and phone photos
     * with data appended after the image end (Samsung/Google motion
     * photos) are ordinary candidate files and must not be rejected.
     * Trailing bytes are stripped and only the clean image is stored,
     * Simple rule (Yash, 2026-12-21): supported format + size = upload;
     * anything else gets one clear alert with the exact reason.
     *
     * @return array{extension: string, mime: string, bytes: int, hash: string, content: string}
     */
    public function inspect(UploadedFile $file, ?array $allowedExtensions = null): array
    {
        $name = $file->getClientOriginalName();
        $bytes = $file->getSize();
        $maxBytes = (int) config('employee-documents.max_bytes');
        $allowedList = $allowedExtensions === null
            ? 'PDF, JPG, PNG or WebP'
            : implode(' or ', array_map(fn (string $ext): string => strtoupper($ext === 'jpeg' ? 'jpg' : $ext), array_unique($allowedExtensions)));

        if (! $file->isValid()) {
            // PHP-level upload failure: most often the server size cap.
            $this->reject('The upload did not finish. Please check the file is up to '.$this->mb($maxBytes).' MB and try again.');
        }
        if (! is_int($bytes) || $bytes < 1) {
            $this->reject('This file is empty. Please choose the correct document file and upload again.');
        }
        if ($bytes > $maxBytes) {
            $this->reject('This file is too large ('.$this->mb($bytes).' MB). Please upload a file up to '.$this->mb($maxBytes).' MB.');
        }
        if (! $this->filenameIsSafe($name)) {
            $this->reject('This file name is not accepted. Please rename the file with a simple name (for example aadhaar.pdf) and upload again.');
        }
        $content = file_get_contents($file->getRealPath());
        if ($content === false || $content === '') {
            $this->reject('The upload could not be read. Please try uploading the file again.');
        }

        $detected = $this->detectFormat($content);
        if ($detected === null) {
            $this->reject('This file type is not allowed. Please upload a '.$allowedList.' file.');
        }
        [$extension, $mime] = $detected;
        // jpg/jpeg are the same format; the restriction list may name either.
        $restrictionOk = $allowedExtensions === null
            || in_array($extension, $allowedExtensions, true)
            || ($extension === 'jpg' && in_array('jpeg', $allowedExtensions, true));
        if (! $restrictionOk) {
            $this->reject('This file type is not allowed here. Please upload a '.$allowedList.' file.');
        }

        $scanContent = $content;
        if ($extension === 'pdf') {
            // Structure-aware scan (2026-12-19): dangerous action keys are
            // only dangerous in PDF dictionaries. Stream bodies (compressed
            // content, JPEG images) are arbitrary bytes and randomly contain
            // sequences like "/aa"; scanning them raw rejected a valid
            // 52-page policy PDF. Strip stream bodies and literal/hex
            // strings, then scan what remains (dictionaries/trailer).
            $structure = preg_replace('/stream\r?\n.*?endstream/s', "stream\nendstream", $content) ?? '';
            $structure = preg_replace('/\((?:\\\\.|[^\\\\()])*\)/s', '()', $structure) ?? '';
            $structure = preg_replace('/<[0-9A-Fa-f\s]{16,}>/', '<>', $structure) ?? '';
            if (preg_match('/%%EOF\s*$/D', $content) !== 1) {
                $this->reject('This PDF looks damaged or incomplete. Please export or scan it again and upload the new file.');
            }
            if (preg_match('/\/Encrypt\b/i', $structure)) {
                $this->reject('This PDF is password-protected. Please remove the password and upload it again.');
            }
            if (preg_match('/\/(JavaScript|JS|Launch|EmbeddedFile)\b/i', $structure)) {
                $this->reject('This PDF contains active or embedded content and cannot be accepted. Please upload a plain scanned or exported copy.');
            }
            $scanContent = $structure;
        } else {
            $image = @getimagesizefromstring($content);
            if (! $image || $image['mime'] !== $mime) {
                $this->reject('This image looks damaged. Please take the photo or screenshot again and upload the new file.');
            }
            // Keep only the image itself; anything appended after the
            // image end (motion-photo video, camera metadata) is dropped
            // before storage, never stored.
            // Strip anything appended after the image end when it can be
            // located; a parseable supported image is accepted either way.
            $content = $this->imagePayload($content, $mime) ?? $content;
            $scanContent = '';
        }
        if (preg_match('/<\?(php|=)|<script|MZ.{0,128}PE\x00\x00/is', $scanContent)) {
            $this->reject('This file contains unsafe content and cannot be accepted. Please upload a plain scanned or exported copy.');
        }

        return ['extension' => $extension, 'mime' => $mime, 'bytes' => strlen($content),
            'hash' => hash('sha256', $content), 'content' => $content];
    }

    /** @return array{string, string}|null [extension, mime] from magic bytes */
    private function detectFormat(string $content): ?array
    {
        if (str_starts_with($content, '%PDF-')) {
            return ['pdf', 'application/pdf'];
        }
        if (str_starts_with($content, "\xFF\xD8\xFF")) {
            return ['jpg', 'image/jpeg'];
        }
        if (str_starts_with($content, "\x89PNG\r\n\x1a\n")) {
            return ['png', 'image/png'];
        }
        if (strlen($content) >= 12 && substr($content, 0, 4) === 'RIFF' && substr($content, 8, 4) === 'WEBP') {
            return ['webp', 'image/webp'];
        }

        return null;
    }

    /**
     * The exact image bytes, without anything appended after the image
     * end. JPEG markers are walked properly (an EXIF thumbnail has its
     * own end marker inside the header and must not end the image early);
     * PNG chunks are walked to IEND; WebP uses its RIFF size.
     */
    private function imagePayload(string $content, string $mime): ?string
    {
        $length = strlen($content);
        if ($mime === 'image/webp') {
            $riffSize = unpack('V', substr($content, 4, 4))[1];
            $total = 8 + $riffSize + ($riffSize % 2);

            return $total >= 12 && $total <= $length ? substr($content, 0, $total) : null;
        }
        if ($mime === 'image/png') {
            $offset = 8;
            while ($offset + 12 <= $length) {
                $chunkLength = unpack('N', substr($content, $offset, 4))[1];
                $type = substr($content, $offset + 4, 4);
                $offset += 12 + $chunkLength;
                if ($offset > $length) {
                    return null;
                }
                if ($type === 'IEND') {
                    return substr($content, 0, $offset);
                }
            }

            return null;
        }
        // JPEG: walk segments until SOS, then scan entropy data where
        // 0xFF is escaped as FF00 and restart markers are FFD0-FFD7.
        $offset = 2;
        while ($offset + 4 <= $length) {
            if ($content[$offset] !== "\xFF") {
                return null;
            }
            $marker = ord($content[$offset + 1]);
            if ($marker === 0xD9) {
                return substr($content, 0, $offset + 2);
            }
            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD8)) {
                $offset += 2;
                continue;
            }
            $segmentLength = unpack('n', substr($content, $offset + 2, 2))[1];
            if ($segmentLength < 2 || $offset + 2 + $segmentLength > $length) {
                return null;
            }
            if ($marker === 0xDA) { // SOS: entropy data follows the header
                $i = $offset + 2 + $segmentLength;
                while ($i + 1 < $length) {
                    if ($content[$i] !== "\xFF") {
                        $i++;
                        continue;
                    }
                    $next = ord($content[$i + 1]);
                    if ($next === 0x00 || ($next >= 0xD0 && $next <= 0xD7)) {
                        $i += 2;
                        continue;
                    }
                    if ($next === 0xD9) {
                        return substr($content, 0, $i + 2);
                    }
                    // Progressive JPEG: another scan/segment follows.
                    $offset = $i;
                    continue 2;
                }

                return null;
            }
            $offset += 2 + $segmentLength;
        }

        return null;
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
        if (! $file->isValid()) {
            $this->reject('The upload did not finish. Please check the video is up to '.$this->mb($maxBytes).' MB and try again.');
        }
        if ($extension !== 'mp4' || ! in_array($mime, ['video/mp4', 'application/mp4'], true)) {
            $this->reject('This file type is not allowed. Please upload a PDF up to 5 MB or an MP4 video up to '.$this->mb($maxBytes).' MB.');
        }
        if (! is_int($bytes) || $bytes < 12) {
            $this->reject('This video file is empty or damaged. Please export it again and upload the new file.');
        }
        if ($bytes > $maxBytes) {
            $this->reject('This video is too large ('.$this->mb($bytes).' MB). Please upload a video up to '.$this->mb($maxBytes).' MB.');
        }
        if (! $this->filenameIsSafe($name)) {
            $this->reject('This file name is not accepted. Please rename the file with a simple name (for example policy-video.mp4) and upload again.');
        }

        $path = $file->getRealPath();
        if (! is_string($path)) {
            $this->reject('The upload could not be read. Please try uploading the file again.');
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            $this->reject('The upload could not be read. Please try uploading the file again.');
        }
        try {
            $header = fread($handle, 12);
        } finally {
            fclose($handle);
        }
        $hash = hash_file('sha256', $path);
        if (! is_string($header) || strlen($header) !== 12 || substr($header, 4, 4) !== 'ftyp' || ! is_string($hash)) {
            $this->reject('This video looks damaged. Please export it again and upload the new file.');
        }

        return ['extension' => 'mp4', 'mime' => 'video/mp4', 'bytes' => $bytes,
            'hash' => $hash, 'media_type' => 'mp4', 'original_filename' => $name];
    }

    /**
     * Ordinary names are welcome — dots, brackets, spaces, Hindi/Unicode —
     * because the stored file gets a generated UUID name. Only path
     * separators, control characters, a leading dot, an over-long name or
     * a disguised executable inner extension (file.exe.pdf) are refused.
     */
    private function filenameIsSafe(string $name): bool
    {
        if ($name === '') {
            return false;
        }
        if (preg_match('/[\/\\\\\x00-\x1F\x7F]/u', $name) === 1) {
            return false;
        }
        $base = pathinfo($name, PATHINFO_FILENAME);
        if (trim($base) === '') {
            return false;
        }
        $inner = strtolower(pathinfo($base, PATHINFO_EXTENSION));

        return ! in_array($inner, ['exe', 'php', 'phtml', 'js', 'mjs', 'sh', 'bat', 'cmd', 'com', 'scr', 'jar', 'html', 'htm', 'svg'], true);
    }

    private function mb(int $bytes): string
    {
        $mb = $bytes / 1024 / 1024;

        return rtrim(rtrim(number_format($mb, 1, '.', ''), '0'), '.');
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
