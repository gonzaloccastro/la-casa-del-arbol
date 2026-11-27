using System;
using System.ComponentModel;
using System.Diagnostics;
using System.IO;
using System.Runtime.InteropServices;
using System.Text;
using System.Threading.Tasks;
using Microsoft.Win32.SafeHandles;

// Windows PowerShell 5.1 cannot request CREATE_SUSPENDED through Process.Start.
// Keep the original CreateProcess process/thread handles; never reopen by PID.
public sealed class LcdaQaPhpProcess : IDisposable {
    const uint CreateSuspended = 0x00000004, CreateNoWindow = 0x08000000;
    const uint StartfUseStdHandles = 0x00000100, HandleFlagInherit = 0x00000001;
    const uint WaitObject0 = 0, WaitTimeout = 0x102, WaitFailed = 0xffffffff;
    const uint GenericRead = 0x80000000, FileShareRead = 1, FileShareWrite = 2, OpenExisting = 3;
    IntPtr process, thread;
    public StreamReader StandardOutput { get; private set; }
    public StreamReader StandardError { get; private set; }
    public IntPtr Handle { get { return process; } }

    [StructLayout(LayoutKind.Sequential)]
    struct SecurityAttributes { public int Length; public IntPtr SecurityDescriptor; public int InheritHandle; }
    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
    struct StartupInfo {
        public int Size; public string Reserved, Desktop, Title;
        public int X, Y, XSize, YSize, XCountChars, YCountChars, FillAttribute, Flags;
        public short ShowWindow, Reserved2Size;
        public IntPtr Reserved2, StdInput, StdOutput, StdError;
    }
    [StructLayout(LayoutKind.Sequential)]
    struct ProcessInfo { public IntPtr Process, Thread; public int ProcessId, ThreadId; }

    [DllImport("kernel32.dll", SetLastError = true)]
    static extern bool CreatePipe(out IntPtr read, out IntPtr write, ref SecurityAttributes attributes, int size);
    [DllImport("kernel32.dll", SetLastError = true)]
    static extern bool SetHandleInformation(IntPtr handle, uint mask, uint flags);
    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    static extern IntPtr CreateFileW(string name, uint access, uint share, ref SecurityAttributes attributes,
        uint disposition, uint flags, IntPtr templateFile);
    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    static extern bool CreateProcessW(string application, StringBuilder command, IntPtr processAttributes,
        IntPtr threadAttributes, bool inheritHandles, uint flags, IntPtr environment,
        string directory, ref StartupInfo startup, out ProcessInfo info);
    [DllImport("kernel32.dll", SetLastError = true)] static extern uint ResumeThread(IntPtr thread);
    [DllImport("kernel32.dll", SetLastError = true)] static extern bool TerminateProcess(IntPtr process, uint exitCode);
    [DllImport("kernel32.dll", SetLastError = true)] static extern uint WaitForSingleObject(IntPtr handle, uint milliseconds);
    [DllImport("kernel32.dll", SetLastError = true)] static extern bool GetExitCodeProcess(IntPtr process, out uint code);
    [DllImport("kernel32.dll", SetLastError = true)] static extern bool CloseHandle(IntPtr handle);

    static void Close(ref IntPtr handle) { if (handle != IntPtr.Zero) { CloseHandle(handle); handle = IntPtr.Zero; } }
    static void Check(bool success, string operation) {
        if (!success) throw new Win32Exception(Marshal.GetLastWin32Error(), operation + " failed");
    }
    static StreamReader Reader(ref IntPtr read) {
        var safe = new SafeFileHandle(read, true);
        read = IntPtr.Zero;
        try { return new StreamReader(new FileStream(safe, FileAccess.Read, 4096, false), Encoding.UTF8, true); }
        catch { safe.Dispose(); throw; }
    }

