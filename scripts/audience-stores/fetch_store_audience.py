"""Collect the store audience figures (Google Play, App Store) on the
maintainer's Mac and write them as aggregates in the long format of the
analyst's CSV, for `app:audience:import` on the hub.

Runs on the Mac only: no store credential ever reaches the server. Python
standard library only; the App Store token is signed by the system
`openssl`, so this script never reads the private key itself.

Credentials are read at run time and kept in memory:
- Google: the maintainer's own account, through gcloud's application
  default credentials (`make audience-login`, read-only Cloud Storage scope).
- Apple: an App Store Connect API key whose key id, issuer id and .p8 path
  sit in the macOS Keychain (bg-asc-analytics-*).
They are never written to a file, the output, or an error message.

Usage (see the Makefile targets audience-*):
    python3 -I fetch_store_audience.py fetch --out DIR [--only google_play|app_store] [--play-months N]
    python3 -I fetch_store_audience.py apple-request
"""
import argparse
import base64
import csv
import datetime as dt
import gzip
import hashlib
import io
import json
import os
import re
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

COLS = ["date_debut", "date_fin", "granularite", "source", "plateforme", "metrique",
        "dimension", "valeur_dimension", "valeur", "unite", "fichier_source", "note"]

PLAY_PACKAGE = os.environ.get("PLAY_PACKAGE", "com.bibliogenius.app")
APPLE_BUNDLE_ID = os.environ.get("APPLE_BUNDLE_ID", "com.federico.bibliogenius")
HTTP_TIMEOUT = 60

KEYCHAIN_READ = {"key_id": "bg-asc-analytics-key-id", "issuer": "bg-asc-analytics-issuer-id",
                 "key_path": "bg-asc-analytics-key-path"}
# Creating a report request needs the Admin role: a temporary key, revoked
# right after `make audience-apple-request`. Same team, same issuer id.
KEYCHAIN_ADMIN = {"key_id": "bg-asc-analytics-admin-key-id", "issuer": "bg-asc-analytics-issuer-id",
                  "key_path": "bg-asc-analytics-admin-key-path"}


class Failure(Exception):
    """A message safe to print: never a credential, token, bucket or path."""


# ---------------------------------------------------------------- common

def number(text):
    """Store cell -> canonical dot-decimal string, None when empty or masked."""
    t = (text or "").strip()
    if t in ("", "-"):
        return None
    try:
        v = float(t)
    except ValueError:
        return None
    if v < 0 or v != v or v == float("inf"):
        return None
    return str(int(v)) if v == int(v) else f"{round(v, 4):.4f}".rstrip("0").rstrip(".")


def figure(source, day, metric, value, unit, file, note="", dimension="", dimension_value="TOTAL"):
    return {"date_debut": day, "date_fin": day, "granularite": "jour", "source": source,
            "plateforme": "android" if source == "google_play" else "ios_ipados_macos",
            "metrique": metric, "dimension": dimension, "valeur_dimension": dimension_value,
            "valeur": value, "unite": unit, "fichier_source": file, "note": note}


def iso_day(text):
    """Report date (YYYY-MM-DD, or YYYYMMDD) -> YYYY-MM-DD, None if not a date."""
    t = (text or "").strip()
    for fmt in ("%Y-%m-%d", "%Y%m%d"):
        try:
            return dt.datetime.strptime(t, fmt).strftime("%Y-%m-%d")
        except ValueError:
            pass
    return None


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    """urllib forwards every header, Authorization included, to a redirect
    target on any host: credentialed calls never follow redirects."""

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


_OPENER = urllib.request.build_opener(_NoRedirect)


def http(url, headers=None, data=None, method=None):
    req = urllib.request.Request(url, data=data, headers=headers or {}, method=method)
    with _OPENER.open(req, timeout=HTTP_TIMEOUT) as resp:
        return resp.read()


def safe_text(text):
    """Store-provided labels go into a CSV opened in spreadsheets: no
    leading formula character."""
    return (text or "").strip().lstrip("=+-@").strip()


