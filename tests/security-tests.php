<?php
/**
 * Security tests: what an attacker could try against a deployed adapter.
 * Run by tests/run-tests.php (they share its helpers); not meant to be run on their own.
 *
 * The last part starts PHP's built-in web server (php -S) on 127.0.0.1. Like Nginx, it ignores
 * .htaccess, so it shows what a visitor gets on a host where .htaccess is not honoured.
 */

declare(strict_types=1);

namespace NexWallAdapter\Tests;

use NexWallAdapter\Adapter;
use NexWallAdapter\FileCache;
use NexWallAdapter\RateLimiter;

if (PHP_SAPI !== 'cli') { // never over the web
    http_response_code(404);
    exit;
}
if (!\function_exists(__NAMESPACE__ . '\check')) {
    exit("Run tests/run-tests.php instead.\n");
}

/** Upstream calls that went anywhere but the two NexWall paths, or carried extra parameters. @return list<string> */
function unsafe_upstream_calls(FakeHttpClient $http): array
{
    $bad = [];
    foreach ($http->requests as $request) {
        $u = parse_url($request['url']);
        $query = [];
        parse_str((string) ($u['query'] ?? ''), $query);
        $ok = is_array($u)
            && ($u['scheme'] ?? '') === 'https'
            && ($u['host'] ?? '') === 'nexwall.kodnextech.com'
            && !isset($u['user'], $u['pass'], $u['port'], $u['fragment'])
            && preg_match('#^/api/developer/v1/(categories|wallpapers(/[1-9][0-9]*)?)$#', (string) ($u['path'] ?? '')) === 1
            && array_diff(array_keys($query), ['category_id', 'page', 'per_page', 'search', 'sort', 'type']) === [];
        if (!$ok) {
            $bad[] = $request['url'];
        }
    }

    return $bad;
}

/** JSON body plus headers of a response, as one string to search in. */
function raw(\NexWallAdapter\Response $r): string
{
    return (string) json_encode($r->body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ' ' . (string) json_encode($r->headers, JSON_UNESCAPED_SLASHES);
}

/** @return list<string> every file below $dir */
function files_in(string $dir): array
{
    if (!is_dir($dir)) {
        return [];
    }
    $out = [];
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile()) {
            $out[] = $file->getPathname();
        }
    }

    return $out;
}

/** Number of 200 answers before the first 429, for $n requests with the given $_SERVER values. */
function allowed_count(Adapter $a, int $n, callable $server): int
{
    $allowed = 0;
    for ($i = 0; $i < $n; $i++) {
        if ($a->handle('GET', [], $server($i))->status === 200) {
            $allowed++;
        }
    }

    return $allowed;
}

$secret = 'nw_test_SECRET_KEY_123'; // the key make() configures

