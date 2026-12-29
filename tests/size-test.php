<?php
// Tests the size of answers that otel-apm/insights.php records, on one PHP version: size-test.php <php version>
// Real requests to php-fpm behind nginx, each with and without insights: the visitor must get the same answer.

declare(strict_types=1);

require __DIR__ . '/helpers.php';

$version = $argv[1];

/** Starts php-fpm with its own log, where OpenTelemetry's console exporter writes the spans. */
function fpm(string $name, int $port, bool $insights, array $settings = []): void
{
    global $version;
    file_put_contents("/tmp/{$name}.conf", "[global]\nerror_log = /tmp/{$name}.log\nlog_limit = 1000000\n[www]\nuser = www-data\ngroup = www-data\n"
        . "listen = 127.0.0.1:{$port}\npm = static\npm.max_children = 1\nclear_env = no\ncatch_workers_output = yes\ndecorate_workers_output = no\n");
    $distro = '/opt/opentelemetry/php/distro';
    $command = ["php-fpm{$version}", '-y', "/tmp/{$name}.conf",
        '-d', 'opentelemetry_distro.user_bootstrap_php_file=' . ($insights ? '/addon/otel-apm/insights.php' : ''),
        '-d', 'display_errors=1', '-d', 'html_errors=0', '-d', 'log_errors=0'];
    foreach ($settings as $setting) {
        array_push($command, '-d', $setting);
    }
    $env = ['OTEL_PHP_ENABLED' => 'true', 'OTEL_TRACES_EXPORTER' => 'console', 'OTEL_PHP_LOG_LEVEL_STDERR' => 'error', 'PATH' => getenv('PATH')];
    if (proc_close(proc_open($command, [], $pipes, null, $env)) !== 0) {
        exit("php-fpm {$version} did not start\n");
    }
}

/** @return array{status: string, headers: list<string>, body: string} */
function get(int $port, string $path, string $method = 'GET', array $headers = []): array
{
    $body = (string) file_get_contents("http://127.0.0.1:{$port}/{$path}", false, stream_context_create(['http' => [
        'method' => $method, 'ignore_errors' => true, 'follow_location' => 0, 'header' => $headers, 'timeout' => 20,
    ]]));
    $answer = array_values(array_filter($http_response_header ?? [], fn (string $h): bool => !preg_match('/^(date|etag|last-modified):/i', $h)));

    return ['status' => array_shift($answer) ?? 'no answer', 'headers' => $answer, 'body' => $body];
}

/** From the request's span: the size and the type, each null when it isn't there. Null when the span did not arrive. */
function recorded(string $name, int $from): ?array
{
    for ($i = 0; $i < 100; $i++) {
        $log = (string) file_get_contents("/tmp/{$name}.log", offset: $from);
        // The last attribute that the distro sets on it.
        if (str_contains($log, 'http.response.status_code') && preg_match('/"http.response.status_code": \d+.*^\]$/ms', $log)) {
            check("{$name}: insights are recorded", str_contains($log, 'insights.parts'));

            return [
                preg_match('/"http.response.body.size": (.+?),?$/m', $log, $m) ? json_decode($m[1]) : null,
                preg_match('/"http.response.header.content-type": \[\s*(".+?")\s*\]/', $log, $m) ? json_decode($m[1]) : null,
            ];
        }
        usleep(20_000);
    }

    return null;
}

/** Requests a page with and without insights. Gives what was recorded, after comparing the answers. */
function measured(string $name, string $path, string $method = 'GET', array $headers = []): array
{
    [$with, $without] = PORTS[$name];
    $plain = get($without, $path, $method, $headers);
    $from = (int) filesize("/tmp/{$name}.log");
    $answer = get($with, $path, $method, $headers);
    same("{$name} {$method} {$path}: the same status and headers", [$plain['status'], $plain['headers']], [$answer['status'], $answer['headers']]);
    check("{$name} {$method} {$path}: the same body", $plain['body'] === $answer['body'], [strlen($plain['body']), strlen($answer['body'])]);
    clearstatcache();

    [$size, $type] = recorded($name, $from) ?? ['no trace', 'no trace'];
    $sent = array_values(preg_grep('/^content-type:/i', $answer['headers']))[0] ?? '';
    same("{$name} {$method} {$path}: the type, only with a size", $size === null ? null : trim(substr($sent, 13)), $type);

    return ['size' => $size, 'body' => $answer['body']];
}

