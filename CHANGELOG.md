# Changelog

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
