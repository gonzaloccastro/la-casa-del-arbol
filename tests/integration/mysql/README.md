# Disposable MySQL SQL integration suite

Run on Windows PowerShell 5.1 or newer from the repository root:

```powershell
powershell.exe -NoProfile -File .\tools\qa-mysql.ps1
```

The script uses the PHP 8.2 and MySQL 8.4 binaries bundled with Local by default. Override `-PhpPath` and `-MySqlDPath` to select other binaries. It creates a new data directory under the system temporary directory, starts only its own loopback MySQL process, and removes that directory after the run. It never opens a Local site or database. On failure it prints the MySQL error log before cleanup. A failed process ownership check leaves the process and directory intact for manual inspection. PowerShell errors run the cleanup block; force-killing PowerShell can bypass it. For an orphan, verify the run marker, data directory, PID file, executable path, and database identity before stopping that exact process or removing its directory.

This suite extracts the payment-attempt `CREATE TABLE` declaration from the plugin source and executes it with InnoDB. It tests the production SQL protocol with separate PHP/MySQL connections, but does **not** execute WordPress `dbDelta`, plugin PHP functions, WooCommerce, or a payment transport. `php qa.php static` is unchanged and does not run this suite.
