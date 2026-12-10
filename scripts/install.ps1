# Install the `devcove` CLI binary on Windows without cloning the repository.
# Usage:
#   irm https://raw.githubusercontent.com/hailong289/multi-php-docker/master/scripts/install.ps1 | iex
# Optional environment variables:
#   DEVCOVE_VERSION      Release tag (default: latest, e.g. v0.1.0)
#   DEVCOVE_INSTALL_DIR  Destination directory (default: %LOCALAPPDATA%\Devcove\bin)
#   DEVCOVE_REPO         GitHub repo owner/name (default: hailong289/multi-php-docker)
#   DEVCOVE_BASE_URL     Override base URL hosting archives and checksums.txt

$ErrorActionPreference = 'Stop'
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12

$Repo = if ($env:DEVCOVE_REPO) { $env:DEVCOVE_REPO } else { 'hailong289/multi-php-docker' }
$Version = if ($env:DEVCOVE_VERSION) { $env:DEVCOVE_VERSION } else { 'latest' }
$InstallDir = if ($env:DEVCOVE_INSTALL_DIR) { $env:DEVCOVE_INSTALL_DIR } else { Join-Path $env:LOCALAPPDATA 'Devcove\bin' }

if (-not [Environment]::Is64BitOperatingSystem) {
    throw 'Unsupported architecture: 64-bit Windows (x86_64) is required.'
}

$Archive = 'devcove-x86_64-pc-windows-msvc.zip'
if ($env:DEVCOVE_BASE_URL) {
    $BaseUrl = $env:DEVCOVE_BASE_URL.TrimEnd('/')
} elseif ($Version -eq 'latest') {
    $BaseUrl = "https://github.com/$Repo/releases/latest/download"
} else {
    $Tag = if ($Version.StartsWith('v')) { $Version } else { "v$Version" }
    $BaseUrl = "https://github.com/$Repo/releases/download/$Tag"
}

$TmpDir = Join-Path ([System.IO.Path]::GetTempPath()) ("devcove-install-" + [System.Guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $TmpDir -Force | Out-Null

try {
    $ArchivePath = Join-Path $TmpDir $Archive
    $ChecksumsPath = Join-Path $TmpDir 'checksums.txt'

    Write-Host "Downloading $BaseUrl/$Archive..."
    Invoke-WebRequest -UseBasicParsing -Uri "$BaseUrl/$Archive" -OutFile $ArchivePath
    Invoke-WebRequest -UseBasicParsing -Uri "$BaseUrl/checksums.txt" -OutFile $ChecksumsPath

    $Expected = $null
    foreach ($Line in Get-Content $ChecksumsPath) {
        if ($Line -match '^\s*([0-9a-fA-F]{64})\s+\*?(.+?)\s*$') {
            if ($Matches[2] -eq $Archive) {
                $Expected = $Matches[1].ToLowerInvariant()
                break
            }
        }
    }
    if (-not $Expected) {
        throw "Checksum entry for $Archive not found in checksums.txt."
    }

    $Actual = (Get-FileHash -Path $ArchivePath -Algorithm SHA256).Hash.ToLowerInvariant()
    if ($Actual -ne $Expected) {
        throw "Checksum mismatch for $Archive (expected $Expected, got $Actual)."
    }

    Expand-Archive -Path $ArchivePath -DestinationPath $TmpDir -Force
    $BinSrc = Join-Path $TmpDir 'devcove.exe'
    if (-not (Test-Path $BinSrc)) {
        throw "Archive $Archive did not contain devcove.exe."
    }

    New-Item -ItemType Directory -Path $InstallDir -Force | Out-Null
    Copy-Item -Path $BinSrc -Destination (Join-Path $InstallDir 'devcove.exe') -Force

    $UserPath = [Environment]::GetEnvironmentVariable('Path', 'User')
    $Entries = if ($UserPath) { $UserPath -split ';' } else { @() }
    if ($Entries -notcontains $InstallDir) {
        $NewPath = (($Entries | Where-Object { $_ -ne '' }) + $InstallDir) -join ';'
        [Environment]::SetEnvironmentVariable('Path', $NewPath, 'User')
        $env:Path = "$InstallDir;$env:Path"
        Write-Host "Added $InstallDir to your User PATH (restart open terminals if needed)."
    }

    Write-Host "Installed devcove to $(Join-Path $InstallDir 'devcove.exe')"
    Write-Host ""
    Write-Host "Run 'devcove init C:\path\to\projects' then 'devcove up' to get started."
} finally {
    Remove-Item -Path $TmpDir -Recurse -Force -ErrorAction SilentlyContinue
}
