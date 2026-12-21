# ddev-otel-apm

Local APM for any DDEV PHP project: request traces, every SQL query and outgoing
HTTP call, viewed in [Jaeger](https://www.jaegertracing.io/). No code changes and
no `composer require`.

- **Instrumentation:** the [OpenTelemetry PHP Distro](https://github.com/open-telemetry/opentelemetry-php-distro)
  (native `.deb`, amd64 and arm64) traces incoming requests, PDO, MySQLi,
  PostgreSQL and cURL, and sends spans in the background.
- **Backend:** Jaeger v2 all-in-one with in-memory storage: no database, nothing
  on disk, empty again after `ddev restart`.
- **Switch:** `ddev apm off` removes the overhead without a rebuild.

## Requirements

- DDEV v1.24.3 or newer
- PHP **8.2 to 8.6** (`php_version` in `.ddev/config.yaml`). The distro does not
  support 8.1 or older: the extension then stays unloaded and the site works as before.
- `webserver_type` `nginx-fpm` or `apache-fpm`

## Install

```bash
ddev add-on get /path/to/ddev-otel-apm   # or a git URL once published
ddev restart
ddev jaeger                              # opens https://<project>.ddev.site:16687
```

Load any page, then pick your project in the **Service** list in Jaeger and click
**Find Traces**, or run `ddev apm analyze /` for a summary.

Adding it to a project that already has its own DDEV setup (hooks, other
add-ons, a team sharing `.ddev`)? See
[docs/setup-existing-project.md](docs/setup-existing-project.md), a worked
example with the checks to run first and what to commit.

## Usage

| Command | What it does |
| --- | --- |
| `ddev jaeger` | Opens the Jaeger UI |
| `ddev apm` | Shows whether tracing is on now and after a restart, whether the extension is loaded, and the Jaeger URL |
| `ddev apm off` | Stops tracing right away (php-fpm reload, no rebuild) and remembers it across restarts |
| `ddev apm on` | Turns tracing back on |
| `ddev apm analyze [/path \| URL \| trace-id]` | Summarises one request: DB vs PHP time, N+1 candidates, repeated and slow queries, HTTP calls, errors. See below |
| `ddev apm compare BEFORE AFTER` | Shows what changed between two analyses of a page. See below |

Only web requests are traced. CLI commands (`composer`, `craft`, `artisan`,
`drush`) are left alone so they stay fast. To trace one CLI run anyway:

```bash
ddev exec php \
  -d extension=/opt/opentelemetry/php/distro/opentelemetry_php_distro_loader.so \
  -d opentelemetry_distro.bootstrap_php_part_file=/opt/opentelemetry/php/distro/php/bootstrap_php_part.php \
  craft queue/run
```

## Analyzing a request: `ddev apm analyze`

```bash
ddev apm analyze /products        # request the page now and analyze exactly that request
ddev apm analyze                  # the most recent trace
ddev apm analyze 3f2a…c9          # a trace already in Jaeger
ddev apm analyze /admin -H 'Cookie: CraftSessionId=…'   # a logged-in page
ddev apm analyze / --repeat=5     # request it 5 times, report the median run
ddev apm analyze / --json         # machine-readable, for scripts and AI agents
```

For a path or URL it sends the request itself with a `traceparent` header. The
trace ID is then known in advance, so other requests can't get mixed in. The
report (excerpt from a Craft homepage):

```text
GET /  → 200  https://my-blog.ddev.site/
trace 7ea4150b…  https://my-blog.ddev.site:16687/trace/7ea4150b…

Time    673.7 ms total: database 161.3 ms (24%), outgoing HTTP 0.2 ms, PHP/other 512.2 ms (76%)
Work    1498 queries (80 distinct statements, 41 of them schema lookups [dev]), 1 HTTP calls, 3102 spans, 0 errors (+1 dev-only)

N+1 candidates (same statement ≥10× in a row)
  1. 634× in 226 ms (34% of the request), 42.6 ms of that in the queries themselves. Same loop as #2
     INSERT INTO `queue` (`channel`, `job`, `description`, `timePushed`, `ttr`, `delay`, `priority`) VALUES (?, ?, ?, ?, ?, ?, ?)
     tables: queue. Find the loop that does this per item; eager-load or batch it.
  2. 636× in 225 ms (33% of the request), 37.7 ms of that in the queries themselves. Same loop as #1
     SELECT … FROM `imagetransformindex` WHERE ((`assetId`=?) AND (`transformString`=?)) AND (`format`=?) LIMIT ?
  3. 12× in 70.6 ms (10% of the request), 2.8 ms of that in the queries themselves
     SELECT … FROM (SELECT … FROM `elements` `elements` INNER JOIN `entries` …
     where: (`elements`.`id`=?) AND (`elements_sites`.`siteId`=?) AND …
  6. 13× in 28.8 ms (4% of the request), 5.6 ms of that in the queries themselves. [dev] schema lookup, cached outside dev mode
     SELECT … FROM `information_schema`.`REFERENTIAL_CONSTRAINTS` AS `rc` JOIN …
  All loops together: 316.4 ms (47% of the request). Loops overlap, so the lines above do not add up.
  A fix wins back at most the loop time and at least the query time: PHP work in the loop that is not about the query stays.

PHP/other time: 141 ms in stretches without any query, 371.2 ms in short gaps between queries
      56.2 ms  at +604.6 ms, after: INSERT INTO `queue` (`channel`, `job`, …) VALUES (?, ?, ?, ?, ?, ?, ?)
      …
```

Then come lists of the most repeated statements, the most time per statement,
the slowest single queries (to `EXPLAIN`), outgoing HTTP calls and errors.

How to read it:

- **N+1 candidates** are statements run at least 10 times (`--min-repeat`) one
  after another. The first time on each line is how long the loop ran: its
  queries and the PHP work between them. Longer pauses, where the page did
  something else, are left out. A fix wins back at most that time and at least
  the query time, because PHP work in the loop that isn't about the query
  stays. Expect a result nearer the query time when each iteration also renders
  something.
- **Same loop as #n**: statements that repeat about as often over the same
  stretch belong to one loop, so one fix handles them all. Their times cover
  the same stretch, so don't add them up: **All loops together** counts each
  moment once.
- **where:** shows the filter. `id = ?` repeated is the classic N+1: one row
  per iteration, where one `IN (…)` query or eager loading would do.
- **[dev]** marks what only a dev setup does. Schema lookups
  (`information_schema`, `SHOW FULL COLUMNS`) are cached outside dev mode;
  Craft with `devMode` on runs them on every request. A failed call to
  `localhost` is a dev server that isn't running, such as the Vite ping. Those
  errors are counted apart, as `(+1 dev-only)`.
- **PHP/other time** shows where in the request the PHP time sits: the longest
  stretches without any query, each with the statement that ran just before
  it. The trace only has spans for queries and HTTP calls, so by default it
  can't say which PHP code used that time. See
  [Which PHP code uses the time](#which-php-code-uses-the-time).
- Statements are grouped with their values replaced by `?`. The distro doesn't
  record bound parameter values. "Identical SQL every time" means the exact same
  query ran repeatedly (no parameters), so caching or hoisting it fixes it.
- The SQL tells you *what* repeats, not *where* in the code. Search the code
  for the table names, or open the trace in Jaeger (link at the top) to see
  what runs around the loop.

### Which PHP code uses the time

Turn on inferred spans: the distro then samples the PHP call stack during each
request and adds a span for every function it sees running.

```bash
ddev dotenv set .ddev/.env.web.otel-apm --otel-php-inferred-spans-enabled=true --otel-php-inferred-spans-sampling-interval=10ms
ddev restart
```

The PHP/other section then gets a list of those spans by self time (excerpt
from a Craft contact page):

```text
  PHP spans by self time (sampled, so only as exact as the sampling interval):
      46.3 ms      1×  HTMLPurifier_AttrCollections::performInclusions (53.3 ms with what it calls)
      41.3 ms      1×  craft\services\Images::getCanUseImagick (51.2 ms with what it calls)
       4.1 ms      1×  __TwigTemplate_3a1dc580…::doDisplay (108.6 ms with what it calls)  template: _blocks/form.twig
```

- **Self time** is the time in the function itself. "With what it calls" adds
  the functions below it that were also sampled, so a template with little
  self time and a large total spends its time in what it renders.
- **template:** compiled Twig classes are looked up in the compiled template
  files, which gives the template's name.
- It is a sample. The default interval is 50 ms, which finds only a handful of
  functions on a 300 ms page and is exact to about 50 ms. 10 ms gives a usable
  list. A function shorter than the interval can be missed in one run and
  show up in the next.
- Sampling adds overhead, so turn it off again before you measure a change
  (`--otel-php-inferred-spans-enabled=false`, then `ddev restart`).

For exact numbers per function, profile the page with `ddev xhprof on`.

### Measuring a change: `--repeat` and `ddev apm compare`

One run is a noisy measurement, and the first request after a change is often
cold: caches are empty, so it is slower and runs more queries. `--repeat=N`
requests the page N times and reports the run with the median duration, with
the spread on a `Runs` line. A first run that is clearly slower or runs more
queries than the rest is marked cold and left out.

`--repeat` and `--json` go together in one call: the JSON then holds the
median run, plus a `runs` block with every run. Every report says which trace
it covers, on a `covers` line and in the JSON field of that name. A plain
`ddev apm analyze` right after a `--repeat` picks the most recent trace, which
is the last run and not the median one. To get the median run again, pass the
trace ID the report printed.

```bash
ddev apm analyze /products --repeat=5 --json > before.json
# make the change
ddev apm analyze /products --repeat=5 --json > after.json
ddev apm compare before.json after.json
```

The comparison (example):

```text
Before  https://my-blog.ddev.site/products  trace 3fb2c2c9…  (median of 5 runs)
After   https://my-blog.ddev.site/products  trace 7ea4150b…  (median of 5 runs, cold first run left out)

                             before      after   change
Duration ms                   673.7      580.7   -93 (-14%)
  without outgoing HTTP       673.5      580.4   -93.1 (-14%)
Database ms                   161.3      113.3   -48 (-30%)
Queries                        1498        254   -1244 (-83%)
N+1 candidates                    6          4   -2

Statements that run a different number of times
  636× → 49×        SELECT … FROM `imagetransformindex` WHERE ((`assetId`=?) AND …
  634× → gone       INSERT INTO `queue` (`channel`, `job`, …) VALUES (?, ?, ?, ?, ?, ?, ?)
```

Each side is a saved `--json` file or a trace ID that is still in Jaeger.
`ddev apm compare a.json b.json --json` gives the comparison as JSON. With
several runs on both sides it also says whether the two duration ranges
overlap, which means the time difference may be noise.

**Without outgoing HTTP** is the duration minus the time in outgoing HTTP
calls. An external API answers in a different time on every run, and that
ends up in the total; when a page makes such calls, read this line. The
overlap check then uses it as well.

### In scripts

`ddev apm analyze` leaves stdin alone, so it works inside a `while read` loop:

```bash
while read -r path; do
  ddev apm analyze "$path" --repeat=3 --json > "apm$(echo "$path" | tr / _).json"
done < paths.txt
```

Other `ddev` commands, `ddev exec` among them, read stdin and swallow the rest
of the loop's input. Give those `</dev/null`.

For AI agents: `ddev apm analyze <path> --json` gives the same report as JSON:
about 30 KB for a heavy Craft page (less with `--top=5`), against several MB
for the raw trace. SQL is shortened to 300 characters, with the filter in a
separate `where` field. `--full` keeps it whole. A Craft page trace has
thousands of spans, too many for Jaeger's MCP tools: they return 20 spans at a
time and can't count or group. In `summary`, `errors` leaves out
the dev-only ones (`dev_only_errors`), and `schema_queries` counts the schema
lookups. Each candidate has `loop_ms` (the time on its line) and `window_ms`
(first to last run, pauses included). `php_time` holds the PHP/other section:
`quiet_stretches` (each with `ms`, `at_ms`, and the `after_statement` and
`before_statement` around it), `quiet_ms` and `between_queries_ms`, and
`spans`. That list is empty unless inferred spans are on; then each entry has
`span`, `self_ms`, `total_ms`, `count` and, for Twig, `template`. To check a fix, save the JSON before and
after with `--repeat=5` and run `ddev apm compare`.

## Finding N+1 queries in the Jaeger UI

Open a trace and look at the timeline under the root span (`GET /some/page`):

- **A staircase** is many short, nearly identical spans one after the other
  (`PDO::prepare` → `PDOStatement::execute`, repeated). That is a loop running one
  query per item: an N+1. Click a `PDO::prepare` span and check `db.query.text`
  (each `execute` span links back to its `prepare`). If the same statement
  repeats with only the bound values changing, eager-load the relation or fetch
  all items in one query.
- The **span count** in the trace header is a quick health check. A page that runs
  hundreds or thousands of `PDOStatement::execute` spans needs attention.
- **Trace Statistics** (the view menu at the top right of a trace) groups spans
  by name with count and total time, which shows how much of the request went to
  the database.
- **Compare** (select two traces in the search results) shows what changed after
  a fix.
- A single **long bar** is one slow query: copy `db.query.text` from its
  `prepare` span and run `EXPLAIN` on it.

## Configuration

Settings live in `.ddev/.env.web.otel-apm` and apply at the next `ddev restart`.
Change them with `ddev dotenv set`, for example:

```bash
ddev dotenv set .ddev/.env.web.otel-apm --otel-service-name=my-shop
ddev dotenv set .ddev/.env.web.otel-apm --otel-php-inferred-spans-enabled=true  # sampled PHP stack spans, see "Which PHP code uses the time"
ddev dotenv set .ddev/.env.web.otel-apm --otel-php-transaction-url-groups='/product/*,/blog/*'
```

All options: [distro configuration reference](https://github.com/open-telemetry/opentelemetry-php-distro/blob/main/docs/reference/configuration.md).

- **Other OTLP backend:** point `OTEL_EXPORTER_OTLP_ENDPOINT` elsewhere and set
  `OTEL_EXPORTER_OTLP_HEADERS` if it needs a token.
- **Trace retention:** Jaeger keeps the last 500 traces (one framework page can
  hold thousands of spans). To keep more:
  `ddev dotenv set .ddev/.env.jaeger --otel-apm-max-traces=2000`.
- **Jaeger config:** `.ddev/otel-apm/jaeger.yaml`. It also drops DDEV's
  healthcheck requests (`/phpstatus` runs every second). Remove its
  `#ddev-generated` line before you edit it, so updates leave it alone.
- **Versions:** `OTEL_PHP_DISTRO_VERSION` in `web-build/Dockerfile.otel-apm`, and
  `OTEL_APM_JAEGER_IMAGE` for the Jaeger image.

### How on/off works

`ddev apm` writes `opentelemetry_distro.enabled` (and `OTEL_SDK_DISABLED`) to
`99-otel-apm-toggle.ini` in the container and gracefully reloads php-fpm, the
way `ddev xdebug` does. php.ini settings take precedence over env vars in the
distro, so this applies immediately. It also stores `OTEL_PHP_ENABLED` in
`.ddev/.env.web.otel-apm`, which the next `ddev start` uses.

## Uninstall

```bash
ddev add-on remove otel-apm
ddev restart
```

This removes the Jaeger service, the Dockerfile snippet, both commands and
`.ddev/.env.web.otel-apm`. The next restart rebuilds the web image without the
extension.

## Notes

- The `.deb` is unpacked with `dpkg-deb -x` and enabled for PHP 8.2 to 8.6
  in fpm/apache2 `conf.d`, and its checksum is verified. The package's own
  install script would configure only the default `php`.
- Don't run another APM agent (New Relic, Datadog, Blackfire probe) at the same
  time. Xdebug works but distorts timings.
- Jaeger's query API is at `/api/v3/...` (for example
  `ddev exec curl -s http://jaeger:16686/api/v3/services`). Jaeger v2.23
  removed the old `/api/services` path. An MCP endpoint for AI agents is at
  `/api/ai/mcp/`.
