<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

use Rasuvaeff\Bulkhead\Bulkhead;
use Rasuvaeff\Bulkhead\BulkheadFullException;
use Rasuvaeff\Bulkhead\ContextAwareBulkhead;
use Rasuvaeff\Bulkhead\Sleeper\SleeperInterface;
use Rasuvaeff\Bulkhead\Sleeper\SystemSleeper;
use Rasuvaeff\ConcurrencyLimits\Internal\MonotonicClock;
use Rasuvaeff\Context\Context;
use Rasuvaeff\Duration\Duration;

/**
 * A bulkhead whose limit follows latency and overload instead of being fixed.
 *
 * Each call asks the {@see AdaptiveStore} for a slot under the current limit,
 * runs the callback and releases the slot together with a {@see Sample} — round
 * trip, inflight at start, dropped or not. The caller whose sample closes a
 * window applies the {@see LimitAlgorithm} to it and publishes the new estimate.
 *
 * A call that finds no slot is rejected at once, or retries for as long as
 * {@see WaitPolicy} allows. {@see withShare()} gives less important calls only
 * a part of the limit, so they are the first to be rejected under overload.
 *
 * What counts as a sample:
 * - success: dropped = false;
 * - an exception $isDrop accepts (timeouts, 503 from downstream): dropped = true;
 * - any other exception: no sample — a validation error says nothing about
 *   load — unless the call also outlived its lease;
 * - a call that outlived its $lease: dropped = true with its real round trip —
 *   its slot was already reclaimed, so concurrency had exceeded the limit.
 *
 * Waiting for a slot is not part of the round trip.
 *
 * Implements {@see Bulkhead} and throws {@see BulkheadFullException}, so it
 * plugs into `rasuvaeff/resilience` `Pipeline::bulkhead()` unchanged.
 *
 * @api
 */
final class AdaptiveBulkhead implements ContextAwareBulkhead
{
    /** Same as `rasuvaeff/bulkhead`, minus braces: the name becomes a Redis/APCu key. */
    private const string NAME_PATTERN = '/^[A-Za-z0-9_.:-]+\z/';

    /** Publish attempts per closed window; a window that loses every race is dropped. */
    private const int PUBLISH_ATTEMPTS = 3;

    /** @var non-empty-string */
    private readonly string $name;
    private readonly WindowPolicy $window;
    /** @var \Closure(\Throwable): bool */
    private readonly \Closure $isDrop;
    /** @var \Closure(): int */
    private readonly \Closure $clock;
    private readonly SleeperInterface $sleeper;
    private AdmissionRequest $request;
    private ?Context $context = null;

    /**
     * @param Duration $lease TTL of a held slot; a call running longer counts as overload
     * @param (\Closure(\Throwable): bool)|null $isDrop which exceptions signal overload; default: none
     * @param (\Closure(): int)|null $clock monotonic microseconds for round trips and waiting; default: `hrtime()`
     * @param WaitPolicy|null $wait how long to wait for a slot; default: reject at once
     * @param (\Closure(string, Duration, int): void)|null $onAccepted receives the name, how long the
     *        call waited for its slot and its share percent; runs while the slot is held, so its
     *        time counts towards the round trip and the lease
     * @param (\Closure(string, Duration, int): void)|null $onRejected receives the name, how long the
     *        call waited before giving up and its share percent
     */
    public function __construct(
        string $name,
        private readonly LimitAlgorithm $algorithm,
        private readonly AdaptiveStore $store,
        private readonly Duration $lease,
        ?WindowPolicy $window = null,
        ?\Closure $isDrop = null,
        ?\Closure $clock = null,
        private readonly ?LimitObserver $observer = null,
        private readonly ?WaitPolicy $wait = null,
        ?SleeperInterface $sleeper = null,
        private readonly ?\Closure $onAccepted = null,
        private readonly ?\Closure $onRejected = null,
    ) {
        if ($name === '' || preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new \InvalidArgumentException(\sprintf('Invalid limiter name "%s"', $name));
        }

        $this->name = $name;
        $this->request = new AdmissionRequest(initialLimit: $algorithm->initial()->limit(), lease: $lease);
        $this->window = $window ?? new WindowPolicy();
        $this->isDrop = $isDrop ?? static fn(\Throwable $e): bool => false;
        $this->clock = $clock ?? MonotonicClock::micros(...);
        $this->sleeper = $sleeper ?? new SystemSleeper();
    }

    /**
     * The same bulkhead — name, limit and slots — for calls that may fill only
     * $percent of the limit (rounded down, at least one slot). Replaces an
     * earlier share, does not multiply it.
     *
     * It is a ceiling, not a reservation: more important calls may take every
     * slot. A share of 50 or less on its own stops the limit from growing,
     * because the algorithms raise it only while half of it is in use.
     *
     * @param int $percent 1..100
     */
    public function withShare(int $percent): self
    {
        $clone = clone $this;
        $clone->request = new AdmissionRequest(
            initialLimit: $this->request->initialLimit,
            lease: $this->lease,
            sharePercent: $percent,
        );

        return $clone;
    }

