# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 0.2.1 — 2026-12-31

- **Fixed:** the exception of the callback goes out even if the slot cannot be released; the failure of the store is in `getPrevious()`. It used to replace the exception without a trace (#10).
- **Fixed:** a throwing `isDrop` no longer keeps the slot until the lease ends and no longer hides the exception of the callback (#10).
- **Fixed:** `PhpRedisScriptRunner` clears the last error of the client before its script. An old error of the application on the same client made the call throw and kept its slot, or lost the result of the callback (#10).
- **Fixed:** `PredisScriptRunner` works with a client that has `exceptions => false`; every call used to throw (#10).
- **Fixed:** `ApcuAdaptiveStore` keeps running calls until their leases end, even with a shorter `stateTtl` (#10).
- Documentation: a store failure can come after the callback has run; when slots and the limit are lost with the store.

## 0.2.0 — 2026-12-27

### Breaking

- `AdaptiveStore::acquire()` takes an `AdmissionRequest` instead of `$initialLimit` and `$lease`; a custom store rejects when live slots reach `$request->allowed($limit)`. Stored data did not change: 0.1 and 0.2 can share Redis or APCu during a rollout.
- `Admission::admitted()` and `Admission::rejected()` require `allowed`.
- `AdaptiveBulkhead` implements `ContextAwareBulkhead`: called through a `rasuvaeff/resilience` pipeline with an expired or cancelled context, it throws the context's exception without taking a slot.
- Requires `rasuvaeff/bulkhead` ^1.5 and `rasuvaeff/context` ^1.0.

### Added

- Priorities: `AdaptiveBulkhead::withShare(percent:)` returns the same bulkhead for calls that may fill only a part of the limit, so they are rejected first under overload.
- Waiting for a slot: `WaitPolicy(maxWait, pollInterval, pollJitter)` as `wait:` of `AdaptiveBulkhead`, capped by the context budget. Without it a call is still rejected at once.
- `onAccepted` and `onRejected` of `AdaptiveBulkhead` receive the name, the time waited and the share.
- `LoadSheddingMiddleware` accepts a closure that picks the bulkhead per request.

## 0.1.0 — 2026-12-02

- `AdaptiveBulkhead`: a `Rasuvaeff\Bulkhead\Bulkhead` whose limit adapts to latency and overload; plugs into `rasuvaeff/resilience` pipelines.
- `AimdLimit`: additive increase, multiplicative decrease (port of Netflix `AIMDLimit`, `minLimit` 1 and a required `timeout`).
- `VegasLimit`: queue estimate against the lowest observed round trip with jittered baseline probes (port of Netflix `VegasLimit`, `minLimit` 1).
- `Gradient2Limit`: gradient of short vs long-term average round trip (port of Netflix `Gradient2Limit`, `minLimit` 1).
- `LimitEstimate`: fractional limit plus per-algorithm state; `LimitAlgorithm` works on estimates.
- `AdaptiveStore`: slots, window and estimate of a name in one store — `InMemoryAdaptiveStore` (per process), `ApcuAdaptiveStore` (per host), `RedisAdaptiveStore` (per cluster, two round trips per call; `PhpRedisScriptRunner`, `PredisScriptRunner`). A closed window is claimed by one caller and published with a version check.
- `LoadSheddingMiddleware`: PSR-15, 503 with `Retry-After` when the bulkhead is full.
- `LimitObserver`: told about every change of the enforced limit.
- `Admission`, `ClosedWindow`, `EstimateSnapshot`, `Sample`, `SampleWindow`, `WindowPolicy`.
