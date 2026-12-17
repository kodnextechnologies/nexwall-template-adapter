<?php
/**
 * Offline tests for api.php with a fake HTTP layer (no network, no API key needed).
 *
 *   php tests/run-tests.php
 *
 * Exit code 0 = all passed.
 */

declare(strict_types=1);

namespace NexWallAdapter\Tests;

if (PHP_SAPI !== 'cli') { // command line only: never run over the web (Nginx ignores .htaccess)
    http_response_code(404);
    exit;
}

use NexWallAdapter\Adapter;
use NexWallAdapter\FileCache;
use NexWallAdapter\HttpClient;
use NexWallAdapter\HttpResponse;
use NexWallAdapter\Response;

use const NexWallAdapter\MAX_CACHE_AGE;

\define('NEXWALL_ADAPTER_NO_RUN', true);

require dirname(__DIR__) . '/api.php';

final class FakeHttpClient implements HttpClient
{
    /** @var list<HttpResponse|\Throwable> */
    private array $queue = [];
    /** @var list<array{url:string,headers:array<string,string>}> */
    public array $requests = [];

    /** @param array<mixed>|string $body @param array<string,string> $headers */
    public function push(int $status, array|string $body, array $headers = []): void
    {
        $this->queue[] = new HttpResponse($status, array_change_key_case($headers, CASE_LOWER), is_string($body) ? $body : (string) json_encode($body));
    }

    public function fail(string $message): void
    {
        $this->queue[] = new \RuntimeException($message);
    }

    public function get(string $url, array $headers, int $timeout): HttpResponse
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers];
        $next = array_shift($this->queue);
        if ($next === null) {
            throw new \LogicException('FakeHttpClient: nothing queued for ' . $url);
        }
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }

    public function count(): int
    {
        return count($this->requests);
    }
}

// --- tiny test harness ---------------------------------------------------------------------------

$passed = 0;
$failed = 0;
$tempDirs = [];

function check(bool $condition, string $label): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, "  FAIL: {$label}\n");
    }
}

function same(mixed $expected, mixed $actual, string $label): void
{
    check($expected === $actual, $label . ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')');
}

function section(string $title): void
{
    echo "- {$title}\n";
}

function temp_dir(): string
{
    global $tempDirs;
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nexwall-adapter-test-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700, true);
    $tempDirs[] = $dir;

    return $dir;
}

function remove_dir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}

/**
 * @param array<string,mixed> $config
 * @return array{0:Adapter,1:FakeHttpClient,2:\Closure}
 */
function make(array $config = [], ?int &$now = null): array
{
    $now ??= 1_800_000_000;
    $http = new FakeHttpClient();
    $clock = function () use (&$now): int {
        return $now;
    };
    $adapter = new Adapter($config + [
        'api_key' => 'nw_test_SECRET_KEY_123',
        'cache_dir' => temp_dir(),
        'log_errors' => false,
        'gc_probability' => 0,
    ], $http, $clock);

    return [$adapter, $http, $clock];
}

/** @param array<string,mixed> $params */
function get(Adapter $adapter, array $params, string $ip = '203.0.113.7', string $path = ''): Response
{
    return $adapter->handle('GET', $params, ['REMOTE_ADDR' => $ip], $path);
}

// --- fixtures: shaped like the real API (public/openapi.json) --------------------------------------

$categories = [
    'data' => [
        ['id' => 21, 'name' => 'Devotional & Spiritual', 'slug' => 'devotional-spiritual', 'cover_image_url' => 'https://img.example/cover21.webp', 'wallpaper_count' => 431, 'is_premium' => false],
        ['id' => 5, 'name' => 'AMOLED Dark', 'slug' => 'amoled-dark', 'cover_image_url' => null, 'wallpaper_count' => 24, 'is_premium' => true],
    ],
    'plan' => 'free',
    'remaining_requests_today' => 99,
];

function wallpaper(int $id, int $categoryId = 5): array
{
    return [
        'id' => $id,
        'category_id' => $categoryId,
        'image_url' => "https://img.example/w{$id}.webp",
        'thumbnail_url' => "https://img.example/t{$id}.webp",
        'is_premium' => false,
        'type' => 'image',
        'video_url' => null,
        'tags' => 'dark, abstract, amoled',
        'resolution' => '1440x2560',
        'width' => 1440,
        'height' => 2560,
        'category' => ['id' => $categoryId, 'name' => 'AMOLED Dark', 'slug' => 'amoled-dark', 'is_premium' => false],
        'categories' => [],
    ];
}

