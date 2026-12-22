# deploy/ — production worker, scheduler, backup config

Copy-ready config for the Hostinger VPS (final production). Use it
with `.env.production.example` in the project root: fill the server
secrets there, install the queue worker and scheduler below, then
run migrations and clear the config cache.

| File | What | Install |
|---|---|---|
| `eev-queue.service` | systemd unit for `queue:work` | `/etc/systemd/system/`, edit user/path, `systemctl enable --now eev-queue` |
| `eev-queue.supervisor.conf` | Supervisor alternative (use one, not both) | `/etc/supervisor/conf.d/eev-queue.conf`, `supervisorctl reread && supervisorctl update` |
| `nginx-eev.conf` | Nginx server block for `https://hrms.e2vllp.com` (HTTP→HTTPS, docroot `public/`, SPA/API routing mirroring `docker/apache-hrms.conf`) | `/etc/nginx/sites-available/hrms.e2vllp.com`, fix CHANGE paths, `nginx -t`, reload |
| `eev-scheduler.cron` | every-minute `schedule:run` + daily DB backup | PHP user's crontab (adjust path) |
| `../scripts/backup-database.sh` | mysqldump → gzip + SHA-256 + retention prune | run by the cron line above; credentials from env only |
| `../scripts/restore-database.sh` | guarded restore into a pre-created database | manual, restore-test / disaster recovery only |

One placeholder app root everywhere: **`/var/www/html`** (nginx docroot
`/var/www/html/public`, queue/cron working directory `/var/www/html`).
If the real install path differs, change it in ALL of nginx, queue and
cron together — fixing only one leaves the others pointing nowhere.

Invariants that must not drift:

- Worker `--timeout=60` < queue `retry_after` (default 90s,
  `DB_QUEUE_RETRY_AFTER`). Reversing this double-executes jobs.
  Longest job-level timeout is 75s (`SyncEmployeeDriveItem`,
  overrides the worker flag; per-call Drive HTTP capped at 30s in
  `config/google-drive.php`): invariant http 30 < job 75 <
  stop-grace 80 < retry_after 90.
- `QUEUE_CONNECTION=database`, `SESSION_DRIVER=database`,
  `CACHE_STORE=database`, `SESSION_LIFETIME=480`,
  `SESSION_EXPIRE_ON_CLOSE=false` in the production `.env`
  (see `.env.production.example`). The Docker entrypoint warns
  loudly on `file` sessions/cache and on a missing Hostinger mail
  token.
- After every deploy: `php artisan queue:restart`, and confirm the
  scheduler log (`storage/logs/scheduler.log`) is advancing.
- Monitor `failed_jobs`: a growing count is an incident.
  `php artisan hrms:production-check` reports it.
