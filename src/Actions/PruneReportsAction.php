<?php

declare(strict_types=1);

namespace RoundlyConsulting\Reports\Actions;

use Illuminate\Support\Carbon;
use RoundlyConsulting\Reports\Enums\Status;
use RoundlyConsulting\Reports\Exceptions\MissingPruneWindowException;
use RoundlyConsulting\Reports\Support\ReportModel;
use RoundlyConsulting\Reports\Support\ReportsConfig;

/**
 * Deletes terminal (resolved / rejected / closed) reports created before the cutoff.
 * Soft-deletes by default; `$force` deletes permanently.
 */
final class PruneReportsAction
{
    /** The earliest year MySQL stores in a date-time column. */
    private const int EARLIEST_YEAR = 1000;

    /**
     * @param  int|null  $days  the age cutoff in days; `reports.prune_after_days` when null
     * @return int the number of reports pruned
     *
     * @throws MissingPruneWindowException when neither `$days` nor the config is set
     */
    public function execute(?int $days = null, bool $force = false): int
    {
        $days ??= ReportsConfig::pruneAfterDays();

        if ($days === null) {
            throw MissingPruneWindowException::make();
        }

        $now = Carbon::now();

        // A window reaching before MySQL's earliest date: PostgreSQL and MySQL refuse to bind
        // such a cutoff, and SQLite compares a negative year as older than every row. Nothing
        // stored is older, so nothing is pruned.
        if ($days >= (int) Carbon::create(self::EARLIEST_YEAR)->diffInDays($now, absolute: true)) {
            return 0;
        }

        $query = ReportModel::query()
            ->whereIn('status', $this->terminalStatuses())
            ->where('created_at', '<', $now->copy()->subDays($days));

        return $force
            ? (int) $query->forceDelete()
            : (int) $query->delete();
    }

    /**
     * @return list<string>
     */
    private function terminalStatuses(): array
    {
        return [
            Status::Resolved->value,
            Status::Rejected->value,
            Status::Closed->value,
        ];
    }
}
