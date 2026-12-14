# Ekhaya Scents — Vercel + Neon implementation plan

**Status:** Milestone 1 foundation in progress  
**Repository:** `Luxolog/ekhaya-scents-store`  
**Working branch:** `m1-vercel-neon`  
**Baseline:** `ekhaya-platform-v2` at `7d6d16e11a6685b208e3605b3a066c6aadb2b8e4`  
**Deployment policy:** No preview or production deployment without the owner's explicit approval.

## 1. Approved architecture

- **Frontend hosting:** Vercel. The V2 storefront under `v2/` is the starting point.
- **Application API:** Vercel Node.js/TypeScript serverless functions under the V2 application root. The existing PHP implementation remains preserved as the behavioural reference until each endpoint is ported and verified.
- **Database:** A dedicated Ekhaya Scents Neon PostgreSQL project. Production and staging are separate branches.
- **DNS and edge security:** Cloudflare for DNS, TLS/SSL, WAF and carefully scoped caching. No DNS changes are part of this milestone.
- **Payments:** PayFast Sandbox during development. Live payment credentials and activation remain disabled until the payment and order-state release gates pass.
- **Email:** Preserve the Ekhaya Scents sender identity already documented in V2 (`hello@ekhayascents.co.za`). Configure authenticated server-side email using protected Vercel environment variables; do not rely on PHP `mail()` or browser-supplied sender details.

## 2. Preservation and deployment safeguards

- The working branch was created from the V2 branch, not from the divergent legacy `main` branch.
- Preserve `main`, `ekhaya-platform-v2`, and `backup/ekhaya-platform-v2-2026-11-26` unchanged.
- Do not merge the legacy `main` branch into V2.
- Do not push implementation commits to `main` or `ekhaya-platform-v2`: their existing GitHub Pages workflows can publish on pushes to those branches.
- Work on `m1-vercel-neon` and later review changes through a pull request.
- The new Vercel project is intentionally not connected to Git and has no deployment. Do not connect a repository or trigger a deployment until the owner approves.
- The Neon project is dedicated to Ekhaya Scents. Do not reuse any other Ekhaya project's database.
- Do not import the MySQL schema into PostgreSQL or run a production migration as part of this audit.

## 3. Infrastructure provisioned

- Vercel project: `ekhaya-scents-store`. Root directory set to `v2`, preview deployments disabled and Serverless Function region initially set to Cape Town (`cpt1`). Created without a Git repository connection; no deployment exists.
- Neon project: `ekhaya-scents`, PostgreSQL 17, Frankfurt region. Benchmark the Vercel `cpt1` to Neon Frankfurt connection before release; consider colocating functions in Frankfurt (`fra1`) if database round-trip latency is excessive.
- Neon branches: `production` and `staging`. The staging branch was created without a compute endpoint; the production compute was manually suspended after provisioning to avoid idle compute use. No application schema has been applied.
- Cloudflare: account-level DNS/WAF settings have not been inspected or changed. The Cloudflare account is not available through the current connected tools.

## 4. Repository audit findings

### Existing V2 work to preserve

V2 contains:
- A refreshed storefront with Origin Signature, Origin Inspired, home/car fragrance, perfume supplies and starter-kit sections.
- Product catalogue, product detail and guest checkout interfaces.
- Customer registration, email verification, login, logout, password reset, profile, saved addresses and order history.
- Reseller application with two paths: referral partner and stock-buying reseller.
- Server-side approval checks and protected wholesale catalogue responses.
- Referral code attribution at customer registration.
- A referral dashboard with referral activity, commission ledger and payout history.
- An embedded reseller administration area for application review and commission status/payout-reference recording.
- Reseller stock-order requests, explicitly labelled as requests rather than payment or stock reservation.
- Server-side checkout order creation and PayFast ITN handling.
- Product/category API endpoints, newsletter capture and privacy/terms pages.
- A MySQL migration toolkit and a documented WooCommerce backup inventory.

### Gaps requiring implementation

