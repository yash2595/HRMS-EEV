[CmdletBinding()]
param(
    [string]$InterfaceAlias = 'Wi-Fi',
    [switch]$Restore
)

$ErrorActionPreference = 'Stop'
$port = 5175
$repositoryPath = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..'))
$stateRoot = Join-Path $env:ProgramData 'EEV-Workforce-LAN-Review'
$statePath = Join-Path $stateRoot 'firewall-state.json'
$principal = [Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()
if (!$principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw 'Run this firewall-only helper from an elevated PowerShell window.'
}

if ($Restore) {
    if (!(Test-Path -LiteralPath $statePath -PathType Leaf)) { throw 'No saved LAN firewall state was found.' }
    $state = Get-Content -LiteralPath $statePath -Raw | ConvertFrom-Json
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
    if ($listener) { throw 'Stop the LAN portal before restoring firewall rules; no rules were changed.' }

    Get-NetFirewallRule -DisplayName $state.RuleDisplayName -ErrorAction SilentlyContinue |
        Remove-NetFirewallRule -ErrorAction Stop
    foreach ($ruleName in @($state.DisabledRuleNames)) {
        Set-NetFirewallRule -Name $ruleName -Enabled True -ErrorAction Stop
    }
    Remove-Item -LiteralPath $statePath -Force
    [pscustomobject]@{ PortalStopped = $true; FirewallRulesRestored = $true; WiFiSubnet = $state.RemoteCidr }
    return
}

if (Test-Path -LiteralPath $statePath) { throw 'A LAN firewall setup is already active. Use -Restore first.' }
$network = Get-NetIPConfiguration -InterfaceAlias $InterfaceAlias -ErrorAction Stop |
    Where-Object { $_.NetAdapter.Status -eq 'Up' -and $_.IPv4Address } | Select-Object -First 1
if (!$network) { throw "No active IPv4 address found on $InterfaceAlias." }
$address = [Net.IPAddress]::Parse($network.IPv4Address.IPAddress)
$bytes = $address.GetAddressBytes()
$private = ($bytes[0] -eq 10) -or ($bytes[0] -eq 172 -and $bytes[1] -ge 16 -and $bytes[1] -le 31) -or
    ($bytes[0] -eq 192 -and $bytes[1] -eq 168)
if (!$private) { throw 'LAN review mode only accepts a private RFC1918 IPv4 address.' }
$prefix = [int]$network.IPv4Address.PrefixLength
$mask = [uint32]::MaxValue -shl (32 - $prefix)
$ipValue = ([uint32]$bytes[0] -shl 24) -bor ([uint32]$bytes[1] -shl 16) -bor ([uint32]$bytes[2] -shl 8) -bor [uint32]$bytes[3]
$networkValue = $ipValue -band $mask
$remoteCidr = '{0}.{1}.{2}.{3}/{4}' -f (($networkValue -shr 24) -band 255), (($networkValue -shr 16) -band 255), (($networkValue -shr 8) -band 255), ($networkValue -band 255), $prefix
$nodePath = [IO.Path]::GetFullPath((Get-Command node.exe -ErrorAction Stop).Source)
$ruleDisplayName = "EEV Workforce local review HTTPS $($address.IPAddressToString)"
if (Get-NetFirewallRule -DisplayName $ruleDisplayName -ErrorAction SilentlyContinue) {
    throw 'The LAN firewall rule already exists without saved restore state.'
}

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
                try { $sameProgram = [string]::Equals([IO.Path]::GetFullPath($program), $nodePath, [StringComparison]::OrdinalIgnoreCase) }
                catch { $sameProgram = $false }
            }
            $sameProgram -and ($profiles -contains 'Any' -or $profiles -contains 'Public') `
                -and (@($ports.LocalPort) -contains 'Any') -and (@($addresses.RemoteAddress) -contains 'Any')
        }
)
$disabledNames = @($broadNodeRules | ForEach-Object { $_.Name })
$state = [ordered]@{
    RuleDisplayName = $ruleDisplayName
    DisabledRuleNames = $disabledNames
    WifiAddress = $address.IPAddressToString
    RemoteCidr = $remoteCidr
    RepositoryPath = $repositoryPath
}
New-Item -ItemType Directory -Path $stateRoot -Force | Out-Null
$state | ConvertTo-Json -Depth 4 | Set-Content -LiteralPath $statePath -Encoding ascii
try {
    foreach ($rule in $broadNodeRules) { Set-NetFirewallRule -Name $rule.Name -Enabled False -ErrorAction Stop }
    New-NetFirewallRule -DisplayName $ruleDisplayName -Direction Inbound -Action Allow -Protocol TCP -LocalPort $port `
        -LocalAddress $address.IPAddressToString -RemoteAddress $remoteCidr -Profile Public -Program $nodePath `
        -Description 'Temporary EEV review portal, limited to this Wi-Fi IP and subnet.' | Out-Null
} catch {
    Get-NetFirewallRule -DisplayName $ruleDisplayName -ErrorAction SilentlyContinue |
        Remove-NetFirewallRule -ErrorAction SilentlyContinue
    foreach ($ruleName in $disabledNames) { Set-NetFirewallRule -Name $ruleName -Enabled True -ErrorAction SilentlyContinue }
    Remove-Item -LiteralPath $statePath -Force -ErrorAction SilentlyContinue
    throw
}

[pscustomobject]@{
    RuleDisplayName = $ruleDisplayName
    WifiAddress = $address.IPAddressToString
    WifiSubnet = $remoteCidr
    NodeRulesTemporarilyDisabled = $disabledNames.Count
    RestoreCommand = '.\scripts\Set-EevReviewLanFirewall.ps1 -Restore'
}
