<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\V1\TaskTimeController;
use App\Models\DesktopDevice;
use App\Models\User;
use App\Services\Desktop\DesktopSessionHandoffService;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class TaskTimerDesktopGuardTest extends TestCase
{
    public function test_browser_task_timer_start_requires_live_desktop_authorization(): void
    {
        $actor = new User;
        $request = Request::create('/');
        $handoffs = new class extends DesktopSessionHandoffService
        {
            public bool $called = false;

            public function __construct() {}

            public function assertWorkStartAllowed(User $actor, Request $request, string $context): array
            {
                $this->called = true;

                return ['device_id' => 1, 'exemption_id' => null];
            }
        };

        $this->guardMethod()->invoke(new TaskTimeController, $request, $actor, $handoffs);

        $this->assertTrue($handoffs->called);
    }

    public function test_running_desktop_task_timer_can_start_without_browser_presence_lookup(): void
    {
        $actor = new User;
        $request = Request::create('/');
        $request->attributes->set('desktop.device', new DesktopDevice);
        $handoffs = new class extends DesktopSessionHandoffService
        {
            public bool $called = false;
            public bool $usedDesktopDeviceContext = false;

            public function __construct() {}

            public function assertWorkStartAllowed(User $actor, Request $request, string $context): array
            {
                $this->called = true;
                $this->usedDesktopDeviceContext = $request->attributes->get('desktop.device') instanceof DesktopDevice;

                return ['device_id' => 1, 'exemption_id' => null];
            }
        };

        $this->guardMethod()->invoke(new TaskTimeController, $request, $actor, $handoffs);

        $this->assertTrue($handoffs->called);
        $this->assertTrue($handoffs->usedDesktopDeviceContext);
    }

    private function guardMethod(): ReflectionMethod
    {
        $method = new ReflectionMethod(TaskTimeController::class, 'assertDesktopPresentForBrowserStart');
        $method->setAccessible(true);

        return $method;
    }
}
