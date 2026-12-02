<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests\Support;

use Predis\Client;
use Predis\Command\CommandInterface;

/**
 * @internal
 */
final class RecordingPredisClient extends Client
{
    /** @var list<array{string, array<array-key, mixed>}> */
    public array $sent = [];

    /**
     * @param list<mixed> $replies
     */
    public function __construct(
        private array $replies,
    ) {
        parent::__construct();
    }

    #[\Override]
    public function executeCommand(CommandInterface $command): mixed
    {
        $this->sent[] = [$command->getId(), $command->getArguments()];
        $reply = array_shift($this->replies);

        if ($reply instanceof \Throwable) {
            throw $reply;
        }

        return $reply;
    }
}
