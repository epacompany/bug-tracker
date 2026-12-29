<?php

namespace Epacompany\BugTracker;

use Illuminate\Support\ServiceProvider;
use Monolog\Formatter\LineFormatter;

class BugTrackerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/bug-tracker.php', 'bug-tracker');

        // A channel defined by the application wins over the one from the package.
        if (config('logging.channels.telegram') === null) {
            config(['logging.channels.telegram' => $this->channel()]);
        }
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/bug-tracker.php' => config_path('bug-tracker.php'),
        ], 'bug-tracker-config');
    }

    /**
     * @return array<string, mixed>
     */
    private function channel(): array
    {
        return [
            'driver' => 'monolog',
            'handler' => TelegramHandler::class,
            'handler_with' => [
                'token' => config('bug-tracker.token'),
                'chatId' => config('bug-tracker.chat_id'),
                'timeout' => config('bug-tracker.timeout'),
                'secretConfigKeys' => config('bug-tracker.secret_config_keys'),
            ],
            'formatter' => LineFormatter::class,
            'formatter_with' => [
                'format' => '%level_name%: %message% %context% %extra%',
                'allowInlineLineBreaks' => true,
                'ignoreEmptyContextAndExtra' => true,
            ],
            'level' => config('bug-tracker.level'),
        ];
    }
}
