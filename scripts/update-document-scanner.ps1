param(
    [Parameter(Mandatory = $true)][string]$RuntimeDirectory,
    [Parameter(Mandatory = $true)][string]$DatabaseDirectory
)

$ErrorActionPreference = 'Stop'
$runtimePath = (Resolve-Path -LiteralPath $RuntimeDirectory).Path
$databasePath = [IO.Path]::GetFullPath($DatabaseDirectory)
if ($databasePath -match '[\r\n"]') {
    throw 'The database path contains unsupported characters.'
}
$freshclam = Join-Path $runtimePath 'freshclam.exe'
if (!(Test-Path -LiteralPath $freshclam -PathType Leaf)) {
    throw 'Use an already verified official ClamAV runtime.'
}
New-Item -ItemType Directory -Path $databasePath -Force | Out-Null
# Dedicated updater configuration: no private documents are scanned or uploaded here.
$configFile = Join-Path $databasePath 'eev-freshclam.conf'
@(
    ('DatabaseDirectory "' + $databasePath + '"')
    'DatabaseMirror database.clamav.net'
    'ScriptedUpdates yes'
    'ConnectTimeout 20'
    'ReceiveTimeout 60'
    'MaxAttempts 2'
    'TestDatabases yes'
) | Set-Content -LiteralPath $configFile -Encoding ascii
& $freshclam "--config-file=$configFile" --quiet
if ($LASTEXITCODE -ne 0) {
    throw 'Official definition update failed. File operations remain protected by the scanner freshness check.'
}
Write-Output 'Official ClamAV definitions updated and tested.'
