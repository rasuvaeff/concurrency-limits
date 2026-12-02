<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests\Support;

/**
 * Runs $work in $children forked processes and waits for all of them. A child
 * that throws exits non-zero, and so does this call.
 */
final class Forks
{
    /**
     * @param \Closure(int): void $work receives the child index
     */
    public static function run(int $children, \Closure $work): void
    {
        $pids = [];

        for ($i = 0; $i < $children; ++$i) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new \RuntimeException('fork failed');
            }
            if ($pid === 0) {
                try {
                    $work($i);
                    exit(0);
                } catch (\Throwable $e) {
                    fwrite(STDERR, $e->getMessage() . "\n");
                    exit(1);
                }
            }
            $pids[] = $pid;
        }

        $failed = 0;
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
            if (!pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
                ++$failed;
            }
        }

        if ($failed > 0) {
            throw new \RuntimeException(\sprintf('%d of %d children failed', $failed, $children));
        }
    }
}
