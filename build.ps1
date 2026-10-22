<#
.SYNOPSIS
    WP Quiet Admin Build & Release Automation Script
.DESCRIPTION
    Lints PHP files, packages official release zip with proper Unix slashes and root folder,
    copies to Downloads, commits to git, pushes to GitHub, and publishes GitHub release.
.EXAMPLE
    .\build.ps1
    .\build.ps1 -Publish
#>
[CmdletBinding()]
param(
    [switch]$Publish,
    [string]$Notes = ""
)

$ErrorActionPreference = "Stop"
$ScriptDir = $PSScriptRoot
if (-not $ScriptDir) { $ScriptDir = Get-Location }
Set-Location $ScriptDir

# 1. Lint all PHP files
Write-Host "Linting PHP files..." -ForegroundColor Cyan
$phpFiles = Get-ChildItem -Path $ScriptDir -Filter *.php -Recurse | Where-Object { $_.FullName -notmatch '[\\/]scratch' }
foreach ($file in $phpFiles) {
    $lint = & php -l $file.FullName 2>&1
    if ($LASTEXITCODE -ne 0) {
        Write-Error "Lint error in $($file.FullName): $lint"
        exit 1
    }
}
Write-Host "All PHP files passed syntax linting." -ForegroundColor Green

# 2. Read version
$mainPhp = Get-Content (Join-Path $ScriptDir "wp-quiet-admin.php") -Raw
if ($mainPhp -match '(?i)\*\s*Version:\s*([0-9]+\.[0-9]+\.[0-9]+)') {
    $Version = $Matches[1]
} else {
    Write-Error "Could not parse version from wp-quiet-admin.php"
    exit 1
}
Write-Host "Packaging WP Quiet Admin v$Version..." -ForegroundColor Yellow

# 3. Clean existing zip
$zipName = "wp-quiet-admin.zip"
$zipPath = Join-Path $ScriptDir $zipName
if (Test-Path $zipPath) {
    Remove-Item $zipPath -Force
}

# 4. Create proper zip archive using a temporary folder to guarantee UNIX forward slashes and root directory
$tempDir = Join-Path ([System.IO.Path]::GetTempPath()) "wpqa_build_$([System.Guid]::NewGuid().ToString('N'))"
$packageDir = Join-Path $tempDir "wp-quiet-admin"
New-Item -ItemType Directory -Path $packageDir -Force | Out-Null

try {
    # Copy tracked / required plugin files
    $items = @("assets", "includes", "LICENSE", "README.md", "readme.txt", "uninstall.php", "wp-quiet-admin.php")
    foreach ($item in $items) {
        $sourcePath = Join-Path $ScriptDir $item
        if (Test-Path $sourcePath) {
            Copy-Item -Path $sourcePath -Destination $packageDir -Recurse -Force
        }
    }

    # Use .NET ZipFile to build archive with explicit Unix forward slashes
    Add-Type -AssemblyName System.IO.Compression
    Add-Type -AssemblyName System.IO.Compression.FileSystem

    $archive = [System.IO.Compression.ZipFile]::Open($zipPath, [System.IO.Compression.ZipArchiveMode]::Create)
    $allFiles = Get-ChildItem -Path $packageDir -Recurse -File

    foreach ($file in $allFiles) {
        # Calculate relative path from $tempDir so the archive root is 'wp-quiet-admin/...'
        $relativePath = $file.FullName.Substring($tempDir.Length + 1).Replace('\', '/')
        [System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile($archive, $file.FullName, $relativePath, [System.IO.Compression.CompressionLevel]::Optimal) | Out-Null
    }
    $archive.Dispose()

} finally {
    if (Test-Path $tempDir) {
        Remove-Item -Path $tempDir -Recurse -Force -ErrorAction SilentlyContinue
    }
}

# 5. Verify ZIP entries
$verified = [System.IO.Compression.ZipFile]::OpenRead($zipPath)
$hasBackslash = $false
$hasRoot = $true
foreach ($entry in $verified.Entries) {
    if ($entry.FullName.Contains('\')) {
        $hasBackslash = $true
    }
    if (-not $entry.FullName.StartsWith('wp-quiet-admin/')) {
        $hasRoot = $false
    }
}
$entryCount = $verified.Entries.Count
$verified.Dispose()

if ($hasBackslash) {
    Write-Error "ERROR: ZIP contains Windows backslashes! Packaging aborted."
    exit 1
}
if (-not $hasRoot) {
    Write-Error "ERROR: ZIP entries do not start with 'wp-quiet-admin/'! Packaging aborted."
    exit 1
}

Write-Host "Package validated: $entryCount files with clean forward slashes under wp-quiet-admin/." -ForegroundColor Green

# 6. Copy to User Downloads
$downloadsZip = Join-Path $env:USERPROFILE "Downloads\wp-quiet-admin.zip"
Copy-Item $zipPath $downloadsZip -Force
Write-Host "Copied $zipName to $downloadsZip" -ForegroundColor Green

# 7. Git & GitHub Release (if requested)
if ($Publish) {
    git add -A
    $commitMsg = "v${Version}: Fix activation fatal error and harden release archive structure"
    git commit -m $commitMsg
    git push origin main

    $relNotes = if ($Notes) { $Notes } else { "Release v${Version}: Resolves plugin activation fatal error by ensuring standard archive folder hierarchy with UNIX forward slashes in release packages; hardens update transient injection and guards plugin row meta hooks." }
    & gh release create "v$Version" $zipPath --title "v$Version" --notes $relNotes
    Write-Host "GitHub release v$Version created and published!" -ForegroundColor Green
}
