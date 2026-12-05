<?php

declare(strict_types=1);

namespace RoundlyConsulting\Reports\Support;

use Closure;
use Illuminate\Database\Connection;
use Throwable;

/**
 * A transaction whose after-commit work may fail — approvals' `ApprovalRoundOpened`, fired
 * for a moderation round, is `ShouldDispatchAfterCommit`, and its listeners run once the
 * commit is through. Laravel throws such a failure out of `transaction()` although the
 * data is stored, so a caller would retry a write that already happened and skip everything
 * after it. Here the failure is reported and the committed value returned.
 *
 * A marker registered first in the transaction tells the two apart: after-commit callbacks
 * run in order, so it has run whenever a later one failed, and never when the commit itself
 * did. Inside a host's transaction nothing runs until the host commits, so nothing changes.
 *
 * @internal
 */
final class CommittedTransaction
{
    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @param  positive-int  $attempts  runs again from the start on a deadlock, up to this many times
     * @return TResult
     */
    public static function run(Connection $connection, Closure $work, int $attempts = 1): mixed
    {
        $committed = false;
        $result = null;

        try {
            return $connection->transaction(function () use ($connection, $work, &$committed, &$result): mixed {
                $connection->afterCommit(function () use (&$committed): void {
                    $committed = true;
                });

                return $result = $work();
            }, $attempts);
        } catch (Throwable $exception) {
            if (! $committed) {
                throw $exception;
            }

            report($exception);

            return $result;
        }
    }
}
