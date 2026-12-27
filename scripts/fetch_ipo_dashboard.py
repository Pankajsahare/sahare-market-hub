#!/usr/bin/env python3
"""
A4U IPO Decision Dashboard — डेटा गोळा करणारी स्क्रिप्ट
------------------------------------------------------
NSE चे मोफत (पण अनधिकृत अंतर्गत) IPO JSON endpoints वाचून,
data/ipo_manual_overrides.json आणि ऐच्छिक Google Sheet CSV (S3) सोबत एकत्र करते
आणि data/ipo_dashboard.json (तसेच ऐच्छिक S1 Telegram अलर्ट) तयार करते.

टीप (§7):
  1. NSE अंतर्गत endpoints अनधिकृत आहेत — कधीही बदलू/बंद होऊ शकतात.
  2. मर्यादित वेग (rate-limit) व कॅश पाळला जातो; थेट ब्राउझरवरून NSE कॉल होत नाही.
  3. NSE अयशस्वी झाल्यास आधीची वैध data/ipo_dashboard.json फाइल सुरक्षित ठेवली जाते.
"""
from __future__ import annotations

import argparse
import csv
import datetime as dt
import http.cookiejar
import io
import json
import os
import re
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path
from typing import Any

# common.py वापरण्यासाठी path जोडा
SCRIPT_DIR = Path(__file__).resolve().parent
if str(SCRIPT_DIR) not in sys.path:
    sys.path.insert(0, str(SCRIPT_DIR))

from common import BROWSER, DATA, IST, fnum, load_json, write_json  # noqa: E402

NSE_ENTRY_URL = "https://www.nseindia.com/market-data/all-upcoming-issues-ipo"
OUT_JSON = DATA / "ipo_dashboard.json"
OVERRIDES_JSON = DATA / "ipo_manual_overrides.json"
TG_STATE_JSON = DATA / "ipo_tg_state.json"

DEFAULT_MAX_PAST = 28
DEFAULT_MAX_DETAIL_OPEN = 15
DEFAULT_MAX_DETAIL_OTHER = 8
REQUEST_DELAY_SEC = 0.45

# अधिकृत संदर्भ वेबसाइट्स (फक्त दुवे; scrape नाही)
REFERENCE_PLATFORMS: list[dict[str, str]] = [
    {
        "id": "chittorgarh",
        "name": "Chittorgarh.com",
        "bestFor": "Complete Data",
        "summary": "Mainboard and SME IPO directory, broker reviews, DRHP/RHP filings, and historical tables.",
        "url": "https://www.chittorgarh.com/report/ipo-in-india-list-main-board-sme/82/",
    },
    {
        "id": "nse",
        "name": "NSE India",
        "bestFor": "Official Bids",
        "summary": "Exchange-published live bidding data across QIB, NII, and Retail investor categories.",
        "url": "https://www.nseindia.com/market-data/all-upcoming-issues-ipo",
    },
    {
        "id": "screener",
        "name": "Screener.in",
        "bestFor": "Valuation Check",
        "summary": "Quick checks of P/E, ROCE, market cap, and post-listing financial ratios.",
        "url": "https://www.screener.in/screens/",
    },
    {
        "id": "trendlyne",
        "name": "Trendlyne",
        "bestFor": "Peers & History",
        "summary": "Peer comparison metrics and historical listing-gain performance trackers.",
        "url": "https://trendlyne.com/ipo/",
    },
    {
        "id": "moneycontrol",
        "name": "Moneycontrol",
        "bestFor": "News & Dates",
        "summary": "Daily IPO news coverage, subscription updates, allotment dates, and listing calendars.",
        "url": "https://www.moneycontrol.com/ipo/",
    },
    {
        "id": "groww",
        "name": "Groww",
        "bestFor": "Simple Tracker",
        "summary": "Clean interface to browse Open, Upcoming, and Closed IPOs in one view.",
        "url": "https://groww.in/ipo",
    },
    {
        "id": "ipoplatform",
        "name": "IPOPlatform",
        "bestFor": "Performance Tracker",
        "summary": "Recently filed DRHP listings and post-listing gain or loss tracking.",
        "url": "https://www.ipoplatform.com/",
    },
    {
        "id": "valueresearch",
        "name": "Value Research",
        "bestFor": "Expert Analysis",
        "summary": "Deep-dive valuation and business-quality articles for major Mainboard IPOs.",
        "url": "https://www.valueresearchonline.com/",
    },
]

REGISTRAR_LINKS: list[dict[str, str]] = [
    {
        "id": "kfintech",
        "name": "KFintech",
        "role": "Registrar",
        "url": "https://ipostatus.kfintech.com/",
    },
    {
        "id": "mufg",
        "name": "MUFG Intime (Link Intime)",
        "role": "Registrar",
        "url": "https://in.mpms.mufg.com/Initial_Offer/public-issues.html",
    },
    {
        "id": "bse",
        "name": "BSE India Allotment",
        "role": "Exchange",
        "url": "https://www.bseindia.com/investors/appli_check.aspx",
    },
    {
        "id": "nse_bids",
        "name": "NSE Bid Verification",
        "role": "Exchange",
        "url": "https://www.nseindia.com/invest/check-trades-bids-verify-ipo-bids",
    },
]


