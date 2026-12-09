# First Payway sandbox E2E: readiness and runbook

Task `LCDA-FIRST-PAYWAY-SANDBOX-E2E-READINESS`, inspected 2026-11-30 at local `main` `e31c66341328b27ed7361d24a393d29993c05989`, then prepared on `chore/payway-sandbox-readiness`. This is source and offline-test evidence only. No active WordPress installation, merchant account, Payway API, payment, or production system was inspected. [Project status](../project-status.md) is the roadmap; [Payway browser and hosted checkout record](payway-browser-checkout.md) contains the provider evidence and unresolved Forms decision. Neither this procedure nor a passing test opens sales.

## Readiness checklist and current result

| Check | Local result | Required evidence in the authorized disposable environment |
|---|---|---|
| Public gates | Source defaults `casa_eventos/t3_checkout_enabled` to false; `LCDA_PAYWAY_BROWSER_PAYMENT_ENABLED` must be exactly true in addition. No browser card form or hosted redirect is registered. Runtime unverified. | Verify both gates closed before setup and after teardown. Enable only the selected sandbox path after all preflight checks pass. |
| Order and attempt | Woo pending order, reservation, unique `LCDA-` reference, ARS minor-unit total, and one active attempt are implemented. | Match event, reservation, Woo order, buyer total, currency, two price decimals, reference and amount immediately before initiation. |
| Dispatch and uncertainty | A durable claim consumes a one-use authorization before the only POST. Unknown, timeout and ambiguous replies retain the reservation and require lookup; offline replay tests include a new attempt key after timeout. | Capture sanitized attempt state and outbound request count; never repeat initiation for the same reservation while uncertain. |
| Verified settlement | Authenticated PaymentList/PaymentInfo identity checks and reconciliation exist; a POST reply or browser return cannot settle. | Prove one matching provider payment with reference, site, amount, ARS, stable numeric ID and final status. |
| Recovery | Five-minute worker, at most six attempts, manual verification and intervention path exist. | Verify cron actually runs, a read-only lookup works for this merchant, and an unresolved result remains held for manual review. |
| Browser payment path | Token endpoint is gated; offline client is not enqueued. Forms/link creation is not implemented. | Choose and approve one product and complete its separately reviewed browser/server integration before a full buyer E2E. |

## Merchant configuration and external dependencies

The existing sandbox token API reads `LCDA_PAYWAY_SANDBOX_MERCHANT_ID`, `LCDA_PAYWAY_SANDBOX_SITE_ID` (eight digits) and `LCDA_PAYWAY_SANDBOX_PRIVATE_API_KEY` from the process environment. Put secrets in disposable runtime configuration outside Git, WordPress options, logs and test output. The private key must be available to PHP and the recovery worker. `LCDA_PAYWAY_BROWSER_PAYMENT_ENABLED` is a PHP boolean constant, not an environment variable. The checkout filter is `casa_eventos/t3_checkout_enabled`; scope its enabling callback to the disposable QA installation. Both should be absent/false until the authorized payment window. A sandbox public key, Forms PCI key and template are **conditional on the selected browser product** and are not consumed by the current code. Do not add placeholder values to source or infer their variable names.

