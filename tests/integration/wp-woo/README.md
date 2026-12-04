# Disposable WordPress/WooCommerce schema QA

## Browser session (Windows)

The Browser suite requires the two existing pinned archives plus
`astra-4.13.0.zip` and `wordpress-7.1.2-es_AR.zip` from
[browser-artifacts.json](browser-artifacts.json), in the
same artifact directory. The archives are pinned by SHA-256 and verified
before MySQL starts. Astra 4.13.0 is the parent for the repository's
real `la-casa-del-arbol` 0.7.0 child theme; no generic fallback is used.
The Browser installation sets `WPLANG=es_AR` and copies only the four known `.mo`
catalogs from the official core language pack; it does not execute PHP from that
pack or download translations at runtime. The theme already uses `wp_date()`.
The regression checks Spanish month/weekday formatting and rendered page locale.

Run from the repository root in a dedicated PowerShell terminal:

```powershell
# Optional explicit override: reservations/checkout only, in this disposable web runtime.
$env:LCDA_QA_BROWSER_CHECKOUT = '1'
powershell.exe -NoProfile -File .\tools\qa-mysql.ps1 -Suite Browser -PhpTimeoutSeconds 3600
```

The console prints the exact session directory after installation. In a second terminal,
set `$qaRun` to that printed directory. Wait for `browser.ready`, then retrieve the URLs
and random password (never commit this manifest):

```powershell
Test-Path -LiteralPath "$qaRun\browser.ready"
Get-Content -LiteralPath "$qaRun\browser.json" | ConvertFrom-Json
# Stop normally; the original terminal verifies owned process exit and removes the run.
New-Item -ItemType File -Path "$qaRun\browser.stop"
```

Accounts are `qa-admin` (Administrator) and `qa-programador` (Programador), with the
generated password in `browser.json`. Its `admin`, `organizer`, `buyer` and `event`
properties are exact runtime URLs. Orders and reservations are synthetic, unpaid;
the additional prepared attempt has a clearly synthetic recovery display row.
No dispatch, provider evidence, or settlement is performed. Reservations expire normally.

The PHP 8.2.29 built-in server is sufficient for sequential manual QA. It binds only
127.0.0.1 on an allocated port; a collision fails readiness rather than accepting another
server. The router rejects other Host headers and non-loopback clients. Every WP boot
uses the existing authenticated DB ownership probe. PHP and browser descendants remain
inside the existing Windows Job Object. Normal stop cleans the owned tree; the timeout
also terminates the job and is reported as a failure, not a successful session.

Payment is forcibly disabled in the router, inherited Payway environment variables are
removed before browser startup, and existing HTTP/mail/cron guards remain active. The
checkout override requires the exact environment value `1`, the disposable MU plugin,
and a request through this router. Omit it for closed checkout testing.

For an automated bootstrap/HTTP/Chrome DOM/cleanup smoke:

```powershell
$env:LCDA_QA_BROWSER_SMOKE = '1'
$env:LCDA_QA_BROWSER_CHECKOUT = '1'
powershell.exe -NoProfile -File .\tools\qa-mysql.ps1 -Suite Browser -PhpTimeoutSeconds 3600
Remove-Item Env:LCDA_QA_BROWSER_SMOKE
Remove-Item Env:LCDA_QA_BROWSER_CHECKOUT
```

Smoke uses Chrome at its standard Program Files path and a run-owned profile; manual
QA can use Edge or Chrome. No automation package or global installation is needed.
The suite copies and hash-checks the real child theme, activates Astra/LCDA,
inserts the existing Home and Agenda patterns with the Lienzo template, sets a
static Home, and creates synthetic navigation menus. Routes are `/`, `/agenda/`
(`?mes=YYYY-MM`, `?categoria=slug`), and `/evento/{slug}/`. Checkout and buyer
status use the existing plugin's `wp-admin/admin-post.php` handlers and CSS.
The checkout override remains confined to this disposable router.

With both smoke and checkout flags set, Node 22's built-in WebSocket drives
Chrome through CDP inside the existing Job Object: rendered Home/Agenda/Event,
quantity changes, real form POSTs, buyer data, pending order and buyer status,
CSRF rejection, administrator/organizer screens and form operations, and XLSX.
It checks overflow at desktop/mobile sizes and records console/network results.
Page requests to external origins are blocked and reported as failures.
Screenshots and sanitized results survive cleanup in the run-unique temporary
`lcda-browser-evidence-{run-id}-{timestamp}` directory printed by the suite. Raw POSTs,
cookie secrets and synthetic credentials remain inside the disposable run and
are removed by normal cleanup. Inspect the screenshots before claiming visual
acceptance; automated dimensions alone do not establish it. A closed-checkout
smoke (omit `LCDA_QA_BROWSER_CHECKOUT`) runs login/HTTP checks only.

During a manual session with the checkout override, create `$qaRun\browser.test`
to run the same acceptance inside the owned Job Object without reinstalling.
Read `browser.test.result`, `acceptance.log` and `acceptance-error.log` in that
run directory. Each invocation has a separate evidence directory. A failed
last invocation makes normal shutdown fail; reruns are explicit. Stop using
`browser.stop` as above. Do not start a separate uncontained browser process.

The repository supplies approved logos, self-hosted fonts, styles and scripts.
`browser-content.php` adds six synthetic cultural events in the next calendar
month (Buenos Aires time), on days 3, 7, 12, 18, 22 and 26, with varied times,
descriptions, title lengths and five categories. The first four are featured.
The manifest's `agenda_month` selects that month; the default Agenda still shows
the current month by contract. `visual_events` lists the six exact event URLs.
`one_event_agenda` selects Cine, with exactly one card; the third event exercises
a long title on Home, Agenda, Single and related cards.

Original geometric illustrations are generated with the runtime's existing GD
extension and uploaded through WordPress: six posters in 4:5, 1:1, 2:3 and 4:3
ratios, plus five landscape hero slides. They are temporary QA artwork, not
approved editorial photography, and use no external images or fonts. The Home
pattern's hero URLs are replaced only in the disposable page content. Instagram
retains its labelled SVG placeholders. No theme source or CSS is changed.

The original commerce events stay unlisted, with their identities, dates, stock,
reservations and pending-order snapshots intact. The buyer event receives only
a poster and description; its synthetic title and ARS 100 price remain explicit.
Contact menus are synthetic loopback links. Generated uploads, database data and
credentials live only in the owned temporary runtime and never enter Git.

The acceptance captures Home, six-event Agenda, buyer Single, long-title Single,
one-event filtered Agenda, checkout, pending order and buyer status at 1440 and
390 pixels. Captures are native 900px-high viewport tiles with 100px overlap:
`{page}-{width}.png`, then `-part2.png`, `-part3.png`, etc. This avoids Chrome's
full-page capture changing responsive layout or leaving masonry images blank.
It waits for all page images to decode before capturing and checks
image loading, exact event/category counts, navigation and horizontal overflow.
The existing buyer and operator smoke remains the financial-closure regression;
no provider transaction or payment dispatch is added.
Payment UI and financial completion remain outside this runtime. Do not use it for concurrency
claims; use the existing separate-process integration suites.

The historical “Solicitud inválida” report remains unresolved without its original
request/session trace. The valid browser journey must pass, while altered HMAC
and changed-session requests must return 403. Those negative controls reproduce
the message but do not establish the cause of the historical incident.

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
