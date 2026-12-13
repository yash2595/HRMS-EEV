[CmdletBinding()]
param(
    [string]$InterfaceAlias = 'Wi-Fi',
    [switch]$TrustRootHere,
    [switch]$OpenLanFirewall,
    [switch]$RestartReviewServices,
    [switch]$RestoreLanSetup,
    [switch]$StopLanPortal
)

$ErrorActionPreference = 'Stop'
$repositoryPath = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..'))
$reviewRoot = Join-Path $env:LOCALAPPDATA 'EEV-Workforce-Review-MySQL-8.4.13'
$secretRoot = Join-Path $reviewRoot 'secrets'
$tlsRoot = Join-Path $reviewRoot 'lan-tls'
$startReview = Join-Path $secretRoot 'Start-EevReviewApp.ps1'
$firewallStatePath = Join-Path $tlsRoot 'firewall-state.json'
$port = 5175

if ($OpenLanFirewall -or $RestoreLanSetup) {
    $principal = [Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()
    if (!$principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
        throw 'Run this LAN firewall operation from an elevated PowerShell window.'
    }
}

if ($RestoreLanSetup) {
    if (!(Test-Path -LiteralPath $firewallStatePath -PathType Leaf)) { throw 'No saved LAN firewall state was found.' }
    $firewallState = Get-Content -LiteralPath $firewallStatePath -Raw | ConvertFrom-Json
    $viteProcesses = Get-CimInstance Win32_Process | Where-Object {
        $_.Name -eq 'node.exe' -and $_.CommandLine -like "*$repositoryPath*" -and $_.CommandLine -match 'vite.*5175'
    }
    foreach ($process in $viteProcesses) { Stop-Process -Id $process.ProcessId -Force -ErrorAction SilentlyContinue }
    $deadline = (Get-Date).AddSeconds(10)
    do {
        $listener = Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue
        if (!$listener) { break }
        Start-Sleep -Milliseconds 250
    } while ((Get-Date) -lt $deadline)
    if ($listener) { throw 'LAN portal is still listening; firewall rules were left in place.' }

    Get-NetFirewallRule -DisplayName $firewallState.RuleDisplayName -ErrorAction SilentlyContinue |
        Remove-NetFirewallRule -ErrorAction Stop
    foreach ($ruleName in @($firewallState.DisabledRuleNames)) {
        Set-NetFirewallRule -Name $ruleName -Enabled True -ErrorAction Stop
    }
    if ($firewallState.RootTrusted -and $firewallState.RootThumbprint) {
        Get-ChildItem Cert:\CurrentUser\Root | Where-Object Thumbprint -eq $firewallState.RootThumbprint |
            Remove-Item -Force -ErrorAction SilentlyContinue
    }
    Remove-Item -LiteralPath $firewallStatePath -Force
    [pscustomobject]@{ PortalStopped = $true; FirewallRulesRestored = $true; TemporaryRootTrustRemoved = [bool]$firewallState.RootTrusted }
    return
}

if ($StopLanPortal) {
    $viteProcesses = Get-CimInstance Win32_Process | Where-Object {
        $_.Name -eq 'node.exe' -and $_.CommandLine -like "*$repositoryPath*" -and $_.CommandLine -match 'vite.*5175'
    }
    foreach ($process in $viteProcesses) { Stop-Process -Id $process.ProcessId -Force -ErrorAction SilentlyContinue }
    $deadline = (Get-Date).AddSeconds(10)
    do {
        $listener = Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue
        if (!$listener) { break }
        Start-Sleep -Milliseconds 250
    } while ((Get-Date) -lt $deadline)
    if ($listener) { throw 'LAN portal is still listening.' }
    $rootPath = Join-Path $tlsRoot 'review-root.cer'
    $rootTrustedRemoved = $false
    if (Test-Path -LiteralPath $rootPath) {
        $rootCert = [Security.Cryptography.X509Certificates.X509Certificate2]::new($rootPath)
        $trustedRoot = Get-ChildItem Cert:\CurrentUser\Root -ErrorAction SilentlyContinue | Where-Object Thumbprint -eq $rootCert.Thumbprint
        if ($trustedRoot) {
            $trustedRoot | Remove-Item -Force -ErrorAction SilentlyContinue
            $rootTrustedRemoved = $true
        }
    }
    [pscustomobject]@{ PortalStopped = $true; TemporaryRootTrustRemoved = $rootTrustedRemoved }
    return
}

if (!(Test-Path -LiteralPath $startReview -PathType Leaf)) { throw 'The private local review launcher is missing.' }
$network = Get-NetIPConfiguration -InterfaceAlias $InterfaceAlias -ErrorAction Stop | Where-Object { $_.NetAdapter.Status -eq 'Up' -and $_.IPv4Address } | Select-Object -First 1
if (!$network) { throw "No active IPv4 address found on $InterfaceAlias." }
$address = [Net.IPAddress]::Parse($network.IPv4Address.IPAddress)
$bytes = $address.GetAddressBytes()
$private = ($bytes[0] -eq 10) -or ($bytes[0] -eq 172 -and $bytes[1] -ge 16 -and $bytes[1] -le 31) -or ($bytes[0] -eq 192 -and $bytes[1] -eq 168)
if (!$private) { throw 'LAN review mode only accepts a private RFC1918 IPv4 address.' }
$prefix = [int]$network.IPv4Address.PrefixLength
$mask = [uint32]::MaxValue -shl (32 - $prefix)
$ipValue = ([uint32]$bytes[0] -shl 24) -bor ([uint32]$bytes[1] -shl 16) -bor ([uint32]$bytes[2] -shl 8) -bor [uint32]$bytes[3]
$networkValue = $ipValue -band $mask
$remoteCidr = '{0}.{1}.{2}.{3}/{4}' -f (($networkValue -shr 24) -band 255), (($networkValue -shr 16) -band 255), (($networkValue -shr 8) -band 255), ($networkValue -band 255), $prefix
if ($OpenLanFirewall -and (Test-Path -LiteralPath $firewallStatePath)) { throw 'A temporary LAN setup is already active. Restore it with -RestoreLanSetup first.' }
$ruleName = "EEV Workforce local review HTTPS $remoteCidr"
if ($OpenLanFirewall -and (Get-NetFirewallRule -DisplayName $ruleName -ErrorAction SilentlyContinue)) {
    throw 'The temporary LAN firewall rule already exists without a saved restore state.'
}

New-Item -ItemType Directory -Path $tlsRoot -Force | Out-Null
$caSubject = 'CN=EEV Local Review Wi-Fi Test Root'
$ca = Get-ChildItem Cert:\CurrentUser\My | Where-Object { $_.Subject -eq $caSubject -and $_.NotAfter -gt (Get-Date).AddDays(2) -and $_.HasPrivateKey } | Select-Object -First 1
if (!$ca) {
    $ca = New-SelfSignedCertificate -Type Custom -Subject $caSubject -KeyAlgorithm RSA -KeyLength 3072 -HashAlgorithm SHA256 `
        -KeyUsageProperty Sign -KeyUsage CertSign, CRLSign -KeyExportPolicy NonExportable `
        -TextExtension @('2.5.29.19={critical}{text}CA=true') -CertStoreLocation Cert:\CurrentUser\My -NotAfter (Get-Date).AddDays(14)
}
$leafSubject = "CN=$($address.IPAddressToString)"
$leaf = Get-ChildItem Cert:\CurrentUser\My | Where-Object { $_.Subject -eq $leafSubject -and $_.NotAfter -gt (Get-Date).AddDays(1) -and $_.HasPrivateKey } | Select-Object -First 1
if (!$leaf) {
    $leaf = New-SelfSignedCertificate -Type Custom -Subject $leafSubject -Signer $ca -KeyAlgorithm RSA -KeyLength 2048 -HashAlgorithm SHA256 `
        -KeyUsageProperty All -KeyUsage DigitalSignature, KeyEncipherment -KeyExportPolicy Exportable `
        -TextExtension @("2.5.29.17={text}IPAddress=$($address.IPAddressToString)&DNS=localhost", '2.5.29.37={text}1.3.6.1.5.5.7.3.1', '2.5.29.19={critical}{text}CA=false') `
        -CertStoreLocation Cert:\CurrentUser\My -NotAfter (Get-Date).AddDays(14)
}
$pfxPath = Join-Path $tlsRoot 'review-server.pfx'
$passPath = Join-Path $tlsRoot 'review-server.pass.dpapi'
$caPath = Join-Path $tlsRoot 'review-root.cer'
if (-not ('System.Security.Cryptography.ProtectedData' -as [type])) {
    try { Add-Type -AssemblyName System.Security.Cryptography.ProtectedData -ErrorAction Stop }
    catch { Add-Type -AssemblyName System.Security -ErrorAction Stop }
}
$protectionScope = [Security.Cryptography.DataProtectionScope]::CurrentUser
if (!(Test-Path $passPath)) {
    $randomBytes = New-Object byte[] 32
    $randomGenerator = [Security.Cryptography.RandomNumberGenerator]::Create()
    try { $randomGenerator.GetBytes($randomBytes) } finally { $randomGenerator.Dispose() }
    $pass = [BitConverter]::ToString($randomBytes).Replace('-', '').ToLowerInvariant()
    [Array]::Clear($randomBytes, 0, $randomBytes.Length)
    $passBytes = [Text.Encoding]::UTF8.GetBytes($pass)
    $protectedPass = [Security.Cryptography.ProtectedData]::Protect($passBytes, $null, $protectionScope)
    [IO.File]::WriteAllBytes($passPath, $protectedPass)
    [Array]::Clear($passBytes, 0, $passBytes.Length)
} else {
    $protectedPass = [IO.File]::ReadAllBytes($passPath)
    $passBytes = [Security.Cryptography.ProtectedData]::Unprotect($protectedPass, $null, $protectionScope)
    $pass = [Text.Encoding]::UTF8.GetString($passBytes)
    [Array]::Clear($passBytes, 0, $passBytes.Length)
}
$pfxBytes = $leaf.Export([Security.Cryptography.X509Certificates.X509ContentType]::Pfx, $pass)
[IO.File]::WriteAllBytes($pfxPath, $pfxBytes)
[Array]::Clear($pfxBytes, 0, $pfxBytes.Length)
[IO.File]::WriteAllBytes($caPath, $ca.Export([Security.Cryptography.X509Certificates.X509ContentType]::Cert))
$distributionCert = Join-Path $repositoryPath 'desktop\dist\EEV-Workforce-Review-LAN-Root.cer'
Copy-Item -LiteralPath $caPath -Destination $distributionCert -Force

$broadNodeRules = @()
try {
    if ($OpenLanFirewall) {
    $nodePath = (Get-Command node.exe -ErrorAction Stop).Source
    $nodePath = [IO.Path]::GetFullPath($nodePath)
    $broadNodeRules = @(
        Get-NetFirewallRule -PolicyStore ActiveStore -Direction Inbound -Action Allow -Enabled True -ErrorAction SilentlyContinue |
            Where-Object {
                $rule = $_
                $app = Get-NetFirewallApplicationFilter -AssociatedNetFirewallRule $rule -ErrorAction SilentlyContinue
                $ports = Get-NetFirewallPortFilter -AssociatedNetFirewallRule $rule -ErrorAction SilentlyContinue
                $addresses = Get-NetFirewallAddressFilter -AssociatedNetFirewallRule $rule -ErrorAction SilentlyContinue
                $profiles = @($rule.Profile | ForEach-Object { "$_" })
                $program = [string]$app.Program
                $sameProgram = $false
                if ($program -and $program -ne 'Any') {
                    try { $sameProgram = [string]::Equals([IO.Path]::GetFullPath($program), $nodePath, [StringComparison]::OrdinalIgnoreCase) } catch { $sameProgram = $false }
                }
                $sameProgram -and ($profiles -contains 'Any' -or $profiles -contains 'Public') `
                    -and (@($ports.LocalPort) -contains 'Any') -and (@($addresses.RemoteAddress) -contains 'Any')
            }
    )
    $disabledNames = @($broadNodeRules | ForEach-Object { $_.Name })
    $firewallState = [ordered]@{
        RuleDisplayName = $ruleName
        DisabledRuleNames = $disabledNames
        RootThumbprint = $ca.Thumbprint
        RootTrusted = [bool]$TrustRootHere
        WifiAddress = $address.IPAddressToString
        RemoteCidr = $remoteCidr
    }
    $firewallState | ConvertTo-Json -Depth 4 | Set-Content -LiteralPath $firewallStatePath -Encoding ascii
    foreach ($firewallRule in $broadNodeRules) {
        Set-NetFirewallRule -Name $firewallRule.Name -Enabled False -ErrorAction Stop
    }
    New-NetFirewallRule -DisplayName $ruleName -Direction Inbound -Action Allow -Protocol TCP -LocalPort $port `
        -LocalAddress $address.IPAddressToString -RemoteAddress $remoteCidr -Profile Public -Program $nodePath `
        -Description 'Temporary EEV review portal, limited to this Wi-Fi IP and subnet.' | Out-Null
    }
    if ($TrustRootHere) {
        $rootStore = [System.Security.Cryptography.X509Certificates.X509Store]::new('Root', 'CurrentUser')
        $rootStore.Open('ReadWrite')
        try { $rootStore.Add($ca) } finally { $rootStore.Close() }
    }
} catch {
    if ($OpenLanFirewall -and (Test-Path -LiteralPath $firewallStatePath)) {
        Get-NetFirewallRule -DisplayName $ruleName -ErrorAction SilentlyContinue |
            Remove-NetFirewallRule -ErrorAction SilentlyContinue
        $savedState = Get-Content -LiteralPath $firewallStatePath -Raw | ConvertFrom-Json
        foreach ($disabledRuleName in @($savedState.DisabledRuleNames)) {
            Set-NetFirewallRule -Name $disabledRuleName -Enabled True -ErrorAction SilentlyContinue
        }
        Remove-Item -LiteralPath $firewallStatePath -Force -ErrorAction SilentlyContinue
    }
    if ($TrustRootHere) {
        Get-ChildItem Cert:\CurrentUser\Root -ErrorAction SilentlyContinue | Where-Object Thumbprint -eq $ca.Thumbprint |
            Remove-Item -Force -ErrorAction SilentlyContinue
    }
    throw
}