Before the first transaction, the owner must obtain from Payway and verify for the actual merchant/site: sandbox entitlement and selected product; site and merchant identity; current API and browser URLs; private/public keys and, for Forms, PCI key and template; supported cards, method IDs, BIN source, installments and fraud/3DS rules; amount units and ARS support; callback, success, cancellation and return URL contract and authentication; reference mapping into PaymentList `siteOperationId` and PaymentInfo `site_transaction_id`; stable numeric payment ID and final status; duplicate creation and uncertain-creation lookup semantics; link lifetime. The existing lookup adapter contract is confirmed in source, but **Forms and payment-link compatibility with it is unverified**. A Payway-created form or link and a browser return are never payment evidence. The owner and acquirer/qualified PCI adviser must resolve payment-page scope and controls before enabling any card collection. See the [Forms compatibility record](payway-browser-checkout.md#hosted-checkout-investigation--2026-11-29).

## Preflight for a separately authorized sandbox purchase

1. Record written authorization for the exact disposable environment, merchant/site and sandbox transaction. Create a fresh, isolated WordPress/WooCommerce database and files, with HTTPS, outbound traffic limited to approved sandbox hosts, test-only email destination and no production data or credentials. Record plugin revision, WP/Woo/PHP versions, HPOS mode and UTC time. Do not reuse an existing LocalWP installation or database.
2. Install the candidate revision and WooCommerce; verify plugin activation, payment-attempt/recovery/reservation/ticket schemas, cron schedule and admin payment operations. Keep the checkout filter false and payment constant absent. Confirm public event CTA, checkout start and payment POST remain closed. Run the offline suites first.
3. Obtain the Payway product decision and mapping evidence above. Implement and review the chosen payment-specific browser/server flow under a separate approved scope if needed. Forms requires its own `/validate`, redirect and return handling; the current nine-field token endpoint is not a Forms endpoint. Confirm callback/return URLs use the disposable HTTPS origin, are reachable if required, and cannot confirm payment without authenticated lookup. Confirm notification signature/authentication if Payway requires notifications.
4. Inject the merchant/site/key through the isolated process environment, verify PHP and cron see the expected **identity and presence only**, and perform an authorized read-only sandbox authentication/lookup check. Do not print key values. Confirm Payway says the selected product and site are enabled. A healthcheck alone does not verify merchant identity or lookup compatibility.
5. Create a synthetic event and ticket type with a small, positive ARS price and stock in QA. Verify Woo taxes are disabled for this flow, price decimals are two, pending order total equals the reservation snapshot in integer centavos, and event/variation/quantity match. Record the server-created `LCDA-` reference once; require uniqueness and exact match to the attempt/order before any payment initiation. Verify the buyer email sink and ticket rows start empty.
6. Run injected synthetic approved, rejected, unknown and timeout cases and a repeat submit with the same and a new attempt key. Require at most one outbound POST per reservation, zero tickets from POST/return alone, and retained stock while uncertain. Verify recovery can perform read-only lookup and manual intervention is available. Stop on any mismatch or missing evidence.
7. Only after steps 1–6 pass and the separate transaction authorization is in force, enable `casa_eventos/t3_checkout_enabled` in the isolated installation and set `LCDA_PAYWAY_BROWSER_PAYMENT_ENABLED` to boolean `true` **only if the reviewed token browser flow is the chosen path**. For a separately implemented hosted path, use its separately reviewed gate; do not repurpose the token gate. Restrict access to QA testers, verify the public routes in that runtime, and use one test buyer/order/reference. Never point sandbox credentials or gates at production.

The first actual sandbox purchase is a later, separately authorized operation. At that time, execute one buyer submission through the approved product, record the single initiation and sanitized response, then perform authenticated read-only lookup before accepting any result. Do not replay a timed-out creation or POST. The exact card/test scenario and any Payway-side test data must come from the merchant's current sandbox instructions.

## Expected outcomes and evidence

| Scenario | Required result |
|---|---|
| Approved | POST/return alone leaves payment pending. A single authenticated lookup matching reference, site, amount, currency, final approved status and numeric ID permits Woo `payment_complete`, one settled attempt and exactly the reserved ticket quantity. Repeating reconciliation changes no payment completion or ticket count. |
| Rejected | A reported rejection alone remains pending. Verified final decline settles as declined, leaves Woo unpaid, issues zero tickets and releases the reservation according to the ledger. A later conflicting approval becomes a manual financial incident. |
| Unknown or missing lookup | Keep Woo unpaid, ticket count zero and capacity held; schedule read-only retry for the same reference. Do not create another attempt or payment link. Escalate to manual intervention after bounded retries. |
| Timeout/connection loss | Assume initiation might have reached Payway. Keep the attempt uncertain and stock held; no second POST, including with a new attempt key. Reconcile by authenticated lookup or manual Payway investigation. |

For each case, retain a sanitized timeline: UTC timestamp and code revision; event/reservation/order/attempt IDs and merchant reference; frozen amount/currency; gate state; count and type of outbound calls (no tokens, keys, PAN or response bodies); Payway-side payment ID and authenticated lookup fields with secrets removed; attempt/recovery/reservation states; Woo order status, transaction ID and payment-completion count; ticket row count and quantity before/after replay; stock/hold before/after; buyer email sink entries; and any admin audit/incident code. Compare DB rows and Woo CRUD results in the disposable runtime. Do not claim exactly-once issuance from a browser success page or email alone.

## Rollback and cleanup

Close the QA gates first and stop new checkout starts. For every uncertain attempt, retain the isolated database, reference and capacity until an authenticated final result or documented manual resolution; do not delete records, release stock, refund or retry creation merely to clean up. Perform read-only lookup and review the payment operations screen. If a payment is approved, verify tickets and buyer communication before closing the incident. Any refund is a separate authorized financial action. After all attempts are terminal and evidence is exported with secrets removed, disable cron for the disposable site, remove its environment credentials, destroy only the isolated QA files/database and test inbox, and verify production/public gates were never changed. A code rollback does not reverse a provider payment.

## Release decision

This preparation is suitable for source review and offline regression, but the first sandbox E2E remains blocked by the merchant product/credential/identity evidence, Forms or token browser-path decision and implementation, PCI decision, and explicit authorization for the exact sandbox transaction. No sandbox purchase or public activation is authorized by this document.

## Configuration addendum — 2026-12-09

The [public-source review](payway-browser-checkout.md#public-source-review--2026-12-09) selects the existing token API for bounded backend work and documents the separate Forms/new-link contracts. Earlier requirements about link lifetime or Forms credentials apply only if that hosted product is subsequently selected; they are not required by the token adapter. The historical checklist above is not evidence from the current runtime.

| Setting | Exact requirement |
|---|---|
| `LCDA_PAYWAY_SANDBOX_API_HOST` | Process environment; optional for compatibility. Unset uses `developers.decidir.com` (SDK host). Explicitly choose `developers-ventasonline.payway.com.ar` for the portal host, or `developers.decidir.com`. Supply the hostname only, exactly as shown; no scheme, port, slash or whitespace. Other values fail closed. Confirm the selected host with Payway before using merchant credentials; never switch hosts to retry an uncertain charge. |
| `LCDA_PAYWAY_SANDBOX_PRIVATE_API_KEY` | Actual merchant sandbox private key, outside Git/options/logs; must match the selected host and site. Existing local validator accepts 16–256 ASCII letters, digits, underscore or hyphen. Example SDK keys are not merchant credentials. Missing or invalid key prevents constructing either transport. |
| `LCDA_PAYWAY_SANDBOX_SITE_ID` | Payway-issued site identity; existing local validator requires eight decimal digits, preserved as a string. Obtain confirmation of the site's binding to the private key. |
| `LCDA_PAYWAY_SANDBOX_MERCHANT_ID` | Confirmed local merchant identity bound operationally to that key/site; existing validator accepts 1–64 ASCII letters, digits, underscore or hyphen. It is not the PaymentList `merchantId` parameter (that parameter uses the site ID). |
| Public tokenization key | Merchant-issued sandbox public key for the same environment/site, required by a future browser SDK integration. No public-key variable or card form is added by this increment. Never send a private key to the browser. |
| Existing gates | Keep `casa_eventos/t3_checkout_enabled` false and PHP constant `LCDA_PAYWAY_BROWSER_PAYMENT_ENABLED` absent/false. This change does not enable either gate. |

PHP request workers and recovery/cron must use the same host, site, merchant identity and private key. There is no production transport/configuration switch in this increment. Constructors accept an optional fifth argument for the allowlisted host; existing four-argument injected-test callers keep their current behavior.

Before an authorized sandbox transaction, obtain Payway confirmation of: merchant sandbox entitlement for token payments; selected host and credential/site binding; enabled card brands and actual `payment_method_id` mapping; six-digit BIN source; ARS minor units and one-installment support; required fraud/ticketing data and 3DS policy (those additional flows are not implemented); and complete PaymentList/PaymentInfo wire examples, including pagination, identity types and final states matching the parser. Do not disable fraud or 3DS requirements to fit this implementation. Unknown states, missing fields or unsupported challenges must remain unresolved.

The buyer tokenization/browser path still needs implementation and review with the merchant's PCI scope decision. A hosted choice instead requires the precise link/reference/history/expiry/notification evidence in the public-source review. Then run the authorized disposable sandbox E2E, including recovery and idempotent issuance, before requesting a separately scoped real-payment pilot. No credentials, merchant settings, gateway access or transaction readiness were verified by the offline tests.

### Local validation for this increment

Executed 2026-12-09 on the feature checkout above, using PHP 8.2.29; provider responses were synthetic. Disposable integrations used pinned WordPress 7.1.2, WooCommerce 11.2.0 and MySQL 8.4, with outbound HTTP blocked. No existing LocalWP installation or database was used.

| Command / check | Result |
|---|---|
| `php plugins/casa-eventos/tests/run.php` | 2312 passed, 0 failed, 29 files; includes adapter, transport, dispatch, reconciliation and endpoint tests. |
| `php plugins/casa-eventos/tests/check-architecture.php` | 366 checks, 0 problems. |
| `php -l` on the five changed PHP files | All passed. |
| `powershell -NoProfile -File tools/qa-mysql.ps1 -Suite WpWooPayment -OrderStorage Hpos` and the same command with `Legacy` | Both passed; frozen totals, uncertainty holds, verified settlement and idempotent issuance. |
| `powershell -NoProfile -File tools/qa-payment-http.ps1` | Legacy and HPOS passed; real local HTTP handler, synthetic Payway transport responses, CSRF/origin/total guards and concurrent one-dispatch behavior. |
| `git diff --check`, local document targets and full diff/scope review | Passed; seven files, no frontend or QA infrastructure changes. |

All disposable environments were removed by their owning runners. Browser visual QA, provider connectivity, sandbox/real payments, production checks, push, merge and deployment were not performed. These results validate local code and simulated provider behavior, not Payway's live response schema or merchant readiness.
