<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests\Support;

use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\StateMachine\CommandSequence;

final class StoreCommandGenerators
{
    /**
     * @param bool $canAdvance false for stores on a clock the test cannot move (Redis)
     * @param bool $swarm each sequence uses a random non-empty subset of the actions; the
     *        sequence may then be empty (a subset of guarded actions never applies)
     */
    public static function sequence(bool $canAdvance, int $minDurationMicros, int $maxLength = 40, bool $swarm = false): ArbitraryInterface
    {
        $commands = [
            Gen::map(
                Gen::tuple(
                    Gen::frequency([[3, Gen::constant(60_000_000)], [1, Gen::intBetween(1, 2_000)]]),
                    Gen::frequency([[1, Gen::constant(100)], [1, Gen::intBetween(1, 100)]]),
                ),
                static fn(array $request): StoreCommand => new StoreCommand(StoreAction::Acquire, $canAdvance ? $request[0] : 60_000_000, share: $request[1]),
            ),
            Gen::map(
                Gen::tuple(Gen::intBetween(0, 50), Gen::frequency([[1, Gen::constant(null)], [2, Gen::constant(value: false)], [1, Gen::constant(value: true)]])),
                static fn(array $pick): StoreCommand => new StoreCommand(StoreAction::Release, $pick[0], $pick[1]),
            ),
            Gen::map(
                Gen::tuple(Gen::intBetween(1, 12), Gen::bool()),
                static fn(array $publish): StoreCommand => new StoreCommand(StoreAction::Publish, $publish[0], $publish[1]),
            ),
        ];

        if ($canAdvance) {
            $commands[] = Gen::map(
                Gen::intBetween(1, 1_500),
                static fn(int $micros): StoreCommand => new StoreCommand(StoreAction::Advance, $micros),
            );
        }

        $sequence = Gen::commands(
            new StoreModel(canAdvance: $canAdvance, minDurationMicros: $minDurationMicros),
            $commands,
            minLength: $swarm ? 0 : 1,
            maxLength: $maxLength,
        );

        return $swarm ? Gen::swarm($sequence) : $sequence;
    }

    public static function finalModel(CommandSequence $sequence): StoreModel
    {
        $model = $sequence->initialModel;
        \assert($model instanceof StoreModel);

        foreach ($sequence->commands as $command) {
            \assert($command instanceof StoreCommand);
            $model = $command->nextState($model);
        }

        return $model;
    }
}
