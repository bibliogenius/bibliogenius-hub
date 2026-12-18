"""Tests of fetch_store_audience.py on FABRICATED reports (never real
exports). Run: python3 -I scripts/audience-stores/test_fetch_store_audience.py"""
import csv
import importlib.util
import io
import os
import shutil
import subprocess
import sys
import tempfile
import unittest

HERE = os.path.dirname(os.path.abspath(__file__))
spec = importlib.util.spec_from_file_location("fetch", os.path.join(HERE, "fetch_store_audience.py"))
fetch = importlib.util.module_from_spec(spec)
spec.loader.exec_module(fetch)

OVERVIEW = "stats/installs/installs_com.example.app_202612_overview.csv"
COUNTRY = "stats/installs/installs_com.example.app_202612_country.csv"


def utf16(text):
    return text.encode("utf-16")  # with BOM, as Play writes them


def by_key(figures):
    return {(f["metrique"], f["date_debut"], f["dimension"], f["valeur_dimension"]): f["valeur"] for f in figures}


class PlayReports(unittest.TestCase):
    def test_utf16_overview_gives_daily_totals_and_lists_unmapped_columns(self):
        text = fetch.decode_report(utf16(
            "Date,Package Name,Daily Device Installs,Daily Device Uninstalls,Installs on active devices,Total User Installs\n"
            "2026-12-01,com.example.app,3,1,110,400\n"
            "2026-12-02,com.example.app,,0,111,401\n"))
        unmapped = set()
        figures = fetch.parse_play_report(text, OVERVIEW, fetch.PLAY_INSTALLS, unmapped)
        got = by_key(figures)

        self.assertEqual(got[("play_acquisitions_appareils", "2026-12-01", "", "TOTAL")], "3")
        self.assertEqual(got[("play_pertes_appareils", "2026-12-02", "", "TOTAL")], "0", "a real 0 stays")
        self.assertNotIn(("play_acquisitions_appareils", "2026-12-02", "", "TOTAL"), got, "empty cell: no line, never 0")
        self.assertEqual(unmapped, {"installs: installs on active devices", "installs: total user installs"})
        self.assertTrue(all(f["fichier_source"] == OVERVIEW and f["plateforme"] == "android" for f in figures))

    def test_header_cells_with_commas_are_read_as_one_column(self):
        text = '"Date","Package Name","Country","Store listing visitors","Store listing conversion rate, all"\n' \
               '2026-12-01,com.example.app,FR,7,"1,5%"\n2026-12-01,com.example.app,ES,2,"0,0%"\n'
        unmapped = set()
        figures = fetch.parse_play_report(text, "stats/store_performance/x_202612_country.csv",
                                          fetch.PLAY_STORE_PERFORMANCE, unmapped)
        got = by_key(figures)

        self.assertEqual(got[("play_visiteurs_fiche", "2026-12-01", "pays", "FR")], "7")
        self.assertEqual(got[("play_visiteurs_fiche", "2026-12-01", "", "TOTAL")], "9", "total = sum of countries")
        self.assertEqual(unmapped, {"store_performance: store listing conversion rate, all"})

    def test_traffic_source_sums_search_terms_and_adds_no_total(self):
        text = "Date,Package name,Traffic source,Search term,Store listing acquisitions\n" \
               "2026-12-01,com.example.app,Google Play search,books,2\n" \
               "2026-12-01,com.example.app,Google Play search,library,1\n" \
               "2026-12-01,com.example.app,Google Play explore,,4\n"
        got = by_key(fetch.parse_play_report(text, "stats/store_performance/x_traffic_source.csv",
                                             fetch.PLAY_STORE_PERFORMANCE, set()))

        self.assertEqual(got[("play_acquisitions_utilisateurs", "2026-12-01", "source_acquisition", "Google Play search")], "3")
        self.assertFalse(any(k[2] == "" for k in got))

    def test_months(self):
        import datetime as dt
        self.assertEqual(fetch.play_months(dt.date(2027, 1, 5), 2), ["202612", "202701"])