/** The ports of nginx with insights and without, per set of PHP settings. */
const PORTS = ['buffered' => [8101, 8102], 'unbuffered' => [8103, 8104], 'compressed' => [8105, 8106]];
$servers = '';
foreach (['buffered' => [], 'unbuffered' => ['output_buffering=0'], 'compressed' => ['zlib.output_compression=1']] as $name => $settings) {
    foreach (PORTS[$name] as $i => $port) {
        $log = $i === 0 ? $name : "{$name}-without";
        fpm($log, $port + 1000, $i === 0, $settings);
        $servers .= "server { listen {$port}; location /internal/ { internal; alias /tmp/; } location / { include /etc/nginx/fastcgi_params;"
            . ' fastcgi_param SCRIPT_FILENAME /addon/tests/size-page.php; fastcgi_param SCRIPT_NAME /size-page.php; fastcgi_pass 127.0.0.1:' . ($port + 1000) . "; } }\n";
    }
}
file_put_contents('/tmp/nginx.conf', "error_log /tmp/nginx.log; pid /tmp/nginx.pid; events {} http { access_log off; gzip on; gzip_types text/plain; {$servers} }");
exec('nginx -c /tmp/nginx.conf', $output, $code);
$code === 0 || exit("nginx did not start\n");
get(PORTS['buffered'][1], 'small'); // makes the file

// --- the size is that of the body the visitor gets
foreach ([
    'default-small', 'default-large', 'nothing', 'small', 'large', 'pieces', 'flushed', 'readfile', 'php-output', 'exit', 'shutdown', 'thrown-away', 'left-open', 'answered',
    'exception', 'levels', 'redirect', 'no-buffer-with-length',
    'yii', 'yii-file', 'yii-file-craft', 'yii-stream', 'symfony', 'symfony-file', 'symfony-stream',
] as $path) {
    $page = measured('buffered', $path);
    same("{$path}: the size", strlen($page['body']), $page['size']);
}
foreach (['large', 'readfile', 'yii', 'yii-file', 'yii-file-craft', 'yii-stream', 'symfony', 'symfony-file', 'symfony-stream'] as $path) {
    same("{$path}: all of it", 300_000, strlen(get(PORTS['buffered'][1], $path)['body']));
}

// --- before compression by the web server
$page = measured('buffered', 'large', headers: ['Accept-Encoding: gzip']);
same('nginx compresses: the size before that', [300_000, 300_000], [$page['size'], strlen((string) gzdecode($page['body']))]);

// --- a part of a file
foreach (['yii-file', 'yii-file-craft', 'symfony-file'] as $path) {
    $page = measured('buffered', $path, headers: ['Range: bytes=100-1099']);
    same("{$path}, a part: the size", [1000, 1000], [strlen($page['body']), $page['size']]);
}

// --- left out when it isn't known
foreach (['no-buffer', 'flushed-away', 'own-handler', 'not-modified', 'accel', 'memory', 'yii-error-page'] as $path) {
    same("{$path}: no size", null, measured('buffered', $path)['size']);
}
same('gzip by PHP: no size', null, measured('buffered', 'gzip', headers: ['Accept-Encoding: gzip'])['size']);
same('HEAD: no size', null, measured('buffered', 'large', 'HEAD')['size']);
same('zlib.output_compression: no size', null, measured('compressed', 'large', headers: ['Accept-Encoding: gzip'])['size']);

// --- without output_buffering there is only Content-Length
foreach (['large' => null, 'yii' => null, 'symfony' => null, 'yii-file' => 300_000, 'symfony-file' => 300_000] as $path => $size) {
    same("without a buffer, {$path}: the size", $size, measured('unbuffered', $path)['size']);
}

finish("size of answers on PHP {$version}");
