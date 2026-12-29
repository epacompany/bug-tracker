<?php

namespace Epacompany\BugTracker;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Throwable;

class TelegramHandler extends AbstractProcessingHandler
{
    private const MESSAGE_LENGTH = 4000;

    private readonly ClientInterface $client;

    private readonly bool $defer;

    /** @var array<int, string> */
    private array $pending = [];

    private bool $flushOnShutdown = false;

    /**
     * @param  array<int, string>  $secretConfigKeys
     */
    public function __construct(
        private readonly ?string $token,
        private readonly ?string $chatId,
        private readonly float $timeout = 3,
        int|string|Level $level = Level::Error,
        bool $bubble = true,
        ?ClientInterface $client = null,
        ?bool $defer = null,
        private readonly array $secretConfigKeys = [],
    ) {
        parent::__construct($level, $bubble);

        $this->client = $client ?? new Client(['base_uri' => 'https://api.telegram.org']);
        // Long-running console processes (queue workers) never reach shutdown, so only web requests defer.
        $this->defer = $defer ?? ! app()->runningInConsole();
    }

    public function close(): void
    {
        $this->flush();

        parent::close();
    }

    public function flush(): void
    {
        $pending = $this->pending;
        $this->pending = [];

        $this->send($pending);
    }

    protected function write(LogRecord $record): void
    {
        if (blank($this->token) || blank($this->chatId)) {
            return;
        }

        $text = $this->redact(config('app.name').' ('.config('app.env').")\n".$record->formatted);

        if (! $this->defer) {
            $this->send([$text]);

            return;
        }

        $this->pending[] = $text;

        if (! $this->flushOnShutdown) {
            // Runs after PHP-FPM has sent the response, and also after Laravel reports a fatal error.
            register_shutdown_function($this->flush(...));
            $this->flushOnShutdown = true;
        }
    }

    /**
     * @param  array<int, string>  $texts
     */
    private function send(array $texts): void
    {
        $deadline = microtime(true) + $this->timeout;

        foreach ($texts as $text) {
            try {
                foreach (mb_str_split($text, self::MESSAGE_LENGTH) as $chunk) {
                    if (trim($chunk) === '') {
                        continue;
                    }

                    $remaining = $deadline - microtime(true);

                    // Guzzle hands curl the timeout in whole milliseconds, and 0 there means no timeout at all.
                    if ($remaining < 0.001) {
                        $this->warn('Telegram log delivery stopped: the '.$this->timeout.'s budget is spent.');

                        return;
                    }

                    $this->client->request('POST', "/bot{$this->token}/sendMessage", [
                        'form_params' => ['chat_id' => $this->chatId, 'text' => $chunk],
                        'timeout' => $remaining,
                        'connect_timeout' => $remaining,
                    ]);
                }
            } catch (Throwable $e) {
                $this->warn('Telegram log delivery failed: '.$this->redact($e->getMessage()));
            }
        }
    }

    private function warn(string $message): void
    {
        try {
            Log::channel('daily')->warning($message);
        } catch (Throwable) {
            // There is nowhere left to report to, and the application must keep working.
        }
    }

    private function redact(string $text): string
    {
        $secrets = array_filter(
            [$this->token, ...array_map(fn (string $key): mixed => config($key), $this->secretConfigKeys)],
            fn (mixed $secret): bool => is_string($secret) && $secret !== '',
        );

        $replacements = [];

        foreach ($secrets as $secret) {
            // LineFormatter writes the context as JSON and then turns the escaped line breaks back into real ones.
            $formatted = $this->jsonEscape($secret, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $withLineBreaks = (string) preg_replace('/(?<!\\\\)\\\\[rn]/', "\n", $formatted);

            foreach (array_filter([$secret, $this->jsonEscape($secret), $formatted, $withLineBreaks]) as $form) {
                $replacements[$form] = '***';
            }
        }

        // strtr() tries the longest secret first, so a secret that starts with another one is fully masked.
        return strtr($text, $replacements);
    }

    private function jsonEscape(string $text, int $flags = 0): string
    {
        return substr((string) json_encode($text, $flags | JSON_INVALID_UTF8_SUBSTITUTE), 1, -1);
    }
}
