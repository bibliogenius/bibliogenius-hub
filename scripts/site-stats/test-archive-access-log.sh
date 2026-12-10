#!/usr/bin/env bash
# Local test of archive-access-log.sh against a sample log in Caddy's JSON
# access-log format. Runs on macOS and on Linux (GNU tools); needs bash, jq,
# gzip and python3. Touches nothing outside a temporary directory.
#
#   bash scripts/site-stats/test-archive-access-log.sh

set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
SCRIPT="$HERE/archive-access-log.sh"
WORK="$(mktemp -d)"
trap 'chmod -R u+rwx "$WORK" 2>/dev/null; rm -rf "$WORK"' EXIT

LOGS="$WORK/logs"
OUT="$WORK/out"
mkdir -p "$LOGS" "$OUT"

FAILURES=0
pass() { printf 'ok   %s\n' "$1"; }
fail() { printf 'FAIL %s\n' "$1"; FAILURES=$((FAILURES + 1)); }
check() { if eval "$2"; then pass "$1"; else fail "$1"; fi; }

# One Caddy access-log line. Arguments: epoch seconds (with decimals), method,
# uri, status, User-Agent ("" for none), Referer ("" for none).
entry() {
    jq -cn --argjson ts "$1" --arg m "$2" --arg uri "$3" --argjson st "$4" \
        --arg ua "$5" --arg ref "$6" '
        {level: "info", ts: $ts, logger: "http.log.access.log0", msg: "handled request",
         request: {proto: "HTTP/2.0", method: $m, host: "bibliogenius.org", uri: $uri,
                   headers: ({Accept: ["text/html"], "Accept-Language": ["fr-FR,fr;q=0.9"]}
                             + (if $ua == "" then {} else {"User-Agent": [$ua]} end)
                             + (if $ref == "" then {} else {Referer: [$ref]} end))},
         bytes_read: 0, user_id: "", duration: 0.0012, size: 5120, status: $st}'
}

epoch() { jq -nr --arg d "$1" '$d | sub("\\.[0-9]+Z$"; "Z") | fromdateiso8601'; }
# epoch with a fractional part, from "YYYY-MM-DDTHH:MM:SS" and ".fff"
ts() { printf '%s%s' "$(epoch "$1Z")" "$2"; }

UA_BOT='Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'
UA_IPHONE='Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1'
UA_FIREFOX='Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0'
UA_EDGE='Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0'
UA_ANDROID='Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36'
UA_MAC_SAFARI='Mozilla/5.0 (Macintosh; Intel Mac OS X 14_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15'

# --- Sample log -------------------------------------------------------------

# Rolled and gzip-compressed by Caddy: 3 to 5 December.
{
    entry "$(ts 2026-12-03T23:59:59 .900)" GET "/" 200 "$UA_FIREFOX" ""                       # before START_DAY
    entry "$(ts 2026-12-04T00:00:00 .500)" GET "/?ref=reddit" 200 "$UA_IPHONE" ""
    entry "$(ts 2026-12-04T10:15:00 .250)" GET "/?ref=" 200 "$UA_ANDROID" ""                   # ref cut at "="
    entry "$(ts 2026-12-04T11:00:00 .000)" GET "/fr/?utm_source=newsletter&ref=mastodon&email=someone%40example.org" 200 "$UA_FIREFOX" "https://www.example.com/path/secret-page?token=abc123#frag"
    entry "$(ts 2026-12-04T12:00:00 .000)" GET "/stats/2026-12.csv.gz" 200 "$UA_FIREFOX" ""    # must never be archived
    entry "$(ts 2026-12-04T12:30:00 .000)" GET "/invite?payload=SECRETPAYLOAD" 200 "$UA_IPHONE" ""  # must never be archived
    entry "$(ts 2026-12-04T23:59:59 .999)" HEAD "/a,b\"c d" 404 "$UA_BOT" ""                   # quote, comma, space
    entry "$(ts 2026-12-05T00:00:00 .001)" GET "/fr/guide/" 200 "$UA_EDGE" "https://bibliogenius.org/fr/?q=1"
    entry "$(ts 2026-12-05T08:00:00 .000)" GET "/en/" 304 "" "https://user:pw@evil.example:8443/x"  # empty UA, userinfo
    printf '%s\n' 'this is not json'
    printf '%s\n' '{"ts":"2026-12-05T09:00:00Z","request":{"uri":"/"}}'
} | gzip -c >"$LOGS/bibliogenius.org.access-2026-12-06T01-00-00.000.log.gz"

