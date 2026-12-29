#!/usr/bin/env bash
# Runs the tests of this add-on. Needs Docker; all data is generated.
#
#   tests/run.sh          the hooks and the size of answers on PHP 8.2 to 8.6, and the analyzer (the first time it builds an image)
#   tests/run.sh --ddev   also installs the add-on in a throwaway DDEV project, on nginx and on apache
set -euo pipefail
cd "$(dirname "$0")/.."

# The web image of the installed DDEV version.
base=${DDEV_WEBSERVER_IMAGE:-$(ddev version 2>/dev/null | awk '$1 == "web" { print $2 }')}
base=${base:-ddev/ddev-webserver:v1.25.6}
image=otel-apm-tests

# The same Dockerfile as in a project, so the tests run against the real extension.
{
  echo "FROM ${base}"
  echo "USER root"
  cat web-build/Dockerfile.otel-apm
  cat tests/Dockerfile.libraries
} | docker build -q -t "${image}" -f - tests >/dev/null

# DDEV looks for its marker anywhere in a file. With a second one, a file can't be taken over.
for file in $(sed -n 's/^  - \(.*\..*\|commands.*\)$/\1/p' install.yaml | grep -v '|'); do
  [ "$(grep -c '#ddev-generated' "${file}")" = 1 ] || { echo "FAIL  ${file} must have #ddev-generated exactly once" >&2; exit 1; }
done

# Each part has a container or a DDEV project of its own, so they can run at the same time.
logs=$(mktemp -d)
trap 'rm -rf "${logs}"' EXIT
names=()
pids=()
failed=0
part() { # <name> <command...>
  names+=("$1")
  "${@:2}" >"${logs}/$1" 2>&1 &
  pids+=($!)
}
finish_parts() {
  local i
  for i in "${!pids[@]}"; do
    wait "${pids[$i]}" || { failed=1; echo "FAILED: ${names[$i]}"; }
    cat "${logs}/${names[$i]}"
  done
  names=()
  pids=()
}
in_container() {
  docker run --rm --add-host jaeger:127.0.0.1 -v "${PWD}:/addon:ro" --entrypoint php "${image}" "$@"
}

part analyze in_container /addon/tests/analyze-test.php
for v in 8.2 8.3 8.4 8.5 8.6; do
  part "php-${v}" in_container /addon/tests/insights-test.php "${v}"
  part "size-${v}" in_container /addon/tests/size-test.php "${v}"
done
finish_parts

# After those, because they measure time.
if [ "${1:-}" = --ddev ]; then
  # Two at a time: each needs a Docker network (copies needs two), and those run out on a machine with many projects.
  for pair in "nginx-fpm own-bootstrap" "apache-fpm update" copies; do
    for project in ${pair}; do
      part "ddev-${project}" tests/ddev-test.sh "${project}"
    done
    finish_parts
  done
fi

[ "${failed}" = 0 ] || exit 1
echo "All tests passed."
