<?php
// #ddev-generated
// Summarises one trace from Jaeger into a short report: where the time went,
// which SQL statements repeat (N+1 candidates), the slowest queries, outgoing
// HTTP calls and errors. Run through `ddev apm analyze`; it runs in the web
// container, where PHP CLI is not instrumented.
//
//   php analyze.php --trace=<id> [--wait=15] [--json] [--full] [--top=10] [--min-repeat=10] [--ui=<jaeger url>]
//   php analyze.php --trace=<id> --trace=<id> ...   several runs of one page: reports the median run
//   php analyze.php --latest [...]
//   php analyze.php --compare [--json] < two --json reports, separated by a line holding only \x1e

declare(strict_types=1);

ini_set('memory_limit', '1G');

// The container's own name: "jaeger" is also the name of the Jaeger of every other running project.
define('JAEGER', 'http://' . (getenv('DDEV_SITENAME') ? 'ddev-' . getenv('DDEV_SITENAME') . '-jaeger' : 'jaeger') . ':16686');

$opts = getopt('', ['trace:', 'latest', 'wait:', 'json', 'full', 'top:', 'min-repeat:', 'ui:', 'service:', 'compare']);
$json = isset($opts['json']);
$full = isset($opts['full']);
$top = max(1, (int) ($opts['top'] ?? 10));
$minRepeat = max(2, (int) ($opts['min-repeat'] ?? 10));
$wait = max(0, (int) ($opts['wait'] ?? 15));
$ui = rtrim((string) ($opts['ui'] ?? ''), '/');
$service = (string) ($opts['service'] ?? (getenv('OTEL_SERVICE_NAME') ?: ''));

function fail(string $message, int $code = 1): never
{
    fwrite(STDERR, "apm analyze: {$message}\n");
    exit($code);
}

function fetchJson(string $url): ?array
{
    $ctx = stream_context_create(['http' => ['timeout' => 10, 'ignore_errors' => true]]);
    // Jaeger can answer 500 for a trace whose spans are coming in at that moment. The next try works.
    for ($try = 1; $try <= 5; $try++) {
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) {
            fail("Jaeger is not reachable at " . JAEGER . ". Is the jaeger service running? (ddev apm)");
        }
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $status = (int) $m[1];
            }
        }
        if ($status < 500) {
            break;
        }
        usleep(300_000);
    }
    if ($status === 404) {
        return null;
    }
    $data = json_decode($body, true);
    if (!is_array($data)) {
        fail("unexpected answer from Jaeger (HTTP {$status}): " . substr($body, 0, 200));
    }
    if (isset($data['error'])) {
        $msg = is_array($data['error']) ? ($data['error']['message'] ?? json_encode($data['error'])) : (string) $data['error'];
        if (stripos($msg, 'not found') !== false) {
            return null;
        }
        fail("Jaeger error: {$msg}");
    }

    return $data;
}

/** @return list<array> spans from an OTLP JSON answer */
function flattenSpans(array $data): array
{
    $spans = [];
    foreach ($data['result']['resourceSpans'] ?? [] as $rs) {
        $resourceService = null;
        foreach ($rs['resource']['attributes'] ?? [] as $a) {
            if ($a['key'] === 'service.name') {
                $resourceService = attrValue($a['value']);
            }
        }
        foreach ($rs['scopeSpans'] ?? [] as $ss) {
            foreach ($ss['spans'] ?? [] as $s) {
                $attrs = [];
                foreach ($s['attributes'] ?? [] as $a) {
                    $attrs[$a['key']] = attrValue($a['value']);
                }
                $statusCode = $s['status']['code'] ?? 0;
                $spans[] = [
                    'trace' => $s['traceId'],
                    'id' => $s['spanId'],
                    'parent' => $s['parentSpanId'] ?? '',
                    'name' => $s['name'],
                    'kind' => $s['kind'] ?? 0,
                    'start' => (int) $s['startTimeUnixNano'],
                    'end' => (int) $s['endTimeUnixNano'],
                    'attrs' => $attrs,
                    'links' => array_map(fn ($l) => $l['spanId'], $s['links'] ?? []),
                    'error' => $statusCode === 2 || $statusCode === 'STATUS_CODE_ERROR',
                    'statusMessage' => $s['status']['message'] ?? '',
                    'events' => $s['events'] ?? [],
                    'service' => $resourceService,
                ];
            }
        }
    }

    return $spans;
}

function attrValue(array $v): mixed
{
    if (isset($v['arrayValue'])) {
        return array_map('attrValue', $v['arrayValue']['values'] ?? []);
    }

    return $v['stringValue'] ?? $v['intValue'] ?? $v['doubleValue'] ?? $v['boolValue'] ?? null;
}

function findLatestTraceId(string $service): string
{
    if ($service === '') {
        fail('no service name: set OTEL_SERVICE_NAME or pass --service');
    }
    $q = http_build_query([
        'query.service_name' => $service,
        'query.start_time_min' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600),
        'query.start_time_max' => gmdate('Y-m-d\TH:i:s\Z', time() + 60),
        'query.num_traces' => 1,
    ]);
    $data = fetchJson(JAEGER . "/api/v3/traces?{$q}");
    $spans = $data ? flattenSpans($data) : [];
    if (!$spans) {
        fail("no traces for service '{$service}' in the last hour. Load a page first, or run: ddev apm analyze /some/path");
    }
    $ids = array_flip(array_column($spans, 'id'));
    $latest = null;
    foreach ($spans as $s) {
        if (!isset($ids[$s['parent']]) && ($latest === null || $s['start'] > $latest['start'])) {
            $latest = $s;
        }
    }

    return ($latest ?? $spans[0])['trace'];
}

/** What web requests get: the `ddev apm` toggle file wins over OTEL_PHP_ENABLED. */
function tracingOff(): bool
{
    $toggle = @file_get_contents('/etc/php/' . (getenv('DDEV_PHP_VERSION') ?: PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION) . '/fpm/conf.d/99-otel-apm-toggle.ini');
    if ($toggle && preg_match('/^opentelemetry_distro\.enabled\s*=\s*(\S+)/m', $toggle, $m)) {
        return !filter_var($m[1], FILTER_VALIDATE_BOOLEAN);
    }
    $env = getenv('OTEL_PHP_ENABLED');

    return $env !== false && !filter_var($env, FILTER_VALIDATE_BOOLEAN);
}

/** Waits until the trace exists and its span count stops changing. */
function loadTrace(string $traceId, int $wait): array
{
    $deadline = microtime(true) + $wait;
    $last = -1;
    $spans = [];
    do {
        $data = fetchJson(JAEGER . "/api/v3/traces/{$traceId}");
        $spans = $data ? flattenSpans($data) : [];
        $n = count($spans);
        if ($n > 0 && $n === $last) {
            return $spans;
        }
        $last = $n;
        if ($n === 0 && tracingOff()) {
            fail("trace {$traceId} is not in Jaeger, and tracing is off. Turn it on with 'ddev apm on' and try again.");
        }
        if (microtime(true) >= $deadline) {
            break;
        }
        usleep(500_000);
    } while (true);

    if (!$spans) {
        fail("trace {$traceId} not found in Jaeger" . ($wait ? " after {$wait}s" : '')
            . ". Is tracing on (ddev apm), and does the URL run PHP? Jaeger only keeps the most recent traces, in memory."
            . (getenv('OTEL_PHP_EXCLUDED_URLS') ? ' Addresses that match OTEL_PHP_EXCLUDED_URLS are not recorded.' : ''));
    }

    return $spans;
}

