<?php

declare(strict_types=1);

use RoundlyConsulting\Approvals\Enums\ApprovalStatus;
use RoundlyConsulting\Reports\Enums\Status;
use RoundlyConsulting\Reports\Exceptions\ModeratorRequiredException;
use RoundlyConsulting\Reports\Facades\Reports;
use RoundlyConsulting\Reports\Models\Report;
use RoundlyConsulting\Reports\Tests\UserTestModel;

/**
 * A moderation request opened after resolve(), reject() or changeStatus() looked
 * (chat review 2026-12-15): the move is checked again under the report's row lock, so
 * the request still holds the report for its moderators. The race is replayed by
 * opening the request when the move re-reads the row.
 */
function opensModerationOnTheLockedRead(Report $report, UserTestModel $moderator): void
{
    $armed = true;

    Report::retrieved(function (Report $read) use (&$armed, $report, $moderator): void {
        if (! $armed || ! $read->is($report)) {
            return;
        }

        $armed = false;
        Reports::moderate($report)->requiring([$moderator])->open();
    });
}

beforeEach(function (): void {
    $this->moderator = UserTestModel::create();
    $this->outsider = UserTestModel::create();
    $this->report = Report::factory()->pending()->create();
    opensModerationOnTheLockedRead($this->report, $this->moderator);
});

it('refuses to settle a report whose moderation opened meanwhile', function (string $call): void {
    $settle = match ($call) {
        'resolve' => fn () => Reports::resolve($this->report, $this->outsider, 'Removed.'),
        'reject' => fn () => Reports::reject($this->report, $this->outsider, 'Fine.'),
        'close' => fn () => Reports::changeStatus($this->report, Status::Closed),
    };

    expect($settle)->toThrow(ModeratorRequiredException::class);

    $stored = $this->report->fresh();
    expect($stored?->status)->toBe(Status::Pending)
        ->and($stored?->resolved_at)->toBeNull()
        ->and($stored?->approvalRequests()->first()?->status)->toBe(ApprovalStatus::Pending);
})->with(['resolve', 'reject', 'close']);

it('routes a moderator decision made meanwhile through the moderation request', function (): void {
    $resolved = Reports::resolve($this->report, $this->moderator, 'Removed.');

    expect($resolved->status)->toBe(Status::Resolved)
        ->and($resolved->approvalRequests()->first()?->status)->toBe(ApprovalStatus::Approved);
});
