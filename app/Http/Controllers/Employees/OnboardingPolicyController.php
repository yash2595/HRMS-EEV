<?php

namespace App\Http\Controllers\Employees;

use App\Http\Controllers\Controller;
use App\Services\Employees\OnboardingPolicyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class OnboardingPolicyController extends Controller
{
    public function index(Request $request, OnboardingPolicyService $service): JsonResponse
    {
        return response()->json(['data' => $service->current($request->user(), $request)])->header('Cache-Control', 'no-store');
    }

    public function manage(Request $request, OnboardingPolicyService $service): JsonResponse
    {
        return response()->json(['data' => $service->manage($request->user())])->header('Cache-Control', 'no-store');
    }

    public function content(Request $request, int $policy, OnboardingPolicyService $service)
    {
        $file = $service->streamContent($request->user(), $policy);
        try {
            $service->rememberContentOpened($request->user(), $policy, $request);
        } catch (\Throwable $exception) {
            if ($file['temporary']) {
                @unlink($file['path']);
            }
            throw $exception;
        }

        return $this->privateFile($file);
    }

    public function manageContent(Request $request, int $policy, OnboardingPolicyService $service)
    {
        return $this->privateFile($service->managementContent($request->user(), $policy));
    }

    public function read(Request $request, int $policy, OnboardingPolicyService $service): JsonResponse
    {
        return response()->json(['data' => $service->recordRead($request->user(), $policy, $request->all(), $request)])
            ->header('Cache-Control', 'no-store');
    }

    public function accept(Request $request, int $policy, OnboardingPolicyService $service): JsonResponse
    {
        return response()->json(['data' => $service->accept($request->user(), $policy, $request->all(), $request)])
            ->header('Cache-Control', 'no-store');
    }

    public function upload(Request $request, OnboardingPolicyService $service): JsonResponse
    {
        $service->assertCanManage($request->user());
        if (array_diff(array_keys($request->all()), ['policy_type', 'version', 'title', 'mandatory', 'file', '_token']) !== []) {
            throw ValidationException::withMessages(['policy' => 'Provide only the approved policy metadata and a PDF or MP4 file.']);
        }
        $request->validate(['file' => ['required', 'file', 'max:40960']]);
        $data = $service->upload($request->user(), $request->only(['policy_type', 'version', 'title', 'mandatory']), $request->file('file'));

        return response()->json(['data' => $data], 201)->header('Cache-Control', 'no-store');
    }

    public function publish(Request $request, int $policy, OnboardingPolicyService $service): JsonResponse
    {
        if ($request->except('_token') !== []) {
            throw ValidationException::withMessages(['policy' => 'Publishing accepts only the policy ID in the route.']);
        }

        return response()->json(['data' => $service->publish($request->user(), $policy)])->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, int $policy, OnboardingPolicyService $service): JsonResponse
    {
        if (array_diff(array_keys($request->all()), ['title', 'mandatory', 'version', 'file', '_token', '_method']) !== []) {
            throw ValidationException::withMessages(['policy' => 'Provide only the approved policy metadata and PDF.']);
        }
        if ($request->hasFile('file')) {
            $request->validate(['file' => ['required', 'file', 'max:40960']]);
        }

        return response()->json([
            'data' => $service->update($request->user(), $policy, $request->only(['title', 'mandatory', 'version']), $request->file('file')),
        ])->header('Cache-Control', 'no-store');
    }

    /** @param array{path: string, media_type: string, filename: string, temporary: bool} $file */
    private function privateFile(array $file): Response
    {
        $filename = preg_match('/^[a-zA-Z0-9][a-zA-Z0-9 _-]{0,160}\.(pdf|mp4)$/iD', $file['filename']) === 1
            ? $file['filename'] : 'company-policy.'.$file['media_type'];
        $contentType = $file['media_type'] === 'mp4' ? 'video/mp4' : 'application/pdf';
        $headers = [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ];
        if ($file['media_type'] === 'pdf') {
            $stream = @fopen($file['path'], 'rb');
            if ($stream === false) {
                if ($file['temporary']) {
                    @unlink($file['path']);
                }
                throw new ServiceUnavailableHttpException(null, 'Policy document storage is unavailable.');
            }

            return response()->stream(static function () use ($stream, $file): void {
                try {
                    fpassthru($stream);
                } finally {
                    fclose($stream);
                    if ($file['temporary']) {
                        @unlink($file['path']);
                    }
                }
            }, 200, $headers);
        }

        $headers['Accept-Ranges'] = 'bytes';
        $response = response()->file($file['path'], $headers);
        $response->setPrivate();

        return $response;
    }
}