def decode_report(raw):
    """Play reports are UTF-16 (with BOM); Apple's are UTF-8."""
    if raw.startswith((b"\xff\xfe", b"\xfe\xff")):
        return raw.decode("utf-16")
    if raw.startswith(b"\xef\xbb\xbf"):
        return raw.decode("utf-8-sig")
    if b"\x00" in raw[:200]:
        return raw.decode("utf-16-le")
    return raw.decode("utf-8")


def table(text):
    """Header (lower-cased, trimmed) and rows of a CSV or TSV report."""
    first = text.split("\n", 1)[0]
    delimiter = "\t" if first.count("\t") > first.count(",") else ","
    reader = csv.reader(io.StringIO(text), delimiter=delimiter)
    header = [h.strip().lower() for h in next(reader, [])]
    return header, [r for r in reader if any(c.strip() for c in r)]


# ---------------------------------------------------------------- Google Play

# Columns of the monthly bulk reports, matched by name (lower case).
# Only columns whose definition matches a code of the analyst's extract are
# mapped. The others are listed at the end of the run, to be decided by
# comparing with the console, never guessed.
PLAY_INSTALLS = {
    "daily device installs": ("play_acquisitions_appareils", "appareils"),
    "daily device uninstalls": ("play_pertes_appareils", "appareils"),
    "daily user uninstalls": ("play_perte_utilisateurs", "utilisateurs"),
    "install events": ("play_evenements_installation", "evenements"),
    "update events": ("play_mises_a_jour", "evenements"),
    "uninstall events": ("play_desinstallations", "evenements"),
}
PLAY_STORE_PERFORMANCE = {
    "store listing visitors": ("play_visiteurs_fiche", "visiteurs"),
    "store listing acquisitions": ("play_acquisitions_utilisateurs", "utilisateurs"),
}
# Dimension columns: never a measure.
PLAY_KEYS = {"date", "package name", "country", "traffic source", "search term", "utm source", "utm campaign"}

SUM_NOTE = "somme des pays du rapport"
SOURCE_NOTE = "somme des termes de recherche et campagnes UTM de la source"


def parse_play_report(text, object_name, mapping, unmapped):
    """One Play bulk report -> figures. The overview file gives totals; the
    country file gives one figure per country, and the total when the
    report has no overview; the traffic_source file one per source."""
    header, rows = table(text)
    if "date" not in header:
        raise Failure(f"Google Play: {object_name} has no Date column")
    col = {name: i for i, name in enumerate(header)}
    for name in header:
        if name not in PLAY_KEYS and name not in mapping:
            unmapped.add(f"{object_name.split('/')[1]}: {name}")

    by_country = "country" in col
    by_source = "traffic source" in col
    sums = {}
    for r in rows:
        day = iso_day(r[col["date"]] if col["date"] < len(r) else "")
        if day is None:
            continue
        if by_source:
            dim, value = "source_acquisition", safe_text(r[col["traffic source"]])
        elif by_country:
            dim, value = "pays", safe_text(r[col["country"]])
        else:
            dim, value = "", "TOTAL"
        if not value:
            continue
        for name, (metric, unit) in mapping.items():
            if name not in col or col[name] >= len(r):
                continue
            v = number(r[col[name]])
            if v is None:
                continue
            for d, dv in ([(dim, value)] + ([("", "TOTAL")] if by_country and not by_source else [])):
                key = (day, metric, unit, d, dv)
                sums[key] = sums.get(key, 0.0) + float(v)

    figures = []
    for (day, metric, unit, d, dv), total in sums.items():
        note = SOURCE_NOTE if by_source else (SUM_NOTE if by_country and d == "" else "")
        figures.append(figure("google_play", day, metric, number(str(total)), unit, object_name,
                              note=note, dimension=d, dimension_value=dv))
    return figures


def play_months(today, count):
    y, m = today.year, today.month
    out = []
    for _ in range(count):
        out.append(f"{y:04d}{m:02d}")
        y, m = (y, m - 1) if m > 1 else (y - 1, 12)
    return sorted(out)