function normalizeSql(string $sql): string
{
    $s = preg_replace('#/\*.*?\*/#s', ' ', $sql);
    $s = preg_replace('/\s+/', ' ', trim($s));
    $s = preg_replace('/:\w+/', '?', $s);                         // named placeholders
    $s = preg_replace("/'(?:[^'\\\\]|\\\\.|'')*'/", '?', $s);      // string literals
    $s = preg_replace('/(?<![\w`.])-?\d+(?:\.\d+)?\b/', '?', $s);  // numbers
    $s = preg_replace('/\bIN\s*\(\s*\?(?:\s*,\s*\?)*\s*\)/i', 'IN (?+)', $s);
    $s = preg_replace('/(\(\s*\?(?:\s*,\s*\?)*\s*\))(?:\s*,\s*\(\s*\?(?:\s*,\s*\?)*\s*\))+/', '$1, ...', $s);

    return $s;
}

function tablesOf(string $sql): array
{
    preg_match_all('/\b(?:FROM|JOIN|INTO|UPDATE)\s+[`"\[]?([\w.$]+)[`"\]]?/i', $sql, $m);
    $tables = array_values(array_unique(array_filter($m[1], fn ($t) => !in_array(strtolower($t), ['select', 'dual'], true))));

    return $tables;
}

/** Total length of the union of [start,end] intervals, in ns. */
function unionNs(array $intervals): int
{
    if (!$intervals) {
        return 0;
    }
    usort($intervals, fn ($a, $b) => $a[0] <=> $b[0]);
    $total = 0;
    [$cs, $ce] = $intervals[0];
    foreach ($intervals as [$s, $e]) {
        if ($s > $ce) {
            $total += $ce - $cs;
            [$cs, $ce] = [$s, $e];
        } else {
            $ce = max($ce, $e);
        }
    }

    return $total + ($ce - $cs);
}

function ms(int|float $ns): float
{
    return round($ns / 1e6, 1);
}

function pct(int|float $part, int|float $whole): int
{
    return $whole > 0 ? (int) round(100 * $part / $whole) : 0;
}

/** For display: a long SELECT column list hides the FROM/WHERE that tells statements apart. */
function compactSql(string $sql): string
{
    $s = preg_replace('/\s+/', ' ', trim($sql));

    // Every SELECT, subqueries included: the column list up to its FROM.
    return preg_replace_callback('/\bSELECT\s+(DISTINCT\s+)?((?:(?!\bSELECT\b).)+?)\s+FROM\s/i', function ($m) {
        return strlen($m[2]) > 40 ? "SELECT {$m[1]}… FROM " : $m[0];
    }, $s);
}

/** The WHERE clause that filters on values (has a ?), not one inside a JOIN condition. */
function filterClause(string $sql): ?string
{
    $parts = preg_split('/\bWHERE\s+/i', $sql);
    array_shift($parts);
    foreach ($parts as $part) {
        if (str_contains($part, '?')) {
            return trim($part);
        }
    }

    return $parts ? trim(end($parts)) : null;
}

function clip(string $s, bool $full, int $len = 220): string
{
    return $full || mb_strlen($s) <= $len ? $s : mb_substr($s, 0, $len - 1) . '…';
}

/** Schema lookups: frameworks cache these outside dev mode (Craft/Yii with devMode on does not). */
function isSchemaQuery(string $norm): bool
{
    return (bool) preg_match(
        '/\binformation_schema\b|\bpg_catalog\b|\bpg_(?:attribute|class|constraint|index|namespace|type)\b|\bsqlite_master\b'
        . '|^\s*SHOW\s+(?:FULL\s+)?(?:COLUMNS|FIELDS|TABLES|INDEX|INDEXES|KEYS|CREATE\s+TABLE)\b|^\s*DESC(?:RIBE)?\s|^\s*PRAGMA\s/i',
        $norm
    );
}

/** A call to the machine itself is dev tooling, such as the check whether the Vite dev server runs. */
function isLocalUrl(?string $url): bool
{
    $host = $url ? strtolower((string) parse_url($url, PHP_URL_HOST)) : '';

    return in_array(trim($host, '[]'), ['localhost', '127.0.0.1', '::1', '0.0.0.0', 'host.docker.internal'], true);
}

/**
 * The stretches in which a repeated statement really ran: its runs, split
 * where the pause between two runs is far longer than usual. The time from
 * first to last run also counts everything else the page did in between.
 *
 * @param list<array{int,int}> $times [start, end] per run
 * @return list<array{int,int}>
 */
function bursts(array $times): array
{
    usort($times, fn ($a, $b) => $a[0] <=> $b[0]);
    $gaps = [];
    for ($i = 1; $i < count($times); $i++) {
        $gaps[] = max(0, $times[$i][0] - $times[$i - 1][1]);
    }
    if (!$gaps) {
        return $times;
    }
    $sorted = $gaps;
    sort($sorted);
    $limit = max(5 * $sorted[intdiv(count($sorted), 2)], 1_000_000); // 5× the median pause, at least 1 ms
    $out = [];
    [$cs, $ce] = $times[0];
    foreach ($gaps as $i => $gap) {
        if ($gap > $limit) {
            $out[] = [$cs, $ce];
            $cs = $times[$i + 1][0];
        }
        $ce = max($ce, $times[$i + 1][1]);
    }
    $out[] = [$cs, $ce];

    return $out;
}

/**
 * Compiled Twig classes (__TwigTemplate_<hash>) to template names. Sampled
 * stack spans carry the compiled file paths; each compiled file names its
 * template in a comment above the class.
 *
 * @return array<string, string> class name => template
 */
function twigTemplates(array $spans): array
{
    $dirs = [];
    foreach ($spans as $s) {
        if (!str_contains($s['name'], '__TwigTemplate_')) {
            continue;
        }
        preg_match_all('#(/[^\s():]+)/[0-9a-f]{2}/[0-9a-f]{20,}\.php#', (string) ($s['attrs']['code.stacktrace'] ?? ''), $m);
        foreach ($m[1] as $dir) {
            $dirs[$dir] = true;
        }
    }
    $map = [];
    foreach (array_keys($dirs) as $dir) {
        foreach (glob("{$dir}/*/*.php") ?: [] as $file) {
            $head = (string) @file_get_contents($file, false, null, 0, 4096);
            if (preg_match('#/\* (.+?) \*/\s*class (__TwigTemplate_\w+)#', $head, $m)) {
                $map[$m[2]] = $m[1];
            }
        }
    }

    return $map;
}

/** A span that insights.php made for a template. */
function isTemplateSpan(array $span): bool
{
    return isset($span['attrs']['template.name'], $span['attrs']['template.self_ms']);
}

