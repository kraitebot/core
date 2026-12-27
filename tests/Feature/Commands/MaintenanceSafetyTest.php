<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Kraite\Core\Database\Seeders\KraiteSeeder;
use Kraite\Core\Models\ExchangeSymbol;
use Kraite\Core\Models\Kraite;
use Kraite\Core\Models\ModelLog;
use Kraite\Core\Models\Order;
use Kraite\Core\Models\Position;
use Kraite\Core\Models\Symbol;

uses(Tests\TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    resetKraiteTestEnvironment();
    // A table must never be emptied for real here: MySQL ends the test's transaction.
    $this->emptied = 0;
    DB::connection()->beforeExecuting(function (string $sql): void {
        if (str_starts_with(mb_strtolower($sql), 'truncate')) {
            $this->emptied++;
            throw new RuntimeException('would empty a table');
        }
    });
})->afterEach(function (): void {
    app()->instance('env', 'testing');
    DB::statement('SET FOREIGN_KEY_CHECKS=1');
});

dataset('clean commands', [
    'kraite:cron-fetch-klines --clean',
    'kraite:cron-refresh-exchange-symbols --clean',
    'kraite:test-throttler-stress --count=1',
    'test:notification slow_query_detected --clean',
    'kraite:cron-conclude-symbols-direction --clean',
    'kraite:cron-create-positions --clean',
    'kraite:cron-store-accounts-balances --clean',
    'kraite:cron-sync-orders --clean',
]);

it('never empties tables on a live server', function (string $command): void {
    app()->instance('env', 'production');
    Cache::put('live-lock', 1, 60);

    try {
        $this->artisan($command)->assertFailed();
    } catch (RuntimeException) {
    }

    expect($this->emptied)->toBe(0)->and(Cache::get('live-lock'))->toBe(1);
})->with('clean commands');

it('still cleans in development and always restores the table checks', function (string $command): void {
    app()->instance('env', 'local');

    try {
        $this->artisan($command)->run();
    } catch (RuntimeException) {
    }

    expect($this->emptied)->toBe(1)
        ->and((int) DB::selectOne('SELECT @@foreign_key_checks AS checks')->checks)->toBe(1);
})->with('clean commands');

it('visits every order once when original prices are repaired', function (): void {
    $position = Position::factory()->long()->create(['total_limit_orders' => 5]);
    foreach (range(1, 5) as $i) {
        $order = Order::createForPosition(['position_id' => $position->id, 'type' => 'LIMIT', 'side' => 'BUY', 'status' => 'NEW', 'price' => '1', 'quantity' => '1']);
        DB::table('orders')->where('id', $order->id)->update(['original_price' => null, 'original_quantity' => null]);
    }
    $pages = 0;
    DB::connection()->beforeExecuting(function (string $sql) use (&$pages): void {
        if (str_contains($sql, 'original_quantity') && str_starts_with($sql, 'select') && ++$pages > 10) {
            throw new LogicException('endless');
        }
    });

    $this->artisan('kraite:backfill-original-prices --dry-run --chunk=2')->expectsOutputToContain('scanned=5')->assertSuccessful();
});

it('keeps the decisions of the operator when a live database is seeded again', function (): void {
    config(['kraite.admin_user_email' => 'owner@example.test', 'kraite.admin_user_name' => 'Owner', 'kraite.admin_user_password' => 'first', 'kraite.api.credentials.binance.api_key' => null]);
    Kraite::query()->delete();
    $seeder = new KraiteSeeder;
    $seeder->seedKraite();
    $seeder->seedAdminUser();
    $seeder->addNotificationChannels();

    $engine = Kraite::query()->find(1);
    expect($engine->allow_opening_positions)->toBeTrue()->and($engine->is_cooling_down)->toBeFalse()
        ->and($engine->notification_channels)->toBe(['pushover', 'mail']);

    $engine->forceFill(['allow_opening_positions' => false, 'is_cooling_down' => true, 'notification_channels' => ['mail'], 'binance_api_key' => 'stored'])->save();
    $admin = $seeder->seedAdminUser();
    $admin->forceFill(['password' => bcrypt('changed'), 'name' => 'Changed', 'notification_channels' => ['mail']])->save();
    $symbol = ExchangeSymbol::factory()->create(['percentage_gap_long' => 3, 'percentage_gap_short' => 4, 'limit_quantity_multipliers' => [1, 1, 1, 1]]);
    $empty = ExchangeSymbol::factory()->create(['limit_quantity_multipliers' => null]);

    $seeder->seedKraite();
    $seeder->addNotificationChannels();
    $seeder->migrateKraiteCredentials();
    $again = $seeder->seedAdminUser()->fresh();
    $seeder->updateExchangeSymbols();

    $engine = Kraite::query()->find(1);
    expect($engine->allow_opening_positions)->toBeFalse()
        ->and($engine->is_cooling_down)->toBeTrue()
        ->and($engine->notification_channels)->toBe(['mail'])
        ->and($engine->binance_api_key)->toBe('stored')
        ->and(Hash::check('changed', $again->password))->toBeTrue()
        ->and($again->name)->toBe('Changed')
        ->and($again->notification_channels)->toBe(['mail'])
        ->and((float) $symbol->fresh()->percentage_gap_long)->toBe(3.0)
        ->and($symbol->fresh()->limit_quantity_multipliers)->toBe([1, 1, 1, 1])
        ->and($empty->fresh()->limit_quantity_multipliers)->toBe([2, 2, 2, 2]);
});

it('does not replace coins that a live database already holds', function (): void {
    Symbol::factory()->create();

    (new ReflectionMethod(KraiteSeeder::class, 'seedCoreSymbolData'))->invoke(new KraiteSeeder);

    expect($this->emptied)->toBe(0)->and(Symbol::query()->count())->toBe(1);
});

it('loads the coin file into a new database', function (): void {
    Symbol::query()->delete();
    $seeder = new KraiteSeeder;
    $seeder->seedSymbols();

    (new ReflectionMethod(KraiteSeeder::class, 'seedCoreSymbolData'))->invoke($seeder);

    expect($this->emptied)->toBe(1);
});

it('turns the table checks and the change history on again when the seed breaks', function (): void {
    Symbol::query()->delete();
    (new ReflectionMethod(KraiteSeeder::class, 'seedCoreSymbolData'))->invoke(new KraiteSeeder);

    expect((int) DB::selectOne('SELECT @@foreign_key_checks AS checks')->checks)->toBe(1);

    DB::connection()->beforeExecuting(fn (string $sql) => str_contains($sql, 'indicators') ? throw new RuntimeException('broken') : null);
    try {
        (new KraiteSeeder)->run();
    } catch (RuntimeException) {
    }

    expect(ModelLog::isEnabled())->toBeTrue();
});

it('holds no literal password in the database files', function (): void {
    $folder = dirname((new ReflectionClass(KraiteSeeder::class))->getFileName(), 2);
    $found = [];
    foreach ([...glob($folder.'/migrations/*.php'), ...glob($folder.'/seeders/*.php')] as $file) {
        if (preg_match('/(bcrypt|Hash::make)\(\s*[\'"]/', (string) file_get_contents($file)) === 1) {
            $found[] = basename($file);
        }
    }

    expect($found)->toBe([]);
});
