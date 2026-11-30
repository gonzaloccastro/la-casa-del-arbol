# Disposable WordPress/WooCommerce schema QA

From the repository root, on Windows PowerShell 5.1 or newer:

```powershell
powershell.exe -NoProfile -File .\tools\qa-mysql.ps1 -Suite WpWoo
```

The default artifact directory is `lcda-qa-artifacts`, beside the repository directory. Use `-ArtifactDir` to select another directory containing the exact two pinned ZIP files. The archive versions, names, SHA-256 hashes and official distribution URLs are in [artifacts.json](artifacts.json). The runner rejects missing, changed, corrupt, unsafe or incorrectly versioned archives before it starts MySQL. It verifies each archive again before extraction. The PHP 8.2 and MySQL 8.4 paths can be overridden with `-PhpPath` and `-MySqlDPath`; the defaults point to Local's bundled binaries, **not** to a Local site or database.

WooCommerce's `woocommerce.php` header in the pinned archive says `11.2.0`, while its bundled `readme.txt` says `Stable tag: 11.1.2`. Both values are checked. [WooCommerce's release troubleshooting documentation](https://developer.woocommerce.com/docs/contribution/releases/troubleshooting/) explains that a released ZIP can contain the previous stable tag in its frozen readme. The plugin header is checked as the executable version.

The runner creates a GUID-named temporary directory, data directory, loopback port, MySQL process, database and credentials per execution. The preexisting MySQL runner retains initializer and server process handles, checks the authenticated database marker, data directory, port and PID identity before any WordPress write, and deletes only its verified run directory after owned processes exit. Every `wp-config.php` load repeats the database identity probe before WordPress starts. A failed or uncertain startup preserves the directory for inspection. An abrupt PowerShell termination can bypass `finally`; inspect the marker and logs and verify no process uses the data directory before manual removal. Never stop a process based only on a PID file.

Each PHP phase starts suspended and is assigned to a new execution-owned Windows Job Object before its primary thread resumes. The phase timeout is bounded (`-PhpTimeoutSeconds`, default 180 seconds); stdout and stderr drain concurrently with a 1 MiB diagnostic cap per stream. Timeout or interruption terminates only the owned job; cleanup requires verified exit of the PHP process and all descendants. If exit cannot be verified, the runner preserves its directory for manual recovery. An abrupt parent crash after suspended creation but before assignment may leave a suspended PHP process and directory requiring manual recovery; no PHP application code can run in that interval. Controlled lifecycle tests: `powershell.exe -NoProfile -File .\tools\test-qa-php-process.ps1`.

The extracted site exists only under the run directory. A temporary MU plugin blocks WordPress HTTP, mail, cron scheduling and automatic updates before WooCommerce or Casa Eventos load. No web server is started; ticket checkout remains closed. Casa Eventos is copied from the checkout and each copied file is hash compared. The test does not use Payway credentials or make payment calls.

The suite checks a fresh installation from the plugin's `init` hook, then runs the actual `CasaEventos\Commerce\install_payment_attempts()` and WordPress `dbDelta()` migration. Its v1 fixture reproduces the payment-attempt table declaration in historical commit `0d35557` (`plugins/casa-eventos/inc/commerce/payment-attempts.php`, `PAYMENT_ATTEMPT_SCHEMA = 1`). It checks historical row preservation, new empty dispatch hashes, repeat migration, InnoDB indexes, and a controlled failure using a nonalterable v1-shaped view. It verifies the option remains v1 and `prepare_payment_attempt()` fails closed. This slice does not run payment dispatch or concurrency workers.

Run the independent, single-process real payment fixture in a fresh disposable database:

```powershell
powershell.exe -NoProfile -File .\tools\qa-mysql.ps1 -Suite WpWooPayment
```

It creates a published future Event and ticket variation through Casa Eventos and Woo CRUD, then uses the real guest reservation and checkout functions to create a pending order. It verifies the frozen ARS 200.00 ticket subtotal, ARS 30.00 service fee, ARS 230.00 order total, durable attempt preparation, unknown dispatch claim, single-use authorization and replay denial. It records the Woo HPOS mode actually used by that run. No Payway transport, order settlement, stock reduction, ticket issuance or public checkout activation occurs. The schema migration suite uses a different execution-owned database and retains its failure-injection view fixture.

For runner failure propagation checks, setting `LCDA_QA_PAYMENT_FAIL=1` for one invocation makes the fixture exit 1 after verifying offline guards; the runner must return nonzero and clean its owned processes and directory.

`php qa.php static` remains a separate command and has no MySQL dependency.

Run real payment concurrency against separate disposable legacy and HPOS installations:

```powershell
powershell.exe -NoProfile -File .\tools\qa-payment-concurrency.ps1
```

Each competing worker and the final-state verifier has a separate WordPress bootstrap and MySQL connection inside the run-owned PHP Job Object. The verifier starts after the competing workers exit and reads Woo orders and variation stock through fresh Woo CRUD objects. The injected HTTP callback records local POST invocations; the offline guard blocks external HTTP. Timeout and ambiguous responses must both classify as `uncertain`, retain the reservation, and leave the Woo order unpaid without tickets.

The crash-after-consumption scenario verifies the durable state after `consume_payment_dispatch()` and terminates that worker before any simulated POST. It does not interrupt the complete `dispatch_payway_payment()` orchestration between consumption and its network POST, so it does not establish full coverage of that crash window or exactly-once network delivery.

Run the payment operations admin screen and manual verification against each order datastore:

```powershell
powershell.exe -NoProfile -File .\tools\qa-mysql.ps1 -Suite WpWooPaymentAdmin -OrderStorage Legacy
powershell.exe -NoProfile -File .\tools\qa-mysql.ps1 -Suite WpWooPaymentAdmin -OrderStorage Hpos
```

Each run asserts its Woo storage mode, invokes the production admin registration, renderers and manual action, and checks persisted ledger, reservation, ticket and Woo CRUD records. The provider GET is intercepted with synthetic responses after the run-owned offline guard; no external HTTP or payment POST is sent. A second WordPress/MySQL process pauses inside a manual lookup while automatic recovery attempts to claim the same lease.

Run cancellation safety against both datastores:

```powershell
powershell.exe -NoProfile -File .\tools\qa-mysql.ps1 -Suite WpWooCancellation -OrderStorage Legacy
powershell.exe -NoProfile -File .\tools\qa-mysql.ps1 -Suite WpWooCancellation -OrderStorage Hpos
```

These runs use real Event, reservation, Woo order, ticket, mail and refund ledgers with synthetic verified payment evidence. The independent cancellation worker tests the event lock across two WordPress/MySQL connections. The offline guard blocks outbound HTTP and mail; no payment POST or external refund request is made. For cancelled events, a full refund request is the V1 commercial default and still requires external evidence before completion. The existing T6 technical path can select partial units; this test does not broaden or endorse partial refunds as the cancelled-event policy. The functional Ticketing V1 contract specifies full refunds, while the existing T6 implementation permits partial selections. That discrepancy remains for a separate product decision.