function page(array $ids, int $current = 1, int $last = 3, int $perPage = 20, int $total = 55): array
{
    return [
        'data' => array_map(fn (int $id): array => wallpaper($id), $ids),
        'current_page' => $current,
        'last_page' => $last,
        'per_page' => $perPage,
        'total' => $total,
        'plan' => 'free',
        'remaining_requests_today' => 98,
    ];
}

echo "NexWall Template Adapter tests\n";

// 1 ------------------------------------------------------------------------------------------------
section('categories: default shape, auth header, key never in output');
[$a, $http] = make();
$http->push(200, $categories);
$r = get($a, ['action' => 'categories']);
same(200, $r->status, 'status');
same('ok', $r->body['status'] ?? null, 'envelope status');
same(2, count($r->body['data'] ?? []), 'two categories');
same(['id' => 21, 'name' => 'Devotional & Spiritual', 'slug' => 'devotional-spiritual', 'image' => 'https://img.example/cover21.webp', 'count' => 431, 'premium' => false], $r->body['data'][0] ?? null, 'category mapping');
same('https://nexwall.kodnextech.com/api/developer/v1/categories', $http->requests[0]['url'] ?? null, 'upstream URL');
same('Bearer nw_test_SECRET_KEY_123', $http->requests[0]['headers']['Authorization'] ?? null, 'Bearer key sent upstream');
same('application/json', $http->requests[0]['headers']['Accept'] ?? null, 'Accept header sent upstream');
check(!str_contains((string) json_encode($r->body) . (string) json_encode($r->headers), 'SECRET_KEY'), 'API key not in response');
same('MISS', $r->headers['X-Cache'] ?? null, 'first call is a MISS');

// 2 ------------------------------------------------------------------------------------------------
section('wallpapers by category: paging, path routing, images only by default');
[$a, $http] = make();
$http->push(200, page([1, 2], 2, 3));
$r = get($a, ['page' => '2'], '203.0.113.7', '/categories/5/wallpapers');
same(200, $r->status, 'status');
$url = $http->requests[0]['url'] ?? '';
parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
same('/api/developer/v1/wallpapers', parse_url($url, PHP_URL_PATH), 'upstream path');
same(['category_id' => '5', 'page' => '2', 'per_page' => '20', 'sort' => 'newest', 'type' => 'image'], $q, 'upstream query');
same(['page' => 2, 'per_page' => 20, 'last_page' => 3, 'total' => 55, 'has_more' => true], $r->body['paging'] ?? null, 'paging block');
same(['id' => 1, 'image' => 'https://img.example/w1.webp', 'thumb' => 'https://img.example/t1.webp', 'category_id' => 5, 'category' => 'AMOLED Dark', 'tags' => ['dark', 'abstract', 'amoled'], 'type' => 'image', 'video' => null, 'width' => 1440, 'height' => 2560, 'premium' => false], $r->body['data'][0] ?? null, 'wallpaper mapping');

// 3 ------------------------------------------------------------------------------------------------
section('cache: second call is a HIT, no upstream request');
[$a, $http] = make([], $now);
$http->push(200, page([1, 2]));
get($a, ['action' => 'latest']);
$r = get($a, ['action' => 'latest']);
same(1, $http->count(), 'only one upstream call');
same('HIT', $r->headers['X-Cache'] ?? null, 'X-Cache HIT');
same(2, count($r->body['data'] ?? []), 'cached data served');

// 4 ------------------------------------------------------------------------------------------------
section('cache: TTL is capped at 24 hours even if config says more');
$now = 1_800_000_000;
[$a, $http] = make(['cache_ttl' => ['list' => 999999], 'stale_if_error' => false], $now);
$http->push(200, page([1]));
get($a, ['action' => 'popular']);
$now += MAX_CACHE_AGE - 1;
get($a, ['action' => 'popular']);
same(1, $http->count(), 'still cached just under 24 h');
$now += 2;
$http->push(200, page([9]));
$r = get($a, ['action' => 'popular']);
same(2, $http->count(), 'refetched after 24 h');
same(9, $r->body['data'][0]['id'] ?? null, 'fresh data after expiry');

// 5 ------------------------------------------------------------------------------------------------
section('cache: normal TTL expiry refetches');
$now = 1_800_000_000;
[$a, $http] = make(['cache_ttl' => ['list' => 60]], $now);
$http->push(200, page([1]));
get($a, ['action' => 'latest']);
$now += 61;
$http->push(200, page([2]));
$r = get($a, ['action' => 'latest']);
same(2, $http->count(), 'refetched after TTL');
same('MISS', $r->headers['X-Cache'] ?? null, 'X-Cache MISS');

