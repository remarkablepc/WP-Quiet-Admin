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

# 1b. Run unit tests
$testRunner = Join-Path $ScriptDir "tests\run-tests.php"
if (Test-Path $testRunner) {
    $testOut = & php $testRunner 2>&1
    if ($LASTEXITCODE -ne 0) {
        Write-Error "Unit tests failed: $testOut"
        exit 1
    }
    Write-Host $testOut -ForegroundColor Green
}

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

    # Exclude unused repo screenshots from shipped plugin ZIP to keep package ultra-lightweight
    $screenshotFiles = Get-ChildItem -Path (Join-Path $packageDir "assets") -Filter "screenshot-*.png" -ErrorAction SilentlyContinue
    foreach ($shot in $screenshotFiles) {
        Remove-Item -Path $shot.FullName -Force -ErrorAction SilentlyContinue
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
    $relNotes = $Notes
    if (-not $relNotes) {
        $readmePath = Join-Path $ScriptDir "readme.txt"
        if (Test-Path $readmePath) {
            $readmeText = Get-Content $readmePath -Raw
            $escapedVer = [regex]::Escape($Version)
            if ($readmeText -match "(?ms)^=\s*${escapedVer}\s*=\s*\r?\n(.*?)(?=\r?\n=\s*[0-9]|\z)") {
                $relNotes = $Matches[1].Trim()
            }
        }
    }
    if (-not $relNotes) {
        Write-Error "No release notes provided and no '= $Version =' changelog section found in readme.txt. Pass -Notes '...' or update readme.txt first."
        exit 1
    }

    git add -A
    $commitMsg = "v${Version}: Release Quiet Admin for WordPress v${Version}"
    git commit -m $commitMsg
    git push origin main

    # Sync clean shipped plugin files to public release repo (release/main) so README and code stay in sync
    $hasReleaseRemote = git remote | Where-Object { $_ -eq 'release' }
    if ($hasReleaseRemote) {
        git fetch release
        $pubWt = Join-Path ([System.IO.Path]::GetTempPath()) "wpqa_public_$([System.Guid]::NewGuid().ToString('N'))"
        git worktree add --detach $pubWt release/main
        try {
            $pubItems = @("assets", "includes", "LICENSE", "README.md", "readme.txt", "uninstall.php", "wp-quiet-admin.php")
            foreach ($item in $pubItems) {
                $src = Join-Path $ScriptDir $item
                if (Test-Path $src) {
                    Copy-Item -Path $src -Destination $pubWt -Recurse -Force
                }
            }
            Push-Location $pubWt
            git add -A
            $pubStatus = git status --porcelain
            if ($pubStatus) {
                git commit -m "Release v${Version}: Quiet Admin for WordPress"
                git push release HEAD:main
                Write-Host "Synced public repo (release/main) to v$Version." -ForegroundColor Green
            }
            Pop-Location
        } finally {
            git worktree remove $pubWt --force 2>$null
        }
    }

    $prevEap = $ErrorActionPreference
    $ErrorActionPreference = "Continue"
    & gh release view "v$Version" --repo remarkablepc/WP-Quiet-Admin 2>&1 | Out-Null
    $releaseExists = ($LASTEXITCODE -eq 0)
    $ErrorActionPreference = $prevEap

    if ($releaseExists) {
        & gh release upload "v$Version" $zipPath --repo remarkablepc/WP-Quiet-Admin --clobber
        if ($LASTEXITCODE -ne 0) {
            Write-Error "Failed to upload asset to GitHub release v$Version."
            exit 1
        }
        Write-Host "Updated existing GitHub release v$Version asset on remarkablepc/WP-Quiet-Admin!" -ForegroundColor Green
    } else {
        $notesFile = Join-Path ([System.IO.Path]::GetTempPath()) "wpqa_notes_$([System.Guid]::NewGuid().ToString('N')).txt"
        try {
            [System.IO.File]::WriteAllText($notesFile, $relNotes, (New-Object System.Text.UTF8Encoding $false))
            & gh release create "v$Version" $zipPath --repo remarkablepc/WP-Quiet-Admin --title "v$Version" --notes-file $notesFile
            if ($LASTEXITCODE -ne 0) {
                Write-Error "Failed to create GitHub release v$Version."
                exit 1
            }
            Write-Host "GitHub release v$Version created and published on remarkablepc/WP-Quiet-Admin!" -ForegroundColor Green
        } finally {
            if (Test-Path $notesFile) {
                Remove-Item -Path $notesFile -Force -ErrorAction SilentlyContinue
            }
        }
    }
}
