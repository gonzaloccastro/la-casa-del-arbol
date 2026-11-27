# Execution-owned PHP process group. A Windows Job Object also contains PHP's child workers.
if (-not ('LcdaQaPhpProcess' -as [type])) { Add-Type -Path (Join-Path $PSScriptRoot 'qa-php-native.cs') }
if (-not ('LcdaQaPhpJob' -as [type])) {
    Add-Type -TypeDefinition @'
using System;
using System.ComponentModel;
using System.Diagnostics;
using System.Runtime.InteropServices;

public sealed class LcdaQaPhpJob : IDisposable {
    const uint KillOnJobClose = 0x2000;
    IntPtr handle;

    [StructLayout(LayoutKind.Sequential)]
    struct BasicLimit {
        public long PerProcessUserTimeLimit, PerJobUserTimeLimit;
        public uint LimitFlags;
        public IntPtr MinimumWorkingSetSize, MaximumWorkingSetSize;
        public uint ActiveProcessLimit;
        public UIntPtr Affinity;
        public uint PriorityClass, SchedulingClass;
    }
    [StructLayout(LayoutKind.Sequential)]
    struct IoCounters {
        public ulong ReadOperationCount, WriteOperationCount, OtherOperationCount;
        public ulong ReadTransferCount, WriteTransferCount, OtherTransferCount;
    }
    [StructLayout(LayoutKind.Sequential)]
    struct ExtendedLimit {
        public BasicLimit BasicLimitInformation;
        public IoCounters IoInfo;
        public IntPtr ProcessMemoryLimit, JobMemoryLimit, PeakProcessMemoryUsed, PeakJobMemoryUsed;
    }
    [StructLayout(LayoutKind.Sequential)]
    struct BasicAccounting {
        public long TotalUserTime, TotalKernelTime, ThisPeriodTotalUserTime, ThisPeriodTotalKernelTime;
        public uint TotalPageFaultCount, TotalProcesses, ActiveProcesses, TotalTerminatedProcesses;
    }

    [DllImport("kernel32.dll", SetLastError = true)] static extern IntPtr CreateJobObject(IntPtr security, string name);
    [DllImport("kernel32.dll", SetLastError = true)] static extern bool SetInformationJobObject(IntPtr job, int infoClass, ref ExtendedLimit info, int length);
    [DllImport("kernel32.dll", SetLastError = true)] static extern bool QueryInformationJobObject(IntPtr job, int infoClass, out BasicAccounting info, int length, out int returned);
    [DllImport("kernel32.dll", SetLastError = true)] static extern bool AssignProcessToJobObject(IntPtr job, IntPtr process);
    [DllImport("kernel32.dll", SetLastError = true)] static extern bool TerminateJobObject(IntPtr job, uint exitCode);
    [DllImport("kernel32.dll", SetLastError = true)] static extern bool CloseHandle(IntPtr handle);

    public LcdaQaPhpJob() {
        handle = CreateJobObject(IntPtr.Zero, null);
        if (handle == IntPtr.Zero) throw new Win32Exception(Marshal.GetLastWin32Error(), "CreateJobObject failed");
        var info = new ExtendedLimit();
        info.BasicLimitInformation.LimitFlags = KillOnJobClose;
        if (!SetInformationJobObject(handle, 9, ref info, Marshal.SizeOf(typeof(ExtendedLimit)))) {
            int error = Marshal.GetLastWin32Error(); CloseHandle(handle); handle = IntPtr.Zero;
            throw new Win32Exception(error, "SetInformationJobObject failed");
        }
    }
    public void Assign(IntPtr processHandle, bool simulateFailure) {
        if (!AssignProcessToJobObject(handle, simulateFailure ? IntPtr.Zero : processHandle))
            throw new Win32Exception(Marshal.GetLastWin32Error(), "AssignProcessToJobObject failed");
    }
    public uint ActiveCount() {
        BasicAccounting info; int returned;
        if (!QueryInformationJobObject(handle, 1, out info, Marshal.SizeOf(typeof(BasicAccounting)), out returned))
            throw new Win32Exception(Marshal.GetLastWin32Error(), "QueryInformationJobObject failed");
        return info.ActiveProcesses;
    }
    public void Terminate() {
        if (!TerminateJobObject(handle, 1)) throw new Win32Exception(Marshal.GetLastWin32Error(), "TerminateJobObject failed");
    }
    public void Dispose() { if (handle != IntPtr.Zero) { CloseHandle(handle); handle = IntPtr.Zero; } }
}
'@
}

