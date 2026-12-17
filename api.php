<?php
/**
 * NexWall Template Adapter 1.0.0
 *
 * A single-file PHP 8 proxy that sits between a wallpaper-app template and the NexWall Wallpaper API
 * (https://nexwall.kodnextech.com/wallpaper-api).
 *
 *  - Keeps your NexWall API key on your server. The app only talks to this file.
 *  - Fetches from the API when the app asks. It does not import or mirror the catalogue.
 *  - Maps API responses to the JSON shape your template expects (see config.example.php).
 *  - Caches API responses (JSON only, never image files) on disk for at most 24 hours,
 *    and drops a cached item as soon as the API answers 404 or 403 for it.
 *  - Passes 429 (quota) and 403 (plan) details, including upgrade_url, through to the caller.
 *  - Limits requests per client IP (IPv6 grouped by /64).
 *
 * Setup: copy config.example.php to config.php, add your API key, upload api.php + config.php.
 * Requirements: PHP 8.0+, the curl extension (or allow_url_fopen), a writable cache folder.
 * Docs: README.md. The MIT licence covers this code only, not the wallpapers it returns.
 */

declare(strict_types=1);

namespace NexWallAdapter;

const VERSION = '1.0.0';

/** Hard cap for the age of any cached API response, in seconds (24 hours). */
const MAX_CACHE_AGE = 86400;

const DEFAULT_BASE_URL = 'https://nexwall.kodnextech.com/api/developer/v1';

// ---------------------------------------------------------------------------------------------
// HTTP layer (swap it for a fake one in tests)
// ---------------------------------------------------------------------------------------------

final class HttpResponse
{
    /** @param array<string,string> $headers header names in lower case */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body
    ) {
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}

interface HttpClient
{
    /** @param array<string,string> $headers */
    public function get(string $url, array $headers, int $timeout): HttpResponse;
}

final class CurlHttpClient implements HttpClient
{
    public function get(string $url, array $headers, int $timeout): HttpResponse
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        $responseHeaders = [];
        $ch = curl_init($url);
        if ($ch === false) {
            throw new \RuntimeException('curl_init failed');
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => max(1, min(5, $timeout)),
            CURLOPT_TIMEOUT => max(1, $timeout),
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_ENCODING => '',
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
                if (stripos($line, 'HTTP/') === 0) {
                    $responseHeaders = []; // a new response block starts (e.g. after "100 Continue")
                } else {
                    $parts = explode(':', $line, 2);
                    if (count($parts) === 2) {
                        $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                }

                return strlen($line);
            },
        ]);

        $body = curl_exec($ch);
        if (!is_string($body)) {
            throw new \RuntimeException('Network error: ' . curl_error($ch));
        }

        return new HttpResponse((int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $responseHeaders, $body);
    }
}

/** Fallback for hosts without the curl extension (needs allow_url_fopen = On). */
final class StreamHttpClient implements HttpClient
{
    public function get(string $url, array $headers, int $timeout): HttpResponse
    {
        $lines = '';
        foreach ($headers as $name => $value) {
            $lines .= $name . ': ' . $value . "\r\n";
        }
        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'header' => $lines,
            'timeout' => max(1, $timeout),
            'ignore_errors' => true,
            'follow_location' => 0,
        ]]);

        $body = @file_get_contents($url, false, $context);
        if (function_exists('http_get_last_response_headers')) {
            $raw = http_get_last_response_headers() ?? []; // PHP 8.4+
        } else {
            $legacy = 'http_response_header'; // the magic variable of PHP < 8.4
            $raw = $$legacy ?? [];
        }

        $status = 0;
        $responseHeaders = [];
        foreach ($raw as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $line, $m) === 1) {
                $status = (int) $m[1];
                $responseHeaders = [];
                continue;
            }
            $parts = explode(':', (string) $line, 2);
            if (count($parts) === 2) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
        }
        if ($body === false || $status === 0) {
            throw new \RuntimeException('Network error: could not reach ' . (string) parse_url($url, PHP_URL_HOST));
        }

        return new HttpResponse($status, $responseHeaders, $body);
    }
}

/** Used when neither curl nor allow_url_fopen is available; /health reports it. */
final class UnavailableHttpClient implements HttpClient
{
    public function get(string $url, array $headers, int $timeout): HttpResponse
    {
        throw new \RuntimeException('No HTTP client: enable the curl extension or allow_url_fopen.');
    }
}

function make_http_client(): HttpClient
{
    if (function_exists('curl_init')) {
        return new CurlHttpClient();
    }
    if (filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
        return new StreamHttpClient();
    }

    return new UnavailableHttpClient();
}

// ---------------------------------------------------------------------------------------------
// Disk cache (API JSON only) and per-IP rate limiter
// ---------------------------------------------------------------------------------------------

final class FileCache
{
    public function __construct(private string $dir)
    {
    }

