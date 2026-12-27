<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests;

use Rasuvaeff\ConcurrencyLimits\AdmissionRequest;
use Rasuvaeff\Duration\Duration;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(AdmissionRequest::class)]
final class AdmissionRequestTest
{
    public function asksForTheWholeLimitByDefault(): void
    {
        $request = new AdmissionRequest(initialLimit: 1, lease: Duration::micros(1));

        Assert::same($request->initialLimit, 1);
        Assert::same($request->lease->toMicros(), 1);
        Assert::same($request->sharePercent, 100);
    }

    #[DataProvider('allowedProvider')]
    public function roundsTheShareDownToAtLeastOne(int $limit, int $share, int $expected): void
    {
        Assert::same($this->request($share)->allowed($limit), $expected);
    }

    public static function allowedProvider(): iterable
    {
        yield 'limit of one leaves no reserve' => [1, 1, 1];
        yield 'below one slot' => [10, 5, 1];
        yield 'rounded down' => [21, 50, 10];
        yield 'exact where floats are not' => [100, 29, 29];
        yield 'above a hundred' => [257, 60, 154];
        yield 'whole limit' => [257, 100, 257];
        yield 'no overflow' => [\PHP_INT_MAX, 100, \PHP_INT_MAX];
        yield 'no overflow with a share' => [\PHP_INT_MAX, 50, intdiv(\PHP_INT_MAX, 2)];
    }

    /**
     * The definition of a rounded-down share, a ceiling within the limit, and
     * never less for a larger share: a call is not rejected where a less
     * important one would get in.
     */
    #[Property(runs: 300)]
    public function shareIsAMonotonicCeiling(int $limit, int $share, int $more): void
    {
        $allowed = $this->request($share)->allowed($limit);

        Assert::true($allowed >= 1 && $allowed <= $limit);
        Assert::true($allowed === 1 || $allowed * 100 <= $limit * $share);
        Assert::true(($allowed + 1) * 100 > $limit * $share);
        Assert::true($this->request(min(100, $share + $more))->allowed($limit) >= $allowed);

        Classify::cover($allowed > 1, 'more than the floor', 40.0);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function shareIsAMonotonicCeilingGenerators(): array
    {
        return [
            'limit' => Gen::intBetween(1, 5_000),
            'share' => Gen::intBetween(1, 100),
            'more' => Gen::intBetween(0, 99),
        ];
    }

    #[DataProvider('invalidShareProvider')]
    public function rejectsAShareOutsideOneToHundred(int $share): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Share percent must be between 1 and 100');

        $this->request($share);
    }

    public static function invalidShareProvider(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'above hundred' => [101];
    }

    public function rejectsAnInitialLimitBelowOne(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Initial limit must be greater than or equal to 1');

        new AdmissionRequest(initialLimit: 0, lease: Duration::seconds(1));
    }

    public function rejectsAZeroLease(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Lease must be greater than zero');

        new AdmissionRequest(initialLimit: 1, lease: Duration::zero());
    }

    private function request(int $share): AdmissionRequest
    {
        return new AdmissionRequest(initialLimit: 1, lease: Duration::seconds(1), sharePercent: $share);
    }
}
