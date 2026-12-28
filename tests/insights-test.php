<?php
// Tests otel-apm/insights.php, and what is recorded of queries, on one PHP version: insights-test.php <php version>
// Every scenario is a separate PHP process with the real extension.

declare(strict_types=1);

require __DIR__ . '/helpers.php';

$version = $argv[1];

/**
 * @param array<string, string> $server more environment variables, which PHP on the command line also puts in $_SERVER
 * @return array{spans: list<array>, root: array, waited: array<string, float>, stderr: string}
 */
function page(string $scenario, string $library = '-', bool $yield = false, bool $insights = true, array $server = []): array
{
    global $version;
    $distro = '/opt/opentelemetry/php/distro';
    $cache = "/tmp/opcache-{$version}";
    @mkdir($cache);
    $command = [
        "php{$version}", '-d', "extension={$distro}/opentelemetry_php_distro_loader.so",
        '-d', "opentelemetry_distro.bootstrap_php_part_file={$distro}/php/bootstrap_php_part.php",
        '-d', 'opentelemetry_distro.user_bootstrap_php_file=' . ($insights ? '/addon/otel-apm/insights.php' : ''),
        // A cache on disk, so that a second run has no compiling in its times. And the JIT, which must not skip hooks.
        '-d', 'opcache.enable_cli=1', '-d', "opcache.file_cache={$cache}", '-d', 'opcache.jit=tracing', '-d', 'opcache.jit_buffer_size=32M',
        '-d', 'error_reporting=8191', '-d', 'display_errors=stderr', '-d', 'zend.assertions=1',
        __DIR__ . '/page.php', $scenario, $library, $yield ? '1' : '0',
    ];
    $env = ['OTEL_PHP_ENABLED' => 'true', 'OTEL_TRACES_EXPORTER' => 'console', 'OTEL_PHP_TRANSACTION_SPAN_ENABLED_CLI' => 'true', 'OTEL_PHP_LOG_LEVEL_STDERR' => 'error', 'PATH' => getenv('PATH')] + $server;
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', '/tmp/stderr', 'w']], $pipes, null, $env);
    $out = (string) stream_get_contents($pipes[1]);
    proc_close($process);
    $stderr = (string) file_get_contents('/tmp/stderr');

    // The exporter prints one JSON array per batch.
    $spans = [];
    foreach (preg_split('/^(?=\[$)/m', $out) as $batch) {
        array_push($spans, ...(json_decode($batch, true) ?: []));
    }
    $root = [];
    foreach ($spans as $span) {
        if (isset($span['attributes']['insights.parts'])) {
            $root = $span['attributes'];
        }
    }
    preg_match('/^WAITED (.*)$/m', $stderr, $m);
    preg_match_all('/^RESULT (.+) (\S+|\{.*\})$/m', $stderr, $r);
    $results = array_map(fn ($json) => json_decode($json, true), array_combine($r[1], $r[2]));

    return ['spans' => $spans, 'root' => $root, 'waited' => json_decode($m[1] ?? '[]', true) ?: [], 'results' => $results, 'stderr' => trim(preg_replace('/^(WAITED|RESULT) .*$/m', '', $stderr))];
}

function summary(array $page): array
{
    $counts = [];
    foreach (json_decode($page['root']['template.summary'] ?? '[]', true) as $row) {
        $counts["{$row['name']} {$row['kind']}"] = $row['count'];
    }
    ksort($counts);

    return $counts;
}

/**
 * Self times against the time really waited. Other processes only ever add time, so the best run counts per
 * template. Time given to the wrong template is there in every run.
 */
function checkTimes(string $what, callable $run): array
{
    $best = [];
    for ($i = 0; $i < 12; $i++) {
        $page = $run();
        $self = [];
        foreach (json_decode($page['root']['template.summary'] ?? '[]', true) as $row) {
            $self[$row['name']] = ($self[$row['name']] ?? 0) + $row['self_ms'];
        }
        foreach ($page['waited'] as $name => $ms) {
            $off = ($self[$name] ?? 0) - $ms;
            if (!isset($best[$name]) || abs($off) < abs($best[$name])) {
                $best[$name] = round($off, 2);
            }
        }
        // The shortest wait is 7 ms: time given to the wrong template is more than this.
        if ($i > 0 && $best && max(array_map('abs', $best)) < 5) {
            break;
        }
    }
    check("{$what}: self times equal the waits", $best !== [] && max(array_map('abs', $best)) < 5, $best);

    return $page;
}

