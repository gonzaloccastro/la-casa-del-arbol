<# Controlled PHP lifecycle fault suite; no MySQL or LocalWP site is started. #>
param([string]$PhpPath = "$env:APPDATA\Local\lightning-services\php-8.2.29+0\bin\win64\php.exe")
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'qa-php-process.ps1')
$repo = Split-Path -Parent $PSScriptRoot
$gate = Join-Path $repo 'tests\integration\mysql\php-gate.php'
$fixture = Join-Path $repo 'tests\integration\mysql\php-lifecycle-fixture.php'
$id = [guid]::NewGuid().ToString('N')
$tempBase = [IO.Path]::GetFullPath([IO.Path]::GetTempPath()).TrimEnd('\')
$root = [IO.Path]::GetFullPath((Join-Path $tempBase ('lcda-php-test-' + $id)))
$script:preserve = $false
$unrelated = $null
$exitCode = 1

function Check($condition, [string]$message) {
    if (-not $condition) { throw $message }
    Write-Host "PASS $message"
}
function Run-Fixture([string]$mode, [int]$timeout, [switch]$interrupt, [switch]$uncertain, [string]$marker = '',
    [switch]$createFailure, [switch]$assignFailure, [switch]$beforeAssign, [switch]$beforeResume,
    [switch]$resumeFailure, [switch]$quiet) {
    $args = @($gate, $fixture, $mode)
    if ($marker) { $args += $marker }
    return Invoke-TrackedPhp -Executable $PhpPath -Arguments $args -WorkingDirectory $root `
        -TimeoutSeconds $timeout -Label "fixture $mode" -GateScriptIndex 0 -InterruptAfterStart:$interrupt `
        -InjectCreateFailure:$createFailure -InjectAssignFailure:$assignFailure -InterruptBeforeAssign:$beforeAssign `
        -InterruptBeforeResume:$beforeResume -InjectResumeFailure:$resumeFailure -SimulateUncertainExit:$uncertain -Quiet:$quiet
}

try {
    if (Test-Path -LiteralPath $root) { throw 'Fault test directory already exists.' }
    [void](New-Item -ItemType Directory -Path $root)
    Set-Content -LiteralPath (Join-Path $root 'owner.id') -Value $id -Encoding Ascii

    $ok = Run-Fixture 'normal' 5
    Check ($ok.ExitCode -eq 0 -and $ok.Stdout -match 'fixture stdout' -and $null -eq $script:activePhpJob) 'normal completion and stdout capture'
    $failed = Run-Fixture 'nonzero' 5
    Check ($failed.ExitCode -eq 17 -and $failed.Stderr -match 'fixture stderr' -and $null -eq $script:activePhpJob) 'nonzero exit and stderr capture'
    $already = Run-Fixture 'normal' 5
    Check ($already.ExitCode -eq 0 -and $null -eq $script:activePhpJob) 'already-exited PHP cleanup'

    $large = Run-Fixture 'large' 10 -quiet
    Check ($large.ExitCode -eq 0 -and $large.Stdout.Length -lt 1050000 -and $large.Stderr.Length -lt 1050000 -and
        $large.Stdout.Contains('[output truncated]') -and $large.Stderr.Contains('[output truncated]')) 'large stdout and stderr drained with bounded diagnostics'

    $blocked = Join-Path $root 'before-assignment.executed'
    try { Run-Fixture 'normal' 5 -createFailure -marker $blocked | Out-Null; throw 'Creation failure was accepted.' }
    catch { Check ($_.Exception.Message -match 'CreateProcessW') 'CreateProcess failure is reported' }
    Check (-not (Test-Path -LiteralPath $blocked) -and $null -eq $script:activePhpJob) 'creation failure executes no PHP code'
    try { Run-Fixture 'normal' 5 -beforeAssign -marker $blocked | Out-Null; throw 'Pre-assignment interruption was accepted.' }
    catch { Check ($_.Exception.Message -match 'before PHP job assignment') 'pre-assignment interruption terminates suspended process' }
    try { Run-Fixture 'normal' 5 -assignFailure -marker $blocked | Out-Null; throw 'Assignment failure was accepted.' }
    catch { Check ($_.Exception.Message -match 'AssignProcessToJobObject failed') 'native assignment failure terminates suspended process' }
    Check (-not (Test-Path -LiteralPath $blocked) -and $null -eq $script:activePhpJob) 'uncontained PHP never executes application code'
    try { Run-Fixture 'normal' 5 -beforeResume -marker $blocked | Out-Null; throw 'Pre-resume interruption was accepted.' }
    catch { Check ($_.Exception.Message -match 'before PHP thread resume') 'pre-resume interruption terminates contained process' }
    try { Run-Fixture 'normal' 5 -resumeFailure -marker $blocked | Out-Null; throw 'Resume failure was accepted.' }
    catch { Check ($_.Exception.Message -match 'ResumeThread failed') 'native ResumeThread failure terminates contained process' }
    Check (-not (Test-Path -LiteralPath $blocked) -and $null -eq $script:activePhpJob) 'failed resume executes no PHP code'
    $contained = Join-Path $root 'contained.executed'
    $containedResult = Run-Fixture 'normal' 5 -marker $contained
    Check ($containedResult.ExitCode -eq 0 -and (Test-Path -LiteralPath $contained)) 'application code runs only after contained resume'

    $start = [DateTime]::UtcNow
    try { Run-Fixture 'sleep' 1 -marker (Join-Path $root 'timeout.started') | Out-Null; throw 'Timeout was accepted.' }
    catch { Check ($_.Exception.Message -match 'exceeded 1 seconds') 'timeout terminates owned PHP' }
    Check ((Test-Path -LiteralPath (Join-Path $root 'timeout.started')) -and $null -eq $script:activePhpJob -and
        ([DateTime]::UtcNow - $start).TotalSeconds -lt 12) 'timeout exit verified before cleanup'

    try { Run-Fixture 'sleep' 5 -interrupt -marker (Join-Path $root 'interrupt.started') | Out-Null; throw 'Interruption was accepted.' }
    catch { Check ($_.Exception.Message -match 'Controlled PHP phase interruption') 'interrupted phase terminates owned PHP' }
    Check ((Test-Path -LiteralPath $root) -and $null -eq $script:activePhpJob) 'run directory remains until child exit verified'

    $unrelatedInfo = New-Object System.Diagnostics.ProcessStartInfo
    $unrelatedInfo.FileName = $PhpPath
    $unrelatedInfo.Arguments = '"' + $fixture + '" sleep'
    $unrelatedInfo.WorkingDirectory = $root
    $unrelatedInfo.UseShellExecute = $false
    $unrelatedInfo.CreateNoWindow = $true
    $unrelatedInfo.WindowStyle = [System.Diagnostics.ProcessWindowStyle]::Hidden
    $unrelated = New-Object System.Diagnostics.Process
    $unrelated.StartInfo = $unrelatedInfo
    if (-not $unrelated.Start()) { throw 'Controlled unrelated helper failed to start.' }
    try { Run-Fixture 'child' 1 -marker (Join-Path $root 'child.started') | Out-Null; throw 'Child timeout was accepted.' }
    catch { Check ($_.Exception.Message -match 'exceeded 1 seconds') 'job terminates PHP descendants on timeout' }
    Check ((Test-Path -LiteralPath (Join-Path $root 'child.started')) -and -not $unrelated.HasExited -and
        $null -eq $script:activePhpJob) 'spawned PHP child terminated while unrelated process survives'

    try { Run-Fixture 'normal' 5 -uncertain | Out-Null; throw 'Uncertain exit was accepted.' }
    catch { Check ($_.Exception.Message -match 'lifecycle uncertain') 'uncertain exit fails closed' }
    Check ($script:preserve -and (Test-Path -LiteralPath $root) -and $null -ne $script:activePhpJob) 'uncertain exit preserves owned directory and handles'
    Check ($script:activePhpJob.ActiveCount() -eq 0 -and $script:activePhpProcess.WaitForExit(10000)) 'manual recovery verifies zero owned PHP processes'
    $script:activePhpProcess.Dispose()
    $script:activePhpJob.Dispose()
    $script:activePhpProcess = $null
    $script:activePhpJob = $null
    $script:preserve = $false
    $exitCode = 0
} catch {
    Write-Error $_.Exception.Message -ErrorAction Continue
} finally {
    if ($unrelated) {
        try {
            if (-not $unrelated.HasExited) { $unrelated.Kill() }
            if (-not $unrelated.WaitForExit(10000)) { throw 'Controlled unrelated helper did not exit.' }
            $unrelated.Dispose()
        } catch { $script:preserve = $true; $exitCode = 1 }
    }
    if ($script:activePhpJob) { $script:preserve = $true; $exitCode = 1 }
    if ($root -and (Test-Path -LiteralPath $root)) {
        $expected = [IO.Path]::GetFullPath((Join-Path $tempBase ('lcda-php-test-' + $id)))
        $safe = [string]::Equals($root, $expected, [StringComparison]::OrdinalIgnoreCase) -and
            $root.StartsWith(($tempBase + '\'), [StringComparison]::OrdinalIgnoreCase) -and
            (Get-Content -LiteralPath (Join-Path $root 'owner.id') -Raw).Trim() -eq $id -and
            -not ((Get-Item -LiteralPath $root).Attributes -band [IO.FileAttributes]::ReparsePoint)
        if (-not $safe -or $script:preserve) { Write-Host "Preserved fault-test directory: $root"; $exitCode = 1 }
        else {
            $links = @(Get-ChildItem -LiteralPath $root -Recurse -Force -Attributes ReparsePoint -ErrorAction Stop)
            if ($links.Count -gt 0) { Write-Host 'Reparse point found; no fault-test directory deleted.'; $exitCode = 1 }
            else { Remove-Item -LiteralPath $root -Recurse -Force; Write-Host 'PASS owned fault-test directory removed after verified exits' }
        }
    }
}
exit $exitCode