def parse_nse_date(raw: str | None) -> dt.date | None:
    """NSE तारखा (उदा. '28-Dec-2026', '24-DEC-2026', '2026-12-28') date मध्ये बदलतो."""
    if not raw:
        return None
    s = str(raw).strip()
    if not s or s == "-":
        return None
    s = s.split(" ")[0]
    for fmt in ("%d-%b-%Y", "%Y-%m-%d", "%d/%m/%Y", "%d-%m-%Y"):
        try:
            return dt.datetime.strptime(s, fmt).date()
        except ValueError:
            continue
    return None


def fmt_date(d: dt.date | None, fallback: str = "TBA") -> str:
    """तारीख वाचायला सोप्या English स्वरूपात (उदा. 28 Dec 2026) देतो."""
    if d is None:
        return fallback
    return d.strftime("%d %b %Y")


def parse_price_bounds(price_band: str | None) -> tuple[float | None, float | None]:
    """'Rs.100 to Rs.106' किंवा '180-190' मधून किमान व कमाल किंमत काढतो."""
    if not price_band:
        return None, None
    nums = [float(x.replace(",", "")) for x in re.findall(r"\d+(?:,\d{3})*(?:\.\d+)?", str(price_band))]
    if not nums:
        return None, None
    if len(nums) == 1:
        return nums[0], nums[0]
    return min(nums[0], nums[1]), max(nums[0], nums[1])


def detect_segment(raw_series: str | None, raw_segment: str | None = None, issue_type: str | None = None) -> str:
    """series/segment वरून Mainboard की SME ते ठरवतो."""
    combined = " ".join(str(x or "") for x in (raw_series, raw_segment, issue_type)).upper()
    if "SME" in combined or "EMERGE" in combined:
        return "SME"
    return "Mainboard"


def clean_text(val: Any) -> str:
    """NSE JSON मधील अतिरिक्त अवतरण चिन्हे व रिकाम्या जागा स्वच्छ करतो."""
    if val is None:
        return ""
    s = str(val).strip()
    if len(s) >= 2 and s[0] == '"' and s[-1] == '"':
        s = s[1:-1].strip()
    return re.sub(r"\s+", " ", s)


def parse_bid_details(bid_details: list[dict[str, Any]] | None) -> dict[str, float | None]:
    """bidDetails यादीतून QIB, NII, Retail, Employee व Total सबस्क्रिप्शन (x) काढतो."""
    out: dict[str, float | None] = {
        "qib": None,
        "nii": None,
        "retail": None,
        "employee": None,
        "total": None,
    }
    if not isinstance(bid_details, list):
        return out
    for row in bid_details:
        if not isinstance(row, dict):
            continue
        cat = str(row.get("category") or "").strip().lower()
        sr = str(row.get("srNo") or "").strip().lower()
        # उप-श्रेण्या (उदा. 1(a), 1(b), 2(a)) वगळा — फक्त मुख्य श्रेणी घ्या
        if "(" in sr and ")" in sr:
            continue
        times = fnum(row.get("noOfTime"))
        if times is None:
            continue
        if "qualified institutional" in cat or cat.startswith("qib"):
            out["qib"] = round(times, 2)
        elif "non institutional" in cat or "non-institutional" in cat or cat.startswith("nii") or cat.startswith("nib"):
            out["nii"] = round(times, 2)
        elif "retail" in cat or cat.startswith("rii"):
            out["retail"] = round(times, 2)
        elif "employee" in cat:
            out["employee"] = round(times, 2)
        elif cat == "total" or cat.startswith("total"):
            out["total"] = round(times, 2)
    return out


