# GPS Courses - Complete Plugin Documentation

> **This document is the canonical reference for the GPS Courses plugin.** It is auto-maintained against the actual codebase and reflects what is shipped today, not legacy state. Update it when the architecture changes.

## Executive Summary

| Field | Value |
|-------|-------|
| Plugin Name | GPS Courses |
| Version | **1.0.21** |
| Author | WebMinds (Julio Castro) |
| Client | GPS Dental Training (https://gpsdentaltraining.com) |
| Text Domain | `gps-courses` |
| License | Proprietary |
| Repo | https://github.com/juliocastrop/gps-courses |

GPS Courses manages dental training events, courses, monthly seminars, CE credits, ticketing, attendance, waitlists, and certificate generation. It is fully integrated with WooCommerce (sales) and Elementor (frontend display).

---

## Table of Contents

1. [System Requirements](#system-requirements)
2. [Architecture Overview](#architecture-overview)
3. [Directory Structure](#directory-structure)
4. [Database Schema](#database-schema)
5. [Custom Post Types](#custom-post-types)
6. [Core Classes (`includes/`)](#core-classes-includes)
7. [Core Features](#core-features)
8. [Individual Session Tickets (v1.0.4)](#individual-session-tickets-v104)
8b. [Promotional QR Codes (v1.0.5)](#promotional-qr-codes-v105)
8c. [Audience by topic (v1.0.15)](#audience-by-topic-v1015)
8d. [Course reviews (v1.0.16)](#course-reviews-v1016)
8e. [GoHighLevel guard & integrations health (v1.0.17)](#gohighlevel-guard--integrations-health-v1017)
8f. [GoHighLevel direct sync (v1.0.18)](#gohighlevel-direct-sync-v1018)
8g. [LeadConnector keep-alive (v1.0.19)](#leadconnector-keep-alive-v1019)
8h. [404 page & not-found log (v1.0.20)](#404-page--not-found-log-v1020)
8i. [Meta descriptions & GoHighLevel nightly maintenance (v1.0.21)](#meta-descriptions--gohighlevel-nightly-maintenance-v1021)
9. [Settings & Options](#settings--options)
10. [REST API](#rest-api)
11. [AJAX Endpoints](#ajax-endpoints)
12. [WordPress Hooks](#wordpress-hooks)
13. [Cron Jobs](#cron-jobs)
14. [Admin Menu Structure](#admin-menu-structure)
15. [Elementor Widgets](#elementor-widgets)
16. [Business Logic Details](#business-logic-details)
17. [Known Issues & Solutions](#known-issues--solutions)
18. [Changelog](#changelog)

---

## System Requirements

| Component | Requirement |
|-----------|-------------|
| WordPress | 5.8+ |
| PHP | 7.4+ (8.0+ recommended) |
| WooCommerce | 5.0+ |
| Elementor | 3.0+ |
| MySQL | 5.7+ / MariaDB 10.3+ |
| SSL | Required for payments |

---

## Architecture Overview

The plugin separates concerns across discrete modules:

- **Sales** — WooCommerce integration (`class-woocommerce.php`) handles all monetary transactions. GPS-specific products map to ticket types, monthly seminars, or individual seminar sessions.
- **Catalog** — Custom Post Types define the catalog: `gps_event` (courses), `gps_seminar` (10-session programs), `gps_speaker`, `gps_ticket` (ticket type), `gps_session` (individual session).
- **Fulfillment** — On order completion the plugin generates tickets (`class-tickets.php`), enrollments (`class-seminar-registrations.php`), or session tickets (`class-session-tickets.php`).
- **Attendance** — QR-code based check-in via `class-attendance.php` (events) and `class-seminar-attendance.php` (seminar sessions). Both can also process individual session tickets.
- **CE Credits** — Immutable ledger in `wp_gps_ce_ledger` (`class-credits.php`). Awarded automatically on attendance.
- **Certificates** — TCPDF-generated, validated via public URL (`class-certificates.php`, `class-seminar-certificates.php`).
- **Waitlists** — Position-queued, 48h-window, hourly cron expiration (`class-waitlist.php`, `class-seminar-waitlist.php`).
- **Frontend** — Elementor widgets (`widgets/`) + shortcodes (`class-shortcodes.php`).

---

## Directory Structure

```
gps-courses/
├── gps-courses.php                 # Entry point, defines GPSC_VERSION = '1.0.4'
├── composer.json                   # endroid/qr-code, tcpdf, phpmailer, bacon/qr-code
├── CLAUDE.md                       # Short Claude instructions
├── GPS_COURSES_FULL_DOCUMENTATION.md  # This document (canonical reference)
│
├── includes/                       # 35 PHP classes (see "Core Classes" section)
│   └── emails/                     # WC_Email subclasses
│       ├── class-ticket-email.php
│       └── class-credits-email.php
│
├── widgets/                        # 19 Elementor widgets
├── assets/css/                     # 14 stylesheets
├── assets/js/                      # 17 scripts
├── templates/emails/ticket.php     # Ticket email template
└── vendor/                         # Composer deps
```

---

## Database Schema

**13 tables total.** All prefixed with `wp_gps_`.

### 1. `wp_gps_tickets`
Generated when a course/event order completes. One row = one attendee admission.

| Column | Type | Notes |
|--------|------|-------|
| `ticket_code` | VARCHAR(50) UNIQUE | Embedded in QR |
| `ticket_type_id` | BIGINT | → `gps_ticket` CPT |
| `event_id` | BIGINT | → `gps_event` CPT |
| `user_id` | BIGINT (0 = guest) | Linked on register/login |
| `order_id` / `order_item_id` | BIGINT | WC linkage |
| `attendee_name` / `attendee_email` | VARCHAR | Designated attendee supported |
| `qr_code_path` | VARCHAR(500) | Filesystem path |
| `status` | ENUM('valid','used','cancelled') | |

### 2. `wp_gps_enrollments`
Course session enrollments (legacy/multi-session events).

### 3. `wp_gps_attendance`
Check-in events for course tickets. Methods: `qr_scan`, `manual`, `search`.

### 4. `wp_gps_ce_ledger`
**Immutable** ledger of CE credit transactions. Sources: `course_attendance`, `seminar_session`, `manual`. Types: `earned`, `adjustment`, `revoked`.

### 5. `wp_gps_certificates`
Generated PDFs with `certificate_path`, `certificate_url`, `certificate_sent_at`. Unique per ticket.

### 6. `wp_gps_waitlist`
Event ticket waitlist. Position-ordered, 48h notification window, statuses: `waiting`, `notified`, `converted`, `expired`, `removed`.

### 7. `wp_gps_seminar_registrations`
Monthly seminar enrollment (10 sessions, $750). Tracks `sessions_completed`, `sessions_remaining`, `makeup_used` (1/year), `qr_code`, `qr_scan_count`.

### 8. `wp_gps_seminar_sessions`
Individual sessions of a seminar. **v1.0.4 added 6 columns** for individual sales:

| New Column | Type | Purpose |
|------------|------|---------|
| `individual_price` | DECIMAL(10,2) | Per-session price |
| `individual_ce_credits` | DECIMAL(5,2) | CE for single-session attendee (default 2) |
| `individual_product_id` | BIGINT | WC product for this single session |
| `individual_sales_enabled` | TINYINT(1) | Toggle |
| `individual_capacity` | INT | 0 = unlimited |
| `individual_sold_count` | INT | Auto-incremented on order completion |

### 9. `wp_gps_seminar_attendance`
Per-session check-in. Tracks `is_makeup`, `credits_awarded` (default 2.00).

### 10. `wp_gps_seminar_waitlist`
Seminar program waitlist (whole program, not per-session).

### 12. `wp_gps_qr_codes` ⭐ **NEW v1.0.5**
One row per promotional QR (one per event/seminar). The `short_code` (8 chars, unambiguous alphabet) is the path segment in `/qr/{code}`. `target_url` is a cached permalink for display only — actual redirect resolves the permalink fresh from `post_id`. Soft-deleted via `deleted_at`.

| Column | Type | Notes |
|--------|------|-------|
| `id` | BIGINT PK | |
| `post_id` / `post_type` | BIGINT / VARCHAR | Linked event or seminar |
| `short_code` | VARCHAR(16) UNIQUE | URL path token |
| `target_url` | VARCHAR(500) | Cached, informational |
| `utm_source` / `utm_medium` / `utm_campaign` / `utm_content` / `utm_term` | VARCHAR | Defaults: `qr`/`print`/post-slug |
| `has_logo` | TINYINT(1) | Render logo at center |
| `scan_count` | INT | Cached running total (excludes bots) |
| `last_scanned_at` | DATETIME | |
| `created_at` / `deleted_at` | DATETIME | Soft-delete |

### 13. `wp_gps_qr_scans` ⭐ **NEW v1.0.5**
Per-scan log. Bots (`is_bot=1`) excluded from all dashboard aggregations.

| Column | Type | Notes |
|--------|------|-------|
| `id` | BIGINT PK | |
| `qr_id` / `post_id` | BIGINT | Denormalized |
| `scanned_at` | DATETIME | |
| `ip_hash` | VARCHAR(64) | SHA-256 of `IP + wp_salt('auth')` |
| `user_agent` | VARCHAR(500) | Truncated |
| `device_type` | VARCHAR(20) | `mobile` / `tablet` / `desktop` / `unknown` |
| `is_bot` | TINYINT(1) | Detected by UA regex |
| `country` / `country_code` / `region` / `city` | VARCHAR | Async-filled via ip-api.com |
| `referrer` | VARCHAR(500) | |

### 11. `wp_gps_session_tickets` ⭐ **NEW v1.0.4**
Individual session ticket sales (independent of full seminar registration).

| Column | Type | Notes |
|--------|------|-------|
| `id` | BIGINT PK | |
| `session_id` | BIGINT | → `wp_gps_seminar_sessions.id` |
| `seminar_id` | BIGINT | Denormalized for fast lookup |
| `user_id` / `order_id` | BIGINT | WC linkage |
| `ticket_code` | VARCHAR(50) UNIQUE | QR payload |
| `attendee_name` / `attendee_email` | VARCHAR | |
| `qr_code_path` | VARCHAR(255) | |
| `ce_credits` | DECIMAL(5,2) DEFAULT 2.00 | Awarded on check-in |
| `status` | VARCHAR(20) DEFAULT 'valid' | |
| `checked_in_at` / `checked_in_by` | DATETIME / BIGINT | |
| `created_at` | DATETIME | |

---

## Custom Post Types

Registered in [includes/class-posttypes.php](includes/class-posttypes.php).

### `gps_event` — Courses
**Meta:** `_gps_ce_credits`, `_gps_start_date`, `_gps_end_date`, `_gps_start_time`, `_gps_end_time`, `_gps_venue`, `_gps_address`, `_gps_objectives`, `_gps_speaker_ids`, `_gps_capacity`, `_gps_registration_deadline`, `_gps_schedule_topics` (JSON).

### `gps_seminar` — Monthly seminar program (10 sessions)
**Meta:** `_gps_seminar_year`, `_gps_seminar_capacity`, `_gps_seminar_product_id` (full-program WC product), `_gps_seminar_status`, `_gps_seminar_tuition` ($750 default).

### `gps_session` — Individual session in a multi-day event
**Meta:** `_gps_event_id`, `_gps_start`, `_gps_end`, `_gps_wc_product_id`, `_gps_speaker_ids`.

### `gps_ticket` — Ticket type (Early Bird, VIP, etc.)
Not public. **Meta:** `_gps_event_id`, `_gps_wc_product_id`, `_gps_ticket_type` (early_bird/general/vip/group), `_gps_ticket_price`, `_gps_ticket_quantity`, `_gps_ticket_start_date`, `_gps_ticket_end_date`, `_gps_ticket_status`, `_gps_ticket_features`, `_gps_ticket_internal_label`, `_gps_manual_sold_out`.

### `gps_speaker`
**Meta:** `_gps_designation`, `_gps_company`, `_gps_email`, `_gps_phone`, `_gps_social_twitter`, `_gps_social_linkedin`, `_gps_social_facebook`.

### `gps_organizer`, `gps_sponsor`
Linked entities via post meta.

**Taxonomies:** `gps_event_category`, `gps_event_tag`.

---

## Core Classes (`includes/`)

| Class File | Purpose |
|-----------|---------|
| `class-plugin.php` | Bootstrap, requires all classes, initializes hooks |
| `class-activator.php` | DB table creation, schema migrations (e.g. `migrate_session_individual_sales`, `migrate_tickets_designated_attendee`) |
| `class-posttypes.php` | Registers 6 CPTs + taxonomies, metaboxes, sessions admin table |
| `class-tickets.php` | Ticket CRUD, stock tracking, QR linking |
| `class-tickets-admin.php` | Admin UI for ticket types |
| `class-events.php` | Event helpers |
| `class-schedules.php` | Multi-day schedule management (uses `JSON_UNESCAPED_UNICODE`) |
| `class-qrcode.php` | QR generation via Endroid |
| `class-pdf.php` | TCPDF wrapper |
| `class-woocommerce.php` | All WC integration: order processing, account endpoints, auto-complete, guest linking, admin notifications |
| `class-credits.php` | CE credit ledger ops |
| `class-attendance.php` | Course check-in (QR/manual/search) |
| `class-certificates.php` | Course PDF certificate generation |
| `class-certificate-settings.php` | Certificate template config |
| `class-certificate-validation.php` | Public certificate validation endpoint |
| `class-seminars.php` | Monthly seminars admin (registrants, attendance, reports) |
| `class-seminar-registrations.php` | 10-session enrollment lifecycle |
| `class-seminar-attendance.php` | Session check-in (now also handles individual session ticket QRs) |
| `class-seminar-certificates.php` | Bi-annual seminar certificates |
| `class-seminar-notifications.php` | Daily 8am cron for reminder emails |
| `class-seminar-waitlist.php` | Seminar waitlist + hourly cron |
| `class-seminar-makeup-requests.php` | Makeup session requests |
| **`class-session-tickets.php`** ⭐ | **v1.0.4 NEW** — Individual session sales (see dedicated section) |
| **`class-qr-tracker.php`** ⭐ | **v1.0.5 NEW** — `/qr/{code}` rewrite, scan logging, async geo, redirect to live permalink with UTMs |
| **`class-qr-promotional.php`** ⭐ | **v1.0.5 NEW** — Sidebar metabox in event/seminar edit screens; SVG/PNG download endpoints; logo overlay |
| **`class-qr-dashboard.php`** ⭐ | **v1.0.5 NEW** — `gps-dashboard > QR Analytics` admin page with KPIs, charts (Chart.js CDN), top-N tables |
| `class-waitlist.php` | Event ticket waitlist + hourly cron |
| `class-emails.php` | Core email dispatch + password reset template |
| `class-email-settings.php` | Email branding/config |
| `class-email-template-manager.php` | Visual editor + live preview for email templates |
| `class-settings.php` | Settings registration (general, email, ticket, CE, WC) |
| `class-reports.php` | CSV exports + email blasts |
| `class-api.php` | REST routes (namespace `gps-courses/v1`) |
| `class-elementor.php` | Widget category + 19 widget registrations |
| `class-shortcodes.php` | Frontend shortcodes |
| `class-debug-helper.php` | Diagnostic admin tools |
| **`class-ghl-guard.php`** | **v1.0.17** — `GHL_Guard`: vetoes GoHighLevel WooCommerce webhooks for test orders / customers and unpublished products |
| **`class-integrations-health.php`** | **v1.0.17** — `Integrations_Health`: daily LeadConnector + GHL webhooks check, `integrations_alert` email, status card on Orders Diagnostic |
| **`class-not-found-page.php`** | **v1.0.20** — `Not_Found_Page`: branded 404 page (`templates/page-404.php`, `assets/css/gps-404.css`) inside the theme; switch Settings › Website pages › 404 page |
| **`class-not-found-log.php`** | **v1.0.20** — `Not_Found_Log`: records front-end 404s in `wp_gps_404_log`, daily prune, Tools › Not found (404) |
| **`class-meta-descriptions.php`** | **v1.0.21** — `Meta_Descriptions`: Yoast `wpseo_metadesc` fallbacks (faculty profiles, Terms & Privacy, /courses/, any singular page) and the 160-character cap |
| **`class-ghl-nightly.php`** | **v1.0.21** — `GHL_Nightly`: daily GoHighLevel maintenance (legacy tag cleanup, Email DND → site opt-outs), card + Run now in Settings › GoHighLevel |
| **`class-lc-keepalive.php`** | **v1.0.19** — `LC_Keepalive`: refreshes the LeadConnector plugin's OAuth tokens twice a day (its own refresh is broken), diagnostics on the status cards |
| `helpers.php` | Date/format/sanitize utilities |
| `emails/class-ticket-email.php` | `WC_Email` subclass for ticket confirmation |
| `emails/class-credits-email.php` | `WC_Email` subclass for CE credit notifications |

---

## Core Features

### 1. Ticketing (Events)
Multiple ticket types per event with time-based pricing. Stock counted from **completed orders only** (HPOS-compatible). QR-coded with email delivery.

### 2. Manual Sold-Out & Waitlist
- Admin can flag any ticket as sold-out via `_gps_manual_sold_out`.
- When sold out, the frontend shows a waitlist form instead of "Add to Cart".
- Waitlist queue tracked by `position`. On order cancel/refund → next person notified with 48h window.
- Hourly cron `gps_process_expired_ticket_waitlist` expires lapsed notifications and rotates the queue.

### 3. Event Calendar
Month/week/list views, AJAX-powered, 5-min cache. Colors: Courses `#0B52AC`, Seminars `#DDC89D`. Now includes individual seminar sessions.

### 4. CE Credits
Immutable ledger. Sources: `course_attendance`, `seminar_session`, `manual`. Types: `earned`, `adjustment`, `revoked`. Awarded automatically on check-in.

### 5. Attendance & Check-in
Three methods: `qr_scan`, `manual`, `search`. The seminar check-in handler in [class-seminar-attendance.php](includes/class-seminar-attendance.php) now branches on `qr_data.type === 'session_ticket'` to delegate to `Session_Tickets::check_in_by_code` for individual session attendees.

### 6. Monthly Seminars
- 10 sessions/year, $750 enrollment, 2 CE per session (20 total).
- 1 makeup per year, tracked via `makeup_used` flag.
- Bi-annual certificates: June 30, December 31.

### 7. Certificate Generation
TCPDF, public validation URL, bulk gen, email delivery with PDF attachment. Tracks `generated_at` and `certificate_sent_at`. Recent fix (commit `8ac0b97`): GPS branding, name capitalization, PDF attachment.

### 8. Email System
Visual template editor (`class-email-template-manager.php`) with live preview. Per-template configurable. Branding via Settings (logo, colors, footer). Recent additions: password reset, designated attendee.

### 9. WooCommerce Integration
- Auto-completes GPS-product orders on payment_complete.
- Tracks status changes and emails admins.
- Links guest orders on user register/login.
- New custom My Account tab: **My Individual Sessions** (v1.0.4).

### 10. My Account Tabs
- My Courses (`/my-courses/`)
- Monthly Seminars (`/seminars/`)
- CE Credits (`/ce-credits/`)
- My Tickets (`/my-tickets/`)
- Attendance History (`/attendance/`)
- **My Individual Sessions** (new, rendered inside seminars endpoint)

---

## Individual Session Tickets (v1.0.4)

The flagship v1.0.4 feature. Allows monthly seminar sessions to be sold standalone in addition to the full $750 program.

### Admin Configuration
In [class-posttypes.php](includes/class-posttypes.php) the seminar sessions metabox now has 6 extra columns per session row:

| Column | Field |
|--------|-------|
| Sell Individually | `individual_enabled` checkbox |
| Ind. Price | `individual_price` |
| Ind. CE | `individual_ce_credits` (default 2) |
| Ind. Product | dropdown of WC products |
| Sold | live count from `individual_sold_count` |

When saving, the linked WC product gets meta `_gps_session_individual_id` and `_gps_seminar_session_id` so reverse lookup works.

### `Session_Tickets` Class — Public Methods

[includes/class-session-tickets.php](includes/class-session-tickets.php)

| Method | Purpose |
|--------|---------|
| `init()` | Register WC + AJAX hooks |
| `process_session_order($order_id)` | On order completion, create one `wp_gps_session_tickets` row per item |
| `create_session_ticket($data)` | Generate code, QR, insert row |
| `get_ticket($id)` / `get_ticket_by_code($code)` | Lookup |
| `get_session_tickets($session_id)` | List valid tickets for a session |
| `get_user_session_tickets($user_id)` | User's purchased individual sessions (joined with seminar/session metadata) |
| `check_in($ticket_id, $checked_in_by)` | Mark attended, award CE |
| `check_in_by_code($code, $session_id)` | QR scan path; validates session match |
| `generate_certificate($ticket_id)` | Post-attendance PDF |
| `get_session_by_product($product_id)` | WC product → session lookup |
| `is_session_product($product_id)` | Boolean used by `class-woocommerce.php` to recognize GPS items |
| `get_available_count($session_id)` | Capacity remaining (0 = unlimited) |
| `generate_qr_code(...)` | QR image generation |
| `ajax_checkin_session_ticket()` | AJAX check-in |
| `ajax_get_session_individual_tickets()` | Admin: list tickets for a session |

### QR Payload Format
```json
{ "type": "session_ticket", "ticket_code": "GPS-S-XXXXXX" }
```
The seminar attendance handler dispatches based on `type`. Standard seminar registration QRs lack the `type` field and fall through to `Seminar_Attendance::check_in`.

---

## Promotional QR Codes (v1.0.5)

Generates downloadable promotional QR codes for events and seminars, with full server-side scan tracking and an analytics dashboard.

### Architectural choice: redirect-based QR
The QR encodes `https://gpsdentaltraining.com/qr/{short_code}` (not the permalink directly). On scan:
1. WordPress dispatches via rewrite rule to `QR_Tracker::handle_scan`.
2. Plugin looks up `short_code`, logs the scan, resolves `get_permalink($post_id)` **fresh**, appends UTMs, 302-redirects.
3. Final URL also carries `qr_id={short_code}` for downstream attribution.

This means: changing an event's slug never breaks printed QRs; the `post_id` is the stable anchor.

### Three modules

**[class-qr-tracker.php](includes/class-qr-tracker.php) — data + redirect (Phase 1)**
- Registers rewrite rule `^qr/([a-z0-9]{6,16})/?$` and `gps_qr` query var.
- `handle_scan()` is the entry point on `template_redirect`.
- `log_scan()` inserts into `wp_gps_qr_scans` and increments `scan_count` on the QR row (only when `is_bot=0`).
- `get_or_create_for_post($post_id)` is the public API used by the metabox to lazily create the QR row.
- `update_qr($qr_id, $fields)` whitelist-updates UTM/has_logo.
- `async_geo_lookup($ip)` runs as a one-shot cron (`gps_qr_geo_lookup`), hits `ip-api.com` (free tier, no key, 5s timeout), caches results in transients (~30 days), then back-fills geo on existing scan rows for that IP hash. Geo never blocks the redirect.
- IP hashing: SHA-256 with `wp_salt('auth')` — privacy-preserving but stable for the unique-scan count.
- Bot detection: UA regex covers `bot`, `crawler`, `spider`, `facebookexternalhit`, `slurp`, `lighthouse`, `headlesschrome`, `preview`.
- Short code alphabet: `abcdefghijkmnpqrstuvwxyz23456789` (no `0`/`O`/`l`/`1`).

**[class-qr-promotional.php](includes/class-qr-promotional.php) — metabox + downloads (Phase 2)**
- Registers a sidebar metabox `Promotional QR Code` on `gps_event` and `gps_seminar` edit screens.
- Inline live preview (PNG, 400px) via `gps_qr_preview` AJAX action.
- Download endpoints `gps_qr_download` for SVG (vector) and PNG (1024px). Logo toggle overlays a centered logo (20% width, with `logoPunchoutBackground=true` so background is cleared under the logo for crisp scanning).
- Logo source order: `gps_qr_logo_url` (option, dedicated) → `gps_email_header_image` (existing email logo). Toggle is disabled if no logo is uploadable.
- `gps_qr_save` AJAX persists UTM defaults and `has_logo` per QR.
- Generation uses `endroid/qr-code` 4.x with `ErrorCorrectionLevelHigh` (allows ~30% obscuring without breaking scannability — important for the logo overlay).

**[class-qr-dashboard.php](includes/class-qr-dashboard.php) — analytics (Phase 3)**
Admin page at `gps-dashboard > QR Analytics`. Bots excluded everywhere. Range selector: 7d/30d/90d/365d/all.

KPIs:
- Total scans (excluding bots)
- Unique scans (distinct `ip_hash`)
- Active QRs (count with ≥1 scan in range)
- Average scans per QR (across all non-deleted QRs)

Charts (Chart.js 4.4.1 from CDN, loaded only on this page):
- **Scans Over Time** — daily line chart, gap-filled with zeros so the line is continuous.
- **Device Breakdown** — donut by `device_type`.
- **Top QR Codes** — horizontal bar by scans, joined to post titles.
- **Top Countries** — horizontal bar by `country` (excludes empty/unknown).

Detail table at the bottom: every QR with title, type, short code, total scans, unique scans, last-scanned (relative time), created date.

### Future (not in v1.0.5)
- Conversion attribution (scan → purchase): would require capturing checkout IP and joining on hash + 24h window. Skipped for MVP.
- Custom logo per QR (currently all QRs share the global logo setting).
- Scheduled CSV exports of scan log.

---

## Audience by topic (v1.0.15)

One managed list of **topics** and **roles** (`Audience_Topics`, options `gps_audience_topics` / `gps_audience_roles`, seeded from the original 10 profile interests and 6 roles) feeds the registration form, Account details, the topic-page sign-up, the account dashboard's course ranking and the Audience report. Edited in **Settings › Topics and roles** (order, rename, topic page, course tags/words, show-in, FluentCRM tag, GoHighLevel tag, merge, archive).

- **Per person:** user meta `gps_topics` (topic IDs) and `gps_role` (role ID); legacy label meta `gps_interests` / `gps_profession` is still written. One-time migration (`gps_audience_migrated`) maps old labels to IDs. Marketing consent: `gps_marketing_consent` (date or ''), editable in Account details.
- **Course topics:** hand-set `_gps_audience_topics` meta, else automatic from course tags, title/tagline words and the "monthly seminars" flag.
- **Topic sign-up** (`Audience_Signup`, table `wp_gps_topic_signups`): guests get a double opt-in email (`topic_signup_confirm`, link valid 7 days); logged-in users are one click. Signed one-click unsubscribe (`admin-post.php?action=gps_unsubscribe`, RFC 8058).
- **Reports › Audience** (`Audience_Report`): people keyed by email from accounts, purchases, interest lists/waitlists, topic sign-ups and GIA chats; "Can email" = marketing consent or an active sign-up for that topic, minus suppressions/unsubscribes. Cache option `gps_audience_cache` (chunked, autoload no). Export dataset `audience`.
- **Announce** (`Audience_Announce`, course editor tab "Interested people"): email new dates to the course's interest list plus consented people on its topics; leaves out registered, past attendees, emailed in 30 days, already auto-notified for these dates, optionally non-dentists. Test send, confirm with final count, queued 40 per batch (Action Scheduler/WP-Cron). Tables `wp_gps_announcements`, `wp_gps_announcement_recipients`. Email `course_announcement`.
- **Opt-out model:** setting `gps_audience_assume_customers` (default on) lets account holders and past buyers receive announcements unless they untick the Account details box or unsubscribe (user meta `gps_marketing_optout` plus the '*' unsubscribe row; fallback option `gps_audience_unsub_fallback`). Staff roles are never assumed. Every send rechecks `Audience_Signup::can_send()`.
- **CRM:** FluentCRM tags are applied only to consented contacts (FluentCRM sends nothing today). GoHighLevel tags are stored per topic/role; `do_action('gps_audience_contact_changed', $email, $payload)` is the hook for the future GHL sync.

---

## Course reviews (v1.0.16)

Written reviews from **verified attendees only**, moderated before they show. Part 1 (this version): written reviews, moderation, course page section, schema, featured shortcode, My Account entry point and the request hook. Not in part 1: the request email (GoHighLevel will send it) and video reviews.

**Who can review:** the ticket is not cancelled, it was checked in (a row in `wp_gps_attendance`) and its order is not a test order (`Test_Orders::is_test()`). One review per ticket. The reviewer is the ticket's effective attendee (`Tickets_Admin::get_effective_attendee()`: designated attendee first, else the buyer).

**Classes**
- `Reviews` ([class-reviews.php](includes/class-reviews.php)) — data, aspects, settings, signed links, eligibility, save / moderate, requests, notifications (+ daily digest cron), aggregation, course page data + schema filters, `[gps_featured_reviews]`, My Account helper.
- `Review_Page` ([class-review-page.php](includes/class-review-page.php)) — the `/review/<token>/` route, POST handling, rate limit, template data. Template [templates/page-review.php](templates/page-review.php) (theme header/footer).
- `Reviews_Admin` ([class-reviews-admin.php](includes/class-reviews-admin.php)) — Courses › Reviews moderation screen, Settings › Course reviews, course editor "Course reviews" box, CSV export.
- Course page section: [templates/course-reviews.php](templates/course-reviews.php), included by `single-gps_event.php` between Videos and Location (nav item "Reviews"). Assets: `assets/css/gps-reviews.css`, `assets/js/gps-reviews.js`, `assets/css/admin-reviews.css`, `assets/js/admin-reviews.js`.

**Tables**
- `wp_gps_reviews` — `id, ticket_id (UNIQUE), user_id, event_id` (the ticket's course or edition), `course_id` (master course: `Editions::of($event_id) ?: $event_id`; reviews aggregate there), `order_id, overall (1–5), aspects` (JSON `{aspect_id: 1–5}`), `title, body, recommend` (NULL / 0 / 1), `display_mode` (full | short | anon), `display_name, display_meta` (frozen at submit), `attended_at` (first check-in day), `consent, status` (pending | published | hidden), `featured, reply, reply_at, submitted_at, updated_at, published_at, notified_at` (digest), `ip_hash` (HMAC, never the IP).
- `wp_gps_review_requests` — `id, ticket_id (UNIQUE), user_id, event_id, course_id, requested_at, expires_at` (UTC), `reminded_at` (reserved), `reviewed_at`.
- Created by `Activator::activate()` (dbDelta); `Activator::migrate_review_tables()` runs from `maybe_create_tables()` (version bump) and `repair_tables()`, plus a once-a-day check (`gpsc_rv_schema_checked` transient).

**Options / meta**
- `gps_review_aspects` (autoload no) — `[{id, name, required, applies: all|hands_on, status: active|archived, order}]`. Stable slug IDs like the audience topics: renaming keeps ratings, archiving (never deleting) keeps old ratings and averages. Seeded: `hands-on` (Hands-on practice, required, hands-on courses), `instructor` (required), `venue` (Venue & organization). "Hands-on course" = `_gps_format` contains "hands"/"hybrid", or is empty.
- `gps_review_settings` (autoload no) — `notify_same` (yes: use `Settings::get_notification_emails()`), `notify_emails`, `highlight_low` (≤3 stars), `digest` (daily digest instead of one email per review), `link_days` (default 60), `min_show` (published reviews before the section shows, default 3), `google_url` (Google review link; empty = no Google button/card).
- Course meta `_gps_review_aspects_off` — aspect IDs the course does not ask about (course editor box; editions use their course's).
- `gps_review_rewrite_flushed` — rewrite rules flushed for this plugin version.

**Review link** — `/review/<token>/`, token = `base64url(ticket_id . '.' . expiry) . '.' . substr(hash_hmac('sha256', payload, wp_salt('auth') . '|gps-review'), 0, 32)`. No login needed; `?rating=1..5` preselects the overall stars (for the stars in the GHL email). The page is rendered inside the theme, never cached (`DONOTCACHEPAGE`, `nocache_headers()`), noindex (`wp_robots`, `X-Robots-Tag`, Yoast canonical/robots/schema off). GET shows, POST to the same URL saves (nonce `gps_review_form_<ticket_id>`, max 8 posts per token per hour). The ticket ID always comes from the verified token. States: form (new / edit), thanks (`?thanks=1`), removed (`?removed=1`), expired, ineligible, invalid (404). Editing a published review sends it back to pending; "Remove my review" deletes it. The thanks screen shows "Copy my review text" and "Review GPS on Google" to **every** reviewer (no review gating) when `google_url` is set.

**Requests** — `Certificates::send_certificate()` fires `do_action('gps_certificate_sent', $ticket_id)` after `certificate_sent_at` is saved; `Reviews::issue_request()` records the request (if the ticket can be reviewed) and fires `do_action('gps_review_requested', $ticket_id, $url)`. WordPress sends **no** request email. A ticket already asked is not asked again unless its link expired and it has no review; Courses › Reviews › Requests › "New link" renews it (fires the hook again).

**Course page** — `Reviews::course_page_data()` (filter `gpsc_course_page_data`) adds `$d['reviews']` (count, avg, distribution 5→1, would-recommend, aspect averages, items, editions). The section and the hero pill ("★★★★★ 4.9 · N verified reviews" → `#reviews`) show once `min_show` reviews are published. Edition chips (editions, or attended year; only with 2+), sort (recent / highest / lowest) and "Show all N reviews" (first 6) are client-side; without JS everything is listed. Optional "Also on Google" card when `google_url` is set. Schema via `gpsc_course_json_ld`: `aggregateRating` (1 decimal, bestRating 5, worstRating 1) and up to 10 `Review` nodes (author = name as shown, "Verified attendee" for anonymous), only while the section shows.

**Featured** — `[gps_featured_reviews limit="3" course="0"]` (or `Reviews::render_featured($limit, $course_id)`): published reviews marked "Feature on home". Not placed on any Elementor page yet.

**My Account › My Courses** — past rows of tickets the user attended (effective attendee, checked in, not test): "★ Rate this course" (fresh signed link) or the user's stars + status pill (Published / Waiting for approval / Not published) + "Edit review".

**Admin** — Courses › **Reviews** (`admin.php?page=gps-reviews`, `manage_options`): KPIs (waiting, published, average, response rate = reviews / requests), tabs Pending / Published / Hidden / Requests, filters (course, rating incl. "3 or less"), search, rows with Approve & publish (saves a written reply too), Reply publicly, Feature on home, Contact privately (low ratings), Hide (spam / private data / abuse only), Restore; CSV export (formula-safe). Every action posts to `admin-post.php` (`gps_reviews_moderate|export|renew|aspects|settings`) with its own nonce. **Settings › Course reviews** (`section=reviews`): aspects manager, notifications, requests & display.

**Emails** (Email_Catalog, group Admin) — `review_submitted` (one per new/edited review; low ratings highlighted) and `review_digest` (cron `gpsc_reviews_digest`, daily, only when the digest setting is on). Both go to the review recipients.

**Hooks fired**
```php
do_action('gps_certificate_sent', $ticket_id);                            // Certificates::send_certificate()
do_action('gps_review_requested', $ticket_id, $url);                      // request recorded / renewed
do_action('gps_review_submitted', $review_id, $review);                   // new or edited review (status pending)
do_action('gps_review_status_changed', $review_id, $new, $old, $review);  // pending|published|hidden, 'removed' when the attendee deletes it
```
Cache: any change to a published review purges the course's pages (`Course_Stage::purge_program_pages()`, FlyingPress + `gpsc_purge_course_urls`); featured changes also purge the home page.

---

## GoHighLevel guard & integrations health (v1.0.17)

GoHighLevel (GHL) receives the site's data through **WooCommerce's native webhooks** created by the GHL WooCommerce integration (product / customer / order, created + updated; delivery URL on `leadconnectorhq.com`) and through the **LeadConnector** WP plugin (OAuth). Two problems this version addresses: QA data (a `+gps` alias customer and order) reached GHL, and LeadConnector silently lost its connection for weeks (every call returned 401 "Invalid JWT").

**`GHL_Guard`** ([class-ghl-guard.php](includes/class-ghl-guard.php)) — filter `woocommerce_webhook_should_deliver` (priority 20). Only webhooks whose delivery URL host contains a GHL host (`leadconnectorhq.com`, `msgsndr.com`; filter `gpsc_ghl_webhook_hosts`) are looked at; every other webhook is untouched, and any error returns the original decision.
- `order.*` — skipped when `Test_Orders::is_test()` or the billing email / the customer account email matches the test patterns (`Test_Orders::email_matches()`, GPS Courses › Settings › Test orders). The email is checked because WooCommerce decides delivery when the order is first saved, before the auto-flag runs. An order unmarked by hand (`_gps_test_order` = `no`) is always delivered.
- `customer.*` — skipped when the account email or `billing_email` matches the test patterns.
- `product.*` — skipped when the product (or a variation's parent) is not `publish` (draft, pending, private). Published and trashed (so `product.deleted` of a published product still reaches GHL) are delivered.
- Reusable: `GHL_Guard::should_skip($topic, $resource_id)` (topic `'order.updated'` or just `'order'`), `GHL_Guard::is_test_email($email)`, `GHL_Guard::is_ghl_url($url)`. Filter `gpsc_ghl_skip_resource ($skip, $resource, $id, $topic, $event)`; action `gpsc_ghl_delivery_skipped ($topic, $id)`.
- Count of held-back deliveries: option `gps_ghl_guard_stats` (`count`, `last_at`, `last`; autoload no), shown on the status card. Nothing is written to the PHP error log.
- WooCommerce does not resend skipped deliveries. Data already in GHL must be deleted there by hand.

**`Integrations_Health`** ([class-integrations-health.php](includes/class-integrations-health.php)) — daily cron `gpsc_integrations_health` (scheduled on `init`, cleared in `Activator::deactivate()`). Each check returns `ok | down | unknown` plus a detail:
- `leadconnector` — if the LeadConnector plugin is active, calls its route internally: `rest_do_request(GET /leadconnector_api/v1/proxy?endpoint=wp_validate_auth_state)` as the first administrator (`wp_set_current_user()`, restored in `finally`; ID cached in transient `gpsc_ih_admin_id`). `is_connection_status_active` true → ok, false → down. LeadConnector refreshes an expired OAuth access token (it lasts about a day) during that call but still answers false (it retries with the old token), so when its test call got HTTP 401 the route is asked once more. Connected but GoHighLevel did not answer (timeout, 429, 5xx) → unknown. Plugin inactive, route missing or no status in the answer → unknown (no alert). Note: the call itself makes LeadConnector fetch its funnel list and, on 401, rotate its OAuth tokens (the same thing opening WP Admin › LeadConnector does).
- `webhooks` — every WooCommerce webhook delivering to a GHL host (`WC_Data_Store::load('webhook')->search_webhooks(['limit' => -1])` + `wc_get_webhook()`) must be `active`; `paused` / `disabled` (WooCommerce disables a webhook after repeated failures) → down. Failure counts > 0 are listed in the detail. No GHL webhook at all → down.
- `ghl_api` — only when `GPSC_GHL_TOKEN` is defined (future direct sync): `GET https://services.leadconnectorhq.com/locations/{GPSC_GHL_LOCATION_ID}` (`Authorization: Bearer`, `Version: 2021-07-28`, timeout 15). 200 → ok, 429 / 5xx / network error → unknown, other → down. Not listed while the constant is undefined.
- More checks: filter `gpsc_integrations_health_checks` (`[key => ['status', 'detail', 'label', 'fix']]`).

Result stored in option `gps_integrations_health` (autoload no): `checked_at` (site time) and per check `status, detail, label, fix, since, alerted_at` (UTC).

**Alert email** `integrations_alert` (Email_Catalog, group Admin, can be switched off) to `Settings::get_notification_emails()`: sent when a check becomes `down` (from ok / unknown / first run), as a reminder when it is still down 3 days after the last alert (`REMIND_DAYS`), and once when it goes from down back to `ok`. One email per run, listing each down check with its detail, "down since" and how to fix it (LeadConnector: WP Admin › LeadConnector › reconnect; webhooks: WooCommerce › Settings › Advanced › Webhooks › set to Active, or reconnect the integration in GHL). Placeholder `{summary}`.

**Admin** — status card "GoHighLevel integrations" on Tools › **Orders Diagnostic** (`#gps-integrations`): each check, last checked, held-back count and a **Check now** button (`admin-post.php?action=gpsc_integrations_check`, nonce + `manage_options`; runs the checks, same alert rules, redirects back). While a check is down, an error notice shows on GPS Courses screens only (`Admin_Menu::current()`), with "Hide for today" (`admin-post.php?action=gpsc_integrations_dismiss`, user meta `gpsc_integrations_notice_dismissed` = date).

---

## GoHighLevel direct sync (v1.0.18)

The site sends its own events to GoHighLevel (GHL) through the API, besides the WooCommerce webhooks. Three classes: **`GHL_Client`** ([class-ghl-client.php](includes/class-ghl-client.php), API), **`GHL_Sync`** ([class-ghl-sync.php](includes/class-ghl-sync.php), listeners, queue, runner, pipeline, inbound webhook), **`GHL_Admin`** ([class-ghl-admin.php](includes/class-ghl-admin.php), Settings › GoHighLevel + course editor box). Off on install: nothing is queued or sent until "Send to GoHighLevel" is ticked and saved.

**Connection** — constants in `wp-config.php`: `GPSC_GHL_TOKEN` (location Private Integration token; never stored, never logged) and `GPSC_GHL_LOCATION_ID`. Base `https://services.leadconnectorhq.com`, headers `Authorization: Bearer`, `Version: 2021-07-28` (filter `gpsc_ghl_api_version`), JSON, timeout 12 s. Every call returns `['ok', 'code', 'body', 'error', 'retry_after']`; 0 (no answer) / 408 / 429 / 5xx are temporary.
- Contacts: `POST /contacts/upsert` (email, firstName, lastName, phone, state, source, `customFields: [{id, field_value}]`, **never `tags`**), `POST /contacts/{id}/tags` and `DELETE /contacts/{id}/tags` (`{tags: [...]}`, DELETE with a JSON body), `PUT /contacts/{id}` `{dndSettings: {Email: {status: active|inactive, message}}}`.
- Custom fields resolved by `fieldKey` from `GET /locations/{id}/customFields?model=contact` (transient `gpsc_ghl_fields`, 12 h; 10 min fallback to the IDs in `GHL_Client::FIELD_IDS` when the list cannot be read). Lists go as arrays to `MULTIPLE_OPTIONS` / `CHECKBOX` fields, as a comma list to text fields. Keys: `contact.role`, `contact.topics_of_interest`, `contact.marketing_consent`, `contact.ce_credits_total`, `contact.courses_bought`, `contact.courses_attended`, `contact.last_course`, `contact.last_course_date`, `contact.customer_since`, `contact.review_link`, `contact.last_review_rating`, `contact.wp_user_id`, `contact.speciality`, `contact.practice` (no site field feeds speciality / practice yet: filter `gpsc_ghl_profile_fields`).
- Opportunities: `GET /opportunities/pipelines?locationId=` (transient `gpsc_ghl_pipelines`, 1 h), `GET /opportunities/search?location_id=&contact_id=&pipeline_id=&limit=100`, `POST /opportunities/`, `PUT /opportunities/{id}` (pipelineId, pipelineStageId, status open|lost, name, monetaryValue, contactId, locationId).

**Queue** — table `wp_gps_ghl_log` (one row per job = the Activity list): `created_at, updated_at, email, contact_id, event, subject, args (JSON of IDs), dedupe (md5 of event+email+args), summary, status queued|sent|failed|skipped, attempts, http_code, error, next_at`. A listener only inserts a row and schedules the Action Scheduler hook `gpsc_ghl_job` `[log_id]` (group `gps-ghl`; async, WP-Cron fallback): nothing is sent during checkout, check-in or registration, and every listener runs through `GHL_Sync::safe()` (try/catch + error_log) so it never throws. An identical job already waiting is not queued twice (unless that row is stale, see below). The runner reads WordPress data when the job runs (fresh on every retry), then: upsert → remove tags → add tags (add wins over remove) → Email DND → opportunity. Retries: temporary errors after **1, 5, 30, 120 min** (or `Retry-After` if longer), **failed after 5 attempts**; other 4xx fail at once. Shared request budget 80 per 10 s (transient `gpsc_ghl_rate`): over it, the job waits 15 s without using an attempt. Hourly cron `gpsc_ghl_prune` deletes rows older than 60 days (waiting jobs stay) and schedules again waiting jobs whose `next_at` is more than 15 minutes late (their run was lost, e.g. a PHP timeout); the Activity list shows "Retry now" for those too. Empty field values (`''` / `[]`) clear the GHL field; unknown values (null) are not sent. Backfill entry for later (h-09): `GHL_Sync::enqueue_full_sync($user_id)` (event `full`: profile, course / attended tags, purchase / attendance / CE fields, no pipeline).

**Guard** — nothing is queued while the master switch is off (waiting jobs are skipped when it is turned off), nor for a category switched off. Test contacts (`GHL_Guard::is_test_email()`, or the job's order is a test order per `GHL_Guard::should_skip('order', $id)`) are logged as `skipped`. **Test mode**: only test contacts are queued and sent; everyone else is left out (not logged).

**What each event sends** (contact always found by email):

| Event (`event`) | Fired by | Category | Tags (− removed) | Fields | Pipeline |
|---|---|---|---|---|---|
| Account created (`account`) | `gps_account_registered` | Profile | `source:website`, `lifecycle:registered`, `role:<id>`, `topic:<id>`… | name, phone, state, role, topics, WP user ID; contact `source` = gpsdentaltraining.com | Registered without course yet — only when the contact has no opportunity yet (local table or GHL) |
| Topics / role changed (`profile`) | `gps_audience_contact_changed` (not for sources `registration` / `unsubscribe`) | Profile | payload `tags.ghl` added, `tags_removed.ghl` removed | profile fields | — |
| Interest list (`interest`) | `gps_interest_list_joined` | Profile | `interest:<course>` | — | — |
| Sold-out waitlist (`waitlist`) | `gps_waitlist_joined` | Profile | `waitlist:<course>` | — | — |
| Course purchased (`purchase`, the attendee) | `gps_ticket_created` | Purchases | `lifecycle:customer`, `course:<course>`, `edition:<course>-<yyyy-mm>`, `comp:seat` if the line total is $0, −`cart:abandoned` | last course, last course date (edition start), courses bought, customer since (first ticket) | Purchases; value = the seat's share of the order line total; name "<Course> <yyyy-mm>" |
| Course purchased (`purchase_buyer`, buyer ≠ attendee) | `gps_ticket_created` | Purchases | `lifecycle:customer`, `course:<course>`, −`cart:abandoned` | courses bought, customer since | — (the opportunity belongs to the student) |
| Refund / cancellation (`refund`) | `gps_ticket_cancelled` | Purchases | `refunded:<course>`, −`course:<course>` (kept while another valid ticket of the course exists) | courses bought | edition opportunity → status lost (kept open while another valid seat of the same edition exists) |
| Checked in (`checkin`) | `gps_ticket_checked_in` | Attendance | `lifecycle:attendee`, `attended:<course>` | courses attended | Attendees |
| Certificate sent (`certificate`) | `gps_certificate_sent` | Attendance | `certified:<course>` | CE credits total (`Credits::user_total()` of the attendee account) | — |
| Review requested (`review_request`) | `gps_review_requested` | Reviews | `review:requested` | review link | Review after course |
| Review received (`review`) | `gps_review_submitted` | Reviews | `review:submitted`, −`review:requested` | last review rating | — |
| Cart abandoned (`cart_abandoned`) | GIA `wcrp_cart_abandoned` — only `gdpr_consent` carts, not unsubscribed | Carts | `cart:abandoned`, `interest:<course>` per cart product | (name from the cart) | Abandoned cart, value = cart total (general opportunity) |
| Cart completed (`cart_closed`) | GIA `wcrp_cart_converted` / `wcrp_cart_recovered` (only emails sent as abandoned before) | Carts | −`cart:abandoned` | — | — |
| Monthly Seminars registration (`seminar_registered`) | `gps_seminar_registered` | Seminars | `seminar:registered`, `seminar:<program>-<year>` (e.g. `seminar:monthly-seminars-2026`), −`seminar:waitlist`, −`cart:abandoned` | — | — |
| Seminar session (`seminar_session`) | `gps_seminar_session_attended` | Seminars | `lifecycle:attendee`, `attended:monthly-seminars` (no "sessions attended" field exists) | — | — |
| Seminar waitlist (`seminar_waitlist`) | `gps_seminar_waitlisted` | Seminars | `seminar:waitlist` | — | — |
| Opt-out (`consent`, out) | `gps_audience_contact_changed` with `consent_withdrawn`, `gps_audience_unsubscribed` (one job) | Consent | `consent:opted-out` | marketing consent `opted-out` | Email DND **on** |
| Consent given (`consent`, in) | `gps_audience_contact_changed` with `consent_given` (new payload key) | Consent | −`consent:opted-out` | marketing consent `yes` | Email DND **off** |

A consent job sends only what is still true on the site when it runs (`Audience_Signup::is_unsubscribed()`, or an account without consent that opted out), so out-of-order retries never undo a newer choice. Email DND is turned off only by a fresh, explicit consent recorded on the site (registration box, Account details switched on, confirmed topic sign-up: `consent_given` = consent going from off to on). A DND set in GHL is never turned off by other site events. On a site unsubscribe the topic tags stay in GHL (interest history; DND blocks the emails).

**Course tags** — post meta `_gps_ghl_slug` on the master course ("GoHighLevel course tag" box in the course editor, side; editions inherit and do not show the box). Saved empty → derived from the title and stored, so a later title edit does not change it. One-time prefill on `admin_init` (option `gps_ghl_slugs_v1`) for every master course (`GHL_Sync::default_slug()`): Immediate Implant Placement → `immediate-implant`, PRF → `prf`, Mastering Pink Ceramics → `pink-ceramics`, All-Ceramic Full Mouth Reconstruction → `full-mouth-ceramic`, Minimally Invasive Restorative Dentistry → `minimally-invasive`, Transform Your Practice with Digital Technology → `digital-technology`, Monthly Seminars → `monthly-seminars`, others → `sanitize_title(title)` (50 chars), or `course-<ID>` when the course has no title (e.g. deleted). Seminars use `monthly-seminars` (filter `gpsc_ghl_seminar_slug`, or `_gps_ghl_slug` on the `gps_seminar` post).

**Pipeline** — the settings pick the pipeline and one stage per step (defaults: "Qualified Leads" `sdpllCF3HXpNEJ19i0jF`; Registered without course yet, Abandoned cart, Purchases, Attendees, Review after course). Table `wp_gps_ghl_opportunities` (`email, contact_id, scope, opportunity_id, stage, stage_rank, status, updated_at`, unique `email + scope`): **one opportunity per contact and course edition** (`scope` = the ticket's event ID), **forward only** (rank registered 1 < abandoned 2 < purchased 3 < attended 4 < review 5; a lower step leaves it where it is). A refund marks it **lost**; buying the same edition again reopens it at Purchases. Account-created and abandoned-cart opportunities have no edition: they are the contact's **general** opportunity (`scope` 0, name "<Name> (website)"); the first purchase **takes it over** (re-keyed to the edition, renamed "<Course> <yyyy-mm>", moved to Purchases with the value) instead of opening a second one. Before creating, the contact's existing GHL opportunities in the pipeline are adopted: same name for an edition, any untracked open one for the general (a stage the site does not map counts as rank 0). A step set to "Do not move" sends no pipeline change. Each contact + edition is handled under a MySQL named lock (two seats of one order cannot create two opportunities; busy → retried). A tracked opportunity deleted or merged in GHL (400 / 404 on update) is forgotten and adopted / created again once; a lost-marking for one simply drops the record.

**Inbound opt-outs** — `POST /wp-json/gps-courses/v1/ghl/webhook?key=<secret>` (or header `X-GPS-Key`). The secret (40 chars) is created on the first save of the settings and can be replaced ("Create a new address"). Body (JSON or form): `email` (also `contact.email`, `customData.email`, `contact_email`) and `dnd` true (also `unsubscribed`, `dndSettings.Email.status = active`, `customData.dnd`). Opt-outs only: `Audience_Signup::unsubscribe($email)` with `GHL_Sync::$inbound = true`, so nothing is echoed back to GHL; logged as `inbound_optout`. Honoured whatever the switches say. Key checked with `hash_equals`; 60 calls a minute per IP (429); answers only `{ok: true|false}` (401 on a bad key). GHL setup: workflow trigger "Contact DND" (Email on) / "Contact Unsubscribed" → action Webhook (POST) to the address with custom data `email = {{contact.email}}`, `dnd = true`.

**Settings › GoHighLevel** (`admin.php?page=gps-settings&section=ghl`; option `gps_ghl_settings`: `enabled`, `test_mode`, `cats[profile|purchases|attendance|reviews|carts|seminars|consent]`, `pipeline_id`, `stages[registered|abandoned|purchased|attended|review]`, `secret`, `nightly_normalize`, `nightly_dnd` (v1.0.21); admin-post `gps_ghl_save`, `gps_ghl_retry`, `gps_ghl_retry_failed`, `gps_ghl_nightly_run` (v1.0.21)): header switches, Connections (from `Integrations_Health::last()` + Check now, which returns here via `gps_back=ghl`), What GPS sends, Pipeline (live pipelines; JS refills the stages when the pipeline changes), Opt-outs made in GoHighLevel (address + Copy + setup steps), Activity (last 50, status filter, counts waiting / sent today / failed, "Retry now" per row, "Retry all failed"). Assets `assets/css/admin-ghl.css`, `assets/js/admin-ghl.js`.

**Integrations health** — while sending is on, `GHL_Sync::health_check()` adds `ghl_sync` through `gpsc_integrations_health_checks`: down when a job failed in the last 24 hours, so the `integrations_alert` email and the GPS-screens notice cover the sync too.

**New hooks fired** (each guarded with try/catch so a listener never breaks the flow): `gps_ticket_checked_in ($ticket_id, $user_id, $event_id)` in `Attendance::check_in_ticket_locked()`; `gps_seminar_session_attended ($attendance_id, $registration_id, $session_id, $user_id, $seminar_id)` in `Seminar_Attendance::check_in_registration()`; `gps_seminar_waitlisted ($waitlist_id, $seminar_id, $email, $user_id)` in `Seminar_Waitlist::add_to_waitlist()`; `gps_waitlist_joined ($waitlist_id, $event_id, $email, $ticket_type_id, $user_id)` in `Waitlist::add_to_waitlist()`; `gps_interest_list_joined ($id, $event_id, $email, $user_id)` in `Interest_List::add()` (new and re-joined). `gps_seminar_registered` already existed. Individual session-ticket check-ins (`Session_Tickets`) fire nothing yet.

**Test live safely** — turn on "Send to GoHighLevel" together with **Test mode**; use a `+gps` alias that matches Settings › Test orders (e.g. `juliocastrop+gps1@gmail.com`): register, buy (a $0 or test order), check in, send the certificate; watch Activity and the contact in GHL. Then turn Test mode off.

---

## LeadConnector keep-alive (v1.0.19)

The third-party **LeadConnector** plugin (GoHighLevel, 4.0.6) loses its OAuth connection about a day after every reconnect. Verified in its source (`admin/class-leadconnector-admin.php`): GHL access tokens last ~24 h and refresh tokens are **single-use**; the plugin refreshes from its own cron `leadconnector_twicedaily_refresh_req_v2` (scheduled on `init` when a refresh token exists) and on a 401 inside `leadconnector_oauth_wp_remote_get()`, where it then retries with the stale token; `leadconnector_oauth_regenerate_token()` tests `isset($token_response->response->error)`, which never matches the error object `leadconnector_perform_oauth_request()` returns, so a failed refresh is reported as success; and new tokens are saved only when the answer has `userType` = `Location` — otherwise the old refresh token is already spent and nothing is saved → dead until someone signs in again. Their files are never modified.

**`LC_Keepalive`** ([class-lc-keepalive.php](includes/class-lc-keepalive.php)) refreshes the tokens itself so LeadConnector never reaches its own refresh:
- **When** — WP-Cron `gpsc_lc_keepalive` (`twicedaily`, scheduled on `init`, cleared in `Activator::deactivate()`); also right before `Integrations_Health`'s leadconnector check. It refreshes only when our last successful refresh is older than **10 h** (or unknown); **Refresh LeadConnector now** forces it. After a temporary failure (no answer, 408, 429, 5xx) one retry `gpsc_lc_keepalive_retry` runs an hour later.
- **Only if** — LeadConnector is loaded (`LEAD_CONNECTOR_OPTION_NAME`, `LEAD_CONNECTOR_SERVICES_BASE_URL`, `LEAD_CONNECTOR_VERSION`), its option `lead_connector_plugin_options` has `oauth_refresh_token` and `location_id`, `LeadConnector_Data_Encryption` is ready (required by path from the active plugin folder only if the class is missing), and the setting is on.
- **Request** — exactly LeadConnector's own: `POST {LEAD_CONNECTOR_SERVICES_BASE_URL}wordpress/lc-plugin/oauth/location/:locationId/refresh?locationId=<id>&lcVersion=<LEAD_CONNECTOR_VERSION>` (the literal `:locationId` is in their code), form body `refresh_token`, header `X-LC-Version`, timeout 60.
- **Concurrency** — MySQL named lock `GET_LOCK('gpsc_lc_refresh', 0)` around read → refresh → save (busy → skipped). The option is read straight from the database (not the object cache) before the call and again right before saving; if the stored (encrypted) refresh token or location changed meanwhile (LeadConnector refreshed or was reconnected), nothing is saved (`conflict`).
- **Saving** — only on HTTP 200/201 with both `access_token` and `refresh_token`; not when `userType` is present and is not `Location`, nor when `locationId` is returned and differs from the stored one. Only `oauth_access_token` and `oauth_refresh_token` are replaced, encrypted with LeadConnector's own class; the option is never deleted or reset. The write bypasses LeadConnector's `register_setting()` sanitizer (`sanitize_option_lead_connector_plugin_options`, hooked on `admin_init`), which in admin requests would re-encrypt the already-encrypted SMTP password and drop keys it does not list; the filter is restored right after. The saved value is read back to confirm.
- **Secrets** — tokens are never logged, shown or stored anywhere but LeadConnector's encrypted option; error messages are cut to 200 characters with token-like strings masked.

**Diagnostics** — option `gps_lc_keepalive` (autoload no): `last_attempt`, `last_success` (timestamps), `last_result` (`refreshed | failed | not_saved | conflict`), `last_http_code`, `last_error` (from GHL's `error` / `error_description` / `message`), `last_user_type`, `last_body_keys` (key names only), `last_temporary`, `consecutive_failures`, `refreshed_count`. A line under the LeadConnector row of the Connections card (Settings › GoHighLevel) and of the "GoHighLevel integrations" card (Orders Diagnostic): "Kept alive: last refresh 2 hours ago." / "Keep-alive failed: <reason> — reconnect LeadConnector." / "… (temporary; retrying in an hour)." / off / waiting.

**Settings** — option `gps_lc_keepalive_settings` (autoload no): `enabled` (`yes` default; "Keep LeadConnector connected") and `alerts` (`email` default | `notice`: "LeadConnector alerts: Notice only" keeps the leadconnector check out of the `integrations_alert` email — its state, the card and the GPS-screens notice stay). Controls under the Connections card; admin-post `gpsc_lc_keepalive_save` and `gpsc_lc_keepalive_refresh` (nonce + `manage_options`, back to Settings › GoHighLevel with `gps_lc_msg`).

**Test live** — WP Admin › LeadConnector: reconnect; Settings › GoHighLevel: **Refresh LeadConnector now** → "LeadConnector tokens refreshed." and "Kept alive: last refresh 1 min ago"; then **Check now** stays Connected; watch the card for two days (a refresh every ~12 h, and LeadConnector stays connected past 24 h).

---

## 404 page & not-found log (v1.0.20)

**Page** — `Not_Found_Page` ([class-not-found-page.php](includes/class-not-found-page.php)) serves [templates/page-404.php](templates/page-404.php) through `template_include` (priority 99, after Elementor Pro's theme builder) whenever `is_404()` on the front end, inside the theme (`get_header()` / `get_footer()`: the Elementor Pro header and footer). Styles: `gps-catalog.css` (hero with the transparent-header offset, tokens, course cards) + [gps-404.css](assets/css/gps-404.css); body class `gps-404-page`. The status stays the real 404 sent by WordPress (`handle_404`), so Yoast keeps its noindex; no cache rules are added (FlyingPress does not cache 404 responses).
- **Content** — navy hero (eyebrow "Error 404 · Page not found", H1, lead, search form, buttons All courses / Home / Contact us); **Upcoming courses** = the next 3 courses of `gpsc_catalog()` with status `open | soon | sold_out`, not yet started (soonest first), drawn with `Course_Catalog::render_card()` (the /courses/ card; image from the featured image, excerpt left out) — the section is hidden when there are none; **Explore by topic** = `Topic_Pages::published()` (the study-club topic is already left out while `Seminars::is_public()` is false) plus an "All topics" chip for the hub; "Still lost?" line with GIA (only while GIA is active, `WCRP_VERSION`) and `Course_Page::contact_email()` (Settings › Business details). Filter `gpsc_404_page_data`.
- **Search** — the form submits `s` to the site search (`home_url('/')`). `/courses/` has no search parameter, and `?s=…&post_type=gps_event` makes WordPress treat the request as the gps_event archive, so `Course_Catalog` renders the full catalog and ignores the words. The plain site search (Hello Elementor search results) finds courses, topic pages and products.
- **Switch** — option `gps_404_template` (`gps` default | `theme`), Settings › Website pages › "404 page" (group `gps_site_pages_settings`); administrators preview any missing address with `?gps_404_template=1` / `=0` (the preview link uses `/gps-page-not-found-preview/`). Filter `gpsc_404_page_template`.

**Log** — `Not_Found_Log` ([class-not-found-log.php](includes/class-not-found-log.php)) records on `template_redirect` (priority 99, after `redirect_canonical` and redirect plugins) every front-end 404 into **`wp_gps_404_log`**: `hash` CHAR(32) UNIQUE = md5(path, referrer, bot flag), `path` (REQUEST_URI path + query, 300 bytes, UTF-8 safe), `referrer` (host + path), `is_bot`, `hits`, `first_seen`, `last_seen` (site time). One prepared `INSERT … ON DUPLICATE KEY UPDATE hits = hits + 1, last_seen = …`, with DB errors suppressed (a missing table never breaks the page). Not recorded: admin, AJAX, cron, REST, XML-RPC, WP-CLI, non GET/HEAD requests, the Settings preview, and static files (`.js .mjs .css .map .png .jpg .jpeg .gif .svg .webp .avif .ico .bmp .woff .woff2 .ttf .otf .eot`; `.xml` is recorded); filter `gpsc_404_log_skip`. Bots = empty user agent or crawler / monitor / script / scanner signatures (`Not_Found_Log::BOT_RE`). Daily cron **`gpsc_404_prune`** deletes rows not seen for 90 days, then keeps the 2,000 most recently seen. Table created by `Activator::activate()` and `migrate_404_table()` on update.

**Admin** — Tools › **Not found (404)** (`admin.php?page=gps-404-log`, `manage_options`, `#gps-settings.gps-tools` look): totals, filter People / Bots / All, addresses grouped by path and sorted by hits (top 200) with hits, last seen, top referrer (the referrer with most hits), **Copy address** and **Create redirect** (opens Yoast Premium › Redirects, `admin.php?page=wpseo_redirects`, when Yoast Premium is active — Yoast has no documented prefill parameter, so the address is copied and pasted as the Old URL). **Clear** = admin-post `gps_404_clear` (nonce + `manage_options`).

**Test live** — open any missing address (e.g. `/this-does-not-exist/`): the GPS 404 page shows inside the site header/footer; DevTools › Network shows status 404 and the page source has Yoast's `noindex`; search for "implant" lands on the site search results. Then Tools › Not found (404) lists the address under People. Settings › Website pages › 404 page = Theme brings back the theme's 404.

---

## Meta descriptions & GoHighLevel nightly maintenance (v1.0.21)

### Meta descriptions (Yoast SEO)

`Meta_Descriptions` ([class-meta-descriptions.php](includes/class-meta-descriptions.php)) hooks `wpseo_metadesc` and `wpseo_opengraph_desc` at priority **99**, after Yoast and the plugin's own page filters (`Course_Page`, `Seminar_Page`, `Topic_Pages` at 20; `Shop_Cart` at 10). It only filters what Yoast prints, so nothing is output twice.

- **A description is already set** (Yoast field, Yoast template, or a GPS filter) → kept. When it is longer than **160** characters (filter **`gpsc_metadesc_max`**) it is cut at a word boundary to ≤ 158 characters + "…", with dangling punctuation removed. This covers manual Yoast values (the Monthly Seminars product's 165-character description becomes 157) and plugin-built ones (e.g. `Course_Page`'s 30-word tagline).
- **No description** → one is built (≤ **155** characters, word boundary, "…"):
  - **Faculty profiles** (`is_singular('gps_speaker')`, `/team/<slug>/`): `full` name + credential — tagline (else headline, else `_gps_company`) + the first sentence of the bio ("Dr." / "A." / "D.D.S." do not end a sentence). Data from `About_Page::speaker()`.
  - **Terms & Privacy** (`Legal_Page::page_id()`, either template): a fixed summary of GPS Dental Training LLC's terms and privacy policy (no phone number); filter **`gpsc_legal_metadesc`**.
  - **Course catalog** (`/courses/`, `is_post_type_archive('gps_event')`): a fixed summary.
  - **Any other singular page / post / product**: the manual excerpt (≥ 50 chars), else the first paragraph of ≥ 50 characters of its text — Elementor pages: `text-editor`, `icon-box`, `image-box`, `testimonial` widget text from `_elementor_data`; others: `post_content`. Shortcodes, block comments, headings, scripts, forms and tables are removed; shorter paragraphs are skipped; no paragraph → nothing.
  - Filter **`gpsc_metadesc_fallback`** (`$text`, `$context` = `speaker | legal | catalog | content`) changes it or disables it (return `''`).
- **og:description** is only filled with the built text when Yoast has none; a set one (including Yoast's own auto-generated one) is never changed or capped.

Live check before 1.0.21 (28 Oct 2026): no `<meta name="description">` on `/referrals/`, `/privacy-policy-terms-and-conditions/`, `/team/carlos-castro/`, `/team/alessandro-cucchiaro/`, `/team/david-li/` and `/courses/`; `/product/gps-monthly-seminars/` had 165 characters.

**Test live** — after deploy and a FlyingPress purge, view source of the pages above: each has one `<meta name="description">` (≤ 160 characters; the seminar product ends with "…"); `/about-us/` and `/contact/` keep their own.

### GoHighLevel nightly maintenance

`GHL_Nightly` ([class-ghl-nightly.php](includes/class-ghl-nightly.php)) — daily WP-Cron **`gpsc_ghl_nightly`** (03:30 site time, scheduled on `init` only when missing, cleared on deactivation). It does nothing while "Send to GoHighLevel" is off. Lock transient `gpsc_ghl_nightly_lock` (15 min) stops two runs at once. Every API call takes from the sync's shared request budget (`GHL_Sync::rate_take()`, 80 per 10 s); a **429** waits for Retry-After (2–10 s) and is tried again twice; a run stops after **150 s** (filter `gpsc_ghl_nightly_time_budget`) and continues the next night.

**a) Tag cleanup** (switch `nightly_normalize`, default on) — legacy tags that old GHL workflows still add are replaced: the new tag is added (`POST /contacts/{id}/tags`), then the old one removed (`DELETE /contacts/{id}/tags`, JSON body `{tags}`); a failed add keeps the old tag. Map `GHL_Nightly::TAG_MAP`, filter **`gpsc_ghl_tag_map`**:

| Legacy tag | Current tag |
|---|---|
| `fb lead form paid` | `source:facebook-lead-form` |
| `monthly seminars` | `interest:monthly-seminars` |
| `prf-email-interested`, `prf intereted email 2` | `interest:prf` |
| `interacted_wit_ai_assistant` | `engagement:gia-chat` |
| `immediate implants`, `immediate implant 2026` | `interest:immediate-implant` |
| `ig_requested_info` | `source:instagram-dm` |
| `pre-attendee-aaid2024` | `event:aaid-2024-registered` |
| `aaid 2024` | `event:aaid-2024` |
| `aaid2024-qr-scanned`, `aaid2024-flyer-full-arch-qr-scanned`, `aaid2024-flyer-monthly-seminars-qr-scanned` | `event:aaid-2024-qr` |
| `hinman 2025 leads on site` | `event:hinman-2025` |
| `augusta_feb_25_atendee` | `event:augusta-2025-02` |

Contacts are found with `POST /contacts/search` `{locationId, pageLimit: 100, page, filters: [{field: "tags", operator: "contains", value: <old>}]}` — verified read-only on 28 Oct 2026: `contains` on `tags` matches the **exact** tag (case-sensitive; `aaid-2024` does not match `event:aaid-2024`); the tag is still checked again on the contact's own list. All matching contacts are read first (stable pages), at most **300** per run (filter `gpsc_ghl_normalize_batch`). The GHL WooCommerce-integration tags (`customer`, `new_user`, `abandoned_cart`, `subscriber`, `administrator`) are never added or removed — map entries that touch them are dropped. Test mode / test contacts follow the job rule (`GHL_Guard::is_test_email()`). One Activity row per run that changed something or failed: event **`normalize`** ("Tag cleanup · Nightly tag cleanup"), summary "N contacts +new… −old… (· more next run)".

**b) DND check** (switch `nightly_dnd`, default on) — opt-outs made in GoHighLevel come to the site without a GHL workflow. Two searches, both with `{field: "dateUpdated", operator: "range", value: {gte, lte}}` (ISO 8601 UTC): `{field: "dndSettings.Email.status", operator: "eq", value: "active"}` (Email DND) and `{field: "dnd", operator: "eq", value: true}` (DND on every channel) — both verified read-only (7 and 2 contacts on 28 Oct 2026; the range filter narrows them correctly). Each contact is checked again client-side (`GHL_Nightly::is_opted_out()`; a contact lacking `dndSettings` in the answer is read with `GET /contacts/{id}`). Every email not already unsubscribed is recorded with **`GHL_Sync::record_inbound_optout()`** — the same code as the inbound webhook (`GHL_Sync::$inbound = true` + `Audience_Signup::unsubscribe()`, so nothing is queued back; an `inbound_optout` Activity row "Unsubscribed in GoHighLevel (nightly check)"). Opt-outs are always honoured (test emails and Test mode too). Watermark: option `gps_ghl_nightly['watermark']` = start of the last successful check; the next one looks back from it minus **2 h**; the first looks back **26 h**. A failed search keeps the watermark and logs a failed `inbound_optout` row "Nightly DND check".

**State** — option `gps_ghl_nightly` (not autoloaded): `last_run`, `last_ts`, `manual`, `normalized`, `optouts` (null = job off), `checked`, `more`, `errors[]`, `watermark`. `GHL_Nightly::status_text()` → "Nightly: last run …, normalized N, opt-outs N." is shown on the **Nightly maintenance** card (Settings › GoHighLevel, inside the settings form: two switches + **Run now** = admin-post `gps_ghl_nightly_run`, nonce + `manage_options`) and appended to the `ghl_sync` Integrations-health detail. Report rows (`normalize`, `inbound_optout`) are not jobs: `GHL_Sync::is_job_event()` keeps them out of Retry now / Retry all failed (a failed one still counts in the failed total and the health check for 24 h).

**Test live** — Settings › GoHighLevel (sending on): the Nightly maintenance card shows both switches ticked; **Run now** → notice "Nightly maintenance ran…", the card shows "Nightly: last run …, normalized N, opt-outs N."; Activity lists a "Tag cleanup" row if legacy tags existed and one "From GoHighLevel · Unsubscribed in GoHighLevel (nightly check)" row per new opt-out. To check end to end: add `monthly seminars` to a test contact in GHL → Run now (Test mode on, or with a non-test contact) → it now has `interest:monthly-seminars` only. Tools › Cron (WP Crontrol) lists `gpsc_ghl_nightly` daily.

---

## Settings & Options

Registered in [class-settings.php](includes/class-settings.php).

### General Settings (`gps_general_settings`)
- `gps_google_maps_api_key`
- `gps_ticket_prefix`
- `gps_company_name`, `gps_company_email`, `gps_company_phone`, `gps_company_address`
- **`gps_notification_emails`** ⭐ **NEW v1.0.4** — Newline-separated list, replaces hardcoded `Woo::ADMIN_NOTIFICATION_EMAILS`. Sanitized via `Settings::sanitize_notification_emails()`. Read via `Settings::get_notification_emails()` (falls back to admin email).

### Email Settings (`gps_email_settings`)
`gps_email_from_name`, `gps_email_from_address`, `gps_email_header_image`, `gps_email_footer_text`, `gps_email_primary_color`, plus header/body bg/text colors and CTA button colors.

### Ticket Settings
`gps_ticket_logo`, `gps_ticket_header_text`, `gps_ticket_footer_text`, `gps_qr_code_size`, `gps_ticket_include_qr`.

### CE Credits Settings
`gps_credits_enabled`, `gps_credits_require_attendance`, `gps_credits_certificate_template`.

### WooCommerce Settings
`gps_woo_enable_sync`, `gps_woo_product_category`, `gps_stripe_publishable_key`, `gps_stripe_secret_key`.

---

## REST API

Namespace: **`gps-courses/v1`** (registered in [class-api.php](includes/class-api.php)).

### Public
| Method | Path | Description |
|--------|------|-------------|
| GET | `/events` | Paginated list |
| GET | `/events/{id}` | Single event |
| GET | `/events/calendar` | Date-range query for calendar |
| GET | `/availability/event/{event_id}` | AI Assistant capacity check |
| GET | `/availability/ticket/{ticket_id}` | Ticket-level availability |
| POST | `/waitlist/add` | Frontend signup |
| GET | `/waitlist/check?email=&event_id=` | Status check |

### Authenticated
| Method | Path |
|--------|------|
| GET | `/tickets`, `/tickets/{id}` |
| POST | `/tickets/verify` |
| GET | `/credits/user/{user_id}`, `/credits/ledger` |
| GET | `/attendance/event/{event_id}` |

---

## AJAX Endpoints

Frontend (`wp_ajax_nopriv_` + `wp_ajax_`):
`gps_add_tickets_to_cart`, `gps_get_calendar_events`, `gps_validate_certificate`.

Admin (`wp_ajax_` only): see [Explore agent snapshot] — 50+ actions including `gps_scan_ticket`, `gps_manual_checkin`, `gps_search_attendees`, `gps_bulk_checkin`, `gps_generate_certificate`, `gps_send_certificate`, `gps_export_attendees`, `gps_send_email_blast`, `gps_save_email_template`, **`gps_checkin_session_ticket`** (v1.0.4), **`gps_get_session_individual_tickets`** (v1.0.4), and seminar variants.

---

## WordPress Hooks

### Plugin-fired Actions (extensibility)
```php
do_action('gps_ticket_created',     $ticket_id,     $order_id);
do_action('gps_enrollment_created', $enrollment_id, $user_id);
do_action('gps_attendance_recorded',$attendance_id, $user_id);
do_action('gps_credits_awarded',    $credit_id,     $user_id);
// Course reviews (v1.0.16) — see "Course reviews"
do_action('gps_certificate_sent',      $ticket_id);
do_action('gps_review_requested',      $ticket_id, $url);
do_action('gps_review_submitted',      $review_id, $review);
do_action('gps_review_status_changed', $review_id, $new_status, $old_status, $review);
// GoHighLevel direct sync (v1.0.18) — see "GoHighLevel direct sync"
do_action('gps_ticket_checked_in',        $ticket_id, $user_id, $event_id);
do_action('gps_seminar_session_attended', $attendance_id, $registration_id, $session_id, $user_id, $seminar_id);
do_action('gps_seminar_waitlisted',       $waitlist_id, $seminar_id, $email, $user_id);
do_action('gps_waitlist_joined',          $waitlist_id, $event_id, $email, $ticket_type_id, $user_id);
do_action('gps_interest_list_joined',     $id, $event_id, $email, $user_id);
```

### Listened (key WC hooks in `class-woocommerce.php`)
- `woocommerce_order_status_completed` → ticket/enrollment/session-ticket creation
- `woocommerce_payment_complete` → auto-complete GPS-product orders
- `woocommerce_order_status_changed` → admin notifications
- `woocommerce_order_status_cancelled` / `_refunded` → waitlist trigger
- `user_register`, `wp_login` → guest order linking
- `woocommerce_account_menu_items` (filter) → custom My Account tabs

---

## Cron Jobs

| Hook | Frequency | Source | Purpose |
|------|-----------|--------|---------|
| `gps_process_expired_ticket_waitlist` | Hourly | `class-waitlist.php` | Expire 48h notifications, advance queue |
| `gps_process_expired_waitlist` | Hourly | `class-seminar-waitlist.php` | Same for seminar program waitlist |
| `gps_seminar_daily_cron` | Daily 8 AM | `class-seminar-notifications.php` | Reminder emails |
| `gps_qr_geo_lookup` | One-shot per IP | `class-qr-tracker.php` | Async ip-api.com lookup, transient-cached |
| `gpsc_reviews_digest` | Daily | `class-reviews.php` | Course reviews digest (only when the digest setting is on) |
| `gpsc_integrations_health` | Daily | `class-integrations-health.php` | GoHighLevel connections check; `integrations_alert` email on down / reminder / recovered |
| `gpsc_404_prune` | Daily | `class-not-found-log.php` | 404 log: drops rows not seen for 90 days, keeps the 2,000 most recent |
| `gpsc_lc_keepalive` | Twice daily | `class-lc-keepalive.php` | Refreshes LeadConnector's OAuth tokens when our last refresh is older than 10 h |
| `gpsc_lc_keepalive_retry` | One-shot, +1 h | `class-lc-keepalive.php` | Retry after a temporary refresh failure (no answer, 408, 429, 5xx) |
| `gpsc_ghl_nightly` | Daily 03:30 site time | `class-ghl-nightly.php` | v1.0.21 — GoHighLevel nightly maintenance while sending is on: legacy tag cleanup (≤ 300 contacts) and Email DND → site opt-outs since the watermark. Cleared on deactivation |
| `gpsc_ghl_prune` | Hourly | `class-ghl-sync.php` | Deletes GoHighLevel sync activity older than 60 days; re-schedules waiting jobs whose run was lost |
| `gpsc_ghl_job` | Action Scheduler (group `gps-ghl`) | `class-ghl-sync.php` | Runs one GoHighLevel sync job (async; retries scheduled with backoff). Unscheduled on deactivation; the rows stay queued and `gpsc_ghl_prune` schedules them again after reactivation |

---

## Admin Menu Structure

Parent slug: **`gps-dashboard`** (capability: `manage_options`).

**Submenu pages:**
- Categories / Tags (taxonomies)
- Attendance Scanner / Attendance Report
- Certificates / Certificate Settings
- Email Settings / Email Template Manager
- Reports & Analytics
- Settings
- Monthly Seminars / Seminar Registrants / Session Attendance / Seminar Waitlist / Seminar Reports
- Email Notifications
- Purchased Tickets
- **QR Analytics** (v1.0.5)
- **Course reviews** (v1.0.16, `gps-reviews`, Courses hub › Reviews)
- **Not found (404)** (v1.0.20, `gps-404-log`, Tools hub)
- Debug Tools

---

## Elementor Widgets

19 widgets registered in [class-elementor.php](includes/class-elementor.php):

`event-grid`, `event-list`, `event-slider`, `event-calendar`, `single-event`, `speaker-grid`, `ticket-selector`, `schedule-display`, `google-maps`, `countdown-timer`, `ce-credits-display`, `course-objectives`, `course-description`, `event-dates-display`, `share-course`, `add-to-calendar`, `seminar-registration`, `seminar-progress`, `seminar-schedule`.

---

## Business Logic Details

### Ticket Sold-Out
```php
// 1. Manual override wins
if (get_post_meta($ticket_id, '_gps_manual_sold_out', true)) return true;
// 2. Otherwise stock-based (skipped if unlimited)
$s = self::get_ticket_stock($ticket_id);
return !$s['unlimited'] && $s['available'] === 0;
```

### Waitlist Notification Flow
1. Order cancelled/refunded fires WC hook.
2. If ticket no longer sold out → `notify_next_on_waitlist()`.
3. Update entry: `status='notified'`, `notified_at=NOW()`, `expires_at=+48h`.
4. Email "Spot Available" with urgency CTA.
5. Hourly cron expires lapsed entries and rotates.

### Seminar Certificate Generation
Bi-annual triggers (June 30, December 31):
1. Query users with `sessions_completed >= threshold`.
2. Generate PDF, store in `wp_gps_certificates`, email with attachment, set `certificate_sent_at`.

### Guest Order Linking
On `user_register` or `wp_login`:
1. Match `attendee_email` in `wp_gps_tickets`/`wp_gps_enrollments` where `user_id = 0`.
2. Bulk-update `user_id` to the new user.
3. Surface in their My Account tabs.

### Individual Session Purchase Flow (v1.0.4)
1. Admin enables `Sell Individually` on a session, sets price, links a WC product.
2. Customer buys the WC product → order completes.
3. `Woo::on_order_completed` detects via `Session_Tickets::is_session_product($product_id)`.
4. `Session_Tickets::process_session_order` creates a `wp_gps_session_tickets` row, generates QR.
5. `individual_sold_count` is incremented on the session.
6. Email with QR sent to attendee.
7. At the session, QR scanner detects `type === 'session_ticket'` and check-in path goes via `Session_Tickets::check_in_by_code`. CE credits awarded.

---

## Known Issues & Solutions

| Issue | Solution |
|-------|----------|
| Guest orders not visible in My Account | Orders Diagnostic tool links by email |
| Special chars in schedule topics encoded as `“` | `JSON_UNESCAPED_UNICODE` in `wp_json_encode` |
| Orders stuck on `processing` after Stripe payment | `woocommerce_payment_complete` auto-completes GPS-product orders |
| Calendar missing seminars | API queries `wp_gps_seminar_sessions` |
| Email Templates menu under wrong parent | Changed parent slug to `gps-dashboard` (commit `8ca63e3`) |

---

## Changelog

### 1.0.21 (current)
- **Meta description fallbacks** — `Meta_Descriptions` (`wpseo_metadesc` / `wpseo_opengraph_desc`, priority 99) fills in pages with no description: faculty profiles (name, credential — tagline. first bio sentence), Terms & Privacy (fixed summary), /courses/ (fixed summary), any other singular page (manual excerpt or first 50+ character paragraph, Elementor text widgets included), all ≤ 155 characters; descriptions longer than 160 (filter `gpsc_metadesc_max`) are cut at a word boundary to ≤ 158 + "…" (the Monthly Seminars product). Set descriptions and set og:descriptions are never replaced. Filters `gpsc_metadesc_fallback`, `gpsc_legal_metadesc`. See [Meta descriptions](#meta-descriptions--gohighlevel-nightly-maintenance-v1021).
- **GoHighLevel nightly maintenance** — `GHL_Nightly`, daily cron `gpsc_ghl_nightly` (sending on only): legacy tag cleanup (15 old → current tags, ≤ 300 contacts a night, integration tags never touched; filters `gpsc_ghl_tag_map`, `gpsc_ghl_normalize_batch`) and DND check (Email DND or all-DND contacts updated since the watermark − 2 h → site opt-out through the new shared `GHL_Sync::record_inbound_optout()`, no echo back). Switches `nightly_normalize` / `nightly_dnd` (default on) and **Run now** on a new Settings › GoHighLevel card; Activity rows `normalize` / `inbound_optout`; option `gps_ghl_nightly`; "Nightly: last run…" in the `ghl_sync` health detail. `GHL_Sync::rate_take()` is now public; `GHL_Sync::is_job_event()` keeps report rows out of Retry.

### 1.0.20
- **Branded 404 page** — `Not_Found_Page` serves `templates/page-404.php` for every front-end 404 inside the theme header/footer (real 404 status and Yoast noindex kept): search (site search), All courses / Home / Contact us, the next 3 upcoming courses from `gpsc_catalog()` as catalog cards (hidden when none), topic chips from `Topic_Pages::published()` (study club hidden while the seminars are hidden), GIA mention and the public contact email. Switch Settings › Website pages › 404 page (`gps_404_template`, GPS design by default), preview `?gps_404_template=1`.
- **Not found (404) log** — new table `wp_gps_404_log` (upsert per path + referrer + bot/human), daily cron `gpsc_404_prune` (90 days / 2,000 rows), Tools › Not found (404) with People / Bots filter, top referrer, Copy address, Create redirect (Yoast Premium › Redirects) and Clear. See [404 page & not-found log](#404-page--not-found-log-v1020).

### 1.0.19
- **LeadConnector keep-alive** — `LC_Keepalive` refreshes the LeadConnector plugin's OAuth tokens twice a day (cron `gpsc_lc_keepalive`, when the last refresh is older than 10 h; retry after an hour on temporary failures) with LeadConnector's own refresh request, under a MySQL named lock, saving only the two token keys (encrypted with LeadConnector's class) and only on a valid answer, never over a token LeadConnector changed meanwhile. Options `gps_lc_keepalive` (diagnostics) and `gps_lc_keepalive_settings` (`enabled`, `alerts` email | notice); "Refresh LeadConnector now" and the settings on Settings › GoHighLevel › Connections; status line on both connection cards; "Notice only" keeps LeadConnector out of the `integrations_alert` email. See [LeadConnector keep-alive](#leadconnector-keep-alive-v1019).

### 1.0.18
- **GoHighLevel direct sync** — site events (account, topics, purchases, refunds, check-in, certificate, review request / review, GIA abandoned carts with consent, Monthly Seminars, interest list, waitlists, consent) become Action Scheduler jobs that upsert the GHL contact, add / remove tags, set custom fields and Email DND, and move one opportunity per contact and course edition forward in the chosen pipeline (refund → lost). Off on install; Test mode sends test contacts only; test contacts held back otherwise. Retries 1/5/30/120 min, failed after 5. New tables `wp_gps_ghl_log`, `wp_gps_ghl_opportunities`; option `gps_ghl_settings`; course meta `_gps_ghl_slug` ("GoHighLevel course tag", prefilled once); Settings › GoHighLevel (switches, connections, categories, pipeline mapping, activity with retry, inbound webhook); REST `POST gps-courses/v1/ghl/webhook` records opt-outs made in GHL; `ghl_sync` integrations-health check. New actions `gps_ticket_checked_in`, `gps_seminar_session_attended`, `gps_seminar_waitlisted`, `gps_waitlist_joined`, `gps_interest_list_joined`; the `gps_audience_contact_changed` payload gains `consent_given`. See [GoHighLevel direct sync](#gohighlevel-direct-sync-v1018).

### 1.0.17
- **GoHighLevel guard** — WooCommerce webhooks delivering to GoHighLevel (`leadconnectorhq.com`, `msgsndr.com`; filter `gpsc_ghl_webhook_hosts`) are not delivered for test orders (flag or test-pattern billing / account email), test customers or unpublished products (`woocommerce_webhook_should_deliver`). Reusable `GHL_Guard::should_skip($topic, $id)`, filter `gpsc_ghl_skip_resource`.
- **Integrations health** — daily cron `gpsc_integrations_health` checks the LeadConnector connection (its `wp_validate_auth_state` route), the GHL webhooks (must be Active) and, once defined, the `GPSC_GHL_TOKEN`. Option `gps_integrations_health`; admin email `integrations_alert` (down, reminder every 3 days, recovered); status card + "Check now" on Tools › Orders Diagnostic; notice on GPS screens while down. See [GoHighLevel guard & integrations health](#gohighlevel-guard--integrations-health-v1017).

### 1.0.16
- **Course reviews, part 1** — verified-attendee written reviews (checked in, not cancelled, not a test order), moderated (pending / published / hidden). Signed review link `/review/<token>/` (no login, `?rating=N`), My Account "Rate this course" / "Edit review", configurable rating aspects with stable IDs (Settings › Course reviews), course page Reviews section + hero rating pill + `aggregateRating`/`Review` schema, Courses › Reviews moderation (reply, feature, hide, restore, CSV, requests), admin emails `review_submitted` / `review_digest`, `[gps_featured_reviews]`. New tables `wp_gps_reviews`, `wp_gps_review_requests`. New hooks `gps_certificate_sent`, `gps_review_requested`, `gps_review_submitted`, `gps_review_status_changed` (GoHighLevel sends the request email later). See [Course reviews](#course-reviews-v1016).

### 1.0.15
- **Audience by topic** — managed topics and roles, topic-page sign-up with double opt-in, Reports › Audience, Announce to interested people, editable marketing consent, FluentCRM/GHL tags per topic and role. See [Audience by topic](#audience-by-topic-v1015).

### 1.0.5
- **Promotional QR codes** — generate downloadable SVG/PNG QR codes per event/seminar, served from a redirect URL (`/qr/{code}`) so printed QRs survive slug changes.
- New tables `wp_gps_qr_codes` (one per post) and `wp_gps_qr_scans` (per-scan log with hashed IP, device, geo, referrer).
- New modules: `QR_Tracker` (Phase 1: data + redirect), `QR_Promotional` (Phase 2: metabox UI + downloads), `QR_Dashboard` (Phase 3: KPIs + Chart.js analytics).
- Async geo enrichment via ip-api.com (cron-driven, transient-cached, never blocks redirect).
- Bot detection excludes crawlers from all aggregations.
- New admin page `gps-dashboard > QR Analytics` with range selector, 4 KPIs, 4 charts, and detail table.

### 1.0.4 — committed `966cea4`
- **Individual session ticket sales** — sell single seminar sessions standalone with QR + CE credits.
- New table `wp_gps_session_tickets`; new `individual_*` columns on `wp_gps_seminar_sessions`.
- New `Session_Tickets` module + admin UI in seminar sessions metabox.
- Seminar QR check-in dispatches between full-program and individual-session tickets.
- New "My Individual Sessions" My Account section.
- **Configurable notification emails** — `gps_notification_emails` setting replaces hardcoded `ADMIN_NOTIFICATION_EMAILS` constant.
- `Settings::get_notification_emails()` is the new accessor; `Woo::get_admin_notification_emails()` delegates to it.

### 1.0.3
- Email Template Manager (visual editor + live preview).
- Designated attendee system, certificate improvements, Letter format.
- Email Templates menu re-parented to `gps-dashboard`.

### 1.0.2
- Manual sold-out toggle, enhanced waitlist (positions, expiration, admin management).
- Guest order linking + Orders Diagnostic.
- Special-character fix in schedules.
- Monthly seminars added to calendar.
- AI Assistant REST integration.

### 1.0.1
- WooCommerce integration, basic ticketing, QR codes.

### 1.0.0
- Initial release.

---

## Maintenance Notes for Future Contributors

- **Bumping version**: edit `GPSC_VERSION` in `gps-courses.php` AND add migration in `class-activator.php` if schema changes. The activator runs `migrate_*` methods only on activation, so changes to existing installs require either re-activation or a separate migration trigger.
- **Notification emails**: never reintroduce the hardcoded constant. Use `Settings::get_notification_emails()`.
- **GPS-product detection**: when adding a new product type (e.g., a new fulfillment kind), add a corresponding `is_*_product()` static + branch in `Woo::on_order_completed` and `Woo::auto_complete_gps_orders`.
- **QR payload schema**: standard tickets have no `type` key; v1.0.4 introduced `type === 'session_ticket'`. Future ticket kinds should follow the typed-payload pattern.

---

**Developer:** WebMinds Agency · juliocastro@thewebminds.agency
**Client:** GPS Dental Training · https://gpsdentaltraining.com