/** @return list<array> the rows of a JSON attribute */
function jsonRows(mixed $json): array
{
    $rows = is_string($json) ? json_decode($json, true) : null;

    return is_array($rows) ? $rows : [];
}

/**
 * Templates and file lookups, as recorded by insights.php ('ddev apm insights on').
 * The totals are on the root span, and are exact. The time between a
 * template span's start and end is not used: a block of a page runs during its
 * layout, and frequent templates share a span.
 *
 * @param array<string, list<array{int,int}>> $queryTimes template => its own queries
 * @return array{array, array} templates, files. 'measured' is false when not recorded, which is not the same as 0
 */
function insights(array $root, array $queryTimes, int $top): array
{
    // Only those of the root: a call to another traced site puts the totals of that request in this trace too.
    $totals = $root['attrs'] ?? [];
    $parts = explode(',', (string) ($totals['insights.parts'] ?? ''));

    $templates = ['measured' => false];
    if (in_array('templates', $parts, true)) {
        $rows = jsonRows($totals['template.summary'] ?? null);
        $templates = [
            'measured' => true,
            'renders' => (int) ($totals['template.count'] ?? 0),
            'distinct' => (int) ($totals['template.summary_total'] ?? count($rows)),
            // Not the sum of the rows: those are limited.
            'self_ms' => round((float) ($totals['template.total_ms'] ?? 0), 1),
            'unmeasured' => (int) ($totals['template.unmeasured'] ?? 0),
            'list' => array_map(fn (array $t) => [
                'template' => $t['name'],
                'path' => ($t['path'] ?? '') !== '' ? $t['path'] : null,
                'engine' => $t['engine'],
                'kind' => $t['kind'],
                'count' => (int) $t['count'],
                'self_ms' => round((float) $t['self_ms'], 1),
                'query_ms' => ms(unionNs($queryTimes["{$t['engine']} {$t['kind']} {$t['name']}"] ?? [])),
                'file_lookups' => (int) $t['files'],
                'file_ms' => round((float) $t['files_ms'], 1),
            ], array_slice($rows, 0, $top)),
        ];
    }

    $files = ['measured' => false];
    if (in_array('files', $parts, true)) {
        $files = [
            'measured' => true,
            'count' => (int) ($totals['file.count'] ?? 0),
            'ms' => round((float) ($totals['file.ms'] ?? 0), 1),
            'checks' => (int) ($totals['file.check_count'] ?? 0),
            'lists' => (int) ($totals['file.list_count'] ?? 0),
            'reads' => (int) ($totals['file.read_count'] ?? 0),
            'distinct_paths' => (int) ($totals['file.path_count'] ?? 0),
            'functions' => (object) jsonRows($totals['file.functions'] ?? null),
            'top_paths' => array_map(fn (array $f) => [
                'path' => $f['path'],
                'count' => (int) $f['count'],
                'ms' => round((float) $f['ms'], 1),
                'functions' => (object) $f['functions'],
                'template' => $f['template'] ?? null,
            ], array_slice(jsonRows($totals['file.top_paths'] ?? null), 0, $top)),
        ];
    }

    return [$templates, $files];
}

function median(array $values): float|int
{
    sort($values);

    return $values[intdiv(count($values) - 1, 2)];
}

function signed(float|int $n): string
{
    return ($n > 0 ? '+' : '') . $n;
}

// ---------------------------------------------------------------------------

