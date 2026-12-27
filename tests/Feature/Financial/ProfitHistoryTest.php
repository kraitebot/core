<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Kraite\Core\Commands\Cronjobs\SyncAccountIncomesCommand;
use Kraite\Core\Jobs\Atomic\Position\Binance\FetchAccountPositionsPnlJob;
use Kraite\Core\Jobs\Atomic\Position\Bitget\FetchAccountPositionsPnlJob as BitgetFetchAccountPositionsPnlJob;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\ApiSystem;
use Kraite\Core\Models\Position;
use Kraite\Core\Support\Financial\FleetFinancials;
use Kraite\Core\Support\Financial\Window;

uses(Tests\TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    resetKraiteTestEnvironment();
    $this->travelTo(CarbonImmutable::parse('2026-07-20 12:00:00'));
    $this->binance = ApiSystem::factory()->exchange()->create(['canonical' => 'binance']);
    $this->withKeys = ['api_system_id' => $this->binance->id, 'binance_api_key' => 'key', 'binance_api_secret' => 'secret'];
    $this->account = Account::factory()->create($this->withKeys);
    $this->closed = fn (string $opened, string $closed, array $attributes = []): Position => Position::factory()->long()->create([
        'account_id' => $this->account->id,
        'parsed_trading_pair' => 'APEUSDT',
        'status' => 'closed',
        'opened_at' => $opened,
        'closed_at' => $closed,
        'pnl' => null,
        ...$attributes,
    ]);
    $this->sync = fn (Closure $page): SyncAccountIncomesCommand => new class($page) extends SyncAccountIncomesCommand
    {
        public function __construct(private readonly Closure $page)
        {
            parent::__construct();
        }

        protected function fetchIncomePage(Account $account, int $startTime, int $endTime): array
        {
            return ($this->page)($account, $startTime);
        }
    };
});

function income(int $id, int $time, string $type = 'COMMISSION', string $symbol = 'APEUSDT'): array
{
    return ['tranId' => (string) $id, 'incomeType' => $type, 'symbol' => $symbol, 'income' => '1', 'asset' => 'USDT', 'time' => $time];
}

it('counts results, not profit targets, in the public figures', function (): void {
    foreach ([['2026-07-01 10:00', 5], ['2026-07-02 10:00', -3], ['2026-07-02 11:00', 1], ['2026-07-03 10:00', 0], ['2026-07-04 10:00', null]] as [$day, $pnl]) {
        ($this->closed)($day, $day, ['pnl' => $pnl, 'profit_percentage' => 0.36]);
    }
    $window = Window::between(CarbonImmutable::parse('2026-07-01'), CarbonImmutable::parse('2026-07-31'));
    $fleet = new FleetFinancials(collect());

    expect($fleet->winRate($window)['count'])->toBe(3)
        ->and(round($fleet->winRate($window)['win_rate_pct'], 2))->toBe(66.67)
        ->and($fleet->daysInProfit($window))->toBe(['green' => 1, 'observed' => 3]);
});

it('leaves a trace when the profit history of an account cannot be read', function (): void {
    $other = Account::factory()->create($this->withKeys);
    Log::spy();
    $command = ($this->sync)(fn (Account $account): array => $account->is($this->account)
        ? throw new RuntimeException('key revoked')
        : [income(1, now()->getTimestampMs())]);
    $command->setLaravel(app());

    $command->run(new Symfony\Component\Console\Input\ArrayInput([]), new Symfony\Component\Console\Output\NullOutput);

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context['account_id'] === $this->account->id && $context['exception'] === RuntimeException::class);
    expect(DB::table('account_incomes')->pluck('account_id')->all())->toBe([$other->id]);
});

it('stores all records of one moment when a page ends between them', function (int $sameMoment): void {
    $start = now()->subDay()->getTimestampMs();
    $records = array_map(fn (int $i): array => income($i, $start + min($i, 999)), range(1, 998 + $sameMoment));
    $calls = 0;
    $command = ($this->sync)(function (Account $account, int $from) use ($records, &$calls): array {
        $calls++;

        return array_slice(array_values(array_filter($records, fn (array $record): bool => $record['time'] >= $from)), 0, 1000);
    });

    (new ReflectionMethod($command, 'syncAccount'))->invoke($command, $this->account);

    expect(DB::table('account_incomes')->count())->toBe(998 + $sameMoment)
        ->and($calls)->toBeLessThanOrEqual(3);
})->with([2, 5]);

