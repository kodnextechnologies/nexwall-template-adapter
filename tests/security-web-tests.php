<?php
/**
 * End-to-end security tests over real HTTP, run by tests/security-tests.php.
 *
 * Starts two PHP built-in web servers on 127.0.0.1: a fake NexWall API that records every request,
 * and a copy of the adapter (api.php, tests/, config.php with a test key). The built-in server, like
 * Nginx, ignores .htaccess, and it runs with display_errors=1 and a public error_log file, like a
 * carelessly set up shared host. No real API key and no internet access are used.
 */

declare(strict_types=1);

namespace NexWallAdapter\Tests;

use NexWallAdapter\CurlHttpClient;
use NexWallAdapter\StreamHttpClient;

if (PHP_SAPI !== 'cli') { // never over the web
    http_response_code(404);
    exit;
}
if (!\function_exists(__NAMESPACE__ . '\check')) {
    exit("Run tests/run-tests.php instead.\n");
}

function free_port(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if ($socket === false) {
        throw new \RuntimeException('No free port: ' . $error);
    }
    $name = (string) stream_socket_get_name($socket, false);
    fclose($socket);

    return (int) substr($name, (int) strrpos($name, ':') + 1);
}

/**
 * Starts `php -S 127.0.0.1:<port>` in $docroot. The child gets this environment minus any real
 * NexWall settings, so a key in the developer's own environment can never be used.
 *
 * @param array<string,string> $ini
 * @return array{0:resource,1:int}
 */
function start_server(string $docroot, ?string $router, array $ini = []): array
{
    $port = free_port();
    $cmd = [PHP_BINARY];
    foreach ($ini as $name => $value) {
        $cmd[] = '-d';
        $cmd[] = $name . '=' . $value;
    }
    array_push($cmd, '-S', '127.0.0.1:' . $port, '-t', $docroot);
    if ($router !== null) {
        $cmd[] = $router;
    }
    $env = getenv();
    unset($env['NEXWALL_API_KEY'], $env['NEXWALL_ADAPTER_CONFIG']);
    $serverLog = $docroot . '/../' . basename($docroot) . '-server.log';
    $process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'a'], 2 => ['file', $serverLog, 'a']], $pipes, $docroot, $env);
    if (!\is_resource($process)) {
        throw new \RuntimeException('Could not start php -S');
    }
    for ($i = 0; $i < 100; $i++) {
        $connection = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
        if ($connection !== false) {
            fclose($connection);

            return [$process, $port];
        }
        usleep(50_000);
    }
    proc_terminate($process);

    throw new \RuntimeException('php -S did not start on port ' . $port);
}

/**
 * A plain HTTP/1.0 request, so the test sees exactly what a browser or an app would get.
 *
 * @return array{status:int,headers:array<string,string>,body:string,raw:string}
 */
function http_request(int $port, string $target, string $method = 'GET'): array
{
    $connection = fsockopen('127.0.0.1', $port, $errno, $error, 5);
    if ($connection === false) {
        throw new \RuntimeException('connect failed: ' . $error);
    }
    stream_set_timeout($connection, 20);
    fwrite($connection, "{$method} {$target} HTTP/1.0\r\nHost: 127.0.0.1:{$port}\r\nUser-Agent: security-test\r\nConnection: close\r\n\r\n");
    $raw = (string) stream_get_contents($connection);
    fclose($connection);
    [$head, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
    $lines = explode("\r\n", $head);
    preg_match('#^HTTP/\S+\s+(\d{3})#', (string) array_shift($lines), $m);
    $headers = [];
    foreach ($lines as $line) {
        $parts = explode(':', $line, 2);
        if (\count($parts) === 2) {
            $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
        }
    }

    return ['status' => (int) ($m[1] ?? 0), 'headers' => $headers, 'body' => $body, 'raw' => $raw];
}

$root = dirname(__DIR__);
$base = temp_dir();
$upstreamDir = $base . '/upstream';
$site = $base . '/site';
mkdir($upstreamDir);
mkdir($site . '/cache', 0777, true);
mkdir($site . '/tests');

// Fake NexWall API: records method, path and Authorization header of each request.
file_put_contents($upstreamDir . '/router.php', <<<'PHP'
<?php
$headers = function_exists('getallheaders') ? getallheaders() : [];
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? ($headers['Authorization'] ?? null);
file_put_contents(__DIR__ . '/requests.log', json_encode(['uri' => $_SERVER['REQUEST_URI'], 'auth' => $auth]) . "\n", FILE_APPEND | LOCK_EX);
header('Content-Type: application/json');
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/api/developer/v1/categories') {
    echo json_encode(['data' => [['id' => 5, 'name' => 'AMOLED Dark', 'slug' => 'amoled-dark', 'cover_image_url' => null, 'wallpaper_count' => 3, 'is_premium' => false]]]);
} elseif ($path === '/api/developer/v1/wallpapers/302') {
    http_response_code(302);
    header('Location: http://127.0.0.1:' . $_SERVER['SERVER_PORT'] . '/steal-the-key');
} else {
    http_response_code(404);
    echo json_encode(['message' => 'Not found']);
}
PHP);

// A deployed copy of the adapter.
copy($root . '/api.php', $site . '/api.php');
copy($root . '/.htaccess', $site . '/.htaccess');
copy($root . '/config.example.php', $site . '/config.example.php');
copy($root . '/cache/.htaccess', $site . '/cache/.htaccess');
copy($root . '/cache/index.html', $site . '/cache/index.html');
foreach (glob($root . '/tests/*.php') ?: [] as $file) {
    copy($file, $site . '/tests/' . basename($file));
}

