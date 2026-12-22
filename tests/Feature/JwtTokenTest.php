<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Auth\JwtTokenService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\BuildsLoginTestSchema;
use Tests\TestCase;

/**
 * Group 5 — additive JWT API-token path (PDF §1 + §12).
 * Sanctum stays the login/session auth: a JWT is issued only to an
 * already Sanctum-authenticated user and guards /api/v1/auth/jwt/me
 * only. HS256, 1h default expiry, jti deny-list revocation.
 */
class JwtTokenTest extends TestCase
{
    use BuildsLoginTestSchema;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default' => 'array',
            'session.driver' => 'array',
        ]);
        $this->withCredentials();
        $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Referer' => 'http://localhost:5173/',
        ]);

        $this->runMigration('database/migrations/0001_01_01_000000_create_users_table.php');
        $sanctumMigrations = glob(base_path('database/migrations/*_create_personal_access_tokens_table.php')) ?: [];
        $this->assertCount(1, $sanctumMigrations);
        $this->runMigration(str_replace(base_path().DIRECTORY_SEPARATOR, '', $sanctumMigrations[0]));
        $permissionMigrations = glob(base_path('database/migrations/*_create_permission_tables.php')) ?: [];
        $this->assertCount(1, $permissionMigrations);
        $this->runMigration(str_replace(base_path().DIRECTORY_SEPARATOR, '', $permissionMigrations[0]));
        $this->createOrganizationTables();
        $this->createLoginScheduleTables();
        $this->createAttendanceAccessTables();
        $this->runMigration('database/migrations/2026_12_12_200001_create_jwt_revoked_tokens_table.php');
    }

    public function test_sanctum_user_can_issue_a_jwt_and_use_it_on_the_jwt_route(): void
    {
        [$user] = $this->createActiveEmployee('jwt-issue@example.test');
        $user = $this->asRole($user, 'Employee');
        $sanctum = $user->createToken('api-client')->plainTextToken;

        $issued = $this->withToken($sanctum)
            ->postJson('/api/v1/auth/jwt/token', ['abilities' => ['read:me']])
            ->assertCreated()
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonStructure(['data' => ['token', 'jti', 'expires_at_utc', 'expires_in_seconds']])
            ->json('data');

        $this->assertSame(3600, $issued['expires_in_seconds']);
        $this->assertCount(3, explode('.', $issued['token']));

        // The JWT authenticates on the JWT-guarded route.
        $this->withToken($issued['token'])
            ->getJson('/api/v1/auth/jwt/me')
            ->assertOk()
            ->assertJsonPath('data.user_id', (int) $user->getKey())
            ->assertJsonPath('data.auth', 'jwt')
            ->assertJsonPath('data.jti', $issued['jti'])
            ->assertJsonPath('data.abilities', ['read:me']);

        // ...but the JWT does NOT authenticate on Sanctum routes.
        // (forgetGuards: the Sanctum guard memoizes the user from the
        // issue call within one test; production requests are fresh.)
        Auth::forgetGuards();
        $this->withToken($issued['token'])->getJson('/api/v1/me/sessions')->assertUnauthorized();
    }

    public function test_jwt_issue_requires_sanctum_authentication(): void
    {
        $this->postJson('/api/v1/auth/jwt/token', [])->assertUnauthorized();
    }

    public function test_tampered_jwt_is_rejected(): void
    {
        [$user] = $this->createActiveEmployee('jwt-tamper@example.test');
        $sanctum = $user->createToken('api-client')->plainTextToken;
        $issued = $this->withToken($sanctum)->postJson('/api/v1/auth/jwt/token', [])->assertCreated()->json('data');

        Auth::forgetGuards();
        $parts = explode('.', $issued['token']);
        $tampered = $parts[0].'.'.rtrim(strtr(base64_encode('{"sub":"999999","exp":9999999999,"jti":"x"}'), '+/', '-_'), '=').'.'.$parts[2];

        $this->withToken($tampered)->getJson('/api/v1/auth/jwt/me')->assertUnauthorized();
    }

    public function test_expired_jwt_is_rejected(): void
    {
        [$user] = $this->createActiveEmployee('jwt-expire@example.test');
        $sanctum = $user->createToken('api-client')->plainTextToken;
        $issued = $this->withToken($sanctum)
            ->postJson('/api/v1/auth/jwt/token', ['expires_in_seconds' => 60])
            ->assertCreated()->json('data');

        Auth::forgetGuards();
        CarbonImmutable::setTestNow(CarbonImmutable::now('UTC')->addMinutes(2));

        try {
            $this->withToken($issued['token'])->getJson('/api/v1/auth/jwt/me')->assertUnauthorized();
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_revoked_jwt_is_rejected_and_deny_listed(): void
    {
        [$user] = $this->createActiveEmployee('jwt-revoke@example.test');
        $user = $this->asRole($user, 'Employee');
        $sanctum = $user->createToken('api-client')->plainTextToken;
        $issued = $this->withToken($sanctum)->postJson('/api/v1/auth/jwt/token', [])->assertCreated()->json('data');

        $this->withToken($issued['token'])->getJson('/api/v1/auth/jwt/me')->assertOk();

        Auth::forgetGuards();
        $this->withToken($sanctum)
            ->postJson('/api/v1/auth/jwt/revoke', ['token' => $issued['token']])
            ->assertOk();

        $this->assertDatabaseHas('jwt_revoked_tokens', ['jti' => $issued['jti']]);

        // Revoked: 401 everywhere, even before expiry.
        Auth::forgetGuards();
        $this->withToken($issued['token'])->getJson('/api/v1/auth/jwt/me')->assertUnauthorized();
    }

    public function test_revoking_a_jwt_you_do_not_own_is_forbidden(): void
    {
        [$user] = $this->createActiveEmployee('jwt-owner@example.test');
        [$other] = $this->createActiveEmployee('jwt-other@example.test');
        $sanctum = $user->createToken('api-client')->plainTextToken;
        $otherSanctum = $other->createToken('api-client')->plainTextToken;
        $issued = $this->withToken($sanctum)->postJson('/api/v1/auth/jwt/token', [])->assertCreated()->json('data');

        Auth::forgetGuards();
        $this->withToken($otherSanctum)
            ->postJson('/api/v1/auth/jwt/revoke', ['token' => $issued['token']])
            ->assertForbidden();

        Auth::forgetGuards();
        $this->withToken($issued['token'])->getJson('/api/v1/auth/jwt/me')->assertOk();
    }

    public function test_mfa_enrolled_cookie_user_can_issue_use_and_revoke_a_jwt(): void
    {
        // Regression: same canAuthenticate() trap as MySessions — an
        // MFA-enrolled, fully signed-in cookie user 401d on JWT
        // issue/revoke, and AuthenticateJwt rejected their JWT too.
        [$user] = $this->createActiveEmployee('jwt-mfa@example.test');
        $user = $this->asRole($user, 'Employee');
        $user->forceFill([
            'two_factor_secret' => 'jwt-mfa-test-secret',
            'two_factor_confirmed_at' => now('UTC'),
        ])->save();
        $user = $user->fresh();
        $this->assertFalse($user->canAuthenticate());
        $sanctum = $user->createToken('api-client')->plainTextToken;

        // Bearer-only (no MFA session proof) still fails closed.
        $this->withToken($sanctum)->postJson('/api/v1/auth/jwt/token', [])->assertUnauthorized();

        // Verified MFA cookie session can issue...
        Auth::forgetGuards();
        Sanctum::actingAs($user, [], 'web');
        $this->withSession(['auth.mfa_verified' => $this->mfaProof($user)]);
        $issued = $this->postJson('/api/v1/auth/jwt/token', ['abilities' => ['read:me']])
            ->assertCreated()->json('data');

        // ...use the JWT while the MFA web session is present...
        $this->withToken($issued['token'])
            ->getJson('/api/v1/auth/jwt/me')
            ->assertOk()
            ->assertJsonPath('data.user_id', (int) $user->getKey());

        // ...and revoke it; afterwards the JWT is dead.
        $this->postJson('/api/v1/auth/jwt/revoke', ['token' => $issued['token']])->assertOk();
        $this->assertDatabaseHas('jwt_revoked_tokens', ['jti' => $issued['jti']]);
        $this->withToken($issued['token'])->getJson('/api/v1/auth/jwt/me')->assertUnauthorized();
    }

    /** @return array{user_id: int, secret_digest: string, confirmed_at: string} */
    private function mfaProof(User $user): array
    {
        return [
            'user_id' => $user->getKey(),
            'secret_digest' => hash('sha256', (string) $user->two_factor_secret),
            'confirmed_at' => $user->two_factor_confirmed_at->format('Y-m-d H:i:s.u'),
        ];
    }

    public function test_jwt_service_verifies_claims_directly(): void
    {
        [$user] = $this->createActiveEmployee('jwt-service@example.test');
        $service = app(JwtTokenService::class);

        $issued = $service->issue($user->fresh(), ['read:me'], 600);
        $claims = $service->verify($issued['token']);
        $this->assertSame((string) $user->getKey(), $claims['sub']);
        $this->assertSame('eev-workforce', $claims['iss']);
        $this->assertSame(['read:me'], $claims['abilities']);
        $this->assertSame(600, (int) $claims['exp'] - (int) $claims['iat']);

        $this->assertSame(0, DB::table('jwt_revoked_tokens')->count());
        $service->revokePayload($claims);
        $this->assertSame(1, DB::table('jwt_revoked_tokens')->count());
    }
}
