# AGENTS.md — concurrency-limits

Guidance for AI agents working on this package. Read before changing code.

## What this is

`rasuvaeff/concurrency-limits` (namespace `Rasuvaeff\ConcurrencyLimits`) is an
adaptive concurrency limiter: `AdaptiveBulkhead` implements
`Rasuvaeff\Bulkhead\Bulkhead`, counts slots in any `BulkheadStore` from
`rasuvaeff/bulkhead` under a limit that a `LimitAlgorithm` (`AimdLimit`, `VegasLimit`,
`Gradient2Limit` — ports of Netflix concurrency-limits) moves after every closed `SampleWindow`. The
limit and window live in a `LimitStateStore` (`InMemoryLimitStateStore` so
far). Plan and roadmap: `_plans/CONCURRENCY-LIMITS-PACKAGE-PLAN.md` in the
monorepo.

## Golden rules

1. **Verification is mandatory.** Never claim "done" without a fresh green
   `composer build`. "Should work" does not count.
2. **No suppressions.** No `@psalm-suppress`, no baseline. Fix the root cause.
3. **The limit never leaves `[minLimit, maxLimit]`, and a call that outlived
   its lease counts as a drop.** Every `LimitAlgorithm::update()` clamps its
   result; the property tests in `AimdLimitTest`, `VegasLimitTest`,
   `Gradient2LimitTest` and `AdaptiveBulkheadTest` pin it. A call longer than its lease had its slot reclaimed mid-call, so
   real concurrency already exceeded the limit — that is the strongest overload
   signal there is; never drop it from the statistics, and keep its real round
   trip (algorithms that ignore `dropped` see overload only through latency).
4. **Preserve the public contract.** Update README + tests with any API change.

## Commands

No PHP/Composer on the host — run in Docker via the `composer:2` image.

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer psalm
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Or with Make:

```bash
make build
make cs-fix
make psalm
make test
make test-coverage
make mutation
make release-check
```

`composer.lock` is gitignored (library).
`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver.

## Invariants & gotchas

- **Semantics follow Netflix `AbstractLimiter`/`WindowedLimit`/`AIMDLimit`**
  (checked against master, 2026-12-02): inflight is taken at call start after
  acquire; an exception `isDrop` rejects records no sample (`onIgnore`); a
  rejected call records nothing; the window closes after `size` samples AND
  `minDuration`, and aggregates to average round trip, peak inflight, any drop.
  AIMD truncates `(int) floor(limit × ratio)` and grows only when
  `inflight × 2 >= limit`. Deliberate deviations (`minLimit` 1, required
  `timeout`, an under-filled window keeps accumulating instead of being
  discarded) are listed in README — keep README and code in step.
- **Vegas and Gradient2 follow Netflix `VegasLimit`/`Gradient2Limit`**
  (main, 2026-12-02): the limit is a float carried in `LimitEstimate` together
  with the algorithm's own state (Vegas baseline/probe, Gradient2 long average);
  `limit()` truncates it. Gradient2 ignores `dropped` by design. Vegas jitter is
  an injected `\Closure(): float` — tests always pass a fixed value.
- **`tests/SimulatedServerTest.php` bounds are calibrated, not derived.** If a
  run falsifies one, reproduce the seed, re-measure over a grid (jitter at its
  ends included) and widen with a margin; add the falsifying input to the
  `…Examples()` method. Never loosen the bound without the measurement.
- **`CastFloat` is off in `infection.json5`**: every `(float)` cast in `src/`
  exists only for psalm's strict operands, so its mutants are equivalent.
- **The limit only learns from admitted calls.** With `minLimit` at or below
  the slots held by long-running calls the limiter starves; `examples/basic.php`
  keeps `minLimit` above its held slots for that reason. Do not "fix" it by
  recording rejections as samples — that changes the algorithm.
- **No `new` in promoted-parameter defaults** (`?SampleWindow $window = null`,
  then `?? new SampleWindow()`): roave's BC check cannot evaluate them and the
  required `Backward compatibility` check stays red.
- **Time is one injected `\Closure(): int` in microseconds**, for both round
  trips and window bounds. Tests use `tests/Support/FakeClock`; never `usleep`
  in tests (the Windows runner returns early).
- Generators for property tests live in `tests/Support/*Generators.php` as
  `public static` methods (a `private static` helper turns rector red on
  release-check).
- Code: `declare(strict_types=1)`, `final readonly class`, `#[\Override]`,
  explicit types.
- **Validation patterns anchor with `\z`, never `$`.** In PCRE `$` also matches
  immediately before a trailing newline, so `/^…$/` silently accepts one `\n` —
  the value the whitelist was supposed to reject then travels on as if it were
  clean. `/D` does the same job. Cover it with a data-provider case carrying
  `"value\n"`, or the regression comes back unnoticed.
- `examples/` is part of the public contract: keep scripts runnable and update
  `examples/README.md` when example usage changes.
- **CI workflows are SHA-pinned.** Every `uses:` in `.github/workflows/*.yml`
  references a 40-char commit SHA with a `# vN` trailing comment
  (e.g. `actions/checkout@<sha> # v4`). Never revert to floating `@vN` tags.
  Updates go through Dependabot, which bumps the SHA and preserves the comment.
  Workflows also carry `permissions: { contents: read }` at workflow level and
  `persist-credentials: false` on every `actions/checkout` step. Verify with
  `zizmor --persona=auditor .github/` — must report no `unpinned-uses`,
  `excessive-permissions`, or `artipacked` findings.

## When you finish

- Update `README.md` **and `README.ru.md`** (both languages, same commit;
  and `examples/` if usage changed); update `CHANGELOG.md` when releasing.
- Re-run `composer build`; if the change affects the public API or release
  process, also run `make release-check`. Paste the output.
