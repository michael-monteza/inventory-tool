<#
.SYNOPSIS
    Service IT+ | Multi-Subnet Nmap Discovery Scanner
.DESCRIPTION
    Scans multiple specified IP subnets (192.168.0.0/24, 192.168.1.0/24, 192.168.2.0/24),
    aggregates discovered active hosts into JSON, and silently uploads to the inventory server.

.USAGE
    powershell -ExecutionPolicy Bypass -File .\network-discovery.ps1
#>

[CmdletBinding()]
param(
    [string[]]$Subnets = @("192.168.0.0/24", "192.168.1.0/24", "192.168.2.0/24"),
    [string]$OutputFolder = "C:\serviceitinv",
    [string]$ServerUrl = "https://operations.serviceitplus.com:444/inventory/api/agent_upload.php",
    [string]$ApiKey = "CHANGE_ME_TO_A_RANDOM_SECRET"
)

$ErrorActionPreference = 'SilentlyContinue'

# Helper function to read HTTP error response body (Must be defined before use)
function Get-ErrorResponseBody($ErrorRecord) {
    if ($ErrorRecord.ErrorDetails -and$ErrorRecord.ErrorDetails.Message) {
        return $ErrorRecord.ErrorDetails.Message
    }
    if ($ErrorRecord.Exception.Response) {
        try {
            $stream =$ErrorRecord.Exception.Response.GetResponseStream()
            $reader = New-Object System.IO.StreamReader($stream)
            return $reader.ReadToEnd()
        } catch { return $null }
    }
    return $null
}

# Updates a single terminal line dynamically
function Show-ProgressLine ([string]$statusText) {$line = ("`r[+] Network Discovery: {0}..." -f $statusText).PadRight(75)
    Write-Host $line -NoNewline -ForegroundColor Cyan
}

# Locate Nmap executable
$nmapExe = "C:\Program Files (x86)\Nmap\nmap.exe"
if (-not (Test-Path $nmapExe)) {
    $nmapExe = "C:\Program Files\Nmap\nmap.exe"
}

if (-not (Test-Path $nmapExe)) {
    Write-Host "Error: Nmap executable not found at standard installation paths." -ForegroundColor Red
    return
}

# Resolve target directory safely
$targetFolder = $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($OutputFolder)
if (-not (Test-Path -Path $targetFolder -PathType Container)) {
    New-Item -Path $targetFolder -ItemType Directory -Force | Out-Null
}

$xmlFile = Join-Path $targetFolder "nmap_temp.xml"
$jsonFile = Join-Path $targetFolder "MultiSubnetScan_$((Get-Date).ToString('yyyyMMdd_HHmmss')).json"

$targetSubnetsString = $Subnets -join ", "

# --- Step-by-Step Discovery with Single Line Terminal Updates ---
Show-ProgressLine "Scanning subnets ($targetSubnetsString)"
& $nmapExe -F -oX $xmlFile $Subnets | Out-Null

if (Test-Path $xmlFile) {
    Show-ProgressLine "Parsing XML host entries"
    [xml]$xmlData = Get-Content $xmlFile

    $hostsList = @()

    foreach ($h in @($xmlData.nmaprun.host)) {
        if ($h.status.state -ne 'up') { continue }

        $addresses = @($h.address)
        $ip = ($addresses | Where-Object { $_.addrtype -eq 'ipv4' }).addr

        $macObj = $addresses | Where-Object { $_.addrtype -eq 'mac' }
        $mac = $macObj.addr
        $vendor = $macObj.vendor

        $hostname = "Unknown"
        if ($h.hostnames.hostname) {
            $hostname = (@($h.hostnames.hostname) | Select-Object -First 1).name
        }

        $openPorts = @()
        if ($h.ports.port) {
            foreach ($p in @($h.ports.port)) {
                if ($p.state.state -eq 'open') {
                    $openPorts += [ordered]@{
                        port     = [int]$p.portid
                        protocol = $p.protocol
                        service  = if ($p.service.name) { $p.service.name } else { "unknown" }
                    }
                }
            }
        }

        $deviceType = "Generic Endpoint"
        $portList = $openPorts.port
        if ($portList -contains 631 -or $hostname -match 'print|hpprint|epson|canon|brother') { $deviceType = "Printer" }
        elseif ($portList -contains 135 -or $portList -contains 445 -or $portList -contains 3389) { $deviceType = "Windows Device" }
        elseif ($portList -contains 22 -and $portList -notcontains 445) { $deviceType = "Linux/Unix Host" }
        elseif ($portList -contains 80 -or $portList -contains 443) { $deviceType = "Network Gear / Web Device" }

        $hostsList += [ordered]@{
            ip_address  = $ip
            mac_address = if ($mac) { $mac } else { "N/A (Local Host)" }
            vendor      = if ($vendor) { $vendor } else { "Unknown" }
            hostname    = $hostname
            device_type = $deviceType
            open_ports  = $openPorts
            status      = "Online"
        }
    }

    Show-ProgressLine "Formatting JSON payload"
    $payload = [ordered]@{
        scan_time         = (Get-Date).ToString('s')
        scanner_host      = $env:COMPUTERNAME
        target_subnets    = $Subnets
        total_hosts_found = $hostsList.Count
        devices           = $hostsList
    }

    $json = $payload | ConvertTo-Json -Depth 6
    $utf8NoBom = New-Object System.Text.UTF8Encoding($false)
    [System.IO.File]::WriteAllText($jsonFile, $json, $utf8NoBom)

    Remove-Item $xmlFile -ErrorAction SilentlyContinue

    # Clear the progress line completely before printing summary
    Write-Host ("`r" + (" " * 75) + "`r") -NoNewline

    Write-Host "Multi-subnet scan complete!" -ForegroundColor Green
    Write-Host "  Found active devices: $($hostsList.Count)" -ForegroundColor Green
    Write-Host "  JSON saved to:        $jsonFile" -ForegroundColor Green

    # Prompt for Server Upload (Defaults to 'Yes' on Enter)
    Write-Host ""
    $uploadChoice = Read-Host "Do you want to upload this scan to the server? [Y/n]"

    if ([string]::IsNullOrWhiteSpace($uploadChoice) -or $uploadChoice -match '^[Yy](es)?$') {
        Write-Host "Uploading scan payload to server..." -ForegroundColor Cyan
        try {
            $response = Invoke-RestMethod -Uri $ServerUrl -Method Post -Body $json `
                -ContentType "application/json" -Headers @{ 'X-API-Key' = $ApiKey } -TimeoutSec 30

            if ($response.success) {
                Write-Host "Upload completed. $($response.device_count) device(s) recorded (scan id $($response.scan_id))." -ForegroundColor Green
            } else {
                Write-Host "Server rejected the upload: $($response.error)" -ForegroundColor Red
            }
        } catch {
            $body = Get-ErrorResponseBody$_
            if ($body) {
                try {
                    $parsed =$body | ConvertFrom-Json
                    Write-Host "Upload failed: $($parsed.error)" -ForegroundColor Red
                } catch {
                    Write-Host "Upload failed: $body" -ForegroundColor Red
                }
            } else {
                Write-Host "Upload failed: $($_.Exception.Message)" -ForegroundColor Red
            }
        }
    } else {
        Write-Host "Upload skipped by user." -ForegroundColor DarkGray
    }

    Invoke-Item $targetFolder
} else {
    Write-Host "Nmap scan failed to generate output." -ForegroundColor Red
}