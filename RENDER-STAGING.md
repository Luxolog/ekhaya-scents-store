# Ekhaya Scents Render staging

This branch is reserved for staging and deployment preparation. It does not change the existing main branch or Domains.co.za DNS.

## Current status

The repository currently contains the existing static storefront prototype and PHP API. The verified V2 production release ZIP is a separate artifact and must be imported into this branch before this staging service can be considered the full V2 store.

## Render

- Blueprint: render.yaml
- Docker runtime: PHP 8.2 / Apache
- Staging only; no custom domain attached
- Keep database credentials, SMTP credentials, PayFast keys, and app secrets in Render environment variables, never in Git
- Create a dedicated staging MySQL-compatible database; never reuse the WooCommerce database

## V2 import and release checks

Import the verified release package into the repository preserving its public/private split. Configure the private root outside the web document root, migrate schema only into a fresh database, and complete checkout, PayFast sandbox ITN, email, registration, password reset, reseller/admin, session security, and backup/restore tests before any domain cutover.