# Rolled, not compressed: 6 December has no line at all, 7 December has some.
{
    entry "$(ts 2026-12-07T09:00:00 .100)" GET "/downloads/" 200 "$UA_MAC_SAFARI" "https://news.ycombinator.com/"
    entry "$(ts 2026-12-07T09:00:01 .200)" GET "/img/logo.png" 200 "$UA_MAC_SAFARI" "https://bibliogenius.org/downloads/"
} >"$LOGS/bibliogenius.org.access-2026-12-07T12-00-00.000.log"

# Current log: the rest of 7 December, 8 December (today in the first runs),
# and 1 January 2027 (a new month).
{
    entry "$(ts 2026-12-07T23:59:59 .999)" GET "/de/" 200 "$UA_ANDROID" "android-app://com.google.android.gm/"
    entry "$(ts 2026-12-08T00:00:00 .000)" GET "/" 200 "$UA_FIREFOX" ""
    entry "$(ts 2027-01-01T10:00:00 .000)" GET "/es/?ref=bluesky" 200 "$UA_IPHONE" "https://bsky.app/profile/x"
} >"$LOGS/bibliogenius.org.access.log"

# Lines with an IP address, as an older log format or a misconfigured filter
# could write them: the script must not carry them over.
jq -c '.request.remote_ip = "203.0.113.7" | .request.client_ip = "203.0.113.7"
       | .request.headers["X-Forwarded-For"] = ["198.51.100.9"]' \
    <<<"$(entry "$(ts 2026-12-07T15:00:00 .000)" GET "/fr/" 200 "$UA_FIREFOX" "")" \
    >>"$LOGS/bibliogenius.org.access-2026-12-07T12-00-00.000.log"

run() {
    LOG_DIR="$LOGS" OUT_DIR="$OUT" START_DAY=2026-12-04 TODAY="$1" bash "$SCRIPT" 2>>"$WORK/stderr" \
        || { echo "archive script failed (TODAY=$1):"; cat "$WORK/stderr"; exit 1; }
}
rows_of() { gzip -dc "$OUT/$1.csv.gz" | grep -c "^\"$2" || true; }

