<# Runs the real payment race suite in separate disposable legacy and HPOS installations. #>
param(
    [string]$PhpPath = "$env:APPDATA\Local\lightning-services\php-8.2.29+0\bin\win64\php.exe",
    [string]$MySqlDPath = "$env:APPDATA\Local\lightning-services\mysql-8.4.0+2\bin\win64\bin\mysqld.exe",
    [string]$ArtifactDir = '',
    [ValidateRange(1, 3600)][int]$PhpTimeoutSeconds = 600
)
$runner = Join-Path $PSScriptRoot 'qa-mysql.ps1'
$failed = $false
foreach ($mode in @('Legacy', 'Hpos')) {
    & $runner -Suite WpWooPaymentRace -OrderStorage $mode -PhpPath $PhpPath -MySqlDPath $MySqlDPath -ArtifactDir $ArtifactDir -PhpTimeoutSeconds $PhpTimeoutSeconds
    if ($LASTEXITCODE -ne 0) { $failed = $true }
}
if ($failed) { exit 1 }
exit 0
