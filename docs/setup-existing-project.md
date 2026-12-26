# Adding otel-apm to an existing project

A walkthrough with a made-up project, `my-shop`: a site with its own DDEV
commands, a `post-start` hook and other add-ons already installed. Setup takes
about two minutes, without changes to the add-on or to the project's code.

## 1. Check the project first (1 minute)

```bash
cd ~/Sites/my-shop
grep -E '^(php_version|webserver_type|project_tld)' .ddev/config.yaml
ls .ddev/web-build .ddev/addon-metadata
```

What to look for, and what `my-shop` has:

| Check | Needs | `my-shop` |
| --- | --- | --- |
| `php_version` | 8.2 to 8.6. On older versions the extension doesn't load and the site runs as before | `8.4` ✓ |
| `webserver_type` | `nginx-fpm` or `apache-fpm` | `nginx-fpm` ✓ |
| Other APM agents (New Relic, Datadog, Blackfire) | none, or turn them off | none ✓ |
| `.ddev/web-build/Dockerfile*` | other snippets are fine: DDEV concatenates them | only `Dockerfile.example` ✓ |
| Other add-ons | no conflict unless one also defines a `jaeger` service or a `Dockerfile.otel-apm` | `ddev-redis` ✓ |
| `hooks: post-start` | runs again on `ddev restart`: make sure that's harmless | `exec-host: ddev init`, which skips itself once `.ddev/.init` exists ✓ |

The last row is the one to actually read. A `post-start` hook that imports a
database or runs a build would run again on the restart in step 2.

The Jaeger UI port (16687) is routed per hostname, so several projects can run
it at the same time (`my-shop.ddev.site:16687` and `my-blog.ddev.site:16687`
side by side).

## 2. Install and restart

```bash
ddev add-on get ~/Sites/ddev-otel-apm   # or the git URL once published
ddev restart
```

`ddev restart` builds the web image with the distro (about 10 seconds on arm64)
and starts Jaeger. The add-on writes `.ddev/.env.web.otel-apm` with the DDEV
project name as the service name (`OTEL_SERVICE_NAME="my-shop"`).

## 3. Verify

```bash
ddev apm
```

```text
Tracing now:        on
After ddev restart: on
Template insights:  off
PHP extension:      loaded (PHP 8.4)
Jaeger:             running - https://my-shop.ddev.site:16687
```

`PHP extension: loaded` is the line that matters. If it says `not-loaded`, check
`php_version` and that the restart rebuilt the image.

Then analyze a real page:

```bash
ddev apm analyze /
```

## 4. Read the first report

On a page of a small Laravel test app (excerpt):

```text
GET /everything  → 200  https://my-shop.ddev.site/everything

Time    273.5 ms total: database 24.4 ms (9%), outgoing HTTP 0 ms, PHP/other 249.1 ms (91%)
Work    66 queries (6 distinct statements), 0 HTTP calls, 377 spans, 0 errors

N+1 candidates (same statement ≥10× in a row)
  1. 60× in 35.5 ms (13% of the request), 5 ms of that in the queries themselves
     select * from `authors` where `authors`.`id` = ? limit ?

PHP/other time: 228.2 ms in stretches without any query, 20.9 ms in short gaps between queries
     178.6 ms  at +48.1 ms, after: select * from `posts`
```

What this first run shows, without reading any code:

- **Authors are looked up one by one**: 60 queries on `authors`, one for each
  post. Eager-load them with the posts.
- **Most of the time isn't in the database**: 178.6 ms passes after the posts
  are loaded, without any query. `ddev apm insights on` shows which templates
  and file lookups that is.

On a Craft site, also look for:

- the same query on `imagetransformindex` for every image: Craft looks up or
  generates image transforms on the fly. Check the transform settings and
  whether the queue runs locally.
- an external API that is called on every request, under "Outgoing HTTP calls".
  Cache it.
- a failed call to `localhost:5173`: the Vite dev server isn't running, so every
  page load pays for a failed ping.

## 5. Decide what to commit

The add-on added only new files. It changed nothing that existed:

```text
.ddev/.env.web.otel-apm
.ddev/addon-metadata/otel-apm/
.ddev/commands/host/apm
.ddev/commands/host/jaeger
.ddev/docker-compose.otel-apm.yaml
.ddev/otel-apm/            (jaeger.yaml, analyze.php, insights.php)
.ddev/web-build/Dockerfile.otel-apm
```

- **Keep it to yourself:** commit nothing. Tracing only exists on your machine.
  Remove it with `ddev add-on remove otel-apm && ddev restart`.
- **Share it with the team:** commit all of the above. Teammates get Jaeger and
  `ddev apm` at their next `ddev restart`, without installing anything. The
  manifest's `repository` is the path it was installed from. While that is a
  local path (`/Users/…/ddev-otel-apm`), teammates can't run `ddev add-on get` to
  update it, so install it from a git URL before committing.

Tracing adds a little to every request (about 60 ms on a heavy Craft page).
Anyone who doesn't want it runs `ddev apm off`. That is stored in their own
`.ddev/.env.web.otel-apm`, so if the team shares that file, mention it in the
review.
