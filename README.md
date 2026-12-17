# NexWall Template Adapter (PHP)

A small, self-contained PHP 8 proxy that connects a wallpaper-app template (Android, Flutter, iOS or a PHP-admin template) to the [NexWall Wallpaper API](https://nexwall.kodnextech.com/wallpaper-api). You upload two files to ordinary shared hosting and point your app at them. You need no framework, no Composer and no database.

```
Your app (Flutter / Android / iOS / web)
   │  GET https://your-site.com/nexwall/api.php/wallpapers?category_id=5&page=2
   ▼
api.php on your hosting ── adds your API key, checks the request, limits requests per IP
   │                       cache: API JSON only, at most 24 hours
   ▼
NexWall API  ──►  JSON with image_url / thumbnail_url
                  (the app loads the images straight from NexWall's image host)
```

## What it does

- **Keeps your API key on your server.** The app never contains the key. It only knows the adapter's URL.
- **Fetches at request time.** Every list, search or wallpaper the app shows is read from the API when the app asks for it.
- **Maps the JSON** to the shape your template already expects (`config.php` → `output`), so most templates need only a new base URL.
- **Caches API responses on disk for at most 24 hours.** Wallpapers that NexWall removes or changes drop out of your app within a day. A 404 or 403 from the API deletes the cached copy at once.
- **Passes quota and plan details through.** On a 429 (quota used up) or a 403 (content needs a higher plan), you get `upgrade_url`, `upgrade_plan`, `upgrade_price` and `retry_after`.
- **Limits requests per client IP** (IPv6 counted per /64) and caps how many pages a list can go. Optionally it also caps the API calls of all visitors together (`upstream_limit`), so others cannot use up your daily quota. These limits slow crawlers down; they cannot stop a crawler that uses many IP addresses.

## What it does not do (and why)

- **It does not import, sync or mirror the catalogue into your template's database or admin panel.** Many templates have an "add wallpaper" admin page, and it is tempting to fill it with everything from the API. This adapter is not built for that: the app asks, the adapter fetches, and the short cache expires. What you may store, and for how long, is set by the [NexWall Developer API License](https://nexwall.kodnextech.com/wallpaper-api/license).
- **It does not download or store image files.** Only JSON is cached. The app loads `image_url` and `thumbnail_url` directly.
- **It is not a public API for other developers.** Run it as the private backend of your own app(s). Do not offer it to other people under your own brand, and do not share your key. Every developer, including every buyer of a template, needs their own NexWall key.
- **It does not expose catalogue-sync features.** `updated_since` and other parameters outside the allow-list are never forwarded.

You remain responsible for how your app uses the API. Read the full [licence](https://nexwall.kodnextech.com/wallpaper-api/license) before you publish.

## Requirements

- PHP 8.0 or newer (tested on 8.2, 8.3 and 8.4). PHP 7.x cannot run it: `api.php` stops with a parse error before `config.php` is read.
- The `curl` extension, or `allow_url_fopen = On` (the adapter falls back to it)
- A folder PHP can write to (for the cache and rate-limit counters)
- Outgoing HTTPS allowed to `nexwall.kodnextech.com` (most shared hosts allow it; `tests/live-check.php` tells you)

## Setup in 5 steps

1. **Get an API key.** Register at https://nexwall.kodnextech.com/developers/register. The Free plan (100 requests/day, no card) is enough for building and testing. A published app with real users will usually need Pro; see [How many API requests the adapter makes](#how-many-api-requests-the-adapter-makes).
2. **Upload the files.** Create a folder such as `public_html/nexwall/` and upload `api.php`, `.htaccess` and the `cache/` folder. Copy `config.example.php` to `config.php` in the same folder.
3. **Edit `config.php`.** Paste your key into `'api_key'`. If you can, move the cache outside the web root, for example `'cache_dir' => dirname(__DIR__, 2) . '/nexwall-cache'`, and make that folder writable (755 or 775, depending on your host).
4. **Check it.** Open `https://your-site.com/nexwall/api.php/health` and look for `"ok": true`. Then open `https://your-site.com/nexwall/api.php/categories`. You should see your categories as JSON. If you have SSH, also run `php tests/live-check.php --with-key`.
5. **Point your app at it.** Set the app's base URL to `https://your-site.com/nexwall/api.php/` (see [Point your app at the adapter](#point-your-app-at-the-adapter)). If the template expects other field names, change `output` in `config.php` (see [Field mapping](#field-mapping)). No app code change is needed for that.

## Endpoints

Every action works three ways:
- query style: `api.php?action=latest`
- path style: `api.php/latest`
- pretty URLs (`/nexwall/latest`), if you enable the rewrite lines in `.htaccess`

| Action | Example | NexWall API call |
| --- | --- | --- |
| `categories` | `api.php/categories` | `GET /categories` |
| `wallpapers` | `api.php/wallpapers?category_id=5&page=2` or `api.php/categories/5/wallpapers?page=2` | `GET /wallpapers?category_id=5&page=2` |
| `latest` | `api.php/latest?page=1` | `GET /wallpapers?sort=newest` |
| `popular` | `api.php/popular?page=1` | `GET /wallpapers?sort=popular` |
| `random` | `api.php/random?per_page=10` | `GET /wallpapers?sort=random` (no paging) |
| `search` | `api.php/search?q=krishna&page=1` | `GET /wallpapers?search=krishna` |
| `wallpaper` | `api.php/wallpapers/1042` or `?action=wallpaper&id=1042` | `GET /wallpapers/1042` |
| `live` | `api.php/live?page=1` (needs Ultra and `allow_live => true`) | `GET /wallpapers?type=live` |
| `health` | `api.php/health` | none: checks PHP, HTTP client, cache folder, key present |

Parameters:

| Parameter | Notes |
| --- | --- |
| `page` | 1, 2, 3 … Lists stop at `max_page` (default 50); later pages come back empty. |
| `per_page` | 1 to `per_page_max` (default 50). Larger values are lowered. |
| `offset` | Alternative to `page` for templates that page by offset: `offset=40&per_page=20` means page 3. |
| `category_id` | A NexWall category id. `0` or empty means all categories. |
| `q` or `search` | 2 to 100 characters. |
| `sort` | On `wallpapers`: `newest` (default), `oldest`, `popular` or `random`. |
| `type` | `image` or `live`. With `allow_live => false` (default), every list asks for images only. |

The adapter also accepts POST, with form fields or a JSON body, and treats it like GET. This helps templates that send every request as POST.

**Default answer** for a list (`api.php/categories/5/wallpapers?page=2`):

```json
{
  "status": "ok",
  "paging": { "page": 2, "per_page": 20, "last_page": 3, "total": 55, "has_more": true },
  "data": [
    {
      "id": 1042,
      "image": "https://img.kodnextech.com/wallpapers/example.jpg",
      "thumb": "https://img.kodnextech.com/thumbnails/example-thumb.webp",
      "category_id": 5,
      "category": "AMOLED Dark",
      "tags": ["dark", "abstract", "amoled"],
      "type": "image",
      "video": null,
      "width": 1440,
      "height": 2560,
      "premium": false
    }
  ]
}
```

Response headers: `X-Cache` shows where the answer came from:
- `HIT`: from the cache
- `MISS`: fresh from the API
- `STALE`: the last good copy, used when the API failed
- `SKIP`: an empty page past `max_page`

`Age` gives the age of the copy in seconds.

## Point your app at the adapter

### Flutter templates (including Flutter + Firebase)

Keep Firebase for what it is good at: sign-in, favourites, notifications, remote config. Replace only the Firestore queries that load categories and wallpapers with HTTP calls to the adapter.

```dart
import 'dart:convert';
import 'package:http/http.dart' as http;

const adapterBase = 'https://your-site.com/nexwall/api.php';

class Wallpaper {
  final int id;
  final String image;
  final String? thumb;
  final String? category;
  Wallpaper.fromJson(Map<String, dynamic> j)
      : id = j['id'] as int,
        image = j['image'] as String,
        thumb = j['thumb'] as String?,
        category = j['category'] as String?;
}

Future<(List<Wallpaper>, bool)> fetchWallpapers({int? categoryId, int page = 1}) async {
  final uri = Uri.parse('$adapterBase/wallpapers').replace(queryParameters: {
    if (categoryId != null) 'category_id': '$categoryId',
    'page': '$page',
  });
  final res = await http.get(uri, headers: {'Accept': 'application/json'});
  final body = jsonDecode(res.body) as Map<String, dynamic>;
  if (res.statusCode != 200) {
    throw Exception(body['message'] ?? 'Could not load wallpapers');
  }
  final items = (body['data'] as List).map((e) => Wallpaper.fromJson(e)).toList();
  final hasMore = (body['paging'] as Map<String, dynamic>)['has_more'] == true;
  return (items, hasMore);
}
```

Favourites: store only the wallpaper **id** in Firestore (or locally). When the favourites screen opens, load each one through `api.php/wallpapers/{id}`, which is cached by the adapter. If the answer is 404, the wallpaper was removed, so delete the favourite.

If your template's models use other field names, either rename them in `fromJson` or change `output` in `config.php`. Example 3 below returns a bare JSON array.

### Android templates (Java or Kotlin, Retrofit or Volley)

Most Android templates keep the server URL in one constants or config class. Set it to the adapter, with a trailing slash:

```kotlin
// Retrofit
val retrofit = Retrofit.Builder()
    .baseUrl("https://your-site.com/nexwall/api.php/")
    .addConverterFactory(GsonConverterFactory.create())
    .build()

interface WallpaperApi {
    @GET("categories") suspend fun categories(): CategoryList
    @GET("wallpapers") suspend fun wallpapers(@Query("category_id") categoryId: Int?, @Query("page") page: Int): WallpaperPage
    @GET("latest") suspend fun latest(@Query("page") page: Int): WallpaperPage
    @GET("search") suspend fun search(@Query("q") q: String, @Query("page") page: Int): WallpaperPage
}

data class CategoryList(val data: List<Category>)
data class Category(val id: Int, val name: String, val image: String?, val count: Int)
data class WallpaperPage(val data: List<Wallpaper>, val paging: Paging)
data class Wallpaper(val id: Int, val image: String, val thumb: String?, val category: String?)
data class Paging(val page: Int, val last_page: Int, val has_more: Boolean)
```

If the template's Java model classes expect other names (for example `image_upload` or `category_name`), leave the app code alone and map the names in `config.php` (Example 2). If your host does not pass path info to PHP (`api.php/categories` gives a 404), use query style instead: `api.php?action=categories`.

### PHP-admin templates (the app talks to the template's own admin API)

Keep the admin panel for settings, ads, notifications and anything else that is yours. Put the adapter next to it, for example in `/nexwall/`, and send only the wallpaper and category requests there:

- If the app has separate URLs for wallpapers and categories, change those URLs to the adapter. Then set `action_aliases`, `param_aliases` and `output` so the adapter answers with the JSON the app already expects. The app's model code then stays the same.
- If the app sends everything to one admin endpoint with an action parameter (for example `?get_wallpapers` or `action=get_recent`), move just the wallpaper actions to the adapter's URL. `action_aliases` covers the template's own action names, including flag-style calls like `api.php?get_wallpapers&page=2`.
- **Do not copy NexWall wallpapers into the admin panel's database tables**, even with a script. See [What it does not do](#what-it-does-not-do-and-why).

To find the JSON your app expects, open the template's current API URL in a browser, or read the app's model classes or the template documentation. Then copy the field names into `output`.

## Field mapping

Each entry in `category_fields`, `wallpaper_fields` and `paging_fields` is `"your key" => "spec"`:

| Spec | Meaning | Example |
| --- | --- | --- |
| `image_url` | A field of the API item | `'image' => 'image_url'` |
| `category.name` | A nested field (dot path) | `'category_name' => 'category.name'` |
| `=text` | A fixed value (always a string) | `'featured' => '=0'` |
| `@has_more`, `@next_page` | Computed from the API's paging (paging fields only) | `'next' => '@next_page'` |
| `…\|string` | Turn into text (`null` becomes `""`, `true`/`false` become `"1"`/`"0"`) | `'image_id' => 'id\|string'` |
| `…\|int` | Turn into a number (`null` becomes `0`) | `'is_premium' => 'is_premium\|int'` |
| `…\|bool` | Turn into `true`/`false` | |
| `…\|split` / `…\|join` | Comma text to array / array to comma text | `'tags' => 'tags\|split'` |

Fields of a NexWall wallpaper you can map:
- identity and images: `id`, `category_id`, `image_url`, `thumbnail_url`, `type` (`image` or `live`)
- live wallpapers: `video_url`, `video_thumbnail_url`, `duration_seconds`
- details: `tags` (comma text), `resolution`, `width`, `height`, `aspect_ratio`, `file_size` (KB), `is_premium`
- category: `category.id`, `category.name`, `category.slug`

Category fields: `id`, `name`, `slug`, `cover_image_url`, `wallpaper_count`, `is_premium`. Paging fields: `current_page`, `last_page`, `per_page`, `total`. The full schema is in the [OpenAPI file](https://nexwall.kodnextech.com/openapi.json).

Each `*_fields` map and each envelope you set **replaces** the default as a whole. Default keys you did not list do not appear.

### Example 1: the default shape

Shown under [Endpoints](#endpoints). Good for new code.

### Example 2: "status + posts" shape (common in PHP-admin templates)

The app expects:

```json
{ "status": "ok", "count_total": 120, "pages": 6, "posts": [
  { "image_id": "1042", "image_upload": "https://…", "image_thumb": "https://…", "category_name": "AMOLED Dark", "tags": "dark, amoled", "featured": "0" } ] }
```

`config.php`:

```php
'action_aliases' => ['get_wallpapers' => 'wallpapers', 'get_recent' => 'latest', 'get_category' => 'categories', 'get_search' => 'search'],
'param_aliases' => ['cat_id' => 'category_id', 'keyword' => 'q', 'count' => 'per_page'],
'output' => [
    'envelope' => ['status' => 'ok'],
    'list_key' => 'posts',
    'paging_key' => '',                       // paging fields at the top level
    'paging_fields' => ['count_total' => 'total', 'pages' => 'last_page'],
    'wallpaper_fields' => [
        'image_id' => 'id|string',
        'image_upload' => 'image_url',
        'image_thumb' => 'thumbnail_url|string',
        'category_name' => 'category.name|string',
        'tags' => 'tags|string',
        'featured' => '=0',
    ],
    'category_fields' => [
        'cid' => 'id|string',
        'category_name' => 'name',
        'category_image' => 'cover_image_url|string',
        'total_wallpaper' => 'wallpaper_count|string',
    ],
],
```

### Example 3: bare JSON array (common in small Flutter apps)

The app expects `[{"id": 1042, "url": "https://…", "thumbnail": "https://…", "category": "AMOLED Dark"}]`:

```php
'output' => [
    'list_key' => '',      // the answer is the array itself
    'single_key' => '',    // action=wallpaper returns the object itself
    'wallpaper_fields' => ['id' => 'id', 'url' => 'image_url', 'thumbnail' => 'thumbnail_url', 'category' => 'category.name'],
    'category_fields' => ['id' => 'id', 'title' => 'name', 'cover' => 'cover_image_url'],
],
```

A bare array has no paging info. Most apps then stop loading when a page comes back with fewer items than `per_page`.

### Example 4: paging under `meta`, camelCase keys

```php
'output' => [
    'envelope' => [],
    'list_key' => 'items',
    'paging_key' => 'meta',
    'paging_fields' => ['currentPage' => 'current_page', 'lastPage' => 'last_page', 'nextPage' => '@next_page'],
    'wallpaper_fields' => ['id' => 'id', 'imageUrl' => 'image_url', 'thumbUrl' => 'thumbnail_url', 'isLive' => 'type', 'videoUrl' => 'video_url'],
],
```

## Errors and upgrade info

Errors use `error_envelope` plus `error` and `message`:

| HTTP | `error` | When |
| --- | --- | --- |
| 401 | `unauthorized` | `app_token` is set and the app did not send it |
| 403 | `plan_upgrade_required` | The content needs a higher NexWall plan (a premium category on Free, or live on Pro). Includes `required_plan`, `current_plan`, `upgrade_url`, `upgrade_plan`, `upgrade_price`. |
| 404 | `not_found`, `unknown_action`, `live_disabled` | Wallpaper removed or not on your plan; unknown action; live turned off |
| 405 | `method_not_allowed` | Not GET, HEAD, POST or OPTIONS |
| 422 | `invalid_*`, `missing_*`, `invalid_request` | Bad page, id, sort or search text |
| 429 | `too_many_requests` | **This adapter's** per-IP limit. Includes `retry_after`. |
| 429 | `rate_limit_exceeded`, `per_minute_limit_exceeded` | **Your NexWall quota** is used up. Includes `retry_after`, `upgrade_url`, `upgrade_plan`, `upgrade_price`, `resets_at`, `remaining_requests_today` (when the API sends them). |
| 503 | `busy` | **This adapter's** `upstream_limit` is reached and nothing is cached for the request. Includes `retry_after`. |
| 500 | `not_configured` | No API key in `config.php` |
| 500 | `config_error` | `config.php` has a PHP error, for example a key without quotes. The details go to the PHP error log, never the key itself. |
| 500 | `internal_error` | An unexpected PHP error. The class, file and line go to the PHP error log. |
| 502 | `upstream_auth_failed` | NexWall rejected the key. Check `config.php`. |
| 502 | `upstream_unavailable`, `upstream_error`, `bad_upstream_response` | The API could not be reached or failed |

When the NexWall quota runs out (or the API is down) and a copy younger than 24 hours is in the cache, the adapter serves that copy instead, so the app keeps working. In that case it adds these headers:
- `X-Cache: STALE`
- `X-NexWall-Quota: exceeded` (quota only)
- `X-NexWall-Upgrade-Url`

Quota, plan and key problems are written to the PHP error log as `[nexwall-adapter] …`. The key itself is never logged, and it is replaced with `[hidden]` if an API message ever contains it. The upgrade link is meant for you, the app owner. Most apps should show users a plain "try again later" message.

## Caching and removals

| Kind | Default | Notes |
| --- | --- | --- |
| `categories` | 6 hours | |
| `list` (latest, popular, category pages) | 30 minutes | |
| `search` | 30 minutes | |
| `random` | 5 minutes | Random results repeat for that long |
| `wallpaper` (one by id) | 1 hour | |

- **The 24-hour cap is built in.** Any value above 86400 seconds in `config.php` is lowered to 24 hours, and copies older than 24 hours are never served, not even when the API is down.
- **Removals take effect.** When the API answers 404 or 403 for something, the cached copy is deleted at once and the error is passed on. Everything else refreshes when its cache time runs out.
- **Clean-up.** About once every 50 fresh API answers, the adapter deletes cache files older than 24 hours. Set `gc_probability` in `config.php` to change this.
- **Old answers after a key or plan change.** The cache key includes a hash of your API key, so a new key never gets the old key's answers. After upgrading the plan on the same key, delete the `cache/responses` folder to see the new categories at once.
- **Keep copies in the app short-lived too.** Do not keep API lists for weeks in the app or in your own database. Drop items the adapter no longer returns. Check the [licence](https://nexwall.kodnextech.com/wallpaper-api/license) for what you may keep.

## How many API requests the adapter makes

Each different request costs **at most one** API call per cache period, however many people use the app. A request is different when its action, category, page, search text or per_page differ. Some worked examples (our arithmetic, not a measurement):

| Setup | Worst case per day |
| --- | --- |
| Categories list, 6-hour cache | 4 |
| 20 categories × first 3 pages, 30-minute cache | 20 × 3 × 48 = 2,880 |
| Same, 6-hour cache (`'list' => 21600`) | 20 × 3 × 4 = 240 |
| Latest + popular, first 5 pages each, 30-minute cache | 2 × 5 × 48 = 480 |

The Free plan (100 requests/day) works for building and testing. A published app with real users will usually need Pro (10,000/day) or Ultra (50,000/day, and live MP4 wallpapers). Your developer dashboard shows the real numbers. Longer cache times cut requests, but removed wallpapers then take longer to disappear (never more than 24 hours).

Requests the cache cannot answer (a new search text, a new page, an unknown id) each cost one API call. One IP address can cause at most `rate_limit` calls (default 60 a minute, 3,000 a day), but many addresses together can use up your daily quota. `upstream_limit` in `config.php` caps the calls of all visitors together: a per-minute value slows a flood down, and a per-day value a little below your plan's quota (for example `'per_day' => 8000` on Pro) keeps headroom for your other apps and keys. Over the limit, the adapter serves cached copies or answers `503 busy` until the next minute or day.

## Security notes

- **The key stays on the server.**
  - It lives only in `config.php` or the `NEXWALL_API_KEY` environment variable.
  - Never put it in the APK, IPA or web JavaScript.
  - Keep it in quotes. If `config.php` has a PHP error (a key pasted without quotes is the usual one), the adapter answers `500 config_error` and logs only the error type and line, because PHP's own message would contain the key.
  - The adapter turns off `display_errors` while it handles a request, so PHP warnings do not end up in its JSON answers.
- **What `.htaccess` blocks (Apache and LiteSpeed):** `config.php` and copies of it (`config.php.bak`, `config.php~`, `config.old.php` …), `error_log` and `*.log` files, dotfiles, backups and archives, and the `tests/` (with mod_rewrite) and `cache/` folders. Many cPanel hosts write PHP errors to a file called `error_log` next to the script; without this rule anyone could read it.
- **Without `.htaccess` (Nginx, or Apache with `AllowOverride None`):**
  - `config.php` is still safe while PHP runs it, because it prints nothing. A copy with another ending, such as `config.php.bak`, would be sent as plain text, so do not leave copies there.
  - The scripts in `tests/` only run from the command line; over the web they answer 404.
  - Add rules like these before the `location ~ \.php$` block:
    ```nginx
    location ~ ^/nexwall/(config|error_log|tests/|cache/|\.) { return 404; }
    location ~ ^/nexwall/.*(~|\.(bak|old|orig|save|swp|log|zip|tar|gz|sql))$ { return 404; }
    ```
- **Better still, keep the secrets outside `public_html`.**
  - Put the real settings in a file outside the web root and make `config.php` a single line: `<?php return require '/home/youruser/nexwall-config.php';`
  - Or set the environment variable `NEXWALL_ADAPTER_CONFIG` to that file's path.
  - The same goes for `cache_dir` (see step 3).
- **`app_token` only slows people down.** Anyone can pull it out of an APK. The per-IP limit, `max_page` and `upstream_limit` protect your quota. Nothing stops a patient crawler with many IP addresses from reading what the adapter serves.
- **Set `trust_proxy_header` only behind a real proxy**, such as `HTTP_CF_CONNECTING_IP` on Cloudflare. The header is believed only on requests that come from `trusted_proxies` (by default Cloudflare's published ranges for `HTTP_CF_CONNECTING_IP`, and only private or loopback addresses for any other header), so a visitor who reaches your server directly cannot fake an IP. For `X-Forwarded-For`, the adapter uses the right-most address that is not one of your proxies; entries further left can be forged.
- **Nothing else leaves the server.** The adapter calls only `base_url` with the allow-listed parameters, never follows redirects (the key would go along), does not echo request text in errors, and never includes the NexWall API's message for 401. CORS headers are sent only when you set `cors_allow_origin`, and never with credentials.
- **Disk use stays bounded.** Only successful API answers are cached, and they are deleted after 24 hours. Rate-limit counters share at most 256 small files, so requests from very many addresses cannot fill the disk or use up your hosting account's file (inode) limit.

## Testing

```bash
for f in api.php config.example.php tests/*.php; do php -l "$f"; done
php tests/run-tests.php            # offline: 219 checks, no key or internet needed
php tests/live-check.php           # live: one call to the keyless demo endpoint (checks outbound HTTPS)
php tests/live-check.php --with-key  # also /categories through the adapter with the key in config.php
```

`run-tests.php` covers:
- mapping and filters, aliases and path routing
- the cache: hits, expiry, the 24-hour cap, stale copies and clean-up
- removals: a 404 or 403 deletes the cached copy
- 429 and 403 pass-through with upgrade info, and 401 handling with no leaks
- the per-IP limit, including IPv6 /64 grouping
- validation, `max_page`, the parameter allow-list, app token, CORS and health

`security-tests.php` (run by `run-tests.php`) tries what an attacker would: requests aimed at other hosts or paths, the key echoed back by the API, forged proxy headers, floods from many addresses, `upstream_limit`, the `.htaccess` rules, and finally a real web server (`php -S` on 127.0.0.1, which ignores `.htaccess` like Nginx) with a fake API: redirects not followed, `config.php` and `tests/` over the web, and a `config.php` with a key pasted without quotes. It needs `proc_open` and skips that last part without it.

## Troubleshooting

| Symptom | Fix |
| --- | --- |
| `api.php/categories` gives 404 but `api.php?action=categories` works | Your host does not pass path info to PHP. Use query style, or enable the rewrite lines in `.htaccess` and use `?route=` URLs. |
| `"error": "not_configured"` | `config.php` is missing or `api_key` is empty. |
| `"error": "config_error"` | `config.php` has a PHP error. Check that the key is in quotes: `'api_key' => '42\|abc…',`. The PHP error log gives the line. |
| `"error": "busy"` | `upstream_limit` is reached. Raise it in `config.php`, or wait for the next minute or day. |
| `"error": "upstream_auth_failed"` | The key is wrong, revoked or has spaces around it. |
| `"error": "upstream_unavailable"` | Your host blocks outgoing HTTPS. Run `php tests/live-check.php` and ask the host to allow `nexwall.kodnextech.com:443`. |
| `/health` shows `"cache_writable": false` | Make `cache_dir` writable by PHP (755 or 775) or point it to a folder that is. |
| Lists stop at page 50 | That is `max_page`. Raise it in `config.php` if your app really needs deeper paging. |
| Live wallpapers missing | Live needs the Ultra plan and `'allow_live' => true`. |

## Licence

The adapter code is MIT-licensed (see [LICENSE](LICENSE)). The MIT licence covers **this code only**. The wallpapers and the API are covered by the [NexWall Developer API License](https://nexwall.kodnextech.com/wallpaper-api/license).

Docs: https://nexwall.kodnextech.com/wallpaper-api/docs · OpenAPI: https://nexwall.kodnextech.com/openapi.json · Support: support@kodnextech.com