    /** Creates the cache folder and drops "deny all" files into it. */
    public function ensureDir(): bool
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            return false;
        }
        $htaccess = $this->dir . '/.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents($htaccess, "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
        }
        if (!is_file($this->dir . '/index.html')) {
            @file_put_contents($this->dir . '/index.html', '');
        }

        return is_writable($this->dir);
    }

    /** @return array{stored_at:int,data:array<mixed>}|null */
    public function get(string $key): ?array
    {
        $file = $this->path($key);
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        $entry = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($entry) || !is_int($entry['stored_at'] ?? null) || !is_array($entry['data'] ?? null)) {
            @unlink($file);

            return null;
        }

        return $entry;
    }

    /** @param array<mixed> $data */
    public function put(string $key, array $data, int $now): void
    {
        if (!$this->ensureDir()) {
            return;
        }
        $file = $this->path($key);
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return;
        }
        $json = json_encode(['stored_at' => $now, 'data' => $data], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $tmp = $dir . '/.' . bin2hex(random_bytes(6)) . '.tmp';
        if ($json === false || @file_put_contents($tmp, $json, LOCK_EX) === false) {
            @unlink($tmp);

            return;
        }
        @touch($tmp, $now);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
        }
    }

    public function delete(string $key): void
    {
        $file = $this->path($key);
        if (is_file($file)) {
            @unlink($file);
        }
    }

    /** Deletes every cached response older than 24 hours (and leftover temp files). */
    public function gc(int $now): int
    {
        $deleted = 0;
        $files = array_merge(
            glob($this->dir . '/responses/*/*.json', GLOB_NOSORT) ?: [],
            glob($this->dir . '/responses/*/.*.tmp', GLOB_NOSORT) ?: []
        );
        foreach ($files as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime <= $now - MAX_CACHE_AGE && @unlink($file)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    public function path(string $key): string
    {
        $hash = hash('sha256', $key);

        return $this->dir . '/responses/' . substr($hash, 0, 2) . '/' . $hash . '.json';
    }
}

final class RateLimiter
{
    public function __construct(
        private string $dir,
        private int $perMinute,
        private int $perDay
    ) {
    }

    /** Counts one request. Returns the seconds to wait when the client is over a limit, else null. */
    public function hit(string $client, int $now): ?int
    {
        if ($this->perMinute <= 0 && $this->perDay <= 0) {
            return null;
        }
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            return null; // fail open: a broken cache folder must not take the app down
        }
        // Raw IPs are never written to disk, only a hash of them.
        $fh = @fopen($this->dir . '/' . hash('sha256', 'nexwall-adapter|' . $client) . '.json', 'c+');
        if ($fh === false) {
            return null;
        }

        try {
            flock($fh, LOCK_EX);
            $raw = stream_get_contents($fh);
            $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            $state = is_array($state) ? $state : [];

            $minute = intdiv($now, 60);
            $day = intdiv($now, 86400);
            $minuteCount = ($state['m'] ?? null) === $minute ? (int) ($state['mc'] ?? 0) : 0;
            $dayCount = ($state['d'] ?? null) === $day ? (int) ($state['dc'] ?? 0) : 0;

            if ($this->perMinute > 0 && $minuteCount >= $this->perMinute) {
                return 60 - ($now % 60);
            }
            if ($this->perDay > 0 && $dayCount >= $this->perDay) {
                return 86400 - ($now % 86400);
            }

            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string) json_encode(['m' => $minute, 'mc' => $minuteCount + 1, 'd' => $day, 'dc' => $dayCount + 1]));
            fflush($fh);

            return null;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /** Deletes counters untouched for 2 days. */
    public function gc(int $now): void
    {
        foreach (glob($this->dir . '/*.json', GLOB_NOSORT) ?: [] as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $now - 2 * 86400) {
                @unlink($file);
            }
        }
    }
}

// ---------------------------------------------------------------------------------------------
// Field mapping
// ---------------------------------------------------------------------------------------------

/**
 * Field specs (config.php -> output -> *_fields), "output key" => "spec":
 *   "image_url"           a field of the API item
 *   "category.name"       a nested field (dot path)
 *   "=0"                  a fixed value (here the string "0")
 *   "@has_more"           a computed paging value (has_more, next_page)
 *   "id|string"           filters after "|": string, int, bool, split (comma text -> array), join (array -> text)
 */
final class Mapper
{
    /**
     * @param array<mixed>          $item
     * @param array<string,string>  $fields
     * @param array<string,mixed>   $computed
     * @return array<string,mixed>
     */
    public static function item(array $item, array $fields, array $computed = []): array
    {
        $out = [];
        foreach ($fields as $outKey => $spec) {
            $out[(string) $outKey] = self::value($item, (string) $spec, $computed);
        }

        return $out;
    }