def google_token():
    try:
        res = subprocess.run(["gcloud", "auth", "application-default", "print-access-token"],
                             capture_output=True, text=True, timeout=60)
    except (OSError, subprocess.TimeoutExpired):
        raise Failure("Google: gcloud is not available. Install the Google Cloud CLI, then run: make audience-login")
    token = res.stdout.strip()
    if res.returncode != 0 or not token:
        raise Failure("Google: no valid login (expired or never done). Run: make audience-login")
    return token


def bucket_name():
    uri = os.environ.get("PLAY_REPORTS_BUCKET", "").strip()
    m = re.match(r"^(?:gs://)?([a-z0-9][a-z0-9_.-]{2,62})/?.*$", uri)
    if not m:
        raise Failure("Google: PLAY_REPORTS_BUCKET is not set in Makefile.local (Play Console, "
                      "Download reports, Copy Cloud Storage URI)")
    return m.group(1)


def gcs(url, token):
    try:
        return http(url, {"Authorization": f"Bearer {token}"})
    except urllib.error.HTTPError as e:
        if e.code == 401:
            raise Failure("Google: login expired. Run: make audience-login")
        if e.code == 403:
            raise Failure("Google: this account cannot read the reports bucket (Play Console permission "
                          "'View app information and download bulk reports', for all apps), "
                          "or the login lacks the read-only storage scope (make audience-login)")
        raise Failure(f"Google: Cloud Storage answered HTTP {e.code}")
    except urllib.error.URLError:
        raise Failure("Google: Cloud Storage is unreachable (network)")


def fetch_play(months, unmapped, log):
    token = google_token()
    bucket = urllib.parse.quote(bucket_name(), safe="")
    reports = [("stats/installs/installs_", PLAY_INSTALLS), ("stats/store_performance/store_performance_", PLAY_STORE_PERFORMANCE)]
    figures = []
    for month in months:
        for prefix, mapping in reports:
            names = []
            page = None
            while True:
                query = {"prefix": f"{prefix}{PLAY_PACKAGE}_{month}", "fields": "items(name),nextPageToken"}
                if page:
                    query["pageToken"] = page
                listing = json.loads(gcs(f"https://storage.googleapis.com/storage/v1/b/{bucket}/o?"
                                         + urllib.parse.urlencode(query), token))
                names += [o["name"] for o in listing.get("items", [])]
                page = listing.get("nextPageToken")
                if not page:
                    break
            wanted = [n for n in names if n.endswith(("_overview.csv", "_country.csv", "_traffic_source.csv"))]
            skipped = sorted(set(names) - set(wanted))
            if skipped:
                log(f"  google_play {month}: not read: {', '.join(n.rsplit('/', 1)[-1] for n in skipped)}")
            has_overview = any(n.endswith("_overview.csv") for n in wanted)
            for name in sorted(wanted):
                raw = gcs(f"https://storage.googleapis.com/storage/v1/b/{bucket}/o/"
                          f"{urllib.parse.quote(name, safe='')}?alt=media", token)
                found = parse_play_report(decode_report(raw), name, mapping, unmapped)
                if has_overview and name.endswith("_country.csv"):
                    # The overview file is the reference total.
                    found = [f for f in found if f["dimension"] != ""]
                figures += found
    return figures


# ---------------------------------------------------------------- App Store

ASC = "https://api.appstoreconnect.apple.com"

# Report kinds, matched on the report name (Apple's names may vary slightly).
def report_kind(name):
    n = name.lower()
    if "standard" in n and "download" in n:
        return "downloads"
    if "standard" in n and "discovery" in n:
        return "discovery"
    if "standard" in n and "installation" in n and "deletion" in n:
        return "installs"
    if "standard" in n and "session" in n:
        return "sessions"
    if n == "app crashes":
        return "crashes"
    if "opt-in" in n or "opt in" in n:
        return "optin"
    return None


# Columns that are dimensions or labels, never measures.
APPLE_KEYS = {"date", "app name", "app apple identifier", "download type", "app version", "device",
              "platform version", "source type", "page type", "pre-order", "territory", "event",
              "engagement type", "app download date", "source info", "campaign", "page title"}

