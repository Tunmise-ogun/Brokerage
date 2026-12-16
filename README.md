# SKELSTEM Brokerage OS

## Version 0.26.4 — calmer qualification autosave, stage labels

- Qualification autosave no longer fires, and flashes "Max budget must be at least the min budget", while an agent is still typing a budget. Leaving the field still saves and reports a real error.
- The Leads list shows stage names ("Inspection scheduled") instead of stored keys.

## Version 0.26.3 — safer offer acceptance, lead labels

- When the latest move on an offer is a counter-offer (sent or received), "Accept latest counter amount" is now ticked by default, so the deal opens at the counter price and terms. Previously it was unticked and an accepted counter could open the deal at the original offer amount. Untick it to accept the original offer instead.
- The Leads screen says "Add lead", "Search leads" and "No leads found" instead of WordPress's generic "Post" wording.

## Version 0.26.2 — readable lead sources

- Lead sources show as readable labels ("WhatsApp (website)", "Website form", "Walk-in", "Meta lead ads") in the leads list, lead page, dashboard, daily digest and alert emails. Stored values are unchanged, so reports and filters keep working.

## Version 0.26.1 — WhatsApp enquiries, phone action bar, soft licence lapse

**WhatsApp enquiries become leads.** Set the agency number under Settings → WhatsApp enquiries. WhatsApp buttons (on property pages, in the phone action bar, or anywhere with `[bos_whatsapp_button]`) open a short form asking for name and phone. Submitting creates a lead with source `website_whatsapp`, linked to the property and routed by the website sales rotation. WhatsApp then opens with a message naming the property, its link, the visitor's name and the enquiry reference, so the agent can match the chat to the lead. Visitors can choose "Skip and open WhatsApp". Every tap is counted on the property (Properties list → WhatsApp taps). If saving the lead fails, WhatsApp still opens. No WhatsApp Business API or paid provider is needed. Reports group these leads under "WhatsApp".

**Existing WhatsApp links are captured too.** Links already on the site that point to the agency's number (for example hard-coded `wa.me` buttons in Elementor HTML widgets or the footer) are upgraded in place: same look, but taps open the quick-details step and are counted. Share links (`wa.me/?text=`) and other numbers are left alone. Turn off under Settings → WhatsApp enquiries → Existing WhatsApp links.

**Phone action bar.** On phones, property pages show a bar fixed to the bottom with WhatsApp and Request a viewing. It hides while the enquiry form is on screen and can be turned off in Settings.

**Soft licence lapse (behaviour change).** When the licence is not active, the public catalogue, property pages, enquiry forms, WhatsApp capture and external lead webhooks keep working, and new enquiries are saved. Staff changes to leads, inspections, offers, deals and properties are paused; viewing and export remain available. The previous behaviour, which hid listings and forms, can be restored per site with `add_filter( 'skelstem_license_lapse_blocks_public', '__return_true' );`. Licence notices and the Licensing screen describe whichever mode applies.

**Upgrade note.** If the site already has a separate WhatsApp button (for example a WPCode snippet or theme feature), turn it off to avoid two buttons. Hard-coded `wa.me` links to the agency number are captured automatically; `[bos_whatsapp_button]` is available for new placements.

## Version 0.25.0 — phone-friendly catalogue and share previews

- On phones the catalogue shows Search, Purpose and Area with a "More filters" button; type, price, bedrooms, currency and rent period open on demand. Previously the filter form was about 880px tall on a phone and pushed the first listing more than two screens down. Desktop is unchanged, any active advanced filter opens the panel, and without JavaScript every filter stays visible.
- Single properties print Open Graph tags (title, price and location, link and the featured photo), so links shared on WhatsApp, Facebook and LinkedIn show a preview. Skipped automatically when Yoast, Rank Math, AIOSEO or SEOPress is active; control with the `skelstem_property_share_tags` filter.

## Version 0.24.1 — clearer licence states

- The Licensing screen no longer shows "active" after the signed offline grace has ended. It shows the expiry time and that public listings and enquiries are off.
- Visitors on a site whose licence has lapsed see a message they can act on ("please call or message us") instead of "contact the site administrator". Override with the `skelstem_license_required_message` filter.
- The lapsed-licence message is styled to match the catalogue.
- Licensing-service errors such as `unauthorized` or `seat_limit` are explained in plain sentences with the next step, instead of the bare code.

## Version 0.24.0 — release packaging and production hardening