// --- Twig: every way to nest templates, in every Twig version that renders differently
$expected = [
    'a.twig render' => 2, 'b.twig render' => 8, 'blocks.twig block' => 1, 'card.twig render' => 1, 'layout.twig render' => 1,
    'macros.twig macro' => 3, 'page.twig embed' => 1, 'page.twig macro' => 1, 'page.twig render' => 1,
    'throw-inner.twig render' => 1, 'throw-outer.twig render' => 1, 'tree.twig render' => 3,
];
foreach (['3.0.0', '3.8.0', '3.9.3', '3.14.2', '3.21.1', '3.32.1'] as $twig) {
    if ($twig === '3.8.0' && $version >= '8.4') {
        continue; // this Twig generates code that PHP 8.4 can't parse
    }
    foreach (version_compare($twig, '3.9.0', '>=') ? [false, true] : [false] as $yield) {
        $what = "Twig {$twig}" . ($yield ? ' use_yield' : '');
        $page = checkTimes($what, fn () => page('page', "twig-{$twig}", $yield));
        same("{$what}: renders", $expected, summary($page));
        same("{$what}: all spans kept", 0, $page['root']['template.spans_dropped'] ?? null);
    }
}

// --- the nesting of spans: a template is a child of the one that renders it, also when that one is waiting in a generator
$page = page('page', 'twig-3.32.1');
$byId = [];
foreach ($page['spans'] as $span) {
    $byId[$span['context']['span_id']] = $span;
}
$pairs = [];
foreach ($page['spans'] as $span) {
    if (isset($span['attributes']['template.name'])) {
        $pairs[] = ($byId[$span['parent_span_id']]['attributes']['template.name'] ?? 'root') . ' > ' . $span['attributes']['template.name'];
    }
}
foreach (['root > page.twig', 'page.twig > layout.twig', 'page.twig > a.twig', 'a.twig > b.twig', 'page.twig > card.twig', 'tree.twig > tree.twig', 'page.twig > macros.twig', 'throw-outer.twig > throw-inner.twig'] as $pair) {
    check("nesting {$pair}", in_array($pair, $pairs, true), $pairs);
}
check('the time in the hooks is reported', ($page['root']['insights.overhead_ms'] ?? 0) > 0.1, $page['root']['insights.overhead_ms'] ?? null);
same('no PHP warnings in the page', '', $page['stderr']);

// --- a page that stops halfway a template
$page = page('exit', 'twig-3.32.1');
same('exit in a template: renders', ['b.twig render' => 1, 'exit.twig render' => 1], summary($page));
same('exit in a template: no PHP warnings', '', $page['stderr']);

// --- frequent templates share a span, and the totals stay exact
$page = page('many', 'twig-3.32.1');
same('many: renders', ['many.twig render' => 1, 'tiny.twig render' => 100], summary($page));
same('many: template.count', 101, $page['root']['template.count'] ?? null);
$tiny = array_values(array_filter($page['spans'], fn ($s) => ($s['attributes']['template.name'] ?? '') === 'tiny.twig'));
same('many: spans, 25 and a shared one', 26, count($tiny));
same('many: calls on those spans', 100, array_sum(array_map(fn ($s) => $s['attributes']['template.calls'] ?? 1, $tiny)));

// --- totals don't depend on the rows that fit in the summary
$page = page('distinct', 'twig-3.32.1');
$rows = json_decode($page['root']['template.summary'] ?? '[]', true);
$spans = array_sum(array_map(fn ($s) => $s['attributes']['template.self_ms'] ?? 0, $page['spans']));
same('distinct: rows in the summary, of all templates', [100, 150], [count($rows), $page['root']['template.summary_total'] ?? null]);
check('distinct: the total time is that of all templates', abs(($page['root']['template.total_ms'] ?? 0) - $spans) < 0.5, [$page['root']['template.total_ms'] ?? null, $spans]);

