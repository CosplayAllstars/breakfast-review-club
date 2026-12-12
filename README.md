# Breakfast Review Club

**Breakfast deserves standards.**

Breakfast Review Club is a WordPress plugin for structured breakfast and venue reviews. It is not simply a Full English league table. It is a breakfast and venue decision tool: help someone choose the right breakfast, in a venue that will actually work for them, without a wasted trip.

The food matters most, but a perfect sausage is no use to someone who cannot get through the door, cannot park near enough, or finds a very noisy room distressing. Equally, somebody looking for good coffee with a view should not have to wade through hash-brown analysis to find it.

> Scores answer "how good was it?" Dated facts answer "will it work for me?" Never bury the second answer inside the first.

## Status

- **0.1.0 built: skeleton, database, settings. Awaiting its first install test.** No review forms, scoring screens or public pages yet.
- Method and stage plan are documented in this repository. Code for each stage starts only after that stage's numbered checklist is agreed.
- Registration is closed. Phase 1 is for a small founding team, with public reading only when the site owner decides to publish.
- No licence has been chosen yet, so no licence is claimed here.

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

1. **Phase 1, closed team:** venues and map, visits and one-review-per-person entry, scoring engine, dated practical facts, photos and menus, moderation, public pages and rankings by intent, and a private historic import with a publication gate.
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