// S1 -----------------------------------------------------------------------------------------------
section('security: SSRF and injection, no request reaches another host, path or parameter');
[$a, $http] = make(['rate_limit' => ['per_minute' => 0, 'per_day' => 0]]);
$paths = [
    '/wallpapers/..%2F..%2Fadmin', '/wallpapers/1/../../admin', '/wallpapers/1@evil.example', '/wallpapers/1#@evil.example',
    '/categories/5@evil.example/wallpapers', '/https://evil.example/x', '//evil.example/categories', '/wallpapers/0x10',
    '/wallpapers/1e3', '/wallpapers/-1', '/wallpapers/%31', "/wallpapers/\u{FF11}", '/categories/1%2F..%2F..%2Fusers/wallpapers',
    '/../../../etc/passwd', '/categories/5/wallpapers/../../../developer/keys', '/wallpapers/1?redirect=https://evil.example',
];
foreach ($paths as $path) {
    get($a, [], '203.0.113.7', $path);
}
$payloads = [
    ['route' => 'http://evil.example/'], ['route' => '/wallpapers/1/../../../x'], ['route' => '@evil.example/categories'],
    ['action' => '../categories'], ['action' => 'http://evil.example'], ['action' => "categories\r\nHost: evil.example"],
    ['action' => 'wallpaper', 'id' => '1/../../users'], ['action' => 'wallpaper', 'id' => '1?x=1'], ['action' => 'wallpaper', 'id' => ['1']],
    ['action' => 'wallpaper', 'id' => '1@evil.example'], ['action' => 'wallpapers', 'category_id' => '5&type=live'],
    ['action' => 'wallpapers', 'category_id' => '5/../../x'], ['action' => 'search', 'q' => 'ab&per_page=500&type=live&category_id=1#frag'],
    ['action' => 'search', 'q' => "ab\r\nHost: evil.example\r\nX-Injected: 1"], ['action' => 'search', 'q' => 'https://evil.example/@x/../..'],
    ['action' => 'latest', 'sort' => 'newest&x=1'], ['action' => 'wallpapers', 'type' => 'live&x=1'], ['action' => 'latest', 'page' => '2;id'],
    ['action' => 'latest', 'per_page' => '10 OR 1=1'], ['action' => 'latest', 'base_url' => 'https://evil.example', 'api_key' => 'attacker', 'cache_dir' => '/tmp'],
    ['action' => 'latest', 'updated_since' => '2000-01-01', 'resolution' => '../x', 'url' => 'https://evil.example'],
];
foreach ($payloads as $p) {
    get($a, $p);
}
check($http->count() > 0, 'some payloads were valid requests and reached the (fake) API');
same([], unsafe_upstream_calls($http), 'every upstream call went to https://nexwall.kodnextech.com/api/developer/v1/{categories|wallpapers[/id]} with allow-listed parameters only');
$searches = [];
foreach ($http->requests as $request) {
    parse_str((string) parse_url($request['url'], PHP_URL_QUERY), $q);
    if (isset($q['search'])) {
        $searches[] = $q;
    }
    same('Bearer ' . $secret, $request['headers']['Authorization'] ?? null, 'the key goes only in the Authorization header');
}
same('ab&per_page=500&type=live&category_id=1#frag', $searches[0]['search'] ?? null, 'search text stays one encoded value');
same(['20', 'image'], [$searches[0]['per_page'] ?? null, $searches[0]['type'] ?? null], '... and cannot override per_page or type');
same('abHost: evil.exampleX-Injected: 1', $searches[1]['search'] ?? null, 'CR/LF are removed from search text');
$cacheDir = temp_dir();
$c = new FileCache($cacheDir);
foreach (['../../../../etc/passwd', '..\\..\\x', "a\0b", str_repeat('A', 5000), 'https://evil.example/../../'] as $key) {
    $path = $c->path($key);
    check(str_starts_with($path, $cacheDir . '/responses/') && preg_match('#^/responses/[0-9a-f]{2}/[0-9a-f]{64}\.json$#', substr($path, strlen($cacheDir))) === 1, 'cache file name is a hash inside the cache folder: ' . json_encode(substr($key, 0, 40)));
}

// S2 -----------------------------------------------------------------------------------------------
section('security: the API key never reaches the app or the log, even if the API echoes it');
$logFile = temp_dir() . '/php-error.log';
$oldLog = ini_set('error_log', $logFile);
[$a, $http] = make(['log_errors' => true, 'stale_if_error' => false]);
$echo = 'The key ' . $secret . ' was used';
$http->push(404, ['message' => $echo]);
$http->push(403, ['message' => $echo, 'required_plan' => $secret, 'upgrade_url' => 'https://nexwall.kodnextech.com/up?k=' . $secret]);
$http->push(422, ['message' => $echo, 'errors' => ['search' => [$echo]]]);
$http->push(429, ['error' => 'rate_limit_exceeded', 'message' => $echo, 'upgrade_url' => 'https://nexwall.kodnextech.com/up?k=' . $secret], ['Retry-After' => '60']);
$http->push(401, ['message' => $echo]);
$http->push(500, $echo);
$http->fail('cURL error 7, request had Authorization: Bearer ' . $secret);
$http->push(200, ['data' => [wallpaper(1) + ['image_url' => 'https://img.example/' . $secret . '.webp']]]);
$statuses = [];
for ($i = 1; $i <= 8; $i++) {
    $r = get($a, ['action' => 'wallpapers', 'category_id' => '5', 'page' => (string) $i]);
    $statuses[] = $r->status;
    check(!str_contains(raw($r), 'SECRET_KEY'), "answer {$i} (HTTP {$r->status}) does not contain the key");
}
same([404, 403, 422, 429, 502, 502, 502, 200], $statuses, 'each upstream answer was handled');
$r = get($a, ['action' => 'health']);
check(($r->body['api_key_set'] ?? null) === true && !str_contains(raw($r), 'SECRET_KEY'), 'health says the key is set, without showing it');
$logged = (string) @file_get_contents($logFile);
check($logged !== '', 'quota, plan and network problems were logged');
check(!str_contains($logged, 'SECRET_KEY'), 'the error log does not contain the key');
ini_set('error_log', (string) $oldLog);

