<#
.SYNOPSIS
Runs SQL integration tests in a new, execution-owned MySQL 8.4 instance.
#>
param(
    [string]$PhpPath = "$env:APPDATA\Local\lightning-services\php-8.2.29+0\bin\win64\php.exe",
    [string]$MySqlDPath = "$env:APPDATA\Local\lightning-services\mysql-8.4.0+2\bin\win64\bin\mysqld.exe",
    [ValidateSet('Sql', 'WpWoo', 'WpWooPayment', 'WpWooPaymentRace', 'WpWooPaymentHttp', 'WpWooPaymentAdmin', 'WpWooCancellation', 'WpWooRefundOps', 'WpWooDoor', 'Browser')]
    [string]$Suite = 'Sql',
    [ValidateSet('Legacy', 'Hpos')]
    [string]$OrderStorage = 'Legacy',
    [string]$ArtifactDir = '',
    [ValidateRange(1, 3600)]
    [int]$PhpTimeoutSeconds = 180,
    [ValidateSet('None', 'InitFail', 'InitTimeout', 'ServerFail', 'PortConflict', 'ServerExited', 'StalePid', 'UnrelatedPid', 'UncertainProcess')]
    [string]$Fault = 'None'
)

$ErrorActionPreference = 'Stop'
$priorOrderStorage = [Environment]::GetEnvironmentVariable('LCDA_QA_ORDER_STORAGE', 'Process')
$exitCode = 1
$initializer = $null
$server = $null
$unrelated = $null
$activePhpProcess = $null
$activePhpJob = $null
$listener = $null
$root = $null
$data = $null
$initFile = $null
$serverVerified = $false
$preserve = $false
$id = [guid]::NewGuid().ToString('N')
$tempBase = [IO.Path]::GetFullPath([IO.Path]::GetTempPath()).TrimEnd('\')
$repo = Split-Path -Parent $PSScriptRoot
. (Join-Path $PSScriptRoot 'qa-php-process.ps1')

function QuotedOption([string]$name, [string]$value) {
    return '--' + $name + '="' + $value + '"'
}

function New-OwnedProcess([string]$executable, [string[]]$arguments, [string]$workingDirectory) {
    $info = New-Object System.Diagnostics.ProcessStartInfo
    $info.FileName = $executable
    $info.Arguments = ($arguments -join ' ')
    $info.WorkingDirectory = $workingDirectory
    $info.UseShellExecute = $false
    $info.CreateNoWindow = $true
    $info.WindowStyle = [System.Diagnostics.ProcessWindowStyle]::Hidden
    $process = New-Object System.Diagnostics.Process
    $process.StartInfo = $info
    return $process
}

function Stop-OwnedProcess($process, [string]$label) {
    if ($null -eq $process) { return }
    if (-not $process.HasExited) {
        # Kill uses the retained Windows process handle. Never reopen by PID.
        $process.Kill()
    }
    if (-not $process.WaitForExit(10000)) {
        throw "$label did not exit; its data must be preserved."
    }
}

function Assert-ExecutionRoot([string]$executionRoot, [string]$runId, [string]$temporaryBase) {
    if (-not $executionRoot -or -not (Test-Path -LiteralPath $executionRoot -PathType Container)) { return $false }
    $expected = [IO.Path]::GetFullPath((Join-Path $temporaryBase ("lcda-mysql-" + $runId)))
    $marker = Join-Path $executionRoot 'owner.id'
    if (-not [string]::Equals($executionRoot, $expected, [StringComparison]::OrdinalIgnoreCase) -or
        -not $executionRoot.StartsWith(($temporaryBase + '\'), [StringComparison]::OrdinalIgnoreCase) -or
        -not (Test-Path -LiteralPath $marker -PathType Leaf) -or
        (Get-Content -LiteralPath $marker -Raw).Trim() -ne $runId -or
        ((Get-Item -LiteralPath $executionRoot).Attributes -band [IO.FileAttributes]::ReparsePoint)) {
        return $false
    }
    return $true
}

try {
    if (-not (Test-Path -LiteralPath $PhpPath -PathType Leaf) -or -not (Test-Path -LiteralPath $MySqlDPath -PathType Leaf)) {
        throw 'Required PHP or MySQL executable is unavailable.'
    }
    $PhpPath = [IO.Path]::GetFullPath($PhpPath)
    $MySqlDPath = [IO.Path]::GetFullPath($MySqlDPath)
    $phpDir = Split-Path -Parent $PhpPath
    $extensionDir = Join-Path $phpDir 'ext'
    if (-not (Test-Path -LiteralPath (Join-Path $extensionDir 'php_mysqli.dll'))) { throw 'PHP mysqli extension is unavailable.' }
    $version = & $MySqlDPath --version
    if ($LASTEXITCODE -ne 0 -or $version -notmatch 'Ver 8\.4\.') { throw 'MySQL 8.4 is required.' }

    $root = Join-Path $tempBase ("lcda-mysql-" + $id)
    if (Test-Path -LiteralPath $root) { throw 'Execution directory already exists.' }
    [void](New-Item -ItemType Directory -Path $root)
    $root = [IO.Path]::GetFullPath($root)
    $data = Join-Path $root 'data'
    [void](New-Item -ItemType Directory -Path $data)
    Set-Content -LiteralPath (Join-Path $root 'owner.id') -Value $id -Encoding Ascii
    $env:LCDA_TEST_ID = $id
    $env:LCDA_QA_ROOT = $root
    $phpFlags = @('-d', "extension_dir=$extensionDir", '-d', 'extension=mysqli')
    $gateScript = Join-Path $repo 'tests\integration\mysql\php-gate.php'
    $modules = Invoke-TrackedPhp -Executable $PhpPath -Arguments ($phpFlags + @('-m')) -WorkingDirectory $root -TimeoutSeconds $PhpTimeoutSeconds -Label 'PHP module probe' -Quiet
    if ($modules.ExitCode -ne 0 -or -not (($modules.Stdout -split "`r?`n") -contains 'mysqli')) { throw 'PHP mysqli failed to load.' }

    $wpPhpArgs = @('-d', "extension_dir=$extensionDir", '-d', 'extension=mysqli', '-d', 'extension=zip',
        '-d', 'extension=curl', '-d', 'extension=mbstring', '-d', 'extension=openssl',
        '-d', 'extension=gd', '-d', 'extension=intl', '-d', 'extension=fileinfo')
    if ($Suite -in @('WpWoo', 'WpWooPayment', 'WpWooPaymentRace', 'WpWooPaymentHttp', 'WpWooPaymentAdmin', 'WpWooCancellation', 'WpWooRefundOps', 'WpWooDoor', 'Browser')) {
        if ($Fault -ne 'None') { throw 'Lifecycle faults are only supported by the SQL suite.' }
        if (-not $ArtifactDir) { $ArtifactDir = Join-Path (Split-Path -Parent $repo) 'lcda-qa-artifacts' }
        $env:LCDA_QA_ARTIFACT_DIR = [IO.Path]::GetFullPath($ArtifactDir)
        $preparer = Join-Path $repo 'tests\integration\wp-woo\prepare.php'
        $preflight = Invoke-TrackedPhp -Executable $PhpPath -Arguments ($wpPhpArgs + @($gateScript, $preparer, 'verify', $Suite.ToLowerInvariant())) -WorkingDirectory $root -TimeoutSeconds $PhpTimeoutSeconds -Label 'Archive preflight' -GateScriptIndex $wpPhpArgs.Count
        if ($preflight.ExitCode -ne 0) { throw 'Pinned archive verification failed; no MySQL process was started.' }
    }

    $listener = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback, 0)
    $listener.Start()
    $port = ([Net.IPEndPoint]$listener.LocalEndpoint).Port
    if ($Fault -ne 'PortConflict') { $listener.Stop(); $listener = $null }
    $baseDir = Split-Path -Parent (Split-Path -Parent $MySqlDPath)
    $initLog = Join-Path $root 'initialize-error.log'
    $initArgs = @('--no-defaults', '--no-monitor', (QuotedOption 'basedir' $baseDir),
        (QuotedOption 'datadir' $data), (QuotedOption 'log-error' $initLog), '--initialize-insecure')
    if ($Fault -eq 'InitFail') { $initArgs += '--lcda-invalid-initialization-option' }
    $initializer = New-OwnedProcess $MySqlDPath $initArgs $root
    if (-not $initializer.Start()) { throw 'Could not start MySQL initializer.' }
    $initTimeout = 120000
    if ($Fault -eq 'InitTimeout') { $initTimeout = 0 }
    if (-not $initializer.WaitForExit($initTimeout)) {
        $preserve = $true
        Stop-OwnedProcess $initializer 'MySQL initializer'
        throw 'MySQL initialization timed out; initializer stopped by its retained handle.'
    }
    if ($initializer.ExitCode -ne 0) {
        $preserve = $true
        throw "MySQL initialization failed with exit $($initializer.ExitCode)."
    }

    $dbName = 'lcda_' + $id
    $testPassword = ([guid]::NewGuid().ToString('N') + [guid]::NewGuid().ToString('N'))
    $rootPassword = ([guid]::NewGuid().ToString('N') + [guid]::NewGuid().ToString('N'))
    $initFile = Join-Path $root 'test-only-init.sql'
    @(
        "ALTER USER 'root'@'localhost' IDENTIFIED BY '$rootPassword';"
        "CREATE DATABASE $dbName CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
        "CREATE USER 'lcda_test'@'127.0.0.1' IDENTIFIED BY '$testPassword';"
        "GRANT ALL PRIVILEGES ON $dbName.* TO 'lcda_test'@'127.0.0.1';"
        "CREATE TABLE $dbName.lcda_run_owner (run_id char(32) NOT NULL PRIMARY KEY) ENGINE=InnoDB;"
        "INSERT INTO $dbName.lcda_run_owner (run_id) VALUES ('$id');"
    ) | Set-Content -LiteralPath $initFile -Encoding Ascii

    $serverLog = Join-Path $root 'mysql-error.log'
    $pidFile = Join-Path $root 'server.pid'
    $serverArgs = @(
        '--no-defaults', '--no-monitor', (QuotedOption 'basedir' $baseDir), (QuotedOption 'datadir' $data),
        "--port=$port", '--bind-address=127.0.0.1', '--mysqlx=OFF', '--skip-named-pipe',
        '--skip-shared-memory', '--skip-log-bin', '--skip-name-resolve',
        (QuotedOption 'init-file' $initFile), (QuotedOption 'log-error' $serverLog),
        (QuotedOption 'pid-file' $pidFile)
    )
    if ($Fault -eq 'ServerFail') { $serverArgs += '--lcda-invalid-server-option' }
    $server = New-OwnedProcess $MySqlDPath $serverArgs $root
    if (-not $server.Start()) { throw 'Could not start disposable MySQL server.' }

    $env:LCDA_TEST_PORT = [string]$port
    $env:LCDA_TEST_DATADIR = $data
    $env:LCDA_TEST_DB = $dbName
    $env:LCDA_TEST_PASSWORD = $testPassword
    $env:LCDA_TEST_PHP = $PhpPath
    $env:LCDA_TEST_EXTDIR = $extensionDir
    $env:LCDA_TEST_PIDFILE = $pidFile
    $env:LCDA_TEST_SERVER_PID = [string]$server.Id
    $runner = Join-Path $repo 'tests\integration\mysql\run.php'
    $ready = $false
    if ($Fault -eq 'PortConflict') {
        if (-not $server.WaitForExit(15000)) {
            $preserve = $true
            throw 'Port-conflict server did not exit within 15 seconds.'
        }
        $preserve = $true
        throw 'Port-conflict server exited without an ownership probe, as expected.'
    }
    for ($attempt = 0; $attempt -lt 40; $attempt++) {
        if ($server.HasExited) { break }
        $probe = Invoke-TrackedPhp -Executable $PhpPath -Arguments ($phpFlags + @($gateScript, $runner, 'probe')) -WorkingDirectory $root -TimeoutSeconds ([Math]::Min($PhpTimeoutSeconds, 5)) -Label 'MySQL identity probe' -GateScriptIndex $phpFlags.Count -Quiet
        if ($probe.ExitCode -eq 0) { $ready = $true; break }
        Start-Sleep -Milliseconds 500
    }
    if (-not $ready) {
        $preserve = $true
        throw 'Server startup or run-owned database identity probe failed; data retained for inspection.'
    }
    $serverVerified = $true
    if ($listener) { $listener.Stop(); $listener = $null }
    Remove-Item -LiteralPath $initFile -Force
    Write-Host "Disposable MySQL 8.4 ready: run $id, port $port, owned PID $($server.Id)"

    if ($Fault -eq 'ServerExited') {
        Stop-OwnedProcess $server 'Disposable MySQL server'
        Write-Host 'FAULT ServerExited: original server handle exited before cleanup'
    } elseif ($Fault -eq 'StalePid') {
        Set-Content -LiteralPath $pidFile -Value '999999999' -Encoding Ascii
        $preserve = $true
        Write-Host 'FAULT StalePid: PID file corrupted; no PID lookup will be used'
    } elseif ($Fault -eq 'UnrelatedPid') {
        $powerShellExe = (Get-Command powershell.exe -ErrorAction Stop).Source
        $unrelated = New-OwnedProcess $powerShellExe @('-NoProfile', '-NonInteractive', '-Command', '"Start-Sleep -Seconds 60"') $root
        if (-not $unrelated.Start()) { throw 'Could not start controlled unrelated helper.' }
        Set-Content -LiteralPath $pidFile -Value $unrelated.Id -Encoding Ascii
        $preserve = $true
        Write-Host 'FAULT UnrelatedPid: PID file points to controlled helper, not MySQL'
    } elseif ($Fault -eq 'UncertainProcess') {
        $serverVerified = $false
        $preserve = $true
        Write-Host 'FAULT UncertainProcess: server identity marked uncertain'
    } else {
        if ($Suite -in @('WpWoo', 'WpWooPayment', 'WpWooPaymentRace', 'WpWooPaymentHttp', 'WpWooPaymentAdmin', 'WpWooCancellation', 'WpWooRefundOps', 'WpWooDoor', 'Browser')) {
            $extract = Invoke-TrackedPhp -Executable $PhpPath -Arguments ($wpPhpArgs + @($gateScript, $preparer, 'extract', $Suite.ToLowerInvariant())) -WorkingDirectory $root -TimeoutSeconds $PhpTimeoutSeconds -Label 'Archive extraction' -GateScriptIndex $wpPhpArgs.Count
            if ($extract.ExitCode -ne 0) { throw 'Verified archive extraction failed.' }
            $setup = Join-Path $repo 'tests\integration\wp-woo\setup.php'
            $wpRunner = Join-Path $repo $(if ($Suite -eq 'Browser') { 'tests\integration\wp-woo\browser.php' } elseif ($Suite -eq 'WpWooPayment') { 'tests\integration\wp-woo\payment-fixtures.php' } elseif ($Suite -eq 'WpWooPaymentRace') { 'tests\integration\wp-woo\payment-concurrency.php' } elseif ($Suite -eq 'WpWooPaymentHttp') { 'tests\integration\wp-woo\payment-http.php' } elseif ($Suite -eq 'WpWooPaymentAdmin') { 'tests\integration\wp-woo\payment-admin.php' } elseif ($Suite -eq 'WpWooCancellation') { 'tests\integration\wp-woo\cancellation.php' } elseif ($Suite -eq 'WpWooRefundOps') { 'tests\integration\wp-woo\refund-operations.php' } elseif ($Suite -eq 'WpWooDoor') { 'tests\integration\wp-woo\door.php' } else { 'tests\integration\wp-woo\run.php' })
            if ($Suite -in @('WpWooPayment', 'WpWooPaymentRace', 'WpWooPaymentHttp', 'WpWooPaymentAdmin', 'WpWooCancellation', 'WpWooRefundOps', 'WpWooDoor', 'Browser')) { $env:LCDA_QA_ORDER_STORAGE = $OrderStorage }
            foreach ($phase in @('config', 'install', 'activate')) {
                $setupResult = Invoke-TrackedPhp -Executable $PhpPath -Arguments ($wpPhpArgs + @($gateScript, $setup, $phase, $Suite)) -WorkingDirectory $root -TimeoutSeconds $PhpTimeoutSeconds -Label "WordPress $phase" -GateScriptIndex $wpPhpArgs.Count
                if ($setupResult.ExitCode -ne 0) { throw "WordPress $phase failed." }
            }
            $raceArgs = @{}
            if ($Suite -eq 'Browser') {
                Write-Host "Browser session directory: $root"
                Write-Host "Wait for browser.ready, then read browser.json for URLs and synthetic credentials."
                Write-Host "Stop: New-Item -ItemType File -Path '$root\browser.stop'"
            }
            if ($Suite -eq 'WpWooPaymentRace') {
                $raceArgs = @{ JobBarrierReadyPath = (Join-Path $root 'race-job-ready'); JobBarrierReleasePath = (Join-Path $root 'race-job-go'); MinimumJobProcesses = 5 }
            }
            $wpResult = Invoke-TrackedPhp -Executable $PhpPath -Arguments ($wpPhpArgs + @($gateScript, $wpRunner)) -WorkingDirectory $root -TimeoutSeconds $PhpTimeoutSeconds -Label "WordPress/WooCommerce $Suite suite" -GateScriptIndex $wpPhpArgs.Count @raceArgs
            if ($wpResult.ExitCode -ne 0) { throw "WordPress/WooCommerce $Suite suite failed with exit $($wpResult.ExitCode)." }
        } else {
            $sqlResult = Invoke-TrackedPhp -Executable $PhpPath -Arguments ($phpFlags + @($gateScript, $runner)) -WorkingDirectory $root -TimeoutSeconds $PhpTimeoutSeconds -Label 'SQL integration suite' -GateScriptIndex $phpFlags.Count
            if ($sqlResult.ExitCode -ne 0) { throw "SQL integration suite failed with exit $($sqlResult.ExitCode)." }
        }
    }
    $exitCode = 0
} catch {
    Write-Error $_.Exception.Message -ErrorAction Continue
    if ($root -and (Test-Path -LiteralPath $root)) {
        foreach ($logName in @('initialize-error.log', 'mysql-error.log')) {
            $log = Join-Path $root $logName
            if (Test-Path -LiteralPath $log) {
                Write-Host "Diagnostics from $logName"
                Get-Content -LiteralPath $log -Tail 40 | Write-Host
            }
        }
    }
} finally {
    [Environment]::SetEnvironmentVariable('LCDA_QA_ORDER_STORAGE', $priorOrderStorage, 'Process')
    if ($listener) { try { $listener.Stop() } catch { $preserve = $true } }
    if ($activePhpJob) {
        try {
            if ($activePhpJob.ActiveCount() -gt 0) { $activePhpJob.Terminate() }
            $phpDeadline = [DateTime]::UtcNow.AddSeconds(10)
            while ($activePhpJob.ActiveCount() -gt 0 -and [DateTime]::UtcNow -lt $phpDeadline) { Start-Sleep -Milliseconds 100 }
            if ($activePhpJob.ActiveCount() -ne 0 -or -not $activePhpProcess.WaitForExit(10000)) { throw 'PHP process exit remains uncertain.' }
            $activePhpProcess.Dispose()
            $activePhpJob.Dispose()
            $activePhpProcess = $null
            $activePhpJob = $null
        } catch {
            Write-Error $_.Exception.Message -ErrorAction Continue
            $preserve = $true
            $exitCode = 1
        }
    }
    try {
        Stop-OwnedProcess $server 'Disposable MySQL server'
        Stop-OwnedProcess $initializer 'MySQL initializer'
    } catch {
        Write-Error $_.Exception.Message -ErrorAction Continue
        $preserve = $true
        $exitCode = 1
    }
    if ($unrelated) {
        $survived = -not $unrelated.HasExited
        Write-Host "FAULT UnrelatedPid helper survived MySQL cleanup: $survived"
        if (-not $survived) { $exitCode = 1 }
        try { Stop-OwnedProcess $unrelated 'Controlled fault helper' } catch { $exitCode = 1 }
    }
    try {
        if ($root -and (Assert-ExecutionRoot $root $id $tempBase)) {
            if ($initFile -and (Test-Path -LiteralPath $initFile) -and
                ($null -eq $server -or $server.HasExited) -and
                ($null -eq $initializer -or $initializer.HasExited) -and $null -eq $activePhpJob) {
                Remove-Item -LiteralPath $initFile -Force
            }
            if (-not $serverVerified -and $server) { $preserve = $true }
            if ($preserve) {
                Write-Host "Preserved run-owned directory for manual recovery: $root"
            } elseif (($null -eq $server -or $server.HasExited) -and
                ($null -eq $initializer -or $initializer.HasExited) -and $null -eq $activePhpJob) {
                $links = @(Get-ChildItem -LiteralPath $root -Recurse -Force -Attributes ReparsePoint -ErrorAction Stop)
                if ($links.Count -ne 0) { throw 'Reparse point found; no directory was deleted.' }
                Remove-Item -LiteralPath $root -Recurse -Force
                Write-Host "Removed execution-owned directory $root"
            } else {
                throw 'A run-owned process may still be using the data directory.'
            }
        } elseif ($root) {
            throw 'Execution directory ownership could not be verified; no files were deleted.'
        }
    } catch {
        Write-Error $_.Exception.Message -ErrorAction Continue
        $exitCode = 1
    }
}
exit $exitCode
