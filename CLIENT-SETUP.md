# SKELSTEM Brokerage OS — client installation guide

## Product model

Install one copy of SKELSTEM Brokerage OS on each brokerage's own WordPress website and database. Each installation is an independent workspace for one agency. The plugin's leads, properties, inspections, offers, deals, users, and audit records are not shared with another client's website. This is a repeatable single-agency deployment model, not multi-tenant hosting.

## What the client receives

- **SKELSTEM Brokerage OS core:** property records, public catalogue and shortcodes, enquiries and leads, inspections, offers and deals, role controls, notifications, audit history, and reports.
- **Their WordPress site and theme:** the client's public brand, pages, navigation, and visual presentation.
- **Optional presentation layer:** a site-specific stylesheet or MU plugin when the agency requests a ready-made presentation. The Ruxem presentation add-on is for Ruxem only and is not included in the generic core package.

Elementor is optional. Shortcodes let a page builder place SKELSTEM features into layouts. The built-in property archive and details are available when the site's theme is used; Elementor Free does not provide Elementor Pro's archive/single template builder.

## New client setup

1. Create or confirm the client's WordPress installation, HTTPS, backup, mail delivery and staging environment.
2. Install and activate the SKELSTEM Brokerage OS core ZIP. The Licensing screen is available under SKELSTEM for an administrator to activate this site's licence; licensed operations and public property/enquiry features remain unavailable until activation succeeds.
3. Under **SKELSTEM → Settings**, set the agency's default country and currency. These defaults affect new property records and lead budget display; they do not rewrite existing records. The initial defaults are Nigeria and NGN for the existing Ruxem deployment. Other common currencies are available, and developers can add agency-specific codes through the `bos_property_currencies` filter.
4. Confirm WordPress site name, timezone, language, admin email, privacy policy, and mail provider. Set the client's logo, colors, pages, menu, and footer in the chosen theme/page builder.
5. Create client-specific users and assign the appropriate SKELSTEM roles. Review role access with separate test accounts.
6. Add real properties and verified contact details. Demo inventory is never automatically seeded on activation; if demo data is deliberately loaded, remove it before launch.
7. Configure enquiry routing, digest recipients, reminder timing, and notification preferences.
8. Run the acceptance checks in the staging environment, then back up before production installation.

## Licensing and site transfers

- Obtain one unique activation key for the client's authorized installation. Do not reuse a key for another brokerage.
- Configure the exact licensing-service endpoint and its matching public key/issuer in `wp-config.php`, then enter the key in **SKELSTEM → Licensing**. The public key is not a secret; the operator token and signing private key are secrets and must never be installed on a client WordPress site.
- Each licence has explicit production and nonproduction seat limits. LocalWP, development and staging installations count against the nonproduction allocation. Deactivate old installations through the Licensing screen before transferring a seat.
- If the service is temporarily unreachable, the plugin honors the last cryptographically verified active status for up to 30 days. After that signed grace period, licensed writes and public catalogue/enquiry features pause until a fresh status is verified.
- An inactive licence does not delete records. Authorized staff can continue viewing and exporting existing records, and the administrator can reach Licensing to renew, activate or deactivate.
- This is a practical licensing control, not protection against a site owner who deliberately edits the installed PHP. Do not promise that the ZIP is impossible to copy or patch. Commercial terms, support and protected update delivery remain separate work.

### Disposable staging setup

Use the staging Worker and matching staging public key only. Apply the two pending D1 migrations and deploy with `scripts/deploy-staging-enforcement.ps1`; the helper checks the staging Worker/database IDs and requires the exact confirmation `DEPLOY STAGING ENFORCEMENT`. Issue a disposable 30-day staging licence with `scripts/issue-staging-pilot-license.ps1`; its key is displayed once in the local PowerShell window. Configure a separate throwaway WordPress/LocalWP site as `local` and test activation, seat limits, mutation blocking after revocation/expiry, and record read/export access. Do not run these steps against the production Worker or live Ruxem site.

## Brand separation

The generic core package excludes Ruxem's homepage styles and script. Ruxem keeps those through a separate MU-plugin presentation layer installed only on the Ruxem LocalWP site. Do not install the Ruxem add-on on another agency's site. For a client who wants an Elementor-built site, use the core shortcodes and that client's own Elementor templates and CSS.

## Boundaries

- Each WordPress installation serves one brokerage. Do not use the fixed internal company identifier as a tenant-security boundary or as a way to host multiple agencies in one database.
- Cross-agency portals, shared databases, agency-level data partitioning, and consolidated multi-tenant reporting are not part of this deployment model.
- Core PHP files are present on a client-hosted WordPress server and can be inspected by a site administrator. A license, contract, support, updates, and hosted services can protect commercial value; source obfuscation cannot make customer-hosted PHP secret.
- This plugin tracks operational workflows. It does not replace legal advice, signed transaction documents, escrow, or payment processing.

## Package contents

- `skelstem-brokerage-os-0.21.1-client-core.zip` — generic client install.
- `ruxem-site-presentation-1.1.0-ruxem-only.zip` — Ruxem-specific appearance add-on; never a generic client dependency.
- `ruxem-localwp-portability-backup-2026-10-26.zip` — rollback snapshot of the local core and Ruxem presentation files before this portability pass.

