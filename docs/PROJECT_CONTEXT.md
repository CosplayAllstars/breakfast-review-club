# Breakfast Review Club — project context

**Status:** December 2026. 0.10.0 built (DB 1.1.0): stages 0.2.0-0.10.0 built as integrated modules after the site owner approved carrying on and testing everything in one go; the combined install test is outstanding and no live test is claimed. Registration closed. No licence chosen.

This document records the concept, method and decisions. It deliberately contains no private review data and no unpublished results for named venues.

## 1. Concept

Breakfast Review Club is a breakfast and venue decision tool:

> Help someone choose the right breakfast, in a venue that will actually work for them, without a wasted trip.

Core journeys include finding a good Full English; avoiding a wasted trip when step-free access, an accessible toilet or nearby parking matters; finding a quieter or lower-sensory breakfast; coffee with a view; and practical visits with dogs or children, where those facts have actually been observed.

The central rule is that scores and suitability facts do different jobs. A high breakfast score must never hide steps at the door, very high noise on the visit, or the absence of a dish someone was travelling for.

Scope is Worthing and West Sussex first. Filters must be honest about evidence: "not recorded yet" is a valid answer.

## 2. Review model

- One review per person, for the dish that person ate.
- Reviews from people who visited together may link to a shared visit or party. A solo review is a visit of one.
- Every person review has its own headline and subscores.
- A visit score is the mean of its person reviews.
- A venue overall is the mean of its published visit scores, shown with visits, reviews and last-visit date. A larger party therefore does not count several times as much as a solo visit on the same morning.
- Dish, drink, service, comfort and value scores also aggregate separately, so rankings can be by intent rather than one universal table.
- Historic joint visits, if imported, are counted once as legacy joint visits. Individual opinions are not manufactured from shared data.
- Phase 1 is closed to a small founding team, but moderation states and reviewer profiles are designed for approved public reviewers later.

## 3. Scoring method

All scored elements are 0–10. Rankings use unrounded values. Display rounding is half-up.

### Headline

| Element | Weight |
|---|---:|
| Breakfast | 60% |
| Service | 20% |
| Venue Comfort | 10% |
| Value | 10% |
| Access, parking, view, dogs and similar facts | 0% |

Would return, would recommend and memorable factor are shown as signals, not scored, to avoid double-counting the visit. Ease of finding a venue is practical information, not food points.

### Breakfast and drinks

- Food review: main dish 90% + drink 10%.
- No drink ordered: the drink is excluded and the dish re-normalised.
- Drink-only review: drink, service, comfort and value are calculated for drink and venue discovery, with no breakfast headline.
- Drink score: quality 75% + presentation 25%. Milk and tea options are facts.

### Full English

| Element | Weight |
|---|---:|
| Quality of components actually served and rated | 75% |
| Benchmark coverage | 10% |
| Toast and table | 15% |

Core components are sausage, bacon, eggs, beans, mushroom, tomato and hash brown or potato. Future forms distinguish served, not offered, sold out, declined and swapped. A declined item is excluded from quality and coverage.

Toast and table is toast or bread quality 50%, butter or spread 15%, and condiments without asking 35%. Condiments are 80% core four (salt, pepper, ketchup, brown sauce) and 20% extras (sugar, hot sauce, vinegar). Quantity, variants and extra charges are displayed facts.

### Avocado on toast

Avocado 30%, egg quality where egg is part of the dish 20%, toast 20%, assembly and balance 20%, portion 10%.

If the dish is not available there is no score and no penalty. Availability is a dated, filterable fact. If egg is not part of the dish or was declined, that element is excluded and the rest re-normalised.

### Other dishes

Phase 1 templates are Full English, avocado on toast, a generic other breakfast, and drink-only. Generic dish: overall quality 40%, ingredients 25%, cooking 20%, portion and presentation 15%. Only named benchmark dishes enter benchmark rankings.

### Service

Staff helpfulness and attitude 40%; speed 40%; menu and ordering 20%. Speed stages that do not apply to the service type are excluded. Menu and ordering covers ordering process, clarity, visibility, condition and flexibility or swaps.

### Venue comfort

Atmosphere 30%, noise comfort at the time visited 25%, first impression 20%, disruption-free visit 15%, table basics 10%.

Noise is also kept as a raw dated observation from quiet to very noisy, because a comfort average does not tell a noise-sensitive person what they need to know. Comfort is not an accessibility score.

### Value

Dish value 70% + overall visit value 30%. Prices paid are dated facts. Value is not calculated from price alone.

### Issue codes

Issue codes are evidence and moderation flags with a capped tariff:

- Food, applied to Breakfast: the most serious codes −1.00 each; other food codes −0.25 each; cap −2.50.
- Service: arguing or rude −0.75 each; no apology or no refund offered −0.50 each; gossiping −0.25; cap −2.00.
- Scores floor at 0.
- Serious codes always require moderator review before publication.

### Missing and unknown

Not available, not ordered or declined, not applicable, and unknown are different states. Scored modules exclude the missing element and re-normalise the remaining weights. Unknown is shown as unknown and may reduce completeness. Nothing is silently replaced with zero or an average.