APPLE_TYPES = {
    "downloads": ("download type", "counts", {
        "first-time download": ("apple_premiers_telechargements", "telechargements", ""),
        "redownload": ("apple_retelechargements", "telechargements", ""),
        "manual update": ("apple_mises_a_jour", "installations", "mises a jour manuelles et automatiques"),
        "auto-update": ("apple_mises_a_jour", "installations", "mises a jour manuelles et automatiques"),
        "restore": None,  # excluded, as in App Store Connect's own figures
    }),
    "discovery": ("event", "counts", {
        "impression": ("apple_impressions", "impressions", ""),
        "page view": ("apple_vues_page_produit", "vues", ""),
    }),
    "installs": ("event", "counts", {
        "install": ("apple_installations", "installations", "utilisateurs consentants seulement"),
        "delete": ("apple_suppressions", "suppressions", "utilisateurs consentants seulement"),
    }),
}
APPLE_MEASURES = {
    "sessions": {"sessions": ("apple_sessions", "sessions", "utilisateurs consentants seulement"),
                 "total session duration": ("apple_duree_sessions", "secondes", "utilisateurs consentants seulement")},
    "crashes": {"crashes": ("apple_plantages", "plantages", "utilisateurs consentants seulement")},
}
# Per-row unique counts cannot be added up across rows: not used.
APPLE_NOT_ADDITIVE = {"unique counts", "unique devices"}
OPTIN_NOTE = "Users Opting-In / Downloading Users x 100"
SUM_ROWS_NOTE = "somme des lignes du rapport ; Apple omet une ligne sous 5 utilisateurs"


def parse_apple_report(kind, texts, label, unmapped):
    """All segments of one report instance -> {date: [figures]}, totals
    and per device. Segments are parts of one instance: summed together."""
    tables = [table(t) for t in texts]

    sums = {}  # (day, metric, unit, note, device) -> total
    optin = {}  # day -> [downloading, opting in]

    def add(day, metric, unit, note, value, device):
        for dv in ("TOTAL", device or None):
            if dv:
                key = (day, metric, unit, note, dv)
                sums[key] = sums.get(key, 0.0) + value

    if kind == "optin":
        measures = {"downloading users", "users opting-in"}
    elif kind in APPLE_TYPES:
        measures = {APPLE_TYPES[kind][1]}
    else:
        measures = set(APPLE_MEASURES[kind])
    rows = []
    for header, part in tables:
        if "date" not in header:
            raise Failure(f"App Store: {label} has no Date column")
        for name in header:
            if name not in APPLE_KEYS and name not in measures and name not in APPLE_NOT_ADDITIVE:
                unmapped.add(f"{label.split(' (')[0]}: column {name}")
        col = {name: i for i, name in enumerate(header)}
        rows += [{name: (r[i].strip() if i < len(r) else "") for name, i in col.items()} for r in part]

    def cell(r, name):
        return r.get(name, "")

    for r in rows:
        day = iso_day(cell(r, "date"))
        if day is None:
            continue
        device = safe_text(cell(r, "device"))
        if kind == "optin":
            d, o = number(cell(r, "downloading users")), number(cell(r, "users opting-in"))
            if d is not None and o is not None:
                acc = optin.setdefault(day, [0.0, 0.0])
                acc[0] += float(d)
                acc[1] += float(o)
        elif kind in APPLE_TYPES:
            type_col, measure, types = APPLE_TYPES[kind]
            kind_value = cell(r, type_col).lower()
            v = number(cell(r, measure))
            if v is None:
                continue
            if kind_value not in types:
                unmapped.add(f"{label.split(' (')[0]}: {type_col} '{kind_value}'")
                continue
            if types[kind_value] is None:
                continue
            metric, unit, note = types[kind_value]
            add(day, metric, unit, "; ".join(x for x in (note, SUM_ROWS_NOTE) if x), float(v), device)
        else:
            for name, (metric, unit, note) in APPLE_MEASURES[kind].items():
                v = number(cell(r, name))
                if v is not None:
                    add(day, metric, unit, f"{note} ; {SUM_ROWS_NOTE}", float(v), device)

    by_day = {}
    for (day, metric, unit, note, dv), total in sums.items():
        by_day.setdefault(day, []).append(figure(
            "app_store", day, metric, number(str(total)), unit, label, note=note,
            dimension="" if dv == "TOTAL" else "appareil", dimension_value=dv))
    for day, (downloading, opting) in optin.items():
        if downloading > 0:
            by_day.setdefault(day, []).append(figure(
                "app_store", day, "apple_taux_accord_partage", number(str(round(opting / downloading * 100, 2))),
                "pourcent", label, note=OPTIN_NOTE))
    return by_day