def parse_issue_info(issue_info: dict[str, Any] | None) -> dict[str, Any]:
    """issueInfo.dataList मधून lotSize, faceValue, registrar, issueSizeLabel काढतो."""
    extracted: dict[str, Any] = {
        "lotSize": None,
        "faceValue": None,
        "registrar": None,
        "issueSizeLabel": None,
        "upiCutoff": None,
        "priceRange": None,
    }
    rows = (issue_info or {}).get("dataList") if isinstance(issue_info, dict) else None
    if not isinstance(rows, list):
        return extracted
    registrar_addr = ""
    for row in rows:
        if not isinstance(row, dict):
            continue
        title = clean_text(row.get("title")).lower()
        val = clean_text(row.get("value"))
        if not title or not val or val == "-":
            continue
        if "bid lot" in title or "minimum order quantity" in title or "market lot" in title:
            m = re.search(r"\d+(?:,\d{3})*", val)
            if m:
                extracted["lotSize"] = int(m.group(0).replace(",", ""))
        elif "face value" in title:
            extracted["faceValue"] = val
        elif "registrar" in title:
            if "address" in title:
                registrar_addr = val
            elif not extracted["registrar"] and "email" not in title and "phone" not in title and "website" not in title and "contact" not in title and "fax" not in title:
                extracted["registrar"] = val
        elif title == "issue size":
            extracted["issueSizeLabel"] = val[:220]
        elif title == "price range":
            extracted["priceRange"] = val
        elif "upi mandate" in title and "cut-off" in title:
            m = re.search(r"^[^(]+\([^)]+\)", val)
            extracted["upiCutoff"] = m.group(0).strip() if m else val[:60]

    # registrar फक्त पत्ता मिळाला असल्यास प्रसिद्ध पत्त्यावरून नाव ओळखा
    reg_low = (extracted["registrar"] or "").lower()
    if not extracted["registrar"] or "park" in reg_low or "vikhroli" in reg_low or "gachibowli" in reg_low or "embassy" in reg_low or "tower" in reg_low:
        probe = f"{reg_low} {registrar_addr.lower()}"
        if "mufg" in probe or "link intime" in probe or "247 park" in probe or "embassy 247" in probe or "vikhroli" in probe:
            extracted["registrar"] = "MUFG Intime (Link Intime)"
        elif "kfin" in probe or "karvy" in probe or "selenium" in probe or "gachibowli" in probe:
            extracted["registrar"] = "KFintech"
        elif "bigshare" in probe:
            extracted["registrar"] = "Bigshare Services"
        elif "cameo" in probe:
            extracted["registrar"] = "Cameo Corporate"
        elif "purva" in probe:
            extracted["registrar"] = "Purva Sharegistry"
        elif "skyline" in probe:
            extracted["registrar"] = "Skyline Financial"
        elif "maashitla" in probe:
            extracted["registrar"] = "Maashitla Securities"
        elif extracted["registrar"] and len(extracted["registrar"]) > 45:
            extracted["registrar"] = None
    return extracted


def compute_score(item: dict[str, Any]) -> dict[str, Any]:
    """नियम-आधारित निर्णय-चेकलिस्ट स्कोर (0 ते 5 गुण)."""
    sub = item.get("subscription") or {}
    qib = fnum(sub.get("qib"))
    nii = fnum(sub.get("nii"))
    retail = fnum(sub.get("retail"))
    total = fnum(sub.get("total"))
    pe = fnum(item.get("pe"))
    peer_pe = fnum(item.get("peerPe"))
    roce = fnum(item.get("roce"))
    issue_type = str(item.get("issueType") or "").lower()
    rhp_risk = str(item.get("rhpRiskNote") or "").lower()
    is_sme = item.get("segment") == "SME"

    checks: list[dict[str, str]] = []
    points = 0
    evaluated = 0

    # 1. संस्थात्मक मागणी (QIB / Total)
    if qib is not None or (total is not None and total > 0):
        evaluated += 1
        if (qib is not None and qib >= 5.0) or (total is not None and total >= 3.0):
            points += 1
            checks.append({"label": "Institutional Demand", "state": "pass", "detail": f"QIB {qib or 0}x / Total {total or 0}x"})
        elif (qib is not None and qib >= 1.0) or (total is not None and total >= 1.0):
            checks.append({"label": "Institutional Demand", "state": "warn", "detail": f"Moderate QIB {qib or 0}x / Total {total or 0}x"})
        else:
            checks.append({"label": "Institutional Demand", "state": "fail", "detail": f"Weak QIB {qib or 0}x / Total {total or 0}x"})
    else:
        checks.append({"label": "Institutional Demand", "state": "pending", "detail": "Awaiting live bids"})

    # 2. रिटेल + NII सहभाग
    if nii is not None or retail is not None:
        evaluated += 1
        if (retail or 0) >= 1.5 and (nii or 0) >= 2.0:
            points += 1
            checks.append({"label": "Broad Participation", "state": "pass", "detail": f"NII {nii or 0}x, Retail {retail or 0}x"})
        elif (total or 0) >= 1.0 or (retail or 0) >= 1.0:
            checks.append({"label": "Broad Participation", "state": "warn", "detail": f"NII {nii or 0}x, Retail {retail or 0}x"})
        else:
            checks.append({"label": "Broad Participation", "state": "fail", "detail": f"Low NII {nii or 0}x, Retail {retail or 0}x"})
    else:
        checks.append({"label": "Broad Participation", "state": "pending", "detail": "Awaiting category data"})

    # 3. व्हॅल्युएशन (P/E vs Peer P/E)
    if pe is not None:
        evaluated += 1
        if peer_pe is not None and pe <= peer_pe * 1.15:
            points += 1
            checks.append({"label": "Valuation (P/E)", "state": "pass", "detail": f"P/E {pe} vs Peer {peer_pe}"})
        elif peer_pe is None and pe <= 30:
            points += 1
            checks.append({"label": "Valuation (P/E)", "state": "pass", "detail": f"P/E {pe} (check peer table)"})
        elif peer_pe is not None and pe <= peer_pe * 1.4:
            checks.append({"label": "Valuation (P/E)", "state": "warn", "detail": f"Premium P/E {pe} vs Peer {peer_pe}"})
        else:
            checks.append({"label": "Valuation (P/E)", "state": "fail", "detail": f"Rich P/E {pe}" + (f" vs Peer {peer_pe}" if peer_pe else "")})
    else:
        checks.append({"label": "Valuation (P/E)", "state": "pending", "detail": "Verify on Screener / RHP"})

    # 4. नफाक्षमता (ROCE)
    if roce is not None:
        evaluated += 1
        if roce >= 15:
            points += 1
            checks.append({"label": "Capital Efficiency (ROCE)", "state": "pass", "detail": f"ROCE {roce}%"})
        elif roce >= 10:
            checks.append({"label": "Capital Efficiency (ROCE)", "state": "warn", "detail": f"ROCE {roce}%"})
        else:
            checks.append({"label": "Capital Efficiency (ROCE)", "state": "fail", "detail": f"ROCE {roce}%"})
    else:
        checks.append({"label": "Capital Efficiency (ROCE)", "state": "pending", "detail": "Verify in DRHP/RHP"})

    # 5. इश्यू रचना व जोखीम
    has_red_flag = any(w in rhp_risk for w in ("high risk", "litigation", "loss-making", "negative cash", "avoid"))
    has_fresh = "fresh" in issue_type
    evaluated += 1
    if has_red_flag:
        checks.append({"label": "Issue Structure & Risk", "state": "fail", "detail": item.get("rhpRiskNote") or "Flagged in RHP note"})
    elif has_fresh and not is_sme:
        points += 1
        checks.append({"label": "Issue Structure & Risk", "state": "pass", "detail": "Includes Fresh Issue"})
    elif is_sme:
        checks.append({"label": "Issue Structure & Risk", "state": "warn", "detail": "SME IPO: higher volatility & larger lot"})
    elif "offer for sale" in issue_type:
        checks.append({"label": "Issue Structure & Risk", "state": "warn", "detail": "100% OFS: verify use of proceeds"})
    else:
        checks.append({"label": "Issue Structure & Risk", "state": "warn", "detail": "Review RHP objects before applying"})

    if evaluated <= 1 and points == 0:
        rating = "Pending Data"
    elif evaluated <= 2 and points == 1 and item.get("status") == "Upcoming":
        rating = "Pending Data"
    elif points >= 4:
        rating = "Strong"
    elif points >= 2:
        rating = "Watch"
    else:
        rating = "Caution"

    return {
        "rating": rating,
        "points": points,
        "maxPoints": 5,
        "evaluatedChecks": evaluated,
        "checks": checks,
    }