/** One trace, summarised. */
function buildReport(string $traceId, int $wait, array $cfg): array
{
    ['full' => $full, 'top' => $top, 'minRepeat' => $minRepeat, 'ui' => $ui, 'service' => $service] = $cfg;

    $spans = loadTrace($traceId, $wait);
    $byId = [];
    $children = [];
    foreach ($spans as $s) {
        $byId[$s['id']] = $s;
    }
    $isDb = fn (array $s) => isset($s['attrs']['db.system.name']) || isset($s['attrs']['db.system']);
    // Template spans have a section of their own. Everything else is reported as if
    // they were not there, so a request gives the same figures with and without them.
    $queryTimes = [];
    foreach ($spans as $s) {
        if (isTemplateSpan($s)) {
            continue;
        }
        if ($isDb($s)) {
            // The template that ran it. There can be other spans in between, such as Eloquent's.
            $up = $byId[$s['parent']] ?? null;
            while ($up && !isTemplateSpan($up)) {
                $up = $byId[$up['parent']] ?? null;
            }
            if ($up) {
                $queryTimes["{$up['attrs']['template.engine']} {$up['attrs']['template.kind']} {$up['attrs']['template.name']}"][] = [$s['start'], $s['end']];
            }
        }
        while (isset($byId[$s['parent']]) && isTemplateSpan($byId[$s['parent']])) {
            $s['parent'] = $byId[$s['parent']]['parent'];
        }
        $children[$s['parent']][] = [$s['start'], $s['end']];
    }

    // Root: the span whose parent is not in this trace (an incoming traceparent
    // gives the root a parent id from outside).
    $root = null;
    foreach ($spans as $s) {
        if (!isset($byId[$s['parent']]) && ($root === null || $s['start'] < $root['start'])) {
            $root = $s;
        }
    }
    $traceStart = min(array_column($spans, 'start'));
    $traceEnd = max(array_column($spans, 'end'));
    $reqStart = $root ? $root['start'] : $traceStart;
    $reqEnd = $root ? $root['end'] : $traceEnd;
    $duration = max(1, $reqEnd - $reqStart);

    $isQuery = fn (array $s) => $isDb($s) && preg_match('/(execute|query|exec)$/i', $s['name']);
    $statementOf = function (array $s) use ($byId): ?string {
        $text = $s['attrs']['db.query.text'] ?? $s['attrs']['db.statement'] ?? null;
        if ($text !== null && $text !== '') {
            return (string) $text;
        }
        // PDOStatement::execute links to the PDO::prepare span that holds the SQL.
        foreach ($s['links'] as $linked) {
            $l = $byId[$linked] ?? null;
            $t = $l ? ($l['attrs']['db.query.text'] ?? $l['attrs']['db.statement'] ?? null) : null;
            if ($t) {
                return (string) $t;
            }
        }

        return null;
    };

    $dbIntervals = [];
    $httpIntervals = [];
    $queries = [];
    $withoutSql = 0;
    $groups = [];
    $http = [];
    $errors = [];
    $phpSpans = [];

    foreach ($spans as $s) {
        $dur = $s['end'] - $s['start'];
        $isHttp = false;
        if ($isDb($s)) {
            $dbIntervals[] = [$s['start'], $s['end']];
        }
        if ($isQuery($s)) {
            $raw = $statementOf($s);
            if ($raw === null) {
                $withoutSql++;
                $raw = '(statement not recorded)';
            }
            $norm = normalizeSql($raw);
            $queries[] = ['sql' => $raw, 'norm' => $norm, 'ns' => $dur, 'start' => $s['start'], 'end' => $s['end'], 'span' => $s['id']];
            $g = &$groups[$norm];
            $g ??= ['statement' => $norm, 'count' => 0, 'ns' => 0, 'max' => 0, 'first' => PHP_INT_MAX, 'last' => 0, 'raw' => [], 'spans' => [], 'times' => [], 'schema' => isSchemaQuery($norm)];
            $g['count']++;
            $g['ns'] += $dur;
            $g['max'] = max($g['max'], $dur);
            $g['first'] = min($g['first'], $s['start']);
            $g['last'] = max($g['last'], $s['end']);
            $g['raw'][$raw] = true;
            $g['times'][] = [$s['start'], $s['end']];
            if (count($g['spans']) < 3) {
                $g['spans'][] = $s['id'];
            }
            unset($g);
        } elseif (!$isDb($s) && $s !== $root && $s['kind'] === 3
            && (isset($s['attrs']['url.full']) || isset($s['attrs']['http.request.method']))) {
            $isHttp = true;
            $httpIntervals[] = [$s['start'], $s['end']];
            $url = (string) ($s['attrs']['url.full'] ?? $s['attrs']['http.url'] ?? $s['name']);
            $key = ($s['attrs']['http.request.method'] ?? '') . ' ' . preg_replace('/\?.*$/', '', $url);
            $h = &$http[$key];
            $h ??= ['request' => trim($key), 'count' => 0, 'ns' => 0, 'max' => 0, 'statuses' => [], 'dev_only' => isLocalUrl($url)];
            $h['count']++;
            $h['ns'] += $dur;
            $h['max'] = max($h['max'], $dur);
            $st = $s['attrs']['http.response.status_code'] ?? null;
            if ($st !== null) {
                $h['statuses'][(string) $st] = true;
            }
            unset($h);
        } elseif (!$isDb($s) && $s !== $root && !isTemplateSpan($s)) {
            // Any other span is PHP code: sampled stack spans (inferred spans) or manual ones.
            $self = max(0, $dur - unionNs($children[$s['id']] ?? []));
            $p = &$phpSpans[$s['name']];
            $p ??= ['span' => $s['name'], 'count' => 0, 'self' => 0, 'total' => 0];
            $p['count']++;
            $p['self'] += $self;
            $p['total'] += $dur;
            unset($p);
        }
        if ($s['error']) {
            $exception = null;
            foreach ($s['events'] as $e) {
                if (($e['name'] ?? '') === 'exception') {
                    $ea = [];
                    foreach ($e['attributes'] ?? [] as $a) {
                        $ea[$a['key']] = attrValue($a['value']);
                    }
                    $exception = trim(($ea['exception.type'] ?? '') . ': ' . ($ea['exception.message'] ?? ''), ': ');
                }
            }
            // Without the query string: it is long and can hold tokens and signatures.
            $url = $s !== $root && isset($s['attrs']['url.full']) ? preg_replace('/\?.*$/', '', (string) $s['attrs']['url.full']) : null;
            $errors[] = [
                'span' => $s['name'],
                'url' => $url,
                'span_id' => $s['id'],
                'message' => $exception ?: $s['statusMessage'] ?: 'error status',
                // A failed call to this machine is a dev server that is not running (the Vite ping).
                'dev_only' => $isHttp && isLocalUrl($url),
            ];
        }
    }

    $dbNs = unionNs($dbIntervals);
    $httpNs = unionNs($httpIntervals);
    $otherNs = max(0, $duration - unionNs(array_merge($dbIntervals, $httpIntervals)));

    // N+1 candidates: one statement run many times, one after another.
    $candidates = [];
    $loopIntervals = [];
    foreach ($groups as $g) {
        if ($g['count'] < $minRepeat) {
            continue;
        }
        $window = max(1, $g['last'] - $g['first']);
        $serial = $g['ns'] <= $window * 1.05; // calls did not overlap
        if (!$serial) {
            continue;
        }
        $bursts = bursts($g['times']);
        $loopNs = unionNs($bursts);
        if (!$g['schema']) {
            array_push($loopIntervals, ...$bursts);
        }
        // One distinct SQL text without placeholders means the very same query ran
        // every time. With placeholders the values may differ, but are not recorded.
        $exactDuplicate = count($g['raw']) === 1 && !preg_match('/:\w|\?/', (string) array_key_first($g['raw']));
        $candidates[] = [
            'id' => substr(md5($g['statement']), 0, 8),
            'statement' => $g['statement'],
            'tables' => tablesOf($g['statement']),
            'count' => $g['count'],
            'query_ms' => ms($g['ns']),
            'loop_ms' => ms($loopNs),
            'loop_pct_of_request' => pct($loopNs, $duration),
            'window_ms' => ms($window),
            'starts_at_ms' => ms($g['first'] - $reqStart),
            'identical_sql' => $exactDuplicate,
            'schema' => $g['schema'],
            'example_span_ids' => $g['spans'],
            'same_loop_as' => [],
            '_first' => $g['first'],
            '_last' => $g['last'],
        ];
    }
    usort($candidates, fn ($a, $b) => [$a['schema'], $b['loop_ms'], $b['count']] <=> [$b['schema'], $a['loop_ms'], $a['count']]);
    $loopNs = unionNs($loopIntervals);

    // Statements that repeat about as often, over the same stretch of the request,
    // run in one loop: report them together, they share one fix.
    foreach ($candidates as $i => &$a) {
        foreach ($candidates as $j => $b) {
            if ($i === $j) {
                continue;
            }
            $overlap = min($a['_last'], $b['_last']) - max($a['_first'], $b['_first']);
            $shorter = max(1, min($a['_last'] - $a['_first'], $b['_last'] - $b['_first']));
            if ($a['schema'] === $b['schema'] && abs($a['count'] - $b['count']) <= max(2, (int) (0.02 * $a['count'])) && $overlap / $shorter > 0.8) {
                $a['same_loop_as'][] = $j + 1;
            }
        }
    }
    unset($a);
    foreach ($candidates as &$c) {
        unset($c['_first'], $c['_last']);
    }
    unset($c);

    // Where the PHP time sits: the longest stretches of the request without a
    // query or HTTP call, with the statements around them as a pointer.
    usort($queries, fn ($a, $b) => $a['start'] <=> $b['start']);
    $busy = array_merge($dbIntervals, $httpIntervals);
    usort($busy, fn ($a, $b) => $a[0] <=> $b[0]);
    $quiet = [];
    $cursor = $reqStart;
    foreach ($busy as [$bs, $be]) {
        if ($bs > $cursor) {
            $quiet[] = [$cursor, min($bs, $reqEnd)];
        }
        $cursor = max($cursor, $be);
    }
    if ($reqEnd > $cursor) {
        $quiet[] = [$cursor, $reqEnd];
    }
    $minQuiet = max(0.02 * $duration, 5_000_000);
    $quiet = array_values(array_filter($quiet, fn ($q) => $q[1] - $q[0] >= $minQuiet));
    $quietNs = array_sum(array_map(fn ($q) => $q[1] - $q[0], $quiet));
    usort($quiet, fn ($a, $b) => ($b[1] - $b[0]) <=> ($a[1] - $a[0]));
    $stmt = fn (string $sql) => $full ? $sql : clip(compactSql($sql), false, 300);
    $stretches = [];
    foreach (array_slice($quiet, 0, 5) as [$qs, $qe]) {
        $after = $before = null;
        foreach ($queries as $q) {
            if ($q['end'] <= $qs) {
                $after = $q['norm'];
            } elseif ($q['start'] >= $qe) {
                $before = $q['norm'];
                break;
            }
        }
        $stretches[] = [
            'ms' => ms($qe - $qs),
            'at_ms' => ms($qs - $reqStart),
            'after_statement' => $after === null ? null : $stmt($after),
            'before_statement' => $before === null ? null : $stmt($before),
        ];
    }
    $phpList = array_values($phpSpans);
    usort($phpList, fn ($a, $b) => $b['self'] <=> $a['self']);
    $twig = twigTemplates($spans);
    $template = fn (string $name) => preg_match('/__TwigTemplate_\w+/', $name, $m) ? ($twig[$m[0]] ?? null) : null;

    $groupList = array_values($groups);
    $byCount = $groupList;
    usort($byCount, fn ($a, $b) => [$b['count'], $b['ns']] <=> [$a['count'], $a['ns']]);
    $byTime = $groupList;
    usort($byTime, fn ($a, $b) => $b['ns'] <=> $a['ns']);
    $slowest = $queries;
    usort($slowest, fn ($a, $b) => $b['ns'] <=> $a['ns']);
    $httpList = array_values($http);
    usort($httpList, fn ($a, $b) => $b['ns'] <=> $a['ns']);
    usort($errors, fn ($a, $b) => $a['dev_only'] <=> $b['dev_only']);

    $fmtGroup = fn (array $g) => [
        'id' => substr(md5($g['statement']), 0, 8),
        'statement' => $stmt($g['statement']),
        'tables' => tablesOf($g['statement']),
        'count' => $g['count'],
        'total_ms' => ms($g['ns']),
        'avg_ms' => round($g['ns'] / $g['count'] / 1e6, 2),
        'max_ms' => ms($g['max']),
        'schema' => $g['schema'],
    ];

    foreach ($candidates as &$c) {
        $where = filterClause(compactSql($c['statement']));
        $c['where'] = $where === null || $full ? $where : clip($where, false, 400);
        $c['statement'] = $stmt($c['statement']);
    }
    unset($c);

    $schemaGroups = array_filter($groupList, fn ($g) => $g['schema']);
    $devErrors = count(array_filter($errors, fn ($e) => $e['dev_only']));
    $statementCounts = [];
    foreach ($groupList as $g) {
        $statementCounts[substr(md5($g['statement']), 0, 8)] = $g['count'];
    }

    [$templates, $files] = insights($root ?? [], $queryTimes, $top);

    return [
        'trace_id' => $traceId,
        'jaeger_url' => $ui ? "{$ui}/trace/{$traceId}" : null,
        'service' => $root['service'] ?? $service,
        'request' => [
            'name' => $root['name'] ?? null,
            'url' => $root['attrs']['url.full'] ?? null,
            'status' => isset($root['attrs']['http.response.status_code']) ? (int) $root['attrs']['http.response.status_code'] : null,
            'started_at' => gmdate('Y-m-d\TH:i:s\Z', intdiv($traceStart, 1_000_000_000)),
        ],
        'summary' => [
            'duration_ms' => ms($duration),
            'without_http_ms' => ms($duration - $httpNs),
            'spans' => count($spans),
            'queries' => count($queries),
            'distinct_statements' => count($groups),
            // Older versions of the add-on lost the SQL of some, see web-build/Dockerfile.otel-apm.
            'queries_without_sql' => $withoutSql,
            'schema_queries' => array_sum(array_column($schemaGroups, 'count')),
            'schema_ms' => ms(array_sum(array_column($schemaGroups, 'ns'))),
            'db_ms' => ms($dbNs),
            'db_pct' => pct($dbNs, $duration),
            'http_calls' => array_sum(array_column($httpList, 'count')),
            'http_ms' => ms($httpNs),
            'other_ms' => ms($otherNs),
            'other_pct' => pct($otherNs, $duration),
            'n_plus_one_ms' => ms($loopNs),
            'n_plus_one_pct' => pct($loopNs, $duration),
            'errors' => count($errors) - $devErrors,
            'dev_only_errors' => $devErrors,
            // null: not measured.
            'templates' => $templates['renders'] ?? null,
            'template_ms' => $templates['self_ms'] ?? null,
            'file_lookups' => $files['count'] ?? null,
            'file_ms' => $files['ms'] ?? null,
        ],
        'n_plus_one_candidates' => $candidates,
        'php_time' => [
            'quiet_ms' => ms($quietNs),
            'between_queries_ms' => ms(max(0, $otherNs - $quietNs)),
            'quiet_stretches' => $stretches,
            'spans' => array_map(fn ($p) => [
                'span' => $p['span'],
                'template' => $template($p['span']),
                'count' => $p['count'],
                'self_ms' => ms($p['self']),
                'total_ms' => ms($p['total']),
            ], array_slice($phpList, 0, $top)),
        ],
        'templates' => $templates,
        'files' => $files,
        'most_repeated' => array_map($fmtGroup, array_slice($byCount, 0, $top)),
        'most_time' => array_map($fmtGroup, array_slice($byTime, 0, $top)),
        'slowest_queries' => array_map(fn ($q) => [
            'ms' => ms($q['ns']),
            'statement' => $stmt($q['sql']),
            'span_id' => $q['span'],
        ], array_slice($slowest, 0, min($top, 5))),
        'http_calls' => array_map(fn ($h) => [
            'request' => $h['request'],
            'count' => $h['count'],
            'total_ms' => ms($h['ns']),
            'max_ms' => ms($h['max']),
            'statuses' => array_keys($h['statuses']),
            'dev_only' => $h['dev_only'],
        ], array_slice($httpList, 0, $top)),
        'errors' => array_slice($errors, 0, $top),
        'statement_counts' => $statementCounts,
    ];
}

