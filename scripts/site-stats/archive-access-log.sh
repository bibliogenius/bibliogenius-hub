#!/usr/bin/env bash
# Nightly archive of the bibliogenius.org access log into monthly CSV files.
#
# Installed on the VPS host at /usr/local/bin/bibliogenius-archive-access-log,
# run by the `caddy` user from its crontab (see INSTALLATION.md next to this
# file). The CSV files are served behind basic auth at
# https://bibliogenius.org/stats/ (see the `/stats/` block in Caddyfile.vps).
#
# What it does, for every UTC day from the day after the last processed one
# up to yesterday (or from START_DAY on the very first run):
#   1. reads the current Caddy access log and the files Caddy rolled
#      (plain or gzip-compressed);
#   2. keeps the lines whose timestamp falls on that day;
#   3. reduces each line to 9 columns, with no IP address, no full
#      User-Agent, no full Referer URL and no query parameter other than
#      `ref` (a full User-Agent next to a timestamp to the second would let
#      a reader follow one person from page to page);
#   4. appends them, as one gzip member, to the month file
#      OUT_DIR/YYYY-MM.csv.gz (the header is written when the month file is
#      new). gzip readers read concatenated members as one stream.
#
# Idempotent: a day already present in its month file is never appended
# twice, whether the marker file says so or not. A month file is replaced
# atomically (written next to it, then renamed), so a full disk or a crash
# leaves the previous version intact.
#
# The script fails, and moves no marker forward, when no log file is found
# or one cannot be read: a day is never recorded as done with zero rows
# because of a permission problem.
#
# Environment (all optional):
#   LOG_DIR       directory of the access log      (/var/log/caddy)
#   LOG_NAME      file name of the current log     (bibliogenius.org.access.log)
#   OUT_DIR       directory of the CSV files       (/var/lib/bibliogenius-stats)
#   START_DAY     first day archived on a first run (2026-12-04, the day the
#                 IP-less access log was switched on)
#   TODAY         UTC date treated as today, YYYY-MM-DD (tests only)
#
# Requires: bash, jq (1.6 or later), gzip, sort, grep. Uses no `date`, `sed`
# or `stat` option that differs between GNU and BSD: all date arithmetic is
# done in jq.

set -euo pipefail

LOG_DIR="${LOG_DIR:-/var/log/caddy}"
LOG_NAME="${LOG_NAME:-bibliogenius.org.access.log}"
OUT_DIR="${OUT_DIR:-/var/lib/bibliogenius-stats}"
START_DAY="${START_DAY:-2026-12-04}"
TODAY="${TODAY:-}"

MARKER_FILE="$OUT_DIR/.last-day"
LOCK_DIR="$OUT_DIR/.lock"

CSV_HEADER='horodatage,methode,chemin,ref,referent_domaine,statut,navigateur,appareil,robot'

# Case-insensitive substrings that flag a User-Agent as a robot. An empty
# User-Agent is flagged too. Keep this list in step with LISEZMOI.txt (the
# test script checks it).
ROBOT_PATTERN='bot|crawl|spider|slurp|preview|facebookexternalhit|headless|lighthouse|curl|wget|python|go-http-client|java/|okhttp|libwww|scrapy|httpclient|axios|node-fetch|feedfetcher|monitor|uptime|pingdom'

# Paths never archived, as a second line of defence: Caddy already skips them
# in its log (invite pages may carry a payload, /stats is the archive itself).
# A prefix match, like Caddy's `/invite*` matchers (so /invite.html too),
# applied after repeated slashes are collapsed.
EXCLUDED_PATH_PATTERN='^/((en|de|es|fr)/)?(stats|invite)'

DAY_RE='^[0-9]{4}-[0-9]{2}-[0-9]{2}$'

log() { printf '%s\n' "archive-access-log: $*" >&2; }
die() { log "error: $*"; exit 1; }

command -v jq >/dev/null 2>&1 || die "jq is not installed"
command -v gzip >/dev/null 2>&1 || die "gzip is not installed"

[[ "$START_DAY" =~ $DAY_RE ]] || die "START_DAY must be YYYY-MM-DD, got '$START_DAY'"
[[ -z "$TODAY" || "$TODAY" =~ $DAY_RE ]] || die "TODAY must be YYYY-MM-DD, got '$TODAY'"
[[ -d "$OUT_DIR" && -w "$OUT_DIR" ]] || die "output directory $OUT_DIR is missing or not writable"
[[ -d "$LOG_DIR" ]] || die "log directory $LOG_DIR is missing"

umask 027

# --- Lock: one run at a time (cron and a manual run may overlap) ----------

