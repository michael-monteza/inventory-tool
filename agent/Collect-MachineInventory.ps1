<#
.SYNOPSIS
    Service IT+ | Advanced IT Asset Inventory & Security Collector.
.DESCRIPTION
    Collects system info, security stance, listening ports, running services,
    battery health, disk health, local admins, and network topology into a
    JSON payload. Optionally uploads it directly to the Service IT+ Asset
    Inventory web app via api/agent_upload.php.

.USAGE
    powershell -ExecutionPolicy Bypass -File .\Collect-MachineInventory.ps1

    Everything below can also be set once here in the script (edit the
    param defaults) so techs never have to type them at the prompt:
      -OutputFolder   where the .json is saved (default C:\serviceitinv)
      -ServerUrl      your api/agent_upload.php URL
      -ApiKey         must match AGENT_API_KEY in includes/config.php

.NOTE
    Run elevated (as Administrator) for full visibility — BitLocker, TPM,
    and some services/ports require admin rights to enumerate completely.
#>

[CmdletBinding()]
param(
    [string]$OutputFolder = "C:\serviceitinv",
    [string]$ServerUrl = "http://localhost/inventory/api/agent_upload.php",
    [string]$ApiKey = "CHANGE_ME_TO_A_RANDOM_SECRET"
)

$ErrorActionPreference = 'SilentlyContinue'

function Get-SystemInfo {
    $cs   = Get-CimInstance -ClassName Win32_ComputerSystem
    $csp  = Get-CimInstance -ClassName Win32_ComputerSystemProduct
    $bios = Get-CimInstance -ClassName Win32_BIOS
    $os   = Get-CimInstance -ClassName Win32_OperatingSystem
    $cpu  = Get-CimInstance -ClassName Win32_Processor | Select-Object -First 1
    $enc  = Get-CimInstance -ClassName Win32_SystemEnclosure | Select-Object -First 1

    $laptopChassisTypes = @(8,9,10,11,12,14,18,21,30,31,32)
    $machineType = 'desktop'
    if ($enc -and ($enc.ChassisTypes | Where-Object { $laptopChassisTypes -contains $_ })) {
        $machineType = 'laptop'
    }
    if ($cs.DomainRole -in @(4,5)) { $machineType = 'server' }

    $lastUser = $cs.UserName
    if (-not $lastUser) { $lastUser = $env:USERNAME }

    # Calculate Uptime
    $uptime = $null
    if ($os.LastBootUpTime) {
        $uptime = (Get-Date) - $os.LastBootUpTime
    }

    # Check for pending reboots
    $pendingReboot = $false
    if (Test-Path "HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Component Based Servicing\RebootPending") { $pendingReboot = $true }
    if (Test-Path "HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\WindowsUpdate\Auto Update\RebootRequired") { $pendingReboot = $true }

    [ordered]@{
        scan_time        = (Get-Date).ToString('s')
        hostname         = $env:COMPUTERNAME
        machine_guid     = $csp.UUID
        serial_number    = $bios.SerialNumber
        manufacturer     = $cs.Manufacturer
        model            = $cs.Model
        bios_version     = $bios.SMBIOSBIOSVersion
        os_name          = $os.Caption
        os_version       = $os.Version
        os_build         = $os.BuildNumber
        last_boot_time   = if ($os.LastBootUpTime) { $os.LastBootUpTime.ToString('s') } else { $null }
        uptime_days      = if ($uptime) { [math]::Round($uptime.TotalDays, 2) } else { $null }
        pending_reboot   = $pendingReboot
        cpu              = $cpu.Name
        cpu_cores        = [int]$cpu.NumberOfCores
        ram_mb           = [int]([math]::Round($cs.TotalPhysicalMemory / 1MB))
        domain           = $cs.Domain
        last_logged_user = $lastUser
        machine_type     = $machineType
    }
}

function Get-SecurityStance {
    # Antivirus Status
    $avList = @()
    try {
        $avProducts = Get-CimInstance -Namespace "root\SecurityCenter2" -ClassName AntivirusProduct
        foreach ($av in $avProducts) {
            $avList += [ordered]@{
                name       = $av.displayName
                state_code = $av.productState
            }
        }
    } catch {}

    # BitLocker Status
    $bitlockerStatus = @()
    try {
        $blVolumes = Get-BitLockerVolume
        foreach ($v in $blVolumes) {
            $bitlockerStatus += [ordered]@{
                mount_point        = $v.MountPoint
                protection_status  = $v.ProtectionStatus.ToString()
                encryption_percent = $v.EncryptionPercentage
                volume_type        = $v.VolumeType.ToString()
            }
        }
    } catch {}

    # Firewall Profile Status
    $firewallProfiles = @()
    try {
        $fw = Get-NetFirewallProfile
        foreach ($p in $fw) {
            $firewallProfiles += [ordered]@{
                profile = $p.Name
                enabled = $p.Enabled
            }
        }
    } catch {}

    # TPM & Secure Boot
    $tpmPresent = $false
    try { $tpmPresent = (Get-Tpm).TpmPresent } catch {}

    $secureBoot = $null
    try { $secureBoot = Confirm-SecureBootUEFI } catch {}

    [ordered]@{
        antivirus           = $avList
        bitlocker           = $bitlockerStatus
        firewall            = $firewallProfiles
        tpm_present         = $tpmPresent
        secure_boot_enabled = $secureBoot
    }
}

