<?php

namespace Epacompany\BugTracker\Tests;

use Epacompany\BugTracker\TelegramHandler;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Log;
use Mockery;
use Monolog\Level;
use Monolog\Logger;
use RuntimeException;

class TelegramHandlerTest extends TestCase
{
    private array $history = [];

    public function test_error_is_sent_to_the_configured_chat(): void
    {
        config(['app.name' => 'Shop API']);
        $this->useTelegramChannel(new Response(200, [], '{"ok":true}'));

        Log::channel('telegram')->error('Payment failed', ['order_id' => 42]);

        $this->assertCount(1, $this->history);
        $request = $this->history[0]['request'];
        parse_str((string) $request->getBody(), $form);

        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://api.telegram.org/botsecret-token/sendMessage', (string) $request->getUri());
        $this->assertSame('-100123', $form['chat_id']);
        $this->assertStringContainsString('Shop API', $form['text']);
        $this->assertStringContainsString('ERROR: Payment failed {"order_id":42}', $form['text']);
        $this->assertGreaterThan(2.9, $this->history[0]['options']['timeout']);
        $this->assertLessThanOrEqual(3.0, $this->history[0]['options']['timeout']);
    }

    public function test_records_below_the_configured_level_are_not_sent(): void
    {
        $this->useTelegramChannel(new Response(200));

        Log::channel('telegram')->warning('Slow response');

        $this->assertSame([], $this->history);
    }

    public function test_bot_token_is_removed_from_the_sent_text(): void
    {
        $this->useTelegramChannel(new Response(200));

        Log::channel('telegram')->error('Request to /botsecret-token/getMe failed', ['token' => 'secret-token']);

        $this->assertCount(1, $this->history);
        $text = $this->sentText($this->history[0]);
        $this->assertStringNotContainsString('secret-token', $text);
        $this->assertStringContainsString('/bot***/getMe', $text);
    }

    public function test_tokens_behind_secret_config_keys_are_removed_from_the_sent_text(): void
    {
        config(['services.other_bot.token' => 'app-bot-token']);
        $logger = new Logger('test', [new TelegramHandler('secret-token', '-100123', client: $this->client(new Response(200)), secretConfigKeys: ['services.other_bot.token'])]);

        $logger->error('Request to /botapp-bot-token/getMe failed');

        $this->assertCount(1, $this->history);
        $text = $this->sentText($this->history[0]);
        $this->assertStringNotContainsString('app-bot-token', $text);
        $this->assertStringContainsString('/bot***/getMe', $text);
    }

    public function test_secrets_escaped_by_json_are_removed_from_the_sent_text(): void
    {
        config(['services.payment.password' => 'pa"ss\\wo/rdы']);
        $this->useTelegramChannel(new Response(200));
        config(['logging.channels.telegram.handler_with.secretConfigKeys' => ['services.payment.password']]);

        Log::channel('telegram')->error('Payment failed '.json_encode(['key' => 'pa"ss\\wo/rdы']), ['password' => 'pa"ss\\wo/rdы']);

        $this->assertCount(1, $this->history);
        $this->assertStringContainsString('Payment failed {"key":"***"} {"password":"***"}', $this->sentText($this->history[0]));
    }

    public function test_multiline_secrets_are_removed_from_the_sent_text(): void
    {
        $secret = "ke\"y/\r\nli\\ne";
        config(['services.payment.key' => $secret]);
        $this->useTelegramChannel(new Response(200), new Response(200));
        config(['logging.channels.telegram.handler_with.secretConfigKeys' => ['services.payment.key']]);

        Log::channel('telegram')->error('Payment failed', ['key' => $secret]);
        Log::channel('telegram')->error(json_encode(['key' => $secret]));

        $this->assertCount(2, $this->history);
        $this->assertStringContainsString('Payment failed {"key":"***"}', $this->sentText($this->history[0]));
        $this->assertStringContainsString('ERROR: {"key":"***"}', $this->sentText($this->history[1]));
    }