it('keeps a first import open until every page has been read, and continues where it stopped', function (): void {
    $start = now()->subDays(50)->getTimestampMs();
    $time = fn (int $id): int => $start + $id * 60_000;
    $starts = [];
    $command = ($this->sync)(function (Account $account, int $from) use ($start, $time, &$starts): array {
        $starts[] = $from;
        $first = max(0, (int) ceil(($from - $start) / 60_000));

        return $first > 40_500 ? [] : array_map(fn (int $id): array => income($id, $time($id)), range($first, min(40_500, $first + 999)));
    });
    $sync = new ReflectionMethod($command, 'syncAccount');

    $sync->invoke($command, $this->account);

    expect($starts)->toHaveCount(40)
        ->and($this->account->fresh()->incomes_synced_from)->toBeNull()
        ->and(DB::table('account_incomes')->count())->toBeLessThan(40_501);

    $starts = [];
    $sync->invoke($command, $this->account->fresh());

    expect($starts[0])->toBeGreaterThan($time(39_000))
        ->and(DB::table('account_incomes')->count())->toBe(40_501)
        ->and($this->account->fresh()->incomes_synced_from->toDateString())->toBe('2026-04-20');
});

it('never declares a first import complete on an answer it cannot read', function (string $body): void {
    Kraite\Core\Models\Kraite::query()->updateOrCreate(['id' => 1], ['email' => 'admin@example.test']);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response($body)]);
    $command = new SyncAccountIncomesCommand;

    expect(fn () => (new ReflectionMethod($command, 'syncAccount'))->invoke($command, $this->account))
        ->toThrow(UnexpectedValueException::class, 'binance did not return a readable income history.')
        ->and($this->account->fresh()->incomes_synced_from)->toBeNull();
})->with(['cut off' => '[{"tranId":1', 'empty' => '', 'an error object' => '{"code":-1000,"msg":"unknown"}']);

it('reads the profit history of real Binance accounts with keys only', function (): void {
    foreach ([
        ['name' => 'Connection test for account '.$this->account->id],
        ['name' => 'Registration connectivity test'],
        ['binance_api_key' => null],
        ['binance_api_secret' => null],
        ['api_system_id' => ApiSystem::factory()->exchange()->create(['canonical' => 'bitget'])->id],
    ] as $skipped) {
        Account::factory()->create([...$this->withKeys, ...$skipped]);
    }
    $paused = Account::factory()->create([...$this->withKeys, 'is_active' => false]);
    $asked = [];
    $command = ($this->sync)(function (Account $account) use (&$asked): array {
        $asked[] = $account->id;

        return [];
    });
    $command->setLaravel(app());

    $command->run(new Symfony\Component\Console\Input\ArrayInput([]), new Symfony\Component\Console\Output\NullOutput);

    expect($asked)->toBe([$this->account->id, $paused->id]);
});

it('ends the walk when one moment fills whole pages', function (): void {
    $time = now()->subDay()->getTimestampMs();
    $calls = 0;
    $command = ($this->sync)(function (Account $account, int $from) use ($time, &$calls): array {
        $calls++;

        return $from <= $time ? array_map(fn (int $i): array => income($i, $time), range(1, 1000)) : [];
    });

    (new ReflectionMethod($command, 'syncAccount'))->invoke($command, $this->account);

    expect($calls)->toBe(3)->and(DB::table('account_incomes')->count())->toBe(1000);
});

it('stores a transfer without a coin once', function (): void {
    $transfer = income(7, now()->subMinutes(5)->getTimestampMs(), 'TRANSFER', '');
    $command = ($this->sync)(fn (): array => [$transfer]);

    (new ReflectionMethod($command, 'syncAccount'))->invoke($command, $this->account);
    (new ReflectionMethod($command, 'syncAccount'))->invoke($command, $this->account->fresh());

    expect(DB::table('account_incomes')->count())->toBe(1);
});

