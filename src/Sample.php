<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

/**
 * One observation fed to a {@see LimitAlgorithm}: how long a call took, how many
 * calls were in flight when it started, and whether it signalled overload.
 *
 * A window of calls is folded into a single sample before the algorithm sees
 * it ({@see SampleWindow::aggregate()}): average round trip, peak inflight,
 * dropped if any call in the window was.
 *
 * @api
 */
final readonly class Sample
{
    /** @var int<0, max> */
    public int $rttMicros;
    /** @var positive-int */
    public int $inflight;

    public function __construct(
        int $rttMicros,
        int $inflight,
        public bool $dropped = false,
    ) {
        if ($rttMicros < 0) {
            throw new \InvalidArgumentException('Round trip must be greater than or equal to 0');
        }

        if ($inflight < 1) {
            throw new \InvalidArgumentException('Inflight must be greater than or equal to 1');
        }

        $this->rttMicros = $rttMicros;
        $this->inflight = $inflight;
    }
}
