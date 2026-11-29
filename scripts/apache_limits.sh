#!/usr/bin/env bash
# Applies (or removes) the worker limits in docker/apache/cpd-limits.conf on the RUNNING cpd_app
# container, without a rebuild or restart: tests the Apache config first, reloads by signal,
# and undoes itself if the test fails. A rebuilt image already includes the same file.
#
#   bash scripts/apache_limits.sh          apply
#   bash scripts/apache_limits.sh --undo   remove again (back to Apache's defaults)
set -uo pipefail
C=${CONTAINER:-cpd_app}
cd "$(dirname "$0")/.."
die() { echo "STOPPED: $*"; exit 1; }
reload() { timeout 15 docker kill -s USR1 "$C" >/dev/null 2>&1 || die "could not signal Apache to reload"; sleep 2; }
show()   { docker exec "$C" apache2ctl -t -D DUMP_RUN_CFG 2>/dev/null | grep -E 'MaxRequestWorkers|^Timeout|KeepAliveTimeout' ; }

if [ "${1:-}" = "--undo" ]; then
  docker exec "$C" a2disconf cpd-limits >/dev/null 2>&1
  docker exec "$C" rm -f /etc/apache2/conf-available/cpd-limits.conf
  docker exec "$C" apache2ctl configtest >/dev/null 2>&1 || die "config test failed after removal; check the container"
  reload; echo "Limits removed."; show; exit 0
fi

[ -f docker/apache/cpd-limits.conf ] || die "docker/apache/cpd-limits.conf not found (run from a clone of the repo)"
echo "1/4 Copy the limits file in"
docker cp docker/apache/cpd-limits.conf "$C:/etc/apache2/conf-available/cpd-limits.conf" >/dev/null || die "copy failed"
echo "2/4 Enable it and test the Apache configuration"
docker exec "$C" a2enconf cpd-limits >/dev/null 2>&1
if ! docker exec "$C" apache2ctl configtest >/dev/null 2>&1; then
  docker exec "$C" a2disconf cpd-limits >/dev/null 2>&1; docker exec "$C" rm -f /etc/apache2/conf-available/cpd-limits.conf
  die "the configuration test failed; nothing was changed"
fi
echo "3/4 Reload Apache (no restart)"
reload
echo "4/4 Check the site"
code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 http://127.0.0.1:8081/login 2>/dev/null || echo 000)
echo "    login page: HTTP $code"
case "$code" in 200|301|302) ;; *) echo "    unexpected answer, undoing"; bash "$0" --undo; die "site check failed after the change";; esac
show
echo "OK. Undo with: bash scripts/apache_limits.sh --undo"
