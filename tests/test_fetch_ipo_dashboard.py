#!/usr/bin/env python3
"""fetch_ipo_dashboard.py साठी साध्या unit चाचण्या (फक्त stdlib unittest)."""
from __future__ import annotations

import datetime as dt
import sys
import unittest
from pathlib import Path

SCRIPTS = Path(__file__).resolve().parent.parent / "scripts"
sys.path.insert(0, str(SCRIPTS))

import fetch_ipo_dashboard as fid  # noqa: E402


class TestIpoDashboard(unittest.TestCase):
    def test_parse_nse_date(self) -> None:
        self.assertEqual(fid.parse_nse_date("28-Dec-2026"), dt.date(2026, 12, 28))
        self.assertEqual(fid.parse_nse_date("24-DEC-2026"), dt.date(2026, 12, 24))
        self.assertIsNone(fid.parse_nse_date("-"))
        self.assertIsNone(fid.parse_nse_date(None))

    def test_parse_price_bounds(self) -> None:
        self.assertEqual(fid.parse_price_bounds("Rs.100 to Rs.106"), (100.0, 106.0))
        self.assertEqual(fid.parse_price_bounds("INR 1,200 - 1,250"), (1200.0, 1250.0))
        self.assertEqual(fid.parse_price_bounds("TBA"), (None, None))

    def test_detect_segment(self) -> None:
        self.assertEqual(fid.detect_segment("EQ", None, "Book Building"), "Mainboard")
        self.assertEqual(fid.detect_segment("SM", "SME", "Fresh Issue"), "SME")
        self.assertEqual(fid.detect_segment("Equity", "NSE Emerge", ""), "SME")

    def test_parse_bid_details_ignores_subcategories(self) -> None:
        bids = [
            {"category": "Qualified Institutional Buyers(QIBs)", "noOfTime": "6.50", "srNo": "1"},
            {"category": "Mutual funds", "noOfTime": "9.99", "srNo": "1(c)"},
            {"category": "Non Institutional Investors", "noOfTime": "4.20", "srNo": "2"},
            {"category": "Retail Individual Investors(RIIs)", "noOfTime": "2.10", "srNo": "3"},
            {"category": "Total", "noOfTime": "3.85", "srNo": None},
        ]
        out = fid.parse_bid_details(bids)
        self.assertEqual(out["qib"], 6.5)
        self.assertEqual(out["nii"], 4.2)
        self.assertEqual(out["retail"], 2.1)
        self.assertEqual(out["total"], 3.85)

    def test_compute_score_strong(self) -> None:
        item = {
            "segment": "Mainboard",
            "status": "Open",
            "issueType": "Fresh Issue + Offer for Sale",
            "subscription": {"qib": 12.0, "nii": 8.0, "retail": 4.0, "total": 6.5},
            "pe": 22.0,
            "peerPe": 25.0,
            "roce": 19.5,
            "rhpRiskNote": None,
        }
        score = fid.compute_score(item)
        self.assertEqual(score["points"], 5)
        self.assertEqual(score["rating"], "Strong")

    def test_compute_score_pending_upcoming(self) -> None:
        item = {
            "segment": "Mainboard",
            "status": "Upcoming",
            "issueType": "Fresh Issue",
            "subscription": {"qib": None, "nii": None, "retail": None, "total": None},
            "pe": None,
            "peerPe": None,
            "roce": None,
            "rhpRiskNote": None,
        }
        score = fid.compute_score(item)
        self.assertEqual(score["rating"], "Pending Data")

    def test_dedupe_prefers_open_over_closed(self) -> None:
        issues = [
            {"symbol": "ABC", "status": "Closed"},
            {"symbol": "ABC", "status": "Open"},
            {"symbol": "XYZ", "status": "Upcoming"},
        ]
        res = fid.dedupe_issues(issues)
        by_sym = {x["symbol"]: x["status"] for x in res}
        self.assertEqual(by_sym["ABC"], "Open")
        self.assertEqual(by_sym["XYZ"], "Upcoming")

    def test_price_fallback_and_registrar_hq(self) -> None:
        raw = {
            "symbol": "TESTIPO",
            "companyName": "Test IPO Limited",
            "issuePrice": "-",
            "priceRange": "Rs.93 to Rs.98",
            "ipoStartDate": "22-DEC-2026",
            "ipoEndDate": "24-DEC-2026",
            "listingDate": "-",
            "issueType": "Fresh Issue",
            "securityType": "Equity",
        }
        detail = {
            "issueInfo": {
                "dataList": [
                    {"title": "Bid Lot", "value": "153"},
                    {"title": "Registrar", "value": "C 101, Embassy 247, L B S Marg, Vikhroli (West), Mumbai 400 083"},
                ]
            }
        }
        item = fid.normalize_issue(raw, "Past", dt.date(2026, 12, 26), {}, detail)
        self.assertEqual(item["priceBand"], "INR 93 to INR 98")
        self.assertEqual(item["registrar"], "MUFG Intime (Link Intime)")
        self.assertEqual(item["minInvestment"], 153 * 98)


if __name__ == "__main__":
    unittest.main()