def latest_per_day(instances):
    """Apple: a newer instance overwrites the days it covers; never add
    two instances together. instances: [(processing_date, {day: figures})]."""
    chosen = {}
    for processing, by_day in sorted(instances, key=lambda x: x[0]):
        for day, figures in by_day.items():
            chosen[day] = figures
    return [f for day in sorted(chosen) for f in chosen[day]]


def b64url(data):
    return base64.urlsafe_b64encode(data).rstrip(b"=").decode()


def der_to_raw(der):
    """openssl's DER ECDSA signature -> the 64-byte R||S that JWS ES256 wants."""
    if len(der) < 8 or der[0] != 0x30:
        raise Failure("App Store: unexpected signature from openssl")
    i = 2 if der[1] < 0x80 else 2 + (der[1] & 0x7F)
    parts = []
    for _ in range(2):
        if der[i] != 0x02:
            raise Failure("App Store: unexpected signature from openssl")
        n = der[i + 1]
        value = der[i + 2:i + 2 + n].lstrip(b"\x00")
        if len(value) > 32:
            raise Failure("App Store: unexpected signature from openssl")
        parts.append(value.rjust(32, b"\x00"))
        i += 2 + n
    return parts[0] + parts[1]


def keychain(service):
    try:
        res = subprocess.run(["security", "find-generic-password", "-s", service, "-w"],
                             capture_output=True, text=True, timeout=30)
    except (OSError, subprocess.TimeoutExpired):
        raise Failure(f"App Store: cannot read the Keychain entry {service}")
    value = res.stdout.strip()
    if res.returncode != 0 or not value:
        raise Failure(f"App Store: Keychain entry {service} not found (see INSTALLATION.md, App Store key)")
    return value