def build_search_links(company_name: str, symbol: str, overrides: dict[str, Any]) -> dict[str, str]:
    """प्रत्येक IPO साठी 8 वेबसाइट्सचे थेट किंवा शोध-दुवे तयार करतो."""
    clean_q = re.sub(r"\b(limited|ltd|private|pvt)\b\.?", "", company_name, flags=re.I).strip()
    q_enc = urllib.parse.quote_plus(clean_q or symbol)
    return {
        "chittorgarh": overrides.get("chittorgarhUrl") or f"https://www.chittorgarh.com/search/?q={q_enc}",
        "nse": f"https://www.nseindia.com/market-data/issue-information?symbol={urllib.parse.quote(symbol)}&series=EQ&type=Active",
        "screener": overrides.get("screenerUrl") or f"https://www.screener.in/company/{urllib.parse.quote(symbol)}/",
        "trendlyne": overrides.get("trendlyneUrl") or f"https://trendlyne.com/ipo/",
        "moneycontrol": overrides.get("moneycontrolUrl") or f"https://www.moneycontrol.com/ipo/",
        "groww": overrides.get("growwUrl") or f"https://groww.in/ipo",
        "ipoplatform": overrides.get("ipoPlatformUrl") or f"https://www.ipoplatform.com/",
        "valueresearch": overrides.get("valueResearchUrl") or f"https://www.valueresearchonline.com/",
    }