it('cleans up transfers that were stored twice and refuses new ones', function (): void {
    // Changing a column ends the test's transaction, so the next test starts
    // from a fresh database.
    RefreshDatabaseState::$migrated = false;
    $migration = require dirname((new ReflectionClass(SyncAccountIncomesCommand::class))->getFileName(), 4).'/database/migrations/2026_12_27_000000_deduplicate_account_incomes_without_symbol.php';
    $migration->down();
    $row = fn (int $account, string $id, ?string $symbol, string $type = 'TRANSFER'): array => [
        'account_id' => $account, 'tran_id' => $id, 'income_type' => $type, 'symbol' => $symbol, 'income' => '5', 'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ];
    $other = Account::factory()->create()->id;
    DB::table('account_incomes')->insert([
        $row($this->account->id, '1', null), $row($this->account->id, '1', null), $row($this->account->id, '1', null),
        $row($this->account->id, '1', null, 'COIN_SWAP'), $row($this->account->id, '1', 'APEUSDT'), $row($this->account->id, '2', null), $row($other, '1', null),
    ]);

    $migration->up();
    $migration->up();

    expect(DB::table('account_incomes')->count())->toBe(5)
        ->and(DB::table('account_incomes')->whereNull('symbol')->count())->toBe(0)
        ->and(DB::table('account_incomes')->where('symbol', 'APEUSDT')->count())->toBe(1)
        ->and(fn () => DB::table('account_incomes')->insert($row($other, '3', null)))->toThrow(QueryException::class, 'cannot be null');
});

it('counts the opening fee of the next position once', function (): void {
    $first = ($this->closed)('2026-07-01 10:00:00', '2026-07-01 11:00:00', ['created_at' => '2026-07-01 09:59:50']);
    $second = ($this->closed)('2026-07-01 11:03:00', '2026-07-01 12:00:00', ['created_at' => '2026-07-01 11:02:50']);
    ($this->closed)('2026-07-01 11:01:00', '2026-07-01 11:01:30', ['parsed_trading_pair' => 'DOGEUSDT', 'created_at' => '2026-07-01 11:01:00', 'pnl' => 1]);
    $entries = [
        ['REALIZED_PNL', '2026-07-01 11:00:00', '10'], ['COMMISSION', '2026-07-01 11:02:00', '-1'],
        ['COMMISSION', '2026-07-01 11:03:00', '-2'], ['REALIZED_PNL', '2026-07-01 12:00:00', '20'], ['COMMISSION', '2026-07-01 12:04:00', '-3'],
    ];
    $job = new class($this->account->id, $entries) extends FetchAccountPositionsPnlJob
    {
        public function __construct(int $accountId, private readonly array $entries)
        {
            parent::__construct($accountId);
        }

        protected function queryIncomeFromExchange(string $symbol, string $incomeType, int $startTime, int $endTime): array
        {
            return array_values(array_map(fn (array $entry): array => ['income' => $entry[2]], array_filter($this->entries, function (array $entry) use ($incomeType, $startTime, $endTime): bool {
                $time = CarbonImmutable::parse($entry[1])->getTimestampMs();

                return $entry[0] === $incomeType && $time >= $startTime && $time <= $endTime;
            })));
        }
    };

    expect((float) $job->fetchNetPnlForPosition($first))->toBe(9.0)
        ->and((float) $job->fetchNetPnlForPosition($second))->toBe(15.0);
});

it('gives each Bitget position its own exchange record', function (array $order): void {
    $first = ($this->closed)('2026-07-01 10:00:00', '2026-07-01 11:00:00');
    $second = ($this->closed)('2026-07-01 11:00:00', '2026-07-01 12:00:00');
    $record = fn (string $from, string $to, string $profit): array => [
        'symbol' => 'APEUSDT', 'holdSide' => 'long', 'netProfit' => $profit,
        'ctime' => (string) CarbonImmutable::parse($from)->getTimestampMs(), 'utime' => (string) CarbonImmutable::parse($to)->getTimestampMs(),
    ];
    $records = [$record('2026-07-01 11:00:00', '2026-07-01 12:00:01', '20'), $record('2026-07-01 10:00:00', '2026-07-01 11:00:01', '10')];
    $job = new class($this->account->id, array_map(fn (int $i): array => $records[$i], $order)) extends BitgetFetchAccountPositionsPnlJob
    {
        public function __construct(int $accountId, private readonly array $records)
        {
            parent::__construct($accountId);
        }

        protected function queryHistoryFromExchange(int $startTime, int $endTime): array
        {
            return $this->records;
        }
    };

    $job->computeApiable();

    expect($first->fresh()->pnl === null ? null : (float) $first->fresh()->pnl)->toBe(in_array(1, $order, true) ? 10.0 : null)
        ->and((float) $second->fresh()->pnl)->toBe(20.0);
})->with([[[0, 1]], [[1, 0]], [[0]]]);
