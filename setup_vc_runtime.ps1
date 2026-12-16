[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
$ProgressPreference = 'SilentlyContinue'

$runtimeFiles = @('vcruntime140.dll', 'vcruntime140_1.dll', 'msvcp140.dll')
$systemDir = Join-Path $env:WINDIR 'System32'
$missing = @($runtimeFiles | Where-Object { -not (Test-Path (Join-Path $systemDir $_)) }).Count -gt 0
if (-not $missing) { Write-Host '[OK] Visual C++ runtime tersedia.'; exit 0 }

$installer = Join-Path $env:TEMP 'PADU_vc_redist.x64.exe'
try {
    Invoke-WebRequest -Uri 'https://aka.ms/vc14/vc_redist.x64.exe' -OutFile $installer -UseBasicParsing -TimeoutSec 120
    if (-not (Test-Path $installer) -or (Get-Item $installer).Length -lt 1000000) { throw 'Paket Microsoft Visual C++ Redistributable tidak lengkap.' }
    $process = Start-Process -FilePath $installer -ArgumentList '/install /quiet /norestart' -Verb RunAs -PassThru -Wait
    if ($process.ExitCode -notin @(0, 3010)) { throw "Installer Visual C++ selesai dengan kode $($process.ExitCode)." }
    foreach ($file in $runtimeFiles) { if (-not (Test-Path (Join-Path $systemDir $file))) { throw "Runtime $file belum tersedia setelah instalasi." } }
    Write-Host '[SUKSES] Visual C++ runtime berhasil dipasang.'
} finally {
    Remove-Item -LiteralPath $installer -Force -ErrorAction SilentlyContinue
}