function Quote-PhpArgument([string]$value) {
    if ($value.Contains('"') -or $value.EndsWith('\')) { throw 'Unsupported PHP argument quoting.' }
    return '"' + $value + '"'
}

function Invoke-TrackedPhp {
    param(
        [string]$Executable, [string[]]$Arguments, [string]$WorkingDirectory,
        [ValidateRange(1, 3600)][int]$TimeoutSeconds,
        [string]$Label,
        [int]$GateScriptIndex = -1,
        [switch]$Quiet,
        [switch]$InterruptAfterStart,
        [switch]$InjectCreateFailure,
        [switch]$InjectAssignFailure,
        [switch]$InterruptBeforeAssign,
        [switch]$InterruptBeforeResume,
        [switch]$InjectResumeFailure,
        [switch]$SimulateUncertainExit,
        [string]$JobBarrierReadyPath = '',
        [string]$JobBarrierReleasePath = '',
        [int]$MinimumJobProcesses = 0
    )
    $job = New-Object LcdaQaPhpJob
    $process = $null
    $gateFile = $null
    if ($GateScriptIndex -ge 0) {
        if ($GateScriptIndex -ge $Arguments.Count) { throw 'Invalid PHP gate script index.' }
        $gateFile = Join-Path $WorkingDirectory ('php-gate-' + [guid]::NewGuid().ToString('N') + '.ready')
        $before = @($Arguments[0..$GateScriptIndex])
        $after = if ($GateScriptIndex + 1 -lt $Arguments.Count) { @($Arguments[($GateScriptIndex + 1)..($Arguments.Count - 1)]) } else { @() }
        $Arguments = @($before) + @($gateFile) + @($after)
    }
    $nativeArguments = (($Arguments | ForEach-Object { Quote-PhpArgument $_ }) -join ' ')
    $started = $false
    $assigned = $false
    $verified = $false
    $outTask = $null
    $errTask = $null
    $exitCode = 1
    $timedOut = $false
    $normalExit = $false
    $unexpectedDescendant = $false
    try {
        if ($InjectCreateFailure) { $Executable = Join-Path $WorkingDirectory ('missing-php-' + [guid]::NewGuid().ToString('N') + '.exe') }
        $process = [LcdaQaPhpProcess]::StartSuspended($Executable, $nativeArguments, $WorkingDirectory)
        $started = $true
        $script:activePhpProcess = $process
        $script:activePhpJob = $job
        if ($InterruptBeforeAssign) { throw 'Controlled interruption before PHP job assignment.' }
        $job.Assign($process.Handle, [bool]$InjectAssignFailure)
        $assigned = $true
        if ($InterruptBeforeResume) { throw 'Controlled interruption before PHP thread resume.' }
        $outTask = [LcdaQaPhpOutput]::Drain($process.StandardOutput, 1048576)
        $errTask = [LcdaQaPhpOutput]::Drain($process.StandardError, 1048576)
        $process.Resume([bool]$InjectResumeFailure)
        if ($gateFile) {
            $gateDraft = $gateFile + '.tmp'
            [IO.File]::WriteAllText($gateDraft, "go`n", [Text.Encoding]::ASCII)
            [IO.File]::Move($gateDraft, $gateFile)
        }
        if ($InterruptAfterStart) { Start-Sleep -Milliseconds 200; throw 'Controlled PHP phase interruption.' }
        if ($JobBarrierReadyPath) {
            if (-not $JobBarrierReleasePath -or $MinimumJobProcesses -lt 2) { throw 'Invalid PHP job barrier.' }
            $barrierDeadline = [DateTime]::UtcNow.AddSeconds($TimeoutSeconds)
            while (-not (Test-Path -LiteralPath $JobBarrierReadyPath -PathType Leaf) -and
                -not $process.HasExited -and [DateTime]::UtcNow -lt $barrierDeadline) { Start-Sleep -Milliseconds 25 }
            if (-not (Test-Path -LiteralPath $JobBarrierReadyPath -PathType Leaf)) { throw 'PHP job barrier was not reached.' }
            if ($job.ActiveCount() -lt $MinimumJobProcesses) { throw 'PHP worker Job Object containment not proven.' }
            [IO.File]::WriteAllText($JobBarrierReleasePath, 'go', [Text.Encoding]::ASCII)
        }
        if (-not $process.WaitForExit($TimeoutSeconds * 1000)) {
            $timedOut = $true
            throw "$Label exceeded $TimeoutSeconds seconds."
        }
        $exitCode = $process.ExitCode
        $normalExit = $true
    } finally {
        if ($started) {
            try {
                if (-not $assigned) { $process.Terminate() }
                if ($normalExit) {
                    $settle = [DateTime]::UtcNow.AddMilliseconds(500)
                    while ($job.ActiveCount() -gt 0 -and [DateTime]::UtcNow -lt $settle) { Start-Sleep -Milliseconds 25 }
                }
                if ($assigned -and $job.ActiveCount() -gt 0) {
                    if ($normalExit) { $unexpectedDescendant = $true }
                    $job.Terminate()
                }
                $deadline = [DateTime]::UtcNow.AddSeconds(10)
                while ($job.ActiveCount() -gt 0 -and [DateTime]::UtcNow -lt $deadline) { Start-Sleep -Milliseconds 100 }
                if ($job.ActiveCount() -ne 0 -or -not $process.WaitForExit(10000)) { throw 'PHP job exit could not be verified.' }
                if ($outTask -and -not $outTask.Wait(10000)) { throw 'PHP stdout drain did not finish.' }
                if ($errTask -and -not $errTask.Wait(10000)) { throw 'PHP stderr drain did not finish.' }
                if ($SimulateUncertainExit) { throw 'Controlled missing PHP exit evidence.' }
                $verified = $true
            } catch {
                $script:preserve = $true
                Write-Error "PHP lifecycle uncertain for $Label`: $($_.Exception.Message)" -ErrorAction Continue
            }
        } else { $verified = $true }
        if ($verified) {
            if (-not $Quiet -and $started -and $outTask -and $outTask.Result) { Write-Host ($outTask.Result.TrimEnd()) }
            if (-not $Quiet -and $started -and $errTask -and $errTask.Result) { Write-Host ($errTask.Result.TrimEnd()) }
            if ($process) { $process.Dispose() }
            $job.Dispose()
            $script:activePhpProcess = $null
            $script:activePhpJob = $null
        }
        if ($gateFile -and (Test-Path -LiteralPath $gateFile)) {
            if ($verified) { Remove-Item -LiteralPath $gateFile -Force }
            else { $script:preserve = $true }
        }
    }
    if (-not $verified) {
        $script:preserve = $true
        throw "PHP lifecycle uncertain for $Label; preserve execution directory."
    }
    if ($unexpectedDescendant) { throw "$Label exited with an active child process; the owned job was terminated." }
    if ($timedOut) { throw "$Label timed out." }
    return [pscustomobject]@{ ExitCode = $exitCode; Stdout = if ($outTask) { $outTask.Result } else { '' }; Stderr = if ($errTask) { $errTask.Result } else { '' } }
}