// 6 ------------------------------------------------------------------------------------------------
section('removals: 404 drops the cached wallpaper at once');
$now = 1_800_000_000;
[$a, $http] = make(['cache_ttl' => ['wallpaper' => 60]], $now);
$http->push(200, ['data' => wallpaper(77), 'plan' => 'free', 'remaining_requests_today' => 90]);
$r = get($a, [], '203.0.113.7', '/wallpapers/77');
same(77, $r->body['data']['id'] ?? null, 'single wallpaper served');
$now += 61;
$http->push(404, ['success' => false, 'status' => 404, 'message' => 'Wallpaper not found']);
$r = get($a, ['action' => 'wallpaper', 'id' => '77']);
same(404, $r->status, '404 passed on (no stale copy for removed content)');
same('not_found', $r->body['error'] ?? null, 'error code');
$http->push(404, ['success' => false, 'status' => 404, 'message' => 'Wallpaper not found']);
$r = get($a, ['action' => 'wallpaper', 'id' => '77']);
same(3, $http->count(), 'cache entry was deleted, API asked again');

// 7 ------------------------------------------------------------------------------------------------
section('upstream 429: passed through with upgrade info when nothing is cached');
[$a, $http] = make();
$http->push(429, [
    'success' => false, 'status' => 429, 'error' => 'rate_limit_exceeded', 'message' => 'Daily limit reached.',
    'remaining_requests_today' => 0, 'upgrade_url' => 'https://nexwall.kodnextech.com/developers/upgrade?plan=premium&src=429',
    'upgrade_plan' => 'premium', 'upgrade_price' => '₹449/mo · $5.49/mo',
    'quota' => ['plan' => 'free', 'limit' => 100, 'used' => 100, 'remaining' => 0, 'resets_at' => '2027-01-01T00:00:00+05:30'],
], ['Retry-After' => '3600']);
$r = get($a, ['action' => 'latest']);
same(429, $r->status, 'status 429');
same('rate_limit_exceeded', $r->body['error'] ?? null, 'error code');
same('https://nexwall.kodnextech.com/developers/upgrade?plan=premium&src=429', $r->body['upgrade_url'] ?? null, 'upgrade_url');
same('premium', $r->body['upgrade_plan'] ?? null, 'upgrade_plan');
same(3600, $r->body['retry_after'] ?? null, 'retry_after in body');
same('3600', $r->headers['Retry-After'] ?? null, 'Retry-After header');
same('error', $r->body['status'] ?? null, 'error envelope');
same('no-store', $r->headers['Cache-Control'] ?? null, 'errors are not cacheable');
$http->push(200, page([1]));
get($a, ['action' => 'latest']);
same(2, $http->count(), 'the 429 was not cached');

// 8 ------------------------------------------------------------------------------------------------
section('upstream 429: stale copy (< 24 h) keeps the app working, with quota headers');
$now = 1_800_000_000;
[$a, $http] = make(['cache_ttl' => ['list' => 60]], $now);
$http->push(200, page([1, 2]));
get($a, ['action' => 'latest']);
$now += 3600;
$http->push(429, ['error' => 'rate_limit_exceeded', 'message' => 'Daily limit reached.', 'upgrade_url' => 'https://nexwall.kodnextech.com/developers/upgrade?plan=premium&src=429'], ['Retry-After' => '60']);
$r = get($a, ['action' => 'latest']);
same(200, $r->status, 'stale copy served');
same('STALE', $r->headers['X-Cache'] ?? null, 'X-Cache STALE');
same('exceeded', $r->headers['X-NexWall-Quota'] ?? null, 'quota header');
same('https://nexwall.kodnextech.com/developers/upgrade?plan=premium&src=429', $r->headers['X-NexWall-Upgrade-Url'] ?? null, 'upgrade header');

