<# Run the production HTTP payment action in separate disposable Legacy and HPOS sites. #>
param(
    [string]$PhpPath = "$env:APPDATA\Local\lightning-services\php-8.2.29+0\bin\win64\php.exe",
    [string]$MySqlDPath = "$env:APPDATA\Local\lightning-services\mysql-8.4.0+2\bin\win64\bin\mysqld.exe",
    [string]$ArtifactDir = ''
)
$runner = Join-Path $PSScriptRoot 'qa-mysql.ps1'
$failed = $false
foreach ($mode in @('Legacy', 'Hpos')) {
    & $runner -Suite WpWooPaymentHttp -OrderStorage $mode -PhpPath $PhpPath -MySqlDPath $MySqlDPath -ArtifactDir $ArtifactDir
    if ($LASTEXITCODE -ne 0) { $failed = $true }
}
if ($failed) { exit 1 }
exit 0
