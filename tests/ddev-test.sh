#!/usr/bin/env bash
# One part of the tests in a throwaway DDEV project of its own, so parts can run at the same time:
#
#   ddev-test.sh nginx-fpm|apache-fpm   install, switch insights and tracing, restart, remove
#   ddev-test.sh update                 what an update and a removal leave alone
#   ddev-test.sh copies                 a copy of a project that runs next to it, and a renamed project
#   ddev-test.sh own-bootstrap          projects that use the distro's bootstrap setting themselves, and PHP 8.1
set -euo pipefail

part=$1
webserver=nginx-fpm
[ "${part}" = apache-fpm ] && webserver=apache-fpm
addon=$(cd "$(dirname "$0")/.." && pwd)
name=otel-apm-test-${part%%-*}
dir=$(mktemp -d)
url=https://${name}.ddev.site
failed=0

# Runs a command, and shows its output only when it fails.
quiet() {
  local output
  output=$("$@" 2>&1 </dev/null) || { echo "  FAIL  '$*' failed:"; echo "${output}" | tail -20; return 1; }
}

cleanup() {
  cd /
  docker stop -t 0 "${name}-other" >/dev/null 2>&1 || true
  if [ "${part}" = copies ]; then
    ddev delete --omit-snapshot --yes "${name}-copy" >/dev/null 2>&1 || true
    ddev delete --omit-snapshot --yes "${name}-renamed" >/dev/null 2>&1 || true
    rm -rf "${dir}-copy"
  fi
  ddev delete --omit-snapshot --yes "${name}" >/dev/null 2>&1 || true
  rm -rf "${dir}"
}
trap cleanup EXIT

check() { # <what> <expected> <got>
  if [ "$2" = "$3" ]; then
    echo "  ok    $1"
  else
    echo "  FAIL  $1: expected '$2', got '$3'"
    failed=1
  fi
}

# Requests a page with a trace id of our own, and says what was recorded.
recorded() { # [path]
  local id body
  id=$(od -An -tx1 -N16 /dev/urandom | tr -d ' \n')
  echo "${id}" >"${dir}.trace"
  curl -sk -o /dev/null -H "traceparent: 00-${id}-00f067aa0ba902b7-01" "${url}${1:-/}"
  for _ in 1 2 3 4 5 6 7 8; do
    sleep 1
    body=$(curl -sk "${url}:16687/api/v3/traces/${id}" || true)
    [[ "${body}" == *resourceSpans* ]] && break
  done
  if [[ "${body}" == *insights.parts* ]]; then echo insights; elif [[ "${body}" == *resourceSpans* ]]; then echo tracing; else echo nothing; fi
}

# Did the last recorded() get samples of PHP functions?
sampled() {
  if [ "$(curl -sk "${url}:16687/api/v3/traces/$(cat "${dir}.trace")" | grep -c code.stacktrace)" -gt 0 ]; then echo yes; else echo no; fi
}

# Is the trace of the last recorded() in the Jaeger of this project?
arrived_in() { # <url>
  curl -sk "$1:16687/api/v3/traces/$(cat "${dir}.trace")" | grep -o resourceSpans | head -1 || true
}

# The size of the answer in the trace of the last recorded().
answer_size() {
  curl -sk "${url}:16687/api/v3/traces/$(cat "${dir}.trace")" | grep -o '"http.response.body.size","value":{"intValue":"[0-9]*' | grep -o '[0-9]*$' || true
}

endpoint() {
  grep OTLP_ENDPOINT .ddev/.env.web.otel-apm
}
set_endpoint() { # <address>
  sed -i.bak "s#^OTEL_EXPORTER_OTLP_ENDPOINT=.*#OTEL_EXPORTER_OTLP_ENDPOINT=\"$1\"#" .ddev/.env.web.otel-apm
  rm .ddev/.env.web.otel-apm.bak
}

# What other tools read on the host, as described in the README.
host_state() {
  local tracing insights
  tracing=$(sed -n 's/^OTEL_PHP_ENABLED="\{0,1\}\([^"]*\).*/\1/p' .ddev/.env.web.otel-apm)
  insights=$(sed -n 's/^OTEL_PHP_USER_BOOTSTRAP_PHP_FILE="\{0,1\}\([^"]*\).*/\1/p' .ddev/.env.web.otel-apm)
  if [ "${tracing}" != true ]; then echo nothing; elif [ "${insights}" = /mnt/ddev_config/otel-apm/insights.php ]; then echo insights; else echo tracing; fi
}