# Independent count: lines of a given day in the logs, minus /stats and /invite.
expected_rows() {
    local start end
    start="$(epoch "$1T00:00:00Z")"
    end=$((start + 86400))
    { gzip -dc "$LOGS"/*.gz; cat "$LOGS"/*.log; } \
        | jq -R --argjson s "$start" --argjson e "$end" '
            fromjson? | select((.ts | type) == "number") | select((.ts | floor) >= $s and (.ts | floor) < $e)
            | select(.request.uri | test("^/(stats|invite)") | not)' \
        | grep -c '^{' || true
}

# --- Run 1: today = 6 December, so 4 and 5 December are archived -----------

run 2026-12-06
check "run 1 writes the marker 2026-12-05" '[[ "$(cat "$OUT/.last-day")" == 2026-12-05 ]]'
check "4 Dec: row count matches an independent jq count ($(expected_rows 2026-12-04))" \
    '[[ "$(rows_of 2026-12 2026-12-04)" == "$(expected_rows 2026-12-04)" ]]'
check "5 Dec: row count matches an independent jq count ($(expected_rows 2026-12-05))" \
    '[[ "$(rows_of 2026-12 2026-12-05)" == "$(expected_rows 2026-12-05)" ]]'
check "3 Dec (before START_DAY) is not archived" '[[ "$(rows_of 2026-12 2026-12-03)" == 0 ]]'

# --- Run 2: same day again, then catch-up of 6 and 7 December --------------

cp "$OUT/2026-12.csv.gz" "$WORK/after-run1.gz"
run 2026-12-06
check "rerun on the same day changes nothing" 'cmp -s "$OUT/2026-12.csv.gz" "$WORK/after-run1.gz"'

run 2026-12-08
check "catch-up moves the marker to 2026-12-07" '[[ "$(cat "$OUT/.last-day")" == 2026-12-07 ]]'
check "7 Dec: row count matches an independent jq count ($(expected_rows 2026-12-07))" \
    '[[ "$(rows_of 2026-12 2026-12-07)" == "$(expected_rows 2026-12-07)" ]]'
check "6 Dec (no line in the log) adds no row" '[[ "$(rows_of 2026-12 2026-12-06)" == 0 ]]'
check "8 Dec (today) is not archived yet" '[[ "$(rows_of 2026-12 2026-12-08)" == 0 ]]'

# --- Run 3: marker lost, every day replayed: no duplicate ------------------

cp "$OUT/2026-12.csv.gz" "$WORK/after-run2.gz"
rm "$OUT/.last-day"
run 2026-12-08
check "lost marker: replay adds no duplicate" 'cmp -s "$OUT/2026-12.csv.gz" "$WORK/after-run2.gz"'

# --- Run 4: new month -------------------------------------------------------

run 2027-01-02
check "new month file 2027-01.csv.gz is created" '[[ -s "$OUT/2027-01.csv.gz" ]]'
check "1 Jan: one row" '[[ "$(rows_of 2027-01 2027-01-01)" == 1 ]]'
check "8 Dec is archived once its day is over" \
    '[[ "$(rows_of 2026-12 2026-12-08)" == "$(expected_rows 2026-12-08)" ]]'
check "marker reaches 2027-01-01" '[[ "$(cat "$OUT/.last-day")" == 2027-01-01 ]]'

# --- Content checks -----------------------------------------------------------

ALL="$WORK/all.csv"
gzip -dc "$OUT"/*.csv.gz >"$ALL"

check "December file holds several gzip members" \
    '[[ "$(python3 -c "import sys,zlib
data=open(sys.argv[1],\"rb\").read(); n=0
while data:
    d=zlib.decompressobj(31); d.decompress(data); data=d.unused_data; n+=1
print(n)" "$OUT/2026-12.csv.gz")" -ge 3 ]]'

for needle in 203.0.113.7 198.51.100.9 Mozilla Googlebot Gecko AppleWebKit utm_source newsletter email someone \
    token abc123 secret-page frag 'user:pw' SECRETPAYLOAD /stats /invite 'q=1' com.google.android.gm/ profile; do
    check "no '$needle' in the output" '! grep -q -F -- "$needle" "$ALL"'
done
check "no IPv4 address in the output" '! grep -Eq "(^|[^0-9])[0-9]{1,3}(\.[0-9]{1,3}){3}([^0-9]|$)" "$ALL"'
check "every line ends with CRLF" '! grep -qv $'"'"'\r$'"'"' "$ALL"'

python3 - "$OUT" >"$WORK/py.out" <<'PY' || fail "python reader raised an error"
import csv, gzip, io, sys, os
out = sys.argv[1]
expected_header = ["horodatage", "methode", "chemin", "ref", "referent_domaine",
                   "statut", "navigateur", "appareil", "robot"]
rows = {}
for name in ("2026-12.csv.gz", "2027-01.csv.gz"):
    with gzip.open(os.path.join(out, name), "rt", encoding="utf-8", newline="") as fh:
        reader = list(csv.reader(fh))
    assert reader[0] == expected_header, reader[0]
    assert all(r != expected_header for r in reader[1:]), "header repeated inside " + name
    assert all(len(r) == 9 for r in reader), "row with a wrong column count in " + name
    for r in reader[1:]:
        rows[r[0]] = r

def row(ts):
    return dict(zip(expected_header, rows[ts]))

r = row("2026-12-04T00:00:00Z")
assert (r["chemin"], r["ref"], r["referent_domaine"], r["navigateur"], r["appareil"], r["robot"]) == \
    ("/", "reddit", "", "safari", "mobile", "0"), r
r = row("2026-12-04T10:15:00Z")
assert (r["ref"], r["navigateur"], r["appareil"]) == ("", "chrome", "mobile"), r
r = row("2026-12-04T11:00:00Z")
assert (r["chemin"], r["ref"], r["referent_domaine"], r["navigateur"], r["appareil"]) == \
    ("/fr/", "mastodon", "www.example.com", "firefox", "ordinateur"), r
r = row("2026-12-04T23:59:59Z")
assert (r["methode"], r["chemin"], r["statut"], r["robot"]) == ("HEAD", '/a,b"c d', "404", "1"), r
r = row("2026-12-05T00:00:00Z")
assert (r["referent_domaine"], r["navigateur"]) == ("bibliogenius.org", "edge"), r
r = row("2026-12-05T08:00:00Z")
assert (r["referent_domaine"], r["navigateur"], r["robot"], r["statut"]) == ("evil.example", "autre", "1", "304"), r
r = row("2026-12-07T09:00:00Z")
assert (r["navigateur"], r["appareil"], r["referent_domaine"]) == ("safari", "ordinateur", "news.ycombinator.com"), r
r = row("2026-12-07T23:59:59Z")
assert r["referent_domaine"] == "com.google.android.gm", r
r = row("2027-01-01T10:00:00Z")
assert (r["ref"], r["referent_domaine"]) == ("bluesky", "bsky.app"), r

try:
    import pandas as pd
except ImportError:
    print("pandas: not installed, skipped")
else:
    df = pd.read_csv(os.path.join(out, "2026-12.csv.gz"), compression="gzip")
    assert list(df.columns) == expected_header
    assert len(df) == len([k for k in rows if k.startswith("2026-12")]), len(df)
    print("pandas: %d rows read in one go" % len(df))
print("python: %d rows checked" % len(rows))
PY
cat "$WORK/py.out"
check "python csv/gzip reader accepts the files" 'grep -q "^python:" "$WORK/py.out"'

# --- Hostile or unusual lines (audit cases) ------------------------------------

H_LOGS="$WORK/h-logs"; H_OUT="$WORK/h-out"; mkdir -p "$H_LOGS" "$H_OUT"
{
    entry "$(ts 2026-12-05T01:00:00 .000)" GET "/éééééééé?tok=SECRETTOK&ref=x" 200 "$UA_FIREFOX" ""
    entry "$(ts 2026-12-05T01:00:01 .000)" GET "/?ref=%3DHYPERLINK(1)" 200 "$UA_FIREFOX" "http://=cmd|'/C calc'!A0/"
    entry "$(ts 2026-12-05T01:00:02 .000)" "+1+cmd|'" "/?ref=-@SUM(1)" 200 "$UA_FIREFOX" "http://-x.example/"
    entry "$(ts 2026-12-05T01:00:03 .000)" GET "/invite.html?payload=PAYLOADA" 200 "$UA_FIREFOX" ""
    entry "$(ts 2026-12-05T01:00:04 .000)" GET "/en/invite.html" 200 "$UA_FIREFOX" ""
    entry "$(ts 2026-12-05T01:00:05 .000)" GET "//invite?payload=PAYLOADB" 200 "$UA_FIREFOX" ""
    entry "$(ts 2026-12-05T01:00:06 .000)" GET "http://evil.com/secret-abs?x=1" 200 "$UA_FIREFOX" ""
    entry "$(ts 2026-12-05T01:00:07 .000)" GET "/fr/" 200 "$UA_FIREFOX" "http://192.168.1.23:8000/x"
    entry "$(ts 2026-12-05T01:00:08 .000)" GET "/fr/" 200 "$UA_FIREFOX" "http://[2001:db8::1]/x"
} >"$WORK/hostile.jsonl"
# A rolled file caught while Caddy compresses it: both the plain file and its
# .gz exist; it must be read once.
cp "$WORK/hostile.jsonl" "$H_LOGS/bibliogenius.org.access-2026-12-06T00-00-00.000.log"
gzip -c "$WORK/hostile.jsonl" >"$H_LOGS/bibliogenius.org.access-2026-12-06T00-00-00.000.log.gz"
: >"$H_LOGS/bibliogenius.org.access.log"
LOG_DIR="$H_LOGS" OUT_DIR="$H_OUT" START_DAY=2026-12-05 TODAY=2026-12-06 bash "$SCRIPT" 2>/dev/null \
    || fail "hostile log: the script failed"
H_CSV="$WORK/h.csv"; gzip -dc "$H_OUT/2026-12.csv.gz" >"$H_CSV"
check "hostile log: plain and .gz copies of a rolled file read once (6 rows)" \
    '[[ "$(grep -c "^\"2026-12-05" "$H_CSV")" == 6 ]]'
for needle in SECRETTOK tok= PAYLOADA PAYLOADB invite evil.com 192.168 2001:db8 HYPERLINK\( "|"; do
    check "hostile log: no '$needle' in the output" '! grep -q -F -- "$needle" "$H_CSV"'
done
check "hostile log: no cell starts with = + - @" '! grep -Eq "(^|,)\"?[=+@-]" "$H_CSV"'
check "hostile log: UTF-8 path cut at '?', ref kept" 'grep -q "\"/éééééééé\",\"x\"" "$H_CSV"'
check "hostile log: absolute-form request keeps the path only" 'grep -q "\"/secret-abs\"" "$H_CSV"'
check "hostile log: IP referrers become adresse-ip" '[[ "$(grep -c "\"adresse-ip\"" "$H_CSV")" == 2 ]]'

# --- Large month: replay after a lost marker adds no duplicate -------------------
# (the presence check once exited early, gzip got SIGPIPE and the day was
# appended again; it shows only past 64 KiB of data after the match)

B_LOGS="$WORK/b-logs"; B_OUT="$WORK/b-out"; mkdir -p "$B_LOGS" "$B_OUT"
line_template="$(entry 0 GET "/fr/guide/some/long/path/for/volume" 200 "$UA_FIREFOX" "https://www.example.com/")"
start="$(epoch 2026-12-04T00:00:00Z)"
jq -c --argjson s "$start" '. as $t | range(0; 3) as $d | range(0; 3000) as $i | $t | .ts = ($s + $d * 86400 + $i * 20 + 0.5)' \
    <<<"$line_template" >"$B_LOGS/bibliogenius.org.access.log"
LOG_DIR="$B_LOGS" OUT_DIR="$B_OUT" START_DAY=2026-12-04 TODAY=2026-12-07 bash "$SCRIPT" 2>/dev/null
cp "$B_OUT/2026-12.csv.gz" "$WORK/b-before.gz"
rm "$B_OUT/.last-day"
LOG_DIR="$B_LOGS" OUT_DIR="$B_OUT" START_DAY=2026-12-04 TODAY=2026-12-07 bash "$SCRIPT" 2>/dev/null
check "large month (9000 rows): lost marker, replay adds no duplicate" 'cmp -s "$B_OUT/2026-12.csv.gz" "$WORK/b-before.gz"'
check "large month: 9000 rows plus the header" '[[ "$(gzip -dc "$B_OUT/2026-12.csv.gz" | wc -l | tr -d " ")" == 9001 ]]'

# --- Robot list in LISEZMOI.txt matches the script ----------------------------

script_list="$(grep '^ROBOT_PATTERN=' "$SCRIPT" | cut -d"'" -f2 | tr '|' '\n' | sort)"
readme_list="$(awk '/^Détection des robots/{f=1} /^Limites/{f=0} f' "$HERE/LISEZMOI.txt" \
    | grep '^  [a-z]' | tr ',' '\n' | tr -d ' ' | grep -v '^$' | sort)"
check "robot list in LISEZMOI.txt matches ROBOT_PATTERN" '[[ "$script_list" == "$readme_list" ]]'

# --- Failure modes --------------------------------------------------------------

EMPTY_LOGS="$WORK/empty-logs"; EMPTY_OUT="$WORK/empty-out"; mkdir -p "$EMPTY_LOGS" "$EMPTY_OUT"
if LOG_DIR="$EMPTY_LOGS" OUT_DIR="$EMPTY_OUT" TODAY=2026-12-06 bash "$SCRIPT" 2>/dev/null; then
    fail "no log file: the script must fail"
else
    check "no log file: fails without writing a marker" '[[ ! -e "$EMPTY_OUT/.last-day" ]]'
fi

: >"$EMPTY_LOGS/bibliogenius.org.access.log"
check "empty log: succeeds" 'LOG_DIR="$EMPTY_LOGS" OUT_DIR="$EMPTY_OUT" TODAY=2026-12-06 bash "$SCRIPT" 2>/dev/null'
check "empty log: no CSV file, marker moved" \
    '[[ -z "$(ls "$EMPTY_OUT"/*.csv.gz 2>/dev/null)" && "$(cat "$EMPTY_OUT/.last-day")" == 2026-12-05 ]]'

if [[ "$(id -u)" != 0 ]]; then
    UNREAD_OUT="$WORK/unread-out"; mkdir -p "$UNREAD_OUT"
    chmod 000 "$LOGS/bibliogenius.org.access-2026-12-07T12-00-00.000.log"
    if LOG_DIR="$LOGS" OUT_DIR="$UNREAD_OUT" TODAY=2026-12-08 bash "$SCRIPT" 2>/dev/null; then
        fail "unreadable rolled log: the script must fail"
    else
        check "unreadable rolled log: fails without writing a marker" '[[ ! -e "$UNREAD_OUT/.last-day" ]]'
    fi
    chmod 644 "$LOGS/bibliogenius.org.access-2026-12-07T12-00-00.000.log"
else
    echo "skip unreadable-file case (running as root)"
fi

if OUT_DIR="$WORK/does-not-exist" LOG_DIR="$LOGS" bash "$SCRIPT" 2>/dev/null; then
    fail "missing output directory: the script must fail"
else
    pass "missing output directory: fails"
fi

CORRUPT_OUT="$WORK/corrupt-out"; mkdir -p "$CORRUPT_OUT"
printf 'not gzip' >"$CORRUPT_OUT/2026-12.csv.gz"
if LOG_DIR="$LOGS" OUT_DIR="$CORRUPT_OUT" START_DAY=2026-12-04 TODAY=2026-12-06 bash "$SCRIPT" 2>/dev/null; then
    fail "corrupt month file: the script must fail"
else
    check "corrupt month file: left untouched, no marker" \
        '[[ "$(cat "$CORRUPT_OUT/2026-12.csv.gz")" == "not gzip" && ! -e "$CORRUPT_OUT/.last-day" ]]'
fi

check "no temporary file or lock left behind" '[[ -z "$(ls -A "$OUT" | grep -v -e "\.csv\.gz$" -e "^\.last-day$")" ]]'

echo
if ((FAILURES)); then
    echo "$FAILURES check(s) failed. Script stderr:"
    cat "$WORK/stderr"
    exit 1
fi
echo "All checks passed."