// 9 ------------------------------------------------------------------------------------------------
section('upstream 403: plan info passed through, cache dropped');
[$a, $http] = make();
$http->push(403, [
    'success' => false, 'status' => 403, 'error' => 'Forbidden', 'message' => 'This category needs Pro.',
    'required_plan' => 'premium', 'current_plan' => 'free', 'upgrade_plan' => 'premium',
    'upgrade_url' => 'https://nexwall.kodnextech.com/developers/upgrade?plan=premium&src=403', 'upgrade_price' => '₹449/mo · $5.49/mo',
]);
$r = get($a, ['action' => 'wallpapers', 'category_id' => '5']);
same(403, $r->status, 'status 403');
same('plan_upgrade_required', $r->body['error'] ?? null, 'error code');
same('premium', $r->body['required_plan'] ?? null, 'required_plan');
same('free', $r->body['current_plan'] ?? null, 'current_plan');
same('https://nexwall.kodnextech.com/developers/upgrade?plan=premium&src=403', $r->body['upgrade_url'] ?? null, 'upgrade_url');

// 10 -----------------------------------------------------------------------------------------------
section('pass_upgrade_info = false hides plan details');
[$a, $http] = make(['pass_upgrade_info' => false]);
$http->push(403, ['message' => 'Needs Pro.', 'required_plan' => 'premium', 'upgrade_url' => 'https://nexwall.kodnextech.com/x']);
$r = get($a, ['action' => 'wallpapers', 'category_id' => '5']);
check(!isset($r->body['upgrade_url']) && !isset($r->body['required_plan']), 'no upgrade fields');

// 11 -----------------------------------------------------------------------------------------------
section('per-IP rate limit (IPv6 grouped per /64)');
$now = 1_800_000_000 - (1_800_000_000 % 60); // start of a minute
[$a, $http] = make(['rate_limit' => ['per_minute' => 3, 'per_day' => 0]], $now);
$http->push(200, page([1]));
for ($i = 0; $i < 3; $i++) {
    $r = get($a, ['action' => 'latest'], '198.51.100.1');
}
same(200, $r->status, 'third request allowed');
$r = get($a, ['action' => 'latest'], '198.51.100.1');
same(429, $r->status, 'fourth request blocked');
same('too_many_requests', $r->body['error'] ?? null, 'adapter error code');
same('60', $r->headers['Retry-After'] ?? null, 'Retry-After until next minute');
$r = get($a, ['action' => 'latest'], '198.51.100.2');
same(200, $r->status, 'another IP is not affected');
$r = get($a, ['action' => 'latest'], '::ffff:198.51.100.1');
same(429, $r->status, 'IPv4-mapped IPv6 counts as the same IPv4');
get($a, ['action' => 'latest'], '2001:db8:1:2::10');
get($a, ['action' => 'latest'], '2001:db8:1:2::11');
get($a, ['action' => 'latest'], '2001:db8:1:2:aaaa::1');
$r = get($a, ['action' => 'latest'], '2001:db8:1:2:ffff::9');
same(429, $r->status, 'same /64 shares one bucket');
$r = get($a, ['action' => 'latest'], '2001:db8:1:3::10');
same(200, $r->status, 'other /64 is separate');
$now += 60;
$r = get($a, ['action' => 'latest'], '198.51.100.1');
same(200, $r->status, 'allowed again next minute');
same(1, $http->count(), 'rate-limited and cached calls never reached the API');

// 12 -----------------------------------------------------------------------------------------------
section('validation happens before any API call');
[$a, $http] = make();
same(422, get($a, ['action' => 'wallpaper', 'id' => 'abc'])->status, 'bad id');
same(422, get($a, ['action' => 'wallpaper'])->status, 'missing id');
same(422, get($a, ['action' => 'search', 'q' => 'a'])->status, 'search too short');
same(422, get($a, ['action' => 'search'])->status, 'search without q');
same(422, get($a, ['action' => 'latest', 'page' => '0'])->status, 'page 0');
same(422, get($a, ['action' => 'wallpapers', 'sort' => 'drop table'])->status, 'bad sort');
same(404, get($a, ['action' => 'export_everything'])->status, 'unknown action');
same(404, get($a, ['action' => 'live'])->status, 'live disabled by default');
same(405, $a->handle('DELETE', ['action' => 'latest'], ['REMOTE_ADDR' => '203.0.113.7'])->status, 'DELETE not allowed');
same(0, $http->count(), 'no upstream calls for invalid requests');