$servers = [];
try {
    [$servers[], $upPort] = start_server($upstreamDir, $upstreamDir . '/router.php');
    $upstreamBase = 'http://127.0.0.1:' . $upPort . '/api/developer/v1';
    $e2eKey = 'nw_test_E2E_SECRET_KEY_9876';
    $goodConfig = "<?php\nreturn ['api_key' => '{$e2eKey}', 'base_url' => '{$upstreamBase}', 'cache_dir' => __DIR__ . '/cache'];\n";
    file_put_contents($site . '/config.php', $goodConfig);
    // Two careless hosts: one shows PHP errors to visitors, one writes them to a public error_log file.
    $noOpcache = ['opcache.enable' => '0', 'opcache.enable_cli' => '0']; // config.php is rewritten between requests
    [$servers[], $port] = start_server($site, null, $noOpcache + ['display_errors' => '1', 'html_errors' => '1', 'log_errors' => '0']);
    [$servers[], $logPort] = start_server($site, null, $noOpcache + ['display_errors' => '0', 'log_errors' => '1', 'error_log' => '"' . str_replace('\\', '/', $site) . '/error_log"']);
    $upstreamLog = static fn (): string => (string) @file_get_contents($upstreamDir . '/requests.log');
    $isJson = static fn (array $r): bool => str_starts_with($r['headers']['content-type'] ?? '', 'application/json')
        && ($r['headers']['x-content-type-options'] ?? '') === 'nosniff'
        && \is_array(json_decode($r['body'], true));

    // The key travels only to the API.
    $r = http_request($port, '/api.php/categories');
    same(200, $r['status'], 'e2e: categories through the real adapter');
    check($isJson($r), 'e2e: JSON with Content-Type application/json and nosniff');
    check(!str_contains($r['raw'], 'E2E_SECRET'), 'e2e: the key is not in the answer or its headers');
    check(str_contains($upstreamLog(), '"auth":"Bearer ' . $e2eKey . '"'), 'e2e: the key was sent to the API as a Bearer token');

    // Redirects are never followed: the Authorization header would go along to the new address.
    $r = http_request($port, '/api.php/wallpapers/302');
    same(502, $r['status'], 'e2e: an API redirect becomes 502');
    foreach ([new CurlHttpClient(), new StreamHttpClient()] as $client) {
        if ($client instanceof CurlHttpClient && !\function_exists('curl_init')) {
            continue;
        }
        $name = (new \ReflectionClass($client))->getShortName();
        foreach (['/wallpapers/302' => 302, '/categories' => 200, '/wallpapers/999' => 404] as $path => $expected) {
            try {
                $status = $client->get($upstreamBase . $path, ['Authorization' => 'Bearer ' . $e2eKey], 5)->status;
            } catch (\Throwable $e) {
                $status = 'exception: ' . $e->getMessage();
            }
            same($expected, $status, "e2e: {$name} GET {$path}" . ($expected === 302 ? ' returns the redirect instead of following it' : ''));
        }
    }
    check(!str_contains($upstreamLog(), 'steal-the-key'), 'e2e: no request (and no key) ever reached the redirect target');

    // Errors are JSON and echo nothing from the request.
    $r = http_request($port, '/api.php?action=' . rawurlencode('<script>alert(1)</script>'));
    same(404, $r['status'], 'e2e: unknown action');
    check($isJson($r) && !str_contains($r['raw'], '<script'), 'e2e: error is JSON, nothing reflected');
    $r = http_request($port, '/api.php/categories', 'HEAD');
    same([200, ''], [$r['status'], $r['body']], 'e2e: HEAD has no body');

    // Without .htaccess: config.php is run, not shown; the test scripts refuse to run.
    $r = http_request($port, '/config.php');
    check(!str_contains($r['raw'], 'E2E_SECRET') && trim($r['body']) === '', 'e2e: /config.php prints nothing');
    foreach (['run-tests.php', 'live-check.php', 'security-tests.php', 'security-web-tests.php'] as $script) {
        $r = http_request($port, '/tests/' . $script);
        same([404, ''], [$r['status'], $r['body']], "e2e: /tests/{$script} answers 404 and runs nothing over the web");
    }

    // A key pasted without quotes makes config.php fail with the key in the PHP error message.
    $brokenConfigs = [
        'undefined constant' => "<?php\nreturn ['api_key' => 42|sEcReTpLaInKeY4711xyz, 'base_url' => '{$upstreamBase}'];\n",
        'parse error' => "<?php\nreturn ['api_key' => 42|7sEcReTpLaInKeY4711xyz, 'base_url' => '{$upstreamBase}'];\n",
    ];
    foreach ($brokenConfigs as $label => $content) {
        file_put_contents($site . '/config.php', $content);
        clearstatcache();
        foreach ([$port, $logPort] as $p) {
            $r = http_request($p, '/api.php/categories');
            same(500, $r['status'], "e2e: broken config.php ({$label}) gives 500");
            check($isJson($r) && (json_decode($r['body'], true)['error'] ?? null) === 'config_error', "e2e: ... as JSON error config_error");
            check(!str_contains($r['raw'], 'sEcReT'), "e2e: ... without the key in the answer");
        }
    }
    $publicLog = http_request($port, '/error_log');
    check(str_contains($publicLog['raw'], 'config.php could not be loaded'), 'e2e: the problem is logged for the owner');
    check(!str_contains((string) @file_get_contents($site . '/error_log') . $publicLog['raw'], 'sEcReT'), 'e2e: ... and the key is not in the error_log file (served as text here, as on many cPanel hosts)');
    file_put_contents($site . '/config.php', $goodConfig);
} finally {
    foreach ($servers as $process) {
        proc_terminate($process);
        proc_close($process);
    }
}
