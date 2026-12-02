# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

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
