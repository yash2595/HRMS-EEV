param(
    [Parameter(Mandatory = $true)][string]$PhpBinary,
    [Parameter(Mandatory = $true)][string]$MySqlBaseDirectory,
    [string]$OpenSslBinary = 'openssl.exe',
    [string]$TestFilter = '',
    [switch]$KeepData
)

$ErrorActionPreference = 'Stop'
$repoRoot = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..'))
$mysqlRoot = (Resolve-Path -LiteralPath $MySqlBaseDirectory).Path
$php = (Resolve-Path -LiteralPath $PhpBinary).Path
$mysqld = Join-Path $mysqlRoot 'bin\mysqld.exe'
$mysqladmin = Join-Path $mysqlRoot 'bin\mysqladmin.exe'
$openssl = (Get-Command $OpenSslBinary -ErrorAction Stop).Source
$testRoot = [IO.Path]::GetFullPath((Join-Path $env:LOCALAPPDATA 'EEV-Workforce-MySQL-8.4.13.1'))
$runDirectory = Join-Path $testRoot ('run-' + [Guid]::NewGuid().ToString('N'))
$tlsDirectory = Join-Path $testRoot 'tls'
$caPath = Join-Path $tlsDirectory 'ca.pem'
$serverProcess = $null
$mutex = [Threading.Mutex]::new($false, 'Local\EEV-Workforce-MySQL-Integration-Test')
$hasLock = $false
$testExitCode = 1
$environmentNames = @(
    'APP_ENV', 'APP_KEY', 'APP_MAINTENANCE_DRIVER', 'BCRYPT_ROUNDS', 'BROADCAST_CONNECTION',
    'DB_CONNECTION', 'DB_DATABASE', 'DB_URL', 'CACHE_STORE', 'PULSE_ENABLED', 'TELESCOPE_ENABLED',
    'NIGHTWATCH_ENABLED', 'SESSION_DRIVER',
    'QUEUE_CONNECTION', 'MAIL_MAILER', 'ORG_TEST_DB_HOST', 'ORG_TEST_DB_PORT', 'ORG_TEST_DB_DATABASE',
    'ORG_TEST_DB_USERNAME', 'ORG_TEST_DB_PASSWORD', 'ORG_TEST_DB_SSL_CA', 'EEV_TEST_ADMIN_PASSWORD'
)
$previousEnvironment = @{}

function Invoke-CheckedNative([string]$Executable, [string[]]$NativeArguments, [string]$LogPath) {
    & $Executable @NativeArguments *> $LogPath
    if ($LASTEXITCODE -ne 0) { throw "Native command failed: $Executable. See $LogPath" }
}

