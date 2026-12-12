# Changelog

Stages 0.2.0-0.10.0 were built in one integrated pass, at the site
owner's call, and landed together rather than as nine artificial
separate pushes: the modules span stages. No live site existed when
this was written, so no live test is claimed for any stage below; one
combined install test covers them all. Registration is closed, no
licence has been chosen, and no private historic data is in this
repository - counts only.

## 0.10.0 - Testable Phase 1 hardening (December 2026)

- Venue merge as a separate confirmed act, keeping the duplicate row
  as a redirect, with counts and an audit row; stale-evidence flags.
- Corrections route (`[brc_correction_form]` plus an admin queue):
  fact wrong, stale evidence, right of reply, takedown, other; a
  correction may only point at published evidence.
- Open Graph basics only. No review structured data: self-serving
  review schema for a club's own reviews is against search-engine
  policy and would claim more certainty than dated visits support.
- Social drafts with approval as a separate human act from publishing
  a review. Drafts only - no Meta API and no automatic posting; a
  person copies an approved draft and marks it posted by hand.
- Admin guide, audit log, capability and nonce checks throughout.
  DB 1.1.0: 17 tables (corrections and social drafts added),
  `shared_inputs` on visits, venue publication-gate flags.

## 0.9.0 - Historic import and export

- Private importer for a file uploaded by an administrator at test
  time; nothing historic is bundled, and an upload is read from the
  temporary file only. Dry run is the default and writes nothing;
  importing is a separate explicit action, idempotent by reference,
  draft and private by default. Legacy joint visits count once; no
  person reviews are manufactured.
- Publication gate per venue (pin confirmed, editorial checked,
  photos checked) and CSV/JSON export excluding private demographic
  and unmoderated comment fields by default.

## 0.8.0 - Map, search and filters

- OpenStreetMap-based map (Leaflet, manual confirmed pins only) with
  tile URL and attribution as settings; loaded only where a map
  renders. The Google provider setting has no API behind it and
  shows the list with an honest note instead of a broken map.
- Filters for town, dish and availability, observed access, parking,
  noise, view, dogs and similar where evidence exists. A chosen
  filter excludes unknowns rather than passing them by silence.

## 0.7.0 - Public pages and rankings by intent

- `[brc_venues]`, `[brc_venue]`, `[brc_review]`, `[brc_reviewer]`,
  `[brc_rankings]`, `[brc_latest]`, `[brc_method]`, `[brc_stat]`.
  Published evidence only; scores beside dated facts, visit and
  review counts and last-visit date; closed venues keep marked
  history and leave rankings and the map.
- Rankings for overall, Full English, avocado, coffee, service,
  comfort, quietest and value. Method page drawn from the active
  method version. Score bars use text, not colour alone.

## 0.6.0 - Reviewers, moderation, narrative

- Pseudonymous profiles; nobody is forced into a team or founder
  label, and founders and later reviewers use identical arithmetic.
- Closed private date-of-birth/sex fields in the separate private
  table, wording and options editable in settings, never public, in
  an export, an audit row or a notification. No public sign-up.
- Moderation queues (reviews, visits, venues, photos, facts),
  serious codes first and never publishable unmoderated,
  deterministic narrative with a separately stored human override,
  and editable notification templates (notifications off by default).

## 0.5.0 - Practical facts, photos and menus

- Dated access, parking, sensory and practical observations; unknown
  is the default and never shown as no; did-not-check never
  supersedes real evidence.
- Food, venue, entrance and menu uploads re-encoded to strip EXIF
  and GPS (rejected if stripping cannot be guaranteed), stored as
  private attachments, moderated separately, with menu date,
  captions, consent confirmation and settings limits.

## 0.4.0 - Visits and one-review-per-person entry

- Phone-friendly logged-in form (`[brc_review_form]`): Full English,
  avocado on toast, generic other breakfast and drink-only; drink,
  service, comfort, value, issue codes, return/recommend signals,
  comments and tags. Blank means unknown, never zero.
- Drafts, score preview with the full working, shared visit linking
  without forced consensus, `[brc_my_reviews]`, and published edits
  leaving public view at once and returning to moderation.

## 0.3.0 - Venues

- Admin venue create, edit and status (draft, active, closed,
  duplicate), manual coordinates and pin correction with no geocoding
  guess, duplicate warning by postcode and similar name, and a venue
  facts history view.

## 0.2.0 - Scoring engine

- Pure calculator: dishes, drink, service, comfort, value, capped
  penalties, re-normalisation, verdicts, visit and venue means, plus
  a legacy joint-visit adapter. Unrounded breakdowns and method
  version stored; display rounding half-up.
- Synthetic fixtures in `tests/` (invented edge cases only) and an
  admin Scoring preview that runs them and offers a manual
  calculator, saving nothing.

### Checks actually run (0.2.0-0.10.0)

