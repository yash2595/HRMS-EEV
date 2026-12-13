<?php

namespace Tests\Unit;

use App\Services\Desktop\DesktopSessionHandoffService;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class DesktopPendingHandoffBindingTest extends TestCase
{
    public function test_heartbeat_cleanup_preserves_pending_handoff_but_removes_stale_confirmed_binding(): void
    {
        config()->set('cache.stores.database', ['driver' => 'array', 'serialize' => false]);
        app('cache')->forgetDriver('database');
        $cache = Cache::store('database');
        $key = 'desktop:session-handoff:active-session:24';
        $handoffs = app(DesktopSessionHandoffService::class);

        $cache->put($key, ['system_access_session_id' => 42, 'confirmed' => false], 90);
        $handoffs->clearConfirmedDeviceBindingForDevice(24);
        $this->assertSame(['system_access_session_id' => 42, 'confirmed' => false], $cache->get($key));

        $cache->put($key, ['system_access_session_id' => 42, 'confirmed' => true], 90);
        $handoffs->clearConfirmedDeviceBindingForDevice(24);
        $this->assertNull($cache->get($key));
    }
}