- Restores the expected plugin layout: stylesheets in `assets/css/` and scripts in `assets/js/`. Packages built from the previous repository layout loaded no plugin CSS or front-end JavaScript.
- Adds `bin/build-zip.sh`, which checks the version header, confirms every enqueued asset exists, lints PHP, and writes `dist/skelstem-brokerage-os-<version>.zip`.
- Public enquiry forms now work on cached pages. A no-store `GET /wp-json/bos/v1/form-token` route issues a fresh signed token; the form script refreshes a stale token before sending and retries once after an expired-token response.
- Fixes a visitor's second enquiry from the same page being silently treated as a duplicate.
- Role and capability reconciliation now runs once per role-definition change instead of on every request, including front-end page views. ZIP upgrades still reconcile automatically.
- Licence managers see a dashboard warning when the licence heartbeat is overdue, and a clear error when public listings and enquiries are switched off.
- Plugin header: `Requires at least`, `Domain Path`, licence statement and `Update URI: false` (prevents WordPress.org from offering an unrelated plugin with the same slug as an update).

## Version 0.23.0 — source-scoped external lead intake

- Adds Dashboard → Lead integrations for Meta Lead Ads, WhatsApp providers, property portals, and other approved sources.
- Issues an independent 256-bit connection key per source; stores only a password hash and reveals a new key once after generation or rotation.
- Adds a public `bos/v1/integrations/leads/{source}` JSON endpoint with server-assigned source attribution, contact and payload validation, rate limiting, property validation, and 30-day event-id deduplication.
- External intake creates a normal SKELSTEM lead through the existing service, records its activity and audit history, and uses the agency's configured website sales rotation when one is set. If no sales rotation is configured, it follows the existing unassigned-lead flow. External callers cannot set lead owner, status, or arbitrary source.
- Adds optional campaign, ad, and form identifiers to the lead record for later attribution analysis. Contact data stays on the client WordPress site.
- Provider-specific field mapping and Meta/WhatsApp permissions are configured by the agency or its approved automation provider. This is a secure webhook intake layer, not a direct Meta OAuth or WhatsApp Cloud API setup wizard.

### External lead webhook setup

An administrator opens **Dashboard → Lead integrations**, enables a source, and generates a key. Copy the key into the connected provider or automation tool; it is shown once. Send a `POST` request to the endpoint displayed for that source, using `Content-Type: application/json` and the `X-BOS-Integration-Key` header. The payload requires a unique `event_id`, `name`, and either `phone` or `email`. Optional fields are `message`, `property_id`, `campaign_name`, `campaign_id`, `ad_id`, and `form_id`. The same `event_id` may be retried for 30 days without producing a duplicate lead. When the existing website sales rotation has eligible staff configured, integration leads use that rotation; otherwise they remain unassigned. Use HTTPS for every public deployment and rotate keys after staff or vendor access changes.

## Version 0.22.5 — sales performance style loading fix

- Explicitly enqueue the SKELSTEM admin design stylesheet on the Sales Performance page so its layout, cards, and responsive styles render.

## Version 0.22.4 — sales performance dashboard UI refinement

- Reworked the Sales Performance screen for clearer hierarchy, stronger contrast, readable metrics, and responsive deal action cards.
- Kept the existing lead, offer, inspection, deal data, filters, and permission scopes.

## Version 0.22.3 — sales performance dashboard

Adds a role-scoped Sales Performance screen linking selected lead cohorts to inspection records, offer activity, accepted offers, active deals, completed deals, currency-separated agreed value, and deal next actions. Date and lead-owner filters are explicit; deal values are not combined across currencies, and current pipeline value is labelled as operational visibility rather than a forecast. Managers and authorized sales users see only leads and related deals in their existing access scope. Completed deals remain separate from the lead Won outcome.

## Version 0.22.2 — reschedule follow-ups from the workbench

Staff can update a lead follow-up date, time, and next action directly from the Follow-up workbench. Rescheduling uses the existing permission-checked lead action, records the change in lead activity and audit history, and returns staff to their current queue view. Existing mark-complete behavior remains available.

## Version 0.22.1 — keep WordPress administration available

Unlicensed sites can still use the WordPress dashboard, Plugins page, and site settings to restore or update the plugin. Brokerage OS operations remain protected by role capabilities and server-side REST/public-feature checks. Licensing activation and recovery remain available without trapping administrators in a redirect loop.

## Version 0.22.0 — licence enforcement pilot

An active, valid signed licence is required to create or change Brokerage OS records and to serve the public property catalogue and enquiry features. Activation uses a site-specific key and the licensing service enforces production and nonproduction seat limits. Revoked, expired, unactivated, or out-of-grace installations cannot perform licensed operations. Temporary service outages do not interrupt an installation while its last signed active status remains inside the 30-day offline grace period; the plugin checks daily and contacts the service only when its signed next-check time is due.

For record continuity, authorized staff retain access to existing records and exports when a licence is inactive. Administrators with settings access can still reach the Licensing screen, activate, and release an installation. This is a deterrent and legitimate-use control for client deployments; PHP source installed on a client-controlled server can be inspected or modified, so it is not tamper-proof DRM. Update and support entitlement flags are recorded by the licensing service, but this release does not yet provide a protected update channel or support portal.

