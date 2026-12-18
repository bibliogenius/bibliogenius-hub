#!/bin/bash
# Weekly audience snapshot of the hub, published for the analyst.
#
# Installed on the VPS host at /usr/local/bin/bibliogenius-publish-audience,
# run by ROOT's crontab (docker exec needs root; the caddy user that runs
# the access-log archive cannot). See INSTALLATION.md, section "Relevé
# d'audience".
#
# 1. app:audience:snapshot records today's aggregate figures in the hub
#    database (a second run the same UTC day replaces them). Skipped with
#    --export-only, used by `make audience-push` after importing store
#    figures: the file is republished without a new hub snapshot.
# 2. app:audience:export writes the long-format CSV on its standard output,
#    into a private root-owned temporary file outside the stats folder,
#    which is then checked.
# 3. The checked file is copied into /var/lib/bibliogenius-stats AS CADDY:
#    a dot-named temporary file (never served: Caddy hides .*), then an
#    atomic rename to audience.csv. A reader gets the former file or the
#    new one.
#
# Root never creates, opens or changes a file inside the stats folder: caddy
# owns that folder and could swap any path in it for a symlink, which root
# would follow (truncate, overwrite or chown a system file). Everything done
# there runs with caddy's own rights.
#
# Touches no other file of the folder (the access-log CSVs, LISEZMOI.txt,
# .last-day and .lock belong to archive-access-log.sh).

set -euo pipefail

EXPORT_ONLY=0
case "${1:-}" in
  "") ;;
  --export-only) EXPORT_ONLY=1 ;;
  *) echo "usage: $0 [--export-only]" >&2; exit 2 ;;
esac

CONTAINER="${BIBLIOGENIUS_HUB_CONTAINER:-hub-prod}"
STATS_DIR="${BIBLIOGENIUS_STATS_DIR:-/var/lib/bibliogenius-stats}"
STATS_USER="${BIBLIOGENIUS_STATS_USER:-caddy}"
EXPECTED_HEADER='date_debut,date_fin,granularite,source,plateforme,metrique,dimension,valeur_dimension,valeur,unite,fichier_source,note'

fail() {
  echo "ERROR: $*" >&2
  exit 1
}

[[ -d "$STATS_DIR" ]] || fail "$STATS_DIR does not exist"

# One run at a time (cron and a manual run on the same morning). The lock is
# this script itself, a root-owned file opened read-only: nothing in a
# folder another user can write to.
exec 9<"$0"
flock -n 9 || fail "another run is in progress"

umask 077
WORK=$(mktemp)
trap 'rm -f "$WORK"' EXIT

if (( EXPORT_ONLY == 0 )); then
  docker exec "$CONTAINER" php bin/console app:audience:snapshot --no-interaction \
    || fail "app:audience:snapshot failed; audience.csv left untouched"
fi

# PHP notices go to stderr, never into the published file.
docker exec "$CONTAINER" php -d display_errors=stderr bin/console app:audience:export --no-interaction > "$WORK" \
  || fail "app:audience:export failed; audience.csv left untouched"

[[ "$(head -n 1 "$WORK")" == "$EXPECTED_HEADER" ]] \
  || fail "unexpected first line in the export; audience.csv left untouched"
lines=$(wc -l < "$WORK")
(( lines >= 2 )) || fail "export has no data row; audience.csv left untouched"

# The shell (root) opens $WORK and hands it as standard input; the copy and
# the rename run as the stats user, with umask 027 (file mode 640).
runuser -u "$STATS_USER" -- sh -c '
  set -eu
  umask 027
  tmp=$(mktemp "$1/.audience.csv.XXXXXX")
  if ! cat > "$tmp" || ! chmod 640 "$tmp" || ! mv -f "$tmp" "$1/audience.csv"; then
    rm -f "$tmp"
    exit 1
  fi
' sh "$STATS_DIR" < "$WORK" \
  || fail "could not write audience.csv as $STATS_USER; former file left in place"

echo "audience.csv published: $((lines - 1)) row(s)"
