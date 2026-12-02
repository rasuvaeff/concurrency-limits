<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests;

use Rasuvaeff\ConcurrencyLimits\AimdLimit;
use Rasuvaeff\ConcurrencyLimits\LimitState;
use Rasuvaeff\ConcurrencyLimits\Sample;
use Rasuvaeff\ConcurrencyLimits\SampleWindow;
use Rasuvaeff\ConcurrencyLimits\WindowPolicy;
use Rasuvaeff\Duration\Duration;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(LimitState::class)]
final class LimitStateTest
{
    public function initialTakesAlgorithmLimitAndEmptyWindow(): void
    {
        $state = LimitState::initial($this->aimd());

        Assert::same($state->limit, 20);
        Assert::same($state->window->count, 0);
    }

    public function rejectsZeroLimit(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Limit must be greater than or equal to 1');

        new LimitState(limit: 0);
    }

    public function keepsGivenWindow(): void
    {
        $window = new SampleWindow(count: 3);

        Assert::same((new LimitState(limit: 1, window: $window))->window, $window);
    }

    public function recordAccumulatesUntilWindowIsReady(): void
    {
        $state = (new LimitState(limit: 20))->record(
            sample: new Sample(rttMicros: 1, inflight: 1, dropped: true),
            nowMicros: 0,
            policy: new WindowPolicy(size: 2, minDuration: Duration::zero()),
            algorithm: $this->aimd(),
        );

        Assert::same($state->limit, 20);
        Assert::same($state->window->count, 1);
        Assert::true($state->window->dropped);
    }

    public function readyWindowUpdatesLimitAndStartsOver(): void
    {
        $policy = new WindowPolicy(size: 2, minDuration: Duration::micros(10));
        $state = (new LimitState(limit: 20))
            ->record(new Sample(rttMicros: 1, inflight: 1, dropped: true), nowMicros: 0, policy: $policy, algorithm: $this->aimd())
            ->record(new Sample(rttMicros: 1, inflight: 1), nowMicros: 10, policy: $policy, algorithm: $this->aimd());

        Assert::same($state->limit, 18);
        Assert::same($state->window->count, 0);
        Assert::null($state->window->startedAtMicros);
    }

    private function aimd(): AimdLimit
    {
        return new AimdLimit(timeout: Duration::seconds(1));
    }
}