# The loops that analyze finds in a page with one loop of 1500 queries, such as "1500", and how many queries lost their SQL.
loops() {
  # docker exec, because ddev exec does not pass piped input on.
  ddev apm analyze '/?queries' --json 2>/dev/null </dev/null | docker exec -i "ddev-${name}-web" php -r '
    $r = json_decode(stream_get_contents(STDIN), true);
    $counts = array_column($r["n_plus_one_candidates"], "count");
    rsort($counts);
    echo implode("+", $counts), " ", $r["summary"]["queries_without_sql"];'
}

# How many traces there are in the Jaeger of this project.
traces() {
  local found
  # Time to arrive.
  sleep 3
  found=$(curl -sk "${url}:16687/api/v3/trace-summaries?query.serviceName=${name}&query.startTimeMin=2020-01-01T00:00:00Z&query.startTimeMax=2100-01-01T00:00:00Z&query.searchDepth=100")
  [[ "${found}" == *summaries* ]] || { echo "no answer: ${found}"; return; }
  (grep -o '"traceId"' <<<"${found}" || true) | wc -l | tr -d ' '
}

# Requests that the add-on leaves out by default. Also not as a trace of their own, without a parent.
test_left_out() {
  local before path
  before=$(traces)
  for path in '/index.php?p=actions/queue/run&queries' '/index.php?p=admin%2Factions%2Fqueue%2Fretry&v=1' \
    '/index.php?p=admin%2Factions%2Fqueue%2Fget-job-info&dontExtendSession=1&v=1'; do
    check "left out: ${path}" "nothing fpm-fcgi" "$(recorded "${path}") $(curl -sk "${url}${path}")"
  done
  # Only nginx sends these to index.php without a .htaccess.
  if [ "${webserver}" = nginx-fpm ]; then
    check "left out: /actions/queue/run" nothing "$(recorded /actions/queue/run)"
    check "left out: with a control panel prefix" nothing "$(recorded '/admin/actions/queue/run?site=en')"
  fi
  check "left out: no traces of any kind" "${before}" "$(traces)"
  check "not left out: another action" tracing "$(recorded '/index.php?p=admin%2Factions%2Fqueue%2Frelease')"
  check "status says so" 1 "$(ddev apm | grep -c 'OTEL_PHP_EXCLUDED_URLS')"
}

expect() { # <what> <state>
  check "$1: recorded" "$2" "$(recorded)"
  check "$1: host file" "$2" "$(host_state)"
}

files() { # every file and empty folder in .ddev that DDEV does not make itself on each start
  (cd .ddev && find . \( -type f -o -type d -empty \) ! -path './.*Build/*' ! -path './traefik/*' ! -name '.ddev-docker-compose-*' ! -path './mutagen/*' ! -path './db_snapshots/*' | sort)
}

echo "DDEV project: ${part}"
cd "${dir}"
# 12 lookups, one of them with a path as an object.
cat >index.php <<'PHP'
<?php
for ($i = 0; $i < 11; $i++) {
    file_exists(__DIR__ . '/none');
}
is_file(new SplFileInfo(__FILE__));
// One statement, prepared once and run so often that its prepare is sent long before the last run.
if (isset($_GET['queries'])) {
    $statement = (new PDO('sqlite::memory:'))->prepare('select 1 where 1 = ?');
    for ($i = 0; $i < 1500; $i++) {
        $statement->execute([$i]);
    }
}
// Busy, not asleep: a signal ends a sleep early.
for ($until = microtime(true) + (float) ($_GET['busy'] ?? 0); microtime(true) < $until;) {
    md5('x');
}
echo PHP_SAPI, defined('OWN_BOOTSTRAP') ? ' own' : '';
PHP
echo "<?php define('OWN_BOOTSTRAP', true);" >own.php
quiet ddev config --project-name="${name}" --project-type=php --php-version=8.4 --webserver-type="${webserver}" --omit-containers=db
quiet ddev start -y
files >"${dir}.before"
quiet ddev add-on get "${addon}"
quiet ddev restart -y