APPLE_DOWNLOADS = (
    "Date\tApp Name\tApp Apple Identifier\tDownload Type\tApp Version\tDevice\tPlatform Version\tSource Type\tPage Type\tPre-Order\tTerritory\tCounts\n"
    "2026-12-01\tX\t1\tFirst-time download\t1.7.0\tiPhone\tiOS 26\tApp Store search\tStore sheet\t\tFR\t2\n"
    "2026-12-01\tX\t1\tFirst-time download\t1.7.0\tMac\tmacOS 26\tApp referrer\tStore sheet\t\tFR\t1\n"
    "2026-12-01\tX\t1\tAuto-update\t1.7.0\tiPhone\tiOS 26\t\t\t\tFR\t30\n"
    "2026-12-01\tX\t1\tManual update\t1.7.0\tMac\tmacOS 26\t\t\t\tFR\t5\n"
    "2026-12-01\tX\t1\tRestore\t1.7.0\tiPhone\tiOS 26\t\t\t\tFR\t9\n"
    "2026-12-01\tX\t1\tGift\t1.7.0\tiPhone\tiOS 26\t\t\t\tFR\t1\n"
)


class AppleReports(unittest.TestCase):
    def test_downloads_by_type_and_device(self):
        unmapped = set()
        by_day = fetch.parse_apple_report("downloads", [APPLE_DOWNLOADS], "App Downloads Standard (traitement 2026-12-03)", unmapped)
        got = by_key(by_day["2026-12-01"])

        self.assertEqual(got[("apple_premiers_telechargements", "2026-12-01", "", "TOTAL")], "3")
        self.assertEqual(got[("apple_premiers_telechargements", "2026-12-01", "appareil", "Mac")], "1")
        self.assertEqual(got[("apple_mises_a_jour", "2026-12-01", "", "TOTAL")], "35", "manual + automatic updates")
        self.assertNotIn(("apple_retelechargements", "2026-12-01", "", "TOTAL"), got, "absent: no line, never 0")
        self.assertEqual(unmapped, {"App Downloads Standard: download type 'gift'"}, "restore is excluded on purpose, not listed")

    def test_segments_of_one_instance_add_up(self):
        second = APPLE_DOWNLOADS.split("\n", 1)[0] + "\n2026-12-01\tX\t1\tFirst-time download\t1.7.0\tiPad\tiOS 26\t\t\t\tES\t4\n"
        got = by_key(fetch.parse_apple_report("downloads", [APPLE_DOWNLOADS, second], "r", set())["2026-12-01"])
        self.assertEqual(got[("apple_premiers_telechargements", "2026-12-01", "", "TOTAL")], "7")

    def test_unique_counts_are_not_added_and_unknown_events_are_listed(self):
        text = "Date\tApp Name\tApp Apple Identifier\tEvent\tPage Type\tSource Type\tEngagement Type\tDevice\tPlatform Version\tTerritory\tCounts\tUnique Counts\tNew Thing\n" \
               "2026-12-01\tX\t1\tImpression\t\t\t\tiPhone\tiOS 26\tFR\t200\t150\t1\n" \
               "2026-12-01\tX\t1\tImpression\t\t\t\tMac\tmacOS 26\tFR\t40\t30\t1\n" \
               "2026-12-01\tX\t1\tTap\t\t\t\tMac\tmacOS 26\tFR\t3\t3\t1\n"
        unmapped = set()
        got = by_key(fetch.parse_apple_report("discovery", [text], "Discovery Standard (traitement x)", unmapped)["2026-12-01"])
        self.assertEqual(got[("apple_impressions", "2026-12-01", "", "TOTAL")], "240")
        self.assertNotIn("apple_impressions_uniques", {k[0] for k in got})
        self.assertEqual(unmapped, {"Discovery Standard: column new thing", "Discovery Standard: event 'tap'"})

    def test_opt_in_rate_is_a_dot_decimal_percentage(self):
        text = "Date\tApp Name\tApp Apple Identifier\tDownloading Users\tUsers Opting-In\n2026-12-01\tX\t1\t31\t5\n2026-12-02\tX\t1\t0\t0\n"
        by_day = fetch.parse_apple_report("optin", [text], "App Store Opt-in", set())
        got = by_key(by_day["2026-12-01"])
        self.assertEqual(got[("apple_taux_accord_partage", "2026-12-01", "", "TOTAL")], "16.13")
        self.assertNotIn("2026-12-02", by_day, "no downloader: no rate, never 0")

    def test_newer_instance_replaces_the_days_it_covers(self):
        old = {"2026-12-01": [fetch.figure("app_store", "2026-12-01", "apple_impressions", "10", "impressions", "a")],
               "2026-12-02": [fetch.figure("app_store", "2026-12-02", "apple_impressions", "11", "impressions", "a")]}
        new = {"2026-12-02": [fetch.figure("app_store", "2026-12-02", "apple_impressions", "12", "impressions", "b")]}
        got = by_key(fetch.latest_per_day([("2026-12-04", new), ("2026-12-03", old)]))
        self.assertEqual(got[("apple_impressions", "2026-12-01", "", "TOTAL")], "10")
        self.assertEqual(got[("apple_impressions", "2026-12-02", "", "TOTAL")], "12")

    def test_report_names(self):
        self.assertEqual(fetch.report_kind("App Downloads Standard"), "downloads")
        self.assertEqual(fetch.report_kind("App Store Discovery and Engagement Standard"), "discovery")
        self.assertIsNone(fetch.report_kind("App Store Discovery and Engagement Detailed"))
        self.assertEqual(fetch.report_kind("App Store Installation and Deletion Standard"), "installs")
        self.assertEqual(fetch.report_kind("App Crashes"), "crashes")


