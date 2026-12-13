<?php

namespace App\Providers;

use App\Http\Middleware\ScopedThrottleRequests;
use App\Mail\Transport\HostingerMailApiTransport;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(ThrottleRequests::class, ScopedThrottleRequests::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Mail::extend('hostinger', function (array $config = []) {
            return new HostingerMailApiTransport(
                app(HttpFactory::class),
                (string) ($config['api_token'] ?? ''),
                (string) ($config['mailbox_resource_id'] ?? ''),
                (string) config('mail.from.address', ''),
                max(1, (int) ($config['timeout'] ?? 10)),
            );
        });
    }
}