// 13 -----------------------------------------------------------------------------------------------
section('per_page clamp, max_page, offset paging, no catalogue-sync parameter');
[$a, $http] = make(['max_page' => 5]);
$http->push(200, page([1], 1, 40, 50, 2000));
$r = get($a, ['action' => 'wallpapers', 'per_page' => '500', 'updated_since' => '2020-01-01', 'resolution' => '4k']);
parse_str((string) parse_url($http->requests[0]['url'], PHP_URL_QUERY), $q);
same('50', $q['per_page'] ?? null, 'per_page clamped to per_page_max');
check(!isset($q['updated_since']) && !isset($q['resolution']), 'only allow-listed parameters are forwarded');
same(5, $r->body['paging']['last_page'] ?? null, 'last_page capped at max_page');
$r = get($a, ['action' => 'wallpapers', 'page' => '6']);
same(200, $r->status, 'page past max_page answers 200');
same([], $r->body['data'] ?? null, '... with an empty list');
same(false, $r->body['paging']['has_more'] ?? null, '... and has_more false');
same(1, $http->count(), '... without calling the API');
$http->push(200, page([3], 3, 5, 10, 50));
get($a, ['action' => 'latest', 'offset' => '20', 'per_page' => '10']);
parse_str((string) parse_url($http->requests[1]['url'], PHP_URL_QUERY), $q);
same('3', $q['page'] ?? null, 'offset 20 / per_page 10 = page 3');

// 14 -----------------------------------------------------------------------------------------------
section('random and search map to the right API sort/search');
[$a, $http] = make();
$http->push(200, page([4], 1, 1));
get($a, ['action' => 'random', 'page' => '7', 'per_page' => '5']);
parse_str((string) parse_url($http->requests[0]['url'], PHP_URL_QUERY), $q);
same('random', $q['sort'] ?? null, 'sort=random');
check(!isset($q['page']), 'page not sent for random');
$http->push(200, page([5], 1, 1));
get($a, ['action' => 'search', 'q' => '  hanuman ']);
parse_str((string) parse_url($http->requests[1]['url'], PHP_URL_QUERY), $q);
same('hanuman', $q['search'] ?? null, 'search term trimmed');

// 15 -----------------------------------------------------------------------------------------------
section('custom mapping: aliases, filters, fixed values, top-level paging');
[$a, $http] = make([
    'action_aliases' => ['get_wallpapers' => 'wallpapers', 'get_category' => 'categories'],
    'param_aliases' => ['cat_id' => 'category_id', 'keyword' => 'q'],
    'output' => [
        'envelope' => ['status' => 'ok'],
        'list_key' => 'posts',
        'paging_key' => '',
        'paging_fields' => ['count_total' => 'total', 'pages' => 'last_page', 'next' => '@next_page'],
        'wallpaper_fields' => [
            'image_id' => 'id|string', 'image_upload' => 'image_url', 'image_thumb' => 'thumbnail_url|string',
            'category_name' => 'category.name', 'tags' => 'tags|string', 'featured' => '=0', 'is_premium' => 'is_premium|int',
            'video' => 'video_url|string',
        ],
        'category_fields' => ['cid' => 'id|string', 'category_name' => 'name', 'category_image' => 'cover_image_url|string'],
    ],
]);
$http->push(200, page([11, 12], 1, 2, 20, 30));
$r = get($a, ['get_wallpapers' => '', 'cat_id' => '5', 'keyword' => 'dark']);
parse_str((string) parse_url($http->requests[0]['url'], PHP_URL_QUERY), $q);
same('5', $q['category_id'] ?? null, 'cat_id alias');
same('dark', $q['search'] ?? null, 'keyword alias');
same(['status', 'count_total', 'pages', 'next', 'posts'], array_keys($r->body), 'top-level keys');
same(['image_id' => '11', 'image_upload' => 'https://img.example/w11.webp', 'image_thumb' => 'https://img.example/t11.webp', 'category_name' => 'AMOLED Dark', 'tags' => 'dark, abstract, amoled', 'featured' => '0', 'is_premium' => 0, 'video' => ''], $r->body['posts'][0] ?? null, 'mapped item');
same(2, $r->body['next'] ?? null, '@next_page');
$http->push(200, $categories);
$r = get($a, ['action' => 'get_category']);
same(['cid' => '5', 'category_name' => 'AMOLED Dark', 'category_image' => ''], $r->body['posts'][1] ?? null, 'category mapping with null -> ""');

// 16 -----------------------------------------------------------------------------------------------
section('bare JSON array output (list_key = "")');
[$a, $http] = make(['output' => ['list_key' => '', 'single_key' => '', 'wallpaper_fields' => ['id' => 'id', 'url' => 'image_url']]]);
$http->push(200, page([21, 22]));
$r = get($a, ['action' => 'latest']);
same([['id' => 21, 'url' => 'https://img.example/w21.webp'], ['id' => 22, 'url' => 'https://img.example/w22.webp']], $r->body, 'bare array');
$http->push(200, ['data' => wallpaper(23)]);
$r = get($a, ['action' => 'wallpaper', 'id' => '23']);
same(['id' => 23, 'url' => 'https://img.example/w23.webp'], $r->body, 'bare object');