function Get-ListeningPorts {
    $ports = @()
    try {
        $connections = Get-NetTCPConnection -State Listen
        foreach ($conn in $connections) {
            $proc = Get-Process -Id $conn.OwningProcess -ErrorAction SilentlyContinue
            $ports += [ordered]@{
                protocol      = 'TCP'
                local_address = $conn.LocalAddress
                local_port    = $conn.LocalPort
                process_id    = $conn.OwningProcess
                process_name  = if ($proc) { $proc.ProcessName } else { 'Unknown' }
            }
        }
    } catch {}
    return $ports
}

function Get-ServicesList {
    $services = @()
    try {
        Get-CimInstance -ClassName Win32_Service | ForEach-Object {
            $services += [ordered]@{
                name         = $_.Name
                display_name = $_.DisplayName
                state        = $_.State
                start_mode   = $_.StartMode
                account      = $_.StartName
            }
        }
    } catch {}
    return $services
}

function Get-BatteryHealth {
    $batteryInfo = $null
    try {
        $b = Get-CimInstance -ClassName Win32_Battery
        if ($b) {
            $fullCharge = Get-CimInstance -Namespace "root\wmi" -ClassName BatteryFullChargedCapacity
            $designCap  = Get-CimInstance -Namespace "root\wmi" -ClassName BatteryStaticData

            $healthPct = $null
            if ($designCap.DesignedCapacity -gt 0 -and $fullCharge.FullChargedCapacity) {
                $healthPct = [math]::Round(($fullCharge.FullChargedCapacity / $designCap.DesignedCapacity) * 100, 2)
            }

            $batteryInfo = [ordered]@{
                status               = $b.Status
                charge_percent       = $b.EstimatedChargeRemaining
                battery_health_pct   = $healthPct
                design_capacity_mwh  = $designCap.DesignedCapacity
                full_capacity_mwh    = $fullCharge.FullChargedCapacity
            }
        }
    } catch {}
    return $batteryInfo
}

function Get-PhysicalDisksList {
    $disks = @()
    try {
        Get-PhysicalDisk | ForEach-Object {
            $disks += [ordered]@{
                friendly_name = $_.FriendlyName
                media_type    = $_.MediaType
                bus_type      = $_.BusType
                size_gb       = [math]::Round($_.Size / 1GB, 2)
                health_status = $_.HealthStatus
            }
        }
    } catch {}
    return $disks
}

function Get-LocalAdministrators {
    $admins = @()
    try {
        Get-LocalGroupMember -Group "Administrators" | ForEach-Object {
            $admins += [ordered]@{
                name        = $_.Name
                object_type = $_.ObjectClass
                principal   = $_.PrincipalSource
            }
        }
    } catch {}
    return $admins
}

function Get-InstalledSoftwareList {
    $paths = @(
        'HKLM:\Software\Microsoft\Windows\CurrentVersion\Uninstall\*',
        'HKLM:\Software\Wow6432Node\Microsoft\Windows\CurrentVersion\Uninstall\*',
        'HKCU:\Software\Microsoft\Windows\CurrentVersion\Uninstall\*'
    )
    Get-ItemProperty -Path $paths |
        Where-Object { $_.DisplayName -and $_.DisplayName.Trim() -ne '' } |
        Sort-Object DisplayName -Unique |
        ForEach-Object {
            $installDate = $null
            if ($_.InstallDate -match '^\d{8}$') {
                $installDate = [datetime]::ParseExact($_.InstallDate, 'yyyyMMdd', $null).ToString('yyyy-MM-dd')
            }
            [ordered]@{
                name         = $_.DisplayName
                version      = $_.DisplayVersion
                publisher    = $_.Publisher
                install_date = $installDate
            }
        }
}

function Get-InstalledPatchesList {
    Get-HotFix | ForEach-Object {
        [ordered]@{
            hotfix_id    = $_.HotFixID
            description  = $_.Description
            installed_on = if ($_.InstalledOn) { $_.InstalledOn.ToString('yyyy-MM-dd') } else { $null }
        }
    }
}

function Get-LogicalDiskList {
    Get-CimInstance -ClassName Win32_LogicalDisk -Filter "DriveType=3" | ForEach-Object {
        [ordered]@{
            drive_letter = $_.DeviceID
            label        = $_.VolumeName
            total_gb     = [math]::Round($_.Size / 1GB, 2)
            free_gb      = [math]::Round($_.FreeSpace / 1GB, 2)
        }
    }
}

function Get-NetworkList {
    Get-CimInstance -ClassName Win32_NetworkAdapterConfiguration -Filter "IPEnabled=True" | ForEach-Object {
        [ordered]@{
            adapter_name = $_.Description
            mac_address  = $_.MACAddress
            ip_address   = if ($_.IPAddress) { $_.IPAddress[0] } else { $null }
            gateway      = if ($_.DefaultIPGateway) { $_.DefaultIPGateway[0] } else { $null }
            dns_servers  = $_.DNSServerSearchOrder
            dhcp_enabled = [bool]$_.DHCPEnabled
        }
    }
}