// S3 -----------------------------------------------------------------------------------------------
section('security: disk, junk parameters and failed requests create no cache files');
$dir = temp_dir();
[$a, $http] = make(['cache_dir' => $dir, 'rate_limit' => ['per_minute' => 0, 'per_day' => 0]]);
$http->push(200, page([1, 2]));
for ($i = 0; $i < 30; $i++) {
    get($a, ['action' => 'latest', 'x' . $i => 'y', 'utm_source' => (string) $i, 'callback' => 'evil', 'updated_since' => (string) $i, '_' => (string) $i]);
}
same(1, $http->count(), '30 requests with junk parameters cost one API call');
for ($i = 0; $i < 20; $i++) {
    get($a, ['action' => 'nope' . $i]);
    get($a, ['action' => 'latest', 'page' => '-' . $i]);
}
foreach ([404, 403, 422, 429, 500] as $i => $status) {
    $http->push($status, ['message' => 'no']);
    get($a, ['action' => 'wallpapers', 'category_id' => (string) ($i + 7)]);
}
same(1, count(glob($dir . '/responses/*/*.json') ?: []), 'only the one good answer is on disk');
$onDisk = implode('', array_map('file_get_contents', files_in($dir)));
check(!str_contains($onDisk, 'SECRET_KEY') && !str_contains($onDisk, '203.0.113.7'), 'no key and no raw IP address on disk');

// S4 -----------------------------------------------------------------------------------------------
section('security: disk, requests from many addresses do not create one file each');
$dir = temp_dir();
[$a] = make(['cache_dir' => $dir]);
for ($i = 1; $i <= 600; $i++) {
    get($a, [], sprintf('2001:db8:%x:%x::1', intdiv($i, 65536), $i % 65536)); // 600 different /64 networks
}
$counterFiles = glob($dir . '/ratelimit/*') ?: [];
check(count($counterFiles) <= 256, 'at most 256 rate-limit files for 600 addresses (got ' . count($counterFiles) . ')');
check(!str_contains(implode('', array_map('file_get_contents', $counterFiles)), '2001:db8'), 'no raw addresses in the counters');
$dir = temp_dir();
$limiter = new RateLimiter($dir, 3, 0, 3); // at most 3 clients per counter file
$t = 1_800_000_000 - (1_800_000_000 % 60);
for ($i = 0; $i < 300; $i++) {
    $limiter->hit('v4:198.51.100.' . $i, $t);
}
$largest = 0;
foreach (glob($dir . '/*.json') ?: [] as $file) {
    $largest = max($largest, count((array) json_decode((string) file_get_contents($file), true)));
}
check($largest <= 3, 'each counter file keeps a bounded number of clients (largest: ' . $largest . ')');
$waits = [];
for ($i = 0; $i < 4; $i++) {
    $waits[] = $limiter->hit('v4:203.0.113.99', $t);
}
same([null, null, null, 60], $waits, 'the per-minute limit still applies after the flood');
$limiter->hit('v4:203.0.113.100', $t + 86400);
$tomorrowDay = intdiv($t + 86400, 86400);
$pruned = null;
foreach (glob($dir . '/*.json') ?: [] as $file) {
    $days = array_map(static fn ($e) => is_array($e) ? ($e['d'] ?? null) : 'flat', (array) json_decode((string) file_get_contents($file), true));
    if (in_array($tomorrowDay, $days, true)) {
        $pruned = array_values(array_unique($days)) === [$tomorrowDay];
    }
}
same(true, $pruned, 'counters from earlier days are dropped when a counter file is written');