class Signature(unittest.TestCase):
    @unittest.skipUnless(shutil.which("openssl"), "openssl missing")
    def test_der_signature_converts_to_raw_and_back_verifies(self):
        work = tempfile.mkdtemp()
        try:
            key, pub = os.path.join(work, "k.pem"), os.path.join(work, "p.pem")
            subprocess.run(["openssl", "ecparam", "-name", "prime256v1", "-genkey", "-noout", "-out", key], check=True, capture_output=True)
            subprocess.run(["openssl", "ec", "-in", key, "-pubout", "-out", pub], check=True, capture_output=True)
            for _ in range(20):  # leading zero bytes in R or S show up in some runs
                der = subprocess.run(["openssl", "dgst", "-sha256", "-sign", key], input=b"a.b", check=True, capture_output=True).stdout
                raw = fetch.der_to_raw(der)
                self.assertEqual(len(raw), 64)

                def integer(b):
                    b = b.lstrip(b"\x00") or b"\x00"
                    if b[0] & 0x80:
                        b = b"\x00" + b
                    return b"\x02" + bytes([len(b)]) + b
                body = integer(raw[:32]) + integer(raw[32:])
                sig = os.path.join(work, "s.der")
                with open(sig, "wb") as fh:
                    fh.write(b"\x30" + bytes([len(body)]) + body)
                ok = subprocess.run(["openssl", "dgst", "-sha256", "-verify", pub, "-signature", sig], input=b"a.b", capture_output=True)
                self.assertEqual(ok.returncode, 0)
        finally:
            shutil.rmtree(work)


class Output(unittest.TestCase):
    def test_file_has_the_analyst_header_and_only_aggregates(self):
        work = tempfile.mkdtemp()
        try:
            path = os.path.join(work, "x.csv")
            fetch.write_csv(path, [fetch.figure("google_play", "2026-12-01", "play_acquisitions_appareils", "3", "appareils", OVERVIEW)])
            with open(path, encoding="utf-8") as fh:
                rows = list(csv.reader(fh))
            self.assertEqual(rows[0], fetch.COLS)
            self.assertEqual(rows[1][:10], ["2026-12-01", "2026-12-01", "jour", "google_play", "android",
                                            "play_acquisitions_appareils", "", "TOTAL", "3", "appareils"])
            self.assertFalse(os.path.exists(path + ".tmp"))
        finally:
            shutil.rmtree(work)

    def test_summary_lists_unmapped_and_failures(self):
        lines = fetch.summary([fetch.figure("google_play", "2026-12-01", "play_acquisitions_appareils", "3", "appareils", OVERVIEW)],
                              {"google_play": {"installs: total user installs"}, "app_store": set()},
                              {"app_store": "App Store: reports not available yet"})
        self.assertIn("google_play: 1 row(s), 2026-12-01 to 2026-12-01", lines)
        self.assertIn("    - installs: total user installs", lines)
        self.assertIn("app_store: FAILED: App Store: reports not available yet", lines)


if __name__ == "__main__":
    unittest.main(verbosity=1)
