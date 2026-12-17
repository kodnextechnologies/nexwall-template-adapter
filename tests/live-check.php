<?php
/**
 * Live connection check: can this server reach the NexWall API?
 *
 *   php tests/live-check.php              uses the keyless demo endpoint (no API key, 1 request)
 *   php tests/live-check.php --with-key   also calls /categories through the adapter with the key
 *                                         in config.php (1 request of your quota, then cached)
 *
 * Run it on your hosting (SSH or a cron "run once") after uploading. The demo endpoint allows
 * 10 requests a minute and 30 a day per IP, so do not run this in a loop.
 */

declare(strict_types=1);

use NexWallAdapter\Adapter;
use NexWallAdapter\Config;
use NexWallAdapter\Mapper;

use function NexWallAdapter\make_http_client;

use const NexWallAdapter\DEFAULT_BASE_URL;
use const NexWallAdapter\VERSION;

if (PHP_SAPI !== 'cli') { // command line only: never run over the web (Nginx ignores .htaccess)
    http_response_code(404);
    exit;
}

\define('NEXWALL_ADAPTER_NO_RUN', true);

$root = dirname(__DIR__);
require $root . '/api.php';

$ok = true;
$http = make_http_client();
echo 'NexWall Template Adapter ' . VERSION . ', PHP ' . PHP_VERSION . ', HTTP client: ' . get_class($http) . "\n\n";

// 1. Keyless demo endpoint -------------------------------------------------------------------------
$url = DEFAULT_BASE_URL . '/demo/wallpapers?per_page=3';
echo "1) GET {$url}\n";
try {
    $res = $http->get($url, ['Accept' => 'application/json', 'User-Agent' => 'NexWall-Template-Adapter/' . VERSION], 15);
    $json = json_decode($res->body, true);
    echo '   HTTP ' . $res->status . "\n";
    if ($res->status === 200 && is_array($json['data'] ?? null)) {
        $fields = Config::defaults()['output']['wallpaper_fields'];
        echo '   ' . count($json['data']) . " wallpapers received. First one, mapped with the default fields:\n";
        $first = $json['data'][0] ?? [];
        echo '   ' . json_encode(is_array($first) ? Mapper::item($first, $fields) : null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    } else {
        $ok = false;
        echo '   Unexpected answer: ' . substr($res->body, 0, 300) . "\n";
        if ($res->status === 429) {
            echo "   (429 = the demo's per-IP limit; wait and try again later)\n";
        }
    }
} catch (\Throwable $e) {
    $ok = false;
    echo '   FAILED: ' . $e->getMessage() . "\n";
    echo "   Your host may block outgoing HTTPS requests. Ask the host to allow outbound connections to nexwall.kodnextech.com:443.\n";
}

// 2. Through the adapter with your key (optional) ----------------------------------------------------
if (in_array('--with-key', $argv, true)) {
    echo "\n2) action=categories through the adapter, with the key from config.php\n";
    $configFile = $root . '/config.php';
    $config = is_file($configFile) ? require $configFile : [];
    $config = is_array($config) ? $config : [];
    $envKey = getenv('NEXWALL_API_KEY');
    if (is_string($envKey) && $envKey !== '') {
        $config['api_key'] = $envKey;
    }
    $adapter = new Adapter($config, $http);
    $response = $adapter->handle('GET', ['action' => 'categories'], ['REMOTE_ADDR' => '127.0.0.1']);
    echo '   HTTP ' . $response->status . ', X-Cache: ' . ($response->headers['X-Cache'] ?? '-') . "\n";
    echo '   ' . substr((string) json_encode($response->body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 400) . "\n";
    $ok = $ok && $response->status === 200;
}

echo "\n" . ($ok ? 'OK' : 'NOT OK') . "\n";
exit($ok ? 0 : 1);
