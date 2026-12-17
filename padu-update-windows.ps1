param(
    [Parameter(Mandatory = $true)][string]$ProjectDir,
    [Parameter(Mandatory = $true)][string]$LauncherPath,
    [Parameter(Mandatory = $true)][int]$ParentPid
)

$ErrorActionPreference = 'Stop'
$ProjectDir = [System.IO.Path]::GetFullPath($ProjectDir)
$LauncherPath = [System.IO.Path]::GetFullPath($LauncherPath)
$logDir = Join-Path $ProjectDir 'storage\logs'
$logFile = Join-Path $logDir 'padu-update.log'
$backupDir = Join-Path ([System.IO.Path]::GetTempPath()) ('padu-update-' + [guid]::NewGuid().ToString('N'))
$alwaysPreserve = @(
    'database\accounts_vault.json',
    'database\device_lock.json'
)
$knownMutable = @(
    'database\dataset_hashes.json',
    'storage\app\bast_metadata\active_rules.json',
    'storage\app\bast_metadata\learned_variables_log.json',
    'storage\app\bast_metadata\semantic_synonyms.json',
    'storage\app\bast_metadata\variable_registry.json'
)
$originallyPresent = @{}
$resetPaths = @()
$pullSucceeded = $false

try {
    New-Item -ItemType Directory -Path $logDir -Force | Out-Null
    $preservePaths = @($alwaysPreserve + $knownMutable)
    foreach ($relativePath in $preservePaths) {
        $sourcePath = Join-Path $ProjectDir $relativePath
        $wasPresent = Test-Path -LiteralPath $sourcePath -PathType Leaf
        $status = (& git -C $ProjectDir status --porcelain -- $relativePath) -join ''
        $isAlwaysPreserved = $alwaysPreserve -contains $relativePath
        if ($wasPresent -and ($isAlwaysPreserved -or -not [string]::IsNullOrWhiteSpace($status))) {
            $backupPath = Join-Path $backupDir $relativePath
            New-Item -ItemType Directory -Path (Split-Path -Parent $backupPath) -Force | Out-Null
            Copy-Item -LiteralPath $sourcePath -Destination $backupPath -Force
            $originallyPresent[$relativePath] = $true
        } elseif (-not $wasPresent -and -not [string]::IsNullOrWhiteSpace($status)) {
            $originallyPresent[$relativePath] = $false
        }

        if (-not [string]::IsNullOrWhiteSpace($status)) {
            & git -C $ProjectDir ls-files --error-unmatch -- $relativePath *> $null
            if ($LASTEXITCODE -eq 0) { $resetPaths += $relativePath }
        }
    }

    if ($resetPaths.Count -gt 0) {
        & git -C $ProjectDir checkout -- $resetPaths
        if ($LASTEXITCODE -ne 0) { throw 'Tidak dapat menyimpan sementara metadata lokal sebelum update.' }
    }

    try {
        $parent = [System.Diagnostics.Process]::GetProcessById($ParentPid)
        $parent.WaitForExit()
    } catch {}

    Push-Location $ProjectDir
    try {
        $env:GIT_TERMINAL_PROMPT = '0'
        $pullOutput = & git -c credential.interactive=never pull --ff-only --quiet 2>&1
        if ($LASTEXITCODE -ne 0) {
            throw "git pull failed with exit code $LASTEXITCODE"
        }
        $pullSucceeded = $true
        Add-Content -LiteralPath $logFile -Value "$(Get-Date -Format s) Update PADU berhasil diterapkan."
    } finally {
        Pop-Location
    }
} catch {
    try { Add-Content -LiteralPath $logFile -Value "$(Get-Date -Format s) Update PADU gagal: $($_.Exception.Message)" } catch {}
} finally {
    foreach ($relativePath in $originallyPresent.Keys) {
        $targetPath = Join-Path $ProjectDir $relativePath
        try {
            if ($originallyPresent[$relativePath]) {
                $backupPath = Join-Path $backupDir $relativePath
                New-Item -ItemType Directory -Path (Split-Path -Parent $targetPath) -Force | Out-Null
                Copy-Item -LiteralPath $backupPath -Destination $targetPath -Force
            } elseif (Test-Path -LiteralPath $targetPath -PathType Leaf) {
                Remove-Item -LiteralPath $targetPath -Force
            }
        } catch {
            try { Add-Content -LiteralPath $logFile -Value "$(Get-Date -Format s) File lokal $relativePath belum berhasil dipulihkan dari cadangan." } catch {}
        }
    }
    $tempRoot = [System.IO.Path]::GetFullPath([System.IO.Path]::GetTempPath())
    $backupFullPath = [System.IO.Path]::GetFullPath($backupDir)
    if ((Test-Path -LiteralPath $backupFullPath) -and $backupFullPath.StartsWith($tempRoot, [System.StringComparison]::OrdinalIgnoreCase)) {
        Remove-Item -LiteralPath $backupFullPath -Recurse -Force
    }
}

if ($pullSucceeded) {
    Start-Process -FilePath $LauncherPath -WorkingDirectory $ProjectDir
} else {
    Add-Type -AssemblyName System.Windows.Forms
    [System.Windows.Forms.MessageBox]::Show(
        'PADU gagal memperbarui otomatis. Aplikasi akan dibuka kembali dengan versi lokal. Lihat storage\logs\padu-update.log.',
        'PADU Update',
        [System.Windows.Forms.MessageBoxButtons]::OK,
        [System.Windows.Forms.MessageBoxIcon]::Warning
    ) | Out-Null
    Start-Process -FilePath $LauncherPath -WorkingDirectory $ProjectDir -ArgumentList '--skip-update-once'
}