- The V2 API is PHP/PDO and its database layer uses a MySQL DSN. The schema uses MySQL-specific types and syntax (including InnoDB, AUTO_INCREMENT, ENUM, ON UPDATE, MySQL JSON functions and MySQL upsert syntax). It is not a drop-in Neon/PostgreSQL backend.
- The API must be ported to Vercel Node.js/TypeScript and the schema/migrations must be deliberately converted to PostgreSQL. Keep the current PHP code as a reference until endpoint parity is proven.
- Existing authentication uses PHP sessions and session-backed CSRF. Replace this with a Vercel-compatible secure session/cookie and CSRF design; do not depend on local filesystem session persistence.
- Existing mail delivery uses PHP `mail()`. Replace it with authenticated server-side SMTP or an email provider API.
- The reseller commission ledger and admin status transitions exist, but the inspected order/PayFast flow does not automatically create the approved referral commission or refund-reversal entries. A reliable, idempotent ledger engine is still required. Older first-purchase/recruitment bonus entry types must not be newly generated under the latest approved rules.
- Referral attribution is captured during registration, but qualifying paid-order conversion and reward generation must be completed.
- Stock-buyer reseller orders are requests for manual review; they do not collect payment, reserve inventory or complete fulfilment.
- The reseller administration interface is limited to reseller applications and commission review. A complete owner dashboard for sales, orders, products, customers, inventory, partners, marketing and finance remains to be built.
- Checkout currently contains hard-coded product/price rules. Production pricing, variants, availability and reseller price rules must come from a controlled server-side catalogue and be reconciled with the approved SKU list.
- PayFast ITN, amount/currency checks, duplicate notifications, order-state transitions, refunds and commission reversals need formal idempotency and end-to-end verification.
- The migration inventory is based on a 14 November 2026 backup snapshot. A fresh source export and final delta are required before cutover; historical customer consent, order history, HPOS records, reseller ledgers and rewards must be reconciled.

## 5. Latest approved reseller and rewards rules

These owner-approved rules take precedence over older backup/plugin snapshots and prototype copy:

- Keep two separate programmes: **referral partner** (does not hold stock) and **wholesale/stock-buying reseller** (buys stock and resells at their own prices).
- Wholesale resellers must register and sign in; only approved accounts can see product-specific wholesale prices and place wholesale orders.
- **No minimum wholesale order quantity or value.** Do not enforce the old five-bottle / R675 example as a minimum.
- Wholesale resellers earn no referral commission or recruitment incentive on their own stock purchases.
- Referral partners earn **R10 for each complete R50 block** of eligible merchandise spend attributed to them. Shipping and tax are excluded; calculate on eligible merchandise after discounts.
- Referral commissions remain pending until the underlying customer order is paid and fulfilled. Cancelled or refunded orders must be excluded or reversed.
- Pay approved referral commissions monthly by EFT, with a traceable ledger and payout reference.
- Customer loyalty rewards are separate from referral commissions and wholesale pricing.
- Do not create the older once-off R50 first-purchase bonus or R50 reseller-recruitment reward. Those older rules conflict with the user's later approved programme design. Historical ledger entries, if found during migration, must be preserved and reconciled rather than silently deleted.

The current V2 code and migration inventory contain older examples/rules (including R50 bonus entry types and hard-coded wholesale catalogue prices). Treat those as legacy data to reconcile, not authority to override the latest approved rules.

## 6. Owner-supplied visual and functional requirements

The seven supplied Ekhaya Scents reference posters are the design and feature brief for the customer-facing store and its programme dashboards. Use them as the visual source of truth; do not substitute the Ekhaya Technologies palette or visual identity.

### Brand colour direction

Use a premium, warm fragrance identity:
- **Near-black / espresso:** primary dark surfaces, navigation, hero panels and footer (reference approximation: `#17120F`).
- **Metallic gold:** primary brand accent, key headings, borders, buttons and premium highlights (reference approximation: `#D6A83D`; use restrained gold gradients where appropriate).
- **Warm ivory / cream:** page backgrounds, cards and content panels (reference approximation: `#F6F0E5`).
- **Deep emerald green:** programme highlights, positive reward states and selected calls to action (reference approximation: `#063D2B`).
- **White / charcoal:** maintain readable text contrast and clear dashboard hierarchy.

Use the black-and-gold treatment for the core premium storefront and the ivory/emerald treatment for programme cards and account dashboards. Gold must remain an accent, not a substitute for readable body text. Ensure responsive layouts and accessible contrast on mobile and desktop.

### Storefront and product merchandising

- Retain the fragrance catalogue and add a prominent **Fragrance Supplies** category.
- Add the **Professional Starter Kit** as a bundle product priced at **R1,099**, subject to stock and availability controls.
- The reference kit contents are: 3 × 50ml pure fragrance oils (2 men's scents and 1 women's scent), 1 × 1L UV fragrance base, 10 × 30ml perfume bottles with spray atomisers, 10 × 10ml tester bottles, and 1 digital perfume-mixing guide (E-book).
- Show bundle contents, quantities, digital-download delivery and product imagery clearly. The E-book should be delivered securely after the order is paid; do not expose a public file URL.
- Keep bundle price and component availability under server-side catalogue/stock control.

