<?php

namespace App\Http\Controllers\Employees;

use App\Http\Controllers\Controller;
use App\Services\Employees\OnboardingOrientationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class OnboardingOrientationController extends Controller
{
    public function show(Request $request, OnboardingOrientationService $service): JsonResponse
    {
        return response()->json(['data' => $service->show($request->user())])->header('Cache-Control', 'no-store');
    }

    public function manage(Request $request, OnboardingOrientationService $service): JsonResponse
    {
        return response()->json(['data' => $service->manageList($request->user())])->header('Cache-Control', 'no-store');
    }

    public function upload(Request $request, OnboardingOrientationService $service): JsonResponse
    {
        if (array_diff(array_keys($request->all()), ['title', 'provider', 'duration_seconds', 'max_playback_rate', 'youtube_video_id', 'file', '_token']) !== []) {
            throw ValidationException::withMessages(['orientation' => 'Provide only the approved orientation video metadata and media file.']);
        }
        if ($request->hasFile('file')) {
            $request->validate(['file' => ['required', 'file', 'max:102400', 'mimes:mp4,webm']]);
        }

        return response()->json([
            'data' => $service->uploadAndPublish(
                $request->user(),
                $request->only(['title', 'provider', 'duration_seconds', 'max_playback_rate', 'youtube_video_id']),
                $request->file('file'),
            ),
        ], 201)->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, int $config, OnboardingOrientationService $service): JsonResponse
    {
        if (array_diff(array_keys($request->all()), ['title', 'provider', 'duration_seconds', 'max_playback_rate', 'youtube_video_id', 'file', '_token', '_method']) !== []) {
            throw ValidationException::withMessages(['orientation' => 'Provide only the approved orientation video metadata and media file.']);
        }
        if ($request->hasFile('file')) {
            $request->validate(['file' => ['required', 'file', 'max:102400', 'mimes:mp4,webm']]);
        }

        return response()->json([
            'data' => $service->updateConfig(
                $request->user(),
                $config,
                $request->only(['title', 'provider', 'duration_seconds', 'max_playback_rate', 'youtube_video_id']),
                $request->file('file'),
            ),
        ])->header('Cache-Control', 'no-store');
    }

    public function manageContent(Request $request, int $config, OnboardingOrientationService $service)
    {
        return $this->streamVideo($request, $service->manageContent($request->user(), $config));
    }

    public function content(Request $request, OnboardingOrientationService $service)
    {
        return $this->streamVideo($request, $service->content($request->user()));
    }

    private function streamVideo(Request $request, string $path)
    {
        $size = @filesize($path);
        $stream = @fopen($path, 'rb');
        if ($stream === false || $size === false || $size < 1) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            throw new ServiceUnavailableHttpException(null, 'Orientation content storage is unavailable.');
        }

        $mime = mime_content_type($path) ?: (str_ends_with(strtolower($path), '.webm') ? 'video/webm' : 'video/mp4');
        $range = $request->header('Range');
        $start = 0;
        $end = $size - 1;
        $status = 200;

        if (is_string($range) && preg_match('/^bytes=(\d*)-(\d*)$/i', trim($range), $matches) === 1 && ($matches[1] !== '' || $matches[2] !== '')) {
            $reqStart = $matches[1] === '' ? max(0, $size - (int) $matches[2]) : (int) $matches[1];
            $reqEnd = $matches[2] === '' ? $size - 1 : min($size - 1, (int) $matches[2]);
            if ($reqStart <= $reqEnd && $reqStart < $size) {
                $start = $reqStart;
                $end = $reqEnd;
                $status = 206;
            }
        }

        $length = $end - $start + 1;
        $headers = [
            'Content-Type' => $mime,
            'Content-Length' => (string) $length,
            'Accept-Ranges' => 'bytes',
            'Content-Disposition' => 'inline; filename="employee-orientation"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ];
        if ($status === 206) {
            $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
        }

        return response()->stream(static function () use ($stream, $start, $length): void {
            try {
                if ($start > 0) {
                    fseek($stream, $start);
                }
                $remaining = $length;
                while ($remaining > 0 && ! feof($stream)) {
                    $chunk = fread($stream, min(65536, $remaining));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    echo $chunk;
                    $remaining -= strlen($chunk);
                }
            } finally {
                fclose($stream);
            }
        }, $status, $headers);
    }

    public function progress(Request $request, OnboardingOrientationService $service): JsonResponse
    {
        return response()->json(['data' => $service->recordProgress($request->user(), $request->all())])
            ->header('Cache-Control', 'no-store');
    }

    public function startSession(Request $request, OnboardingOrientationService $service): JsonResponse
    {
        return response()->json([
            'data' => $service->startSession(
                $request->user(),
                $request->userAgent(),
                $request->ip(),
                $request->input('device'),
            ),
        ], 201)->header('Cache-Control', 'no-store');
    }

    public function heartbeat(Request $request, OnboardingOrientationService $service): JsonResponse
    {
        return response()->json(['data' => $service->heartbeat($request->user(), $request->all())])
            ->header('Cache-Control', 'no-store');
    }

    public function captions(Request $request, string $lang, OnboardingOrientationService $service)
    {
        return response($service->captionsVtt($request->user(), $lang), 200, [
            'Content-Type' => 'text/vtt; charset=utf-8',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function override(Request $request, int $employee, OnboardingOrientationService $service): JsonResponse
    {
        return response()->json([
            'data' => $service->grantOverride($request->user(), $employee, $request->all()),
        ], 201)->header('Cache-Control', 'no-store');
    }

    public function compliance(Request $request, OnboardingOrientationService $service): JsonResponse
    {
        return response()->json(['data' => $service->complianceReport($request->user())])
            ->header('Cache-Control', 'no-store');
    }
}
