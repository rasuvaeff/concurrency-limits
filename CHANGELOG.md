# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## Unreleased

- `AdaptiveBulkhead`: a `Rasuvaeff\Bulkhead\Bulkhead` whose limit adapts to latency and overload; plugs into `rasuvaeff/resilience` pipelines.
- `AimdLimit`: additive increase, multiplicative decrease (port of Netflix `AIMDLimit`, `minLimit` 1 and a required `timeout`).
- `Sample`, `SampleWindow`, `WindowPolicy`, `LimitState`, `LimitStateStore`, `InMemoryLimitStateStore`.
