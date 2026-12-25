<?php
// Tests otel-apm/analyze.php with generated traces, served by a stand-in for Jaeger.

declare(strict_types=1);

require __DIR__ . '/helpers.php';

/** Builds a trace in the form in which Jaeger returns it. Times are in ms from the start of the request. */
final class Trace
{
    private array $spans = [];
    private int $next = 1;
    private const START = 1_700_000_000_000_000_000;

    public function __construct(public readonly string $id)
    {
    }

    public function span(string $name, float $from, float $to, array $attributes = [], string $parent = '', int $kind = 1, array $links = [], bool $error = false): string
    {
        $id = sprintf('%016x', $this->next++);
        $list = [];
        foreach ($attributes as $key => $value) {
            $list[] = ['key' => $key, 'value' => match (true) {
                is_int($value) => ['intValue' => (string) $value],
                is_float($value) => ['doubleValue' => $value],
                default => ['stringValue' => $value],
            }];
        }
        $this->spans[] = [
            'traceId' => $this->id, 'spanId' => $id, 'parentSpanId' => $parent, 'name' => $name, 'kind' => $kind,
            'startTimeUnixNano' => (string) (self::START + (int) round($from * 1e6)), 'endTimeUnixNano' => (string) (self::START + (int) round($to * 1e6)),
            'attributes' => $list, 'links' => array_map(fn ($l) => ['traceId' => $this->id, 'spanId' => $l], $links),
            'status' => $error ? ['code' => 2, 'message' => 'went wrong'] : [],
        ];

        return $id;
    }

    /** A prepared statement as PDO does it: a prepare span with the SQL, and an execute span that links to it. */
    public function query(string $sql, float $from, float $ms, string $parent): void
    {
        $prepare = $this->span('PDO::prepare', $from, $from + 0.1, ['db.system.name' => 'mysql', 'db.query.text' => $sql], $parent, 3);
        $this->span('PDOStatement::execute', $from + 0.1, $from + 0.1 + $ms, ['db.system.name' => 'mysql'], $parent, 3, [$prepare]);
    }

    public function save(): string
    {
        @mkdir('/tmp/traces');
        file_put_contents("/tmp/traces/{$this->id}.json", json_encode(['result' => ['resourceSpans' => [[
            'resource' => ['attributes' => [['key' => 'service.name', 'value' => ['stringValue' => 'test']]]],
            'scopeSpans' => [['spans' => $this->spans]],
        ]]]]));

        return $this->id;
    }
}

/**
 * A request of 500 ms with a loop of 20 queries, a slow query, 12 schema lookups, two
 * HTTP calls and a PHP function. With $insights the same work runs inside template spans.
 */
function request(string $id, bool $insights): string
{
    $trace = new Trace($id);
    $attributes = ['url.full' => 'https://test.example/', 'http.response.status_code' => 200, 'http.request.method' => 'GET'];
    if ($insights) {
        $attributes += [
            'insights.parts' => 'templates,files',
            'template.count' => 22,
            'template.summary_total' => 3,
            // More than the rows below: those are limited, the total is not.
            'template.total_ms' => 300.04,
            'template.unmeasured' => 7,
            'template.summary' => json_encode([
                ['name' => 'page', 'path' => 'templates/page.twig', 'engine' => 'twig', 'kind' => 'render', 'count' => 1, 'self_ms' => 200.04, 'files' => 5, 'files_ms' => 1.25],
                ['name' => 'card', 'path' => 'templates/card.twig', 'engine' => 'twig', 'kind' => 'render', 'count' => 20, 'self_ms' => 60.0, 'files' => 0, 'files_ms' => 0],
                ['name' => 'layout', 'path' => 'templates/layout.twig', 'engine' => 'twig', 'kind' => 'render', 'count' => 1, 'self_ms' => 1.5, 'files' => 0, 'files_ms' => 0],
            ]),
            'file.count' => 230, 'file.ms' => 3.21, 'file.check_count' => 220, 'file.list_count' => 4, 'file.read_count' => 6, 'file.path_count' => 12,
            'file.functions' => '{"file_exists":220,"scandir":4,"fopen":6}',
            'file.top_paths' => '[{"path":"web/missing.jpg","count":200,"ms":2.5,"functions":{"file_exists":200},"template":"card"},{"path":"config","count":4,"ms":0.4,"functions":{"scandir":4}}]',
        ];
    }
    $root = $trace->span('GET /', 0, 500, $attributes, '', 2);
    $template = fn (string $name, float $from, float $to, float $self, string $parent) => $insights
        ? $trace->span("twig {$name}", $from, $to, ['template.name' => $name, 'template.engine' => 'twig', 'template.kind' => 'render', 'template.self_ms' => $self], $parent)
        : $parent;

    for ($i = 0; $i < 12; $i++) {
        $trace->query("SHOW FULL COLUMNS FROM `t{$i}` WHERE x = 1", 5 + $i, 0.5, $root);
    }
    $php = $trace->span('App\Controller::index', 20, 480, [], $root);
    $page = $template('page', 30, 470, 200.04, $php);
    // The layout encloses everything, as in a real page.
    $layout = $template('layout', 31, 469, 1.5, $page);
    for ($i = 0; $i < 20; $i++) {
        $card = $template('card', 50 + $i * 3, 52.9 + $i * 3, 3.0, $page);
        // A span between the template and its query, as Laravel's Eloquent adds.
        $model = $trace->span('App\Author::get', 50.5 + $i * 3, 52 + $i * 3, [], $card);
        $trace->query('select * from `authors` where `id` = ? limit 1', 50.6 + $i * 3, 1.0, $model);
    }
    $trace->query('select * from `posts` where `title` like ?', 200, 60, $page);
    $call = $trace->span('GET', 300, 340, ['url.full' => 'https://api.example/feed?token=secret', 'http.request.method' => 'GET', 'http.response.status_code' => 200], $page, 3);
    if ($insights) {
        // The site that was called is traced as well, and has totals of its own.
        $trace->span('GET /feed', 305, 335, ['insights.parts' => 'templates,files', 'template.count' => 999, 'template.summary' => '[]', 'file.count' => 999], $call, 2);
    }
    $trace->span('GET', 341, 342, ['url.full' => 'http://localhost:5173/__vite_ping', 'http.request.method' => 'GET'], $page, 3, error: true);

    return $trace->save();
}