// --- in a Fiber: silent, and not recorded
$page = page('fiber', 'twig-3.32.1');
same('fiber: errors that the page sees', [0, null], [$page['results']['errors'] ?? '?', $page['results']['last'] ?? null]);
same('fiber: nothing in the output', '', $page['stderr']);
same('fiber: templates outside it', ['a.twig render' => 1, 'b.twig render' => 2, 'fiber-outer.twig render' => 1], summary($page));
// page.twig and everything in it, and b.twig after the pause
same('fiber: templates that are not measured', 20, $page['root']['template.unmeasured'] ?? null);

// --- Twig's stream(): the page can do anything between two pieces, so it is not measured
$page = page('stream', 'twig-3.32.1');
same('stream: only the normal renders', ['b.twig render'], array_keys(summary($page)));
check('stream: templates that are not measured', ($page['root']['template.unmeasured'] ?? 0) >= 4, $page['root']['template.unmeasured'] ?? null);
$after = array_values(array_filter(json_decode($page['root']['file.top_paths'] ?? '[]', true), fn ($r) => $r['path'] === '/tmp/after-the-stream'));
same('stream: a lookup after an unread stream belongs to no template', [1, null], [$after[0]['count'] ?? null, $after[0]['template'] ?? null]);

// --- a worker with an environment per job doesn't grow
foreach (['3.21.1', '3.32.1'] as $twig) {
    $with = page('environments', "twig-{$twig}")['results']['bytes per job'] ?? INF;
    $without = page('environments', "twig-{$twig}", insights: false)['results']['bytes per job'] ?? 0;
    check("environments, Twig {$twig}: less than 500 bytes more per job", $with - $without < 500, [$with, $without]);
}

// --- Blade
$page = checkTimes('Blade', fn () => page('blade', 'blade'));
same('Blade: renders', [
    'a render' => 1, 'b render' => 4, 'components.box render' => 2, 'components.inline-badge render' => 1,
    'layout render' => 1, 'page render' => 1, 'tree render' => 3,
], array_filter(summary($page), fn ($name) => !str_contains($name, 'warmup'), ARRAY_FILTER_USE_KEY));

// --- file lookups: exactly the calls that page.php makes
$page = page('files');
$functions = json_decode($page['root']['file.functions'] ?? '[]', true);
ksort($functions);
same('files: calls per function', [
    'file' => 1, 'file_exists' => 101, 'file_get_contents' => 1, 'filemtime' => 1, 'filesize' => 1, 'fopen' => 1, 'glob' => 1,
    'is_dir' => 3, 'is_file' => 101, 'is_readable' => 1, 'opendir' => 1, 'parse_ini_file' => 1, 'scandir' => 1, 'stat' => 1,
], $functions);
same('files: total', 216, $page['root']['file.count'] ?? null);
same('files: checks, lists, reads', [209, 3, 4], [$page['root']['file.check_count'] ?? null, $page['root']['file.list_count'] ?? null, $page['root']['file.read_count'] ?? null]);
$paths = json_decode($page['root']['file.top_paths'] ?? '[]', true);
same('files: the most used path', ['/tmp/lookups/f.txt', 209], [$paths[0]['path'] ?? null, $paths[0]['count'] ?? null]);
check('files: takes time', ($page['root']['file.ms'] ?? 0) > 0);

// --- limits on the size of the data
$page = page('paths');
same('paths: total', 3000, $page['root']['file.count'] ?? null);
same('paths: distinct', 3000, $page['root']['file.path_count'] ?? null);
$json = $page['root']['file.top_paths'] ?? '';
check('paths: at most 32 KB', strlen($json) <= 32768, strlen($json));
$rows = json_decode($json, true);
check('paths: valid JSON with at most 50 rows', is_array($rows) && count($rows) <= 50 && count($rows) > 10, is_array($rows) ? count($rows) : $json);
check('paths: names are cut', strlen($rows[0]['path'] ?? '') <= 210, strlen($rows[0]['path'] ?? ''));