- No local PHP binary exists on the build machine, so `php -l` was
  **not** run and PHP was **not executed**. Every PHP file was parsed
  cleanly with the php-parser library; JavaScript passed
  `node --check`.
- Independent Python mirrors of the arithmetic verified the private
  historic set (12 records, 240 checks, counts only), the 22
  synthetic cases, and the importer adapter (554 adapter checks plus
  228 expected-value checks). Mirrors are not PHP execution: the
  admin fixture runner and the combined install test are the real
  PHP check.

## 0.1.0 — Skeleton, database, settings (December 2026)

Checklist approved by the site owner on 12 December 2026. Built and
awaiting its first install test; no live site existed when this was
written, so nothing below claims a live test passed.

### Built

1. Plugin header, activation and deactivation, database versioning
   (DB 1.0.0) with migrations on `plugins_loaded` when the stored
   version is behind the code, and capabilities
   (`brc_submit_reviews`, `brc_moderate_reviews`, `brc_manage`) plus a
   Breakfast Reviewer role. Code checks capabilities, never role names.
2. All fifteen tables from the stage plan: venues, reviewer profiles,
   reviewer private, visits, person reviews, dish observations, drink
   observations, practical observations, photos, scores, tags, tag
   links, narratives, method versions and audit log. A Method v2 record
   is seeded once (Breakfast 60 / Service 20 / Venue Comfort 10 /
   Value 10, module weights, capped issue tariffs, measured verdicts)
   and never overwritten by reactivation.
3. Plain WordPress admin menu with a status/help screen (versions,
   active method, registration state, table presence and row counts)
   and grouped settings: Scoring, Reviews, Members, Display,
   Notifications, Data.
4. Private reviewer table, separate from the public profile, with
   WordPress personal-data exporter and eraser hooks. Registration is
   closed and enforced: the plugin has no registration route, and
   while the Members setting is closed, WordPress public registration
   is forced off. Administrators can still create users.
5. Uninstall keeps tables and settings unless the explicit Data
   setting "Delete all plugin data on uninstall" is switched on.

Not built, by design: scoring engine (0.2.0), venues screens, review
forms, public pages, shortcodes, map, import. No assets are enqueued.

### Decisions: settings or baked in?

Became grouped settings, defaulting to the owner's decisions, because
they could plausibly change: minimum dish template weight, single-visit
rankings, stale-evidence months, templates enabled, photo and menu
limits, edit window, repeat-visit interval, registration open/closed,
manual approval, demographic collection and aggregate thresholds, map
provider and centre, public decimal places, scope label, notifications,
delete-on-uninstall.

Did not become settings:

- Scoring weights, tariffs and verdict bands live in the versioned
  method record. Changing them must create a new method version with
  preview, not silently rewrite history.
- Method integrity is baked in: unknown is never zero or "no"; access
  and practical facts carry zero headline points; a legacy joint visit
  counts once; drink-only visits have no breakfast headline; an
  unavailable dish is not penalised; private demographic data is never
  public; serious issue codes always need moderation.
- Pseudonymous display names, venue overall as the mean of visit
  scores, and half-up display rounding are structural choices recorded
  in the method config, not casual toggles.

### Assumptions and flags

- Minimums assumed, site not yet known: WordPress 6.0, PHP 7.4.
  Plain, widely compatible PHP; no exotic syntax.
- Flexible structured inputs (dish template values, score breakdowns,
  method config) are JSON in LONGTEXT columns; anything filtered,
  joined or ranked has a real column and index. No foreign key
  constraints, for dbDelta and shared-hosting compatibility.
- Badges and a separate moderation log are not in the approved 0.1.0
  table list; moderation state lives on the records and the audit log
  covers actions until a later stage agrees otherwise.
- Only administrators receive `brc_manage` and `brc_moderate_reviews`
  by default. Granting moderation to editors is a later decision.
- Closing registration forces WordPress public registration off for
  the whole site, which suits a dedicated club site. Opening the
  setting does not by itself switch WordPress registration on.
- Date of birth and sex columns exist in the private table; no fields
  collect them yet, and exact wording needs approval before 0.6.0.

### Checks actually run

- No local PHP binary exists on the build machine, so `php -l` was
  **not** run and php-lint is not claimed. Every PHP file was parsed
  cleanly by two independent parsers (phply and the php-parser Node
  library).
- Static checks: fifteen CREATE TABLE statements match the table list
  and the uninstall list; dbDelta `PRIMARY KEY` spacing; every settings
  default has exactly one admin field; ABSPATH/uninstall guards on every
  file; version strings; method weights sum to 100 in every module.
- Public-repo safety scan before pushing: no private data, named
  historic venues or scores, addresses, emails or credentials.
- Checklist item 6 live tests could not be run: no site yet. The
  numbered install test list is in the release notes handed to the
  site owner.
