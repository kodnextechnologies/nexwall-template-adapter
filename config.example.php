<?php
/**
 * NexWall Template Adapter: configuration.
 *
 * 1. Copy this file to config.php (same folder as api.php).
 * 2. Put your NexWall API key in api_key (or set the NEXWALL_API_KEY environment variable instead).
 * 3. Change "output" only if your template expects a different JSON shape (see README.md).
 *
 * Never commit config.php or put it in a public repository: it holds your API key.
 * Keep the key in quotes. Do not leave copies such as config.php.bak in a public folder.
 * Anything you leave out falls back to the defaults in api.php (Config::defaults()).
 */

return [
    // Your NexWall API key: https://nexwall.kodnextech.com/developers/register
    'api_key' => '',

    // NexWall API base URL. Leave as is.
    'base_url' => 'https://nexwall.kodnextech.com/api/developer/v1',

    // Folder for cached API responses and rate-limit counters. It must be writable by PHP.
    // Best: a folder OUTSIDE public_html, e.g. dirname(__DIR__) . '/nexwall-cache'.
    // The default folder inside the adapter ships with a "deny all" .htaccess (Apache/LiteSpeed only).
    'cache_dir' => __DIR__ . '/cache',

    // How long (seconds) each kind of API response is reused before the API is asked again.
    // Every value is capped at 86400 (24 hours) by api.php, whatever you write here, so removed
    // or changed wallpapers drop out of your app within a day. 0 = do not cache.
    'cache_ttl' => [
        'categories' => 21600, // 6 hours
        'list' => 1800,        // 30 minutes: latest, popular and category pages
        'search' => 1800,
        'random' => 300,
        'wallpaper' => 3600,   // one wallpaper by id
    ],

    // When the API cannot be reached, or the daily quota is used up, serve the last good copy
    // (never older than 24 hours) instead of an error.
    'stale_if_error' => true,

    // Page size the app gets when it does not send per_page, and the largest it may ask for (max 100).
    'per_page_default' => 20,
    'per_page_max' => 50,

    // The adapter answers at most this many pages per list (an empty page after that).
    // It serves an app's infinite scroll, not a crawler copying the catalogue.
    'max_page' => 50,

    // Live (MP4) wallpapers need the Ultra plan. false = every list asks for images only.
    'allow_live' => false,

    // Requests per client IP (IPv6 counted per /64). 0 = no limit.
    'rate_limit' => [
        'per_minute' => 60,
        'per_day' => 3000,
    ],

    // NexWall API calls for ALL visitors together (cache misses only; cached answers are free).
    // The per-IP limit cannot stop many different addresses from using up your daily quota; this
    // can. Over the limit the adapter serves the last cached copy or answers 503. 0 = no limit.
    // Example for Pro (10,000 requests a day): 'per_minute' => 120, 'per_day' => 8000.
    'upstream_limit' => [
        'per_minute' => 0,
        'per_day' => 0,
    ],

    // Only if your site is behind Cloudflare or another proxy: the $_SERVER key with the real
    // visitor IP, e.g. 'HTTP_CF_CONNECTING_IP'. Leave empty otherwise (the header can be faked).
    'trust_proxy_header' => '',

    // The proxies allowed to set that header (IP addresses or CIDR ranges). The header is ignored
    // on requests from any other address, so visitors who reach your server directly cannot fake it.
    // Empty: Cloudflare's published ranges for HTTP_CF_CONNECTING_IP, otherwise only proxies on the
    // same server or private network (127.0.0.0/8, 10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16, ::1, fc00::/7).
    // Example: ['203.0.113.10', '198.51.100.0/24'].
    'trusted_proxies' => [],

    // Optional shared secret the app sends as the X-App-Token header (or ?token=).
    // It stops casual use of your adapter by others. It is NOT real security, because anything
    // inside an APK can be extracted. The per-IP limit, max_page and upstream_limit protect your
    // quota, but nothing stops a patient crawler with many IP addresses from reading what the
    // adapter serves.
    'app_token' => '',

    // For web templates that call the adapter from a browser on another domain:
    // e.g. 'https://your-site.com'. Leave empty for Android / Flutter / iOS apps.
    'cors_allow_origin' => '',

    // Seconds to wait for the API.
    'timeout' => 10,

    // Write quota/plan/key problems to the PHP error log (the key itself is never logged).
    'log_errors' => true,

    // Pass the API's upgrade details (upgrade_url, required_plan, upgrade_price ...) through on 429/403.
    'pass_upgrade_info' => true,

    // Map the template's own action names to adapter actions, e.g.
    //   'get_category' => 'categories', 'get_wallpapers' => 'wallpapers', 'get_recent' => 'latest'
    // Works for ?action=get_category, for path style api.php/get_category and for flag style
    // api.php?get_category.
    'action_aliases' => [],

    // Map the template's own parameter names to adapter names, e.g.
    //   'cat_id' => 'category_id', 'keyword' => 'q', 'limit' => 'per_page'
    'param_aliases' => [],

    // The JSON shape the app receives. See README.md, "Field mapping", for ready examples.
    'output' => [
        // Fixed keys added to every successful answer. [] for none.
        'envelope' => ['status' => 'ok'],
        // Fixed keys added to every error answer.
        'error_envelope' => ['status' => 'error'],
        // Key holding the list of items. '' = the answer is a bare JSON array (no envelope, no paging).
        'list_key' => 'data',
        // Key holding one wallpaper (action=wallpaper). '' = the answer is the object itself.
        'single_key' => 'data',
        // Key holding the paging fields. '' = put them at the top level next to the list.
        'paging_key' => 'paging',

        // "your key" => "API field". Dot paths reach nested fields (category.name).
        // "=text" is a fixed value. Filters after "|": string, int, bool, split, join.
        // "@has_more" and "@next_page" are computed from the API's paging.
        'paging_fields' => [
            'page' => 'current_page',
            'per_page' => 'per_page',
            'last_page' => 'last_page',
            'total' => 'total',
            'has_more' => '@has_more',
        ],
        'category_fields' => [
            'id' => 'id',
            'name' => 'name',
            'slug' => 'slug',
            'image' => 'cover_image_url',
            'count' => 'wallpaper_count',
            'premium' => 'is_premium',
        ],
        'wallpaper_fields' => [
            'id' => 'id',
            'image' => 'image_url',
            'thumb' => 'thumbnail_url',
            'category_id' => 'category_id',
            'category' => 'category.name',
            'tags' => 'tags|split',
            'type' => 'type',
            'video' => 'video_url',
            'width' => 'width',
            'height' => 'height',
            'premium' => 'is_premium',
        ],
    ],
];
