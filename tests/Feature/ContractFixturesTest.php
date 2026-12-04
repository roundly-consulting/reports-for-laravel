<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Approvals\Enums\ApprovalRule;
use RoundlyConsulting\PackageToolkit\Enums\KeyType;
use RoundlyConsulting\Reports\Enums\Reason;
use RoundlyConsulting\Reports\Enums\Status;
use RoundlyConsulting\Reports\Events\ReportCreated;
use RoundlyConsulting\Reports\Events\ReportRejected;
use RoundlyConsulting\Reports\Events\ReportResolved;
use RoundlyConsulting\Reports\Events\ReportStatusChanged;
use RoundlyConsulting\Reports\Events\ReportThresholdReached;
use RoundlyConsulting\Reports\Facades\Reports;
use RoundlyConsulting\Reports\Models\Report;
use RoundlyConsulting\Reports\Tests\PostTestModel;
use RoundlyConsulting\Reports\Tests\UserTestModel;

/*
 * The contract fixtures the Rust twin (reports-for-rust-laravel) copies byte-identical: the reports
 * table's SQLite schema, and the vocabulary, stored rows, event sequence and error messages of a
 * fixed scenario. Ids are relative to the scenario's first report, user and post. Run with
 * REPORTS_WRITE_CONTRACT=1 to rewrite them. Only the default key types on SQLite produce them.
 */

function reportsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('REPORTS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function reportsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

/**
 * The message of the exception `$call` throws.
 */
function reportsContractError(Closure $call): string
{
    try {
        $call();
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    throw new LogicException('Expected the call to throw.');
}

beforeEach(function (): void {
    $defaults = KeyType::fromConfig('reports.key_type') === KeyType::BigInt
        && KeyType::fromConfig('reports.primary_key_type') === KeyType::BigInt;

    if (Schema::getConnection()->getDriverName() !== 'sqlite' || ! $defaults) {
        $this->markTestSkipped('The contract fixtures come from SQLite with bigint keys.');
    }
});

it('matches the schema contract fixture', function (): void {
    $tables = [];

    foreach (['reports'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    reportsContract('schema.sqlite.json', reportsContractJson($tables));
});

it('matches the wire contract fixture', function (): void {
    // Morph aliases the Rust twin's fixture models carry: `report` is the Rust Report's morph name.
    $previous = Relation::morphMap();
    Relation::morphMap([
        'UserTestModel' => UserTestModel::class,
        'PostTestModel' => PostTestModel::class,
        'report' => Report::class,
    ]);

    config()->set('reports.threshold', 2);

    $events = [];

    try {
        $ada = UserTestModel::create();
        $bob = UserTestModel::create();
        $cyd = UserTestModel::create();
        $dan = UserTestModel::create();
        $first = PostTestModel::create();
        $second = PostTestModel::create();

        $userBase = (int) $ada->getKey();
        $postBase = (int) $first->getKey();
        $reportBase = null;

        $ref = static function (?string $type, int|string|null $id) use (&$userBase, &$postBase): ?array {
            if ($type === null || $id === null) {
                return null;
            }

            $base = $type === 'PostTestModel' ? $postBase : $userBase;

            return ['type' => $type, 'id' => (int) $id - $base + 1];
        };

        $reportId = static function (Report $report) use (&$reportBase): int {
            return (int) $report->getKey() - (int) $reportBase + 1;
        };

        Event::listen(ReportCreated::class, static function (ReportCreated $event) use (&$events, &$reportBase, $reportId): void {
            $reportBase ??= (int) $event->report->getKey();
            $events[] = ['event' => 'ReportCreated', 'report' => $reportId($event->report)];
        });
        Event::listen(ReportStatusChanged::class, static function (ReportStatusChanged $event) use (&$events, $reportId): void {
            $events[] = [
                'event' => 'ReportStatusChanged',
                'report' => $reportId($event->report),
                'status_before' => $event->statusBefore->value,
                'status_now' => $event->statusNow->value,
            ];
        });
        Event::listen(ReportResolved::class, static function (ReportResolved $event) use (&$events, $reportId): void {
            $events[] = ['event' => 'ReportResolved', 'report' => $reportId($event->report)];
        });
        Event::listen(ReportRejected::class, static function (ReportRejected $event) use (&$events, $reportId): void {
            $events[] = ['event' => 'ReportRejected', 'report' => $reportId($event->report)];
        });
        Event::listen(ReportThresholdReached::class, static function (ReportThresholdReached $event) use (&$events, $ref): void {
            $events[] = [
                'event' => 'ReportThresholdReached',
                'subject' => $ref($event->subject->getMorphClass(), $event->subject->getKey()),
                'count' => $event->count,
                'threshold' => $event->threshold,
            ];
        });

        $r1 = Reports::report($first)->by($ada)->for(Reason::Spam)->because('Spam links.')->create();
        $duplicate = reportsContractError(fn () => Reports::report($first)->by($ada)->create());
        $r2 = Reports::report($first)->asGuest('guest-hash')->for('abuse')->create();
        $r3 = $bob->giveReportTo($second, 'Off topic.');

        Reports::review($r1);
        Reports::resolve($r1, $cyd, 'Removed.');
        Reports::reject($r2, null, 'No violation.');
        Reports::changeStatus($r2, Status::Pending);
        Reports::close($r1);
        $invalidTransition = reportsContractError(fn () => Reports::close($r3));

        $r4 = Reports::report($second)->by($dan)->for(Reason::Harassment)->create();
        $request = Reports::moderate($r4)->requiring([$ada, $bob, $cyd])->rule(ApprovalRule::Quorum)->quorum(2)->open();
        $alreadyOpen = reportsContractError(fn () => Reports::moderate($r4)->requiring([$ada])->open());
        $withoutActor = reportsContractError(fn () => Reports::resolve($r4));
        $rawMove = reportsContractError(fn () => Reports::changeStatus($r4, Status::Rejected));
        $notAModerator = reportsContractError(fn () => Reports::reject($r4, $dan));
        Reports::resolve($r4, $ada, 'Agreed.');
        Reports::resolve($r4, $bob, 'Spam.');
        $settled = reportsContractError(fn () => Reports::moderate($r4)->requiring([$ada])->open());

        $r5 = Reports::report($second)->by($cyd)->for(Reason::Inappropriate)->create();
        $missingModerators = reportsContractError(fn () => Reports::moderate($r3)->open());
        $unknownReason = reportsContractError(fn () => Reports::report($second)->by($ada)->for('angry')->create());
        $unsavedSubject = reportsContractError(fn () => Reports::report(new PostTestModel)->by($ada)->create());
        $unsavedReporter = reportsContractError(fn () => Reports::report($second)->by(new UserTestModel)->create());

        $recount = array_map(
            static fn (Report $row): array => [
                'subject' => $ref($row->reported_type, $row->reported_id),
                'open_reports' => (int) $row->getAttribute('open_count'),
            ],
            Report::query()
                ->open()
                ->selectRaw('reported_type, reported_id, count(*) as open_count')
                ->groupBy('reported_type', 'reported_id')
                ->orderByDesc('open_count')
                ->get()
                ->all(),
        );

        $missingWindow = reportsContractError(fn () => Reports::prune());
        $this->travel(31)->days();
        $pruned = Reports::prune(30);
        $this->travelBack();

        $messages = [];
        $users = [$ada, $bob, $cyd, $dan];

        foreach ([$r1, $r2, $r3, $r4, $r5] as $report) {
            $messages['['.$report->getKey().']'] = '['.$reportId($report).']';
        }

        foreach ($users as $user) {
            $messages['UserTestModel#'.$user->getKey().']'] = 'UserTestModel#'.((int) $user->getKey() - $userBase + 1).']';
        }

        $relative = static fn (string $message): string => strtr($message, $messages);

        $rows = array_map(
            static fn (Report $report): array => [
                'id' => $reportId($report),
                'reporter' => $ref($report->reporter_type, $report->reporter_id),
                'reported' => $ref($report->reported_type, $report->reported_id),
                'resolved_by' => $ref($report->resolved_by_type, $report->resolved_by_id),
                'status' => $report->status->value,
                'reason' => $report->reason,
                'description' => $report->description,
                'resolution_note' => $report->resolution_note,
                'guest_identifier' => $report->guest_identifier,
                'resolved' => $report->resolved_at !== null,
                'trashed' => $report->deleted_at !== null,
            ],
            Report::withTrashed()->orderBy('id')->get()->all(),
        );

        $statuses = [];

        foreach (Status::cases() as $status) {
            $statuses[$status->value] = [
                'label' => $status->label(),
                'terminal' => $status->isTerminal(),
                'transitions' => array_map(static fn (Status $to): string => $to->value, $status->allowedTransitions()),
            ];
        }

        $fixture = [
            'statuses' => $statuses,
            'open_statuses' => array_map(static fn (Status $status): string => $status->value, Status::open()),
            'reasons' => array_map(
                static fn (string $slug, string $label): array => ['slug' => $slug, 'label' => $label],
                array_keys(Reports::reasons()),
                Reports::reasons(),
            ),
            'default_reason' => Reports::defaultReason(),
            'custom_reason_label' => Reports::reasonLabel('custom-slug'),
            'moderation' => [
                'subject' => ['type' => $request->subject_type, 'id' => (int) $request->subject_id - (int) $reportBase + 1],
                'rule' => $request->rule->value,
                'quorum' => $request->quorum,
                'required_approvers' => $request->required_approvers,
                'status' => $request->fresh()?->status->value,
            ],
            'rows' => $rows,
            'events' => $events,
            'recount' => $recount,
            'pruned' => $pruned,
            'errors' => [
                'duplicate' => $relative($duplicate),
                'invalid_transition' => $relative($invalidTransition),
                'moderation_already_open' => $relative($alreadyOpen),
                'moderator_required_without_actor' => $relative($withoutActor),
                'moderator_required_raw_move' => $relative($rawMove),
                'not_a_moderator' => $relative($notAModerator),
                'moderation_settled' => $relative($settled),
                'missing_moderators' => $relative($missingModerators),
                'unknown_reason' => $unknownReason,
                'unsaved_subject' => $unsavedSubject,
                'unsaved_reporter' => $unsavedReporter,
                'missing_prune_window' => $missingWindow,
            ],
        ];
    } finally {
        Relation::morphMap($previous, false);
    }

    reportsContract('wire.json', reportsContractJson($fixture));
});