    /**
     * @param array<mixed>        $source
     * @param array<string,mixed> $computed
     */
    public static function value(array $source, string $spec, array $computed = []): mixed
    {
        $filters = explode('|', $spec);
        $path = (string) array_shift($filters);

        if ($path !== '' && $path[0] === '=') {
            $value = substr($path, 1);
        } elseif ($path !== '' && $path[0] === '@') {
            $value = $computed[substr($path, 1)] ?? null;
        } else {
            $value = self::path($source, $path);
        }

        foreach ($filters as $filter) {
            $value = self::filter($value, strtolower(trim($filter)));
        }

        return $value;
    }

    /** @param array<mixed> $source */
    private static function path(array $source, string $path): mixed
    {
        if ($path === '') {
            return null;
        }
        $value = $source;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return null;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    private static function filter(mixed $value, string $filter): mixed
    {
        switch ($filter) {
            case 'string':
                if ($value === null) {
                    return '';
                }
                if (is_bool($value)) {
                    return $value ? '1' : '0';
                }
                if (is_array($value)) {
                    return implode(', ', array_map('strval', array_filter($value, 'is_scalar')));
                }

                return (string) $value;
            case 'int':
                if (is_bool($value)) {
                    return $value ? 1 : 0;
                }

                return is_numeric($value) ? (int) $value : 0;
            case 'bool':
                if (is_string($value)) {
                    return !in_array(strtolower(trim($value)), ['', '0', 'false', 'no', 'off'], true);
                }

                return (bool) $value;
            case 'split':
                if (is_array($value)) {
                    return array_values($value);
                }
                if (!is_string($value) || trim($value) === '') {
                    return [];
                }

                return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $t): bool => $t !== ''));
            case 'join':
                if (is_array($value)) {
                    return implode(', ', array_map('strval', array_filter($value, 'is_scalar')));
                }

                return $value === null ? '' : (string) $value;
            default:
                return $value; // unknown filters are ignored
        }
    }
}

// ---------------------------------------------------------------------------------------------
// Configuration
// ---------------------------------------------------------------------------------------------

