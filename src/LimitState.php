<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

/**
 * What a {@see LimitStateStore} keeps per limiter name: the current limit and
 * the window collecting samples towards its next update.
 *
 * @api
 */
final readonly class LimitState
{
    /** @var positive-int */
    public int $limit;
    public SampleWindow $window;

    public function __construct(
        int $limit,
        ?SampleWindow $window = null,
    ) {
        if ($limit < 1) {
            throw new \InvalidArgumentException('Limit must be greater than or equal to 1');
        }

        $this->limit = $limit;
        $this->window = $window ?? new SampleWindow();
    }

    public static function initial(LimitAlgorithm $algorithm): self
    {
        return new self(limit: $algorithm->initialLimit());
    }

    /**
     * Add $sample to the window; once the window is ready, fold it into one
     * sample, let $algorithm compute the next limit and start an empty window.
     */
    public function record(Sample $sample, int $nowMicros, WindowPolicy $policy, LimitAlgorithm $algorithm): self
    {
        $window = $this->window->add(sample: $sample, nowMicros: $nowMicros);

        if (!$window->isReady(policy: $policy, nowMicros: $nowMicros)) {
            return new self(limit: $this->limit, window: $window);
        }

        return new self(limit: $algorithm->update(limit: $this->limit, sample: $window->aggregate()));
    }
}