/**
 * Several runs of one page: the report of the median run, plus the spread.
 * A first run that is clearly slower or runs more queries than the rest filled
 * caches (cold); it is left out of the median.
 */
function medianReport(array $reports): array
{
    $runs = [];
    foreach ($reports as $i => $r) {
        $runs[] = [
            'run' => $i + 1,
            'trace_id' => $r['trace_id'],
            'duration_ms' => $r['summary']['duration_ms'],
            'without_http_ms' => $r['summary']['without_http_ms'],
            'db_ms' => $r['summary']['db_ms'],
            'queries' => $r['summary']['queries'],
            'cold' => false,
        ];
    }
    $rest = array_slice($runs, 1);
    $restDur = array_column($rest, 'duration_ms');
    $restQ = array_column($rest, 'queries');
    $first = $runs[0];
    $cold = ($first['duration_ms'] > max($restDur) && $first['duration_ms'] >= 1.25 * median($restDur))
        || ($first['queries'] > max($restQ) && $first['queries'] >= 1.1 * median($restQ));
    $runs[0]['cold'] = $cold;
    $warm = $cold ? $rest : $runs;
    usort($warm, fn ($a, $b) => $a['duration_ms'] <=> $b['duration_ms']);
    $pick = $warm[intdiv(count($warm) - 1, 2)];
    $stat = fn (string $k) => ['median' => median(array_column($warm, $k)), 'min' => min(array_column($warm, $k)), 'max' => max(array_column($warm, $k))];

    $report = $reports[$pick['run'] - 1];
    $extra = ['runs' => [
        'count' => count($runs),
        'reported_run' => $pick['run'],
        'first_run_cold' => $cold,
        'duration_ms' => $stat('duration_ms'),
        'without_http_ms' => $stat('without_http_ms'),
        'db_ms' => $stat('db_ms'),
        'queries' => $stat('queries'),
        'list' => $runs,
    ]];

    // Right after the request block, before the summary.
    $at = array_search('summary', array_keys($report), true);

    return array_slice($report, 0, $at, true) + $extra + array_slice($report, $at, null, true);
}

