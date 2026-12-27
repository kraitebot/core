<?php

declare(strict_types=1);

use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Kraite\Core\Concerns\ValidatesAttributes;
use Kraite\Core\Listeners\NotificationLogListener;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\ApiRequestLog;
use Kraite\Core\Models\ApiSystem;
use Kraite\Core\Models\AppPushDevice;
use Kraite\Core\Models\Candle;
use Kraite\Core\Models\ExchangeSymbol;
use Kraite\Core\Models\Kraite;
use Kraite\Core\Models\ModelLog;
use Kraite\Core\Models\NotificationLog;
use Kraite\Core\Models\User;
use Kraite\Core\Support\ApiClients\REST\BinanceApiClient;
use Kraite\Core\Support\Notifications\ExpoPushGateway;
use Kraite\Core\Support\ValueObjects\ApiProperties;
use Kraite\Core\Support\ValueObjects\ApiRequest;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage as SymfonySentMessage;
use Symfony\Component\Mime\Email;

uses(Tests\TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    resetKraiteTestEnvironment();
    config(['kraite.freeze.marker_path' => sys_get_temp_dir().'/kraite-freeze-'.uniqid()]);
    Http::preventStrayRequests();
});

it('keeps the notification choices of a user whose mail bounces', function (): void {
    config(['services.telegram-bot-api.token' => null]);
    $user = User::factory()->create(['notification_channels' => ['mail', 'pushover'], 'pushover_key' => 'user-key']);
    $before = $user->fresh()->getRawOriginal('notification_channels');
    $log = NotificationLog::factory()->mail()->create(['recipient' => $user->email]);

    $log->update(['status' => 'soft bounced']);

    expect($user->fresh()->getRawOriginal('notification_channels'))->toBe($before)
        ->and($user->fresh()->behaviours['should_announce_bounced_email'])->toBeTrue();
});

it('reads the mail provider data from a sent mail', function (bool $wrapped): void {
    $mail = (new Email)->from('a@example.test')->to('b@example.test')->text('plain')->html('<p>html</p>');
    $mail->getHeaders()->addTextHeader('X-Zepto-Response', '{"request_id":"r-1"}');
    $mail->getHeaders()->addTextHeader('X-Zepto-Request-Headers', '{"Accept":"json"}');
    $sent = new SymfonySentMessage($mail, Envelope::create($mail));
    $response = $wrapped ? new SentMessage($sent) : $sent;
    $listener = app(NotificationLogListener::class);
    $read = fn (string $method, mixed ...$arguments): mixed => (new ReflectionMethod($listener, $method))->invoke($listener, $response, ...$arguments);

    expect($read('extractGatewayResponse'))->toBe(['request_id' => 'r-1'])
        ->and($read('extractHttpHeadersSent'))->toBe(['Accept' => 'json'])
        ->and($read('extractRawEmailContent', 'mail'))->toBe('<p>html</p>')
        ->and($read('extractRawEmailContent', 'pushover'))->toBeNull();
})->with(['wrapped by Laravel' => true, 'from the transport' => false]);

it('never logs the bot token when a Telegram welcome fails', function (string $who): void {
    config(['services.telegram-bot-api.token' => '123456:secret-bot-token']);
    Http::fake(fn (Request $request) => throw new ConnectionException('cURL error 28: timed out for '.$request->url()));
    Log::spy();

    $who === 'user'
        ? User::factory()->create(['telegram_chat_id' => '42'])
        : Kraite::query()->updateOrCreate(['id' => 1], ['email' => 'admin@example.test', 'admin_telegram_chat_id' => '42']);

    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context): bool => str_contains($message, 'Telegram welcome')
            && str_contains(json_encode($context), 'cURL error 28')
            && ! str_contains(json_encode($context), 'secret-bot-token'),
    );
})->with(['user', 'admin']);

it('logs a Telegram welcome that Telegram refuses', function (): void {
    config(['services.telegram-bot-api.token' => '123456:secret-bot-token']);
    Http::fake(['*' => Http::response(['ok' => false, 'description' => 'Forbidden: bot was blocked by the user'], 403)]);
    Log::spy();

    User::factory()->create(['telegram_chat_id' => '42']);

    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context): bool => str_contains($message, 'Telegram welcome')
            && str_contains(json_encode($context), '403'),
    );
});

it('records that an exchange key changed without storing the key', function (): void {
    $account = Account::factory()->create(['binance_api_key' => 'old-key']);
    $oldCipher = $account->getRawOriginal('binance_api_key');

    $account->update(['binance_api_key' => 'new-key']);

    $logs = ModelLog::query()->where('loggable_type', Account::class)->where('attribute_name', 'binance_api_key')->get();
    $stored = $logs->map(fn (ModelLog $log): string => $log->previous_value.$log->new_value.$log->message)->implode('');

    expect($logs->where('event_type', 'attribute_changed'))->toHaveCount(1)
        ->and($stored)->not->toContain($oldCipher)
        ->not->toContain($account->getRawOriginal('binance_api_key'))
        ->and($logs->last()->new_value)->toBe('[masked]');
});

