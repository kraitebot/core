<?php

declare(strict_types=1);

use Kraite\Core\Abstracts\BaseWebsocketClient;
use Ratchet\Client\WebSocket;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use Tests\Support\TestableWebsocketClient;

uses(Tests\TestCase::class);

it('takes its own timers off the shared loop when it closes', function (): void {
    $added = [];
    $cancelled = [];
    $loop = Mockery::mock(LoopInterface::class);
    $loop->shouldReceive('addPeriodicTimer')->andReturnUsing(function () use (&$added): TimerInterface {
        return $added[] = Mockery::mock(TimerInterface::class);
    });
    $loop->shouldReceive('cancelTimer')->andReturnUsing(function (TimerInterface $timer) use (&$cancelled): void {
        $cancelled[] = $timer;
    });
    $client = new TestableWebsocketClient;
    $reflection = new ReflectionClass(BaseWebsocketClient::class);
    $reflection->getProperty('loop')->setValue($client, $loop);
    $reflection->getMethod('startWatchdogOnce')->invoke($client, 'wss://stream.test');

    $client->close();
    $client->close();

    expect($added)->toHaveCount(3)->and($cancelled)->toBe($added);
});

it('ends a connection that arrives after the stream was closed', function (bool $closedFirst): void {
    config(['kraite.freeze.marker_path' => sys_get_temp_dir().'/kraite-freeze-'.uniqid()]);
    $pending = new Deferred;
    $client = new class($pending) extends BaseWebsocketClient
    {
        public function __construct(private Deferred $pending)
        {
            parent::__construct(['base_url' => 'wss://stream.test']);
        }

        protected function createWSConnection(string $url): PromiseInterface
        {
            return $this->pending->promise();
        }
    };
    $closed = 0;
    $connection = Mockery::mock(WebSocket::class)->shouldIgnoreMissing();
    $connection->shouldReceive('close')->andReturnUsing(function () use (&$closed): void {
        $closed++;
    });

    $client->handleCallbackAsync('wss://stream.test', []);
    if ($closedFirst) {
        $client->close();
    }
    $pending->resolve($connection);
    $isLinked = (new ReflectionProperty(BaseWebsocketClient::class, 'wsConnection'))->getValue($client) !== null;
    $closedOnArrival = $closed;
    $client->close();

    expect([$closedOnArrival, $isLinked])->toBe($closedFirst ? [1, false] : [0, true]);
})->with(['closed first' => true, 'still wanted' => false]);
