# GPS Courses - Complete Plugin Documentation

> **This document is the canonical reference for the GPS Courses plugin.** It is auto-maintained against the actual codebase and reflects what is shipped today, not legacy state. Update it when the architecture changes.

## Executive Summary

| Field | Value |
|-------|-------|
| Plugin Name | GPS Courses |
| Version | **1.0.17** |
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

### 1.0.17 (current)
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
