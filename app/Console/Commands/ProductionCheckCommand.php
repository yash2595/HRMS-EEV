<?php

namespace App\Console\Commands;

use App\Support\HashingGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pre-flight / go-live checklist as a command (D — Worker D production
 * blockers; built Dec 2026, Worker J).
 *
 * Run on the deployed server (Render web/worker shell) before go-live
 * and after every deploy:
 *
 *   php artisan hrms:production-check
 *
 * Each check reports PASS / WARN / FAIL. Exit 0 only when nothing
 * FAILs; WARNs are items a human must confirm in the Render/Aiven
 * consoles (the app cannot see them from inside: queue-worker process,
 * Render Cron Job, Aiven backup retention).
 *
 * No secrets are printed or transmitted: the SMTP check only opens a
 * TCP connection to the configured host:port (presence/reachability),
 * never authenticates; passwords are never read.
 */
class ProductionCheckCommand extends Command
{
    protected $signature = 'hrms:production-check {--json : Print machine-readable JSON instead of the table}';

    protected $description = 'Check production readiness: env, queue, storage disk, SMTP reachability, cert, audit chain.';

    /** @var list<array{check: string, status: string, detail: string}> */
    private array $results = [];

    public function handle(): int
    {
        $this->checkEnvironment();
        $this->checkDatabase();
        $this->checkQueue();
        $this->checkStorageDisk();
        $this->checkSmtpReachability();
        $this->checkCertificate();
        $this->checkAuditChain();
        $this->checkManualItems();

        $failed = collect($this->results)->where('status', 'FAIL')->count();
        $warned = collect($this->results)->where('status', 'WARN')->count();

        if ($this->option('json')) {
            $this->line(json_encode([
                'failed' => $failed,
                'warned' => $warned,
                'checks' => $this->results,
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return $failed > 0 ? self::FAILURE : self::SUCCESS;
        }

        $this->table(['Check', 'Status', 'Detail'], array_map(
            static fn (array $row): array => [$row['check'], $row['status'], $row['detail']],
            $this->results,
        ));
        $this->info("hrms:production-check: {$failed} FAIL, {$warned} WARN.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function record(string $check, string $status, string $detail): void
    {
        $this->results[] = ['check' => $check, 'status' => $status, 'detail' => $detail];
    }

    private function checkEnvironment(): void
    {
        $env = (string) config('app.env');
        $debug = (bool) config('app.debug');

        if ($env !== 'production') {
            $this->record('env', 'WARN', "APP_ENV={$env} (production expected on Render).");
        } else {
            $this->record('env', 'PASS', 'APP_ENV=production.');
        }

        if ($debug) {
            $this->record('debug', 'FAIL', 'APP_DEBUG=true — stack traces and config leak on errors.');
        } else {
            $this->record('debug', 'PASS', 'APP_DEBUG=false.');
        }

        $url = (string) config('app.url');
        if (! str_starts_with($url, 'https://')) {
            $this->record('app-url', 'FAIL', "APP_URL={$url} — must be public HTTPS.");
        } else {
            $this->record('app-url', 'PASS', "APP_URL={$url}.");
        }

        $hashProblem = HashingGuard::problem();
        if ($hashProblem !== null) {
            $this->record('hash-driver', 'FAIL', $hashProblem);
        } else {
            $this->record('hash-driver', 'PASS', 'HASH_DRIVER='.(string) config('hashing.driver').' is supported by this PHP build.');
        }

        $loopback = filter_var(env('EEV_DESKTOP_ALLOW_LOOPBACK_HTTP', false), FILTER_VALIDATE_BOOLEAN);
        if ($loopback) {
            $this->record('desktop-loopback-http', 'FAIL', 'EEV_DESKTOP_ALLOW_LOOPBACK_HTTP=true — desktop TLS bypass is armed (H2).');
        } else {
            $this->record('desktop-loopback-http', 'PASS', 'Desktop loopback-HTTP bypass is off.');
        }
    }

    private function checkDatabase(): void
    {
        try {
            DB::connection()->getPdo();
            $this->record('database', 'PASS', 'DB connection OK ('.config('database.default').').');
        } catch (\Throwable $exception) {
            $this->record('database', 'FAIL', 'DB connection failed: '.$exception->getMessage());
        }
    }

    private function checkQueue(): void
    {
        if ((string) config('queue.default') !== 'database') {
            $this->record('queue-connection', 'FAIL', 'QUEUE_CONNECTION='.config('queue.default').' — must be database.');

            return;
        }
        $this->record('queue-connection', 'PASS', 'QUEUE_CONNECTION=database.');

        try {
            $pending = (int) DB::table('jobs')->count();
            $oldest = DB::table('jobs')->orderBy('created_at')->value('created_at');
            if ($pending === 0) {
                $this->record('queue-jobs', 'PASS', 'No pending jobs.');
            } else {
                $age = $oldest !== null ? (string) $oldest : 'unknown age';
                $this->record('queue-jobs', 'WARN', "{$pending} pending job(s), oldest {$age} — if the oldest is >10 min old the queue worker is not running.");
            }
            $failed = (int) DB::table('failed_jobs')->count();
            $this->record('queue-failed', $failed > 0 ? 'WARN' : 'PASS', $failed > 0 ? "{$failed} failed job(s) — inspect failed_jobs." : 'No failed jobs.');
        } catch (\Throwable $exception) {
            $this->record('queue-jobs', 'FAIL', 'jobs table unreadable: '.$exception->getMessage());
        }
    }

    private function checkStorageDisk(): void
    {
        $root = storage_path('app');
        $probe = $root.'/hrms-production-check-probe.txt';
        try {
            if (! is_dir($root) || ! is_writable($root)) {
                $this->record('storage-writable', 'FAIL', "storage/app is not writable ({$root}).");

                return;
            }
            $written = 'hrms:production-check '.now()->toIso8601String();
            file_put_contents($probe, $written);
            $readable = file_get_contents($probe) === $written;
            @unlink($probe);
            $this->record('storage-writable', $readable ? 'PASS' : 'FAIL', "storage/app is writable ({$root}).");
        } catch (\Throwable $exception) {
            $this->record('storage-writable', 'FAIL', 'storage/app write failed: '.$exception->getMessage());
        }

        $mount = $this->mountForPath($root);
        if ($mount === null) {
            $this->record('storage-persistence', 'WARN', 'Could not determine the mount for storage/app — confirm the Render persistent disk in the dashboard.');
        } elseif (str_contains($mount, 'overlay') || $mount === '/') {
            $this->record('storage-persistence', 'WARN', "storage/app sits on {$mount} (ephemeral container disk) — uploads will be lost on redeploy unless a Render persistent disk is mounted at /var/www/html/storage/app.");
        } else {
            $this->record('storage-persistence', 'PASS', "storage/app sits on {$mount}.");
        }
    }

    private function checkSmtpReachability(): void
    {
        $mailer = (string) config('mail.default');
        if ($mailer === 'log') {
            $this->record('smtp', 'FAIL', 'MAIL_MAILER=log — mail is discarded (production refuses log).');

            return;
        }
        if ($mailer === 'hostinger') {
            $this->record('smtp', 'PASS', 'MAIL_MAILER=hostinger (HTTPS API, no SMTP ports needed). Set HOSTINGER_MAIL_API_TOKEN.');

            return;
        }

        $host = (string) config('mail.mailers.smtp.host', '');
        $port = (int) config('mail.mailers.smtp.port', 0);
        if ($host === '' || $port <= 0) {
            $this->record('smtp', 'FAIL', "MAIL_MAILER={$mailer} but no SMTP host/port configured.");

            return;
        }

        // Presence only: TCP connect, no greeting read, no auth, no
        // credentials. A timeout/firewall shows up as FAIL here.
        $socket = @fsockopen($host, $port, $errno, $errstr, 5);
        if ($socket === false) {
            $this->record('smtp', 'FAIL', "Cannot reach SMTP {$host}:{$port} ({$errstr}). On Render Free, SMTP ports 465/587 are blocked — use a paid plan or MAIL_MAILER=hostinger.");
        } else {
            fclose($socket);
            $this->record('smtp', 'PASS', "SMTP {$host}:{$port} reachable (TCP connect only, no auth attempted).");
        }
    }

    private function checkCertificate(): void
    {
        $ca = (string) env('MYSQL_ATTR_SSL_CA', '');
        if ($ca === '') {
            $this->record('db-cert', 'WARN', 'MYSQL_ATTR_SSL_CA is empty — Aiven TLS CA is not configured.');

            return;
        }
        if (! is_readable($ca)) {
            $this->record('db-cert', 'FAIL', "MYSQL_ATTR_SSL_CA={$ca} is not readable.");

            return;
        }
        $this->record('db-cert', 'PASS', "Aiven CA readable at {$ca}.");
    }

    private function checkAuditChain(): void
    {
        try {
            $result = \App\Services\Employees\AuditHashChain::verify();
        } catch (\Throwable $exception) {
            $this->record('audit-chain', 'FAIL', 'Audit verification error: '.$exception->getMessage());

            return;
        }
        if ($result['missing_columns']) {
            $this->record('audit-chain', 'WARN', "Hash columns missing — {$result['checked']} row(s) unchained. Run migrations, then `audit:verify-hash-chain --backfill`.");
        } elseif ($result['broken'] !== []) {
            $this->record('audit-chain', 'FAIL', 'BROKEN chain at audit_logs id(s): '.implode(', ', $result['broken']).'.');
        } else {
            $this->record('audit-chain', 'PASS', "Chain OK: {$result['chained']} chained, {$result['unchained']} legacy unchained.");
        }
    }

    private function checkManualItems(): void
    {
        // These cannot be observed from inside the app; the check exists
        // so the go-live run prints the exact human steps every time.
        $this->record('queue-worker-process', 'WARN', 'MANUAL: confirm a Render Background Worker runs `php artisan queue:work --sleep=3 --tries=3` (same image + env as the web service).');
        $this->record('scheduler-cron', 'WARN', 'MANUAL: confirm a Render Cron Job `* * * * *` runs `php artisan schedule:run` (same env as the web service).');
        $this->record('backup', 'WARN', 'MANUAL: confirm Aiven backup retention + PITR for the hrms01 service and a snapshot taken before go-live (see docs/deployment-guide.md §2.5).');
    }

    private function mountForPath(string $path): ?string
    {
        $mounts = @file('/proc/mounts');
        if ($mounts === false) {
            return null;
        }
        $best = null;
        $bestLen = -1;
        foreach ($mounts as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (count($parts) < 2) {
                continue;
            }
            [$device, $mount] = [$parts[0], $parts[1]];
            $mount = str_replace('\\040', ' ', $mount);
            if (str_starts_with($path, rtrim($mount, '/').'/') || $path === $mount) {
                if (strlen($mount) > $bestLen) {
                    $bestLen = strlen($mount);
                    $best = $device.' on '.$mount;
                }
            }
        }

        return $best;
    }
}
