# Bug tracker

A Laravel log channel that sends application errors to a Telegram group.

- Web requests send after the response, console processes and queue workers send right away.
- All messages of one delivery share one time budget (3 seconds by default).
- The bot token and other secrets you list are replaced with `***`.
- Long texts are split on whole characters.
- A failed delivery is written to the `daily` channel and never breaks the application.

Requires PHP 8.1+ with the `curl` extension and Laravel 10, 11, 12 or 13.

## Installation

Add the repository to `composer.json`:

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/epacompany/bug-tracker" }
]
```

```bash
composer require epacompany/bug-tracker:^1.0
```

The package registers a `telegram` log channel. If `config/logging.php` already defines a channel with that name, remove it, because the application's own channel wins.

## Configuration

```dotenv
APP_NAME="Shop API"
LOG_CHANNEL=stack
LOG_STACK=daily,telegram
TELEGRAM_LOGGER_BOT_TOKEN=
TELEGRAM_LOGGER_CHAT_ID=
TELEGRAM_LOGGER_LEVEL=error
TELEGRAM_LOGGER_TIMEOUT=3
```

`LOG_STACK` works when the `stack` channel reads it, as in the default Laravel 11+ config. Nothing is sent while the token or the chat id is empty. `APP_NAME` and `APP_ENV` are the first line of every message. Run `php artisan config:clear` (or `config:cache`) after changing `.env`.

### Masking other secrets

The logger's own bot token is always masked. To mask more values, create `config/bug-tracker.php` with the config keys that hold them:

```php
return [
    'secret_config_keys' => ['services.telegram.bot_token'],
];
```

## Check that it works

```bash
php artisan tinker --execute="report(new RuntimeException('Bug tracker test'));"
```

## Tests

```bash
composer test
```