### Customer accounts and loyalty

- Customer registration and login, email verification, password reset and account settings.
- Customer dashboard with current/past orders, order status and shipment tracking.
- Customer rewards balance, transaction history and eligible reward redemption at checkout.
- The supplied loyalty poster advertises **5% back on every purchase** and says rewards can be redeemed towards eligible perfume purchases. Credit 5% of each completed purchase to the customer's rewards ledger, then enforce eligible perfume-only redemption server-side; do not treat a browser-calculated balance as authoritative.
- The reference also describes exclusive offers and special rewards. These must respect customer consent and marketing preferences.

### Referral partner programme

- A dedicated referral partner application, approval and sign-in flow, distinct from wholesale resellers.
- Each approved partner receives a unique referral link/code that can be shared on WhatsApp, Facebook and other channels.
- Track referred customers, qualifying orders, attributed merchandise sales, commission ledger, pending/approved/paid earnings, payout history and monthly reports.
- Dashboard navigation should cover Dashboard, My Referrals, My Earnings/Commissions, My Orders, Marketing Tools and Account Settings.
- The supplied posters show **R10 for every R50 spent** and **R50 on the first referral**. The additional **R50 first-referral bonus** is triggered when a partner's first referred customer completes their first qualifying purchase of **R250 or more in eligible merchandise spend** (excluding shipping and tax, after discounts). Record it as a distinct, idempotent bonus ledger entry. The standard R10-per-complete-R50 commission also applies to that qualifying purchase, so the two rewards are additive. The bonus must not trigger again for later purchases or for recruiting another partner.
- The posters show referral activity and commissions in a dashboard; all totals must derive from the server-side ledger, not illustrative demo numbers.

### Wholesale reseller programme

- Keep wholesale/stock-buying resellers separate from referral partners, with separate application status, pricing access, orders and reporting.
- Approved resellers see exclusive wholesale prices and can place stock orders.
- The supplied reference advertises nationwide delivery at R70. Treat R70 as a displayed reference offer only until shipping policy is confirmed; actual delivery must use the current configured shipping rules and must not be hard-coded into every order.
- The reseller area should show account approval, wholesale catalogue/pricing, stock orders, order history and relevant account settings.
- Do not award referral commissions on a reseller's own wholesale purchases.

### Owner/admin programme dashboard

Provide a role-protected owner dashboard with a consolidated overview and separate operational sections for:
- Customers and customer rewards.
- Referral partners, referral attribution and referral activity.
- Wholesale resellers and reseller applications.
- Orders and fulfilment.
- Commissions, adjustments, reversals and EFT payouts.
- Loyalty reward liabilities and redemptions.
- Products, bundles, categories and inventory.
- Reports and account/settings administration.

The reference dashboard navigation includes Dashboard, Referrals, Resellers, Commissions, Orders, Rewards, Reports and Settings. Include searchable records, status filters, date ranges, auditable adjustments and exportable reports. All financial figures must be derived from reconciled server-side records.

## 7. Milestone plan

### Milestone 1 — Audit and foundation
1. Preserve the V2 and recovery baselines.
2. Record the current feature inventory and known gaps.
3. Provision isolated Vercel and Neon resources without deploying.
4. Define the Node.js/TypeScript API boundary and PostgreSQL migration strategy.
5. Inventory required environment variables, sender identity, PayFast Sandbox settings and Cloudflare DNS requirements.
6. Establish branch/CI rules so development work cannot accidentally publish the existing GitHub Pages site.
7. Prepare a reviewed PostgreSQL schema and migration plan. Do not apply it until reviewed.

**Exit criteria:** architecture and data model reviewed; staging and production database separation confirmed; no legacy data overwritten; no deployment triggered.

### Milestone 2 — Vercel API and PostgreSQL foundation
1. Add the Node.js/TypeScript API and Neon connection layer.
2. Convert the V2 schema to PostgreSQL with explicit migrations and constraints.
3. Implement secure sessions, CSRF, rate limits, role checks and audit logging.
4. Add environment validation and server-side email integration.
5. Add CI checks without a deployment step.