function printReport(array $report, array $cfg): void
{
    ['full' => $full, 'top' => $top, 'minRepeat' => $minRepeat] = $cfg;
    $r = $report['request'];
    $sum = $report['summary'];
    $candidates = $report['n_plus_one_candidates'];
    $php = $report['php_time'];
    $sql = fn (string $s, int $len = 220) => clip($full ? $s : compactSql($s), $full, $len);
    $out = [];
    $out[] = sprintf('%s  %s  %s', $r['name'] ?? '(no root span)', $r['status'] !== null ? "→ {$r['status']}" : '', $r['url'] ?? '');
    $out[] = "trace {$report['trace_id']}" . ($report['jaeger_url'] ? "  {$report['jaeger_url']}" : '');
    $out[] = "covers {$report['covers']}";
    $out[] = '';
    if (isset($report['runs'])) {
        $runs = $report['runs'];
        $d = $runs['duration_ms'];
        $q = $runs['queries'];
        $line = sprintf(
            'Runs    %d: median %s ms (min %s, max %s), %s',
            $runs['count'], $d['median'], $d['min'], $d['max'],
            $q['min'] === $q['max'] ? "{$q['median']} queries each" : "{$q['min']} to {$q['max']} queries"
        );
        if ($runs['first_run_cold']) {
            $c = $runs['list'][0];
            $line .= sprintf('. Run 1 was cold (%s ms, %d queries) and is left out', $c['duration_ms'], $c['queries']);
        }
        $out[] = $line;
        $out[] = "        Below: run {$runs['reported_run']}, the median one. For this same run as JSON, add --json to the command,";
        $out[] = "        or run: ddev apm analyze {$report['trace_id']} --json";
    }
    $out[] = sprintf(
        'Time    %s ms total: database %s ms (%d%%), outgoing HTTP %s ms, PHP/other %s ms (%d%%)',
        $sum['duration_ms'], $sum['db_ms'], $sum['db_pct'], $sum['http_ms'], $sum['other_ms'], $sum['other_pct']
    );
    $out[] = sprintf(
        'Work    %d queries (%d distinct statements%s), %d HTTP calls, %d spans, %d errors%s',
        $sum['queries'], $sum['distinct_statements'],
        $sum['schema_queries'] ? ", {$sum['schema_queries']} of them schema lookups [dev]" : '',
        $sum['http_calls'], $sum['spans'], $sum['errors'],
        $sum['dev_only_errors'] ? " (+{$sum['dev_only_errors']} dev-only)" : ''
    );
    if ($sum['queries_without_sql']) {
        $out[] = sprintf('        The SQL of %d queries is missing in this trace, so statements can have run more often than shown', $sum['queries_without_sql']);
        $out[] = "        below. Older versions of this add-on lost it: update the add-on, run 'ddev restart' and load the page again.";
    }

    $out[] = '';
    if ($candidates) {
        $out[] = "N+1 candidates (same statement ≥{$minRepeat}× in a row)";
        foreach ($candidates as $i => $c) {
            $out[] = sprintf(
                '  %d. %d× in %s ms (%d%% of the request), %s ms of that in the queries themselves%s%s%s',
                $i + 1, $c['count'], $c['loop_ms'], $c['loop_pct_of_request'], $c['query_ms'],
                $c['schema'] ? '. [dev] schema lookup, cached outside dev mode' : '',
                $c['identical_sql'] ? '. Identical SQL every time: cache or hoist it' : '',
                $c['same_loop_as'] ? '. Same loop as #' . implode(', #', $c['same_loop_as']) : ''
            );
            $out[] = '     ' . $sql($c['statement']);
            if (!$full && mb_strlen($c['statement']) > 220 && $c['where'] !== null) {
                $out[] = '     where: ' . clip($c['where'], false, 200);
            }
            if ($c['tables'] && !$c['schema']) {
                $out[] = '     tables: ' . implode(', ', $c['tables']) . '. Find the loop that does this per item; eager-load or batch it.';
            }
        }
        $out[] = sprintf(
            '  All loops together: %s ms (%d%% of the request). Loops overlap, so the lines above do not add up.',
            $sum['n_plus_one_ms'], $sum['n_plus_one_pct']
        );
        $out[] = '  A fix wins back at most the loop time and at least the query time: PHP work in the loop that is not about the query stays.';
    } else {
        $out[] = "N+1 candidates: none (no statement repeated ≥{$minRepeat}× in a row)";
    }

    if ($sum['other_pct'] >= 30) {
        $out[] = '';
        $out[] = sprintf(
            'PHP/other time: %s ms in stretches without any query, %s ms in short gaps between queries',
            $php['quiet_ms'], $php['between_queries_ms']
        );
        foreach ($php['quiet_stretches'] as $q) {
            $where = match (true) {
                $q['after_statement'] === null => 'before the first query (bootstrap)',
                $q['before_statement'] === null => 'after the last query',
                default => 'after: ' . $sql($q['after_statement'], 110),
            };
            $out[] = sprintf('  %8.1f ms  at +%s ms, %s', $q['ms'], $q['at_ms'], $where);
        }
        if ($php['spans']) {
            $out[] = '  PHP spans by self time (sampled, so only as exact as the sampling interval):';
            foreach ($php['spans'] as $p) {
                $out[] = sprintf(
                    '  %8.1f ms  %5d×  %s%s', $p['self_ms'], $p['count'], clip($p['span'], $full, 140),
                    $p['total_ms'] > $p['self_ms'] ? " ({$p['total_ms']} ms with what it calls)" : ''
                ) . (($p['template'] ?? null) ? "  template: {$p['template']}" : '');
            }
        } else {
            $out[] = '  The trace has no spans for PHP code, so this is where the time sits, not which code uses it.';
            $out[] = "  For that, profile the page (ddev xhprof on), or turn on sampled stack spans:";
            $out[] = '  ddev dotenv set .ddev/.env.web.otel-apm --otel-php-inferred-spans-enabled=true --otel-php-inferred-spans-sampling-interval=10ms && ddev restart';
        }
    }

    $templates = $report['templates'];
    $files = $report['files'];
    $out[] = '';
    if ($templates['measured']) {
        $out[] = sprintf('Templates: %d renders of %d templates, %s ms. Exact time of each, without the templates it renders', $templates['renders'], $templates['distinct'], $templates['self_ms']);
        foreach ($templates['list'] as $t) {
            $out[] = sprintf(
                '  %8.1f ms  %5d×  %s%s%s', $t['self_ms'], $t['count'], $t['template'],
                $t['kind'] === 'render' ? '' : " [{$t['kind']}]",
                $t['query_ms'] > 0 ? " ({$t['query_ms']} ms of that in queries)" : ''
            );
        }
        if ($templates['unmeasured'] > 0) {
            $out[] = "  {$templates['unmeasured']} more, rendered in a PHP Fiber or with stream(), are not measured. If a template above started one, their time is part of its time";
        }
    }
    if ($files['measured']) {
        $out[] = sprintf(
            'File lookups: %d in %s ms (%d checks, %d directory lists, %d reads) on %d paths. Not include, require or the autoloader',
            $files['count'], $files['ms'], $files['checks'], $files['lists'], $files['reads'], $files['distinct_paths']
        );
        foreach ($files['top_paths'] as $f) {
            $out[] = sprintf(
                '  %8.1f ms  %5d×  %s  %s%s', $f['ms'], $f['count'], $f['path'], implode(', ', array_keys((array) $f['functions'])),
                $f['template'] !== null ? "  mostly from {$f['template']}" : ''
            );
        }
    }
    $missing = array_keys(array_filter(['templates' => !$templates['measured'], 'file lookups' => !$files['measured']]));
    if ($missing) {
        $out[] = ucfirst(implode(' and ', $missing)) . ': not measured. To record them: ddev apm insights on';
    }

    $section = function (string $title, array $rows, callable $line) use (&$out) {
        if (!$rows) {
            return;
        }
        $out[] = '';
        $out[] = $title;
        foreach ($rows as $row) {
            $out[] = $line($row);
        }
    };
    $dev = fn (array $row) => !empty($row['schema']) || !empty($row['dev_only']) ? '[dev] ' : '';

    $section("Most repeated statements", array_slice($report['most_repeated'], 0, $top), fn ($g) => sprintf(
        '  %5d×  %8.1f ms  %s%s', $g['count'], $g['total_ms'], $dev($g), $sql($g['statement'], 160)
    ));
    $section("Most time per statement", array_slice($report['most_time'], 0, $top), fn ($g) => sprintf(
        '  %8.1f ms  %5d×  max %6.1f ms  %s%s', $g['total_ms'], $g['count'], $g['max_ms'], $dev($g), $sql($g['statement'], 140)
    ));
    $section("Slowest single queries (run EXPLAIN on these)", $report['slowest_queries'], fn ($q) => sprintf(
        '  %8.1f ms  %s', $q['ms'], $sql($q['statement'], 160)
    ));
    $section("Outgoing HTTP calls", $report['http_calls'], fn ($h) => sprintf(
        '  %3d×  %8.1f ms  %s%s%s', $h['count'], $h['total_ms'], $dev($h), $h['request'], $h['statuses'] ? ' [' . implode(',', $h['statuses']) . ']' : ''
    ));
    $section("Errors", $report['errors'], fn ($e) => "  {$dev($e)}{$e['span']}" . ($e['url'] ? " {$e['url']}" : '') . ': ' . clip((string) $e['message'], $full, 200));

    $out[] = '';
    $out[] = 'Statements are normalised (values → ?). Bound parameter values are not recorded. --json for machine-readable output, --full for untruncated SQL.';
    if ($sum['schema_queries'] || $sum['dev_only_errors'] || array_filter($report['http_calls'], fn ($h) => $h['dev_only'])) {
        $out[] = '[dev] marks what only a dev setup does: schema lookups (cached outside dev mode) and calls to a dev server on this machine, such as the Vite ping.';
    }

    echo implode("\n", $out), "\n";
}

