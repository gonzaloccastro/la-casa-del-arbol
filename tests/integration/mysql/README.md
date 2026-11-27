# Disposable MySQL SQL integration suite

Run on Windows PowerShell 5.1 or newer from the repository root:

```powershell
powershell.exe -NoProfile -File .\tools\qa-mysql.ps1
```

PHP phases use `CreateProcessW(CREATE_SUSPENDED)`, then assign the retained process handle to a new execution-owned Windows Job Object before `ResumeThread`. This covers the module probe and PHP child workers. `-PhpTimeoutSeconds` sets a bounded timeout per phase (default: 180 seconds). Stdout and stderr drain concurrently with a 1 MiB diagnostic cap per stream. Timeout and interruption terminate only the owned job; cleanup waits for zero active processes before deleting run data. A crash between suspended creation and job assignment can leave a suspended PHP process; it cannot execute application code, but its run directory requires manual recovery. Windows 10+ supports creation-time [`PROC_THREAD_ATTRIBUTE_JOB_LIST`](https://learn.microsoft.com/en-us/windows/win32/api/processthreadsapi/nf-processthreadsapi-updateprocthreadattribute), which would narrow that crash window. It requires an extended startup attribute list plus explicit inherited-handle management for the redirected streams; this fix uses the smaller suspended-create/assign path and does not claim atomic crash recovery. Run `powershell.exe -NoProfile -File .\tools\test-qa-php-process.ps1` for controlled lifecycle fault tests without starting MySQL.

The script uses the PHP 8.2 and MySQL 8.4 binaries bundled with Local by default. Override `-PhpPath` and `-MySqlDPath` to select other binaries. It creates a new data directory under the system temporary directory and starts MySQL on loopback with `--no-monitor`. The initializer and server are launched as tracked .NET Process objects. Cleanup terminates only through those retained process handles and waits for exit; a PID file is never used to select a process to stop. Before tests, the authenticated connection verifies the run marker, data directory, port, PID file path, and the server PID against the retained handle. This also detects an unexpected monitor child. No Local site or database is opened.

Initialization has a 120 second timeout. Errors before server identity is verified preserve the run directory for diagnosis, as do uncertain process exit and corrupted identity evidence. After a verified run, cleanup removes only the exact run directory once both owned processes have exited. A failed run prints the MySQL error logs. An abrupt termination of PowerShell may bypass its `finally` block; inspect the preserved run marker and logs, then confirm no process uses the data directory before manual removal. Never use an old PID file alone to select a process for termination.

Controlled lifecycle fault scenarios are available through `-Fault`. They create only execution-owned processes and data:

| Fault | Expected result |
|---|---|
| `InitFail`, `InitTimeout` | Nonzero exit; initializer stopped through its handle; directory preserved |
| `ServerFail`, `PortConflict` | Nonzero exit; no SQL suite; directory preserved |
| `ServerExited` | Original server exits before cleanup; directory removed |
| `StalePid`, `UnrelatedPid`, `UncertainProcess` | No PID-based termination; directory preserved; controlled unrelated helper survives MySQL cleanup |

For example: powershell.exe -NoProfile -File .\tools\qa-mysql.ps1 -Fault UnrelatedPid. Fault runs that preserve data require manual cleanup after verifying that their owned processes exited. The fault assertions exercise failure paths; successful ordinary runs alone do not prove PID reuse safety.

This suite extracts the payment-attempt `CREATE TABLE` declaration from the plugin source and executes it with InnoDB. It tests the production SQL protocol with separate PHP/MySQL connections, but does **not** execute WordPress `dbDelta`, plugin PHP functions, WooCommerce, or a payment transport. `php qa.php static` is unchanged and does not run this suite.