// 17 -----------------------------------------------------------------------------------------------
section('API down: stale copy within 24 h, error after');
$now = 1_800_000_000;
[$a, $http] = make(['cache_ttl' => ['categories' => 60]], $now);
$http->push(200, $categories);
get($a, ['action' => 'categories']);
$now += 600;
$http->fail('Connection timed out');
$r = get($a, ['action' => 'categories']);
same(200, $r->status, 'stale served on network error');
same('STALE', $r->headers['X-Cache'] ?? null, 'X-Cache STALE');
$now += MAX_CACHE_AGE;
$http->push(503, '<html>maintenance</html>');
$r = get($a, ['action' => 'categories']);
same(502, $r->status, 'no copy older than 24 h is served');
same('upstream_error', $r->body['error'] ?? null, 'error code');

// 18 -----------------------------------------------------------------------------------------------
section('bad key (401) becomes 502 without leaking anything');
[$a, $http] = make();
$http->push(401, ['success' => false, 'status' => 401, 'message' => 'Invalid API key nw_test_SECRET_KEY_123']);
$r = get($a, ['action' => 'categories']);
same(502, $r->status, 'status 502');
same('upstream_auth_failed', $r->body['error'] ?? null, 'error code');
check(!str_contains((string) json_encode($r->body), 'SECRET_KEY'), 'upstream message with key not echoed');

// 19 -----------------------------------------------------------------------------------------------
section('setup states: no key, app token, health, index, CORS');
[$a, $http] = make(['api_key' => '']);
$r = get($a, ['action' => 'latest']);
same(500, $r->status, 'no key -> 500 not_configured');
same('not_configured', $r->body['error'] ?? null, 'error code');
$r = get($a, ['action' => 'health']);
same(false, $r->body['api_key_set'] ?? null, 'health shows missing key');
same(true, $r->body['cache_writable'] ?? null, 'health: cache writable');
[$a, $http] = make(['app_token' => 's3cret', 'cors_allow_origin' => 'https://example.com']);
same(401, get($a, ['action' => 'latest'])->status, 'missing app token');
$http->push(200, page([1]));
$r = $a->handle('GET', ['action' => 'latest'], ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_X_APP_TOKEN' => 's3cret']);
same(200, $r->status, 'app token via header');
same('https://example.com', $r->headers['Access-Control-Allow-Origin'] ?? null, 'CORS header');
$r = get($a, []);
same('NexWall Template Adapter', $r->body['name'] ?? null, 'index answers without the API');
same(204, $a->handle('OPTIONS', [], ['REMOTE_ADDR' => '203.0.113.7'])->status, 'OPTIONS preflight');

// 20 -----------------------------------------------------------------------------------------------
section('live wallpapers only when allow_live = true');
[$a, $http] = make(['allow_live' => true]);
$http->push(200, page([31]));
get($a, ['action' => 'live']);
parse_str((string) parse_url($http->requests[0]['url'], PHP_URL_QUERY), $q);
same('live', $q['type'] ?? null, 'type=live sent');
$http->push(200, page([32]));
get($a, ['action' => 'latest']);
parse_str((string) parse_url($http->requests[1]['url'], PHP_URL_QUERY), $q);
check(!isset($q['type']), 'mixed list when live is allowed');

// 21 -----------------------------------------------------------------------------------------------
section('garbage collection deletes cache files older than 24 h');
$dir = temp_dir();
$cache = new FileCache($dir);
$cache->put('old', ['data' => []], 1_800_000_000);
$cache->put('new', ['data' => []], 1_800_000_000 + MAX_CACHE_AGE);
same(1, $cache->gc(1_800_000_000 + MAX_CACHE_AGE + 1), 'one old file removed');
check($cache->get('new') !== null && $cache->get('old') === null, 'new kept, old gone');
check(is_file($dir . '/.htaccess'), 'cache folder gets a deny-all .htaccess');

// Security tests (SSRF, key leaks, proxy headers, quota, disk, .htaccess, a real web server) -----
require __DIR__ . '/security-tests.php';

// --- done ------------------------------------------------------------------------------------------
foreach ($tempDirs as $dir) {
    remove_dir($dir);
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
