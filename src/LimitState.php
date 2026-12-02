<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

/**
 * What a {@see LimitStateStore} keeps per limiter name: the algorithm's
 * estimate and the window collecting samples towards its next update.
 *
 * @api
 */
final readonly class LimitState
{
    public SampleWindow $window;

    public function __construct(
        public LimitEstimate $estimate,
        ?SampleWindow $window = null,
    ) {
        $this->window = $window ?? new SampleWindow();
    }

    public static function initial(LimitAlgorithm $algorithm): self
    {
        return new self(estimate: $algorithm->initial());
    }

    /**
     * @return positive-int the limit enforced right now
     */
    public function limit(): int
    {
        return $this->estimate->limit();
    }

    /**
     * Add $sample to the window; once the window is ready, fold it into one
     * sample, let $algorithm compute the next estimate and start an empty window.
     */
    public function record(Sample $sample, int $nowMicros, WindowPolicy $policy, LimitAlgorithm $algorithm): self
    {
        $window = $this->window->add(sample: $sample, nowMicros: $nowMicros);

        if (!$window->isReady(policy: $policy, nowMicros: $nowMicros)) {
            return new self(estimate: $this->estimate, window: $window);
        }

        return new self(estimate: $algorithm->update(estimate: $this->estimate, sample: $window->aggregate()));
    }
}
