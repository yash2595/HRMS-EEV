<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use PDO;
use Tests\TestCase;

class PasswordRecoveryConcurrencyTest extends TestCase
{
    public function test_independent_mysql_requests_consume_a_reset_token_once(): void
    {
        $settings = [
            'host' => getenv('ORG_TEST_DB_HOST') ?: null,
            'port' => getenv('ORG_TEST_DB_PORT') ?: null,
            'database' => getenv('ORG_TEST_DB_DATABASE') ?: null,
            'username' => getenv('ORG_TEST_DB_USERNAME') ?: null,
            'password' => getenv('ORG_TEST_DB_PASSWORD') ?: null,
            'ssl_ca' => getenv('ORG_TEST_DB_SSL_CA') ?: null,
        ];
        if (count(array_filter($settings, static fn ($value): bool => $value !== null)) === 0) {
            $this->markTestSkipped('Set ORG_TEST_DB_* values to run isolated MySQL concurrency coverage.');
        }
        $this->assertNotContains(null, $settings, 'The isolated MySQL concurrency test configuration is incomplete.');
        $this->assertSame('127.0.0.1', $settings['host']);
        $this->assertSame('13318', $settings['port']);
        $this->assertSame('eev_workforce_test', $settings['database']);
        $this->assertSame('eev_test_runner', $settings['username']);

        $connection = config('database.connections.mysql');
        $connection['host'] = $settings['host'];
        $connection['port'] = $settings['port'];
        $connection['database'] = $settings['database'];
        $connection['username'] = $settings['username'];
        $connection['password'] = $settings['password'];
        $connection['options'] = [
            PDO::MYSQL_ATTR_SSL_CA => $settings['ssl_ca'],
            PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
        ];
        config(['database.connections.recovery_test' => $connection]);
        $database = DB::connection('recovery_test');
        $identity = $database->selectOne('SELECT DATABASE() AS schema_name, CURRENT_USER() AS account_name');
        $this->assertSame('eev_workforce_test', $identity->schema_name);
        $this->assertSame('eev_test_runner@127.0.0.1', $identity->account_name);
        $this->assertNotEmpty($database->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value);

        $suffix = Str::lower(Str::random(12));
        $email = "recovery-{$suffix}@example.test";
        $userId = $departmentId = $designationId = null;
        $sessionId = "recovery-{$suffix}";

        try {
            $departmentId = $database->table('departments')->insertGetId([
                'code' => "RD-{$suffix}", 'name' => "Recovery {$suffix}", 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $designationId = $database->table('designations')->insertGetId([
                'department_id' => $departmentId, 'code' => "RG-{$suffix}", 'name' => 'Recovery test',
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $userId = $database->table('users')->insertGetId([
                'name' => 'Recovery test', 'email' => $email, 'password' => Hash::make('OldSecurePassword!123'),
                'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now('UTC'),
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $database->table('employees')->insert([
                'user_id' => $userId, 'designation_id' => $designationId, 'employee_number' => "RE-{$suffix}",
                'employment_started_at' => now('UTC')->toDateString(), 'status' => 'active',
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $database->table('sessions')->insert([
                'id' => $sessionId, 'user_id' => $userId, 'payload' => 'test', 'last_activity' => time(),
            ]);
            $database->table('personal_access_tokens')->insert([
                'tokenable_type' => User::class, 'tokenable_id' => $userId, 'name' => 'recovery-test',
                'token' => hash('sha256', Str::random(60)), 'abilities' => '["*"]',
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);

            config(['database.default' => 'recovery_test']);
            $user = User::query()->findOrFail($userId);
            $token = Password::broker()->createToken($user);
            $this->assertNotSame($token, $database->table('password_reset_tokens')->where('email', $email)->value('token'));

            $worker = <<<'PHP'
                require 'vendor/autoload.php';
                $app = require 'bootstrap/app.php';
                $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                if (getenv('ORG_TEST_DB_HOST') !== '127.0.0.1' || getenv('ORG_TEST_DB_PORT') !== '13318'
                    || getenv('ORG_TEST_DB_DATABASE') !== 'eev_workforce_test' || getenv('ORG_TEST_DB_USERNAME') !== 'eev_test_runner') {
                    exit(2);
                }
                $connection = config('database.connections.mysql');
                $connection['host'] = getenv('ORG_TEST_DB_HOST');
                $connection['port'] = getenv('ORG_TEST_DB_PORT');
                $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
                $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
                $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
                $connection['options'] = [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
                config(['database.default' => 'recovery_test', 'database.connections.recovery_test' => $connection,
                    'session.connection' => 'recovery_test', 'session.driver' => 'database']);
                $db = app('db')->connection('recovery_test');
                $identity = $db->selectOne('SELECT DATABASE() AS schema_name, CURRENT_USER() AS account_name');
                if ($identity->schema_name !== 'eev_workforce_test' || $identity->account_name !== 'eev_test_runner@127.0.0.1'
                    || empty($db->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value)) {
                    exit(3);
                }
                echo "READY\n";
                flush();
                fgets(STDIN);
                $request = Illuminate\Http\Request::create('/reset-password', 'POST', [
                    'email' => getenv('RECOVERY_TEST_EMAIL'), 'token' => getenv('RECOVERY_TEST_TOKEN'),
                    'password' => getenv('RECOVERY_TEST_PASSWORD'), 'password_confirmation' => getenv('RECOVERY_TEST_PASSWORD'),
                ], [], [], ['HTTP_ACCEPT' => 'application/json']);
                $response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);
                echo $response->getStatusCode();
                $app->make(Illuminate\Contracts\Http\Kernel::class)->terminate($request, $response);
                PHP;

            $environment = getenv();
            $this->assertIsArray($environment);
            $environment['RECOVERY_TEST_EMAIL'] = $email;
            $environment['RECOVERY_TEST_TOKEN'] = $token;
            $workers = [];
            foreach (['FirstSecurePassword!123', 'SecondSecurePassword!123'] as $password) {
                $environment['RECOVERY_TEST_PASSWORD'] = $password;
                $process = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $environment);
                $this->assertIsResource($process);
                $workers[] = [$process, $pipes, $password];
            }

            $ready = [];
            foreach ($workers as [, $pipes]) {
                stream_set_timeout($pipes[1], 15);
                $ready[] = trim((string) fgets($pipes[1]));
            }
            foreach ($workers as [, $pipes]) {
                fwrite($pipes[0], "go\n");
                fclose($pipes[0]);
            }

            $outcomes = [];
            foreach ($workers as $index => [$process, $pipes, $password]) {
                $this->assertSame('READY', $ready[$index], 'A reset worker did not connect to the verified isolated MySQL database.');
                $out = stream_get_contents($pipes[1]);
                $err = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $this->assertSame('', $err, 'A reset worker emitted an error.');
                $this->assertSame(0, proc_close($process), 'A reset worker failed.');
                $outcomes[$password] = trim($out);
            }

            $this->assertEqualsCanonicalizing(['200', '422'], array_values($outcomes));
            $environment['RECOVERY_TEST_PASSWORD'] = 'ReplaySecurePassword!123';
            $replay = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $replayPipes, base_path(), $environment);
            $this->assertIsResource($replay);
            stream_set_timeout($replayPipes[1], 15);
            $replayReady = trim((string) fgets($replayPipes[1]));
            fwrite($replayPipes[0], "go\n");
            fclose($replayPipes[0]);
            $replayOutcome = stream_get_contents($replayPipes[1]);
            $replayError = stream_get_contents($replayPipes[2]);
            fclose($replayPipes[1]);
            fclose($replayPipes[2]);
            $this->assertSame('READY', $replayReady, 'The replay worker did not connect to the verified isolated MySQL database.');
            $this->assertSame('', $replayError);
            $this->assertSame(0, proc_close($replay));
            $this->assertSame('422', trim($replayOutcome));
            $winner = array_search('200', $outcomes, true);
            $loser = array_search('422', $outcomes, true);
            $storedPassword = $database->table('users')->where('id', $userId)->value('password');
            $this->assertTrue(Hash::check($winner, $storedPassword));
            $this->assertFalse(Hash::check($loser, $storedPassword));
            $this->assertFalse(Hash::check('ReplaySecurePassword!123', $storedPassword));
            $this->assertSame(0, $database->table('password_reset_tokens')->where('email', $email)->count());
            $this->assertSame(0, $database->table('sessions')->where('id', $sessionId)->count());
            $this->assertSame(0, $database->table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $userId)->count());
        } finally {
            $database->table('sessions')->where('id', $sessionId)->delete();
            $database->table('password_reset_tokens')->where('email', $email)->delete();
            if ($userId !== null) {
                $database->table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $userId)->delete();
                $database->table('employees')->where('user_id', $userId)->delete();
                $database->table('users')->where('id', $userId)->delete();
            }
            if ($designationId !== null) {
                $database->table('designations')->where('id', $designationId)->delete();
            }
            if ($departmentId !== null) {
                $database->table('departments')->where('id', $departmentId)->delete();
            }
            config(['database.default' => 'sqlite']);
            DB::purge('recovery_test');
        }
    }
}
