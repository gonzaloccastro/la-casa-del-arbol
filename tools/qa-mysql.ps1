<#
.SYNOPSIS
Runs SQL integration tests in a new, execution-owned MySQL 8.4 instance.
#>
param(
    [string]$PhpPath = "$env:APPDATA\Local\lightning-services\php-8.2.29+0\bin\win64\php.exe",
    [string]$MySqlDPath = "$env:APPDATA\Local\lightning-services\mysql-8.4.0+2\bin\win64\bin\mysqld.exe"
)

$ErrorActionPreference = 'Stop'
$exitCode = 1
$server = $null
$root = $null
$data = $null
$id = [guid]::NewGuid().ToString('N')
$tempBase = [IO.Path]::GetFullPath([IO.Path]::GetTempPath()).TrimEnd('\')
$repo = Split-Path -Parent $PSScriptRoot
$serverStart = $null

function QuotedOption([string]$name, [string]$value) {
    return '--' + $name + '="' + $value + '"'
}

function Assert-OwnedProcess($process, [string]$executable, [string]$executionRoot, [datetime]$started) {
    if ($null -eq $process -or $process.HasExited) { return $false }
    $record = Get-Process -Id $process.Id -ErrorAction Stop
    $actual = [IO.Path]::GetFullPath($record.Path)
    $recordedId = (Get-Content -LiteralPath (Join-Path $executionRoot 'mysql.pid') -Raw).Trim()
    if (-not [string]::Equals($actual, $executable, [StringComparison]::OrdinalIgnoreCase) -or
        $recordedId -ne [string]$process.Id -or $record.StartTime -lt $started.AddSeconds(-2)) {
        throw 'MySQL parent PID or executable does not match this run; leaving process and directory intact.'
    }
    return $true
}

function Get-OwnedChild([string]$executionRoot, [string]$executable, [datetime]$started) {
    $pidFile = Join-Path $executionRoot 'server.pid'
    if (-not (Test-Path -LiteralPath $pidFile)) { return $null }
    $pidText = (Get-Content -LiteralPath $pidFile -Raw).Trim()
    if ($pidText -notmatch '^[0-9]+$') { throw 'Invalid MySQL child PID file.' }
    $child = Get-Process -Id ([int]$pidText) -ErrorAction SilentlyContinue
    if ($null -eq $child) { return $null }
    if (-not [string]::Equals([IO.Path]::GetFullPath($child.Path), $executable, [StringComparison]::OrdinalIgnoreCase)) {
        throw 'MySQL child PID points to an unrelated process.'
    }
    if ($child.StartTime -lt $started.AddSeconds(-2)) { throw 'MySQL child predates this execution.' }
    return $child
}

try {
    if (-not (Test-Path -LiteralPath $PhpPath -PathType Leaf) -or -not (Test-Path -LiteralPath $MySqlDPath -PathType Leaf)) {
        throw 'Required PHP or MySQL executable is unavailable.'
    }
    $PhpPath = [IO.Path]::GetFullPath($PhpPath)
    $MySqlDPath = [IO.Path]::GetFullPath($MySqlDPath)
    $phpDir = Split-Path -Parent $PhpPath
    $extensionDir = Join-Path $phpDir 'ext'
    if (-not (Test-Path -LiteralPath (Join-Path $extensionDir 'php_mysqli.dll'))) {
        throw 'PHP mysqli extension is unavailable.'
    }
    $modules = & $PhpPath -d "extension_dir=$extensionDir" -d extension=mysqli -m
    if ($LASTEXITCODE -ne 0 -or -not ($modules -contains 'mysqli')) { throw 'PHP mysqli failed to load.' }
    $version = & $MySqlDPath --version
    if ($LASTEXITCODE -ne 0 -or $version -notmatch 'Ver 8\.4\.') { throw 'MySQL 8.4 is required.' }

    $root = Join-Path $tempBase ("lcda-mysql-" + $id)
    if (Test-Path -LiteralPath $root) { throw 'Execution directory already exists.' }
    [void](New-Item -ItemType Directory -Path $root)
    $root = [IO.Path]::GetFullPath($root)
    $data = Join-Path $root 'data'
    [void](New-Item -ItemType Directory -Path $data)
    Set-Content -LiteralPath (Join-Path $root 'owner.id') -Value $id -Encoding Ascii

    $listener = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback, 0)
    $listener.Start()
    $port = ([Net.IPEndPoint]$listener.LocalEndpoint).Port
    $listener.Stop()
    $baseDir = Split-Path -Parent (Split-Path -Parent $MySqlDPath)
    $initOut = Join-Path $root 'initialize.stdout.log'
    $initErr = Join-Path $root 'initialize.stderr.log'
    $initArgs = @('--no-defaults', (QuotedOption 'basedir' $baseDir), (QuotedOption 'datadir' $data), '--initialize-insecure')
    & $MySqlDPath @initArgs 1>$initOut 2>$initErr
    if ($LASTEXITCODE -ne 0) { throw "MySQL data initialization failed with exit $LASTEXITCODE." }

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
    $serverOut = Join-Path $root 'mysql.stdout.log'
    $serverErr = Join-Path $root 'mysql.stderr.log'
    $serverArgs = @(
        '--no-defaults', (QuotedOption 'basedir' $baseDir), (QuotedOption 'datadir' $data),
        "--port=$port", '--bind-address=127.0.0.1', '--mysqlx=OFF', '--skip-named-pipe',
        '--skip-shared-memory', '--skip-log-bin', '--skip-name-resolve',
        (QuotedOption 'init-file' $initFile), (QuotedOption 'log-error' $serverLog),
        (QuotedOption 'pid-file' (Join-Path $root 'server.pid'))
    )
    $serverStart = Get-Date
    $server = Start-Process -FilePath $MySqlDPath -ArgumentList $serverArgs -WindowStyle Hidden -PassThru -RedirectStandardOutput $serverOut -RedirectStandardError $serverErr
    Set-Content -LiteralPath (Join-Path $root 'mysql.pid') -Value $server.Id -Encoding Ascii
    if (-not (Assert-OwnedProcess $server $MySqlDPath $root $serverStart)) { throw 'MySQL server exited during startup.' }

    $env:LCDA_TEST_ID = $id
    $env:LCDA_TEST_PORT = [string]$port
    $env:LCDA_TEST_DATADIR = $data
    $env:LCDA_TEST_DB = $dbName
    $env:LCDA_TEST_PASSWORD = $testPassword
    $env:LCDA_TEST_PHP = $PhpPath
    $env:LCDA_TEST_EXTDIR = $extensionDir
    $runner = Join-Path $repo 'tests\integration\mysql\run.php'
    $ready = $false
    for ($attempt = 0; $attempt -lt 40; $attempt++) {
        if ($server.HasExited) { break }
        & $PhpPath -d "extension_dir=$extensionDir" -d extension=mysqli $runner probe 2>$null
        if ($LASTEXITCODE -eq 0) { $ready = $true; break }
        Start-Sleep -Milliseconds 500
    }
    if (-not $ready) { throw 'Disposable MySQL ownership probe failed or server did not become ready.' }
    Remove-Item -LiteralPath $initFile -Force
    Write-Host "Disposable MySQL 8.4 ready: run $id, port $port, PID $($server.Id)"
    & $PhpPath -d "extension_dir=$extensionDir" -d extension=mysqli $runner
    if ($LASTEXITCODE -ne 0) { throw "SQL integration suite failed with exit $LASTEXITCODE." }
    $exitCode = 0
} catch {
    Write-Error $_.Exception.Message -ErrorAction Continue
    if ($root -and (Test-Path -LiteralPath $root)) {
        foreach ($logName in @('initialize.stdout.log', 'initialize.stderr.log', 'mysql-error.log', 'mysql.stderr.log')) {
            $log = Join-Path $root $logName
            if (Test-Path -LiteralPath $log) {
                Write-Host "Diagnostics from $logName"
                Get-Content -LiteralPath $log -Tail 40 | Write-Host
            }
        }
    }
} finally {
    $safe = $false
    if ($root -and $data -and (Test-Path -LiteralPath $root)) {
        $expectedRoot = [IO.Path]::GetFullPath((Join-Path $tempBase ("lcda-mysql-" + $id)))
        $marker = Join-Path $root 'owner.id'
        $safe = [string]::Equals($root, $expectedRoot, [StringComparison]::OrdinalIgnoreCase) -and
            $root.StartsWith(($tempBase + '\'), [StringComparison]::OrdinalIgnoreCase) -and
            (Test-Path -LiteralPath $marker) -and
            ((Get-Content -LiteralPath $marker -Raw).Trim() -eq $id) -and
            -not ((Get-Item -LiteralPath $root).Attributes -band [IO.FileAttributes]::ReparsePoint)
    }
    if ($safe -and $server) {
        try {
            $hadPidFile = Test-Path -LiteralPath (Join-Path $root 'server.pid')
            $child = Get-OwnedChild $root $MySqlDPath $serverStart
            if (Assert-OwnedProcess $server $MySqlDPath $root $serverStart) {
                Stop-Process -Id $server.Id -Force
                $server.WaitForExit(10000) | Out-Null
            }
            if (-not $hadPidFile) {
                throw 'MySQL child PID file is missing; parent stopped, directory retained for manual inspection.'
            }
            if ($child -and -not $child.HasExited) {
                $checkedChild = Get-OwnedChild $root $MySqlDPath $serverStart
                if ($checkedChild -and $checkedChild.Id -eq $child.Id) {
                    Stop-Process -Id $child.Id -Force
                    $child.WaitForExit(10000) | Out-Null
                }
            }
            if ($child -and (Get-Process -Id $child.Id -ErrorAction SilentlyContinue)) { throw 'Owned MySQL child did not exit.' }
        } catch {
            Write-Error $_.Exception.Message -ErrorAction Continue
            $safe = $false
        }
    }
    if ($safe -and ($null -eq $server -or $server.HasExited)) {
        $links = @(Get-ChildItem -LiteralPath $root -Recurse -Force -Attributes ReparsePoint -ErrorAction SilentlyContinue)
        if ($links.Count -eq 0) {
            Remove-Item -LiteralPath $root -Recurse -Force
            Write-Host "Removed execution-owned directory $root"
        } else {
            Write-Error 'Reparse point found; leaving execution directory intact.' -ErrorAction Continue
            $exitCode = 1
        }
    } elseif ($root) {
        Write-Error 'Ownership or process exit could not be verified; no directory was deleted.' -ErrorAction Continue
        $exitCode = 1
    }
}
exit $exitCode
