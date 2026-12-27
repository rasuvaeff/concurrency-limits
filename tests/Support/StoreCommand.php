<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests\Support;

use Rasuvaeff\ConcurrencyLimits\Admission;
use Rasuvaeff\ConcurrencyLimits\AdmissionRequest;
use Rasuvaeff\ConcurrencyLimits\ClosedWindow;
use Rasuvaeff\ConcurrencyLimits\EstimateSnapshot;
use Rasuvaeff\ConcurrencyLimits\LimitEstimate;
use Rasuvaeff\ConcurrencyLimits\Sample;
use Rasuvaeff\ConcurrencyLimits\WindowPolicy;
use Rasuvaeff\Duration\Duration;
use Rasuvaeff\PropertyTesting\StateMachine\Command;

/**
 * One store operation, checked against {@see StoreModel}:
 * - Acquire: admitted iff live slots < enforced limit; inflight counts itself;
 * - Release: frees the slot; with a sample, closes the window exactly when the
 *   model says so, against the model's version;
 * - Advance: store time passes (single-host stores only);
 * - Publish: succeeds iff the expected version is current.
 */
final readonly class StoreCommand implements Command
{
    /**
     * @param int $value Acquire: lease µs; Release: slot pick; Advance: µs; Publish: new limit
     * @param int $share Acquire: share percent
     * @param ?bool $flag Release: null = no sample, else dropped; Publish: true = stale version
     */
    public function __construct(
        public StoreAction $action,
        public int $value,
        public ?bool $flag = null,
        public int $share = 100,
    ) {}

    #[\Override]
    public function preCondition(mixed $model): bool
    {
        \assert($model instanceof StoreModel);

        return match ($this->action) {
            StoreAction::Acquire => true,
            StoreAction::Release => $model->slots !== [],
            StoreAction::Advance => $model->canAdvance,
            StoreAction::Publish => $this->flag !== true || $model->version > 0,
        };
    }

    #[\Override]
    public function nextState(mixed $model): StoreModel
    {
        \assert($model instanceof StoreModel);

        switch ($this->action) {
            case StoreAction::Acquire:
                $live = $model->live();
                if (\count($live) >= $this->allowed($model)) {
                    return $model->with(slots: $live);
                }
                $live[$model->nextHandle] = $model->now + $this->value;

                return $model->with(slots: $live, nextHandle: $model->nextHandle + 1);

            case StoreAction::Release:
                $slots = $model->slots;
                unset($slots[$this->handle($model)]);
                if ($this->flag === null) {
                    return $model->with(slots: $slots);
                }
                $count = $model->windowCount + 1;
                $start = $model->windowStart ?? $model->now;
                if ($count >= StoreModel::WINDOW_SIZE && $model->now - $start >= $model->minDurationMicros) {
                    return $model->with(slots: $slots, resetWindow: true);
                }

                return $model->with(slots: $slots, windowCount: $count, windowStart: $start);

            case StoreAction::Advance:
                return $model->with(now: $model->now + $this->value);

            case StoreAction::Publish:
                return $this->flag === true ? $model : $model->with(limit: $this->value, version: $model->version + 1);
        }
    }

    #[\Override]
    public function run(mixed $model, mixed $system): mixed
    {
        \assert($model instanceof StoreModel);
        \assert($system instanceof StoreHarness);
        $store = $system->store;
        $name = StoreHarness::NAME;

        switch ($this->action) {
            case StoreAction::Acquire:
                $admission = $store->acquire($name, new AdmissionRequest(initialLimit: StoreModel::INITIAL_LIMIT, lease: Duration::micros($this->value), sharePercent: $this->share));
                if ($admission->token !== null) {
                    $system->tokens[$model->nextHandle] = $admission->token;
                }

                return [$admission, $store->activeCount($name)];

            case StoreAction::Release:
                $handle = $this->handle($model);
                $sample = $this->flag === null ? null : new Sample(rttMicros: 100, inflight: 1, dropped: $this->flag);
                $closed = $store->release($name, $system->tokens[$handle], $sample, new WindowPolicy(
                    size: StoreModel::WINDOW_SIZE,
                    minDuration: Duration::micros($model->minDurationMicros),
                ));
                unset($system->tokens[$handle]);

                return $closed;

            case StoreAction::Advance:
                $system->clock?->advance($this->value);

                return $store->activeCount($name);

            case StoreAction::Publish:
                return $store->publish(
                    $name,
                    $this->flag === true ? $model->version - 1 : $model->version,
                    new LimitEstimate(limit: (float) $this->value + 0.5),
                );
        }
    }

    #[\Override]
    public function postCondition(mixed $model, mixed $result): bool
    {
        \assert($model instanceof StoreModel);
        $next = $this->nextState($model);

        switch ($this->action) {
            case StoreAction::Acquire:
                \assert(\is_array($result) && $result[0] instanceof Admission);
                $admitted = \count($model->live()) < $this->allowed($model);

                return ($result[0]->token !== null) === $admitted
                    && $result[0]->limit === $model->enforced()
                    && $result[0]->allowed === $this->allowed($model)
                    && $result[0]->inflight === ($admitted ? \count($model->live()) + 1 : 0)
                    && $result[1] === \count($next->live());

            case StoreAction::Release:
                $closes = $this->flag !== null && $next->windowCount === 0;
                if (!$closes) {
                    return $result === null;
                }

                return $result instanceof ClosedWindow
                    && $result->basis->version === $model->version
                    && $result->aggregate->inflight === 1
                    && $result->aggregate->rttMicros === 100;

            case StoreAction::Advance:
                return $result === \count($next->live());

            case StoreAction::Publish:
                if ($this->flag !== true) {
                    return $result === null;
                }

                return $result instanceof EstimateSnapshot
                    && $result->version === $model->version
                    && $result->estimate?->limit() === $model->limit;
        }
    }

    #[\Override]
    public function __toString(): string
    {
        return \sprintf('%s(%d%s%s)', $this->action->name, $this->value, $this->share === 100 ? '' : ', ' . $this->share . '%', $this->flag === null ? '' : ($this->flag ? ', yes' : ', no'));
    }

    /**
     * Counted up rather than divided, so the model does not repeat the formula
     * under test.
     */
    private function allowed(StoreModel $model): int
    {
        $allowed = 1;
        while (($allowed + 1) * 100 <= $model->enforced() * $this->share) {
            ++$allowed;
        }

        return $allowed;
    }

    private function handle(StoreModel $model): int
    {
        $handles = array_keys($model->slots);

        return $handles[$this->value % \count($handles)];
    }
}