    public function test_a_secret_ending_with_a_backslash_is_fully_removed(): void
    {
        config(['services.payment.password' => 'tail\\']);
        $this->useTelegramChannel(new Response(200));
        config(['logging.channels.telegram.handler_with.secretConfigKeys' => ['services.payment.password']]);

        Log::channel('telegram')->error('Password tail\\ was rejected', ['password' => 'tail\\']);

        $this->assertCount(1, $this->history);
        $this->assertStringContainsString('Password *** was rejected {"password":"***"}', $this->sentText($this->history[0]));
    }

    public function test_a_secret_equal_to_zero_is_removed_from_the_sent_text(): void
    {
        config(['app.name' => 'Shop API', 'services.payment.pin' => '0']);
        $this->useTelegramChannel(new Response(200));
        config(['logging.channels.telegram.handler_with.secretConfigKeys' => ['services.payment.pin']]);

        Log::channel('telegram')->error('Pin 0 was rejected');

        $this->assertCount(1, $this->history);
        $this->assertStringContainsString('Pin *** was rejected', $this->sentText($this->history[0]));
    }

    public function test_a_secret_that_starts_with_another_secret_is_fully_removed(): void
    {
        config(['services.first' => 'alpha', 'services.second' => 'alpha-beta']);
        $logger = new Logger('test', [new TelegramHandler('secret-token', '-100123', client: $this->client(new Response(200)), secretConfigKeys: ['services.first', 'services.second'])]);

        $logger->error('Key alpha-beta was rejected');

        $this->assertCount(1, $this->history);
        $this->assertStringContainsString('Key *** was rejected', $this->sentText($this->history[0]));
    }

    public function test_long_messages_are_split_on_whole_characters(): void
    {
        $this->useTelegramChannel(new Response(200), new Response(200));
        $message = str_repeat('ж', 5000);

        Log::channel('telegram')->error($message);

        $this->assertCount(2, $this->history);
        $texts = array_map($this->sentText(...), $this->history);

        foreach ($texts as $text) {
            $this->assertTrue(mb_check_encoding($text, 'UTF-8'));
            $this->assertLessThanOrEqual(4096, mb_strlen($text));
        }
        $this->assertStringContainsString($message, implode('', $texts));
    }

    public function test_whitespace_only_chunks_are_skipped_and_the_tail_is_still_sent(): void
    {
        $this->useTelegramChannel(new Response(200), new Response(200), new Response(200));

        Log::channel('telegram')->error('Broken payload:'.str_repeat("\n", 8000).'TAIL');

        $this->assertCount(2, $this->history);
        $this->assertStringContainsString('Broken payload:', $this->sentText($this->history[0]));
        $this->assertStringContainsString('TAIL', $this->sentText($this->history[1]));
    }

    public function test_deferred_records_are_sent_when_the_handler_closes(): void
    {
        $handler = new TelegramHandler('secret-token', '-100123', client: $this->client(new Response(200), new Response(200)), defer: true);
        $logger = new Logger('test', [$handler]);

        $logger->error('First failure');
        $logger->error('Second failure');

        $this->assertSame([], $this->history);

        $handler->close();

        $this->assertCount(2, $this->history);
        $this->assertStringContainsString('First failure', $this->sentText($this->history[0]));
        $this->assertStringContainsString('Second failure', $this->sentText($this->history[1]));
    }

    public function test_a_failed_record_does_not_stop_the_next_one(): void
    {
        $daily = Mockery::mock();
        $daily->shouldReceive('warning')->once()->withArgs(fn (string $message): bool => str_contains($message, 'Telegram log delivery failed'));
        Log::shouldReceive('channel')->with('daily')->andReturn($daily);

        $handler = new TelegramHandler('secret-token', '-100123', client: $this->client(new Response(400), new Response(200)), defer: true);
        $logger = new Logger('test', [$handler]);

        $logger->error('First failure');
        $logger->error('Second failure');
        $handler->close();

        $this->assertCount(2, $this->history);
        $this->assertStringContainsString('Second failure', $this->sentText($this->history[1]));
    }