class AppStore:
    """App Store Connect API client. Tokens live 15 minutes at most
    (Apple refuses more than 20) and are renewed before they expire."""

    def __init__(self, entries):
        self._creds = {k: keychain(v) for k, v in entries.items()}
        self._token, self._expires = None, 0

    def _jwt(self):
        now = int(time.time())
        if self._token and now < self._expires - 60:
            return self._token
        header = b64url(json.dumps({"alg": "ES256", "kid": self._creds["key_id"], "typ": "JWT"}).encode())
        payload = b64url(json.dumps({"iss": self._creds["issuer"], "iat": now, "exp": now + 900,
                                     "aud": "appstoreconnect-v1"}).encode())
        signing_input = f"{header}.{payload}".encode()
        # The key file is handed to openssl as an open descriptor: its path
        # never shows on a command line (ps), and Python never reads it.
        try:
            key_fd = os.open(self._creds["key_path"], os.O_RDONLY)
        except OSError:
            raise Failure("App Store: cannot open the .p8 key named in the Keychain")
        try:
            res = subprocess.run(["openssl", "dgst", "-sha256", "-sign", f"/dev/fd/{key_fd}"],
                                 input=signing_input, capture_output=True, timeout=30, pass_fds=(key_fd,))
        except (OSError, subprocess.TimeoutExpired):
            raise Failure("App Store: openssl is not available to sign the token")
        finally:
            os.close(key_fd)
        if res.returncode != 0:
            raise Failure("App Store: openssl could not sign with the .p8 key named in the Keychain")
        self._token, self._expires = f"{signing_input.decode()}.{b64url(der_to_raw(res.stdout))}", now + 900
        return self._token

    def call(self, path_or_url, params=None, body=None, method=None):
        url = path_or_url if path_or_url.startswith("https://") else ASC + path_or_url
        if not url.startswith(ASC + "/"):
            raise Failure("App Store: unexpected API address")
        if params:
            url += "?" + urllib.parse.urlencode(params)
        headers = {"Authorization": f"Bearer {self._jwt()}"}
        data = None
        if body is not None:
            headers["Content-Type"] = "application/json"
            data = json.dumps(body).encode()
        try:
            raw = http(url, headers, data, method)
        except urllib.error.HTTPError as e:
            detail = ""
            try:
                err = json.loads(e.read() or b"{}").get("errors", [{}])[0]
                detail = f": {err.get('code', '')} {err.get('title', '')}".rstrip()
            except (ValueError, AttributeError, IndexError):
                pass
            if e.code == 401:
                raise Failure("App Store: the key was refused (revoked, or wrong Keychain values)")
            if e.code == 403:
                raise Failure(f"App Store: the key's role does not allow this request{detail}")
            raise Failure(f"App Store: API answered HTTP {e.code}{detail}")
        except urllib.error.URLError:
            raise Failure("App Store: the API is unreachable (network)")
        return json.loads(raw) if raw else {}

    def pages(self, path, params=None):
        doc = self.call(path, params)
        while True:
            yield from doc.get("data", [])
            nxt = doc.get("links", {}).get("next")
            if not nxt:
                return
            doc = self.call(nxt)

    def app_id(self):
        forced = os.environ.get("APPLE_APP_ID", "").strip()
        if forced:
            return forced
        apps = list(self.pages("/v1/apps", {"filter[bundleId]": APPLE_BUNDLE_ID, "fields[apps]": "bundleId"}))
        if not apps:
            raise Failure(f"App Store: no app with bundle id {APPLE_BUNDLE_ID} visible to this key")
        return apps[0]["id"]

    def requests(self, app):
        return list(self.pages(f"/v1/apps/{app}/analyticsReportRequests", {"limit": 200}))


def apple_request():
    api = AppStore(KEYCHAIN_ADMIN)
    app = api.app_id()
    existing = api.requests(app)
    active = {r["attributes"]["accessType"] for r in existing if not r["attributes"].get("stoppedDueToInactivity")}
    for access in ("ONGOING", "ONE_TIME_SNAPSHOT"):
        if access in active:
            print(f"{access}: a request already exists, nothing created.")
            continue
        api.call("/v1/analyticsReportRequests", body={"data": {
            "type": "analyticsReportRequests", "attributes": {"accessType": access},
            "relationships": {"app": {"data": {"type": "apps", "id": app}}}}}, method="POST")
        print(f"{access}: request created.")
    print("The first reports arrive within 1 to 2 days. Then revoke the temporary Admin key "
          "(see INSTALLATION.md).")


def fetch_apple(unmapped, log):
    api = AppStore(KEYCHAIN_READ)
    app = api.app_id()
    requests = [r for r in api.requests(app) if not r["attributes"].get("stoppedDueToInactivity")]
    if not requests:
        raise Failure("App Store: no active report request. Run once: make audience-apple-request "
                      "(reports then arrive within 1 to 2 days)")
    instances = {}  # kind -> [(processing date, {day: figures})]
    for req in requests:
        for report in api.pages(f"/v1/analyticsReportRequests/{req['id']}/reports", {"limit": 200}):
            name = report["attributes"].get("name", "")
            kind = report_kind(name)
            if kind is None:
                continue
            for inst in api.pages(f"/v1/analyticsReports/{report['id']}/instances",
                                  {"filter[granularity]": "DAILY", "limit": 200}):
                processing = inst["attributes"].get("processingDate", "")
                label = f"{name} (traitement {processing})"
                texts = []
                for seg in api.pages(f"/v1/analyticsReportInstances/{inst['id']}/segments"):
                    attrs = seg["attributes"]
                    url = attrs.get("url", "")
                    if not url.startswith("https://"):
                        continue
                    try:
                        raw = http(url)  # presigned: no Authorization header
                    except (urllib.error.HTTPError, urllib.error.URLError):
                        raise Failure(f"App Store: could not download a segment of {name}")
                    if attrs.get("checksum") and hashlib.md5(raw).hexdigest() != attrs["checksum"]:
                        raise Failure(f"App Store: checksum mismatch on a segment of {name}")
                    if raw[:2] == b"\x1f\x8b":
                        raw = gzip.decompress(raw)
                    texts.append(decode_report(raw))
                if texts:
                    instances.setdefault(kind, []).append((processing, parse_apple_report(kind, texts, label, unmapped)))
            log(f"  app_store {name}: {len(instances.get(kind, []))} daily instance(s) read")
    if not instances:
        raise Failure("App Store: reports not available yet (1 to 2 days after make audience-apple-request)")
    return [f for kind in sorted(instances) for f in latest_per_day(instances[kind])]


