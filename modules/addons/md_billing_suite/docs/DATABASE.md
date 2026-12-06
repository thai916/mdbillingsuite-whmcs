> Carried over from the standalone MD Quick Pay 0.1.0. MD Billing Suite adds exactly one table, `mod_md_bsuite_kv` (feature states, schema/installed version, cron heartbeat); the Pause Reminders tables are listed in ARCHITECTURE.md. All table names are unchanged from the standalone addons.

# Database schema

Five tables, all `InnoDB`, `utf8mb4_unicode_ci`, created idempotently by activation/upgrade (`Schema::install()`), prefixed `mod_md_quickpay_`.
No existing WHMCS table is modified (WHMCS's own tables are MyISAM and non-transactional, which is why the module relies on
locks, unique keys and a recoverable ledger instead of cross-table transactions). Nothing is dropped on deactivation or upgrade.
Settings (`enabled`, `expiry_days`, …) live in WHMCS's standard `tbladdonmodules`.

## `mod_md_quickpay_kv` — encrypted secrets and schema version

| Column | Type | Notes |
|---|---|---|
| `k` | varchar(64) **PK** | `token_secret`, `webhook_secret`, `schema_version` |
| `v` | text | secrets: `e1:` + WHMCS `encrypt()` ciphertext; `schema_version`: plain integer |
| `updated_at` | datetime | |

## `mod_md_quickpay_tokens` — one permanent URL per invoice

| Column | Type | Notes |
|---|---|---|
| `id` | int **PK** | |
| `invoice_id` | int unsigned **UNIQUE** | |
| `client_id` | int | owner when the token was issued; a different current owner invalidates it |
| `seed` | char(32) | random per-invoice seed (reseeding = new URL) |
| `token_hash` | char(64) **UNIQUE** | SHA-256 of the token (lookup key); the raw token is never stored |
| `status` | varchar(10) | `active` / `revoked` |
| `created_at`, `revoked_at` | datetime | |

## `mod_md_quickpay_links` — invoice ↔ Razorpay Payment Link

| Column | Type | Notes |
|---|---|---|
| `id` | bigint **PK** | |
| `invoice_id` | int unsigned, indexed | |
| `client_id` | int | owner at creation |
| `rzp_link_id` | varchar(40) **UNIQUE**, null | `plink_…` |
| `rzp_order_id` | varchar(40), null | `order_…`, used to verify payments belong to this link |
| `reference_id` | varchar(40) **UNIQUE** | `mdqp{l|t}_<site6>_<row id>` — also the idempotency key for create |
| `short_url` | varchar(255), null | validated Razorpay URL |
| `amount_paise` | bigint | outstanding balance in paise at creation |
| `currency` | char(3) | `INR` |
| `env` | varchar(4) | `live` / `test` |
| `status` | varchar(16) | `creating`, `created`, `uncertain`, `cancel_pending`, `partially_paid` (live) · `paid`, `cancelled`, `expired`, `failed` (terminal) |
| `active` | tinyint, null | `1` while live, `NULL` when terminal |
| `expire_by` | int | Razorpay link expiry (unix) |
| `cancel_reason` | varchar(40), null | why it was queued for cancellation |
| `recon_status` | varchar(20) | `none`, `applied`, `review`, `test`, `mismatch`, `orphan_watch`, `orphan_found`, `orphan_closed` |
| `created_at`, `updated_at`, `last_checked_at`, `next_check_at` | datetime | |
| `check_attempts` | int | backoff counter |

Constraints: **`UNIQUE(invoice_id, active)`** ⇒ at most one live link per invoice (several `NULL` terminal rows are allowed);
index `(active, next_check_at)` drives the cron batch.

## `mod_md_quickpay_payments` — payment ledger / audit trail

| Column | Type | Notes |
|---|---|---|
| `id` | bigint **PK** | |
| `rzp_payment_id` | varchar(40) **UNIQUE** | `pay_…` |
| `link_id` | bigint, indexed | → links.id |
| `invoice_id` | int unsigned, indexed | |
| `rzp_link_id` | varchar(40), null | |
| `amount_paise`, `fee_paise` | bigint | actual captured amount / Razorpay fee |
| `currency` | char(3) | as reported by Razorpay |
| `env` | varchar(4) | |
| `captured_at` | datetime | capture time (used as the WHMCS payment date) |
| `state` | varchar(20), indexed | `processing`, `applied`, `applied_externally`, `test_recorded`, `needs_review`, `resolved` |
| `review_reason` | varchar(255), null | |
| `whmcs_transid` | varchar(64), null | the transaction id recorded in WHMCS |
| `apply_attempts`, `apply_started_at`, `applied_at` | | crash-recovery markers |
| `resolved_by`, `resolved_at` | | administrator who closed a review item |
| `created_at`, `updated_at` | datetime | |

## `mod_md_quickpay_hits` — rate-limit counters

`(bucket varchar(64), window_start int)` **PK**, `cnt int`. Buckets are hashed; rows older than 24 h are purged by `DailyCronJob`.

## Migrations

`kv.schema_version` (currently `1`). `md_quickpay_upgrade()` runs `Schema::install()` which creates anything missing and applies
numbered migrations in order; it is safe to run repeatedly.
