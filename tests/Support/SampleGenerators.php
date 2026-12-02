<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests\Support;

use Rasuvaeff\ConcurrencyLimits\Sample;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;

final class SampleGenerators
{
    /**
     * Round trips up to twice $timeoutMicros, inflight 1..400, a quarter dropped.
     *
     * @param positive-int $timeoutMicros
     */
    public static function samples(int $timeoutMicros): ArbitraryInterface
    {
        return Gen::map(
            Gen::tuple(
                Gen::intBetween(0, 2 * $timeoutMicros),
                Gen::intBetween(1, 400),
                Gen::frequency([[1, Gen::constant(value: true)], [3, Gen::constant(value: false)]]),
            ),
            /** @param array{int<0, max>, positive-int, bool} $t */
            static fn(array $t): Sample => new Sample(rttMicros: $t[0], inflight: $t[1], dropped: $t[2]),
        );
    }
}
