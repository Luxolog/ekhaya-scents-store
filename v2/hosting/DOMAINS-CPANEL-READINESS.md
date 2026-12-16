# Domains.co.za cPanel readiness

Target hosting: Domains.co.za cPanel, PHP 8.3 observed in account-level PHP Selector.
Target database: the dedicated `robogirl_ekhaya_v2` database. The owner has already created it and phpMyAdmin showed the V2 tables present; do not re-import schema blindly.

## Safe compatibility check

1. Upload `php-check.php` briefly to a non-indexed, password-protected location or the domain root only for the immediate test.
2. Visit it once over HTTPS and record the PASS/CHECK results.
3. Delete `php-check.php` immediately. It is read-only and does not print secrets or server paths.
4. Do not upload `config.local.php`, SQL dumps, or PHP source classes into a public directory.

## Deployment layout to prepare (not yet installed)

- Web document root: `public_html/ekhayascents.co.za/`
- Private application directory: a sibling directory outside `public_html`, e.g. `/home/ACCOUNT/ekhaya-private/server/`
- Private classes: `private/server/src/`
- Private config: `private/server/config.local.php`
- Public API: `public_html/ekhayascents.co.za/api/index.php`

The account home path and cPanel account name must be confirmed from File Manager; do not guess an absolute path. If cPanel restrictions prevent a private sibling directory, stop and ask the host for a secure path. Do not put private config under public_html.

## Database

- Database: `robogirl_ekhaya_v2`
- User: `robogirl_Luxolo`
- Host observed in phpMyAdmin: `localhost`
- Port observed: `3306`
- Do not repeat database credentials in chat or GitHub.
- Since tables are already present, inspect schema/table counts and run read-only checks first. Never drop/recreate or re-import into this database without a reviewed backup and explicit approval.

## Release restrictions

- Existing homepage and WordPress files remain untouched.
- No DNS, document-root, .htaccess, SSL, or production routing changes without explicit approval.
- PayFast stays sandbox; live credentials remain unused until the complete sandbox and reconciliation suite passes.
- New visual design must be supplied/confirmed from the latest approved reference. Existing black/gold V2 design is not assumed to be the approved final design.