def load_sheet_overrides(csv_url: str) -> tuple[dict[str, dict[str, Any]], list[dict[str, Any]]]:
    """Google Sheet प्रकाशित CSV मधून overrides व customIssues वाचतो (S3)."""
    overrides: dict[str, dict[str, Any]] = {}
    custom_issues: list[dict[str, Any]] = []
    if not csv_url:
        return overrides, custom_issues
    try:
        req = urllib.request.Request(csv_url, headers=BROWSER)
        with urllib.request.urlopen(req, timeout=20) as resp:
            if resp.status != 200:
                print(f"Google Sheet CSV returned HTTP {resp.status}; skipping.")
                return overrides, custom_issues
            text = resp.read().decode("utf-8-sig")
    except Exception as exc:
        print(f"Google Sheet CSV fetch skipped: {exc}")
        return overrides, custom_issues

    reader = csv.DictReader(io.StringIO(text))
    for row in reader:
        sym = clean_text(row.get("symbol")).upper()
        if not sym:
            continue
        entry: dict[str, Any] = {}
        for key in (
            "companyName", "segment", "status", "issueStartDate", "issueEndDate",
            "priceBand", "registrar", "rhpRiskNote", "chittorgarhUrl", "screenerUrl",
            "trendlyneUrl", "moneycontrolUrl", "growwUrl", "ipoPlatformUrl",
            "valueResearchUrl", "rhpUrl",
        ):
            val = clean_text(row.get(key))
            if val:
                entry[key] = val
        for num_key in ("lotSize", "pe", "roce", "peerPe"):
            val = fnum(row.get(num_key))
            if val is not None:
                entry[num_key] = int(val) if num_key == "lotSize" else round(val, 2)
        gmp_val = clean_text(row.get("gmpValue"))
        if gmp_val:
            entry["gmpReference"] = {
                "value": gmp_val,
                "asOf": clean_text(row.get("gmpAsOf")) or None,
                "note": "Unofficial grey market indication only. Do not decide solely on GMP.",
            }
        overrides[sym] = entry
        if entry.get("companyName") and entry.get("status"):
            custom_issues.append(dict(entry, symbol=sym))
    return overrides, custom_issues


def merge_overrides(base: dict[str, Any], sheet_ov: dict[str, dict[str, Any]], sheet_custom: list[dict[str, Any]]) -> tuple[dict[str, dict[str, Any]], list[dict[str, Any]]]:
    """स्थानीय JSON व Google Sheet CSV मधील overrides एकत्र करतो."""
    merged: dict[str, dict[str, Any]] = {}
    for sym, data in (base.get("overrides") or {}).items():
        if isinstance(data, dict):
            merged[sym.upper()] = dict(data)
    for sym, data in sheet_ov.items():
        merged.setdefault(sym, {}).update(data)

    custom_by_sym: dict[str, dict[str, Any]] = {}
    for item in (base.get("customIssues") or []):
        if isinstance(item, dict) and item.get("symbol"):
            custom_by_sym[str(item["symbol"]).upper()] = dict(item)
    for item in sheet_custom:
        sym = str(item["symbol"]).upper()
        custom_by_sym.setdefault(sym, {}).update(item)
    return merged, list(custom_by_sym.values())


class NSESession:
    """NSE साठी cookie-सत्र सांभाळणारा साधा HTTP ग्राहक."""

    def __init__(self, timeout: int = 18) -> None:
        self.timeout = timeout
        self.cj = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.cj))
        self.origin = "https://www.nseindia.in"
        self.referer = NSE_ENTRY_URL

    def warmup(self) -> bool:
        headers = dict(BROWSER, Accept="text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8")
        try:
            with self.opener.open(urllib.request.Request(NSE_ENTRY_URL, headers=headers), timeout=self.timeout) as resp:
                final_url = resp.geturl()
                resp.read()
                parts = urllib.parse.urlsplit(final_url)
                if parts.scheme and parts.netloc:
                    self.origin = f"{parts.scheme}://{parts.netloc}"
                    self.referer = final_url
                return True
        except Exception as exc:
            print(f"NSE warmup failed: {exc}")
            return False

    def get_json(self, path: str) -> Any:
        url = self.origin + path
        headers = dict(BROWSER, Accept="application/json,text/plain,*/*", Referer=self.referer)
        for attempt in range(2):
            try:
                with self.opener.open(urllib.request.Request(url, headers=headers), timeout=self.timeout) as resp:
                    if resp.status == 200:
                        return json.loads(resp.read().decode("utf-8"))
                    print(f"NSE {path} returned HTTP {resp.status}")
                    return None
            except urllib.error.HTTPError as exc:
                print(f"NSE {path} HTTP error: {exc.code}")
                if exc.code < 500:
                    return None
            except Exception as exc:
                print(f"NSE {path} error (attempt {attempt + 1}): {exc}")
            time.sleep(1.5)
        return None


def registrar_url_for(name: str | None) -> str:
    """रजिस्ट्रार नावावरून अधिकृत अलॉटमेंट लिंक देतो."""
    low = (name or "").lower()
    if "kfin" in low or "karvy" in low:
        return REGISTRAR_LINKS[0]["url"]
    if "mufg" in low or "link intime" in low or "linkintime" in low:
        return REGISTRAR_LINKS[1]["url"]
    return REGISTRAR_LINKS[3]["url"]