The staging API is `https://skelstem-licensing-staging.wpchipsagency.workers.dev` with issuer `skelstem-licensing-staging`. Use the matching **staging-only** public key from the SKELSTEM licensing deployment kit in the disposable staging site's `wp-config.php`. Do not use a production key or production licence for staging verification.

## Version 0.21.4 — licensing pilot verification

This build retains the administrator-only, manually submitted, observe-only licensing flow. It does not block Brokerage OS features or access to records. The licensing screen now supports the production pilot endpoint, limits HTTPS endpoints to SKELSTEM's known Worker hostnames or a hostname explicitly allowlisted in `wp-config.php`, and verifies the signed response algorithm, issuer, product, installation, site URL, environment, status, activation reference, and expiry before saving a status. For a future custom API hostname, define `SKELSTEM_LICENSE_API_HOST` to that hostname and `SKELSTEM_LICENSE_EXPECTED_ISSUER` to the exact signed issuer in `wp-config.php`. No licence key or brokerage data is sent except when an authorized administrator explicitly activates or checks status.

This remains a pilot build, not commercial enforcement. It does not lock out an unlicensed installation, deliver updates, or provide a customer portal. Existing brokerage records and workflows remain available independently of licensing.

## Version 0.21.3 — licensing observe-only prototype

This build adds an administrator-only, manually submitted licensing status screen. It is for local prototype testing only. Licensing status never blocks Brokerage OS features or access to records. No request is made until an administrator explicitly submits an activation or status action. Do not use real customer keys or deploy this prototype commercially.

This build keeps agency operations in a reusable, brand-neutral plugin core and keeps Ruxem's public-site presentation in a separate Ruxem-only MU-plugin. Install one core plugin on each agency's own WordPress site and database; the current product is single-agency-per-install, not multi-tenant. Set the new property's default country and currency in **SKELSTEM → Settings → Agency market defaults**. Existing property and transaction data is preserved. The generic release excludes the Ruxem homepage CSS and script. See the client installation guide for setup, Elementor boundaries, and deployment steps.

Version 0.20.3 makes plugin removal data-preserving. Deactivation and uninstall leave all brokerage records, settings, role metadata, notifications, and offer-deletion audit snapshots in the WordPress database for a possible reinstall. The separate offer audit records remain alongside the records they document. This release does not provide a bulk-purge screen; any permanent agency-wide cleanup must be separately authorized, backed up, and governed by the agency's retention policy. Pending offer-deletion notification retries are unscheduled at deactivation and rediscovered when the plugin is active again.

Version 0.20.2 hardens offer archiving, restoration and permanent deletion. Archived offers are read-only on the server and visible only in the separate archive queue to managers and administrators. Both archive and restore require a reason and recheck the user's lead scope. Permanent deletion remains administrator-only and is limited to unaccepted offers without linked deals; the server rechecks eligibility inside an atomic database transaction. The independent administrator-only audit snapshot must be stored and verified before deletion, and the offer can never cascade-delete deals, inspections, leads or their histories. Authorized managers receive a reason-bearing in-app alert after commit; failed delivery remains pending for automatic retry, with deduplication. Audit records have no ordinary edit or delete capability. Version 0.20.1 introduced the archive and deletion workflow. The version also retains the v0.20.0 offers and deals workflow: separate records, a one-time migration of v0.19 transactions, negotiation snapshots, controlled decisions and deal tracking. Existing legacy offer IDs are retained. Completing a deal does not automatically mark a lead Won.

Version 0.19.0 introduced the initial Offers & Deals workspace for Managers and Sales users.

## Offers & Deals

Offers are separate records linked to one lead and one property. Drafts can be submitted, countered by either side, accepted, declined, or withdrawn. Each saved revision stores its date, staff member, amount, currency, expiry, terms, status, and note; prior snapshots remain visible on the offer.

Accepting an offer is restricted to Administrators and Managers. It creates one linked deal, captures the agreed amount and terms, and requires a responsible staff member, first next action, and due date. The deal has an independent Active / Completed / Cancelled status and a freely editable Due diligence / Documentation / Payment & settlement milestone. Each progress, reassignment, correction, closure, and reopening is recorded in deal history and the linked lead activity timeline.

Before acceptance, the system checks the property's availability and active deal records. If it is already under offer or tied to another active deal, a Manager must explicitly override the conflict and provide a reason; Sold, Rented, Unavailable, and Withdrawn listings cannot be accepted. Completing a purchase marks the property Sold; completing a rental or lease marks it Rented. Reopening a completed deal restores its previous availability only if staff have not changed it since completion. Closing a deal does not mark its lead Won.

