<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

use Rasuvaeff\Duration\Duration;

/**
 * How long and how often a call retries for a slot before it is rejected.
 *
 * There is no queue: waiters poll, so a freed slot goes to whoever asks first.
 *
 * @api
 */
final readonly class WaitPolicy
{
    public Duration $pollInterval;

    /**
     * @param Duration $maxWait total wait before the call is rejected, > 0
     * @param Duration|null $pollInterval pause between attempts, > 0; default 50 ms
     * @param float $pollJitter each pause varies within ±(pollJitter × pollInterval), 0.0..1.0;
     *                          keeps waiters from asking all at once
     */
    public function __construct(
        public Duration $maxWait,
        ?Duration $pollInterval = null,
        public float $pollJitter = 0.5,
    ) {
        if (!$maxWait->isPositive()) {
            throw new \InvalidArgumentException('Max wait must be greater than zero');
        }

        $pollInterval ??= Duration::millis(50);
        if (!$pollInterval->isPositive()) {
            throw new \InvalidArgumentException('Poll interval must be greater than zero');
        }
        if (is_nan($pollJitter) || $pollJitter < 0.0 || $pollJitter > 1.0) {
            throw new \InvalidArgumentException('Poll jitter must be between 0 and 1');
        }

        $this->pollInterval = $pollInterval;
    }

    /**
     * The next pause, jittered, never longer than $remaining and never zero.
     */
    public function pause(Duration $remaining): Duration
    {
        $micros = $this->pollInterval->toMicros();
        $delta = (int) ((float) $micros * $this->pollJitter);

        return Duration::min($remaining, Duration::micros(max(1, $micros + random_int(-$delta, $delta))));
    }
}
