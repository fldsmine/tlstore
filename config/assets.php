<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cache-busting version
    |--------------------------------------------------------------------------
    |
    | Every local script and stylesheet is linked through versioned_asset(),
    | which appends `?ver=<this value>`. Change the value below (or set
    | ASSET_VERSION in .env) whenever you deploy new CSS/JS: browsers and CDNs
    | then treat the file as a different URL and fetch it fresh instead of
    | serving their cached copy. Leave it alone and the URLs stay stable, so
    | the cache keeps working.
    |
    | The value is shared with every view as `$assetVersion` too, for tags that
    | are written by hand.
    |
    */

    'version' => env('ASSET_VERSION', '1'),

];
