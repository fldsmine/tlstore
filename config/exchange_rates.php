<?php

/*
|--------------------------------------------------------------------------
| Exchange rate feed
|--------------------------------------------------------------------------
|
| The store converts prices with the newest `exchange_rate_snapshots` row per
| pair (see CurrencyConverter). Live rows are written by the "Reload live
| rates" button on /admin/exchange-rates; manual rows are written by an
| operator when the feed is down or wrong. Both are dated snapshots, so a live
| refresh always wins over an older manual override.
|
| The default endpoint (open.er-api.com) needs no API key. Point
| EXCHANGE_RATE_ENDPOINT at another JSON feed with a `rates` object and adjust
| the paths below; `{base}` is substituted with the base currency.
|
*/

return [

    'provider' => env('EXCHANGE_RATE_PROVIDER', 'open.er-api.com'),

    'endpoint' => env('EXCHANGE_RATE_ENDPOINT', 'https://open.er-api.com/v6/latest/{base}'),

    // Seconds before the request to the live source is abandoned.
    'timeout' => (int) env('EXCHANGE_RATE_TIMEOUT', 10),

    // The currency every stored rate is quoted in ("1 USD = X").
    'base_currency' => strtoupper((string) env('EXCHANGE_RATE_BASE', 'USD')),

    // A pair older than this is flagged as stale on the console and in the
    // summary banner.
    'stale_after_hours' => (int) env('EXCHANGE_RATE_STALE_HOURS', 24),

    // JSON paths inside the provider response.
    'rates_path' => 'rates',
    'base_path' => 'base_code',
    'published_at_path' => 'time_last_update_unix',

    // Snapshot source labels. Live rows store the provider name; manual rows
    // store the label below, which the console also uses to spot overrides.
    'manual_source' => 'manual_admin',

    // Currencies the console tracks. Existing snapshot currencies and the
    // default currencies of available countries are merged in at runtime, so a
    // new market does not need a code change here.
    'currencies' => [
        'USD', 'NGN', 'GBP', 'EUR', 'CAD', 'GHS', 'KES', 'ZAR', 'ZMW', 'UGX',
        'TZS', 'RWF', 'INR', 'AED', 'SAR', 'JPY', 'CNY', 'BRL', 'AUD', 'NZD',
    ],

];
