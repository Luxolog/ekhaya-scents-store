# Ekhaya Scents V2 shared order storage

The current public shop is a staging preview. Its enquiry flow stores records in browser localStorage and opens a WhatsApp enquiry. It is not shared, secure, or a real order-management system.

## Backend milestone
- Validate order enquiry payloads server-side.
- Persist enquiries in a Render-hosted PostgreSQL database isolated from WooCommerce.
- Generate server-side reference IDs and timestamps.
- Add admin authentication and role checks before exposing customer/order records.
- Add enquiry status, payment status, fulfillment notes and export.
- Keep PayFast in sandbox until ITN signature, amount, merchant identity and duplicate-notification handling are verified.

## Runtime / database mismatch
The current Dockerfile installs PDO MySQL, while Render native managed database is PostgreSQL. When database is provisioned, migrate app to PDO_PGSQL and PostgreSQL schema. Provisioning and secret configuration must be done explicitly.

## Safety
Never point staging at live WooCommerce database. Never commit credentials. Store secrets in Render environment settings. Do not expose customer/order records publicly or enable production checkout before security and end-to-end tests.
