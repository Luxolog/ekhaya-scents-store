# Ekhaya Scents V2 — deployment and operations

The V2 codebase is designed to run from a domain root or a subdirectory such as `/v2/`. The storefront resolves its API relative to the current document URL. Environment-specific values belong in private server configuration, never in frontend source.

## Architecture

- `v2/`: storefront and public static pages.
- `v2/server/public/`: customer/account pages and API entry point.
- `v2/server/src/`: PHP backend classes.
- `v2/server/config.example.php`: environment-variable-backed configuration template.
- `v2/database/`: schema and authentication migrations.

For release packaging, the GitHub Actions workflow assembles a `public/`, `private/server/`, and `database/` artifact. The `private/server/` directory must be outside the web document root. Configure `EKHAYA_PRIVATE_ROOT` in the hosting environment to point to that directory. Do not commit `config.local.php`, credentials, or account-specific filesystem paths.

## Environment configuration

Set the following values in the host environment or private config:
- `EKHAYA_ENV`: `staging` or `production`
- `EKHAYA_BASE_URL`: exact canonical URL, including deployment subdirectory when used
- `EKHAYA_ALLOWED_ORIGINS`: exact allowed browser origin
- `EKHAYA_PRIVATE_ROOT`: absolute path to private/server outside public web root
- `EKHAYA_DB_HOST`, `EKHAYA_DB_PORT`, `EKHAYA_DB_NAME`, `EKHAYA_DB_USER`, `EKHAYA_DB_PASS`
- `EKHAYA_RATE_LIMIT_SECRET`: long random secret
- `EKHAYA_ADMIN_EMAILS`: comma-separated administrator allowlist
- `EKHAYA_MAIL_FROM`, `EKHAYA_MAIL_NAME`
- `PAYFAST_ENV=sandbox`, `PAYFAST_MERCHANT_ID`, `PAYFAST_MERCHANT_KEY`, `PAYFAST_PASSPHRASE`

Use a new dedicated Ekhaya database. Never point V2 at the legacy WooCommerce database during initial deployment.

## Database installation

On a new, empty Ekhaya database, review and apply:
1. `database/schema.sql`
2. `database/auth-additions.sql`

Do not apply migrations to production or the legacy store without a reviewed migration and backup plan.

## Current functionality and limitations

The repository contains the storefront catalogue, guest checkout UI, server-side checkout/order creation, PayFast ITN handling, customer account endpoints, and reseller application/approval foundations. This does not establish that the hosted service is configured or that every workflow has passed end-to-end testing.

Outstanding launch gates include PayFast protocol/source validation review, idempotent ITN and order-state tests, SMTP delivery, admin and reseller workflow tests, privacy/security review, backup/restore test, and full mobile/browser acceptance testing. Referral commissions and reseller request fulfilment have limitations documented in the API implementation; do not represent those workflows as fully automated.

## Deployment safety

- Keep the existing WordPress store and production DNS unchanged until the V2 release is approved.
- Keep PHP source and secrets outside the public document root.
- Deploy with PayFast Sandbox only.
- Do not enable live PayFast or accept real customer orders until the release checklist is signed off.
