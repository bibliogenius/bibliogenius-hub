#!/usr/bin/env bash
# Pull a copy of the website access-log archive (monthly CSV files and
# LISEZMOI.txt) from the VPS to a local folder. Called by `make stats-backup`.
#
#   bash backup-to-local.sh <local folder> <ssh command...>
#   e.g. bash backup-to-local.sh ~/bibliogenius-stats-backup ssh hub-vps
#
# The copy on the VPS is the one in use; this is a spare. A local file is
# never replaced by a damaged or shorter one (month files only grow): if the
# VPS copy fails `gzip -t` or is smaller, the local file is kept and the
# script exits non-zero. Nothing is ever deleted locally.
#
# Environment: STATS_DIR, the archive folder on the VPS
# (/var/lib/bibliogenius-stats).

set -euo pipefail

[[ $# -ge 2 ]] || { echo "usage: $0 <local folder> <ssh command...>" >&2; exit 2; }
DEST="$1"
shift
STATS_DIR="${STATS_DIR:-/var/lib/bibliogenius-stats}"

mkdir -p "$DEST"
staging="$(mktemp -d)"
trap 'rm -rf "$staging"' EXIT

"$@" "cd '$STATS_DIR' && { ls -- *.csv.gz >/dev/null 2>&1 || { echo 'no CSV file on the VPS yet: run the archive script first' >&2; exit 3; }; } && tar -cf - -- *.csv.gz LISEZMOI.txt" \
    | tar -xf - -C "$staging"

status=0
for f in "$staging"/*; do
    name="$(basename "$f")"
    local_copy="$DEST/$name"
    if [[ "$name" == *.csv.gz ]] && ! gzip -t "$f" 2>/dev/null; then
        echo "WARNING $name is damaged on the VPS: local copy kept" >&2
        status=1
        continue
    fi
    if [[ -e "$local_copy" ]]; then
        if cmp -s "$f" "$local_copy"; then
            echo "unchanged $name"
            continue
        fi
        if [[ "$name" == *.csv.gz ]] && (($(wc -c <"$f") < $(wc -c <"$local_copy"))); then
            echo "WARNING $name is smaller on the VPS than here: local copy kept" >&2
            status=1
            continue
        fi
    fi
    cp "$f" "$local_copy"
    echo "updated   $name"
done

exit "$status"