/** Two --json reports of the same page, before and after a change. */
function compareReports(array $a, array $b, bool $json): void
{
    $rows = [
        'duration_ms' => 'Duration ms', 'without_http_ms' => '  without outgoing HTTP', 'db_ms' => 'Database ms', 'other_ms' => 'PHP/other ms', 'http_ms' => 'Outgoing HTTP ms',
        'n_plus_one_ms' => 'N+1 loops ms', 'queries' => 'Queries', 'distinct_statements' => 'Distinct statements',
        'schema_queries' => 'Schema lookups', 'http_calls' => 'HTTP calls', 'errors' => 'Errors',
        'templates' => 'Template renders', 'template_ms' => 'Templates ms', 'file_lookups' => 'File lookups',
    ];
    // Reports from before this field existed.
    foreach ([&$a, &$b] as &$rep) {
        if (!isset($rep['summary']['without_http_ms']) && isset($rep['summary']['duration_ms'], $rep['summary']['http_ms'])) {
            $rep['summary']['without_http_ms'] = round($rep['summary']['duration_ms'] - $rep['summary']['http_ms'], 1);
        }
    }
    unset($rep);
    $summary = [];
    foreach ($rows as $key => $label) {
        $x = $a['summary'][$key] ?? null;
        $y = $b['summary'][$key] ?? null;
        if ($x === null && $y === null) {
            continue;
        }
        $change = $x !== null && $y !== null ? round($y - $x, 1) : null;
        $summary[$key] = ['before' => $x, 'after' => $y, 'change' => $change, 'change_pct' => $change !== null && $x > 0 ? (int) round(100 * $change / $x) : null];
    }

    // Every statement either report lists, with its exact count in both
    // (statement_counts holds all statements, not only the listed ones).
    $exact = isset($a['statement_counts'], $b['statement_counts']);
    $listed = [];
    foreach ([$a, $b] as $rep) {
        foreach (['n_plus_one_candidates', 'most_repeated', 'most_time'] as $list) {
            foreach ($rep[$list] ?? [] as $g) {
                $listed[$exact ? $g['id'] : $g['statement']] ??= $g['statement'];
            }
        }
    }
    $countIn = function (array $rep, string|int $id, string $statement) use ($exact): ?int {
        if ($exact) {
            return $rep['statement_counts'][$id] ?? 0;
        }
        foreach (['n_plus_one_candidates', 'most_repeated', 'most_time'] as $list) {
            foreach ($rep[$list] ?? [] as $g) {
                if ($g['statement'] === $statement) {
                    return $g['count'];
                }
            }
        }

        return null; // not listed: gone, or below the top N
    };
    $statements = [];
    foreach ($listed as $id => $statement) {
        $x = $countIn($a, $id, $statement);
        $y = $countIn($b, $id, $statement);
        // Without exact counts, a statement missing on one side may just have
        // dropped out of the top lists: only worth a line when it ran often.
        if ($x !== $y && ($x !== null && $y !== null || max($x, $y) >= 5)) {
            $statements[] = ['statement' => $statement, 'before' => $x, 'after' => $y];
        }
    }
    usort($statements, fn ($p, $q) => abs(($q['after'] ?? 0) - ($q['before'] ?? 0)) <=> abs(($p['after'] ?? 0) - ($p['before'] ?? 0)));

    $notes = [];
    if (($a['request']['url'] ?? null) !== ($b['request']['url'] ?? null)) {
        $notes[] = 'The two reports are for different URLs.';
    }
    if (isset($a['summary']['template_ms']) !== isset($b['summary']['template_ms']) || isset($a['summary']['file_lookups']) !== isset($b['summary']['file_lookups'])) {
        $notes[] = "Templates and file lookups were measured on one side only ('-' is not measured, not 0). Measuring them takes time, so the durations do not compare well.";
    }
    $ra = $a['runs'] ?? null;
    $rb = $b['runs'] ?? null;
    if ($ra && $rb) {
        // Outgoing HTTP is someone else's speed: with a real share of it, judge the time without it.
        $external = max($a['summary']['http_ms'] ?? 0, $b['summary']['http_ms'] ?? 0) >= 0.05 * max($a['summary']['duration_ms'], $b['summary']['duration_ms']);
        $key = $external && isset($ra['without_http_ms'], $rb['without_http_ms']) ? 'without_http_ms' : 'duration_ms';
        $overlap = $rb[$key]['min'] <= $ra[$key]['max'] && $ra[$key]['min'] <= $rb[$key]['max'];
        $notes[] = sprintf(
            '%s over the runs: before %s to %s ms, after %s to %s ms. %s',
            $key === 'duration_ms' ? 'Duration' : 'Duration without outgoing HTTP',
            $ra[$key]['min'], $ra[$key]['max'], $rb[$key]['min'], $rb[$key]['max'],
            $overlap ? 'The ranges overlap, so the time difference may be noise.' : 'The ranges do not overlap, so the time difference is real.'
        );
        if ($key === 'without_http_ms') {
            $notes[] = 'Outgoing HTTP calls take a different time on every run; compare the line without them.';
        }
    } else {
        $notes[] = 'At least one side is a single run. Times differ from run to run, and a first run after a change is often cold; query counts are the firmer signal. For medians: ddev apm analyze /path --repeat=5 --json';
    }
    $nA = count($a['n_plus_one_candidates'] ?? []);
    $nB = count($b['n_plus_one_candidates'] ?? []);

    $side = fn (array $rep) => [
        'trace_id' => $rep['trace_id'] ?? null,
        'url' => $rep['request']['url'] ?? null,
        'runs' => $rep['runs']['count'] ?? 1,
    ];
    $result = [
        'before' => $side($a),
        'after' => $side($b),
        'summary' => $summary,
        'n_plus_one_candidates' => ['before' => $nA, 'after' => $nB],
        'statements' => $statements,
        'statement_counts_exact' => $exact,
        'notes' => $notes,
    ];
    if ($json) {
        echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), "\n";

        return;
    }

    $out = [];
    foreach (['before' => $a, 'after' => $b] as $name => $rep) {
        $out[] = sprintf(
            '%-7s %s  trace %s%s', ucfirst($name), $rep['request']['url'] ?? $rep['request']['name'] ?? '', $rep['trace_id'] ?? '?',
            isset($rep['runs']) ? "  (median of {$rep['runs']['count']} runs" . ($rep['runs']['first_run_cold'] ? ', cold first run left out)' : ')') : '  (single run)'
        );
    }
    $out[] = '';
    $out[] = sprintf('%-24s %10s %10s   %s', '', 'before', 'after', 'change');
    foreach ($summary as $key => $row) {
        $out[] = sprintf(
            '%-24s %10s %10s   %s%s', $rows[$key], $row['before'] ?? '-', $row['after'] ?? '-',
            $row['change'] === null ? '' : ($row['change'] == 0 ? '=' : signed($row['change'])),
            $row['change'] && $row['change_pct'] !== null ? ' (' . signed($row['change_pct']) . '%)' : ''
        );
    }
    $out[] = sprintf('%-24s %10d %10d   %s', 'N+1 candidates', $nA, $nB, $nA === $nB ? '=' : signed($nB - $nA));
    $out[] = '';
    if ($statements) {
        $out[] = 'Statements that run a different number of times' . ($exact ? '' : ' (only those in the reports\' top lists)');
        foreach (array_slice($statements, 0, 15) as $s) {
            $label = match (true) {
                $s['after'] === 0 => sprintf('%d× → gone', $s['before']),
                $s['before'] === 0 => sprintf('new → %d×', $s['after']),
                $s['after'] === null => sprintf('%d× → not listed', $s['before']),
                $s['before'] === null => sprintf('not listed → %d×', $s['after']),
                default => sprintf('%d× → %d×', $s['before'], $s['after']),
            };
            $out[] = '  ' . $label . str_repeat(' ', max(1, 18 - mb_strlen($label))) . clip(compactSql($s['statement']), false, 150);
        }
        if (count($statements) > 15) {
            $out[] = '  … and ' . (count($statements) - 15) . ' more (--json lists all)';
        }
    } else {
        $out[] = 'No listed statement runs a different number of times.';
    }
    $out[] = '';
    foreach ($notes as $n) {
        $out[] = $n;
    }
    echo implode("\n", $out), "\n";
}