def normalize_issue(
    raw: dict[str, Any],
    source_status: str,
    today_ist: dt.date,
    overrides: dict[str, Any],
    detail: dict[str, Any] | None = None,
) -> dict[str, Any]:
    """NSE नोंद (open/upcoming/past) एकाच प्रमाणित schema मध्ये रूपांतरित करतो."""
    symbol = clean_text(raw.get("symbol")).upper()
    company_name = clean_text(raw.get("companyName") or raw.get("company") or symbol)
    start_d = parse_nse_date(raw.get("issueStartDate") or raw.get("ipoStartDate"))
    end_d = parse_nse_date(raw.get("issueEndDate") or raw.get("ipoEndDate"))
    list_d = parse_nse_date(raw.get("listingDate"))

    sub = parse_bid_details(detail.get("bidDetails") if isinstance(detail, dict) else None)
    info = parse_issue_info(detail.get("issueInfo") if isinstance(detail, dict) else None)

    price_candidates = [
        overrides.get("priceBand"),
        raw.get("issuePrice"),
        raw.get("priceRange"),
        info.get("priceRange"),
    ]
    price_band = "TBA"
    for cand in price_candidates:
        c = clean_text(cand)
        if c and c not in ("-", "—", "N/A", "NA", "0"):
            price_band = c
            break
    if price_band != "TBA":
        price_band = re.sub(r"\bRs\.?\s*", "INR ", price_band, flags=re.I)
        price_band = re.sub(r"\s+per\s+equity\s+share.*$", "", price_band, flags=re.I).strip()
        if re.fullmatch(r"\d+(?:,\d{3})*(?:\.\d+)?", price_band):
            price_band = f"INR {price_band}"
    p_low, p_high = parse_price_bounds(price_band)

    issue_type = clean_text(overrides.get("issueType") or raw.get("issueType") or "Book Building")
    segment = clean_text(overrides.get("segment")) or detect_segment(
        raw.get("series") or raw.get("securityType"),
        raw.get("segment"),
        issue_type,
    )

    # स्थिती निश्चिती: Open / Upcoming / Closed / Listed
    status = source_status
    if overrides.get("status"):
        status = str(overrides["status"])
    elif source_status == "Past":
        if list_d is not None and list_d <= today_ist:
            status = "Listed"
        else:
            status = "Closed"
    elif source_status == "Upcoming" and start_d is not None and end_d is not None:
        if start_d <= today_ist <= end_d:
            status = "Open"
        elif end_d < today_ist:
            status = "Closed"

    lot_size = overrides.get("lotSize") or info.get("lotSize")
    registrar = clean_text(overrides.get("registrar") or info.get("registrar")) or "Verify in RHP"

    min_inv = None
    if lot_size and p_high:
        min_inv = round(float(lot_size) * float(p_high))

    issue_size_raw = clean_text(raw.get("issueSize"))
    issue_size_label = info.get("issueSizeLabel")
    if not issue_size_label and issue_size_raw and issue_size_raw != "-":
        n = fnum(issue_size_raw)
        if n is not None and p_high:
            cr_est = (n * p_high) / 1e7
            issue_size_label = f"~INR {cr_est:,.1f} Cr ({int(n):,} shares)" if cr_est >= 1 else f"{int(n):,} shares"
        else:
            issue_size_label = issue_size_raw

    item: dict[str, Any] = {
        "symbol": symbol,
        "companyName": company_name,
        "segment": segment,
        "status": status,
        "issueStartDate": fmt_date(start_d, clean_text(raw.get("issueStartDate") or raw.get("ipoStartDate") or "TBA")),
        "issueEndDate": fmt_date(end_d, clean_text(raw.get("issueEndDate") or raw.get("ipoEndDate") or "TBA")),
        "listingDate": fmt_date(list_d, "TBA"),
        "startIso": start_d.isoformat() if start_d else None,
        "endIso": end_d.isoformat() if end_d else None,
        "listingIso": list_d.isoformat() if list_d else None,
        "priceBand": price_band,
        "priceLow": p_low,
        "priceHigh": p_high,
        "lotSize": int(lot_size) if lot_size else None,
        "minInvestment": min_inv,
        "issueType": issue_type,
        "issueSize": issue_size_label or "Check RHP",
        "faceValue": info.get("faceValue"),
        "upiCutoff": info.get("upiCutoff"),
        "subscription": sub,
        "pe": fnum(overrides.get("pe")),
        "roce": fnum(overrides.get("roce")),
        "peerPe": fnum(overrides.get("peerPe")),
        "registrar": registrar,
        "registrarUrl": registrar_url_for(registrar),
        "rhpUrl": overrides.get("rhpUrl"),
        "rhpRiskNote": overrides.get("rhpRiskNote"),
        "gmpReference": overrides.get("gmpReference"),
        "links": build_search_links(company_name, symbol, overrides),
        "source": "NSE + Manual Overrides" if overrides else "NSE India",
    }
    item["score"] = compute_score(item)
    return item