test_switch() {
  # Before any page is loaded: these commands are no requests of the site.
  local loaded
  loaded=$(ddev apm | grep -c 'PHP extension:      loaded' || true)
  quiet ddev apm insights on
  quiet ddev apm off
  quiet ddev apm on
  quiet ddev apm insights off
  ddev apm analyze >/dev/null 2>&1 </dev/null || true
  check "status sees the extension" 1 "${loaded}"
  check "the commands leave no trace" 0 "$(traces)"
  check "the page works" fpm-fcgi "$(curl -sk "${url}/")"
  expect "after install" tracing
  check "after install: one loop, with its SQL" "1500 0" "$(loops)"
  test_left_out
  quiet ddev apm insights on
  expect "insights on" insights
  check "insights on: the size of the answer" 8 "$(answer_size)"
  report=$(ddev apm analyze / 2>/dev/null)
  check "analyze: file lookups" "File lookups: 12 in" "$(grep -o 'File lookups: 12 in' <<<"${report}" || true)"
  quiet ddev apm off
  expect "tracing off, also stops insights" nothing
  quiet ddev restart -y
  expect "off after a restart" nothing
  quiet ddev apm on
  expect "on again, insights still on" insights

  quiet ddev apm functions on
  check "functions on: insights stay" insights "$(recorded '/?queries')"
  check "functions on: sampled, without a restart" yes "$(sampled)"
  check "functions on: status" 1 "$(ddev apm | grep -c 'PHP functions:      sampled')"
  quiet ddev restart -y
  recorded '/?queries' >/dev/null
  check "functions on: after a restart" yes "$(sampled)"
  quiet ddev apm functions off
  check "functions off: insights stay" insights "$(recorded '/?queries')"
  check "functions off: no samples" no "$(sampled)"

  quiet ddev stop
  check "status while stopped" "Template insights:  on at the next 'ddev start'" "$(ddev apm | grep insights)"
  quiet ddev apm insights off
  check "switched while stopped: host file" tracing "$(host_state)"

  quiet ddev start -y
  expect "switched off while stopped" tracing
}

# Whether the number of processes that send traces is as given, such as `senders -le 2`.
senders() {
  ddev exec --raw bash -c "[ \$(pgrep -fc '^[^ ]*/php-fpm --') $1 $2 ] && echo yes" </dev/null || true
}

test_running_request() {
  # A request that is busy during a switch is finished, and one that comes in waits.
  curl -sk -o /dev/null -w '%{http_code}' "${url}/?busy=3" >"${dir}.busy" &
  sleep 1
  quiet ddev apm insights on
  check "switching lets a running request finish" 200 "$(wait $! && cat "${dir}.busy")"
  rm -f "${dir}.busy"
  expect "after switching during a request" insights
  quiet ddev apm insights off
  quiet ddev apm insights on
  quiet ddev apm insights off
  # They may still have traces to send, so only those older than a minute are ended; see test_copies.
  check "switching keeps recent sender processes" yes "$(senders -gt 2)"
}

# A project's traces have to arrive in its own Jaeger, not in that of a project it was copied from.
test_copies() {
  local first=${url} copy=https://${name}-copy.ddev.site renamed=https://${name}-renamed.ddev.site
  quiet ddev apm insights on
  local switched=${SECONDS}
  cp -R "${dir}" "${dir}-copy"
  cd "${dir}-copy"
  sed -i.bak "s/^name: .*/name: ${name}-copy/" .ddev/config.yaml
  rm .ddev/config.yaml.bak
  quiet ddev start -y
  url=${copy}
  expect "a copy next to the first project" insights
  check "a copy: not in the first project's Jaeger" "" "$(arrived_in "${first}")"
  check "a copy: analyze finds it" "File lookups: 12 in" "$(ddev apm analyze / 2>/dev/null </dev/null | grep -o 'File lookups: 12 in' || true)"
  cd "${dir}"
  url=${first}
  expect "the first project next to its copy" insights
  check "the first project: not in the copy's Jaeger" "" "$(arrived_in "${copy}")"

  cd "${dir}-copy"
  quiet ddev stop --unlist
  quiet ddev config --project-name="${name}-renamed"
  quiet ddev start -y
  url=${renamed}
  expect "a renamed project" insights
  # A file that an older version wrote, in a project that was renamed afterwards.
  set_endpoint "http://ddev-${name}-jaeger:4318"
  quiet ddev add-on get "${addon}"
  check "update repairs the name of another project" 'OTEL_EXPORTER_OTLP_ENDPOINT="http://otel-apm-jaeger:4318"' "$(endpoint)"
  quiet ddev restart -y
  expect "a renamed project after an update" insights
  quiet ddev stop --unlist
  cd "${dir}"
  url=${first}
  local left=$((61 - SECONDS + switched))
  [ "${left}" -le 0 ] || sleep "${left}"
  quiet ddev apm insights off
  check "switching ends sender processes older than a minute" yes "$(senders -le 2)"
  quiet ddev add-on remove otel-apm
}

