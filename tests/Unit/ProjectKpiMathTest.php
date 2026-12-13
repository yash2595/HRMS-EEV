<?php

namespace Tests\Unit;

use App\Services\Projects\ProjectWorkService;
use PHPUnit\Framework\TestCase;

class ProjectKpiMathTest extends TestCase
{
    public function test_kpi_achievement_percent_is_clamped_and_divide_by_zero_safe(): void
    {
        $this->assertSame(0.0, ProjectWorkService::computeKpiAchievementPercent(0.0, 50.0));
        $this->assertSame(0.0, ProjectWorkService::computeKpiAchievementPercent(-10.0, 50.0));
        $this->assertSame(0.0, ProjectWorkService::computeKpiAchievementPercent(100.0, -5.0));
        $this->assertSame(45.5, ProjectWorkService::computeKpiAchievementPercent(100.0, 45.5));
        $this->assertSame(100.0, ProjectWorkService::computeKpiAchievementPercent(100.0, 100.0));
        $this->assertSame(100.0, ProjectWorkService::computeKpiAchievementPercent(100.0, 150.0));
    }
}