Sales users can work only with offers and deals for leads within their existing scope. Managers can access the agency queue and make offer decisions, revise agreed deal terms, assign deal owners, close or reopen deals, and approve conflict overrides. Notifications are limited to staff who can view the linked lead and deal. On upgrade from v0.19, each existing transaction keeps its WordPress record ID as an offer; accepted transactions receive a linked deal. Since the previous version did not preserve every revision, migration labels the imported snapshot and does not invent missing history.

Version 0.18.2 adds the Ruxem Services page presentation and loads shared design styles on that page. The LocalWP Services page links property goals to supported catalogue filters and enquiry paths.

Version 0.18.1 refreshes the About page presentation and adds three clearly labelled illustrative testimonial cards for preview. Replace the sample quotes with real client wording and permission before publishing. It also loads the Ruxem design styles on About, Contact, and FAQ pages.

Version 0.18.0 refreshed property details with an editorial gallery, prominent property facts, a focused enquiry panel, and long descriptions below the photos. It added record-driven city cards and responsive homepage enquiry styling, plus About, Contact, and FAQ pages.

Version 0.17.0 adds lead-list filters for pipeline stage and, for managers, lead owner including unassigned leads. Staff continue to see only leads permitted by their existing assignment scope.

Version 0.16.3 replaces the text share action with a compact icon that opens WhatsApp, Facebook, email, and copy-link options. It adds a dedicated rich-text Long description field to property details and displays it in a readable About this property section; existing WordPress content remains the fallback when the new field is empty. Viewing coordination guidance now sits with the enquiry form instead of beside the viewing button. Version 0.16.0 adds record-driven Similar properties and the editable viewing-request message prefill.

Version 0.15.9 adds a prominent Request a viewing action near the property price and details. It takes visitors directly to the existing property enquiry form, with a short explanation that the team will coordinate a suitable visit. It appears only when the property accepts enquiries and the built-in detail view includes the form; no instant booking or confirmation is implied.

Version 0.15.8 adds an accessible property photo viewer. Visitors can open gallery images in a full-screen dialog, move between photos with on-screen controls or arrow keys, and close it with Escape. The viewer uses image alt text and captions when available and runs on the built-in property detail view, including when embedded through Elementor shortcodes.

Version 0.15.7 hardens property video URL parsing so malformed query values are ignored safely.

Version 0.15.6 adds per-property tour videos. Property staff can enter HTTPS YouTube or Vimeo links; supported embeds appear responsively on the built-in property detail page, are available to Elementor layouts through `[bos_property_video]`, and are included as a validated `video_url` in the public property API. Other providers and unrecognized URLs are ignored.

Version 0.15.5 adds a one-click action to complete an inspection follow-up once it is due. Completion is limited to staff who can manage and view that assigned inspection, is recorded in inspection history and lead activity, and clears the matching lead-level follow-up when the due date is shared.

Version 0.15.4 adds one-click inspection date views for Today, Next 7 days, and All dates. The shortcuts use the configured WordPress timezone and preserve other active filters and role-based assignment scope.

Version 0.15.3 adds searchable inspection schedules. Staff can find appointments by inspection number, property, or prospect where their role permits access to the prospect record. Search respects the existing assignment scope and carries through list, calendar, and calendar-export views.

Version 0.15.2 adds secure, one-use appointment response links so prospects can confirm a proposed inspection or request a different time. Reschedule requests are logged and routed to assigned staff for availability review; the current appointment stays in place until staff updates it.

Version 0.15.0 refreshes the public Ruxem experience with a full-bleed Lagos aerial video hero, a featured property-tour video, richer property excerpts and image galleries, responsive catalogue and detail styling, and accessible motion controls. Demo records remain internally tagged; replace sample listings and prices with verified inventory before any public launch. Version 0.14.3 completes the Ruxem homepage header for Hello Elementor with the assigned responsive menu, sticky behavior, an Explore Properties action, and readable enquiry privacy text on the dark contact section. Version 0.14.1 adds a privacy notice beside public enquiry submission and links it to the site's published privacy policy. Version 0.14.0 adds record-driven featured listings, homepage search using the catalogue's supported filters, clear availability and demo labels, and Elementor Free homepage integration.

Version 0.13.0 adds opt-in round-robin assignment for new website enquiries. Managers choose eligible Sales users under Dashboard → Settings; selected users receive new website leads in rotation and get the existing assignment alert. Clear the selection to retain the unassigned-manager-alert workflow. Manual assignments and leads from other sources are unchanged. Version 0.12.0 makes the built-in public lead forms safe to retry: repeated clicks or a network retry reuse one submission key and do not create duplicate leads. Version 0.11.0 adds role-scoped external realtor referral reporting to Reports & Insights and CSV exports. Version 0.10.0 added internal attribution for prospects referred by an external realtor, including optional capture on public property enquiries, plus an auto-saved additional-requirements field. Elementor remains optional; the built-in property archive and single-property templates work with a regular WordPress theme.