// --- queries: each run of a prepared statement leads to its SQL, also when its prepare was sent long ago
$page = page('queries', insights: false);
$sql = [];
foreach ($page['spans'] as $span) {
    $sql[$span['context']['span_id']] = $span['attributes']['db.query.text'] ?? null;
}
$ran = [];
foreach ($page['spans'] as $span) {
    if ($span['name'] === 'PDOStatement::execute') {
        $text = $sql[$span['links'][0]['context']['span_id'] ?? ''] ?? 'lost';
        $ran[$text] = ($ran[$text] ?? 0) + 1;
    }
}
ksort($ran);
same('queries: runs per statement', ['select 1 as once where 1 = ?' => 701, 'select 2 as each_time where 1 = ?' => 700, 'select 3 as gone' => 3072], $ran);
check('queries: nothing stays in memory', abs($page['results']['bytes per statement'] ?? INF) < 20, $page['results']);
same('queries: no PHP warnings in the page', '', $page['stderr']);

// --- switched off: nothing is recorded
$page = page('page', 'twig-3.32.1', insights: false);
check('off: the page is traced', count($page['spans']) === 1, count($page['spans']));
same('off: no insights', [], $page['root']);

// --- addresses that are left out, with the setting that install.yaml writes
$install = file_get_contents(__DIR__ . '/../install.yaml');
preg_match("/^ +queue='(.+)'$/m", $install, $queue);
preg_match('/^ +excluded="(.+)"$/m', $install, $excluded);
$setting = str_replace('${queue}', $queue[1] ?? '', $excluded[1] ?? '');
check('left out: the setting is found', str_contains($setting, 'queue') && !str_contains($setting, '$'), $setting);
$request = fn (string $url, bool $insights = true, string $scenario = 'page', string $library = 'twig-3.32.1') => page(
    $scenario, $library, insights: $insights, server: ['REQUEST_URI' => $url, 'OTEL_PHP_EXCLUDED_URLS' => $setting],
);
foreach ([
    '/actions/queue/run', '/index.php/actions/queue/run', '/index.php?p=actions/queue/run', '/admin/actions/queue/run?site=en',
    '/index.php?p=beheer%2Factions%2Fqueue%2Frun&site=en&v=1700000000000', '/index.php?p=admin%2factions%2fqueue%2frun', '/?action=queue/run',
    '/index.php?p=admin%2Factions%2Fqueue%2Fretry&v=1', '/admin/actions/queue/retry-all',
    '/index.php?p=admin%2Factions%2Fqueue%2Fget-job-info&limit=50&dontExtendSession=1&v=1',
    '/admin/actions/elements/recent-activity?dontExtendSession=1&v=1', '/index.php?p=admin/actions/users/session-info&dontExtendSession=1',
] as $url) {
    $page = $request($url);
    same("left out: {$url}", [0, ''], [count($page['spans']), $page['stderr']]);
}
same('left out: queries, without insights', 0, count($request('/actions/queue/run', false, 'queries', '-')['spans']));
check('left out: file lookups', $request('/actions/queue/run', true, 'files', '-')['spans'] === []);
foreach ([
    '/', '/news/queue/run', '/actions/users/login', '/admin/utilities/queue-manager', '/index.php?p=admin%2Factions%2Fqueue%2Frelease&v=1',
    '/index.php?p=admin%2Factions%2Felements%2Fsave-draft&v=1', '/news/actions-and-the-queue-to-run-them',
] as $url) {
    check("not left out: {$url}", count($request($url)['spans']) > 1);
}
$page = page('page', 'twig-3.32.1', server: ['REQUEST_URI' => '/actions/queue/run', 'OTEL_PHP_EXCLUDED_URLS' => '']);
check('an empty setting records the queue', count($page['spans']) > 1, count($page['spans']));

finish("insights and queries on PHP {$version}");