# ---------------------------------------------------------------- output

def write_csv(path, figures):
    figures = sorted(figures, key=lambda r: (r["source"], r["metrique"], r["dimension"], r["valeur_dimension"], r["date_debut"]))
    tmp = f"{path}.tmp"
    with open(tmp, "w", encoding="utf-8", newline="") as fh:
        w = csv.DictWriter(fh, fieldnames=COLS, lineterminator="\n")
        w.writeheader()
        w.writerows(figures)
    os.replace(tmp, path)
    return figures


def summary(figures, unmapped, failures):
    lines = []
    for source in ("google_play", "app_store"):
        rows = [f for f in figures if f["source"] == source]
        if rows:
            lines.append(f"{source}: {len(rows)} row(s), {min(r['date_debut'] for r in rows)} to {max(r['date_debut'] for r in rows)}")
        elif source not in failures:
            lines.append(f"{source}: no row")
        if unmapped.get(source):
            lines.append(f"  {source}: not mapped to a code (to decide, not guessed):")
            lines += [f"    - {u}" for u in sorted(unmapped[source])]
    for source, message in failures.items():
        lines.append(f"{source}: FAILED: {message}")
    return lines


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    sub = parser.add_subparsers(dest="cmd", required=True)
    f = sub.add_parser("fetch")
    f.add_argument("--out", required=True)
    f.add_argument("--only", choices=["google_play", "app_store"])
    f.add_argument("--play-months", type=int, default=2, help="months of Play reports, current one included (default 2)")
    sub.add_parser("apple-request")
    args = parser.parse_args(argv)

    try:
        if args.cmd == "apple-request":
            apple_request()
            return 0
    except Failure as e:
        print(f"ERROR: {e}", file=sys.stderr)
        return 1

    def log(message):
        print(message, file=sys.stderr)

    figures, unmapped, failures = [], {"google_play": set(), "app_store": set()}, {}
    if args.only in (None, "google_play"):
        try:
            figures += fetch_play(play_months(dt.date.today(), max(1, args.play_months)), unmapped["google_play"], log)
        except Failure as e:
            failures["google_play"] = str(e)
        except Exception as e:  # unexpected answer: keep the other source, print no detail
            failures["google_play"] = f"unexpected {type(e).__name__} while reading the Play reports"
    if args.only in (None, "app_store"):
        try:
            figures += fetch_apple(unmapped["app_store"], log)
        except Failure as e:
            failures["app_store"] = str(e)
        except Exception as e:  # unexpected answer: keep the other source, print no detail
            failures["app_store"] = f"unexpected {type(e).__name__} while reading the Apple reports"

    if figures:
        os.makedirs(args.out, exist_ok=True)
        path = os.path.join(args.out, f"{dt.date.today():%Y-%m-%d}.csv")
        figures = write_csv(path, figures)
        print(f"Written: {path}")
    for line in summary(figures, unmapped, failures):
        print(line)
    if failures:
        print("Fix the failure(s) above and run make audience-fetch again"
              + (" (the file holds the other source only)." if figures else "."))
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
