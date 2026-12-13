<?php

namespace Tests;

use App\Models\User;
use App\Services\Employees\WorkspaceContext;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    private const TEST_DATABASE = 'eev_workforce_test';

    private const TEST_DB_HOST = '127.0.0.1';

    private const TEST_DB_PORT = '13318';

    private const TEST_DB_USERNAME = 'eev_test_runner';

    protected function setUp(): void
    {
        self::assertSafeTestDatabaseConfiguration();

        parent::setUp();
    }

    private static function assertSafeTestDatabaseConfiguration(): void
    {
        if (getenv('DB_CONNECTION') === 'mysql') {
            $runtimeRoot = realpath('C:\\Users\\hp\\.codex\\worktrees\\hrms-mysql-test');
            $caPath = getenv('MYSQL_ATTR_SSL_CA');
            $password = getenv('DB_PASSWORD');
            $mysqlOptIn = getenv('HRMS_MYSQL_TESTS') === '1'
                && getenv('APP_ENV') === 'testing'
                && getenv('DB_HOST') === '127.0.0.1'
                && getenv('DB_PORT') === '33307'
                && getenv('DB_DATABASE') === 'hrms_codex_test'
                && getenv('DB_USERNAME') === 'hrms_test'
                && $password !== false && $password !== ''
                && (getenv('DB_URL') === false || getenv('DB_URL') === '')
                && is_string($runtimeRoot) && is_string($caPath)
                && realpath($caPath) === realpath($runtimeRoot.DIRECTORY_SEPARATOR.'data'.DIRECTORY_SEPARATOR.'ca.pem');

            if ($mysqlOptIn) {
                return;
            }

            throw new RuntimeException('MySQL tests require the explicitly opted-in isolated loopback test database.');
        }

        if (
            getenv('APP_ENV') !== 'testing'
            || getenv('DB_CONNECTION') !== 'sqlite'
            || getenv('DB_DATABASE') !== ':memory:'
            || (getenv('DB_URL') !== false && getenv('DB_URL') !== '')
        ) {
            throw new RuntimeException('Tests require the isolated in-memory SQLite default connection.');
        }

        $settingNames = [
            'ORG_TEST_DB_HOST',
            'ORG_TEST_DB_PORT',
            'ORG_TEST_DB_DATABASE',
            'ORG_TEST_DB_USERNAME',
            'ORG_TEST_DB_PASSWORD',
            'ORG_TEST_DB_SSL_CA',
        ];
        $settings = [];

        foreach ($settingNames as $settingName) {
            $value = getenv($settingName);
            $settings[$settingName] = $value === false || trim($value) === '' ? null : $value;
        }

        $providedSettings = array_filter($settings, static fn (?string $value): bool => $value !== null);

        if ($providedSettings === []) {
            return;
        }

        if (count($providedSettings) !== count($settingNames)) {
            throw new RuntimeException('MySQL integration settings must be provided as a complete set.');
        }

        if (
            $settings['ORG_TEST_DB_HOST'] !== self::TEST_DB_HOST
            || $settings['ORG_TEST_DB_PORT'] !== self::TEST_DB_PORT
            || $settings['ORG_TEST_DB_DATABASE'] !== self::TEST_DATABASE
            || $settings['ORG_TEST_DB_USERNAME'] !== self::TEST_DB_USERNAME
        ) {
            throw new RuntimeException('MySQL integration tests may only use the dedicated loopback test database and account.');
        }

        $providedCaPath = realpath($settings['ORG_TEST_DB_SSL_CA']);
        $localAppDataPath = getenv('LOCALAPPDATA');
        $expectedCaPath = is_string($localAppDataPath)
            ? realpath($localAppDataPath.DIRECTORY_SEPARATOR.'EEV-Workforce-MySQL-8.4.13.1'.DIRECTORY_SEPARATOR.'tls'.DIRECTORY_SEPARATOR.'ca.pem')
            : false;

        if ($providedCaPath === false || $expectedCaPath === false || $providedCaPath !== $expectedCaPath) {
            throw new RuntimeException('MySQL integration tests require the dedicated local test CA certificate.');
        }
    }

    protected function selectWorkspaceForTest(User $user, string $roleName): void
    {
        $this->forgetWorkspaceContextForTest();
        $role = $user->roles()
            ->where('roles.name', $roleName)
            ->where('roles.guard_name', 'web')
            ->firstOrFail();
        $available = app(WorkspaceContext::class)->workspacesFor($user);
        if (collect($available)->firstWhere('id', (int) $role->getKey()) === null) {
            throw new RuntimeException('The selected test workspace is not authorized by the application workspace matrix.');
        }
        $request = app('request');
        $session = $request->hasSession() ? $request->session() : app('session')->driver();
        $session->put('auth.active_workspace_role_id', [
            'user_id' => (int) $user->getKey(),
            'role_id' => (int) $role->getKey(),
        ]);
        $session->forget('auth.active_workspace_invalidated');
        $request->setLaravelSession($session);
        $request->attributes->set('workspace.user_id', (int) $user->getKey());
        $request->attributes->set('workspace.role_id', (int) $role->getKey());
        $request->attributes->set('workspace.role_name', (string) $role->name);
        $request->attributes->set('workspace.invalidated', false);
    }

    protected function forgetWorkspaceContextForTest(): void
    {
        $attributes = app('request')->attributes;
        foreach (array_keys($attributes->all()) as $key) {
            if (str_starts_with((string) $key, 'workspace.')) {
                $attributes->remove((string) $key);
            }
        }
    }
}
