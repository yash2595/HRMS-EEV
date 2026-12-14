<?php

namespace Tests\Feature;

use App\Services\Attendance\WorkModeService;
use Tests\Feature\Concerns\ProductivityFixtures;
use Tests\TestCase;

/**
 * Performance pass (Dec 2026): WorkModeService::activityReportBatch()
 * must return byte-identical per-day rows to the per-employee
 * activityReport() it replaces inside analytics aggregation, including
 * employees with no days in range and the latest-31-days cap.
 */
class ActivityReportBatchEquivalenceTest extends TestCase
{
    use ProductivityFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMinimalSchema();
    }

    public function test_batch_rows_match_single_employee_report(): void
    {
        $admin = $this->makeEmployeeUser('Admin', ['attendance.history.view.all'], 'batch-admin@example.test', 'EEV-BAT-01');
        $empA = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'batch-a@example.test', 'EEV-BAT-02');
        $empB = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'batch-b@example.test', 'EEV-BAT-03');
        $empIdle = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'batch-idle@example.test', 'EEV-BAT-04');
        $this->seedLiveDay((int) $empA['employee_id'], '2026-12-11');
        $this->seedLiveDay((int) $empA['employee_id'], '2026-12-12');
        $this->seedLiveDay((int) $empB['employee_id'], '2026-12-11');
        $this->authenticate($admin['user'], 'Admin');

        $service = app(WorkModeService::class);
        $actor = $admin['user']->fresh();
        $ids = [(int) $empA['employee_id'], (int) $empB['employee_id'], (int) $empIdle['employee_id']];

        $batch = $service->activityReportBatch($actor, $ids, '2026-12-01', '2026-12-31');

        foreach ($ids as $employeeId) {
            $single = $service->activityReport($actor, $employeeId, '2026-12-01', '2026-12-31', 31)->items();
            self::assertSame($single, $batch[$employeeId], "Batch rows differ for employee {$employeeId}");
        }
        self::assertCount(2, $batch[(int) $empA['employee_id']]);
        self::assertSame([], $batch[(int) $empIdle['employee_id']]);
    }

    public function test_batch_denies_employee_outside_visibility(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'batch-self@example.test', 'EEV-BAT-05');
        $other = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'batch-other@example.test', 'EEV-BAT-06');
        $this->authenticate($emp['user'], 'Employee');

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        app(WorkModeService::class)->activityReportBatch(
            $emp['user']->fresh(),
            [(int) $emp['employee_id'], (int) $other['employee_id']],
            '2026-12-01',
            '2026-12-31',
        );
    }
}
