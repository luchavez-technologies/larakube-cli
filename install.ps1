# LaraKube One-Step Standalone Installer for Windows
# "Kubernetes for Laravel from Development to Deployment"
#
# This file is the source of truth. docs.larakube.app/install.ps1 redirects to the copy
# on this repo's main branch, so a change here goes live when develop merges to main.

[CmdletBinding()]
param (
    [string]$Channel = ""
)

$ErrorActionPreference = "Stop"

# Detect channel
if (-not $Channel) {
    if ($args -contains "--canary" -or $args -contains "-canary" -or $args -contains "canary") {
        $Channel = "canary"
    } elseif ($env:LARAKUBE_CHANNEL) {
        $Channel = $env:LARAKUBE_CHANNEL
    } else {
        $Channel = "stable"
    }
}

if ($Channel -eq "canary") {
    Write-Host "🚀 LaraKube Installer starting (canary channel)..." -ForegroundColor Cyan
    Write-Host "⚠️  Canary is the tip of develop and may be broken. Use -Channel stable for releases." -ForegroundColor Yellow
    Write-Host "   It installs as 'larakube.exe', replacing any stable build already on this machine."
} else {
    Write-Host "🚀 LaraKube Installer starting..." -ForegroundColor Cyan
}

# 1. Architecture Check (Phpacker standalone Windows binary is x64)
$is64Bit = [Environment]::Is64BitOperatingSystem
if (-not $is64Bit) {
    Write-Error "❌ Error: 32-bit Windows is not supported. LaraKube requires 64-bit Windows (x64)."
    exit 1
}

# 2. Paths
$binDir = Join-Path $HOME ".larakube\bin"
$exePath = Join-Path $binDir "larakube.exe"
$linuxBinPath = Join-Path $binDir "larakube-linux-x64"

if (-not (Test-Path $binDir)) {
    New-Item -ItemType Directory -Path $binDir -Force | Out-Null
}

# 3. Determine Download URL
$repo = "https://github.com/luchavez-technologies/larakube-cli/releases"
if ($Channel -eq "canary") {
    $downloadUrl = "$repo/download/canary/larakube-windows-x64.exe"
    $linuxDownloadUrl = "$repo/download/canary/larakube-linux-x64"
} else {
    $downloadUrl = "$repo/latest/download/larakube-windows-x64.exe"
    $linuxDownloadUrl = "$repo/latest/download/larakube-linux-x64"
}

Write-Host "📦 Downloading standalone LaraKube CLI for Windows (x64)..." -ForegroundColor Cyan

$tempFile = [System.IO.Path]::Combine([System.IO.Path]::GetTempPath(), "larakube-download-" + [System.Guid]::NewGuid().ToString("N") + ".exe")
$tempLinuxFile = [System.IO.Path]::Combine([System.IO.Path]::GetTempPath(), "larakube-linux-download-" + [System.Guid]::NewGuid().ToString("N"))

# GitHub's release CDN occasionally resets the connection mid-download —
# confirmed live (2026-10-30): "The request was aborted: The connection was
# closed unexpectedly" on a real Windows machine, almost always transient.
# -MaximumRetryCount on Invoke-WebRequest only exists on PowerShell 6+, and
# this script also runs under Windows PowerShell 5.1, so retry manually.
function Invoke-WebRequestWithRetry {
    param([string]$Uri, [string]$OutFile, [int]$MaxAttempts = 3)

    for ($attempt = 1; $attempt -le $MaxAttempts; $attempt++) {
        try {
            Invoke-WebRequest -Uri $Uri -OutFile $OutFile -UseBasicParsing
            return
        } catch {
            if ($attempt -eq $MaxAttempts) {
                throw
            }
            Write-Warning "Download attempt $attempt of $MaxAttempts failed ($($_.Exception.Message)); retrying..."
            Start-Sleep -Seconds 2
        }
    }
}

