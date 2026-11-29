#!/usr/bin/env bash
# Read-only: counts what the app was asked for in the last few hours, by kind. Prints no names, IDs, addresses or query strings.
#   bash scripts/load_check.sh [WINDOW]      e.g. 3h, 24h  (default 6h). The container keeps about 30 MB of log, so old hours may be gone.
set -u
WINDOW=${1:-6h}
LOG() { docker logs --since "$WINDOW" cpd_app 2>&1; }

LOG | awk '
/"(GET|POST|HEAD) /{
  p=$7; sub(/\?.*/,"",p); st=$9; n++; s[substr(st,1,1)"xx"]++;
  if (p ~ /^\/assets\//) { a++; ab+=$10 } else { d[substr($6,2)" "p]++; db+=$10 }
}
END {
  printf "window: last '"$WINDOW"'\n";
  printf "total requests: %d\n", n;
  printf "static files (/assets): %d = %.0f%% of requests, %.1f MB sent\n", a, (n?100*a/n:0), ab/1048576;
  printf "pages and actions: %d requests, %.1f MB sent\n", n-a, db/1048576;
  printf "status: "; for (k in s) printf "%s=%d  ", k, s[k]; print "";
  print "--- most requested pages/actions:";
  for (k in d) printf "%7d  %s\n", d[k], k | "sort -rn | head -12";
}'

echo "--- busiest minutes (requests per minute):"
LOG | awk '/"(GET|POST|HEAD) /{print substr($4,2,17)}' | sort | uniq -c | sort -rn | head -5