    #[\Override]
    public function withContext(Context $context): self
    {
        $clone = clone $this;
        $clone->context = $context;

        return $clone;
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @throws BulkheadFullException when every slot this call may use stays taken for the whole wait
     *
     * @return T
     */
    #[\Override]
    public function call(callable $callback): mixed
    {
        [$token, $inflight, $startedAt] = $this->admit();

        try {
            $result = $callback();
        } catch (\Throwable $e) {
            // The exception of the callback goes out whatever fails below; PHP
            // chains that failure to it. The slot is freed even if isDrop throws.
            $dropped = null;

            try {
                $dropped = ($this->isDrop)($e) ? true : null;
            } finally {
                try {
                    $this->finish(token: $token, startedAt: $startedAt, inflight: $inflight, dropped: $dropped);
                } finally {
                    throw $e;
                }
            }
        }

        $this->finish(token: $token, startedAt: $startedAt, inflight: $inflight, dropped: false);

        return $result;
    }

    /**
     * Free slots within this bulkhead's share of the limit.
     */
    #[\Override]
    public function availableSlots(): int
    {
        return max(0, $this->request->allowed($this->limit()) - $this->store->activeCount(name: $this->name));
    }

    /**
     * The whole limit, whatever the share.
     *
     * @return positive-int
     */
    public function limit(): int
    {
        return $this->store->limit(name: $this->name, initialLimit: $this->request->initialLimit);
    }

    /**
     * @return non-empty-string
     */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * @throws BulkheadFullException
     *
     * @return array{non-empty-string, positive-int, int} token, inflight including this call, when it got the slot
     */
    private function admit(): array
    {
        $askedAt = $this->wait instanceof WaitPolicy ? ($this->clock)() : 0;
        $slept = Duration::zero();

        while (true) {
            // Read the budget before the check: once assertActive() passes it
            // is at least 1 ms. A terminated context ends the wait with its own
            // exception: the caller's budget ran out, the limiter is not full.
            $budgetMs = $this->context?->remainingMs();
            $this->context?->assertActive();

            $admission = $this->store->acquire(name: $this->name, request: $this->request);
            $now = ($this->clock)();
            // The clock also counts time spent inside the store (a busy APCu lock
            // spins ~100 ms); summed pauses end the wait even if it stands still.
            $waited = $this->wait instanceof WaitPolicy
                ? Duration::max($slept, Duration::micros(max(0, $now - $askedAt)))
                : $slept;

            if ($admission->token !== null) {
                $this->accepted(token: $admission->token, waited: $waited);

                return [$admission->token, max(1, $admission->inflight), $now];
            }

            if (!$this->wait instanceof WaitPolicy || !$waited->isLessThan($this->wait->maxWait)) {
                $this->reject(allowed: $admission->allowed, waited: $waited);
            }

            $pause = $this->wait->pause($this->wait->maxWait->minus($waited));
            if ($budgetMs !== null) {
                $pause = Duration::min($pause, Duration::millis(max(1, (int) $budgetMs)));
            }

            $this->sleeper->sleep($pause);
            $slept = $slept->plus($pause);
        }
    }

    /**
     * A throwing `onAccepted` gives the slot back before rethrowing.
     *
     * @param non-empty-string $token
     */
    private function accepted(string $token, Duration $waited): void
    {
        if (!$this->onAccepted instanceof \Closure) {
            return;
        }

        try {
            ($this->onAccepted)($this->name, $waited, $this->request->sharePercent);
        } catch (\Throwable $e) {
            $this->store->release(name: $this->name, token: $token, sample: null, policy: $this->window);

            throw $e;
        }
    }

    /**
     * @param positive-int $allowed
     */
    private function reject(int $allowed, Duration $waited): never
    {
        if ($this->onRejected instanceof \Closure) {
            ($this->onRejected)($this->name, $waited, $this->request->sharePercent);
        }

        throw new BulkheadFullException(name: $this->name, maxConcurrent: $allowed, waited: $waited, lease: $this->lease);
    }

    /**
     * @param positive-int $inflight
     * @param ?bool $dropped null: an exception that is not overload — recorded
     *                       only if the call outlived its lease
     */
    private function finish(string $token, int $startedAt, int $inflight, ?bool $dropped): void
    {
        $rtt = max(0, ($this->clock)() - $startedAt);
        $overran = $rtt >= $this->lease->toMicros();

        $sample = $dropped === null && !$overran ? null : new Sample(
            rttMicros: $rtt,
            inflight: $inflight,
            dropped: $dropped === true || $overran,
        );

        $closed = $this->store->release(name: $this->name, token: $token, sample: $sample, policy: $this->window);

        if ($closed instanceof ClosedWindow) {
            $this->publish($closed);
        }
    }

    private function publish(ClosedWindow $closed): void
    {
        $basis = $closed->basis;

        for ($attempt = 0; $attempt < self::PUBLISH_ATTEMPTS; ++$attempt) {
            $previous = $basis->estimate ?? $this->algorithm->initial();
            $next = $this->algorithm->update(estimate: $previous, sample: $closed->aggregate);
            $conflict = $this->store->publish(name: $this->name, expectedVersion: $basis->version, estimate: $next);

            if (!$conflict instanceof \Rasuvaeff\ConcurrencyLimits\EstimateSnapshot) {
                if ($this->observer instanceof \Rasuvaeff\ConcurrencyLimits\LimitObserver && $next->limit() !== $previous->limit()) {
                    $this->observer->limitChanged(name: $this->name, previous: $previous->limit(), current: $next->limit());
                }

                return;
            }

            $basis = $conflict;
        }
    }
}
