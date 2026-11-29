# Payway B2.3B-2B — browser checkout evidence and release dependencies

Evidence checked 2026-11-29 against the official Payway repositories and PCI SSC. This records the feature branch implementation, not a deployed or activated checkout.

## Integration options

- [Payway JavaScript SDK](https://github.com/payway-ar/sdk-javascript-ventaonline/blob/master/README.md) documents `Decidir.createToken(form, callback)` with merchant-rendered `data-decidir` inputs for PAN, expiration, CVV and cardholder data. It uses a merchant public API key and Payway's sandbox or production API. The SDK example loads a versioned script from `ventasonline.payway.com.ar`; no hosted fields are documented in that SDK.
- [Payway's .NET SDK documentation](https://github.com/payway-ar/sdk-net-ventaonline/blob/master/README.md#formulario-de-pago) also describes Payway Forms: a server-side `/validate` call using a PCI API key, merchant/site identity, transaction and amount, then a provider-rendered form reached by browser redirect with a generated hash and public key. A Payway-created template controls allowed methods and installments. This is a different flow from Casa Eventos' nine-field token endpoint. Its redirect and return must never be treated as proof of payment.
- The [Payway payment examples and method table](https://github.com/payway-ar/sdk-net-ventaonline/blob/master/README.md#c%C3%B3digos-de-medios-de-pago) require a `payment_method_id` corresponding to the actual card brand; examples include BIN as the first six card digits. The existing Casa Eventos endpoint requires six numeric BIN digits and a positive method ID. The merchant must obtain Payway's current, site-enabled method mapping and verify how the chosen integration provides the BIN. Do not infer the method solely from a guessed prefix or hard-code the example ID.
- The [PCI SSC guidance](https://www.pcisecuritystandards.org/faqs/1291/) distinguishes merchant-generated payment forms from provider-hosted redirects or frames. Browser tokenization does not remove the merchant's PCI obligations. Payway/acquirer and the merchant's qualified PCI adviser must determine eligibility and required controls for the chosen implementation.

## Local decision

This branch keeps the public payment route behind both existing gates: `casa_eventos/t3_checkout_enabled` (false by default) and `LCDA_PAYWAY_BROWSER_PAYMENT_ENABLED` (must be explicitly true). The browser page does not load Payway's SDK, collect card data, or expose a payment button. The pending-order page displays only a session-owned, frozen Woo amount checked against the reservation snapshot. It makes no claim of payment or ticket issuance.

`assets/public/payment-client.js` is an offline adapter only. It accepts an injected tokenization result and POST function for contract tests, sends exactly the endpoint's nine scalar fields, and locks after one POST. A timeout or ambiguous response stays uncertain and requires reconciliation; POST acknowledgement never confirms payment. This adapter is not enqueued or connected to a card form.

## Requirements before sandbox E2E or public activation

1. Owner and Payway choose either the SDK card form or Payway Forms, confirm account availability, site/template, supported cards, method IDs, BIN handling, installments and fraud/3DS configuration. Forms would require a separately approved server and browser flow; it cannot be substituted silently for the current token endpoint.
2. Payway supplies environment-specific public and private keys, site/merchant IDs and any Forms PCI key or template. Store private credentials outside source control. No credential is included in this branch.
3. Owner obtains the PCI scope decision and implements its required controls. For a merchant-hosted payment form, assess the payment page, third-party script inventory, integrity/change detection, HTTPS, CSP `script-src`, `connect-src` and `form-action`, logging and telemetry exclusion, and browser security. Payway's SDK documentation does not provide a complete CSP policy; actual allowed origins and any fraud or 3DS frames must be verified with Payway before enabling one.
4. Confirm authenticated reconciliation and buyer-status communications in a disposable sandbox environment. Validate network failures, retries, reservation expiry and ticket issuance only after verified payment evidence. Sandbox transactions and gate opening require separate authorization.
