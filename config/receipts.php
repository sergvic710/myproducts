<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Which model reads the receipts
    |--------------------------------------------------------------------------
    | The provider must be able to read PDF files and images, and to return
    | structured output. In Prism that means anthropic, gemini or mistral.
    | Provider and model always change together:
    |
    |   anthropic + claude-opus-5        paid, best quality
    |   gemini    + gemini-2.5-flash     free tier, no card needed
    |   mistral   + mistral-small-latest free tier
    |
    | The API key is read by Prism from config/prism.php:
    | ANTHROPIC_API_KEY / GEMINI_API_KEY / MISTRAL_API_KEY.
    */
    'provider' => env('RECEIPT_PROVIDER', 'anthropic'),
    'model' => env('RECEIPT_MODEL', 'claude-opus-5'),

    /*
    |--------------------------------------------------------------------------
    | Where receipt files are stored
    |--------------------------------------------------------------------------
    | The `local` disk is rooted at storage/app/private, so the real folder is
    | storage/app/private/bot/docs.
    */
    'disk' => env('RECEIPT_DISK', 'local'),
    'path' => 'bot/docs',

    /*
    | Anthropic rejects requests over 32 MB. Stay well under that.
    */
    'max_file_size' => 25 * 1024 * 1024,

    /*
    | Category used when a product does not fit any existing category.
    */
    'fallback_category' => 'default',

    /*
    | Put new products into groups ("Bananas", "Cucumbers") automatically after
    | each saved receipt — one small text request to the model above, queued.
    | Off: in practice the model made far too many groups (Bread, Ham…), and
    | only a handful of products need one. Groups are set by hand in the
    | panel. See App\Services\ProductGrouper.
    */
    'group_products' => (bool) env('RECEIPT_GROUP_PRODUCTS', false),
    'group_batch' => (int) env('RECEIPT_GROUP_BATCH', 80),

    /*
    | The categories `php artisan receipts:reset` creates after wiping the old
    | ones. The reading model may only choose from categories that exist, so
    | this list is what receipts get sorted into from then on — edit it before
    | a reset. The fallback above is always added.
    */
    'categories' => [
        'Vegetables',
        'Fruit & Berries',
        'Dairy & Eggs',
        'Cheese',
        'Meat & Poultry',
        'Fish & Seafood',
        'Sausages & Cold cuts',
        'Bread & Bakery',
        'Cereals, Pasta & Rice',
        'Cans & Jars',
        'Spices, Sauces & Oils',
        'Frozen & ready meals',
        'Snacks & Sweets',
        'Coffee & Tea',
        'Drinks',
        'Alcohol',
        'Household',
        'Personal care',
        'Deposits & Coupons', // pantti, Bonuskuponki and other basket-wide lines
    ],
];