$origin = "https://$($address.IPAddressToString):$port"
$apiPort = 8001
$occupiedReviewPorts = @(Get-NetTCPConnection -State Listen -ErrorAction SilentlyContinue |
    Where-Object { $_.LocalPort -in @($port, $apiPort) })
if ($occupiedReviewPorts.Count -gt 0 -and !$RestartReviewServices) {
    $busyPorts = ($occupiedReviewPorts.LocalPort | Sort-Object -Unique) -join ', '
    throw "Review service port(s) $busyPorts are already in use. Pass -RestartReviewServices to restart the local review services."
}
if ($RestartReviewServices) {
    $processes = @(Get-CimInstance Win32_Process)
    $viteProcesses = $processes | Where-Object {
        $_.Name -eq 'node.exe' -and $_.CommandLine -like "*$repositoryPath*" -and
        $_.CommandLine -match 'vite.*--port 5175'
    }
    foreach ($process in $viteProcesses) { Stop-Process -Id $process.ProcessId -Force -ErrorAction SilentlyContinue }

    $reviewApiProcesses = $processes | Where-Object {
        $_.Name -eq 'php.exe' -and (
            ($_.CommandLine -match 'artisan serve --host=127\.0\.0\.1 --port=8001') -or
            ($_.CommandLine -like "*$repositoryPath*" -and $_.CommandLine -match 'server\.php')
        )
    }
    foreach ($process in $reviewApiProcesses) { Stop-Process -Id $process.ProcessId -Force -ErrorAction SilentlyContinue }

    $deadline = (Get-Date).AddSeconds(10)
    do {
        $remainingListeners = Get-NetTCPConnection -State Listen -ErrorAction SilentlyContinue |
            Where-Object { $_.LocalPort -in @($port, $apiPort) }
        if (!$remainingListeners) { break }
        Start-Sleep -Milliseconds 250
    } while ((Get-Date) -lt $deadline)
    if ($remainingListeners) {
        $busyPorts = ($remainingListeners.LocalPort | Sort-Object -Unique) -join ', '
        throw "Review service port(s) $busyPorts are still listening after the targeted restart."
    }
}