    public function test_delivery_stops_once_the_timeout_budget_is_spent(): void
    {
        $daily = Mockery::mock();
        $daily->shouldReceive('warning')->once()->withArgs(fn (string $message): bool => str_contains($message, 'budget is spent'));
        Log::shouldReceive('channel')->with('daily')->andReturn($daily);

        $slow = function (): Response {
            usleep(400_000);

            return new Response(200);
        };
        $logger = new Logger('test', [new TelegramHandler('secret-token', '-100123', timeout: 0.3, client: $this->client($slow, new Response(200)))]);

        $logger->error(str_repeat('x', 5000));

        $this->assertCount(1, $this->history);
    }

    public function test_nothing_is_sent_with_less_than_a_millisecond_of_budget(): void
    {
        $daily = Mockery::mock();
        $daily->shouldReceive('warning')->once()->withArgs(fn (string $message): bool => str_contains($message, 'budget is spent'));
        Log::shouldReceive('channel')->with('daily')->andReturn($daily);

        $logger = new Logger('test', [new TelegramHandler('secret-token', '-100123', timeout: 0.0005, client: $this->client(new Response(200)))]);

        $logger->error('Payment failed');

        $this->assertSame([], $this->history);
    }

    public function test_later_chunks_only_get_the_time_left_in_the_budget(): void
    {
        $slow = function (): Response {
            usleep(200_000);

            return new Response(200);
        };
        $logger = new Logger('test', [new TelegramHandler('secret-token', '-100123', timeout: 1.0, client: $this->client($slow, new Response(200)))]);

        $logger->error(str_repeat('x', 5000));

        $this->assertCount(2, $this->history);
        $this->assertLessThan(0.9, $this->history[1]['options']['timeout']);
    }

    public function test_failed_delivery_is_logged_without_the_bot_token(): void
    {
        $daily = Mockery::mock();
        $daily->shouldReceive('warning')->once()->withArgs(fn (string $message): bool => str_contains($message, 'Telegram log delivery failed')
            && str_contains($message, '/bot***/sendMessage')
            && ! str_contains($message, 'secret-token'));
        Log::shouldReceive('channel')->with('daily')->andReturn($daily);

        $logger = new Logger('test', [new TelegramHandler('secret-token', '-100123', client: $this->client(new Response(400, [], '{"ok":false}')))]);

        $logger->error('Payment failed');

        $this->assertCount(1, $this->history);
    }

    public function test_the_application_keeps_working_when_the_failure_cannot_be_logged(): void
    {
        Log::shouldReceive('channel')->with('daily')->twice()->andThrow(new RuntimeException('The log file could not be opened'));

        $failed = new Logger('test', [new TelegramHandler('secret-token', '-100123', client: $this->client(new Response(400)))]);
        $failed->error('Payment failed');

        $outOfTime = new Logger('test', [new TelegramHandler('secret-token', '-100123', timeout: 0, client: $this->client(new Response(200)))]);
        $outOfTime->error('Payment failed');

        $this->assertCount(1, $this->history);
    }

    public function test_nothing_is_sent_without_a_token(): void
    {
        $logger = new Logger('test', [new TelegramHandler(null, '-100123', level: Level::Debug, client: $this->client(new Response(200)))]);

        $logger->error('Payment failed');

        $this->assertSame([], $this->history);
    }

    private function useTelegramChannel(Response ...$responses): void
    {
        config(['logging.channels.telegram.handler_with' => [
            ...config('logging.channels.telegram.handler_with'),
            'token' => 'secret-token',
            'chatId' => '-100123',
            'timeout' => 3.0,
            'client' => $this->client(...$responses),
        ]]);
    }

    private function client(Response|callable ...$responses): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new Client(['base_uri' => 'https://api.telegram.org', 'handler' => $stack]);
    }

    private function sentText(array $transaction): string
    {
        parse_str((string) $transaction['request']->getBody(), $form);

        return $form['text'];
    }
}
