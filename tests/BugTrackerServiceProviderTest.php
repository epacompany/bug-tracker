<?php

namespace Epacompany\BugTracker\Tests;

use Epacompany\BugTracker\BugTrackerServiceProvider;
use Epacompany\BugTracker\TelegramHandler;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class BugTrackerServiceProviderTest extends TestCase
{
    public function test_it_registers_the_telegram_channel_from_the_package_config(): void
    {
        $this->registerWith([
            'token' => 'secret-token',
            'chat_id' => '-100123',
            'level' => 'critical',
            'timeout' => 1.5,
            'secret_config_keys' => ['services.other_bot.token'],
        ]);

        $channel = config('logging.channels.telegram');

        $this->assertSame(TelegramHandler::class, $channel['handler']);
        $this->assertSame('critical', $channel['level']);
        $this->assertSame([
            'token' => 'secret-token',
            'chatId' => '-100123',
            'timeout' => 1.5,
            'secretConfigKeys' => ['services.other_bot.token'],
        ], $channel['handler_with']);
    }

    public function test_only_errors_are_sent_by_default(): void
    {
        $this->assertSame('error', config('logging.channels.telegram.level'));
        $this->assertSame(3.0, config('logging.channels.telegram.handler_with.timeout'));
    }

    public function test_an_app_config_with_only_secret_keys_keeps_the_other_defaults(): void
    {
        $this->registerWith(['secret_config_keys' => ['services.other_bot.token']]);

        $this->assertSame('error', config('logging.channels.telegram.level'));
        $this->assertSame(['services.other_bot.token'], config('logging.channels.telegram.handler_with.secretConfigKeys'));
    }

    public function test_it_keeps_a_telegram_channel_defined_by_the_application(): void
    {
        config(['logging.channels.telegram' => ['driver' => 'single', 'path' => 'app.log']]);

        (new BugTrackerServiceProvider($this->app))->register();

        $this->assertSame(['driver' => 'single', 'path' => 'app.log'], config('logging.channels.telegram'));
    }

    public function test_an_error_in_the_default_stack_reaches_telegram(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200)]));
        $stack->push(Middleware::history($history));
        $this->registerWith(['token' => 'secret-token', 'chat_id' => '-100123']);
        config([
            'logging.default' => 'stack',
            'logging.channels.stack' => ['driver' => 'stack', 'channels' => ['single', 'telegram']],
            'logging.channels.single.path' => 'php://memory',
            'logging.channels.telegram.handler_with.client' => new Client(['base_uri' => 'https://api.telegram.org', 'handler' => $stack]),
        ]);

        Log::info('Order created');
        report(new RuntimeException('Payment failed'));

        $this->assertCount(1, $history);
        parse_str((string) $history[0]['request']->getBody(), $form);
        $this->assertSame('-100123', $form['chat_id']);
        $this->assertStringContainsString('ERROR: Payment failed', $form['text']);
    }

    /**
     * @param  array<string, mixed>  $appConfig
     */
    private function registerWith(array $appConfig): void
    {
        config(['bug-tracker' => $appConfig, 'logging.channels.telegram' => null]);

        (new BugTrackerServiceProvider($this->app))->register();
    }
}
