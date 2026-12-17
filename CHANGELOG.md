# Changelog

## 1.0.1 (2026-12-17)

Security and reliability fixes from an attacker's-eye review. Replace `api.php` and `.htaccess`; your `config.php` keeps working.

- **API key in PHP error output:** a key pasted into `config.php` without quotes (for example `42|abc…`) made PHP print or log an error message that contains the key. The adapter now answers `500 config_error`, logs only the error type and line, and turns off `display_errors` for its own requests. Unexpected PHP errors now give a JSON `500 internal_error` instead of a PHP error page.
- **Forged proxy headers:** with `trust_proxy_header` set, anyone who reached the server directly could send their own `CF-Connecting-IP` or `X-Forwarded-For` and get a fresh per-IP limit on every request. The header is now believed only from `trusted_proxies` (new; by default Cloudflare's published ranges for `HTTP_CF_CONNECTING_IP`, otherwise loopback and private networks), and `X-Forwarded-For` is read from the right, skipping your own proxies.
- **Disk and inodes:** every new client address created its own rate-limit file. Counters now share at most 256 files with a bounded number of entries each, and counters of earlier days are dropped.
- **Quota:** new optional `upstream_limit` caps the NexWall API calls of all visitors together (cache misses only). Over it, the adapter serves the cached copy or answers `503 busy`.
- **`.htaccess`:** now also blocks copies of `config.php` (`config.php.bak`, `config.php~` …), `error_log` and `*.log` files, dotfiles, backups, archives and `.git/`.
- **Test scripts over the web:** `tests/*.php` now answer 404 unless run from the command line. Before, on hosts that ignore `.htaccess`, anyone could run them (`live-check.php` made an outgoing request and showed server paths).
- **Key in passed-through text:** the API key is replaced with `[hidden]` in every answer and log line, even if an upstream message were to contain it.
- **No-curl fallback fixed:** on PHP 8.0 to 8.3 without the curl extension, every API call failed with `upstream_unavailable`, because the response headers were never read. They now come from the stream's metadata on every PHP version.
- README: links to the NexWall Developer API License instead of quoting its sections.
- New `tests/security-tests.php` and `tests/security-web-tests.php` (run by `tests/run-tests.php`; 219 checks in total).

## 1.0.0 (2026-12-17)

- First release.
