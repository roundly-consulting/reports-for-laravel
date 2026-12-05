<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use RoundlyConsulting\Approvals\Events\ApprovalRoundOpened;
use RoundlyConsulting\Approvals\Models\ApprovalRequest;
use RoundlyConsulting\Reports\Exceptions\ModerationNotAllowedException;
use RoundlyConsulting\Reports\Facades\Reports;
use RoundlyConsulting\Reports\Models\Report;
use RoundlyConsulting\Reports\Tests\UserTestModel;

/**
 * Approvals' `ApprovalRoundOpened` is `ShouldDispatchAfterCommit`: a listener failing on it
 * runs once the moderation round is stored. It is reported, never thrown, so a caller does
 * not retry an open that already happened.
 */
it('never fails an opened moderation when a round listener fails after the commit', function (): void {
    Exceptions::fake();
    Event::listen(ApprovalRoundOpened::class, function (): void {
        throw new RuntimeException('notifying the moderators failed');
    });
    $report = Report::factory()->pending()->create();
    $moderator = UserTestModel::create();

    $request = Reports::moderate($report)->requiring([$moderator])->open();

    expect($request)->toBeInstanceOf(ApprovalRequest::class)
        ->and($request->exists)->toBeTrue()
        ->and($report->isUnderModeration())->toBeTrue();
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'notifying the moderators failed');

    expect(fn () => Reports::moderate($report)->requiring([$moderator])->open())
        ->toThrow(ModerationNotAllowedException::class);
});