try {
    $hasLock = $mutex.WaitOne(0)
    if (!$hasLock) { throw 'Another isolated MySQL test run is already active.' }
    if (Test-Path -LiteralPath (Join-Path $repoRoot 'bootstrap/cache/config.php')) {
        throw 'Cached application configuration must be cleared before an isolated test run.'
    }
    if (!(Test-Path -LiteralPath (Join-Path $repoRoot 'vendor/autoload.php'))) { throw 'Install the locked Composer dependencies before running tests.' }
    $version = & $mysqld --no-defaults --version
    if ($LASTEXITCODE -ne 0 -or $version -notmatch '\b8\.4\.13\b') { throw 'MySQL 8.4.13 (Windows package 8.4.13.1) is required.' }
    $probe = [Net.Sockets.TcpClient]::new()
    try {
        $open = $probe.ConnectAsync('127.0.0.1', 13318)
        try { [void]$open.Wait(500) } catch { }
        if ($probe.Connected) { throw 'Port 13318 is occupied; refusing to use or stop an existing server.' }
    } finally { $probe.Dispose() }

    New-Item -ItemType Directory -Path $runDirectory -Force | Out-Null
    New-Item -ItemType Directory -Path $tlsDirectory -Force | Out-Null
    $dataDirectory = Join-Path $runDirectory 'data'
    New-Item -ItemType Directory -Path $dataDirectory | Out-Null
    $adminPassword = [Convert]::ToHexString([Security.Cryptography.RandomNumberGenerator]::GetBytes(32))
    $runnerPassword = [Convert]::ToHexString([Security.Cryptography.RandomNumberGenerator]::GetBytes(32))
    $rootPassword = [Convert]::ToHexString([Security.Cryptography.RandomNumberGenerator]::GetBytes(32))
    $caKey = Join-Path $runDirectory 'ca-key.pem'
    $serverKey = Join-Path $runDirectory 'server-key.pem'
    $serverCsr = Join-Path $runDirectory 'server.csr'
    $serverCert = Join-Path $runDirectory 'server-cert.pem'
    $extensions = Join-Path $runDirectory 'server-extensions.cnf'
    Set-Content -LiteralPath $extensions -Encoding ascii -Value @'
basicConstraints=critical,CA:FALSE
keyUsage=critical,digitalSignature,keyEncipherment
extendedKeyUsage=serverAuth
subjectAltName=IP:127.0.0.1,DNS:localhost
'@
    Invoke-CheckedNative $openssl @('req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '2', '-keyout', $caKey, '-out', $caPath, '-subj', '/CN=EEV Isolated Test CA', '-addext', 'basicConstraints=critical,CA:TRUE') (Join-Path $runDirectory 'ca-generation.log')
    Invoke-CheckedNative $openssl @('req', '-newkey', 'rsa:2048', '-nodes', '-keyout', $serverKey, '-out', $serverCsr, '-subj', '/CN=localhost') (Join-Path $runDirectory 'csr-generation.log')
    Invoke-CheckedNative $openssl @('x509', '-req', '-in', $serverCsr, '-CA', $caPath, '-CAkey', $caKey, '-set_serial', '1', '-days', '2', '-out', $serverCert, '-extfile', $extensions) (Join-Path $runDirectory 'certificate-generation.log')

    $initializationLog = Join-Path $runDirectory 'initialization.log'
    Invoke-CheckedNative $mysqld @('--no-defaults', '--initialize-insecure', "--basedir=$mysqlRoot", "--datadir=$dataDirectory", '--console') $initializationLog
    $initFile = Join-Path $runDirectory 'bootstrap.sql'
    Set-Content -LiteralPath $initFile -Encoding ascii -Value @"
ALTER USER 'root'@'localhost' IDENTIFIED BY '$rootPassword';
CREATE DATABASE eev_workforce_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'eev_test_admin'@'127.0.0.1' IDENTIFIED BY '$adminPassword' REQUIRE SSL;
GRANT ALL PRIVILEGES ON eev_workforce_test.* TO 'eev_test_admin'@'127.0.0.1';
GRANT SHUTDOWN ON *.* TO 'eev_test_admin'@'127.0.0.1';
CREATE USER 'eev_test_runner'@'127.0.0.1' IDENTIFIED BY '$runnerPassword' REQUIRE SSL;
GRANT SELECT, INSERT, UPDATE, DELETE ON eev_workforce_test.* TO 'eev_test_runner'@'127.0.0.1';
"@
    $configFile = Join-Path $runDirectory 'my.ini'
    $serverLog = Join-Path $runDirectory 'mysql-error.log'
    Set-Content -LiteralPath $configFile -Encoding ascii -Value @"
[mysqld]
basedir="$($mysqlRoot.Replace('\','/'))"
datadir="$($dataDirectory.Replace('\','/'))"
bind-address=127.0.0.1
port=13318
mysqlx=OFF
skip-name-resolve=ON
skip-log-bin
require-secure-transport=ON
ssl-ca="$($caPath.Replace('\','/'))"
ssl-cert="$($serverCert.Replace('\','/'))"
ssl-key="$($serverKey.Replace('\','/'))"
init-file="$($initFile.Replace('\','/'))"
log-error="$($serverLog.Replace('\','/'))"
max_connections=32
innodb_buffer_pool_size=64M
innodb_redo_log_capacity=64M
"@
    $clientConfig = Join-Path $runDirectory 'admin-client.ini'
    Set-Content -LiteralPath $clientConfig -Encoding ascii -Value @"
[client]
host=127.0.0.1
port=13318
protocol=tcp
user=eev_test_admin
password=$adminPassword
ssl-mode=VERIFY_IDENTITY
ssl-ca="$($caPath.Replace('\','/'))"
connect-timeout=3
"@
    $serverProcess = Start-Process -FilePath $mysqld -ArgumentList @("--defaults-file=`"$configFile`"", '--standalone', '--no-monitor') -WindowStyle Hidden -PassThru
    $ready = $false
    $deadline = [DateTime]::UtcNow.AddSeconds(60)
    while ([DateTime]::UtcNow -lt $deadline) {
        if ($serverProcess.HasExited) { throw "The isolated MySQL server exited; see $serverLog" }
        & $mysqladmin "--defaults-extra-file=$clientConfig" --connect-timeout=1 ping *> (Join-Path $runDirectory 'readiness.log')
        if ($LASTEXITCODE -eq 0) { $ready = $true; break }
        Start-Sleep -Milliseconds 250
    }
    if (!$ready) { throw "The isolated MySQL server did not become ready; see $serverLog" }
    Remove-Item -LiteralPath $initFile

    foreach ($name in $environmentNames) { $previousEnvironment[$name] = [Environment]::GetEnvironmentVariable($name, 'Process') }
    $settings = @{
        APP_ENV='testing'; APP_KEY=('base64:'+[Convert]::ToBase64String([Security.Cryptography.RandomNumberGenerator]::GetBytes(32)))
        APP_MAINTENANCE_DRIVER='file'; BCRYPT_ROUNDS='4'; BROADCAST_CONNECTION='null'
        DB_CONNECTION='sqlite'; DB_DATABASE=':memory:'; DB_URL=''; CACHE_STORE='array'; SESSION_DRIVER='array'
        PULSE_ENABLED='false'; TELESCOPE_ENABLED='false'; NIGHTWATCH_ENABLED='false'
        QUEUE_CONNECTION='sync'; MAIL_MAILER='array'; ORG_TEST_DB_HOST='127.0.0.1'; ORG_TEST_DB_PORT='13318'
        ORG_TEST_DB_DATABASE='eev_workforce_test'; ORG_TEST_DB_USERNAME='eev_test_runner'; ORG_TEST_DB_PASSWORD=$runnerPassword
        ORG_TEST_DB_SSL_CA=$caPath; EEV_TEST_ADMIN_PASSWORD=$adminPassword
    }
    foreach ($name in $settings.Keys) { [Environment]::SetEnvironmentVariable($name, $settings[$name], 'Process') }
    Push-Location $repoRoot
    try {
        $provisioningOutput = @(& $php (Join-Path $PSScriptRoot 'provision-isolated-mysql.php'))
        $provisioningExitCode = $LASTEXITCODE
        $provisioningOutput | Write-Output
        if ($provisioningExitCode -ne 0 -or $provisioningOutput -notcontains 'MySQL 8.4.13: isolated schema migrated over verified TLS.') {
            throw 'Isolated database provisioning failed or did not confirm successful completion.'
        }
        if ($env:EEV_TEST_EMPLOYMENT_MIGRATION_ROUNDTRIP -eq '1' -and $provisioningOutput -notcontains 'Employment migration down/up/down/up: synthetic history preserved; new fields nullable.') {
            throw 'The requested isolated migration round-trip did not complete.'
        }
        if ($env:EEV_TEST_DOCUMENT_MIGRATION_ROUNDTRIP -eq '1' -and $provisioningOutput -notcontains 'Employer-document migration down/up/down/up: legacy rows and storage metadata preserved.') {
            throw 'The requested isolated employer-document migration round-trip did not complete.'
        }
        if ($env:EEV_TEST_K03_06C_MIGRATION_ROUNDTRIP -eq '1' -and $provisioningOutput -notcontains 'K03.06C migration down/up/down/up: salary periods, same-month versions and rollback guards verified.') {
            throw 'The requested K03.06C isolated migration round-trip did not complete.'
        }
        # The test process receives only the DML account, never the provisioning credential.
        [Environment]::SetEnvironmentVariable('EEV_TEST_ADMIN_PASSWORD', $null, 'Process')
        $testArguments = @((Join-Path $repoRoot 'vendor/phpunit/phpunit/phpunit'), '--no-configuration', '--no-progress', 'tests')
        if ($TestFilter) { $testArguments += @('--filter', $TestFilter) }
        & $php @testArguments
        $testExitCode = $LASTEXITCODE
    } finally { Pop-Location }
} finally {
    if ($null -ne $serverProcess -and !$serverProcess.HasExited) {
        & $mysqladmin "--defaults-extra-file=$clientConfig" shutdown *> (Join-Path $runDirectory 'shutdown.log')
        if (!$serverProcess.WaitForExit(10000)) {
            # Only the process created above is eligible for fallback termination.
            Stop-Process -Id $serverProcess.Id -Force
            $serverProcess.WaitForExit()
        }
    }
    foreach ($name in $previousEnvironment.Keys) { [Environment]::SetEnvironmentVariable($name, $previousEnvironment[$name], 'Process') }
    foreach ($secretFile in @('bootstrap.sql','admin-client.ini','ca-key.pem','server-key.pem')) {
        $secretPath = Join-Path $runDirectory $secretFile
        if (Test-Path -LiteralPath $secretPath) { Remove-Item -LiteralPath $secretPath }
    }
    if (!$KeepData -and (Test-Path -LiteralPath $runDirectory)) {
        $resolvedRun = (Resolve-Path -LiteralPath $runDirectory).Path
        $expectedParent = [IO.Path]::GetFullPath($testRoot).TrimEnd('\')
        if ([IO.Path]::GetDirectoryName($resolvedRun) -ne $expectedParent -or [IO.Path]::GetFileName($resolvedRun) -notmatch '^run-[a-f0-9]{32}$') {
            throw 'Refusing to remove a path outside the generated isolated test run.'
        }
        Remove-Item -LiteralPath $resolvedRun -Recurse -Force
    }
    if ($hasLock) { $mutex.ReleaseMutex() }
    $mutex.Dispose()
}
exit $testExitCode
