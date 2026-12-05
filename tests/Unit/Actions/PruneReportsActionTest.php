<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use RoundlyConsulting\PackageToolkit\Exceptions\InvalidConfigurationException;
use RoundlyConsulting\Reports\Actions\PruneReportsAction;
use RoundlyConsulting\Reports\Exceptions\MissingPruneWindowException;
use RoundlyConsulting\Reports\Exceptions\ReportsException;
use RoundlyConsulting\Reports\Models\Report;

beforeEach(function (): void {
    Carbon::setTestNow('2026-06-18 20:00:00');
    $this->action = app(PruneReportsAction::class);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('soft-deletes only terminal reports older than the window', function (): void {
    $resolved = Report::factory()->resolved()->create(['created_at' => Carbon::now()->subDays(40)]);
    $rejected = Report::factory()->rejected()->create(['created_at' => Carbon::now()->subDays(40)]);
    $closed = Report::factory()->closed()->create(['created_at' => Carbon::now()->subDays(40)]);
    $open = Report::factory()->pending()->create(['created_at' => Carbon::now()->subDays(40)]);
    $recent = Report::factory()->resolved()->create(['created_at' => Carbon::now()->subDays(5)]);

    expect($this->action->execute(30))->toBe(3)
        ->and(Report::query()->pluck('id')->all())->toEqualCanonicalizing([$open->id, $recent->id])
        ->and(Report::onlyTrashed()->pluck('id')->all())->toEqualCanonicalizing([$resolved->id, $rejected->id, $closed->id]);
});

it('deletes permanently with force', function (): void {
    $old = Report::factory()->rejected()->create(['created_at' => Carbon::now()->subDays(40)]);

    expect($this->action->execute(30, force: true))->toBe(1)
        ->and(Report::withTrashed()->find($old->getKey()))->toBeNull();
});

it('falls back to the configured window', function (): void {
    config()->set('reports.prune_after_days', 10);
    Report::factory()->closed()->create(['created_at' => Carbon::now()->subDays(20)]);

    expect($this->action->execute())->toBe(1);
});

it('throws a reports exception without a window', function (): void {
    config()->set('reports.prune_after_days', null);

    expect(fn () => $this->action->execute())
        ->toThrow(MissingPruneWindowException::class, 'reports.prune_after_days is not configured')
        ->and(MissingPruneWindowException::make())->toBeInstanceOf(ReportsException::class);
});

it('refuses a configured window that is not a whole number of days', function (): void {
    config()->set('reports.prune_after_days', 'ten');

    $this->action->execute();
})->throws(InvalidConfigurationException::class, 'reports.prune_after_days');

it('prunes nothing for a window reaching past what a database can store', function (): void {
    $old = Report::factory()->resolved()->create(['created_at' => Carbon::now()->subDays(40)]);

    // Thousands of years back: PostgreSQL and MySQL refuse to bind such a cutoff, and SQLite
    // compares its `-6189-…` text as older than nothing. Nothing is older, so nothing goes.
    expect($this->action->execute(3_000_000))->toBe(0)
        ->and($this->action->execute(PHP_INT_MAX, force: true))->toBe(0)
        ->and(Report::query()->pluck('id')->all())->toBe([$old->id]);
});