Version 0.9.0 adds a manager-facing inspection reminder delivery monitor. It distinguishes failures with an automatic retry queued from those needing attention, shows delivery state per recipient, and lets a manager retry an eligible failed reminder.

Version 0.8.0 adds per-user notification preferences for dashboard alerts, inspection update emails, inspection reminder emails, and lead assignment emails. Existing staff keep the current delivery behavior unless they change a preference; prospect appointment messages and the daily digest have separate controls.

Version 0.7.0 adds a role-scoped inspection calendar download in standard iCalendar (`.ics`) format. It exports the current list filters or selected calendar month, includes no prospect contact details or private property address, and requires an authenticated WordPress session and nonce. The file can be imported into calendar apps that support iCalendar. Version 0.6.0 adds a monthly inspection calendar alongside the existing list. Calendar navigation, status/property/agent filters, assigned-user visibility, and appointment links reuse the inspection worklist permissions. Calendar dates and times follow the WordPress site timezone. Version 0.5.0 adds Reports & Insights for lead pipeline, first-response SLA, follow-up workload, inspection outcomes, and enquiry sources. Managers can filter by lead owner; sales users see their assigned leads and accessible inspections; marketing users see aggregate source attribution only. CSV exports follow the same role scope and contain summary data, not lead contact details. Version 0.4.0 extends the inspection interface design across the overview, lead detail, property management, notifications, settings, and public property catalogue. It also adds a role-scoped follow-up workbench with overdue, due today, upcoming, search, and one-click completion. Follow-up dates are saved and displayed in the WordPress site timezone. Version 0.3.5 fixes inspection notifications so they open the recipient's assigned appointment, adds recoverable inspection deletion for managers and inspection officers, and refreshes the inspection worklist with clearer status guidance and responsive styling. Version 0.3.4 registers the SKELSTEM Dashboard and Overview before child pages, so WordPress keeps Dashboard as the menu landing page and generates the standard admin URL for Inspections. Version 0.3.3 fixes an administrator access regression by allowing WordPress to generate the property's unique read capability instead of reusing the global `read` capability. Version 0.3.2 added an opt-in set of five fictional demo properties to the first-party catalogue and fixed the private notification post type so it registers within WordPress's 20-character limit. Any legacy notification records are moved to the valid internal name automatically. SKELSTEM owns property records and operations; a WordPress theme provides the site shell, and Elementor can provide dynamic templates when available.

## Property catalogue

The plugin registers the `skelstem_property` post type with a public archive at `/properties` and individual property pages. Staff with the property management capability can create and edit properties from the WordPress dashboard.

Property records support:

- Price, currency, sale/rent/lease purpose, and rental price period.
- Property type and availability (`available`, `under_offer`, `unavailable`, `rented`, `sold`, or `withdrawn`).
- Neighbourhood, city, state, country, and a separate exact street address.
- Bedrooms, bathrooms, toilets, parking, and floor area.
- Featured image and an additional image gallery.
- Public listing and individual property pages, search, and filters for purpose, type, area/city, price, and bedrooms.

Only available and under-offer published properties appear publicly. New inspections can be booked only against available properties. The exact street address is excluded from public REST metadata and public pages by default. Staff can reveal it on the public listing with the “Show exact address publicly” setting; confirmed inspection notices can include it for the prospect.

### Displaying properties

The plugin provides a working `/properties` archive and individual property pages. Elementor Pro can replace those views with its archive and single-property templates. Safe public fields are registered as post metadata for Elementor dynamic tags; the exact address remains private unless explicitly exposed in the property record.

For an Elementor page built from widgets, add a Shortcode widget with:

```text
[bos_property_list]
```

Use this shortcode on a regular page such as `/find-a-property`; `/properties` is already the plugin's property archive. If you use an Elementor Pro archive template, build the catalogue there instead.

On a custom single-property layout, use:

```text
[bos_property_detail]
[bos_property_inquiry]
```

`[bos_property_detail]` includes the enquiry form by default. Use `[bos_property_inquiry]` separately when you want to place the form elsewhere in the layout.

For a homepage, use an Elementor Shortcode widget with `[bos_property_search]` and another with `[bos_featured_properties limit="3"]`. The search supports purpose, property type, area/city, currency, min/max budget, and rent/lease period, then submits to the existing `/properties` archive. Select **Feature this property on the homepage** in the property editor to curate the cards. Featured cards show availability and identify records loaded with the fictional demo-data tool. These shortcodes work with Elementor Free and do not require Elementor Pro.