    public static LcdaQaPhpProcess StartSuspended(string executable, string arguments, string directory) {
        IntPtr outRead = IntPtr.Zero, outWrite = IntPtr.Zero, errRead = IntPtr.Zero, errWrite = IntPtr.Zero;
        IntPtr input = IntPtr.Zero;
        StreamReader stdout = null, stderr = null;
        var attributes = new SecurityAttributes { Length = Marshal.SizeOf(typeof(SecurityAttributes)), InheritHandle = 1 };
        ProcessInfo pi = new ProcessInfo();
        LcdaQaPhpProcess result = null;
        try {
            Check(CreatePipe(out outRead, out outWrite, ref attributes, 0), "CreatePipe stdout");
            Check(CreatePipe(out errRead, out errWrite, ref attributes, 0), "CreatePipe stderr");
            Check(SetHandleInformation(outRead, HandleFlagInherit, 0), "SetHandleInformation stdout");
            Check(SetHandleInformation(errRead, HandleFlagInherit, 0), "SetHandleInformation stderr");
            input = CreateFileW("NUL", GenericRead, FileShareRead | FileShareWrite, ref attributes,
                OpenExisting, 0, IntPtr.Zero);
            if (input == new IntPtr(-1)) { input = IntPtr.Zero; throw new Win32Exception(Marshal.GetLastWin32Error(), "Open NUL failed"); }
            // Allocate managed readers before creating the suspended process.
            stdout = Reader(ref outRead);
            stderr = Reader(ref errRead);
            var startup = new StartupInfo { Size = Marshal.SizeOf(typeof(StartupInfo)), Flags = (int)StartfUseStdHandles,
                StdInput = input, StdOutput = outWrite, StdError = errWrite };
            var command = new StringBuilder("\"" + executable + "\" " + arguments);
            Check(CreateProcessW(executable, command, IntPtr.Zero, IntPtr.Zero, true,
                CreateSuspended | CreateNoWindow, IntPtr.Zero, directory, ref startup, out pi), "CreateProcessW");
            result = new LcdaQaPhpProcess { process = pi.Process, thread = pi.Thread,
                StandardOutput = stdout, StandardError = stderr };
            pi.Process = pi.Thread = IntPtr.Zero;
            stdout = stderr = null;
            return result;
        } catch {
            // No thread has been resumed. Close only the exact handles returned by CreateProcess.
            if (result != null) { result.Terminate(); result.WaitForExit(10000); result.Dispose(); }
            else if (pi.Process != IntPtr.Zero) {
                TerminateProcess(pi.Process, 1);
                WaitForSingleObject(pi.Process, 10000);
            }
            throw;
        } finally {
            if (stdout != null) stdout.Dispose();
            if (stderr != null) stderr.Dispose();
            Close(ref outRead); Close(ref outWrite); Close(ref errRead); Close(ref errWrite);
            Close(ref input); Close(ref pi.Thread); Close(ref pi.Process);
        }
    }
    public void Resume(bool simulateFailure) {
        uint previous = ResumeThread(simulateFailure ? IntPtr.Zero : thread);
        if (previous == 0xffffffff) throw new Win32Exception(Marshal.GetLastWin32Error(), "ResumeThread failed");
        if (previous != 1) throw new InvalidOperationException("Unexpected primary thread suspend count: " + previous);
    }
    public void Terminate() {
        if (!HasExited) Check(TerminateProcess(process, 1), "TerminateProcess");
    }
    public bool WaitForExit(int milliseconds) {
        uint result = WaitForSingleObject(process, (uint)milliseconds);
        if (result == WaitFailed) throw new Win32Exception(Marshal.GetLastWin32Error(), "WaitForSingleObject failed");
        return result == WaitObject0;
    }
    public bool HasExited { get { return WaitForExit(0); } }
    public int ExitCode {
        get {
            if (!HasExited) throw new InvalidOperationException("PHP process is still running");
            uint code; Check(GetExitCodeProcess(process, out code), "GetExitCodeProcess");
            return unchecked((int)code);
        }
    }
    public void Dispose() {
        if (StandardOutput != null) StandardOutput.Dispose();
        if (StandardError != null) StandardError.Dispose();
        Close(ref thread); Close(ref process);
    }
}

public static class LcdaQaPhpOutput {
    // Continue draining after the limit so child writers never block on full pipes.
    public static Task<string> Drain(StreamReader reader, int limit) {
        return Task.Run(() => {
            var output = new StringBuilder();
            var buffer = new char[4096];
            int count;
            bool truncated = false;
            while ((count = reader.Read(buffer, 0, buffer.Length)) > 0) {
                int remaining = limit - output.Length;
                if (remaining > 0) output.Append(buffer, 0, Math.Min(remaining, count));
                if (count > remaining) truncated = true;
            }
            if (truncated) output.Append("\n[output truncated]\n");
            return output.ToString();
        });
    }
}
