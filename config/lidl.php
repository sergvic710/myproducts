<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Lidl Plus receipt sync
    |--------------------------------------------------------------------------
    | Receipts are read from the API behind the Lidl Plus mobile app. It is not
    | a documented public API: the app logs in as the Lidl Plus app does (OAuth
    | with PKCE, client "LidlPlusNativeClient") and keeps the refresh token, so
    | after one login through the bot (/lidl) it syncs on a schedule. See CLAUDE.md.
    */
    'enabled' => env('LIDL_ENABLED', true),

    // The row in `shops` every Lidl Plus receipt is saved under.
    'shop' => env('LIDL_SHOP', 'Lidl'),

    'country' => env('LIDL_COUNTRY', 'FI'),
    'language' => env('LIDL_LANGUAGE', 'fi'),

    'auth_url' => 'https://accounts.lidl.com',
    'tickets_url' => 'https://tickets.lidlplus.com/api',
    'client_id' => 'LidlPlusNativeClient',
    'client_secret' => 'secret',
    'redirect_uri' => 'com.lidlplus.app://callback',
    'scope' => 'openid profile offline_access lpprofile lpapis',

    // The API refuses requests that do not look like a current app.
    'app_version' => env('LIDL_APP_VERSION', '16.43.4'),

    // Prefix for histories.filename, the dedupe key: "lidl:<ticket id>".
    'filename_prefix' => 'lidl:',

    /*
    | The first sync looks back this many days, but never before the day after
    | the newest Lidl receipt already saved some other way (a PDF or photo), so
    | it does not save those purchases a second time. Later syncs start a few
    | days before the newest Lidl Plus receipt.
    */
    'initial_days' => (int) env('LIDL_INITIAL_DAYS', 60),
    'overlap_days' => 3,

    'timeout' => 20,
];