Use `[bos_property_cities limit="6"]` to show cities with currently public listings; cards and counts are generated from the property records.

### Public property API

- `GET /wp-json/bos/v1/properties` lists available properties. It supports `page`, `per_page`, `search`, `purpose`, `type`, `currency`, `price_period`, `city`, `min_price`, `max_price`, `bedrooms`, and `include_under_offer` filters.
- `GET /wp-json/bos/v1/properties/{id}` returns one publicly visible property.
- Public responses include the exact address only when the property is explicitly set to show it publicly.

The built-in WordPress API is also enabled for Elementor and editor integration. Only the registered public property fields are exposed as REST metadata; the exact address is not registered for public REST access.

### Property enquiries

Each public property page includes an enquiry form. It submits through the existing protected lead endpoint and stores the property ID on the new lead. Prospects can optionally enter the name and brokerage of the realtor who referred them; authorised staff can review and update those details on the lead. The server checks that the submitted property exists, is published, and is available for enquiries before creating the lead.

The built-in property and lead form shortcodes include a per-submission idempotency key. If the same request is retried after a network interruption, SKELSTEM returns success without creating another lead. A fresh form submission receives a new key and creates a new enquiry as usual. Existing REST clients may omit the key and retain the previous behavior.

Lead qualification includes budget, preferred area, property type, timeline, readiness, and additional requirements. Qualification changes are saved to the lead record and logged in its activity history.

## External realtor referral reporting

Reports & Insights groups attributed leads by referring realtor and brokerage, with lead, qualified, and won counts plus a win rate. It follows the selected report dates, lead-owner filter, and the current user's lead visibility. Marketing-only users continue to see aggregate source groups and do not see individual realtor or brokerage names. CSV exports include the same role-scoped partner totals and omit prospect contact details.

## Website enquiry routing

Under Dashboard → Settings, managers can select one or more eligible Sales users for website enquiries. New website leads rotate through that list, are recorded as assigned when created, and trigger the normal owner notification. Users must have the Sales role and lead-view access. Existing leads and manually assigned leads are not changed. If no users are selected, website leads remain unassigned and managers receive the existing alert. Other lead sources keep their current assignment behavior.

## Inspection workflow

- Inspection records remain separate from lead records. One lead can have several inspections across different properties.
- Agents and coordinators are assigned per inspection. An agent can also coordinate their own viewing.
- Appointment statuses are requested, scheduled, confirmed, completed, no-show, and cancelled. Scheduled means the team selected a date and time; confirmed means both the prospect and staff explicitly agreed to the appointment. Rescheduling changes the existing appointment and adds a history event.
- Property access has its own pending, confirmed, or unavailable status.
- Date and duration, feedback, outcome, next action, follow-up, and cancellation reason are recorded per inspection.
- Staff and property conflicts are checked server-side inside an InnoDB transaction.
- Confirmations, cancellations, reschedules, and reminders send email; assigned staff also receive in-dashboard notifications.
- Managers see agency-wide inspection work. Sales staff and inspectors see work assigned to them.
- Managers and inspection officers can move assigned appointments to Recently deleted and restore them later; all edits remain in the appointment's change history.
- The dashboard shows today’s inspections, items needing attention, upcoming appointments, and recent completed outcomes.

### Notification preferences

Each staff member can choose notification channels under Users → Profile → Brokerage OS notifications. Dashboard alerts, inspection update emails, upcoming-inspection reminder emails, and lead assignment emails have separate switches. The daily management digest retains its own opt-in. Existing staff receive all current notifications by default. These preferences affect staff delivery only; prospect confirmations, reschedules, and cancellations are unchanged.

Managers configure inspection reminder timing in Dashboard → Settings. Choose one or more of 48, 24, 12, 2, or 1 hour before the appointment. Reminders are sent only for active scheduled or confirmed appointments, and are re-timed after rescheduling. Failed email attempts are retried up to three times. WP-Cron timing depends on site traffic; use a server cron for dependable production delivery.

Managers can review failed reminders in Dashboard → Delivery monitor. It separates automatic retries already in the queue from deliveries that need attention, shows recipient-level delivery states without exposing email addresses or phone numbers, and offers a nonce-protected manual retry when no retry is queued.

### Reminder delivery monitor

Managers and administrators can open Dashboard → Delivery monitor to review failed reminders for active appointments. The queue shows whether an automatic retry is scheduled, the last attempt count, and delivery status for the prospect and assigned staff without displaying email addresses or phone numbers. When no automatic retry is queued, a manager can retry the reminder after correcting the mail or recipient issue. A successful status means WordPress accepted the email; it does not confirm delivery by an external mail provider.

### Inspection calendar

