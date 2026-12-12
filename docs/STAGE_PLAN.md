# Breakfast Review Club — Phase 1 stage plan

**Status:** December 2026. 0.1.0 was approved and built on 12 December 2026; the site owner then approved carrying on through 0.2.0-0.10.0 and testing everything in one go. **0.10.0 is built (DB 1.1.0, 17 tables) as integrated modules; no live site or live test yet, and none is claimed.** Registration closed; no licence chosen.

Private historic data must never enter this repository.

## Proposed identity

- **Plugin name:** Breakfast Review Club
- **Slug, folder and text domain:** `breakfast-review-club`. The ZIP top folder should be exactly this, so WordPress offers Replace on a manual install.
- **Code prefix:** `BRC_` classes, `brc_` functions and options
- **Tables:** `{$wpdb->prefix}brc_venues`, `brc_reviewer_profiles`, `brc_reviewer_private`, `brc_visits`, `brc_person_reviews`, `brc_dish_observations`, `brc_drink_observations`, `brc_practical_observations`, `brc_photos`, `brc_scores`, `brc_tags`, `brc_tag_links`, `brc_narratives`, `brc_method_versions`, `brc_audit_log`, plus (DB 1.1.0) `brc_corrections` and `brc_social_drafts` - 17 tables in all, with `brc_visits.shared_inputs` for legacy joint visits and venue publication-gate flags (`pin_confirmed`, `editorial_checked`, `photos_checked`)
- **Roles and capabilities:** a reviewer role plus capabilities for submitting, moderating and managing, rather than role-name checks. Phase 1 is a closed founding team; public registration is closed.
- **Shortcodes built:** `[brc_venues]`, `[brc_map]`, `[brc_rankings]`, `[brc_latest]`, `[brc_venue]`, `[brc_review]`, `[brc_reviewer]`, `[brc_review_form]`, `[brc_my_reviews]`, `[brc_method]`, `[brc_stat type="..."]`, `[brc_correction_form]` (see README)
- **Admin:** plain WordPress style. Public styling may use the club palette and sunrise and egg logo, in a theme-friendly way.

## Locked defaults

Breakfast 60 / Service 20 / Venue Comfort 10 / Value 10; accessibility zero points with dated facts and filters; drink 10% of a food review and no breakfast headline for drink-only visits; Full English coverage 10%; capped issue penalties plus moderation; measured verdicts; historic joint visits counted once; venue overall as the mean of visit scores; pseudonymous display names; date of birth and sex at registration, held privately; OpenStreetMap-based map subject to tile policy; Worthing and West Sussex first.

Grouped settings default to these decisions. Structural integrity stays baked in: unknown is not zero or no, access carries no headline points, a legacy joint visit counts once, and private demographic data is never public. Weight changes create a new method version with preview.

### Date of birth and sex

Phase 1 registration is closed. The plan is for 0.1.0 to create the separate private table and privacy hooks, and 0.6.0 to build the closed registration and profile fields behind a Members setting. Fields are private by default, with a stated purpose, never on public profiles or in publication exports. Age is derived into bands and aggregate reporting stays disabled until sample thresholds are met. The fields are built closed in 0.6.0 with editable wording, purpose text and options in settings; exact wording must be confirmed before registration ever opens.

## Working rules for every stage

