> Carried over from the standalone MD Quick Pay 0.1.0 (design notes for the Quick Pay feature). The consolidated audit is in SECURITY-AUDIT.md.

# Security

## Model in one paragraph

The guest URL is a **capability**: whoever holds it may *pay that one invoice*. It never logs anyone in, never exposes another
invoice, never accepts an amount, and can be revoked. Money only moves into WHMCS after a payment has been **re-verified with
Razorpay's API**, so a forged or replayed webhook cannot create accounting entries.

## Controls

| Area | Control |
|---|---|
| Token | 256-bit HMAC-SHA256 over *invoice id · **current owner** · per-invoice seed*, keyed by a dedicated random signing secret (domain-separated sub-key). Only the SHA-256 of the token and the seed are stored; the raw token is recomputed on demand and **never stored or logged**. Changing the owner, reseeding or revoking invalidates it. |
| Signing secret | Generated on first activation, stored **encrypted** (WHMCS `encrypt()`) in the module's own table, **never** the WHMCS `cc_encryption_hash`. Survives upgrade, deactivation and reactivation so issued URLs keep working. |
| Webhook secret | Separate random secret, same storage. Masked in the UI; *Reveal* and *Rotate* are permission-checked, CSRF-protected POSTs and are logged (without the value). |
| Webhook | HMAC-SHA256 over the **raw body**, constant-time compare (`hash_equals`), 1 MB cap, `POST` only. Failure: `401`, no further processing. Verified events only identify a link and a *hint* of payment ids. |
| Independent verification | Link re-fetched (`id`, amount, currency), payment re-fetched (`captured`, `order_id` = the link's order, amount, currency), environment match. Payments of other links or other merchants' links are ignored. |
| Idempotency | `UNIQUE(rzp_payment_id)` ledger + MySQL advisory lock per invoice + check of existing WHMCS transactions (invoice **and** amount must also match). |
| CSRF | Guest POST: stateless HMAC value bound to the token, 30-minute expiry. Admin: WHMCS `check_token('WHMCS.admin.default')`; failures never execute the action. |
| Admin permissions | Addon access control (role) **plus** WHMCS permission checks per action (`Configure Addon Modules`, `Manage Invoice`). |
| Redirect safety | Only `https://` URLs whose host is `rzp.io`, `razorpay.com` or `*.razorpay.com` are ever stored or redirected to; checked again at redirect time. |
| Transport | cURL with TLS peer + host verification, HTTPS-only, no redirect following, 5 s connect / 15 s total timeout, requests restricted to `https://api.razorpay.com/`. |
| Output | Every dynamic value HTML-escaped; no external resources, scripts or iframes; strict CSP. |
| Headers (guest pages) | `Cache-Control: no-store`, `Referrer-Policy: no-referrer`, `X-Robots-Tag: noindex, nofollow, noarchive`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Content-Security-Policy`. |
| SQL | Eloquent/Capsule query builder with bound parameters only. |
| Rate limiting | Per visitor address (invalid tokens, overall requests, link creations) and per token (creations). Visitor address = `REMOTE_ADDR` unless an administrator selects a trusted proxy header (invalid values ignored). |
| Errors | Customers see generic messages only. No raw Razorpay errors, credentials or stack traces are shown. |
| Environment isolation | Each link records `live`/`test`; a payment is only applied when it matches the *currently active* keys; test payments never touch accounting unless the sandbox switch is on (see `RECONCILIATION.md`). |
| Hook safety | Every hook handler is exception-safe; an error here can never block an email or an invoice operation. Hooks make **no** Razorpay calls. |
| Test seam | `Services::override()` throws unless the constant `MDBS_TESTING` was defined by PHP code before load; no request parameter can reach it. Tests, mocks and fixtures are not in the distributed package (checked by the build). |

## Never logged or displayed

Razorpay API key/secret · webhook secret · signing secret · raw guest tokens · card or bank data (never received) ·
customer personal data (none is sent to Razorpay; the payment link carries only amount, `Invoice #…`, a reference id and two notes).

WHMCS Activity Log entries ("MD Quick Pay: …") contain invoice ids, Razorpay payment/link ids and amounts only.
The WHMCS *Module Log* (if enabled) receives API call outcomes (`kind`, HTTP status), not request bodies or credentials.

## Operational advice

* Keep the WHMCS System URL on HTTPS (the module refuses to issue http:// payment URLs unless the dev override is ticked).
* Restrict who holds *Configure Addon Modules*: that permission reveals and rotates the webhook secret.
* If the webhook secret may have leaked: **Rotate** it and update Razorpay.
* If a guest URL leaked: *Revoke* / *Issue new URL* for that invoice (admin page, `&invoice=ID`).
* If the signing secret may have leaked (invalidates **every** URL; email links stop working until re-sent):
  `DELETE FROM mod_md_quickpay_tokens; DELETE FROM mod_md_quickpay_kv WHERE k='token_secret';` then deactivate/activate the addon
  to generate a new one. (An admin button is intentionally not provided in 0.1.0.)
* Back up `mod_md_quickpay_kv`: losing the encryption hash or the table makes issued URLs and the webhook secret unusable.