On the Inspections page, switch between List view and Calendar view. The monthly calendar supports previous/next month navigation and filters by status, property, assigned agent (for managers), and attention. Each calendar item opens its inspection record. Times follow the WordPress site timezone; requests without a scheduled date stay available in List view. Sales staff and inspection officers see only appointments assigned to them, matching the list view.

Use **Export calendar** to download an iCalendar (`.ics`) file for appointments shown by the selected filters or month. The export follows the same user scope as the page and omits prospect contact details and exact street addresses. Import it into a calendar app that supports iCalendar. It is a snapshot; changes made in SKELSTEM require another export and import.

Inspection schedule and conflict protection require the WordPress `users`, `posts`, and `postmeta` tables to use InnoDB. WordPress-Cron reminders can be delayed on low-traffic sites; use a server cron in production.

## Lead follow-up workbench

The Dashboard menu includes a Follow-ups page for staff who can view leads. Sales users see only leads assigned to them; managers and other lead-assignment users see the agency-wide queue. Commitments are grouped into overdue, due today, and upcoming views, with search by lead name and a direct link to the lead record. **Mark done** completes the commitment and records the action in the lead activity history. Follow-up date entry and display use the configured WordPress site timezone.

## Reports & Insights

The Reports page provides a date-filtered view of lead stages, first-response time and SLA, current follow-up backlog for the lead cohort, inspection statuses and recorded outcomes, and lead source performance. Managers can also filter by lead owner, including unassigned leads. Sales staff are limited to their assigned leads and inspections visible to them. Marketing staff receive grouped source totals and conversion counts only; they do not receive lead names, contact details, pipeline records, or inspection details. CSV downloads contain the same summary data shown to the current role and are protected by capability and nonce checks.

## Roles and API conventions

The REST namespace is `bos/v1`. Capabilities use the `bos_*` prefix. Property editing is restricted to administrators, managers, and marketing staff; marketing users do not receive private lead or inspection access. Marketing can view aggregate source reports. Managers can view the whole inspection schedule, while sales staff and inspectors are limited to their assigned inspections.

The plugin moves the lead API from the source archive’s `/wp-json/skelstem/v1` namespace to `/wp-json/bos/v1`. Update any existing API clients that use the old route.

## LocalWP review and installation

1. Back up the LocalWP site and database.
2. Install this ZIP in a LocalWP copy first and confirm the public `/properties` page and property editor work with the active theme.
3. Add a sample property with a featured image, gallery, price, location, and available status.
4. Submit an enquiry from that property, verify the new lead links to it, then schedule an inspection and record its outcome.
5. Review the site as manager, sales, inspector, and marketing roles.

On the Properties admin screen, choose **Add five demo properties** to create published sample listings for the end-to-end walkthrough. The titles and descriptions identify them as fictional, and their addresses are marked as non-real. Use the loader on a LocalWP copy; delete the samples after testing. The action is opt-in and skips samples that were already created.

The plugin is syntax-checked with PHP 8.2 and runtime-checked against the LocalWP site. Version 0.3.4 covered the Dashboard-first menu, role access, property catalogue, enquiry endpoint, in-app notifications, and inspection property selection. Version 0.3.5 additionally verified that existing Inspector notifications open their assigned inspection, that Inspector can delete and restore assigned inspections while Sales cannot delete, that appointments move between the active and recovery lists, and that both views render for the Inspector role. The temporary delete/restore verification ran inside a rolled-back database transaction, so no appointment data was changed. Version 0.4.0 was activated in LocalWP, and all 36 PHP files passed syntax checks. Runtime rendering checks covered the overview, lead detail, notifications, settings, property catalogue, and follow-up queue. The follow-up checks verified overdue/today/upcoming buckets, Sales assignment scoping, manager agency-wide access, site-timezone date saving, invalid-date rejection, and completion behavior. Temporary test leads were created inside a rolled-back database transaction, leaving no test records. Version 0.5.0 was installed in LocalWP after saving a plugin backup; all 37 PHP files pass syntax checks. Sixteen transaction-scoped checks verified manager and sales scoping, unassigned-owner filtering, inspection status and outcome counts, overdue follow-ups, SLA denominators, marketing source buckets, role-specific screen rendering, and CSV formula-injection protection. Rollback verification found no QA posts or users left behind. Version 0.6.0 is active in LocalWP after saving a v0.5.0 backup and passes all 37 PHP syntax checks. Isolated calendar checks verified month validation and navigation, filter preservation, site-timezone conversion, and lead-name permission handling. Read-only WP-CLI rendering against LocalWP confirmed that the calendar and navigation render for both an agency-wide manager and an assigned staff account, and that visible calendar event counts match each role-scoped query. The original list also renders for both roles, with its cards matching role-scoped queries. Version 0.7.0 is active in LocalWP after saving a v0.6.0 rollback backup; all 37 PHP files pass syntax checks. Runtime checks exercised the nonce-protected calendar download for manager and assigned staff, confirmed that role scope and selected filters are respected, and verified calendar formatting, line folding, and omission of private contact/address data. These checks used existing data and created no records. Browser visual review remains to be checked. Staging, production, and outbound email delivery have not been tested. External Google/Outlook calendar sync, maps and travel time, WhatsApp, multi-property itineraries, and conversion-cohort reports are future work.