# Reads the response body off a failed web request so the real server error
# message (our API returns JSON like {"error": "..."}) reaches the console
# instead of a generic ".NET WebException" message. Works on both Windows
# PowerShell 5.1 and PowerShell 7+, which expose this differently.
function Get-ErrorResponseBody($ErrorRecord) {
    if ($ErrorRecord.ErrorDetails -and $ErrorRecord.ErrorDetails.Message) {
        return $ErrorRecord.ErrorDetails.Message
    }
    if ($ErrorRecord.Exception.Response) {
        try {
            $stream = $ErrorRecord.Exception.Response.GetResponseStream()
            $reader = New-Object System.IO.StreamReader($stream)
            return $reader.ReadToEnd()
        } catch { return $null }
    }
    return $null
}

Write-Host "Collecting comprehensive machine inventory..." -ForegroundColor Cyan

$payload = [ordered]@{
    system          = Get-SystemInfo
    security        = Get-SecurityStance
    listening_ports = Get-ListeningPorts
    services        = Get-ServicesList
    battery         = Get-BatteryHealth
    local_admins    = Get-LocalAdministrators
    physical_disks  = Get-PhysicalDisksList
    logical_disks   = Get-LogicalDiskList
    network         = Get-NetworkList
    software        = @(Get-InstalledSoftwareList)
    patches         = @(Get-InstalledPatchesList)
}

# Resolve to a fully-qualified absolute path before handing it to .NET.
# PowerShell's $PWD (provider location) and .NET's own working directory
# can disagree — most often after Set-Location / cd, or when the shell is
# launched in an elevated/UAC context — which can otherwise cause the file
# to land somewhere unexpected (e.g. C:\Windows\System32) with no visible
# error, since $ErrorActionPreference is SilentlyContinue.
$targetFolder = $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($OutputFolder)

if (-not (Test-Path -Path $targetFolder -PathType Container)) {
    New-Item -Path $targetFolder -ItemType Directory -Force | Out-Null
    Write-Host "Created output directory: $targetFolder" -ForegroundColor Yellow
}

$fileName = "{0}_{1}.json" -f $payload.system.hostname, (Get-Date -Format 'yyyyMMdd_HHmmss')
$fullPath = Join-Path $targetFolder $fileName

$json = $payload | ConvertTo-Json -Depth 10
$utf8NoBom = New-Object System.Text.UTF8Encoding($false)
[System.IO.File]::WriteAllText($fullPath, $json, $utf8NoBom)

Write-Host "Done. Scan saved to: $fullPath" -ForegroundColor Green
Write-Host ("  Services scanned:  {0}" -f $payload.services.Count)
Write-Host ("  Listening Ports:   {0}" -f $payload.listening_ports.Count)
Write-Host ("  Software items:    {0}" -f $payload.software.Count)
Write-Host ("  Patches found:     {0}" -f $payload.patches.Count)

# ---- Optional direct upload ------------------------------------------
Write-Host ""
$uploadChoice = Read-Host "Upload this scan to the server now? (Y/N)"

if ($uploadChoice -match '^[Yy]') {
    $inputUrl = Read-Host "Server URL [Enter for default: $ServerUrl]"
    $targetUrl = if ([string]::IsNullOrWhiteSpace($inputUrl)) { $ServerUrl } else { $inputUrl }

    if ($ApiKey -eq 'CHANGE_ME_TO_A_RANDOM_SECRET' -or [string]::IsNullOrWhiteSpace($ApiKey)) {
        $ApiKey = Read-Host "API key (must match AGENT_API_KEY on the server)"
    }

    Write-Host "Uploading to $targetUrl..." -ForegroundColor Cyan
    try {
        $response = Invoke-RestMethod -Uri $targetUrl -Method Post -Body $json `
            -ContentType "application/json" -Headers @{ 'X-API-Key' = $ApiKey } -TimeoutSec 30

        if ($response.success) {
            Write-Host "Upload completed. Matched machine: $($response.hostname) (id $($response.machine_id))" -ForegroundColor Green
        } else {
            Write-Host "Server rejected the upload: $($response.error)" -ForegroundColor Red
        }
    } catch {
        $body = Get-ErrorResponseBody $_
        if ($body) {
            try {
                $parsed = $body | ConvertFrom-Json
                Write-Host "Upload failed: $($parsed.error)" -ForegroundColor Red
            } catch {
                Write-Host "Upload failed: $body" -ForegroundColor Red
            }
        } else {
            Write-Host "Upload failed: $($_.Exception.Message)" -ForegroundColor Red
        }
        Write-Host "The scan file is still saved locally — you can upload it later via the Upload Scans page." -ForegroundColor Yellow
    }
} else {
    Write-Host "Upload skipped. Drag the file into the Upload Scans page whenever you're ready." -ForegroundColor DarkGray
}

# Open the output folder so the file is easy to find either way.
Invoke-Item $targetFolder
