#!/usr/bin/env bash
# Read-only: counts what the app was asked for, by kind. Prints no names, IDs, addresses or query strings.
#   bash scripts/load_check.sh [WINDOW]           container log, e.g. 3h (default 6h). Only covers since the container started.
#   bash scripts/load_check.sh --nginx 27/Nov/2026  the web server's own log for that day (survives rebuilds, keeps several days)
set -u
MODE=container; WINDOW=6h; DAY=""
if [ "${1:-}" = "--nginx" ]; then MODE=nginx; DAY=${2:-}; [ -n "$DAY" ] || { echo "usage: $0 --nginx DD/Mon/YYYY   (for example 27/Nov/2026)"; exit 2; }
elif [ -n "${1:-}" ]; then WINDOW=$1; fi

LOG() {
  if [ "$MODE" = container ]; then docker logs --since "$WINDOW" cpd_app 2>&1; return; fi
  local f; f=$(grep -h -E '^[[:space:]]*access_log[[:space:]]' /etc/nginx/sites-enabled/cpdsystem 2>/dev/null | grep -v ' off' | head -1 | awk '{print $2}' | tr -d ';')
  f=${f:-/var/log/nginx/access.log}
  { cat "$f" "$f".1 2>/dev/null; zcat "$f".*.gz 2>/dev/null; } | grep -F "[$DAY:"
}

if [ "$MODE" = nginx ]; then echo "source: nginx log for $DAY (if that file is shared with other sites, their requests are counted too)"; else echo "source: container log, last $WINDOW"; fi

LOG | awk '
/"(GET|POST|HEAD) /{
  p=$7; sub(/\?.*/,"",p); st=$9; n++; s[st]++;
  if (p ~ /^\/assets\//) { a++; ab+=$10 } else { d[substr($6,2)" "p]++; db+=$10 }
}
END {
  printf "total requests: %d\n", n;
  printf "static files (/assets): %d = %.0f%% of requests, %.1f MB sent\n", a, (n?100*a/n:0), ab/1048576;
  printf "pages and actions: %d requests, %.1f MB sent\n", n-a, db/1048576;
  printf "status: "; for (k in s) printf "%s=%d  ", k, s[k]; print "";
  print "--- most requested pages/actions:";
  for (k in d) printf "%7d  %s\n", d[k], k | "sort -rn | head -12";
}'

echo "--- busiest minutes (requests per minute):"
LOG | awk '/"(GET|POST|HEAD) /{print substr($4,2,17)}' | sort | uniq -c | sort -rn | head -5
echo "--- minutes with 502 errors (count per minute):"
LOG | awk '/"(GET|POST|HEAD) /&&$9==502{print substr($4,2,17)}' | sort | uniq -c | sort -k2 | head -12
