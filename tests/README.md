# Scoring tests

`synthetic-fixtures.json` holds invented edge cases for
`includes/class-brc-scoring.php` only: no historic records, no named
venues, no real scores. Private historic fixtures are held outside this
repository and must never be committed, copied into a test ZIP, or quoted
in a test report beyond counts and pass or fail.

## Fixture shape

Each case has `id`, `purpose`, `call`, `input` and `expected`.

- `calculate_person` / `calculate_legacy`: pass `input` to the matching
  `BRC_Scoring` method with no config (the Method v2 defaults). `expected`
  is a subset of the result: compare numbers within the file's
  `tolerance`, everything else exactly, lists at full length, and nested
  objects as subsets.
- `verdicts`: `expected.verdicts` is `BRC_Scoring::verdict()` applied to
  each of `input.scores`.
- `format`: `expected.formatted` is `BRC_Scoring::format( $value, $decimals )`
  for each `[value, decimals]` pair in `input.values`.
- `visit_venue`: `expected.visit_scores` is `BRC_Scoring::visit_score()`
  for each list in `input.visits`, and `expected.venue_score` is
  `BRC_Scoring::venue_score()` of those visit scores.
- `has_serious`: `expected.results` is `BRC_Scoring::has_serious()` for
  each list in `input.lists`.

All scored inputs are already normalised 0–10, as the calculator requires:
converting 1–5 scales, Yes/No answers and historic encodings is the job of
a form or importer, never of the scoring engine. `null` means unknown or
not recorded, and is never the same as 0.

## Running them

The scoring class is pure, so any PHP runner works without WordPress:

```php
define( 'BRC_SCORING_STANDALONE', true );
require __DIR__ . '/../includes/class-brc-scoring.php';
$fixtures = json_decode( file_get_contents( __DIR__ . '/synthetic-fixtures.json' ), true );
```

then dispatch on each case's `call` as above and report pass/fail per case.
Run these fixtures on every scoring-touching release, alongside the private
historic fixtures where those are available, and say plainly in the release
notes which sets actually ran and in what environment.