Rankings show score, visits, reviews and last visit together. Phase 1 uses no hidden statistical shrinkage or recency decay. Evidence older than 12 months can be flagged as needing a revisit.

Founders and later approved reviewers use identical arithmetic. Outliers are moderated for evidence, conflicts and abuse, not merely for disagreeing. Closed or changed venues keep their history, clearly marked, and leave current rankings.

### Verdicts

| Score | Verdict |
|---:|---|
| 9.00–10 | Worth travelling for |
| 8.00–8.99 | A local gem |
| 7.00–7.99 | A solid BRC recommendation |
| 6.00–6.99 | Worth trying, with caveats |
| 5.00–5.99 | Once was enough |
| Below 5.00 | Not recommended on this visit |

Verdicts always sit beside visit count and date.

## 4. Practical and access facts

- Record observations, not certifications. Wording is along the lines of "step-free entrance observed on [date]", never a claim of legal compliance.
- Every fact has a value, date observed, observer or review, and optional note or photo. Later observations supersede the display but keep history.
- Values include yes, no, partial or varies, and unknown. Unknown is the default.
- Noise, queues and crowding belong to a visit, with day and approximate time. Structural facts roll up to the venue with a last-confirmed date.
- Reviewers are not asked to certify things they did not use. "Seen", "used" and "did not check" are different.

Phase 1 core facts, prefilled on repeat visits with did-not-check defaults:

- Step-free entrance, steps and handrail, ramp and door observations
- Accessible toilet seen, toilet on the same level
- Parking type, Blue Badge bays seen, approximate distance or surface where known
- Public transport or bike parking seen, optional
- Noise, crowding or queue, music, lighting, seating, table spacing and outdoor seating
- Observed view
- Dogs, high chairs, baby changing and pushchair space
- Service type and ordering route
- Dietary options and milk alternatives seen
- Dated menu photo

A phone form at a café table must not feel like a tax return. Required fields stay minimal, drafts save, and optional detail improves the record without being extracted by compulsion.

## 5. Review narrative

Generated text is deterministic and built only from structured data: verdict, food, service and comfort, and dated practical facts. A reviewer's own comment is shown separately. A human override is stored separately from the generated draft, and editing prose never changes a score.

No sentence may assert a fact not in the data. Unknown access is stated as not recorded yet. Noise is described as at the time of that visit. Serious issues require human editorial approval and neutral public wording.

## 6. Identity and privacy

Practical product guidance, not legal advice. A privacy notice and retention rules are needed before public registration opens.

- Pseudonymous public display names, not anonymous reviews and not compulsory real names.
- No public email address, postal address, phone number or exact location.
- Registration will collect date of birth and sex, as decided by the site owner. Those fields are private by default, held separately from the public profile, never shown publicly, and collected with a stated purpose.
- Age is derived into bands for reporting. Demographic findings are aggregate only, with minimum sample thresholds and small-cell suppression, so small groups cannot be identified.
- Demographics never affect a score or an approval decision. Export, correction, withdrawal and deletion routes are part of the design.
- Nobody must disclose a disability in order to record that there were steps.
- Photos and menus need a date, moderation, EXIF and GPS stripping, a confirmation that the reviewer may use the image, and a correction or takedown route. A menu photo is evidence from a date, not a promise that prices remain current.

Badges, when they arrive, should reward published and useful evidence rather than raw volume.

## 7. Data model

Custom tables, with WordPress users for identity:

- Venues
- Reviewer profiles, with private reviewer data held separately
- Visits
- Person reviews
- Dish observations
- Drink observations
- Practical observations
- Photos
- Scores and score breakdowns
- Controlled tags and tag links
- Narratives
- Method versions and settings
- Badges, moderation and audit logs

Weight changes create a new method version. Recalculation is an explicit admin action with preview.

Grouped admin settings cover Scoring, Reviews, Members, Display and Notifications, defaulting to the decisions in this document. Method integrity stays baked in: unknown is not zero, access facts carry no headline points, and a legacy joint visit counts once.

## 8. Decisions log

Decided in December 2026:

1. Headline weights: Breakfast 60 / Service 20 / Venue Comfort 10 / Value 10.
2. Accessibility: zero headline points; prominent dated facts and filters.
3. Drink: 10% of a food review; drink-only visits have no breakfast headline.
4. Full English benchmark coverage: 10%.
5. Problems: capped penalties plus moderation.
6. Verdicts: the measured set above.
7. Historic joint visits: counted once, credited to the team rather than split by assumption.
8. Venue overall: mean of visit scores.
9. Reviewer identity: pseudonymous display name.
10. Demographics: date of birth and sex at registration, with the privacy safeguards above.
11. Map: OpenStreetMap-based, subject to tile policy and attribution.
12. Scope: Worthing and West Sussex first.
13. Logo direction: sunrise and egg roundel.
14. Public reviewers are designed for, but registration stays closed in Phase 1.
15. No licence has been chosen yet.

## 9. Open items

- Site and test install, theme, and final logo files and fonts.
- Exact registration wording, field options and purpose text.
- Map tile provider, policy, attribution and consent requirements at build time.
- Address, pin and editorial checks before any historic venue is published.
- The combined 0.10.0 install test; theme, logo and fonts; confirmation of date-of-birth/sex wording before registration ever opens.
