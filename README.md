# Breakfast Review Club

**Breakfast deserves standards.**

Breakfast Review Club is a WordPress plugin for structured breakfast and venue reviews. It is not simply a Full English league table. It is a breakfast and venue decision tool: help someone choose the right breakfast, in a venue that will actually work for them, without a wasted trip.

The food matters most, but a perfect sausage is no use to someone who cannot get through the door, cannot park near enough, or finds a very noisy room distressing. Equally, somebody looking for good coffee with a view should not have to wade through hash-brown analysis to find it.

> Scores answer "how good was it?" Dated facts answer "will it work for me?" Never bury the second answer inside the first.

## Status

- **0.10.0 built (DB 1.1.0): Phase 1 stages 0.2.0-0.10.0 built as integrated modules, awaiting one combined install test.** The site owner approved carrying on through the stages and testing everything in one go, so no live site test is claimed for any stage yet.
- Built: scoring engine with synthetic fixtures and an admin preview; venues with manual pins, duplicate warnings and facts history; visits and a phone-friendly one-review-per-person form with drafts and My Reviews; dated practical facts, photos and menus with EXIF/GPS stripping; pseudonymous profiles, closed private date-of-birth/sex fields, moderation, deterministic narrative and notification templates; public shortcodes, rankings by intent and a method page; an OpenStreetMap-based map and honest filters; a private historic importer (dry run first, idempotent, publication gate) and export; and hardening: venue merge with redirect, stale-evidence flags, corrections, Open Graph basics, social drafts with separate approval, an admin guide and audit log.
- Registration is closed and enforced. Phase 1 is for a small founding team; public output shows published evidence only.
- Social drafts are drafts only: no Meta API, no automatic posting anywhere.
- No licence has been chosen yet, so no licence is claimed here.

## Shortcodes

One list shortcode per page is recommended: list shortcodes render the detail view when a venue, review, visit or reviewer query argument is present. Every shortcode accepts `base="https://..."` to point its links at another page.

- `[brc_venues]` - venue directory with search and filters (`town`, `limit`, `filters="yes|no"`).
- `[brc_map]` - map of active venues with confirmed manual pins, plus a list (`town`, `height`).
- `[brc_rankings]` - rankings by intent: overall, Full English, avocado, coffee, service, comfort, quietest, value (`intent`, `limit`, `town`, `nav`).
- `[brc_latest]` - latest published visits (`limit`, default 5).
- `[brc_venue]` (`slug` or `id`), `[brc_review]` (`id` or `visit`), `[brc_reviewer]` (`id`) - detail views; without attributes they read the query argument.
- `[brc_method]` - method page drawn from the active method version.
- `[brc_stat type="venues|visits|reviews|reviewers"]` - a published-evidence count; bare `[brc_stat]` prints nothing.
- `[brc_correction_form]` - correction, right-of-reply, stale-evidence or takedown contact form.
- Logged in only: `[brc_review_form]` - the one-review-per-person form; `[brc_my_reviews]` - own drafts and reviews (`form_url` optional).

Admin (plain WordPress style, under Breakfast Reviews): Status and help, Settings, Scoring preview, Venues, Moderation, Reviewers, Corrections, Social drafts, Notification templates, Import / export, Admin guide.

## Ethos

- Structured, repeatable reviews using the same rules, benchmark dishes and scoring every time.
- No freebies, invites or comps. Reviewers pay like normal customers.
- Fair, consistent, slightly obsessive, never cruel.
- Toast and condiments matter. Yes, we will notice your toast.
- Observations, not certifications: practical facts are date-stamped, and "unknown" is never presented as "no".
- Once published, the method does not change lightly. Weight changes create a new method version; history is not silently rewritten.

## Method summary

- **One review per person.** Each reviewer reviews what they ate. People who visited together may link their reviews to a shared visit, so shared facts are not typed repeatedly.
- **Headline score:** Breakfast 60% / Service 20% / Venue Comfort 10% / Value 10%.
- **Accessibility and practical suitability carry zero headline points.** Step-free access, toilets, parking, noise, view, dogs and similar facts are prominent, dated and filterable instead of being averaged away. There is no single accessibility score.
- A drink is 10% of a food review. No drink means no penalty. Drink-only visits appear in drink and venue discovery, but have no breakfast headline.
- A dish that is not available is not scored and not penalised. It is shown as a dated fact.
- Missing, not applicable and unknown elements are excluded and the remaining weights re-normalised. They are never treated as zero.
- Each visit keeps its own score. **A venue overall is the mean of its published visit scores**, always shown with visit and review counts and the last-visit date.
- Problem codes carry capped penalties and moderation flags, so serious issues cannot hide behind generous component scores.
- Verdicts use measured wording, from "Worth travelling for" to "Not recommended on this visit", always beside the evidence count and date.

The full scoring method is in [docs/PROJECT_CONTEXT.md](docs/PROJECT_CONTEXT.md).

## Phases

1. **Phase 1, closed team (built to 0.10.0, combined test outstanding):** venues and map, visits and one-review-per-person entry, scoring engine, dated practical facts, photos and menus, moderation, public pages and rankings by intent, and a private historic import with a publication gate.
2. **Phase 2, later:** approved public registration and submissions, duplicate proposals, badges, and aggregate reporting with minimum sample thresholds.
3. **Phase 3, only if wanted:** near-me search, comparisons, trends and awards.

Left out by design: comments and forums, bookings, maintained opening hours, paid listings or sponsored rankings, freebie reviews, and a single accessibility score.

Scope is Worthing and West Sussex first.

## Documentation

- [Project context and method](docs/PROJECT_CONTEXT.md)
- [Phase 1 stage plan](docs/STAGE_PLAN.md)
- [Changelog](CHANGELOG.md)

## Data safety

Private review exports, raw data and local configuration must never be committed to this public repository. The `.gitignore` blocks the known routes, but it is a guardrail, not a substitute for checking a commit.