test_update() {
  # An installation from before the fix in PDOTracker.php.
  sed -i.bak 's/-name PDOTracker.php/-name none/' .ddev/web-build/Dockerfile.otel-apm
  rm .ddev/web-build/Dockerfile.otel-apm.bak
  quiet ddev restart -y
  check "older version: loses SQL" "990+510 990" "$(loops)"
  quiet ddev apm insights on
  # An update keeps what the README says you can change.
  quiet ddev dotenv set .ddev/.env.web.otel-apm --otel-service-name=my-shop --otel-php-transaction-url-groups='/product/*' --otel-php-excluded-urls=
  sed -i.bak -e 1d -e 's/OTEL_APM_MAX_TRACES:-[0-9]*/OTEL_APM_MAX_TRACES:-42/' .ddev/otel-apm/jaeger.yaml
  rm .ddev/otel-apm/jaeger.yaml.bak
  # As in versions that had the marker in a second place.
  echo "# Remove the #ddev-generated line above to customise this file." >>.ddev/otel-apm/jaeger.yaml
  echo "# mine" >>.ddev/otel-apm/analyze.php # still generated, so this has to go
  quiet ddev add-on get "${addon}"
  check "update keeps the service name" 'OTEL_SERVICE_NAME="my-shop"' "$(grep OTEL_SERVICE_NAME .ddev/.env.web.otel-apm)"
  check "update keeps other settings" 1 "$(grep -c '/product/\*' .ddev/.env.web.otel-apm)"
  check "update keeps the queue recorded" 'OTEL_PHP_EXCLUDED_URLS=""' "$(grep EXCLUDED_URLS .ddev/.env.web.otel-apm)"
  check "update keeps your own jaeger.yaml" 1 "$(grep -c 'MAX_TRACES:-42' .ddev/otel-apm/jaeger.yaml)"
  check "update replaces generated files" 0 "$(grep -c '^# mine' .ddev/otel-apm/analyze.php)"
  # The addresses that older versions wrote, and one of your own.
  local old
  for old in http://jaeger:4318 "http://ddev-${name}-jaeger:4318" http://ddev-Another.Project-jaeger:4318; do
    set_endpoint "${old}"
    quiet ddev add-on get "${addon}"
    check "update replaces ${old}" 'OTEL_EXPORTER_OTLP_ENDPOINT="http://otel-apm-jaeger:4318"' "$(endpoint)"
  done
  set_endpoint https://otlp.example.com:4318
  quiet ddev add-on get "${addon}"
  check "update keeps an address of your own" 'OTEL_EXPORTER_OTLP_ENDPOINT="https://otlp.example.com:4318"' "$(endpoint)"
  set_endpoint http://otel-apm-jaeger:4318
  quiet ddev restart -y
  expect "insights on after an update" insights
  check "after an update: one loop, with its SQL" "1500 0" "$(loops)"
  check "the queue is recorded with an empty setting" insights "$(recorded '/index.php?p=actions/queue/run')"
  # An older version didn't have the setting.
  sed -i.bak /EXCLUDED_URLS/d .ddev/.env.web.otel-apm
  rm .ddev/.env.web.otel-apm.bak
  quiet ddev add-on get "${addon}"
  check "update adds the setting" 1 "$(grep -c '^OTEL_PHP_EXCLUDED_URLS=".*queue' .ddev/.env.web.otel-apm)"

  # Another project's Jaeger is on the shared network with the name "jaeger" too.
  docker run -d --rm --name "${name}-other" --network ddev_default --network-alias jaeger --entrypoint sleep "$(docker inspect -f '{{.Config.Image}}' "ddev-${name}-web")" 600 >/dev/null
  docker stop "ddev-${name}-jaeger" >/dev/null
  check "own Jaeger stopped: says so" 1 "$(ddev apm analyze 0123456789abcdef0123456789abcdef 2>&1 | grep -c 'Jaeger is not reachable')"
  docker start "ddev-${name}-jaeger" >/dev/null
  docker stop -t 0 "${name}-other" >/dev/null

  # Your own jaeger.yaml stays, and is all that stays.
  quiet ddev add-on remove otel-apm
  check "removal keeps your own jaeger.yaml" ./otel-apm/jaeger.yaml "$(cd .ddev && find ./otel-apm -type f 2>/dev/null)"
  rm -f .ddev/otel-apm/jaeger.yaml
  rmdir .ddev/otel-apm
  quiet ddev add-on get "${addon}"
  quiet ddev add-on remove otel-apm
}

