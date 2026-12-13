<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DesktopDatabaseIntegrationTest extends TestCase
{
    private const CONNECTION = 'desktop_isolated_mysql';

    protected function setUp(): void
    {
        parent::setUp();

        $settings = [
            'host' => getenv('ORG_TEST_DB_HOST') ?: null,
            'port' => getenv('ORG_TEST_DB_PORT') ?: null,
            'database' => getenv('ORG_TEST_DB_DATABASE') ?: null,
            'username' => getenv('ORG_TEST_DB_USERNAME') ?: null,
            'password' => getenv('ORG_TEST_DB_PASSWORD') ?: null,
            'ssl_ca' => getenv('ORG_TEST_DB_SSL_CA') ?: null,
        ];
        if (count(array_filter($settings, static fn ($value): bool => $value !== null)) === 0) {
            $this->markTestSkipped('Set ORG_TEST_DB_* values to run the verified MySQL schema integration test.');
        }
        self::assertNotContains(null, $settings, 'The isolated MySQL schema test configuration is incomplete.');

        config([
            'database.connections.'.self::CONNECTION => [
                'driver' => 'mysql',
                'url' => null,
                'host' => $settings['host'],
                'port' => $settings['port'],
                'database' => $settings['database'],
                'username' => $settings['username'],
                'password' => $settings['password'],
                'unix_socket' => '',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'prefix_indexes' => true,
                'strict' => true,
                'engine' => 'InnoDB',
                'options' => [
                    \PDO::MYSQL_ATTR_SSL_CA => $settings['ssl_ca'],
                    \PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
                ],
            ],
        ]);
        DB::purge(self::CONNECTION);

        $identity = DB::connection(self::CONNECTION)->selectOne(
            'SELECT CURRENT_USER() AS account, DATABASE() AS schema_name, @@port AS port, VERSION() AS version, @@global.default_storage_engine AS storage_engine',
        );
        self::assertSame('eev_test_runner@127.0.0.1', $identity->account);
        self::assertSame('eev_workforce_test', $identity->schema_name);
        self::assertSame(13318, (int) $identity->port);
        self::assertStringStartsWith('8.4.', $identity->version);
    }

    public function test_migration_and_desktop_schema_constraints_are_present_on_verified_tls_connection(): void
    {
        $db = DB::connection(self::CONNECTION);
        $cipher = collect($db->select("SHOW SESSION STATUS LIKE 'Ssl_cipher'"))->first();
        self::assertNotNull($cipher);
        self::assertNotSame('', $cipher->Value);

        $tableCount = (int) $db->scalar("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'");
        self::assertSame(154, $tableCount);
        self::assertSame(1, (int) $db->table('migrations')
            ->where('migration', '2026_12_02_081915_create_desktop_devices_and_activity_intervals_tables')
            ->count());
        self::assertSame(1, (int) $db->table('migrations')
            ->where('migration', '2026_12_03_165509_add_connectivity_state_to_desktop_activity_intervals_table')
            ->count());
        self::assertSame(1, (int) $db->table('migrations')
            ->where('migration', '2026_12_10_090000_add_client_end_reason_to_desktop_activity_intervals_table')
            ->count());
        self::assertSame(1, (int) $db->scalar(
            "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'desktop_activity_intervals' AND column_name = 'connectivity_state' AND column_type LIKE '%connected%offline%unknown%' AND column_default = 'unknown'",
        ));
        self::assertSame(1, (int) $db->scalar(
            "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'desktop_activity_intervals' AND column_name = 'client_end_reason' AND data_type = 'varchar' AND character_maximum_length = 64 AND is_nullable = 'YES'",
        ));

        $tables = $db->select(
            "SELECT table_name AS table_name, engine AS engine_name, table_collation AS table_collation FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('desktop_devices', 'desktop_activity_intervals') ORDER BY table_name",
        );
        self::assertCount(2, $tables);
        foreach ($tables as $table) {
            self::assertSame('InnoDB', $table->engine_name);
            self::assertSame('utf8mb4_unicode_ci', $table->table_collation);
        }

        self::assertSame(3, (int) $db->scalar(
            "SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name IN ('desktop_devices', 'desktop_activity_intervals') AND constraint_type = 'CHECK' AND enforced = 'YES'",
        ));
        self::assertSame(9, (int) $db->scalar(
            "SELECT COUNT(DISTINCT CONCAT(table_name, ':', constraint_name)) FROM information_schema.key_column_usage WHERE constraint_schema = DATABASE() AND table_name IN ('desktop_devices', 'desktop_activity_intervals') AND referenced_table_name IS NOT NULL",
        ));
        self::assertSame(13, (int) $db->scalar(
            "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name IN ('desktop_devices', 'desktop_activity_intervals') AND data_type IN ('datetime', 'timestamp') AND datetime_precision = 6",
        ));
        self::assertSame('InnoDB', (string) $db->scalar('SELECT @@global.default_storage_engine'));

        $grants = $db->select('SHOW GRANTS');
        self::assertCount(2, $grants);
        self::assertStringContainsString('USAGE ON *.*', $grants[0]->{'Grants for eev_test_runner@127.0.0.1'});
        self::assertStringContainsString('eev_workforce_test`.*', $grants[1]->{'Grants for eev_test_runner@127.0.0.1'});
    }
}
