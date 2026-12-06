<#
.SYNOPSIS
    Service IT+ | Multi-Subnet Nmap Discovery Scanner
.DESCRIPTION
    Scans multiple specified IP subnets (192.168.0.0/24, 192.168.1.0/24, 192.168.2.0/24),
    aggregates all discovered active hosts, converts them to JSON, and prompts for server upload.

.USAGE
    .\network-discovery.ps1
    Or specify custom ranges:
    .\network-discovery.ps1 -Subnets @("192.168.0.0/24", "192.168.1.0/24", "192.168.2.0/24")
#>

[CmdletBinding()]
param(
    [string[]]$Subnets = @("192.168.0.0/24", "192.168.1.0/24", "192.168.2.0/24"),
    [string]$OutputFolder = "C:\serviceitinv",
    [string]$DefaultServerUrl = "http://localhost:81/2026/inventory/api/agent_upload.php",
    [string]$ApiKey = "CHANGE_ME_TO_A_RANDOM_SECRET"
)

$ErrorActionPreference = 'SilentlyContinue'

# Reads the real error message off a failed request instead of a generic
# .NET exception string.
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

$targetSubnetsString = $Subnets -join " "

Write-Host "Starting multi-subnet Nmap discovery scan..." -ForegroundColor Cyan
Write-Host "Target Subnets: $targetSubnetsString" -ForegroundColor DarkCyan

# Execute Nmap scan across all subnets simultaneously
& $nmapExe -F -oX $xmlFile $Subnets | Out-Null

if (Test-Path $xmlFile) {
    [xml]$xmlData = Get-Content $xmlFile

    $hostsList = @()

    # Iterate through all hosts across all subnets
    foreach ($h in @($xmlData.nmaprun.host)) {
        if ($h.status.state -ne 'up') { continue }

        # Extract IPv4 Address
        $addresses = @($h.address)
        $ip = ($addresses | Where-Object { $_.addrtype -eq 'ipv4' }).addr

        # Extract MAC & Vendor
        $macObj = $addresses | Where-Object { $_.addrtype -eq 'mac' }
        $mac = $macObj.addr
        $vendor = $macObj.vendor

        # Extract Hostname
        $hostname = "Unknown"
        if ($h.hostnames.hostname) {
            $hostname = (@($h.hostnames.hostname) | Select-Object -First 1).name
        }

        # Extract Open Ports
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

        # Infer Device Type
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

    # Build Final JSON Structure
    $payload = [ordered]@{
        scan_time         = (Get-Date).ToString('s')
        scanner_host      = $env:COMPUTERNAME
        target_subnets    = $Subnets
        total_hosts_found = $hostsList.Count
        devices           = $hostsList
    }

    # Convert to clean UTF-8 JSON without BOM
    $json = $payload | ConvertTo-Json -Depth 6
    $utf8NoBom = New-Object System.Text.UTF8Encoding($false)
    [System.IO.File]::WriteAllText($jsonFile, $json, $utf8NoBom)

    Remove-Item $xmlFile -ErrorAction SilentlyContinue

    Write-Host "Multi-subnet scan complete! Found $($hostsList.Count) total active devices." -ForegroundColor Green
    Write-Host "JSON saved to: $jsonFile" -ForegroundColor Green

    # Prompt for Server Upload
    Write-Host ""
    $uploadChoice = Read-Host "Do you want to upload this scan to the server? (Y/N)"

    if ($uploadChoice -match '^[Yy](es)?$') {
        $inputUrl = Read-Host "Enter upload URL [Press Enter for default: $DefaultServerUrl]"
        $targetUrl = if ([string]::IsNullOrWhiteSpace($inputUrl)) { $DefaultServerUrl } else { $inputUrl }

        Write-Host "Uploading scan payload to $targetUrl..." -ForegroundColor Cyan
        try {
            # THE FIX: -Headers sends the API key the server actually checks for.
            $response = Invoke-RestMethod -Uri $targetUrl -Method Post -Body $json `
                -ContentType "application/json" -Headers @{ 'X-API-Key' = $ApiKey } -TimeoutSec 30

            # THE OTHER FIX: actually look at what the server said instead of
            # printing success unconditionally.
            if ($response.success) {
                Write-Host "Upload completed. $($response.device_count) device(s) recorded (scan id $($response.scan_id))." -ForegroundColor Green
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
        }
    } else {
        Write-Host "Upload skipped by user." -ForegroundColor DarkGray
    }

    Invoke-Item $targetFolder
} else {
    Write-Host "Nmap scan failed to generate output." -ForegroundColor Red
}