def dedupe_issues(issues: list[dict[str, Any]]) -> list[dict[str, Any]]:
    """एकाच symbol चे दुहेरी IPO काढून सर्वोच्च प्राधान्य स्थिती ठेवतो."""
    prio = {"Open": 4, "Upcoming": 3, "Closed": 2, "Listed": 1}
    by_sym: dict[str, dict[str, Any]] = {}
    for item in issues:
        sym = item["symbol"]
        if not sym:
            continue
        prev = by_sym.get(sym)
        if prev is None or prio.get(item["status"], 0) > prio.get(prev["status"], 0):
            by_sym[sym] = item
    return list(by_sym.values())


def send_telegram_alerts(payload: dict[str, Any], state_path: Path = TG_STATE_JSON) -> None:
    """नवीन Open किंवा आज बंद होणाऱ्या IPO चे Telegram अलर्ट पाठवतो (S1, दुहेरी टाळून)."""
    if os.environ.get("IPO_TG_SEND_ENABLED", "").lower() != "true":
        print("Telegram IPO alert skipped (IPO_TG_SEND_ENABLED != true).")
        return
    token = os.environ.get("TELEGRAM_BOT_TOKEN", "").strip()
    chat = (os.environ.get("TELEGRAM_CHANNEL_ID") or os.environ.get("TELEGRAM_CHAT_ID") or "").strip()
    if not token or not chat:
        print("Telegram IPO alert skipped (secrets missing).")
        return

    state = load_json(state_path, {"sent": {}})
    sent: dict[str, str] = state.get("sent", {}) if isinstance(state, dict) else {}
    today_iso = dt.datetime.now(IST).date().isoformat()
    alerts: list[tuple[str, str]] = []

    for ipo in payload.get("issues", []):
        sym = ipo.get("symbol", "")
        if ipo.get("status") != "Open":
            continue
        if ipo.get("startIso") == today_iso:
            key = f"open:{sym}:{today_iso}"
            if key not in sent:
                alerts.append((key, f"🟢 NEW IPO OPEN: {ipo['companyName']} ({ipo['segment']})\nPrice Band: {ipo['priceBand']}\nCloses: {ipo['issueEndDate']}\nDashboard: https://www.advisor4u.in/ipo-decision-dashboard/"))
        elif ipo.get("endIso") == today_iso:
            key = f"close:{sym}:{today_iso}"
            if key not in sent:
                sub_total = (ipo.get("subscription") or {}).get("total")
                sub_line = f"\nSubscription: {sub_total}x" if sub_total is not None else ""
                alerts.append((key, f"⏰ LAST DAY TODAY: {ipo['companyName']} ({ipo['segment']})\nPrice Band: {ipo['priceBand']}{sub_line}\nVerify bids & RHP: https://www.advisor4u.in/ipo-decision-dashboard/"))

    if not alerts:
        print("No new IPO Telegram alerts due today.")
        return

    for key, msg in alerts:
        try:
            data = urllib.parse.urlencode({"chat_id": chat, "text": msg}).encode("utf-8")
            with urllib.request.urlopen(f"https://api.telegram.org/bot{token}/sendMessage", data=data, timeout=15) as r:
                if r.status == 200:
                    sent[key] = today_iso
                    print(f"Sent Telegram alert: {key}")
        except Exception as exc:
            print(f"Telegram send failed for {key}: {exc}")

    # जुन्या नोंदी कमी करा (शेवटच्या 200 ठेवा)
    if len(sent) > 200:
        sent = dict(list(sent.items())[-200:])
    write_json(state_path, {"sent": sent}, indent=2)


