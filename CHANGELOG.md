# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## Unreleased

- `AdaptiveBulkhead`: a `Rasuvaeff\Bulkhead\Bulkhead` whose limit adapts to latency and overload; plugs into `rasuvaeff/resilience` pipelines.
- `AimdLimit`: additive increase, multiplicative decrease (port of Netflix `AIMDLimit`, `minLimit` 1 and a required `timeout`).
- `VegasLimit`: queue estimate against the lowest observed round trip with jittered baseline probes (port of Netflix `VegasLimit`, `minLimit` 1).
- `Gradient2Limit`: gradient of short vs long-term average round trip (port of Netflix `Gradient2Limit`, `minLimit` 1).
- `LimitEstimate`: fractional limit plus per-algorithm state; `LimitAlgorithm` works on estimates.
- `Sample`, `SampleWindow`, `WindowPolicy`, `LimitState`, `LimitStateStore`, `InMemoryLimitStateStore`.