TMP_FILES=()
cleanup() {
    if ((${#TMP_FILES[@]})); then rm -f -- "${TMP_FILES[@]}"; fi
    if [[ -f "$LOCK_DIR/pid" && "$(cat "$LOCK_DIR/pid" 2>/dev/null)" == "$$" ]]; then
        rm -rf -- "$LOCK_DIR"
    fi
}
trap cleanup EXIT
trap 'exit 1' INT TERM HUP

# A lock is stale when its process is gone, or when it is older than
# LOCK_MAX_AGE_MIN minutes: a run takes seconds, and after a reboot its pid may
# belong to another process of the same user. A young lock without a pid is a
# run that is just starting.
LOCK_MAX_AGE_MIN=360
if ! mkdir "$LOCK_DIR" 2>/dev/null; then
    other_pid="$(cat "$LOCK_DIR/pid" 2>/dev/null || true)"
    if [[ -z "$(find "$LOCK_DIR" -maxdepth 0 -mmin +"$LOCK_MAX_AGE_MIN" 2>/dev/null)" ]]; then
        if [[ -z "$other_pid" ]] || kill -0 "$other_pid" 2>/dev/null; then
            die "another run (pid ${other_pid:-starting}) holds $LOCK_DIR"
        fi
    fi
    log "removing stale lock left by pid ${other_pid:-unknown}"
    rm -rf -- "$LOCK_DIR"
    mkdir "$LOCK_DIR" || die "cannot create $LOCK_DIR"
fi
printf '%s\n' "$$" >"$LOCK_DIR/pid"

# new_tmp VAR: create a temporary file next to the CSV files (so that `mv`
# is an atomic rename) and store its path in VAR. Not called through $(...):
# a subshell would hide the path from the cleanup trap.
new_tmp() {
    local f
    f="$(mktemp "$OUT_DIR/.tmp.XXXXXX")"
    TMP_FILES+=("$f")
    printf -v "$1" '%s' "$f"
}

# --- Days to process --------------------------------------------------------

if [[ -s "$MARKER_FILE" ]]; then
    last_day="$(head -n 1 "$MARKER_FILE")"
    [[ "$last_day" =~ $DAY_RE ]] || die "marker $MARKER_FILE holds '$last_day', expected YYYY-MM-DD"
    first_day="$(jq -nr --arg d "$last_day" '($d + "T00:00:00Z" | fromdateiso8601) + 86400 | strftime("%Y-%m-%d")')"
else
    first_day="$START_DAY"
fi

yesterday="$(jq -nr --arg t "$TODAY" '
    (if $t == "" then (now | floor | . - (. % 86400)) else ($t + "T00:00:00Z" | fromdateiso8601) end)
    - 86400 | strftime("%Y-%m-%d")')"

if [[ "$first_day" > "$yesterday" ]]; then
    log "nothing to do: last processed day is ${last_day:-none}, yesterday is $yesterday"
    exit 0
fi

# --- Log files --------------------------------------------------------------

# Caddy rolls the log to "<name>-<timestamp>.log", then compresses it to
# "<name>-<timestamp>.log.gz" and removes the plain file. While both exist,
# the .gz is still being written: the plain file is read instead.
log_stem="${LOG_NAME%.log}"

# list_logs: fill `existing` with the readable log files, in a stable order.
list_logs() {
    local f
    local -a candidates
    shopt -s nullglob
    candidates=("$LOG_DIR/$LOG_NAME" "$LOG_DIR/$log_stem"-*.log "$LOG_DIR/$log_stem"-*.log.gz)
    shopt -u nullglob
    existing=()
    for f in "${candidates[@]}"; do
        [[ -e "$f" ]] || continue
        [[ "$f" == *.log.gz && -e "${f%.gz}" ]] && continue
        [[ -r "$f" ]] || die "cannot read $f (check its owner and mode)"
        existing+=("$f")
    done
    ((${#existing[@]})) || die "no access log found in $LOG_DIR (expected $LOG_NAME)"
}

dump_logs() {
    local f
    for f in "${existing[@]}"; do
        case "$f" in
            *.gz) gzip -dc -- "$f" ;;
            *) cat -- "$f" ;;
        esac
    done
}

# --- Extraction: one pass over the logs for the whole range ---------------

# Every output line starts with the quoted timestamp, so the rows of a day
# are the lines starting with "YYYY-MM-DD, and a plain byte sort orders them.
# Lines end with CRLF, as RFC 4180 asks.
#
# Every cell an attacker controls (path, ref, referring domain, method) is
# reduced to characters that cannot start a spreadsheet formula, so opening a
# file in Excel never runs anything.
JQ_FILTER='
    def strip_controls: explode | map(select(. >= 32 and . != 127)) | implode;
    def first_header($name):
        (.request.headers[$name] // null)
        | if type == "array" then (.[0] // "") elif type == "string" then . else "" end
        | tostring;
    def ref_param($query):
        [ $query | split("&")[] | select(startswith("ref=")) | .[4:] ]
        | (.[0] // "") | gsub("[^A-Za-z0-9._~-]"; "") | sub("^-+"; "") | .[0:64];
    def referer_domain:
        (capture("^[A-Za-z][A-Za-z0-9+.-]*://([^/?#@]*@)?(?<host>\\[[^\\]/?#]*\\]|[^/?#:@]+)").host // "")
        | ascii_downcase | gsub("[^a-z0-9.:\\[\\]-]"; "") | sub("^[.:-]+"; "") | rtrimstr(".") | .[0:253]
        # A site reached by its IP address (a local network page, for
        # instance): the address itself is not kept.
        | if test("^[0-9.]+$|^\\[|:") and . != "" then "adresse-ip" else . end;
    # Path only: no query, no scheme and host of an absolute-form request,
    # repeated slashes collapsed, always starting with "/".
    def clean_path:
        sub("^[A-Za-z][A-Za-z0-9+.-]*://[^/]*"; "") | strip_controls | gsub("//+"; "/")
        | if startswith("/") then . else "/" + . end | .[0:2000];
    def browser($ua):
        if $ua | test("edg(e|a|ios)?/") then "edge"
        elif $ua | test("opr/|opera|samsungbrowser|yabrowser|vivaldi|ucbrowser") then "autre"
        elif $ua | test("firefox/|fxios/") then "firefox"
        elif $ua | test("chrome/|crios/|chromium/") then "chrome"
        elif ($ua | test("safari/")) and ($ua | test("android") | not) then "safari"
        else "autre" end;
    def device($ua):
        if $ua | test("mobi|android|iphone|ipad|ipod|tablet|kindle|silk/") then "mobile"
        else "ordinateur" end;

    ($from + "T00:00:00Z" | fromdateiso8601) as $range_start
    | (($to + "T00:00:00Z" | fromdateiso8601) + 86400) as $range_end
    | fromjson?
    | select(type == "object" and (.ts | type) == "number" and (.request | type) == "object")
    | (.ts | floor) as $ts
    | select($ts >= $range_start and $ts < $range_end)
    | ((.request.uri // "") | tostring | split("?")) as $uri_parts
    | ($uri_parts[0] | clean_path) as $path
    | ($uri_parts[1:] | join("?")) as $query
    | select($path | test($excluded; "i") | not)
    | (first_header("User-Agent") | ascii_downcase) as $ua
    | [
        ($ts | strftime("%Y-%m-%dT%H:%M:%SZ")),
        ((.request.method // "") | tostring | gsub("[^A-Za-z]"; "") | .[0:16]),
        $path,
        ref_param($query),
        (first_header("Referer") | referer_domain),
        (.status // 0 | tonumber? // 0),
        browser($ua),
        device($ua),
        (if $ua == "" or ($ua | test($robots)) then 1 else 0 end)
      ]
    | @csv + "\r"
'

# The file list is read again after the pass: if Caddy rolled or compressed
# the log meanwhile, rows may be missing or doubled, so the pass is redone.
new_tmp rows_file
attempt=1
while :; do
    list_logs
    files_before="${existing[*]}"
    dump_logs | jq -R -r \
        --arg from "$first_day" \
        --arg to "$yesterday" \
        --arg robots "$ROBOT_PATTERN" \
        --arg excluded "$EXCLUDED_PATH_PATTERN" \
        "$JQ_FILTER" | LC_ALL=C sort -s -t, -k1,1 >"$rows_file"
    list_logs
    [[ "${existing[*]}" == "$files_before" ]] && break
    ((attempt < 3)) || die "the log was rolled during $attempt passes in a row, nothing written"
    log "the log was rolled during the pass, reading it again"
    attempt=$((attempt + 1))
done

# --- Append day by day ------------------------------------------------------

day="$first_day"
while :; do
    month="${day:0:7}"
    month_file="$OUT_DIR/$month.csv.gz"

    # grep -c reads the whole stream: an early exit (grep -q) would kill gzip
    # with SIGPIPE, fail the pipeline and append the day a second time. A
    # corrupt month file yields no match here and is caught by gzip -t below.
    already=0
    if [[ -s "$month_file" ]]; then
        already="$(gzip -dc -- "$month_file" 2>/dev/null | grep -c "^\"$day" || true)"
    fi
    if ((${already:-0} > 0)); then
        log "$day already in $(basename "$month_file"), skipped"
    else
        new_tmp day_rows
        grep "^\"$day" "$rows_file" >"$day_rows" || true
        count="$(wc -l <"$day_rows" | tr -d ' ')"

        if ((count > 0)); then
            new_tmp next_month
            if [[ -s "$month_file" ]]; then
                gzip -t -- "$month_file" || die "$month_file is not a valid gzip file, left untouched"
                cat -- "$month_file" >"$next_month"
                gzip -c -n <"$day_rows" >>"$next_month"
            else
                { printf '%s\r\n' "$CSV_HEADER"; cat -- "$day_rows"; } | gzip -c -n >"$next_month"
            fi
            chmod 640 "$next_month"
            mv -f -- "$next_month" "$month_file"
        fi
        log "$day: $count row(s) added to $(basename "$month_file")"
        rm -f -- "$day_rows"
    fi

    new_tmp marker_tmp
    printf '%s\n' "$day" >"$marker_tmp"
    mv -f -- "$marker_tmp" "$MARKER_FILE"

    [[ "$day" == "$yesterday" ]] && break
    day="$(jq -nr --arg d "$day" '($d + "T00:00:00Z" | fromdateiso8601) + 86400 | strftime("%Y-%m-%d")')"
done