// ---------------------------------------------------------------------------

if (isset($opts['compare'])) {
    $docs = preg_split('/^\x1e$/m', (string) stream_get_contents(STDIN));
    if (count($docs) !== 2) {
        fail('--compare needs two JSON reports on stdin, separated by a line holding only \x1e');
    }
    $pair = [];
    foreach ($docs as $i => $doc) {
        $rep = json_decode($doc, true);
        if (!is_array($rep) || !isset($rep['summary'], $rep['request'])) {
            fail(($i ? 'second' : 'first') . " report is not the output of 'ddev apm analyze --json'");
        }
        $pair[] = $rep;
    }
    compareReports($pair[0], $pair[1], $json);
    exit(0);
}

$traceIds = array_map('strtolower', array_map('strval', (array) ($opts['trace'] ?? [])));
if (!$traceIds) {
    if (!isset($opts['latest'])) {
        fail('pass --trace=<id> or --latest');
    }
    $traceIds = [findLatestTraceId($service)];
    $wait = 0;
    $latest = true;
}
foreach ($traceIds as $id) {
    if (!preg_match('/^[0-9a-f]{32}$/', $id)) {
        fail("not a trace id: {$id}");
    }
}

$cfg = ['full' => $full, 'top' => $top, 'minRepeat' => $minRepeat, 'ui' => $ui, 'service' => $service];
$reports = array_map(fn ($id) => buildReport($id, $wait, $cfg), $traceIds);
$report = count($reports) > 1 ? medianReport($reports) : $reports[0];
// Which trace this is, so two reports of one page are not taken for the same run.
$covers = match (true) {
    isset($report['runs']) => sprintf(
        'run %d of %d, the median one%s', $report['runs']['reported_run'], $report['runs']['count'],
        $report['runs']['first_run_cold'] ? ' (cold run 1 left out)' : ''
    ),
    isset($latest) => 'the most recent trace in Jaeger',
    default => 'a single run',
};
$report = ['trace_id' => $report['trace_id'], 'covers' => $covers] + $report;

if ($json) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
    exit(0);
}
printReport($report, $cfg);