/** A statement that is prepared once and run 40 times. Older versions of the add-on lost the link to the prepare after a while. */
function preparedOnce(string $id, int $withSql): string
{
    $trace = new Trace($id);
    $root = $trace->span('GET /', 0, 100, ['http.request.method' => 'GET'], '', 2);
    $prepare = $trace->span('PDO::prepare', 1, 1.1, ['db.system.name' => 'mysql', 'db.query.text' => 'select * from `tags` where `id` = ?'], $root, 3);
    for ($i = 0; $i < 40; $i++) {
        $trace->span('PDOStatement::execute', 2 + $i, 2.5 + $i, ['db.system.name' => 'mysql'], $root, 3, $i < $withSql ? [$prepare] : []);
    }

    return $trace->save();
}

/** @return array{string, int} output, exit code */
function analyze(array $arguments, string $input = ''): array
{
    $process = proc_open(['php', '/addon/otel-apm/analyze.php', '--wait=0', ...$arguments], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);

    return [$out, proc_close($process)];
}

$server = proc_open(['php', '-S', '127.0.0.1:16686', __DIR__ . '/jaeger.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(fn () => proc_terminate($server));
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', 16686); $i++) {
    usleep(100_000);
}

$plain = request(str_repeat('a', 32), false);
$measured = request(str_repeat('b', 32), true);

// --- the figures of a trace without insights
[$json, $code] = analyze(["--trace={$plain}", '--json']);
$off = json_decode($json, true);
same('exit code', 0, $code);
$sum = $off['summary'];
same('duration', 500, $sum['duration_ms'] + 0);
same('queries', 33, $sum['queries']);
same('distinct statements', 14, $sum['distinct_statements']);
same('schema queries', 12, $sum['schema_queries']);
// 12 × 0.6 + 20 × 1.1 + 60.1
same('database time', 89.3, $sum['db_ms']);
same('HTTP time', 41, $sum['http_ms'] + 0);
same('without HTTP', 459, $sum['without_http_ms'] + 0);
same('errors', [0, 1], [$sum['errors'], $sum['dev_only_errors']]);
same('one loop, of 20 queries', [[20, ['authors']]], array_map(fn ($c) => [$c['count'], $c['tables']], $off['n_plus_one_candidates']));
// 19 × 3 ms between the starts, and the last query
same('loop time', 58.0, $off['n_plus_one_candidates'][0]['loop_ms'] + 0.0);
same('no tokens in the output', false, str_contains($json, 'secret'));

// --- not measured is not the same as 0
same('templates not measured', ['measured' => false], $off['templates']);
same('files not measured', ['measured' => false], $off['files']);
same('summary not measured', [null, null, null, null], [$sum['templates'], $sum['template_ms'], $sum['file_lookups'], $sum['file_ms']]);
[$text] = analyze(["--trace={$plain}"]);
check('text: not measured', str_contains($text, 'Templates and file lookups: not measured. To record them: ddev apm insights on'), $text);

// --- the same request with insights: the same figures, plus templates and files
[$json] = analyze(["--trace={$measured}", '--json']);
$on = json_decode($json, true);
$without = function (array $report): array {
    unset($report['trace_id'], $report['templates'], $report['files']);
    foreach (['spans', 'templates', 'template_ms', 'file_lookups', 'file_ms'] as $key) {
        unset($report['summary'][$key]);
    }
    foreach ($report['n_plus_one_candidates'] as &$c) {
        unset($c['example_span_ids']);
    }
    foreach ($report['slowest_queries'] as &$q) {
        unset($q['span_id']);
    }
    foreach ($report['errors'] as &$e) {
        unset($e['span_id']);
    }

    return $report;
};
foreach ($without($off) as $key => $value) {
    if ($key === 'php_time') {
        continue; // the request to the other site is one more span there
    }
    same("same with insights: {$key}", $value, $without($on)[$key]);
}
same('quiet stretches', $off['php_time']['quiet_stretches'], $on['php_time']['quiet_stretches']);
$notCalled = fn (array $report) => array_values(array_filter($report['php_time']['spans'], fn ($s) => $s['span'] !== 'GET /feed'));
same('PHP spans, without the templates', $notCalled($off), $notCalled($on));
same('templates: totals, not the sum of the rows', [true, 22, 3, 300, 7], [$on['templates']['measured'], $on['templates']['renders'], $on['templates']['distinct'], $on['templates']['self_ms'], $on['templates']['unmeasured'] ?? null]);
same('summary: the same total', 300, $on['summary']['template_ms']);
same('templates: self time is the recorded one', ['page' => 200, 'card' => 60, 'layout' => 1.5], array_column($on['templates']['list'], 'self_ms', 'template'));
same('templates: their own queries', ['page' => 60.1, 'card' => 22, 'layout' => 0], array_column($on['templates']['list'], 'query_ms', 'template'));
same('files', [true, 230, 3.2, 220, 4, 6, 12], array_values(array_slice($on['files'], 0, 7)));
same('files: top path', ['path' => 'web/missing.jpg', 'count' => 200, 'ms' => 2.5, 'functions' => ['file_exists' => 200], 'template' => 'card'], $on['files']['top_paths'][0]);
same('files: outside a template', null, $on['files']['top_paths'][1]['template']);
[$text] = analyze(["--trace={$measured}"]);
check('text: template', (bool) preg_match('/200\.0 ms +1× +page \(60\.1 ms of that in queries\)/', $text), $text);
check('text: templates that were not measured', str_contains($text, '7 more, rendered in a PHP Fiber or with stream(), are not measured. If a template above started one, their time is part of its time'), $text);
check('text: files', str_contains($text, 'File lookups: 230 in 3.2 ms (220 checks, 4 directory lists, 6 reads) on 12 paths'), $text);

// --- queries without their SQL, in a trace of an older version
$loops = fn (array $report) => array_column($report['n_plus_one_candidates'], 'count', 'statement');
$new = preparedOnce(str_repeat('d', 32), 40);
$old = preparedOnce(str_repeat('e', 32), 25);
$report = json_decode(analyze(["--trace={$new}", '--json'])[0], true);
same('prepared once: one loop', [['select * from `tags` where `id` = ?' => 40], 0], [$loops($report), $report['summary']['queries_without_sql']]);
check('prepared once: nothing about missing SQL', !str_contains(analyze(["--trace={$new}"])[0], 'is missing'));
$report = json_decode(analyze(["--trace={$old}", '--json'])[0], true);
same('older trace: all queries count', [40, 15], [$report['summary']['queries'], $report['summary']['queries_without_sql']]);
same('older trace: loops', ['select * from `tags` where `id` = ?' => 25, '(statement not recorded)' => 15], $loops($report));
[$text] = analyze(["--trace={$old}"]);
check('older trace: says what is missing', str_contains($text, 'The SQL of 15 queries is missing in this trace'), $text);

// --- compare, also with a report from before templates and files existed
$before = $off;
unset($before['templates'], $before['files'], $before['summary']['templates'], $before['summary']['template_ms'], $before['summary']['file_lookups'], $before['summary']['file_ms']);
foreach (['now' => $off, 'before insights existed' => $before] as $name => $report) {
    [$text, $code] = analyze(['--compare'], json_encode($report) . "\n\x1e\n" . json_encode($on));
    same("compare with a report from {$name}: exit code", 0, $code);
    check("compare with a report from {$name}: one side measured", str_contains($text, 'measured on one side only'), $text);
    check("compare with a report from {$name}: not a 0", (bool) preg_match('/File lookups +- +230/', $text), $text);
}

// --- Jaeger fails once
touch("/tmp/traces/{$plain}.json.fails");
[$json, $code] = analyze(["--trace={$plain}", '--json']);
same('retries after a 500', [0, 33], [$code, json_decode($json, true)['summary']['queries'] ?? null]);

// --- several runs, and a trace that isn't there
[$json, $code] = analyze(["--trace={$plain}", "--trace={$plain}", "--trace={$plain}", '--json']);
same('median of three runs', [0, 3], [$code, json_decode($json, true)['runs']['count'] ?? null]);
[$text, $code] = analyze(['--trace=' . str_repeat('c', 32)]);
check('unknown trace fails', $code === 1 && str_contains($text, 'not found in Jaeger'), $text);

finish('analyze');