test_own_bootstrap() {
  quiet ddev apm insights on
  quiet ddev stop
  quiet ddev apm insights off
  # A bootstrap file of the project's own is never replaced or removed.
  quiet ddev dotenv set .ddev/.env.web.otel-apm --otel-php-user-bootstrap-php-file=/var/www/html/own.php
  own='OTEL_PHP_USER_BOOTSTRAP_PHP_FILE="/var/www/html/own.php"'
  bootstrap() { grep USER_BOOTSTRAP .ddev/.env.web.otel-apm; }
  check "own bootstrap, stopped: insights on refuses" 1 "$(ddev apm insights on 2>&1 | grep -c 'own.php is already in use')"
  quiet ddev start -y
  check "own bootstrap is used" "fpm-fcgi own" "$(curl -sk "${url}/")"
  quiet ddev apm insights off
  check "own bootstrap: insights off leaves the setting" "${own}" "$(bootstrap)"
  check "own bootstrap: insights on refuses" 1 "$(ddev apm insights on 2>&1 | grep -c 'own.php is already in use')"
  check "own bootstrap: insights on leaves the setting" "${own}" "$(bootstrap)"
  quiet ddev apm off
  quiet ddev apm on
  check "own bootstrap: still used after off and on" "fpm-fcgi own" "$(curl -sk "${url}/")"
  expect "own bootstrap" tracing
  echo "<?php define('OWN_BOOTSTRAP', true); require '/mnt/ddev_config/otel-apm/insights.php';" >own.php
  sleep 3 # opcache looks at a file again after 2 seconds
  check "own bootstrap that loads insights: recorded" insights "$(recorded)"
  echo "<?php define('OWN_BOOTSTRAP', true);" >own.php
  # The same setting from somewhere else than our own file.
  quiet ddev dotenv set .ddev/.env.web.otel-apm --otel-php-user-bootstrap-php-file=
  mkdir -p .ddev/php
  echo 'opentelemetry_distro.user_bootstrap_php_file=/var/www/html/own.php' >.ddev/php/own.ini
  quiet ddev restart -y
  check "own bootstrap in php.ini: insights on refuses" 1 "$(ddev apm insights on 2>&1 | grep -c 'own.php is already in use')"
  rm .ddev/php/own.ini

  quiet ddev config --php-version=8.1
  quiet ddev restart -y
  check "PHP 8.1: insights on refuses" 1 "$(ddev apm insights on 2>&1 | grep -c 'needs PHP 8.2 or newer')"
  check "PHP 8.1: host file" tracing "$(host_state)"
  check "PHP 8.1: the page works" fpm-fcgi "$(curl -sk "${url}/")"
  quiet ddev config --php-version=8.4
  quiet ddev restart -y
  quiet ddev add-on remove otel-apm
}

case "${part}" in
  nginx-fpm | apache-fpm) test_switch && test_running_request && ddev add-on remove otel-apm >/dev/null 2>&1 ;;
  update) test_update ;;
  copies) test_copies ;;
  own-bootstrap) test_own_bootstrap ;;
esac

# Every part ends without the add-on.
quiet ddev restart -y
files >"${dir}.after"
check "removal leaves no files" "" "$(diff "${dir}.before" "${dir}.after" || true)"
check "removal: the page works" fpm-fcgi "$(curl -sk "${url}/")"
check "removal: extension gone" 0 "$(ddev exec 'php-fpm8.4 -i | grep -c opentelemetry || true' 2>/dev/null | tr -d '\r')"
check "removal: no Jaeger container" "" "$(docker ps -a --format '{{.Names}}' | grep "${name}-jaeger" || true)"
rm -f "${dir}.before" "${dir}.after" "${dir}.trace"
exit "${failed}"