it('stores a failed request without its signature', function (): void {
    $system = ApiSystem::factory()->exchange()->create(['canonical' => 'binance', 'recvwindow_margin' => 5000]);
    Kraite::query()->updateOrCreate(['id' => 1], ['email' => 'admin@example.test']);
    Http::fake(fn (Request $request) => throw new ConnectionException('cURL error 28: timed out for '.$request->url()));

    $failed = false;
    try {
        (new BinanceApiClient(['url' => 'https://binance.test', 'api_key' => 'key', 'api_secret' => 'secret']))
            ->signRequest(ApiRequest::make('GET', '/fapi/v3/account', ApiProperties::make(['options' => ['symbol' => 'BTCUSDT']])));
    } catch (Throwable) {
        $failed = true;
    }

    $message = ApiRequestLog::query()->where('api_system_id', $system->id)->sole()->error_message;

    expect($failed)->toBeTrue()
        ->and($message)->toContain('cURL error 28')->toContain('symbol=BTCUSDT')
        ->not->toMatch('/signature=[0-9a-f]{10}/');
});

it('describes an invalid request without its secret values', function (): void {
    $mapper = new class
    {
        use ValidatesAttributes;
    };

    try {
        $mapper->validate(['secret' => 'top-secret', 'symbols' => ['A', 'B'], 'side' => 'UP'], [
            'secret' => 'integer', 'symbols' => 'string', 'side' => 'in:BUY,SELL',
        ]);
    } catch (InvalidArgumentException $exception) {
        $message = $exception->getMessage();
    }

    expect($message)->not->toContain('top-secret')
        ->toContain('Field: symbols, Value: ["A","B"]')
        ->toContain('Field: side, Value: UP');
});

it('raises the badge only for the devices that Expo accepted', function (): void {
    Http::fake(['*' => Http::response(['data' => [
        ['status' => 'error', 'message' => 'Too big', 'details' => ['error' => 'MessageTooBig']],
        ['status' => 'ok', 'id' => 'ticket-2'],
    ]])]);
    $refused = AppPushDevice::factory()->create(['unread_count' => 3]);
    $accepted = AppPushDevice::factory()->create(['unread_count' => 5]);

    $result = app(ExpoPushGateway::class)->send(collect([$refused, $accepted]), ['title' => 'Alert']);

    expect(Http::recorded()[0][0]->data())->sequence(
        fn ($payload) => $payload->badge->toBe(4),
        fn ($payload) => $payload->badge->toBe(6),
    )->and($refused->fresh()->unread_count)->toBe(3)
        ->and($accepted->fresh()->unread_count)->toBe(6)
        ->and($result['status'])->toBe('accepted');
});

it('reports a push as failed when Expo accepts no device', function (): void {
    Http::fake(['*' => Http::response(['data' => [
        ['status' => 'error', 'message' => 'Gone', 'details' => ['error' => 'DeviceNotRegistered']],
    ]])]);
    $device = AppPushDevice::factory()->create(['unread_count' => 3]);

    expect(fn () => app(ExpoPushGateway::class)->send(collect([$device]), ['title' => 'Alert']))
        ->toThrow(RuntimeException::class, 'DeviceNotRegistered')
        ->and($device->fresh()->unread_count)->toBe(3)
        ->and($device->fresh()->disabled_at)->not->toBeNull();
});

it('keeps the badge unchanged when Expo cannot be reached', function (): void {
    Http::fake(['*' => Http::response([], 400)]);
    $device = AppPushDevice::factory()->create(['unread_count' => 3]);

    expect(fn () => app(ExpoPushGateway::class)->send(collect([$device]), ['title' => 'Alert']))->toThrow(Exception::class)
        ->and($device->fresh()->unread_count)->toBe(3);
});

it('reads the pair names of a loaded list without more queries', function (): void {
    $system = ApiSystem::factory()->exchange()->create(['canonical' => 'binance']);
    ExchangeSymbol::factory()->count(5)->create(['api_system_id' => $system->id, 'quote' => 'USDT']);
    $symbols = ExchangeSymbol::query()->with('apiSystem')->where('api_system_id', $system->id)->get();

    DB::enableQueryLog();
    $names = $symbols->map(fn (ExchangeSymbol $symbol): ?string => $symbol->parsed_trading_pair);
    $queries = DB::getQueryLog();

    expect($names->all())->toBe($symbols->map(fn (ExchangeSymbol $symbol): string => $symbol->token.'USDT')->all())
        ->and($queries)->toBe([]);
});

it('reads the end of an exchange request as a date', function (): void {
    expect((new ApiRequestLog)->forceFill(['completed_at' => '2026-01-02 03:04:05'])->completed_at)->toBeInstanceOf(CarbonInterface::class);
});

it('creates a candle at a chosen moment', function (): void {
    $moment = Carbon::parse('2026-01-02 03:00:00');

    $candle = Candle::factory()->atTimestamp($moment->timestamp)->create();

    expect($candle->timestamp)->toBe($moment->timestamp)
        ->and(Carbon::parse($candle->candle_time_utc)->format('Y-m-d H:i'))->toBe($moment->copy()->utc()->format('Y-m-d H:i'));
});

it('finds every package class that a source file imports', function (): void {
    $source = dirname(__DIR__, 3).'/src';
    $missing = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        preg_match_all('/^use (Kraite\\\\Core\\\\[\w\\\\]+)(?: as \w+)?;/m', (string) file_get_contents($file->getPathname()), $imports);

        foreach ($imports[1] as $class) {
            if (! class_exists($class) && ! interface_exists($class) && ! trait_exists($class) && ! enum_exists($class)) {
                $missing[] = $file->getFilename().': '.$class;
            }
        }
    }

    expect($missing)->toBe([]);
});