// S5 -----------------------------------------------------------------------------------------------
section('security: forged proxy headers cannot bypass the per-IP limit');
$limit = ['per_minute' => 3, 'per_day' => 0];
$fresh = function (array $extra = []) use ($limit): Adapter {
    $now = 1_800_000_000 - (1_800_000_000 % 60);

    return make(['rate_limit' => $limit] + $extra, $now)[0];
};
$forged = static fn (int $i): array => ['REMOTE_ADDR' => '198.51.100.50', 'HTTP_X_FORWARDED_FOR' => "203.0.113.{$i}", 'HTTP_CF_CONNECTING_IP' => "203.0.113.{$i}", 'HTTP_X_REAL_IP' => "203.0.113.{$i}", 'HTTP_CLIENT_IP' => "203.0.113.{$i}", 'HTTP_TRUE_CLIENT_IP' => "203.0.113.{$i}"];
same(3, allowed_count($fresh(), 10, $forged), 'default: proxy headers are ignored, REMOTE_ADDR counts');
same(3, allowed_count($fresh(['trust_proxy_header' => 'HTTP_CF_CONNECTING_IP']), 10, $forged), 'CF-Connecting-IP is ignored when the request does not come from Cloudflare (origin hit directly)');
same(10, allowed_count($fresh(['trust_proxy_header' => 'HTTP_CF_CONNECTING_IP']), 10, static fn (int $i): array => ['REMOTE_ADDR' => '162.158.10.20', 'HTTP_CF_CONNECTING_IP' => "203.0.113.{$i}"]), '... and used when it comes from a Cloudflare address (each visitor counted)');
same(3, allowed_count($fresh(['trust_proxy_header' => 'HTTP_CF_CONNECTING_IP']), 10, static fn (int $i): array => ['REMOTE_ADDR' => '2606:4700:10::6816:' . dechex($i + 1), 'HTTP_CF_CONNECTING_IP' => '203.0.113.9']), '... one visitor behind Cloudflare (IPv6 edge) is still limited');
same(3, allowed_count($fresh(['trust_proxy_header' => 'HTTP_X_FORWARDED_FOR']), 10, $forged), 'X-Forwarded-For from a public address is ignored when trusted_proxies is empty');
$xff = ['trust_proxy_header' => 'HTTP_X_FORWARDED_FOR', 'trusted_proxies' => ['10.0.0.0/8']];
same(3, allowed_count($fresh($xff), 10, static fn (int $i): array => ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_FOR' => "203.0.113.{$i}, 198.51.100.77"]), 'X-Forwarded-For: the forged left-most entries do not count, the address the proxy added does');
same(3, allowed_count($fresh($xff), 10, static fn (int $i): array => ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_FOR' => "203.0.113.{$i}, 198.51.100.88, 10.0.0.9"]), '... own proxies (trusted_proxies) in the chain are skipped');
same(10, allowed_count($fresh($xff), 10, static fn (int $i): array => ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_FOR' => "198.51.100.{$i}"]), '... different visitors behind the proxy are counted apart');
same(3, allowed_count($fresh($xff), 10, static fn (int $i): array => ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_FOR' => "garbage{$i}"]), '... an unreadable header falls back to the proxy address');

// S6 -----------------------------------------------------------------------------------------------
section('security: quota, the per-IP limit holds and upstream_limit caps all visitors together');
[$a, $http] = make(['rate_limit' => ['per_minute' => 5, 'per_day' => 0]]);
for ($i = 0; $i < 20; $i++) {
    get($a, ['action' => 'search', 'q' => 'term' . $i], '198.51.100.60');
}
same(5, $http->count(), 'one address with 20 unique searches causes only 5 API calls');
[$a, $http] = make(['upstream_limit' => ['per_minute' => 10, 'per_day' => 0]]);
$statuses = [];
for ($i = 0; $i < 40; $i++) {
    $http->push(200, page([$i + 1], 1, 1));
    $statuses[] = get($a, ['action' => 'search', 'q' => 'unique' . $i], "198.51.100.{$i}")->status;
}
same(10, $http->count(), '40 addresses with unique searches: API calls stop at upstream_limit');
same(30, count(array_keys($statuses, 503, true)), 'the other 30 get 503');
$r = get($a, ['action' => 'search', 'q' => 'unique39'], '198.51.100.200');
same('busy', $r->body['error'] ?? null, 'error code busy');
check(ctype_digit($r->headers['Retry-After'] ?? 'x'), 'with Retry-After');
same(200, get($a, ['action' => 'search', 'q' => 'unique0'], '198.51.100.201')->status, 'cached answers are still served');
$now = 1_800_000_000;
[$a, $http] = make(['upstream_limit' => ['per_minute' => 0, 'per_day' => 1], 'cache_ttl' => ['list' => 60]], $now);
$http->push(200, page([1]));
get($a, ['action' => 'latest']);
$now += 61;
$r = get($a, ['action' => 'latest']);
same(['STALE', 1], [$r->headers['X-Cache'] ?? null, $http->count()], 'over upstream_limit the last good copy is served');

// S7 -----------------------------------------------------------------------------------------------
section('security: nothing from the request is reflected; CORS is off unless set, and never reflected');
[$a, $http] = make();
$r = get($a, ['action' => '<script>alert(1)</script>', 'callback' => '<img src=x onerror=alert(1)>']);
same(404, $r->status, 'unknown action');
check(!str_contains(raw($r), '<script') && !str_contains(raw($r), '<img'), 'request text is not echoed');
$r = $a->handle('GET', [], ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_ORIGIN' => 'https://evil.example']);
same([], array_filter(array_keys($r->headers), static fn ($h) => stripos((string) $h, 'access-control') === 0), 'no CORS headers by default');
[$a] = make(['cors_allow_origin' => 'https://app.example']);
$r = $a->handle('GET', ['action' => 'nope'], ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_ORIGIN' => 'https://evil.example']);
same('https://app.example', $r->headers['Access-Control-Allow-Origin'] ?? null, 'the configured origin, not the caller\'s');
check(!isset($r->headers['Access-Control-Allow-Credentials']), 'credentials are never allowed');

// S8 -----------------------------------------------------------------------------------------------
section('security: .htaccess (Apache / LiteSpeed) blocks the settings, copies of them, logs and dotfiles');
$htaccess = (string) file_get_contents(dirname(__DIR__) . '/.htaccess');
preg_match('/<FilesMatch "([^"]+)">/', $htaccess, $m);
$pattern = '#' . ($m[1] ?? 'no-filesmatch') . '#';
foreach (['config.php', 'config.example.php', 'config.php.bak', 'config.php~', 'config.php.save', 'config.php.orig', 'config.php.txt', 'config.old.php', 'config - Copy.php', '.config.php.swp', 'error_log', 'php_errors.log', '.user.ini', '.env', 'backup.zip', 'site.sql'] as $name) {
    check(preg_match($pattern, $name) === 1, "{$name} is blocked");
}
foreach (['api.php', 'LICENSE', 'README.md'] as $name) {
    check(preg_match($pattern, $name) === 0, "{$name} is not blocked");
}

// S9 -----------------------------------------------------------------------------------------------
section('security: real web server without .htaccess (php -S, like Nginx)');
if (!\function_exists('proc_open') || !\function_exists('fsockopen')) {
    echo "  skipped: proc_open or fsockopen is disabled\n";
} else {
    require __DIR__ . '/security-web-tests.php';
}