1. One minor version per stage, point releases for fixes, strict landing order, fixes carried forward.
2. A numbered checklist is agreed before code for that stage. This plan is a draft, not a blank cheque. (December 2026 exception, owner's call: 0.2.0-0.10.0 were built in one integrated pass and will be tested in one go.)
3. Bump plugin and database versions everywhere before a test ZIP. Never ship two builds under one label. Version assets by file modification time, and hard refresh after install.
4. Verify PHP lint or checks before handover, and say plainly if a local check is unavailable. Run scoring fixtures on every scoring-touching release.
5. Plain WordPress admin. Behaviour that may change goes behind grouped settings defaulting to the agreed answer, and release notes say which decisions became settings.
6. Warn before reinstalling: old plugin files are deleted, data stays. Clean up test data and accounts and report counts.
7. No private historic data, comments or photos in this repository or in test ZIPs.
8. Each stage ends installable and testable, with a numbered test list.

## Stages

### 0.1.0 — Skeleton, database, settings

**Checklist approved 12 December 2026 and built; install test folded into the combined 0.10.0 test:**

1. Plugin header, activation and deactivation, database versioning and migrations, capabilities.
2. Tables listed above, a method-version seed for the documented method, and an audit log.
3. Plain WordPress admin menu, grouped settings with the locked defaults, and a help or status screen.
4. Private reviewer table and privacy hooks. Registration closed and enforced.
5. Uninstall keeps data unless an explicit delete setting is chosen.
6. Tests: fresh install, deactivate and reactivate, settings persist, and no public registration route.

Item 6 live tests run when the test site exists; no live test is claimed before then.

### 0.2.0 — Scoring engine

**Built; combined install test outstanding (no live test claimed).**

1. Pure, testable calculator for dishes, drink, service, comfort, value, penalties, re-normalisation, verdicts, and visit and venue means.
2. A legacy joint-visit adapter, separate from person-review scoring.
3. Stored unrounded breakdowns and method version; display rounding half-up.
4. Private historic fixtures held outside this repository, plus synthetic edge cases, all passing.
5. An admin scoring preview or test screen in plain WordPress style. No public pages yet.
6. Tests: fixture report, verdict boundaries and penalty caps.

### 0.3.0 — Venues

**Built; combined install test outstanding (no live test claimed).**

1. Admin venue create, edit and status handling, including draft, active, closed and duplicate.
2. Coordinates with manual pin correction. No geocoding guess from an incomplete postcode.
3. Duplicate warning by postcode and similar name.
4. Venue facts history view, ready for observations in 0.5.0.
5. Tests: create, edit and close a venue; correct a pin; trigger a duplicate warning.

### 0.4.0 — Visits and one-review-per-person entry

**Built; combined install test outstanding (no live test claimed).**

1. Phone-friendly logged-in form for venue, date, party, Full English, avocado on toast, generic other breakfast and drink-only.
2. Component states, drink, service, comfort, value, issue codes, return and recommend signals, comments and tags.
3. Drafts, score preview with breakdown, submission for moderation, and shared visit linking without forced consensus.
4. My Reviews, draft editing, and published edits returning to moderation.
5. Tests: each founding reviewer logs a test visit on a phone; drink-only and no-drink paths; a draft survives logout.

### 0.5.0 — Practical facts, photos and menus

**Built; combined install test outstanding (no live test claimed).**

1. Dated access, parking, sensory and practical observations, with unknown defaults and still-correct, changed or did-not-check prefill.
2. Food, venue, entrance and menu uploads, EXIF and GPS stripping, menu date, captions, consent confirmation and moderation state.
3. Photo and menu limits in settings, plus a correction or takedown flag.
4. Tests: unknown, no and yes remain distinct; EXIF is removed; menu date is shown.

### 0.6.0 — Reviewers, moderation, narrative

**Built; combined install test outstanding (no live test claimed).**

1. Pseudonymous profiles, team labels, approval states and conflict declarations.
2. Closed registration fields, including private date of birth and sex as described above. No public sign-up.
3. Moderation queues for reviews, venues, photos, edits and serious codes, with an audit log.
4. Deterministic narrative draft, human override stored separately, and guardrails for unknown access and serious issues.
5. Editable notification templates.
6. Tests: a serious code cannot publish unmoderated; narrative asserts nothing absent; private fields are absent from public, profile and publication-export surfaces.

### 0.7.0 — Public pages and rankings by intent

**Built; combined install test outstanding (no live test claimed).**

1. Venue, review and reviewer pages showing the full working, dates, counts and facts beside scores.
2. Rankings for overall, Full English, avocado, coffee, service, comfort or quiet, and value, with evidence counts always visible.
3. A method page drawn from the method version, plus home or latest blocks or shortcodes for the theme.
4. Accessible score bars using text, not colour alone, and mobile widths.
5. Tests: a high score with an access limitation keeps that fact prominent; drink-only evidence appears in drink discovery only.

### 0.8.0 — Map, search and filters

**Built; combined install test outstanding (no live test claimed).**

1. OpenStreetMap-based map after a tile-policy and attribution check, using manual coordinates only.
2. Filters for town, dish, dish availability, observed step-free access, accessible toilet, parking, noise, view, dogs and price where evidence exists.
3. Honest unknown handling in filters. Load the map only where needed.
4. Tests: no pin for an unconfirmed venue, honest filter counts, and a usable phone map.

### 0.9.0 — Historic import and export

**Built; combined install test outstanding (no live test claimed).**

1. A private importer with upload, dry run, warnings and idempotent references, draft and private by default.
2. Legacy visits, dishes, shared observations and tags, with photo attachment as a separate step.
3. A fixture comparison report and a publication gate per venue covering pin, editorial check and photos.
4. CSV and JSON export, excluding private demographic and unmoderated comment fields by default.
5. Tests: dry-run twice, import twice without duplicates, scores match fixtures, and nothing becomes public until released.

### 0.10.0 — Testable Phase 1 hardening

**Built; combined install test outstanding (no live test claimed).**

1. Venue merge and redirects, stale-evidence flags, and a corrections or right-of-reply contact route.
2. SEO and social basics where the theme or SEO plugin allows, with structured data only where honest and compliant.
3. Performance, permissions, nonce and capability audit, backup and restore notes, and a help screen.
4. Full regression across fixtures, phone form, moderation, map, import and export, and privacy surfaces.
5. A real founding-team breakfast logged end to end before any public launch decision.

## Later phases

**Phase 2:** approved public registration and submissions, duplicate proposals, badges, and demographic aggregate reporting with thresholds.

**Phase 3:** near-me search, comparisons, trends and awards.

Left out: comments, bookings, maintained opening hours, a native app, paid listings, and a single accessibility score.

## Decisions still needed

1. Test install and the combined 0.10.0 test, including WordPress and PHP versions.
2. Theme, and who builds the header, footer and homepage.
3. Final logo files, favicon and fonts.
4. Confirmation of registration wording, field options and purpose text before registration ever opens (editable in settings meanwhile).
5. Whether public reading starts immediately or only after historic records are cleaned and passed.
6. Map tile provider for launch traffic (tile URL and attribution are settings).
7. Licence choice.