### Milestone 3 — Storefront, catalogue and checkout
1. Move product and variant pricing to the database, including fragrance supplies and the R1,099 Professional Starter Kit bundle.
2. Implement cart validation, shipping calculation and immutable order snapshots.
3. Port PayFast Sandbox checkout and ITN verification.
4. Make payment notifications idempotent and prevent browser return pages from marking orders paid.
5. Implement order, fulfilment, cancellation and refund state transitions.
6. Add secure post-payment digital delivery for the perfume-mixing E-book and customer order/tracking views.

### Milestone 4 — Production reseller programme
1. Separate referral partners from stock-buying resellers.
2. Build approved reseller profile, tracked link/code and customer attribution.
3. Implement verified paid-order referral commission calculations using R10 per complete R50 of eligible merchandise spend.
4. Add refund/cancellation reversals and duplicate-prevention keys.
5. Add stock-buyer pricing, order requests, payment confirmation, stock reservation and fulfilment.
6. Add reseller statements and auditable EFT payout workflow.
7. Implement the R50 first-referral bonus for the first referred customer's first purchase of at least R250 eligible merchandise spend, with idempotency and a separate ledger entry.

### Milestone 5 — Owner dashboard and partner operations
1. Build owner overview and role-protected administration.
2. Add order, customer, product, inventory, reseller, commission, payout and marketing management.
3. Add sales, revenue, margin and product/reseller performance reports.
4. Add partner/POS workflows only where supported by confirmed business rules.
5. Implement the customer 5% rewards ledger, eligible perfume redemption, rewards history and owner controls.
6. Deliver the customer, referral partner, wholesale reseller and owner dashboard experiences using the supplied visual references.

### Milestone 6 — Migration, acceptance and controlled cutover
1. Restore the latest source backup into an isolated read-only MySQL staging database.
2. Map products, variations, media, customers, HPOS orders, coupons, refunds, consent, reseller accounts, commission ledger and rewards.
3. Reconcile counts, totals, balances and source IDs before importing.
4. Run security, payment, email, reseller, mobile/browser, backup/restore and rollback checks.
5. Obtain explicit owner approval before any preview or production deployment, DNS cutover or live-payment activation.

## 8. Release gates

- No production DNS change before cutover approval.
- No preview or production deployment without explicit owner approval.
- No live PayFast mode until Sandbox success, failure, cancellation, duplicate ITN, signature, amount and currency checks pass.
- No commission becomes payable until its source order is verified paid and the configured fulfilment rule is satisfied.
- No marketing email is sent without recorded eligible consent; unknown consent remains non-marketable.
- No customer, order, reseller, commission or reward history is discarded during migration.


## 7. Implementation progress — storefront foundation

The following work has been committed to `m1-vercel-neon`:

- Refined the customer-facing storefront with the Ekhaya Scents black, gold, ivory and emerald design direction.
- Added the Professional Starter Kit merchandising section at R1,099 and its full published contents.
- Added distinct customer rewards, referral partner and wholesale reseller entry points.
- Added a Vercel serverless health endpoint that reports whether the Neon connection string is configured without disclosing credentials.
- Added a Neon-backed public catalogue endpoint.
- Added a PostgreSQL catalogue migration and initial product/variant seed data for Origin Signature, Origin Inspired, home/car fragrance and the Professional Starter Kit.
- Connected the storefront catalogue loader to the Neon endpoint, retaining the existing static catalogue as a graceful fallback until the staging database is migrated and configured.
- Added TypeScript and Neon runtime dependencies.

### Not yet complete

- The Neon catalogue migration has been committed but has **not** been applied to any database.
- Vercel environment variables have not been configured and no deployment has been created.
- Checkout remains disabled in the customer-facing interface. The existing PHP checkout is not considered a Vercel/Neon checkout implementation.
- No customer, order, payment, inventory, loyalty or commission records have been migrated.
- PayFast sandbox checkout and ITN verification still require a Node/PostgreSQL implementation and test coverage.
- Cloudflare DNS and security settings remain untouched.

### Safe staging sequence

1. Provision/confirm the staging compute endpoint and retrieve its connection string through the secure Neon/Vercel integration; never put credentials in Git.
2. Apply `database/neon/001_storefront_catalogue.sql` only to the dedicated Neon staging branch.
3. Configure `DATABASE_URL` in the Vercel project for preview/staging only.
4. Run the branch CI checks and verify `/api/health` and `/api/products` on a protected preview after explicit deployment approval.
5. Implement and verify checkout, customer identity, payment callbacks and order state before enabling purchase actions.
6. Keep production database, DNS, and live payment credentials untouched until the owner approves a production release.
