<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests\Redis;

use Predis\Response\ServerException;
use Rasuvaeff\ConcurrencyLimits\Redis\PredisScriptRunner;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\RecordingPredisClient;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(PredisScriptRunner::class)]
final class PredisScriptRunnerTest
{
    public function sendsEvalShaFirst(): void
    {
        $client = $this->client(['ok']);

        Assert::same((new PredisScriptRunner($client))->run('return 1', ['k'], [5]), 'ok');
        Assert::same($client->sent, [['EVALSHA', [sha1('return 1'), 1, 'k', 5]]]);
    }

    public function fallsBackToEvalOnNoScript(): void
    {
        $client = $this->client([new ServerException('NOSCRIPT No matching script'), 'ok']);

        Assert::same((new PredisScriptRunner($client))->run('return 1', ['k'], [5]), 'ok');
        Assert::same($client->sent, [
            ['EVALSHA', [sha1('return 1'), 1, 'k', 5]],
            ['EVAL', ['return 1', 1, 'k', 5]],
        ]);
    }

    /**
     * A script that failed after writing must not run a second time via EVAL.
     */
    public function otherErrorsPropagateWithoutRerun(): void
    {
        $error = new ServerException('ERR boom');
        $client = $this->client([$error, 'never']);

        try {
            (new PredisScriptRunner($client))->run('return 1', [], []);
            Assert::true(actual: false, message: 'error swallowed');
        } catch (ServerException $e) {
            Assert::same($e, $error);
        }

        Assert::same(\count($client->sent), 1);
    }

    /**
     * @param list<mixed> $replies
     */
    private function client(array $replies): RecordingPredisClient
    {
        return new RecordingPredisClient($replies);
    }
}
