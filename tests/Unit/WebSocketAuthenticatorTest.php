<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\Realtime\WebSocketAuthenticator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * WebSocket handshake authentication (Group 6): a Sanctum personal access
 * token resolves to its user; anything else resolves to null (rejected
 * with HTTP 401 by the server). Runs on the minimal users +
 * personal_access_tokens schema.
 */
final class WebSocketAuthenticatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('account_status')->default('active');
            $table->boolean('must_change_password')->default(false);
            $table->rememberToken();
            $table->boolean('initial_setup_required')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('personal_access_tokens', function (Blueprint $table): void {
            $table->id();
            $table->morphs('tokenable');
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function test_live_websocket_token_resolves_to_its_user(): void
    {
        $user = $this->makeUser('ws-auth1@example.test');
        $plain = $user->createToken('live-websocket', ['live:websocket'], now()->addHour())->plainTextToken;

        $resolved = app(WebSocketAuthenticator::class)->resolveUser($plain);

        self::assertNotNull($resolved);
        self::assertSame((int) $user->getKey(), (int) $resolved->getKey());
    }

    public function test_wildcard_token_resolves(): void
    {
        $user = $this->makeUser('ws-auth2@example.test');
        $plain = $user->createToken('all', ['*'])->plainTextToken;

        self::assertNotNull(app(WebSocketAuthenticator::class)->resolveUser($plain));
    }

    public function test_token_without_live_ability_is_rejected(): void
    {
        $user = $this->makeUser('ws-auth3@example.test');
        $plain = $user->createToken('other', ['desktop:connect'])->plainTextToken;

        self::assertNull(app(WebSocketAuthenticator::class)->resolveUser($plain));
    }

    public function test_unknown_and_empty_tokens_are_rejected(): void
    {
        $authenticator = app(WebSocketAuthenticator::class);
        self::assertNull($authenticator->resolveUser('1|' . str_repeat('a', 40)));
        self::assertNull($authenticator->resolveUser(''));
        self::assertNull($authenticator->resolveUser('   '));
    }

    public function test_expired_token_is_rejected(): void
    {
        $user = $this->makeUser('ws-auth4@example.test');
        $plain = $user->createToken('live-websocket', ['live:websocket'], now()->subHour())->plainTextToken;

        self::assertNull(app(WebSocketAuthenticator::class)->resolveUser($plain));
    }

    public function test_inactive_account_token_is_rejected(): void
    {
        $user = $this->makeUser('ws-auth5@example.test');
        $plain = $user->createToken('live-websocket', ['live:websocket'], now()->addHour())->plainTextToken;
        // account_status is mass-assignment guarded on the User model.
        $user->forceFill(['account_status' => 'suspended'])->save();

        self::assertNull(app(WebSocketAuthenticator::class)->resolveUser($plain));
    }

    public function test_resolve_from_request_target_reads_token_query_param(): void
    {
        $user = $this->makeUser('ws-auth6@example.test');
        $plain = $user->createToken('live-websocket', ['live:websocket'], now()->addHour())->plainTextToken;
        $authenticator = app(WebSocketAuthenticator::class);

        $resolved = $authenticator->resolveUserFromRequestTarget('/live?token=' . urlencode($plain));
        self::assertNotNull($resolved);
        self::assertSame((int) $user->getKey(), (int) $resolved->getKey());

        self::assertNull($authenticator->resolveUserFromRequestTarget('/live'));
        self::assertNull($authenticator->resolveUserFromRequestTarget('/live?token=bad'));
        self::assertNull($authenticator->resolveUserFromRequestTarget('/live?other=1'));
    }

    private function makeUser(string $email): User
    {
        return User::factory()->create([
            'email' => $email,
            'account_status' => 'active',
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);
    }
}
