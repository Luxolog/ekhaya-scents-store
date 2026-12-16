# Ekhaya Scents V2 — separated hosting architecture

Status: implementation branch only; not deployed.

## Target topology

- Domains.co.za: public storefront files and static assets only.
- Cloudflare Workers: API and server-side application logic at api.ekhayascents.co.za.
- Neon PostgreSQL: private application database.
- PayFast: hosted checkout; credentials stored as Worker secrets.
- Transactional email: provider API integration; credentials stored as Worker secrets.

The browser must never connect directly to Neon or receive database credentials, PayFast secrets, password hashes, session signing keys, or administrative secrets.

## Domain routing

- ekhayascents.co.za and www.ekhayascents.co.za: Domains.co.za storefront hosting.
- api.ekhayascents.co.za: Cloudflare Worker custom domain.
- DNS changes are a later, separately approved cutover. Do not change production DNS during development.

## Application responsibilities

The Worker owns customer authentication, role-based access control, product/stock reads, cart validation, order creation, shipping calculation, PayFast ITN verification, order-state transitions, reseller/referral workflows, rewards, admin APIs, audit logging, and transactional email dispatch.

Neon stores customers, credential hashes, sessions, verification/reset tokens, products, variants, stock, carts, orders, order items, payment events, reseller accounts, referrals, commissions, rewards, consent, email jobs, and audit records.

Roles must be explicit and enforced server-side: customer, reseller/referral partner, and administrator. A user must not gain privileges by changing browser data or request payloads.

## Database migration decision

The existing V2 application is PHP + PDO MySQL/MariaDB. Neon is PostgreSQL. This is not a connection-string change. The API and SQL schema must be deliberately ported to PostgreSQL and TypeScript/Workers, with parity tests before any data migration.

Do not point the existing PHP/MySQL code at Neon. Do not migrate or alter the legacy WooCommerce database. Keep the existing V2 PHP implementation as a reference until the replacement passes parity and acceptance tests.

## Security and payment rules

- Secrets only in Cloudflare Worker secret storage.
- Neon connection string only in Worker secret/environment configuration; use the pooled endpoint for runtime traffic.
- Use TLS, secure HttpOnly SameSite cookies, CSRF protection for cookie-authenticated mutations, rate limits, password hashing, expiring single-use verification/reset tokens, and audit events.
- PayFast success return URLs never mark orders paid. Only a verified ITN can do that.
- ITN processing must validate signature, source, PayFast validation response, merchant identity, payment reference, amount, currency, and idempotency before a permitted order-state transition.
- Start with PayFast Sandbox. Keep live mode disabled until explicit owner approval.
- Never replay historical marketing or transactional email queues during migration.

## Release gates

1. Worker and PostgreSQL foundation builds and tests.
2. Authentication, role boundaries, account recovery and email delivery pass tests.
3. Catalogue, stock, cart, shipping and checkout calculations pass tests.
4. PayFast Sandbox success/failure/cancel/duplicate/invalid-signature/amount-mismatch tests pass.
5. Migration dry-run reconciles customers, products, variants, orders, balances and ledgers.
6. Mobile/browser acceptance and backup/restore tests pass.
7. Production DNS and payment activation require explicit owner approval.

## Cost and deployment constraints

Prefer free development tiers while within their limits. Do not create paid resources, upgrade plans, purchase hosting, or deploy to production without explicit approval. Cloudflare Worker development/preview deployments are not production DNS cutovers.
