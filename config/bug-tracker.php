<?php

return [

    'token' => env('TELEGRAM_LOGGER_BOT_TOKEN'),

    'chat_id' => env('TELEGRAM_LOGGER_CHAT_ID'),

    'level' => env('TELEGRAM_LOGGER_LEVEL', 'error'),

    /*
     * Seconds that one delivery may take in total, however many messages it has.
     */
    'timeout' => (float) env('TELEGRAM_LOGGER_TIMEOUT', 3),

    /*
     * Config keys whose values are replaced with *** in the sent text,
     * for example ['services.telegram.bot_token'].
     */
    'secret_config_keys' => [],

];