def fetch_dashboard(fetch_details: bool = True, max_past: int = DEFAULT_MAX_PAST) -> tuple[dict[str, Any] | None, bool]:
    """NSE मधून डेटा आणून संपूर्ण dashboard dict बनवतो. (payload, live_ok)."""
    now_ist = dt.datetime.now(IST)
    today_ist = now_ist.date()

    base_ov = load_json(OVERRIDES_JSON, {"overrides": {}, "customIssues": []})
    sheet_url = os.environ.get("IPO_OVERRIDES_SHEET_CSV_URL", "").strip()
    sheet_ov, sheet_custom = load_sheet_overrides(sheet_url)
    overrides_map, custom_issues = merge_overrides(base_ov, sheet_ov, sheet_custom)

    session = NSESession()
    warmed = session.warmup()
    cur_raw = session.get_json("/api/ipo-current-issue") if warmed else None
    time.sleep(REQUEST_DELAY_SEC)
    upc_raw = session.get_json("/api/all-upcoming-issues?category=ipo") if warmed else None
    time.sleep(REQUEST_DELAY_SEC)
    past_raw = session.get_json("/api/public-past-issues") if warmed else None

    if cur_raw is None and upc_raw is None and past_raw is None:
        print("All NSE endpoints failed; keeping previous snapshot.")
        return None, False

    cur_list = cur_raw if isinstance(cur_raw, list) else []
    upc_list = upc_raw if isinstance(upc_raw, list) else []
    past_list = past_raw if isinstance(past_raw, list) else []

    # अलीकडच्या तारखेनुसार past issues निवडा
    past_sorted = sorted(
        [x for x in past_list if isinstance(x, dict) and x.get("symbol")],
        key=lambda x: parse_nse_date(x.get("ipoEndDate")) or dt.date.min,
        reverse=True,
    )[:max_past]

    normalized: list[dict[str, Any]] = []
    for idx, raw in enumerate(cur_list):
        if not isinstance(raw, dict) or not raw.get("symbol"):
            continue
        sym = clean_text(raw["symbol"]).upper()
        det = None
        if fetch_details and idx < DEFAULT_MAX_DETAIL_OPEN:
            time.sleep(REQUEST_DELAY_SEC)
            det = session.get_json(f"/api/ipo-detail?symbol={urllib.parse.quote(sym)}")
        normalized.append(normalize_issue(raw, "Open", today_ist, overrides_map.get(sym, {}), det))

    for idx, raw in enumerate(upc_list):
        if not isinstance(raw, dict) or not raw.get("symbol"):
            continue
        sym = clean_text(raw["symbol"]).upper()
        det = None
        if fetch_details and idx < DEFAULT_MAX_DETAIL_OTHER:
            time.sleep(REQUEST_DELAY_SEC)
            det = session.get_json(f"/api/ipo-detail?symbol={urllib.parse.quote(sym)}")
        normalized.append(normalize_issue(raw, "Upcoming", today_ist, overrides_map.get(sym, {}), det))

    for idx, raw in enumerate(past_sorted):
        sym = clean_text(raw["symbol"]).upper()
        det = None
        if fetch_details and idx < DEFAULT_MAX_DETAIL_OTHER:
            time.sleep(REQUEST_DELAY_SEC)
            det = session.get_json(f"/api/ipo-detail?symbol={urllib.parse.quote(sym)}")
        normalized.append(normalize_issue(raw, "Past", today_ist, overrides_map.get(sym, {}), det))

    for custom in custom_issues:
        sym = clean_text(custom.get("symbol")).upper()
        if not sym:
            continue
        normalized.append(
            normalize_issue(custom, str(custom.get("status") or "Upcoming"), today_ist, overrides_map.get(sym, {}), None)
        )

    issues = dedupe_issues(normalized)
    # Open → Upcoming → Closed → Listed क्रमाने लावा
    status_order = {"Open": 0, "Upcoming": 1, "Closed": 2, "Listed": 3}
    issues.sort(
        key=lambda x: (
            status_order.get(x["status"], 9),
            x["endIso"] or "9999-99-99" if x["status"] in ("Open", "Upcoming") else "",
        )
    )

    counts = {
        "total": len(issues),
        "open": sum(1 for x in issues if x["status"] == "Open"),
        "upcoming": sum(1 for x in issues if x["status"] == "Upcoming"),
        "closed": sum(1 for x in issues if x["status"] == "Closed"),
        "listed": sum(1 for x in issues if x["status"] == "Listed"),
        "mainboard": sum(1 for x in issues if x["segment"] == "Mainboard"),
        "sme": sum(1 for x in issues if x["segment"] == "SME"),
    }

    payload = {
        "schemaVersion": 1,
        "updatedAtIst": now_ist.strftime("%d %b %Y, %H:%M IST"),
        "updatedIso": now_ist.isoformat(),
        "dataNotice": "Indicative snapshot compiled from exchange feeds and optional analyst overrides. Always verify final figures in the DRHP/RHP and official exchange/registrar portals.",
        "gmpNotice": "GMP (Grey Market Premium) is unofficial and unregulated. Never make an IPO application decision based solely on GMP.",
        "counts": counts,
        "referencePlatforms": REFERENCE_PLATFORMS,
        "registrars": REGISTRAR_LINKS,
        "issues": issues,
    }
    return payload, True


def main() -> int:
    parser = argparse.ArgumentParser(description="Fetch and build IPO decision dashboard JSON.")
    parser.add_argument("--dry-run", action="store_true", help="Do not write JSON files.")
    parser.add_argument("--no-detail", action="store_true", help="Skip per-symbol detail API calls.")
    parser.add_argument("--max-past", type=int, default=DEFAULT_MAX_PAST, help="Max recent past/closed IPOs to include.")
    parser.add_argument("--send-telegram", action="store_true", help="Evaluate S1 Telegram alerts.")
    args = parser.parse_args()

    payload, ok = fetch_dashboard(fetch_details=not args.no_detail, max_past=max(5, args.max_past))
    if not ok or payload is None:
        return 0 if OUT_JSON.exists() else 1

    print(f"IPO snapshot built: {payload['counts']}")
    if not args.dry_run:
        DATA.mkdir(parents=True, exist_ok=True)
        write_json(OUT_JSON, payload, indent=2)
        print(f"Wrote {OUT_JSON}")
        if args.send_telegram:
            send_telegram_alerts(payload)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