### v0.8.0 LocalWP verification

Version 0.8.0 is active in LocalWP after saving a v0.7.0 plugin backup. All 38 PHP files pass syntax checks. Runtime checks rendered preferences for an inspection officer and a manager, confirming the inspector is not offered a manager-only digest setting. Transaction-scoped checks verified independent in-app, lead assignment email, inspection update email, and reminder email opt-outs; opted-out reminders are marked skipped, while confirmed prospect reminders continue. Test emails were intercepted before delivery and all temporary metadata and notification posts were rolled back. No persistent records or preference changes were created. Browser visual review and external email delivery remain unverified.

### v0.9.0 LocalWP verification

Version 0.9.0 is active in LocalWP after saving a v0.8.0 plugin backup. All 39 PHP files pass syntax checks. Runtime checks verified serialized failed-reminder lookup, queued versus exhausted retry states, manager access, inspector exclusion, and the nonce-protected Retry now form. A transaction-scoped test populated queued and exhausted failures and ran the nonce-protected manual retry action with WP mail intercepted; delivery was marked sent, then the temporary post and scheduled event were rolled back. No real emails were sent or test records remain. Rescheduling now clears prior reminder results for every supported reminder window so the new appointment can receive its own reminders. Browser visual review and external mail-provider delivery remain unverified.

### v0.10.0 LocalWP verification

Version 0.10.0 is active in LocalWP after saving a v0.9.0 plugin backup. All 39 PHP files pass PHP 8.2 syntax checks. The public property archive and a sample property page both returned successfully, and the property enquiry form includes the optional realtor name and brokerage fields. The public properties API returned four listings without populated exact street addresses, and the WordPress property endpoint did not expose private address metadata. An invalid public enquiry token was rejected with HTTP 403, and unauthenticated lead-list access returned HTTP 401. Isolated qualification checks verified that additional requirements are accepted and that the 2,000-character limit is enforced. Browser visual review, a database-backed lead save round trip, and external mail-provider delivery remain unverified.

### v0.11.0 LocalWP verification

Version 0.11.0 is installed in LocalWP after saving a v0.10.0 plugin backup. All 39 PHP files pass PHP 8.2 syntax checks. Isolated report checks verified normalized realtor grouping, qualified and won counts, date and owner filters, sales-user assignment scope, HTML escaping, and CSV formula protection. The live property archive and demo property page returned HTTP 200, the public properties API returned four listings, and the page assets report version 0.11.0. The admin report was not visually exercised in an authenticated browser session. No leads or other database records were created or changed during this update.

### v0.12.0 LocalWP verification

Version 0.12.0 is installed in LocalWP after saving a v0.11.0 plugin backup. All 39 PHP files and the new public form JavaScript pass syntax checks. Isolated checks verified repeated submissions create one lead, fresh submissions create a new lead, an in-progress retry is safely rejected, failed creation can be retried, malformed keys are rejected, and older API clients without a key still work. The live property page and versioned form script returned HTTP 200, and a malformed signed submission key was rejected with HTTP 400 before lead creation. A valid database-backed form submission was not made, so persistent retry behavior remains to be verified. No lead was created or changed during these checks.

### v0.13.0 LocalWP verification

Version 0.13.0 is installed in LocalWP after saving a v0.12.0 plugin backup. All 39 PHP files pass PHP 8.2 syntax checks. Isolated checks verified selected-user rotation and wraparound, settings validation against eligible Sales users, the unassigned fallback, and protection against public callers choosing a lead owner or source. The live `/properties/` page and public properties API returned HTTP 200, with four listings. No lead was created or changed during verification. A database-backed enquiry round trip and authenticated visual review of Dashboard → Settings remain to be checked.

### v0.14.0 LocalWP verification

Version 0.14.0 is active on the LocalWP site. All 39 PHP files pass syntax checks. The Elementor 4.3.5 document loader reads the homepage's nine sections and three BOS form/listing shortcodes. The homepage, property archive, and Lagos rental-filter result returned HTTP 200; the homepage rendered exactly three featured cards, one homepage search form, visible demo labels, and the enquiry form. All three demo photo attachments returned HTTP 200. No enquiry was submitted during this check. The existing Privacy Policy page remains a draft, so its footer link needs review before launch. The site has no custom logo assigned in WordPress; the current theme site title remains in the header.