$environmentNames = @(
    'EEV_REVIEW_PUBLIC_ORIGIN', 'EEV_REVIEW_LAN_BIND', 'EEV_REVIEW_LAN_HOST',
    'EEV_VITE_HTTPS_PFX_PATH', 'EEV_VITE_HTTPS_PFX_PASSPHRASE', 'EEV_API_BASE_URL', 'EEV_DESKTOP_BUILD_MODE'
)
$previousEnvironment = @{}
foreach ($name in $environmentNames) { $previousEnvironment[$name] = [Environment]::GetEnvironmentVariable($name, 'Process') }
try {
    [Environment]::SetEnvironmentVariable('EEV_REVIEW_PUBLIC_ORIGIN', $origin, 'Process')
    [Environment]::SetEnvironmentVariable('EEV_REVIEW_LAN_BIND', 'true', 'Process')
    [Environment]::SetEnvironmentVariable('EEV_REVIEW_LAN_HOST', $address.IPAddressToString, 'Process')
    [Environment]::SetEnvironmentVariable('EEV_VITE_HTTPS_PFX_PATH', $pfxPath, 'Process')
    [Environment]::SetEnvironmentVariable('EEV_VITE_HTTPS_PFX_PASSPHRASE', $pass, 'Process')
    [Environment]::SetEnvironmentVariable('EEV_API_BASE_URL', $origin, 'Process')
    [Environment]::SetEnvironmentVariable('EEV_DESKTOP_BUILD_MODE', 'review', 'Process')
    & $startReview -RepositoryPath $repositoryPath
    if ($LASTEXITCODE -ne 0) { throw 'Review application failed to start in LAN HTTPS mode.' }
} catch {
    if ($OpenLanFirewall -and (Test-Path -LiteralPath $firewallStatePath)) {
        & $PSCommandPath -RestoreLanSetup
    }
    throw
} finally {
    foreach ($name in $environmentNames) {
        [Environment]::SetEnvironmentVariable($name, $previousEnvironment[$name], 'Process')
    }
}

[pscustomobject]@{
    Portal = $origin
    Api = "$origin/api"
    WifiSubnet = $remoteCidr
    RootCertificate = $distributionCert
    RootTrustedOnThisDevice = [bool]$TrustRootHere
    FirewallRuleCreated = [bool](Get-NetFirewallRule -DisplayName $ruleName -ErrorAction SilentlyContinue)
    BroadNodeRulesTemporarilyDisabled = [bool]($OpenLanFirewall -and $broadNodeRules.Count -gt 0)
    CloudflareOrPublicTunnel = 'Not used'
    NextStep = 'Install the public root certificate on every test device before opening the HTTPS portal or Electron app. Stop with -StopLanPortal, then run Set-EevReviewLanFirewall.ps1 -Restore as Administrator after testing.'
}