try {
    [Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12

    # Faster downloads in PowerShell 5.1/7 by disabling visual progress
    $prevProgress = $ProgressPreference
    $ProgressPreference = 'SilentlyContinue'
    try {
        Invoke-WebRequestWithRetry -Uri $downloadUrl -OutFile $tempFile
        Invoke-WebRequestWithRetry -Uri $linuxDownloadUrl -OutFile $tempLinuxFile
    } finally {
        $ProgressPreference = $prevProgress
    }

    if (-not (Test-Path $tempFile) -or (Get-Item $tempFile).Length -lt 1024) {
        throw "Downloaded file is invalid or too small."
    }

    # If larakube.exe is running, move may fail
    if (Test-Path $exePath) {
        try {
            Remove-Item $exePath -Force -ErrorAction Stop
        } catch {
            Write-Warning "Existing larakube.exe is currently locked. Trying to replace..."
        }
    }

    Move-Item -Path $tempFile -Destination $exePath -Force

    if ((Test-Path $tempLinuxFile) -and (Get-Item $tempLinuxFile).Length -ge 1024) {
        Move-Item -Path $tempLinuxFile -Destination $linuxBinPath -Force
    }
} catch {
    if (Test-Path $tempFile) {
        Remove-Item $tempFile -Force -ErrorAction SilentlyContinue
    }
    if (Test-Path $tempLinuxFile) {
        Remove-Item $tempLinuxFile -Force -ErrorAction SilentlyContinue
    }
    Write-Error "❌ Error: Download failed from $downloadUrl`n$($_.Exception.Message)"
    exit 1
}

# 4. PATH Registration
$userPath = [Environment]::GetEnvironmentVariable("Path", [EnvironmentVariableTarget]::User)
$pathEntries = ($userPath -split ';') | Where-Object { $_ -ne '' }

if ($pathEntries -notcontains $binDir) {
    Write-Host "⚙️ Adding $binDir to user PATH environment variable..." -ForegroundColor Cyan
    $newPath = ($pathEntries + $binDir) -join ';'
    [Environment]::SetEnvironmentVariable("Path", $newPath, [EnvironmentVariableTarget]::User)
}

# Add to current session PATH immediately
if (($env:Path -split ';') -notcontains $binDir) {
    $env:Path = "$binDir;$env:Path"
}

# 5. Global Configuration Initialization
$configDir = Join-Path $HOME ".larakube"
$configFile = Join-Path $configDir "config.json"
if (-not (Test-Path $configFile)) {
    Write-Host "⚙️ Initializing global configuration..." -ForegroundColor Cyan
    @{ email = "admin@larakube.dev" } | ConvertTo-Json | Set-Content -Path $configFile -Encoding UTF8
}

Write-Host ""
Write-Host "✅ LaraKube installed successfully!" -ForegroundColor Green
Write-Host "--------------------------------------------------------" -ForegroundColor DarkGray
Write-Host "  ██╗      █████╗ ██████╗  █████╗ ██╗  ██╗██╗   ██╗██████╗ ███████╗" -ForegroundColor Cyan
Write-Host "  ██║     ██╔══██╗██╔══██╗██╔══██╗██║ ██╔╝██║   ██║██╔══██╗██╔════╝" -ForegroundColor Cyan
Write-Host "  ██║     ███████║██████╔╝███████║█████╔╝ ██║   ██║██████╔╝█████╗  " -ForegroundColor Cyan
Write-Host "  ██║     ██╔══██╗██╔══██╗██╔══██║██╔═██╗ ██║   ██║██╔══██╗██╔══╝  " -ForegroundColor Cyan
Write-Host "  ███████╗██║  ██║██║  ██║██║  ██║██║  ██╗╚██████╔╝██████╔╝███████╗" -ForegroundColor Cyan
Write-Host "  ╚══════╝╚═╝  ╚═╝╚═╝  ╚═╝╚═╝  ╚═╝╚═╝  ╚═╝ ╚═════╝ ╚═════╝ ╚══════╝" -ForegroundColor Cyan
Write-Host "--------------------------------------------------------" -ForegroundColor DarkGray
Write-Host "Next steps (run right here in Windows Terminal / PowerShell):"
Write-Host ""
Write-Host "  1. Verify the install:  larakube --version"
Write-Host "  2. Set up this machine: larakube setup"
Write-Host ""
Write-Host "     setup automatically configures WSL2, enables mirrored networking,"
Write-Host "     and bootstraps your development or server environment."
Write-Host ""
Write-Host "  3. Then:"
Write-Host ""
Write-Host "       larakube new my-app                # scaffold a Laravel app"
Write-Host "       cd my-app; larakube up             # start local Kubernetes cluster"
Write-Host "       larakube wsl:status                # inspect inner WSL engine"
Write-Host ""
