# Adding otel-apm to an existing project

A walkthrough with a real project: **my-shop-website** (DDEV project
`my-shop`), a Craft CMS 5 site with its own DDEV commands, a `post-start` hook and
another add-on already installed. Setup took about two minutes, with no changes
to the add-on or to the project's code.

## 1. Check the project first (1 minute)

```bash
cd ~/Sites/my-shop
grep -E '^(php_version|webserver_type|project_tld)' .ddev/config.yaml
ls .ddev/web-build .ddev/addon-metadata
```

What to look for, and what my-shop had:

| Check | Needs | my-shop |
| --- | --- | --- |
| `php_version` | 8.2 to 8.6. On older versions the extension doesn't load and the site runs as before | `8.4` ✓ |
| `webserver_type` | `nginx-fpm` or `apache-fpm` | `nginx-fpm` ✓ |
| Other APM agents (New Relic, Datadog, Blackfire) | none, or turn them off | none ✓ |
| `.ddev/web-build/Dockerfile*` | other snippets are fine: DDEV concatenates them | only `Dockerfile.example` ✓ |
| Other add-ons | no conflict unless one also defines a `jaeger` service or a `Dockerfile.otel-apm` | `craft-sync`, `ddev-vite-sidecar` ✓ |
| `hooks: post-start` | runs again on `ddev restart`: make sure that's harmless | `exec-host: ddev init`, which skips itself once `.ddev/.init` exists ✓ |

The last row is the one to actually read. A `post-start` hook that imports a
database or runs a build would run again on the restart in step 2.

The Jaeger UI port (16687) is routed per hostname, so several projects can run
it at the same time (`my-blog.ddev.site:16687` and `my-shop.ddev.site:16687`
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

On my-shop's homepage (excerpt):

```text
GET /  → 200  https://my-shop.ddev.site/

Time    1784.8 ms total: database 328.1 ms (18%), outgoing HTTP 89.2 ms, PHP/other 1367.5 ms (77%)
Work    826 queries (118 distinct statements), 3 HTTP calls, 1782 spans, 1 errors

N+1 candidates (same statement ≥10× in a row)
  2. 465× spread over 940.8 ms (53% of the request), 31.2 ms in the queries themselves
     SELECT … FROM `imagetransformindex` WHERE ((`assetId`=?) AND (`transformString`=?)) AND (`format`=?) LIMIT ?
  4. 110× spread over 734.6 ms (41% of the request), 10.8 ms in the queries themselves
     INSERT INTO `queue` (`channel`, `job`, …) VALUES (?, ?, ?, ?, ?, ?, ?)
  5. 12× spread over 521.1 ms (29% of the request), 2.6 ms in the queries themselves
     SELECT … FROM `neoblocktypes` `bt` INNER JOIN `fields` `f` ON `f`.`id` = `bt`.`fieldId` WHERE `f`.`type`=? …

Outgoing HTTP calls
    2×      88.8 ms  GET https://reviews.example/feed.json [400]
    1×       0.5 ms  GET http://localhost:5173/__vite_ping
```

What the first run surfaced, without reading any code:

- **Image transforms are looked up one by one**: 465 lookups on the transform
  index and 110 queue jobs pushed during a single page view. That is Craft
  generating transforms on the fly; check the transform settings and whether the
  queue runs locally.
- **Neo block types are loaded repeatedly**: 12× and 11× per page, a candidate
  for caching.
- **An external API runs on every request**: the review service review feed, twice, 89 ms,
  and it returns 400. That call should be cached, and the 400 investigated.
- **The Vite dev server isn't running** (`localhost:5173` refused), so each page
  load pays for a failed ping.

The same image-transform pattern showed up on the first project this add-on was
tested on, so it's worth checking on every Craft site.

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
