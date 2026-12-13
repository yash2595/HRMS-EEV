<?php

namespace Tests\Unit;

use App\Services\Projects\ProjectWorkService;
use PHPUnit\Framework\TestCase;

class ProjectCompletionMathTest extends TestCase
{
    public function test_completion_percentage_handles_zero_partial_and_completed_tasks(): void
    {
        $this->assertSame(0, ProjectWorkService::computeCompletionPercent([]));
        $this->assertSame(100, ProjectWorkService::computeCompletionPercent([100, 100, 100]));
        $this->assertSame(60, ProjectWorkService::computeCompletionPercent([100, 100, 100, 0, 0]));
        $this->assertSame(80, ProjectWorkService::computeCompletionPercent([100, 100, 100, 50, 50]));
        $this->assertSame(100, ProjectWorkService::computeCompletionPercent([150, 100]));
        $this->assertSame(0, ProjectWorkService::computeCompletionPercent([-10, 0]));
    }
}