final class Config
{
    /** @return array<string,mixed> */
    public static function defaults(): array
    {
        return [
            'api_key' => '',
            'base_url' => DEFAULT_BASE_URL,
            'cache_dir' => __DIR__ . '/cache',
            'cache_ttl' => [
                'categories' => 21600, // 6 h
                'list' => 1800,        // 30 min: latest, popular, category pages
                'search' => 1800,
                'random' => 300,
                'wallpaper' => 3600,
            ],
            'stale_if_error' => true,
            'per_page_default' => 20,
            'per_page_max' => 50,
            'max_page' => 50,
            'allow_live' => false,
            'rate_limit' => ['per_minute' => 60, 'per_day' => 3000],
            'trust_proxy_header' => '',
            'app_token' => '',
            'cors_allow_origin' => '',
            'timeout' => 10,
            'gc_probability' => 50,
            'pass_upgrade_info' => true,
            'log_errors' => true,
            'action_aliases' => [],
            'param_aliases' => [],
            'output' => [
                'envelope' => ['status' => 'ok'],
                'error_envelope' => ['status' => 'error'],
                'list_key' => 'data',
                'single_key' => 'data',
                'paging_key' => 'paging',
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
    }

    /**
     * Merges the user's config over the defaults. Nested groups merge one level deep, but each
     * *_fields map and each envelope is replaced as a whole, so a custom shape never keeps default keys.
     *
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    public static function normalize(array $config): array
    {
        $defaults = self::defaults();
        $merged = array_replace($defaults, $config);
        foreach (['cache_ttl', 'rate_limit', 'output'] as $group) {
            $merged[$group] = array_replace($defaults[$group], is_array($config[$group] ?? null) ? $config[$group] : []);
        }

        $merged['api_key'] = trim((string) $merged['api_key']);
        $merged['base_url'] = rtrim((string) $merged['base_url'], '/');
        $merged['cache_dir'] = rtrim((string) $merged['cache_dir'], '/\\');
        $merged['per_page_max'] = max(1, min(100, (int) $merged['per_page_max']));
        $merged['per_page_default'] = max(1, min($merged['per_page_max'], (int) $merged['per_page_default']));
        $merged['max_page'] = max(1, (int) $merged['max_page']);
        $merged['timeout'] = max(1, min(30, (int) $merged['timeout']));
        $merged['trust_proxy_header'] = (string) $merged['trust_proxy_header'];
        $merged['app_token'] = (string) $merged['app_token'];
        $merged['cors_allow_origin'] = (string) $merged['cors_allow_origin'];
        $merged['action_aliases'] = is_array($merged['action_aliases']) ? $merged['action_aliases'] : [];
        $merged['param_aliases'] = is_array($merged['param_aliases']) ? $merged['param_aliases'] : [];

        return $merged;
    }
}

// ---------------------------------------------------------------------------------------------
// The adapter
// ---------------------------------------------------------------------------------------------

final class Response
{
    /**
     * @param array<mixed>          $body
     * @param array<string,string>  $headers
     */
    public function __construct(
        public int $status,
        public array $body,
        public array $headers = []
    ) {
    }
}

final class AdapterError extends \RuntimeException
{
    /**
     * @param array<string,mixed>  $extra
     * @param array<string,string> $headers
     */
    public function __construct(
        public int $httpStatus,
        public string $errorCode,
        string $message,
        public array $extra = [],
        public array $headers = []
    ) {
        parent::__construct($message);
    }
}

final class Adapter
{
    private const ACTIONS = ['categories', 'wallpapers', 'latest', 'popular', 'random', 'search', 'wallpaper', 'live', 'health'];

    /** @var array<string,mixed> */
    private array $config;
    private FileCache $cache;
    private RateLimiter $limiter;
    /** @var callable */
    private $clock;

    /** @param array<string,mixed> $config */
    public function __construct(array $config, private HttpClient $http, ?callable $clock = null)
    {
        $this->config = Config::normalize($config);
        $this->clock = $clock ?? static fn (): int => time();
        $this->cache = new FileCache($this->config['cache_dir']);
        $this->limiter = new RateLimiter(
            $this->config['cache_dir'] . '/ratelimit',
            (int) $this->config['rate_limit']['per_minute'],
            (int) $this->config['rate_limit']['per_day']
        );
    }

    /**
     * @param array<string,mixed> $params query (and POST) parameters
     * @param array<string,mixed> $server $_SERVER
     */
    public function handle(string $method, array $params, array $server, string $path = ''): Response
    {
        $now = (int) ($this->clock)();

        try {
            $response = $this->dispatch(strtoupper($method), $params, $server, $path, $now);
        } catch (AdapterError $e) {
            $response = $this->errorResponse($e);
        }

        return $this->withCors($response);
    }

    /**
     * @param array<string,mixed> $params
     * @param array<string,mixed> $server
     */
    private function dispatch(string $method, array $params, array $server, string $path, int $now): Response
    {
        if ($method === 'OPTIONS') {
            return new Response(204, []);
        }
        if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
            throw new AdapterError(405, 'method_not_allowed', 'Only GET (or POST) requests are supported.', [], ['Allow' => 'GET, HEAD, POST, OPTIONS']);
        }

        [$action, $routeParams] = $this->route($params, $path);
        $params = array_replace($this->applyParamAliases($params), $routeParams);

        $wait = $this->limiter->hit($this->clientKey($server), $now);
        if ($wait !== null) {
            throw new AdapterError(429, 'too_many_requests', 'Too many requests from your network. Please try again later.', ['retry_after' => $wait], ['Retry-After' => (string) $wait]);
        }

        if ($action === 'index') {
            return new Response(200, [
                'name' => 'NexWall Template Adapter',
                'version' => VERSION,
                'actions' => array_values(array_diff(self::ACTIONS, ['health'])),
            ]);
        }
        if ($action === 'health') {
            return $this->health();
        }

        $this->checkAppToken($params, $server);

        if ($this->config['api_key'] === '') {
            throw new AdapterError(500, 'not_configured', 'The adapter has no NexWall API key yet. Set api_key in config.php.');
        }

        $request = $this->buildRequest($action, $params);
        if ($request['skip']) {
            // Past max_page: answer with an empty page instead of calling the API.
            return $this->success($request, [
                'data' => [],
                'current_page' => $request['page'],
                'last_page' => $this->config['max_page'],
                'per_page' => $request['query']['per_page'],
                'total' => null,
            ], 'SKIP', 0);
        }

        return $this->fetch($request, $now);
    }

    /**
     * @param array<string,mixed> $params
     * @return array{0:string,1:array<string,string>}
     */
    private function route(array $params, string $path): array
    {
        $aliases = array_change_key_case(array_map('strval', $this->config['action_aliases']), CASE_LOWER);
        $route = trim($path !== '' ? $path : (is_string($params['route'] ?? null) ? $params['route'] : ''), '/');
        $routeParams = [];
        $action = '';

        if ($route !== '') {
            $segments = explode('/', $route);
            $first = strtolower($segments[0]);
            $second = $segments[1] ?? '';
            if (($first === 'categories' || $first === 'category') && $second !== '') {
                $action = 'wallpapers';
                $routeParams['category_id'] = $second;
            } elseif (($first === 'wallpapers' || $first === 'wallpaper') && $second !== '') {
                $action = 'wallpaper';
                $routeParams['id'] = $second;
            } else {
                $action = $first;
            }
        } elseif (is_string($params['action'] ?? null)) {
            $action = strtolower(trim($params['action']));
        } else {
            // Flag-style calls such as api.php?get_wallpapers&page=2 (key listed in action_aliases)
            foreach (array_keys($params) as $key) {
                if (isset($aliases[strtolower((string) $key)])) {
                    $action = strtolower((string) $key);
                    break;
                }
            }
        }

        if (isset($aliases[$action])) {
            $action = strtolower($aliases[$action]);
        }

        return [$action === '' ? 'index' : $action, $routeParams];
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private function applyParamAliases(array $params): array
    {
        foreach ($this->config['param_aliases'] as $alias => $target) {
            $alias = (string) $alias;
            $target = (string) $target;
            if (array_key_exists($alias, $params) && !array_key_exists($target, $params)) {
                $params[$target] = $params[$alias];
            }
        }

        return $params;
    }

    /**
     * @param array<string,mixed> $p
     * @return array{kind:string,path:string,query:array<string,int|string>,ttl:string,page:int,skip:bool}
     */
    private function buildRequest(string $action, array $p): array
    {
        $c = $this->config;

        if ($action === 'categories') {
            return ['kind' => 'categories', 'path' => '/categories', 'query' => [], 'ttl' => 'categories', 'page' => 1, 'skip' => false];
        }
        if ($action === 'wallpaper') {
            $id = $this->intParam($p, 'id', 1, PHP_INT_MAX, null);

            return ['kind' => 'single', 'path' => '/wallpapers/' . $id, 'query' => [], 'ttl' => 'wallpaper', 'page' => 1, 'skip' => false];
        }
        if (!in_array($action, ['wallpapers', 'latest', 'popular', 'random', 'search', 'live'], true)) {
            throw new AdapterError(404, 'unknown_action', 'Unknown action. Use: ' . implode(', ', self::ACTIONS) . '.');
        }

        $perPage = $this->intParam($p, 'per_page', 1, (int) $c['per_page_max'], (int) $c['per_page_default'], true);
        if (array_key_exists('offset', $p) && !array_key_exists('page', $p)) {
            $page = intdiv($this->intParam($p, 'offset', 0, PHP_INT_MAX, 0), $perPage) + 1;
        } else {
            $page = $this->intParam($p, 'page', 1, 1000000, 1);
        }

        $sort = match ($action) {
            'latest' => 'newest',
            'popular' => 'popular',
            'random' => 'random',
            default => $this->sortParam($p),
        };

        $query = ['per_page' => $perPage, 'sort' => $sort];
        if ($sort !== 'random') {
            $query['page'] = $page; // the API ignores page for random
        }

        $categoryId = $p['category_id'] ?? '';
        if ($categoryId !== '' && $categoryId !== '0' && $categoryId !== 0) { // 0 or empty = all categories
            $query['category_id'] = $this->intParam($p, 'category_id', 1, PHP_INT_MAX, null);
        }

        $term = $p['q'] ?? ($p['search'] ?? '');
        $term = is_scalar($term) ? trim((string) $term) : '';
        if ($term !== '') {
            $clean = preg_replace('/[\x00-\x1F\x7F]/u', '', $term);
            $length = is_string($clean) ? (function_exists('mb_strlen') ? mb_strlen($clean, 'UTF-8') : strlen($clean)) : 0;
            if (!is_string($clean) || $length < 2 || $length > 100) {
                throw new AdapterError(422, 'invalid_search', 'Search text must be 2 to 100 characters.');
            }
            $query['search'] = $clean;
        } elseif ($action === 'search') {
            throw new AdapterError(422, 'missing_search', 'Add q=<text> (2 to 100 characters) to search.');
        }

        $type = is_string($p['type'] ?? null) ? strtolower(trim($p['type'])) : '';
        if ($action === 'live' || $type === 'live') {
            if (!$c['allow_live']) {
                throw new AdapterError(404, 'live_disabled', 'Live wallpapers are turned off in this adapter (allow_live in config.php, Ultra plan).');
            }
            $query['type'] = 'live';
        } elseif ($type === 'image' || !$c['allow_live']) {
            $query['type'] = 'image'; // image-only templates never receive MP4 items
        }

        ksort($query);
        $ttl = $sort === 'random' ? 'random' : ($term !== '' ? 'search' : 'list');

        return [
            'kind' => 'list',
            'path' => '/wallpapers',
            'query' => $query,
            'ttl' => $ttl,
            'page' => $page,
            'skip' => $sort !== 'random' && $page > (int) $c['max_page'],
        ];
    }

    /** @param array<string,mixed> $p */
    private function sortParam(array $p): string
    {
        $sort = is_string($p['sort'] ?? null) ? strtolower(trim($p['sort'])) : '';
        $map = ['' => 'newest', 'newest' => 'newest', 'latest' => 'newest', 'recent' => 'newest', 'oldest' => 'oldest', 'popular' => 'popular', 'random' => 'random'];
        if (!isset($map[$sort])) {
            throw new AdapterError(422, 'invalid_sort', 'sort must be newest, oldest, popular or random.');
        }

        return $map[$sort];
    }

    /** @param array<string,mixed> $p */
    private function intParam(array $p, string $name, int $min, int $max, ?int $default, bool $clampMax = false): int
    {
        $raw = $p[$name] ?? null;
        if ($raw === null || $raw === '') {
            if ($default === null) {
                throw new AdapterError(422, 'missing_' . $name, $name . ' is required.');
            }

            return $default;
        }
        $value = is_int($raw) ? $raw : (is_string($raw) && preg_match('/^\d{1,18}$/', trim($raw)) === 1 ? (int) trim($raw) : null);
        if ($value === null || $value < $min) {
            throw new AdapterError(422, 'invalid_' . $name, $name . ' must be a whole number of at least ' . $min . '.');
        }
        if ($value > $max) {
            if ($clampMax) {
                return $max;
            }
            throw new AdapterError(422, 'invalid_' . $name, $name . ' must be at most ' . $max . '.');
        }

        return $value;
    }

    /** @param array{kind:string,path:string,query:array<string,int|string>,ttl:string,page:int,skip:bool} $request */
    private function fetch(array $request, int $now): Response
    {
        $key = $this->cacheKey($request);
        $ttl = $this->ttl($request['ttl']);

        $entry = $this->cache->get($key);
        $age = $entry !== null ? $now - $entry['stored_at'] : 0;
        if ($entry !== null && ($age < 0 || $age >= MAX_CACHE_AGE)) {
            $this->cache->delete($key); // never older than 24 hours
            $entry = null;
        }
        if ($entry !== null && $age < $ttl) {
            return $this->success($request, $entry['data'], 'HIT', $age);
        }

        $url = $this->config['base_url'] . $request['path'];
        if ($request['query'] !== []) {
            $url .= '?' . http_build_query($request['query'], '', '&', PHP_QUERY_RFC3986);
        }

        try {
            $res = $this->http->get($url, [
                'Authorization' => 'Bearer ' . $this->config['api_key'],
                'Accept' => 'application/json',
                'User-Agent' => 'NexWall-Template-Adapter/' . VERSION,
            ], (int) $this->config['timeout']);
        } catch (\Throwable $e) {
            $this->log('API unreachable: ' . $e->getMessage());

            return $this->staleOr($entry, $age, $request, new AdapterError(502, 'upstream_unavailable', 'The wallpaper service could not be reached. Please try again shortly.'));
        }

        $json = json_decode($res->body, true);
        $json = is_array($json) ? $json : [];

        if ($res->status === 200) {
            if (!array_key_exists('data', $json) || !is_array($json['data'])) {
                $this->log('API returned 200 without a data field');

                return $this->staleOr($entry, $age, $request, new AdapterError(502, 'bad_upstream_response', 'The wallpaper service sent an unexpected answer.'));
            }
            if ($ttl > 0) {
                $this->cache->put($key, $json, $now);
            }
            $this->maybeGc($now);

            return $this->success($request, $json, 'MISS', 0);
        }

        $message = is_string($json['message'] ?? null) ? $json['message'] : '';

        switch ($res->status) {
            case 404:
                $this->cache->delete($key); // removed content: forget it at once

                throw new AdapterError(404, 'not_found', $request['kind'] === 'single' ? 'This wallpaper is no longer available.' : ($message !== '' ? $message : 'Not found.'));
            case 403:
                $this->cache->delete($key); // access restricted: forget it at once
                $this->log('API 403 (plan): ' . $message);

                throw new AdapterError(403, 'plan_upgrade_required', $message !== '' ? $message : 'This content needs a higher NexWall plan.', $this->upgradeInfo($json));
            case 429:
                $retry = $res->header('Retry-After');
                $retry = $retry !== null && ctype_digit($retry) ? (int) $retry : null;
                $code = in_array($json['error'] ?? null, ['rate_limit_exceeded', 'per_minute_limit_exceeded'], true) ? (string) $json['error'] : 'rate_limit_exceeded';
                $extra = $this->upgradeInfo($json) + ($retry !== null ? ['retry_after' => $retry] : []);
                $headers = $retry !== null ? ['Retry-After' => (string) $retry] : [];
                $this->log('API 429 (' . $code . '): the NexWall quota for this key is used up' . (isset($extra['upgrade_url']) ? '; upgrade: ' . $extra['upgrade_url'] : ''));
                $staleHeaders = ['X-NexWall-Quota' => 'exceeded'];
                if (isset($extra['upgrade_url'])) {
                    $staleHeaders['X-NexWall-Upgrade-Url'] = (string) $extra['upgrade_url'];
                }

                return $this->staleOr($entry, $age, $request, new AdapterError(429, $code, $message !== '' ? $message : 'The NexWall request quota for this app is used up for now.', $extra, $headers), $staleHeaders);
            case 401:
                $this->log('API 401: NexWall rejected the API key in config.php');

                throw new AdapterError(502, 'upstream_auth_failed', 'The adapter could not sign in to the wallpaper service. The site owner should check the API key.');
            case 422:
                $extra = is_array($json['errors'] ?? null) ? ['errors' => $json['errors']] : [];

                throw new AdapterError(422, 'invalid_request', $message !== '' ? $message : 'The request was not valid.', $extra);
            default:
                $this->log('API answered HTTP ' . $res->status);

                return $this->staleOr($entry, $age, $request, new AdapterError(502, 'upstream_error', 'The wallpaper service had a problem. Please try again shortly.'));
        }
    }

    /**
     * Serves the last good copy (always younger than 24 hours) when the API fails, else throws.
     *
     * @param array{stored_at:int,data:array<mixed>}|null $entry
     * @param array{kind:string,path:string,query:array<string,int|string>,ttl:string,page:int,skip:bool} $request
     * @param array<string,string> $headers
     */
    private function staleOr(?array $entry, int $age, array $request, AdapterError $error, array $headers = []): Response
    {
        if ($entry !== null && $this->config['stale_if_error']) {
            return $this->success($request, $entry['data'], 'STALE', $age, $headers);
        }

        throw $error;
    }

    /**
     * @param array<string,mixed> $json
     * @return array<string,mixed>
     */
    private function upgradeInfo(array $json): array
    {
        if (!$this->config['pass_upgrade_info']) {
            return [];
        }
        $info = [];
        foreach (['required_plan', 'current_plan', 'upgrade_plan', 'upgrade_price', 'remaining_requests_today'] as $field) {
            if (isset($json[$field]) && is_scalar($json[$field])) {
                $info[$field] = $json[$field];
            }
        }
        $url = $json['upgrade_url'] ?? ($json['quota']['upgrade_url'] ?? null);
        if (is_string($url) && str_starts_with($url, 'https://')) {
            $info['upgrade_url'] = $url;
        }
        if (is_array($json['quota'] ?? null) && is_string($json['quota']['resets_at'] ?? null)) {
            $info['resets_at'] = $json['quota']['resets_at'];
        }

        return $info;
    }

    /**
     * @param array{kind:string,path:string,query:array<string,int|string>,ttl:string,page:int,skip:bool} $request
     * @param array<mixed>         $data API response body
     * @param array<string,string> $headers
     */
    private function success(array $request, array $data, string $cacheState, int $age, array $headers = []): Response
    {
        $o = $this->config['output'];
        $items = is_array($data['data'] ?? null) ? $data['data'] : [];

        if ($request['kind'] === 'single') {
            if ($items === [] || array_is_list_compat($items)) {
                throw new AdapterError(502, 'bad_upstream_response', 'The wallpaper service sent an unexpected answer.');
            }
            $mapped = Mapper::item($items, $o['wallpaper_fields']);
            $body = (string) $o['single_key'] === '' ? $mapped : (array) $o['envelope'] + [(string) $o['single_key'] => $mapped];
        } else {
            $fields = $request['kind'] === 'categories' ? $o['category_fields'] : $o['wallpaper_fields'];
            $list = [];
            foreach ($items as $item) {
                if (is_array($item)) {
                    $list[] = Mapper::item($item, $fields);
                }
            }

            if ((string) $o['list_key'] === '') {
                $body = $list; // bare JSON array
            } else {
                $body = (array) $o['envelope'];
                if ($request['kind'] === 'list') {
                    $current = (int) ($data['current_page'] ?? 1);
                    $last = (int) ($data['last_page'] ?? $current);
                    if (($request['query']['sort'] ?? '') !== 'random') {
                        $last = min($last, (int) $this->config['max_page']);
                    }
                    $source = $data;
                    $source['last_page'] = $last;
                    $hasMore = $current < $last;
                    $paging = Mapper::item($source, $o['paging_fields'], [
                        'has_more' => $hasMore,
                        'next_page' => $hasMore ? $current + 1 : null,
                    ]);
                    if ((string) $o['paging_key'] === '') {
                        $body = $body + $paging;
                    } else {
                        $body[(string) $o['paging_key']] = $paging;
                    }
                }
                $body[(string) $o['list_key']] = $list;
            }
        }

        $maxAge = min(60, $this->ttl($request['ttl']));

        return new Response(200, $body, $headers + [
            'X-Cache' => $cacheState,
            'Age' => (string) max(0, $age),
            'Cache-Control' => 'private, max-age=' . $maxAge,
        ]);
    }

    private function errorResponse(AdapterError $e): Response
    {
        $body = (array) $this->config['output']['error_envelope'] + [
            'error' => $e->errorCode,
            'message' => $e->getMessage(),
        ] + $e->extra;

        return new Response($e->httpStatus, $body, $e->headers + ['Cache-Control' => 'no-store']);
    }

    private function withCors(Response $response): Response
    {
        $origin = $this->config['cors_allow_origin'];
        if ($origin !== '') {
            $response->headers += [
                'Access-Control-Allow-Origin' => $origin,
                'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
                'Access-Control-Allow-Headers' => 'Accept, Content-Type, X-App-Token',
                'Access-Control-Expose-Headers' => 'Retry-After, X-Cache',
                'Vary' => 'Origin',
            ];
        }

        return $response;
    }

    private function health(): Response
    {
        $http = $this->http instanceof UnavailableHttpClient ? 'none' : ($this->http instanceof StreamHttpClient ? 'stream' : ($this->http instanceof CurlHttpClient ? 'curl' : 'custom'));
        $cacheOk = $this->cache->ensureDir();
        $checks = [
            'php_version' => PHP_VERSION,
            'php_ok' => PHP_VERSION_ID >= 80000,
            'http_client' => $http,
            'cache_writable' => $cacheOk,
            'api_key_set' => $this->config['api_key'] !== '',
            'api_host' => (string) parse_url($this->config['base_url'], PHP_URL_HOST),
            'max_cache_age_seconds' => MAX_CACHE_AGE,
        ];
        $ok = $checks['php_ok'] && $http !== 'none' && $cacheOk && $checks['api_key_set'];

        return new Response($ok ? 200 : 500, ['ok' => $ok, 'version' => VERSION] + $checks, ['Cache-Control' => 'no-store']);
    }

    /**
     * @param array<string,mixed> $params
     * @param array<string,mixed> $server
     */
    private function checkAppToken(array $params, array $server): void
    {
        $expected = $this->config['app_token'];
        if ($expected === '') {
            return;
        }
        $given = $server['HTTP_X_APP_TOKEN'] ?? ($params['token'] ?? '');
        if (!is_string($given) || !hash_equals($expected, $given)) {
            throw new AdapterError(401, 'unauthorized', 'Missing or wrong app token.');
        }
    }

    /** @param array<string,mixed> $server */
    private function clientKey(array $server): string
    {
        $ip = '';
        $header = $this->config['trust_proxy_header'];
        if ($header !== '' && is_string($server[$header] ?? null)) {
            $ip = trim(explode(',', $server[$header])[0]);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            $ip = is_string($server['REMOTE_ADDR'] ?? null) ? trim($server['REMOTE_ADDR']) : '';
        }
        if (stripos($ip, '::ffff:') === 0 && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $ip = substr($ip, 7); // IPv4-mapped IPv6
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $binary = inet_pton($ip);
            if ($binary !== false) {
                return 'v6:' . bin2hex(substr($binary, 0, 8)); // one bucket per /64
            }
        }

        return 'v4:' . ($ip !== '' ? $ip : 'unknown');
    }

    /** @param array{kind:string,path:string,query:array<string,int|string>,ttl:string,page:int,skip:bool} $request */
    private function cacheKey(array $request): string
    {
        // The key hash keeps answers for an old key/plan apart from a new one.
        return hash('sha256', $this->config['api_key']) . '|' . $this->config['base_url'] . $request['path'] . '?' . http_build_query($request['query']);
    }

    private function ttl(string $kind): int
    {
        return max(0, min(MAX_CACHE_AGE, (int) ($this->config['cache_ttl'][$kind] ?? 1800)));
    }

    private function maybeGc(int $now): void
    {
        $chance = (int) $this->config['gc_probability'];
        if ($chance > 0 && random_int(1, $chance) === 1) {
            $this->cache->gc($now);
            $this->limiter->gc($now);
        }
    }

    private function log(string $message): void
    {
        if ($this->config['log_errors']) {
            error_log('[nexwall-adapter] ' . $message);
        }
    }
}

/** array_is_list() for PHP 8.0. @param array<mixed> $array */
function array_is_list_compat(array $array): bool
{
    $i = 0;
    foreach ($array as $key => $_) {
        if ($key !== $i++) {
            return false;
        }
    }

    return true;
}

// ---------------------------------------------------------------------------------------------
// Entry point
// ---------------------------------------------------------------------------------------------

function run(): void
{
    $configFile = getenv('NEXWALL_ADAPTER_CONFIG') ?: __DIR__ . '/config.php';
    $config = is_file($configFile) ? require $configFile : [];
    $config = is_array($config) ? $config : [];
    $envKey = getenv('NEXWALL_API_KEY');
    if (is_string($envKey) && $envKey !== '') {
        $config['api_key'] = $envKey;
    }

    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $params = $_GET;
    if ($method === 'POST') {
        $params = array_replace($params, $_POST);
        $raw = file_get_contents('php://input', false, null, 0, 65536);
        if (is_string($raw) && ltrim($raw) !== '' && ltrim($raw)[0] === '{') {
            $json = json_decode($raw, true);
            if (is_array($json)) {
                $params = array_replace($params, $json);
            }
        }
    }

    $adapter = new Adapter($config, make_http_client());
    $response = $adapter->handle($method, $params, $_SERVER, (string) ($_SERVER['PATH_INFO'] ?? ''));

    http_response_code($response->status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    foreach ($response->headers as $name => $value) {
        header($name . ': ' . $value);
    }
    if ($response->status !== 204 && $method !== 'HEAD') {
        echo json_encode($response->body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}

if (!\defined('NEXWALL_ADAPTER_NO_RUN')) {
    run();
}
