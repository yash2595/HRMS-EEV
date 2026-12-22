<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\User;
use App\Services\Drive\DriveSettings;
use App\Services\Drive\DriveSyncException;
use App\Services\Drive\EmployeeDriveSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Master Drive sync — ADMIN ONLY (Yash spec 2026-12-16).
 * HR/Manager/TL/Employee have no Drive visibility in UI or API:
 * no master link/mail, no folder links, no sync status.
 *
 *  GET  /admin/drive-sync                            overview + settings
 *  GET  /admin/drive-sync/settings                   Master Drive settings
 *  PUT  /admin/drive-sync/settings                   save email/folder/toggle
 *  POST /admin/drive-sync/test-connection            exact connection result
 *  GET  /admin/drive-sync/oauth/connect-url          Google sign-in URL
 *  GET  /admin/drive-sync/oauth/callback             OAuth return
 *  POST /admin/drive-sync/oauth/disconnect           remove HRMS credential only
 *  GET  /admin/drive-sync/employees/{employee}       per-employee status
 *  POST /admin/drive-sync/employees/{employee}/provision
 *  POST /admin/drive-sync/employees/{employee}/retry
 */
class EmployeeDriveSyncController extends Controller
{
    public function adminOverview(Request $request, EmployeeDriveSyncService $sync): JsonResponse
    {
        return response()->json(['data' => $sync->adminOverview($this->admin($request, $sync))]);
    }

    public function settings(Request $request, EmployeeDriveSyncService $sync, DriveSettings $settings): JsonResponse
    {
        $this->admin($request, $sync);

        return response()->json(['data' => $settings->adminPayload()]);
    }

    public function updateSettings(Request $request, EmployeeDriveSyncService $sync, DriveSettings $settings): JsonResponse
    {
        $actor = $this->admin($request, $sync);
        $data = $settings->update($actor, $request->only(['master_admin_email', 'master_folder_link', 'enabled']));

        return response()->json(['data' => $data]);
    }

    public function testConnection(Request $request, EmployeeDriveSyncService $sync): JsonResponse
    {
        return response()->json(['data' => $sync->testConnection($this->admin($request, $sync))]);
    }

    public function oauthConnectUrl(Request $request, EmployeeDriveSyncService $sync): JsonResponse
    {
        $actor = $this->admin($request, $sync);
        try {
            return response()->json(['data' => ['url' => $sync->oauthConnectUrl($actor)]]);
        } catch (DriveSyncException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function oauthCallback(Request $request, EmployeeDriveSyncService $sync): RedirectResponse
    {
        // No portal session required here (2026-12-21): the connect link
        // is often opened from mail in another browser, where the old
        // auth guard returned a raw 401 white page. The single-use state
        // token identifies the Admin who started Connect; every failure
        // redirects to a readable portal page, never raw JSON.
        $error = $request->query('error');
        if (is_string($error) && $error !== '') {
            return redirect('/policy-settings?drive_error='.urlencode('Google sign-in was cancelled or denied ('.$error.').'));
        }
        try {
            $sync->oauthCallbackFromState((string) $request->query('code', ''), (string) $request->query('state', ''));
        } catch (DriveSyncException $exception) {
            return redirect('/policy-settings?drive_error='.urlencode($exception->getMessage()));
        }

        return redirect('/policy-settings?drive_connected=1');
    }

    public function oauthDisconnect(Request $request, EmployeeDriveSyncService $sync, DriveSettings $settings): JsonResponse
    {
        $actor = $this->admin($request, $sync);
        $settings->disconnectOauth($actor);

        return response()->json(['data' => $settings->adminPayload()]);
    }

    public function show(Request $request, Employee $employee, EmployeeDriveSyncService $sync): JsonResponse
    {
        return response()->json(['data' => $sync->statusForAdmin($this->admin($request, $sync), $employee)]);
    }

    public function provision(Request $request, Employee $employee, EmployeeDriveSyncService $sync): JsonResponse
    {
        $actor = $this->admin($request, $sync);
        $sync->provisionEmployee($employee, $actor, includeExisting: true);

        return response()->json(['data' => $sync->statusForAdmin($actor, $employee)], 202);
    }

    public function retry(Request $request, Employee $employee, EmployeeDriveSyncService $sync): JsonResponse
    {
        $actor = $this->admin($request, $sync);
        $requeued = $sync->retryEmployee($actor, $employee);

        return response()->json(['data' => array_merge(
            $sync->statusForAdmin($actor, $employee),
            ['requeued' => $requeued],
        )], 202);
    }

    private function admin(Request $request, EmployeeDriveSyncService $sync): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        abort_unless($sync->isAdmin($actor), 403);

        return $actor;
    }
}
