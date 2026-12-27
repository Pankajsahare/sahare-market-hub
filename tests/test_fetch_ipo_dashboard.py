#!/usr/bin/env python3
"""fetch_ipo_dashboard.py (v2.0.0) साठी unit चाचण्या (फक्त stdlib unittest)."""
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

    def test_parse_fresh_ofs_split(self) -> None:
        self.assertEqual(fid.parse_fresh_ofs_split("INR 300.00 Cr / INR 135.00 Cr"), (300.0, 135.0, 69, 31))
        self.assertEqual(fid.parse_fresh_ofs_split("0 / INR 3,672.80 Cr"), (0.0, 3672.8, 0, 100))

    def test_parse_market_context(self) -> None:
        raw = {
            "marketState": [{"index": "NIFTY 50", "last": 25280.4, "variation": -245.6, "percentChange": -0.96, "marketStatus": "Close", "tradeDate": "24-Dec-2026 15:40"}],
            "marketcap": {"marketCapinLACCRRupeesFormatted": "502.00"},
        }
        ctx = fid.parse_market_context(raw)
        self.assertIsNotNone(ctx)
        self.assertEqual(ctx["last"], 25280.4)
        self.assertEqual(ctx["marketCapLakhsCr"], "502.00")

    def test_match_ipoplatform_url(self) -> None:
        idx = [
            ("oswal-cables-ipo", fid.slug_tokens("oswal-cables-ipo"), "https://www.ipoplatform.com/ipo/oswal-cables-ipo/4481"),
            ("carlsberg-india-ipo", fid.slug_tokens("carlsberg-india-ipo"), "https://www.ipoplatform.com/ipo/carlsberg-india-ipo/4776"),
        ]
        self.assertEqual(fid.match_ipoplatform_url("Oswal Cables Limited", idx), "https://www.ipoplatform.com/ipo/oswal-cables-ipo/4481")
        self.assertIsNone(fid.match_ipoplatform_url("Nonexistent Foo Corp", idx))

    def test_parse_ipoplatform_html_minimal(self) -> None:
        html = """
        <h2>IPO Info, Size, Subscription</h2>
        <p>Demo IPO size is ₹ 435.00 Cr. Fresh issue / OFS ₹300.00 Cr / ₹135.00 Cr PE multiple 26.04 Face value ₹ 5.00</p>
        <h2>IPO Financial Highlights</h2>
        <table><tr><th>Particulars (₹ In Cr.)</th><th>FY25</th><th>FY24</th></tr><tr><td>Revenue</td><td>635.46</td><td>492.95</td></tr></table>
        <h2>IPO KPIs</h2>
        <div>ROE 27.44% ROCE 30.10% D/E 0.01x PAT margin 4.68% P/BV 4.24x</div>
        <h2>About Demo IPO</h2><p>Demo company is a leading high-voltage conductor manufacturer serving India and global grids.</p>
        """
        out = fid.parse_ipoplatform_html(html)
        self.assertEqual(out["pe"], 26.04)
        self.assertEqual(out["roce"], 30.1)
        self.assertEqual(out["freshPct"], 69)
        self.assertEqual(out["ofsPct"], 31)
        self.assertEqual(out["financials"]["rows"][0][1], "635.46")

    def test_compute_score_strong(self) -> None:
        item = {
            "segment": "Mainboard",
            "status": "Open",
            "issueType": "Fresh Issue + Offer for Sale",
            "freshPct": 69,
            "subscription": {"qib": 12.0, "nii": 8.0, "retail": 4.0, "total": 6.5},
            "pe": 22.0,
            "peerPe": 25.0,
            "roce": 19.5,
            "rhpRiskNote": None,
        }
        score = fid.compute_score(item)
        self.assertEqual(score["points"], 5)
        self.assertEqual(score["rating"], "Strong")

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

    def test_is_equity_ipo_filters_ncds(self) -> None:
        self.assertFalse(fid.is_equity_ipo({"symbol": "9AEL29", "companyName": "Adani Enterprises Limited"}))
        self.assertFalse(fid.is_equity_ipo({"symbol": "TESTBOND", "series": "NCD"}))
        self.assertTrue(fid.is_equity_ipo({"symbol": "OSWALCABLE", "series": "EQ", "issueType": "Book Building"}))

    def test_registrar_url_bigshare(self) -> None:
        self.assertEqual(fid.registrar_url_for("Bigshare Services Private Limited"), "https://ipo.bigshareonline.com/IPO_Status.html")
        self.assertEqual(fid.registrar_url_for("MUFG Intime India Private Limited"), "https://in.mpms.mufg.com/Initial_Offer/public-issues.html")

    def test_zero_sub_and_low_eval_are_pending_data(self) -> None:
        ecofuel = {
            "symbol": "ECOFUEL",
            "companyName": "Eco Fuel Systems (India) Limited",
            "segment": "SME",
            "status": "Closed",
            "issueType": "Fresh Issue",
            "freshPct": None,
            "subscription": {"qib": 0.0, "nii": 0.0, "retail": None, "total": 0.0},
            "pe": None,
            "roce": None,
        }
        sc = fid.compute_score(ecofuel)
        self.assertEqual(sc["rating"], "Pending Data")
        invit = {
            "symbol": "NDRINVIT",
            "companyName": "NDR InvIT Trust",
            "segment": "Mainboard",
            "status": "Closed",
            "issueType": "Offer for Sale + Fresh Issue",
            "freshPct": 60,
            "subscription": {"qib": 0.73, "nii": 0.34, "retail": None, "total": 0.55},
            "pe": None,
            "roce": None,
        }
        self.assertEqual(fid.compute_score(invit)["rating"], "Pending Data")


if __name__ == "__main__":
    unittest.main()
