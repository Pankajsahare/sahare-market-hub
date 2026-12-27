#!/usr/bin/env python3
"""
A4U IPO Decision Dashboard (v2.0.0) — डेटा गोळा व समृद्ध करणारी स्क्रिप्ट
-------------------------------------------------------------------------
स्रोत:
  1. NSE अंतर्गत JSON endpoints (Open/Upcoming/Past/Detail + Market Status).
  2. IPOPlatform सार्वजनिक sitemap व HTML पृष्ठ (P/E, ROCE, ROE, D/E, 3-वर्षीय आर्थिक तक्ता,
     Fresh vs OFS रचना, Objects of Issue, कंपनी सारांश).
  3. data/ipo_manual_overrides.json + ऐच्छिक Google Sheet CSV (S3).

टीप (§7):
  1. NSE व IPOPlatform चे हे अंतर्गत/HTML स्रोत अनधिकृत आहेत — कधीही बदलू/बंद होऊ शकतात.
  2. मर्यादित वेग (rate-limit) व GitHub Actions कॅश वापरले जाते; थेट ब्राउझरवरून कॉल होत नाही.
  3. कोणताही स्रोत अयशस्वी झाल्यास आधीची वैध data/ipo_dashboard.json सुरक्षित ठेवली जाते.
"""
from __future__ import annotations

import argparse
import csv
import datetime as dt
import html as html_lib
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

SCRIPT_DIR = Path(__file__).resolve().parent
if str(SCRIPT_DIR) not in sys.path:
    sys.path.insert(0, str(SCRIPT_DIR))

from common import BROWSER, DATA, IST, fnum, load_json, write_json  # noqa: E402

NSE_ENTRY_URL = "https://www.nseindia.com/market-data/all-upcoming-issues-ipo"
IPOP_SITEMAP_URL = "https://www.ipoplatform.com/sitemaps/ipo.xml"
OUT_JSON = DATA / "ipo_dashboard.json"
OVERRIDES_JSON = DATA / "ipo_manual_overrides.json"
TG_STATE_JSON = DATA / "ipo_tg_state.json"

DEFAULT_MAX_PAST = 28
DEFAULT_MAX_DETAIL_OPEN = 15
DEFAULT_MAX_DETAIL_OTHER = 10
DEFAULT_MAX_ENRICH = 20
REQUEST_DELAY_SEC = 0.4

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
        "bestFor": "Financials & KPIs",
        "summary": "3-year financials, DRHP/RHP highlights, objects of issue, and post-listing trackers.",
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

EXTENDED_REGISTRAR_URLS: tuple[tuple[tuple[str, ...], str], ...] = (
    (("kfin", "karvy"), "https://ipostatus.kfintech.com/"),
    (("mufg", "link intime", "linkintime"), "https://in.mpms.mufg.com/Initial_Offer/public-issues.html"),
    (("bigshare",), "https://ipo.bigshareonline.com/IPO_Status.html"),
    (("cameo",), "https://ipo.cameoindia.com/"),
    (("purva",), "https://www.purvashare.com/investor-service/ipo-query"),
    (("skyline",), "https://www.skylinerta.com/ipo.php"),
)


def is_equity_ipo(raw: dict[str, Any]) -> bool:
    """NCD / बॉन्ड / डिबेंचर नोंदी (उदा. '9AEL29') इक्विटी IPO बोर्डातून वगळतो."""
    sym = clean_text(raw.get("symbol")).upper()
    if not sym:
        return False
    # NSE NCD/Bond symbols typically start with coupon digits (e.g. 9AEL29, 85IIFL28)
    if re.match(r"^\d+[A-Z0-9]+$", sym) and len(sym) >= 5:
        return False
    series = clean_text(raw.get("series") or raw.get("securityType")).upper()
    if series in ("NC", "NCD", "BOND", "DEBT", "GS", "TB", "SG"):
        return False
    issue_type = clean_text(raw.get("issueType")).lower()
    if any(k in issue_type for k in ("ncd", "debenture", "bond", "debt")):
        return False
    return True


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
    """तारीख वाचायला सोप्या English स्वरूपात देतो."""
    if d is None:
        return fallback
    return d.strftime("%d %b %Y")


def parse_price_bounds(price_band: str | None) -> tuple[float | None, float | None]:
    """'INR 100 to INR 106' मधून किमान व कमाल किंमत काढतो."""
    if not price_band:
        return None, None
    nums = [float(x.replace(",", "")) for x in re.findall(r"\d+(?:,\d{3})*(?:\.\d+)?", str(price_band))]
    if not nums:
        return None, None
    if len(nums) == 1:
        return nums[0], nums[0]
    return min(nums[0], nums[1]), max(nums[0], nums[1])


def detect_segment(raw_series: str | None, raw_segment: str | None = None, issue_type: str | None = None) -> str:
    """series/segment वरून Mainboard की SME ठरवतो."""
    combined = " ".join(str(x or "") for x in (raw_series, raw_segment, issue_type)).upper()
    if "SME" in combined or "EMERGE" in combined:
        return "SME"
    return "Mainboard"


def clean_text(val: Any) -> str:
    """HTML entities, अवतरण चिन्हे व अतिरिक्त spaces स्वच्छ करतो."""
    if val is None:
        return ""
    s = html_lib.unescape(str(val)).strip()
    if len(s) >= 2 and s[0] == '"' and s[-1] == '"':
        s = s[1:-1].strip()
    return re.sub(r"\s+", " ", s)


def strip_html(fragment: str) -> str:
    """HTML टॅग्स काढून वाचण्याजोगा मजकूर देतो."""
    txt = html_lib.unescape(re.sub(r"<[^>]+>", " ", fragment or ""))
    return re.sub(r"\s+", " ", txt.replace("\xa0", " ")).strip()


def slug_tokens(name: str) -> list[str]:
    """कंपनी नावातून मुख्य जुळवणी tokens तयार करतो."""
    s = re.sub(r"\b(limited|ltd|private|pvt|ipo|india|the|and|of)\b", " ", name.lower())
    s = re.sub(r"[^a-z0-9]+", " ", s)
    return [t for t in s.split() if len(t) >= 2]


def parse_bid_details(bid_details: list[dict[str, Any]] | None) -> dict[str, float | None]:
    """bidDetails मधून मुख्य QIB, NII, Retail, Employee व Total सबस्क्रिप्शन काढतो."""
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
            elif not extracted["registrar"] and all(k not in title for k in ("email", "phone", "website", "contact", "fax")):
                extracted["registrar"] = val
        elif title == "issue size":
            extracted["issueSizeLabel"] = val[:220]
        elif title == "price range":
            extracted["priceRange"] = val
        elif "upi mandate" in title and "cut-off" in title:
            m = re.search(r"^[^(]+\([^)]+\)", val)
            extracted["upiCutoff"] = m.group(0).strip() if m else val[:60]

    reg_low = (extracted["registrar"] or "").lower()
    if not extracted["registrar"] or any(k in reg_low for k in ("park", "vikhroli", "gachibowli", "embassy", "tower")):
        probe = f"{reg_low} {registrar_addr.lower()}"
        if any(k in probe for k in ("mufg", "link intime", "247 park", "embassy 247", "vikhroli")):
            extracted["registrar"] = "MUFG Intime (Link Intime)"
        elif any(k in probe for k in ("kfin", "karvy", "selenium", "gachibowli")):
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
        elif extracted["registrar"] and len(extracted["registrar"]) > 48:
            extracted["registrar"] = None
    return extracted


def parse_fresh_ofs_split(fresh_vs_ofs: str | None) -> tuple[float | None, float | None, int | None, int | None]:
    """'INR 300.00 Cr / INR 135.00 Cr' मधून Fresh व OFS रक्कम व टक्केवारी काढतो."""
    if not fresh_vs_ofs or "/" not in fresh_vs_ofs:
        return None, None, None, None
    left, right = fresh_vs_ofs.split("/", 1)
    f_val = fnum(re.sub(r"[^0-9.]", "", left)) if re.search(r"\d", left) else None
    o_val = fnum(re.sub(r"[^0-9.]", "", right)) if re.search(r"\d", right) else None
    if f_val is None and o_val is None:
        return None, None, None, None
    f_val = f_val or 0.0
    o_val = o_val or 0.0
    tot = f_val + o_val
    if tot <= 0:
        return f_val, o_val, None, None
    f_pct = round((f_val / tot) * 100)
    return round(f_val, 2), round(o_val, 2), f_pct, 100 - f_pct


def parse_ipoplatform_html(html: str) -> dict[str, Any]:
    """IPOPlatform HTML मधून आर्थिक तक्ता, KPIs, Fresh/OFS व Objects काढतो."""
    no_script = re.sub(r"<script.*?</script>|<style.*?</style>|<!--.*?-->", " ", html, flags=re.I | re.S)
    out: dict[str, Any] = {}

    m = re.search(r"IPO Info,\s*Size,\s*Subscription(.*?)(?:IPO Financial Highlights|About\s+)", no_script, re.I | re.S)
    if m:
        txt = strip_html(m.group(1))
        ms = re.search(r"size\s+is\s*(?:₹|INR|Rs\.?)?\s*([\d,.]+\s*Cr)", txt, re.I)
        if ms:
            out["issueSizeCr"] = f"INR {ms.group(1).strip()}"
        mf = re.search(r"Fresh\s+issue\s*/\s*OFS\s*(.*?)(?:PE\s+multiple|Face\s+value|Subscription|$)", txt, re.I)
        if mf:
            val = mf.group(1).strip(" :-").replace("₹", "INR ")
            if "/" in val:
                out["freshVsOfs"] = re.sub(r"\s+", " ", val)
                f_cr, o_cr, f_pct, o_pct = parse_fresh_ofs_split(out["freshVsOfs"])
                if f_pct is not None:
                    out["freshCr"] = f_cr
                    out["ofsCr"] = o_cr
                    out["freshPct"] = f_pct
                    out["ofsPct"] = o_pct
        mpe = re.search(r"PE\s+multiple\s*([\d.]+)", txt, re.I)
        if mpe:
            pe_v = fnum(mpe.group(1))
            if pe_v is not None and 0 < pe_v < 1000:
                out["pe"] = round(pe_v, 2)
        mfv = re.search(r"Face\s+value\s*(?:₹|INR|Rs\.?)?\s*([\d.]+)", txt, re.I)
        if mfv:
            out["faceValue"] = f"INR {mfv.group(1)}"

    mk = re.search(r"<h2[^>]*>\s*IPO KPIs\s*</h2>(.*?)(?:<h2|View Full Details)", no_script, re.I | re.S)
    if mk:
        kt = strip_html(mk.group(1))
        kpis: dict[str, float] = {}
        for key, pat in (
            ("roe", r"\bROE\s*(-?[\d.]+)%"),
            ("roce", r"\bROCE\s*(-?[\d.]+)%"),
            ("de", r"\bD/E\s*([\d.]+)x"),
            ("patMargin", r"\bPAT\s+margin\s*(-?[\d.]+)%"),
            ("ebitdaMargin", r"\bEBITDA\s+margin\s*(-?[\d.]+)%"),
            ("pbv", r"\bP/BV\s*([\d.]+)x"),
            ("pe", r"\bP/E\s*([\d.]+)x?"),
            ("eps", r"\bEPS\s*(?:₹|INR)?\s*(-?[\d.]+)"),
        ):
            mm = re.search(pat, kt, re.I)
            if mm:
                val = fnum(mm.group(1))
                if val is not None:
                    kpis[key] = round(val, 2)
        if kpis:
            out["kpis"] = kpis
            if "roce" in kpis:
                out["roce"] = kpis["roce"]
            if "pe" not in out and "pe" in kpis and kpis["pe"] > 0:
                out["pe"] = kpis["pe"]

    tables = re.findall(r"<table[^>]*>(.*?)</table>", no_script, re.I | re.S)
    for tbl in tables:
        rows = [
            [strip_html(c) for c in re.findall(r"<t[hd][^>]*>(.*?)</t[hd]>", r, re.I | re.S)]
            for r in re.findall(r"<tr[^>]*>(.*?)</tr>", tbl, re.I | re.S)
        ]
        rows = [r for r in rows if any(r)]
        if not rows:
            continue
        hdr = " ".join(rows[0]).lower()
        first_col = " ".join(r[0].lower() for r in rows[1:] if r)
        if "particulars" in hdr and ("fy" in hdr or "revenue" in first_col):
            out["financials"] = {
                "headers": [h.replace("₹", "INR") for h in rows[0][:5]],
                "rows": [[c.replace("₹", "INR") for c in r[:5]] for r in rows[1:5]],
            }
        elif "particulars" in hdr and "amount" in hdr and "objectives" not in out:
            objs = []
            for r in rows[1:5]:
                if len(r) >= 2 and r[0]:
                    amt = r[1].replace("[●]", "TBD").replace("₹", "INR ").strip()
                    objs.append({"label": r[0][:95], "amount": amt})
            if objs:
                out["objectives"] = objs

    ma = re.search(r"<h2[^>]*>\s*About\s+[^<]+</h2>(.*?)(?:<h3|<h2)", no_script, re.I | re.S)
    if ma:
        at = strip_html(ma.group(1))
        for sentence in re.split(r"(?<=\.)\s+", at):
            s_clean = re.sub(r"^.*?Sub\s+Sector:\s*", "", sentence, flags=re.I).strip()
            if len(s_clean) >= 50:
                out["about"] = (s_clean[:230].rsplit(" ", 1)[0].rstrip(" ,;:-") + "…") if len(s_clean) > 230 else s_clean
                break

    ml = re.search(r"Listing\s+Gain\s*[:\-]?\s*([+-]?[\d.]+\s*%)", no_script, re.I)
    if ml:
        out["listingGain"] = ml.group(1).replace(" ", "")

    return out


def fetch_ipoplatform_index(timeout: int = 15) -> list[tuple[str, list[str], str]]:
    """IPOPlatform sitemap मधून (slug, tokens, url) यादी आणतो."""
    headers = dict(BROWSER, Accept="application/xml,text/xml,*/*")
    try:
        with urllib.request.urlopen(urllib.request.Request(IPOP_SITEMAP_URL, headers=headers), timeout=timeout) as r:
            if r.status != 200:
                return []
            xml = r.read().decode("utf-8", errors="replace")
    except Exception as exc:
        print(f"IPOPlatform sitemap skipped: {exc}")
        return []

    out: list[tuple[str, list[str], str]] = []
    for url in re.findall(r"<loc>(https://www\.ipoplatform\.com/ipo/([^/<]+)/\d+)</loc>", xml):
        full_url, slug = url[0], url[1].lower()
        out.append((slug, slug_tokens(slug), full_url))
    return out


def match_ipoplatform_url(company_name: str, index: list[tuple[str, list[str], str]]) -> str | None:
    """कंपनीच्या नावावरून सर्वोत्तम IPOPlatform detail URL शोधतो."""
    q_toks = slug_tokens(company_name)
    if not q_toks or not index:
        return None
    q_set = set(q_toks)
    best_url: str | None = None
    best_score = 0.0
    for slug, toks, url in index:
        if not toks:
            continue
        t_set = set(toks)
        overlap = len(q_set & t_set)
        if overlap == 0:
            continue
        # मुख्य नाव (पहिले 2 tokens) जुळण्यास प्राधान्य
        if q_toks[0] != toks[0] and overlap < 2:
            continue
        score = overlap / max(len(q_set), len(t_set))
        if q_toks == toks:
            score = 2.0
        elif toks[:len(q_toks)] == q_toks:
            score += 0.35
        if score > best_score and score >= 0.6:
            best_score = score
            best_url = url
    return best_url


def fetch_ipoplatform_detail(url: str, timeout: int = 15) -> dict[str, Any]:
    """IPOPlatform detail पान आणून parse करतो."""
    headers = dict(BROWSER, Accept="text/html,application/xhtml+xml")
    try:
        with urllib.request.urlopen(urllib.request.Request(url, headers=headers), timeout=timeout) as r:
            if r.status != 200:
                return {}
            body = r.read().decode("utf-8", errors="replace")
            return parse_ipoplatform_html(body)
    except Exception as exc:
        print(f"IPOPlatform detail skipped ({url}): {exc}")
        return {}


def compute_score(item: dict[str, Any]) -> dict[str, Any]:
    """नियम-आधारित 5-मुद्द्यांचा निर्णय-चेकलिस्ट स्कोर (0 ते 5 गुण)."""
    sub = item.get("subscription") or {}
    qib = fnum(sub.get("qib"))
    nii = fnum(sub.get("nii"))
    retail = fnum(sub.get("retail"))
    total = fnum(sub.get("total"))
    pe = fnum(item.get("pe"))
    peer_pe = fnum(item.get("peerPe"))
    roce = fnum(item.get("roce"))
    issue_type = str(item.get("issueType") or "").lower()
    fresh_pct = item.get("freshPct")
    rhp_risk = str(item.get("rhpRiskNote") or "").lower()
    is_sme = item.get("segment") == "SME"

    checks: list[dict[str, str]] = []
    points = 0
    evaluated = 0

    # 1. संस्थात्मक मागणी (QIB / Total)
    # Treat 0.0 placeholders when no real bids are recorded (or issue is Upcoming) as pending, NOT fail.
    has_bid_signal = (qib is not None and qib > 0) or (total is not None and total > 0)
    if has_bid_signal and item.get("status") != "Upcoming":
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
    has_part_signal = (nii is not None and nii > 0) or (retail is not None and retail > 0) or (total is not None and total > 0)
    if has_part_signal and item.get("status") != "Upcoming":
        evaluated += 1
        if (retail or 0) >= 1.5 and (nii or 0) >= 2.0:
            points += 1
            checks.append({"label": "Broad Participation", "state": "pass", "detail": f"NII {nii or 0}x, Retail {retail or 0}x"})
        elif (total or 0) >= 1.0 or (retail or 0) >= 1.0:
            checks.append({"label": "Broad Participation", "state": "warn", "detail": f"NII {nii or 0}x, Retail {retail or 0}x"})
        else:
            checks.append({"label": "Broad Participation", "state": "fail", "detail": f"Low NII {nii or 0}x, Retail {retail or 0}x"})
    else:
        checks.append({"label": "Broad Participation", "state": "pending", "detail": "Awaiting category bids"})

    # 3. व्हॅल्युएशन (P/E)
    if pe is not None:
        evaluated += 1
        if peer_pe is not None and pe <= peer_pe * 1.15:
            points += 1
            checks.append({"label": "Valuation (P/E)", "state": "pass", "detail": f"P/E {pe}x vs Peer {peer_pe}x"})
        elif peer_pe is None and pe <= 30:
            points += 1
            checks.append({"label": "Valuation (P/E)", "state": "pass", "detail": f"P/E {pe}x (reasonable zone)"})
        elif (peer_pe is not None and pe <= peer_pe * 1.4) or (peer_pe is None and pe <= 42):
            checks.append({"label": "Valuation (P/E)", "state": "warn", "detail": f"Premium P/E {pe}x" + (f" vs Peer {peer_pe}x" if peer_pe else "")})
        else:
            checks.append({"label": "Valuation (P/E)", "state": "fail", "detail": f"Rich P/E {pe}x" + (f" vs Peer {peer_pe}x" if peer_pe else "")})
    else:
        checks.append({"label": "Valuation (P/E)", "state": "pending", "detail": "Check RHP valuation"})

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
        checks.append({"label": "Capital Efficiency (ROCE)", "state": "pending", "detail": "Check DRHP/RHP ratios"})

    # 5. इश्यू रचना व जोखीम
    has_red_flag = any(w in rhp_risk for w in ("high risk", "litigation", "loss-making", "negative cash", "avoid"))
    has_fresh = ("fresh" in issue_type) or (fresh_pct is not None and fresh_pct > 0)
    is_pure_ofs = (fresh_pct == 0) or ("offer for sale" in issue_type and "fresh" not in issue_type)
    evaluated += 1
    if has_red_flag:
        checks.append({"label": "Issue Structure & Risk", "state": "fail", "detail": item.get("rhpRiskNote") or "Flagged in RHP note"})
    elif has_fresh and not is_sme:
        points += 1
        detail_txt = f"{fresh_pct}% Fresh Issue" if fresh_pct is not None else "Includes Fresh Issue"
        checks.append({"label": "Issue Structure & Risk", "state": "pass", "detail": detail_txt})
    elif is_sme:
        checks.append({"label": "Issue Structure & Risk", "state": "warn", "detail": "SME IPO: larger lot & liquidity risk"})
    elif is_pure_ofs:
        checks.append({"label": "Issue Structure & Risk", "state": "warn", "detail": "100% OFS: verify exit rationale"})
    else:
        checks.append({"label": "Issue Structure & Risk", "state": "warn", "detail": "Review RHP objects of issue"})

    if evaluated <= 1:
        rating = "Pending Data"
    elif evaluated <= 2 and item.get("status") == "Upcoming":
        rating = "Pending Data"
    elif re.search(r"\b(invit|reit)\b", str(item.get("companyName") or ""), re.I) and pe is None and roce is None:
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
            "priceBand", "registrar", "rhpRiskNote", "ipoPlatformUrl", "rhpUrl",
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


def parse_market_context(ms_raw: dict[str, Any] | None) -> dict[str, Any] | None:
    """NSE /api/marketStatus मधून लहान NIFTY 50 + MCap संदर्भ काढतो."""
    if not isinstance(ms_raw, dict):
        return None
    states = ms_raw.get("marketState") or []
    cap_mkt = states[0] if states and isinstance(states[0], dict) else {}
    mcap = ms_raw.get("marketcap") if isinstance(ms_raw.get("marketcap"), dict) else {}
    if not cap_mkt and not mcap:
        return None
    return {
        "index": cap_mkt.get("index") or "NIFTY 50",
        "last": round(fnum(cap_mkt.get("last")) or 0.0, 2) if cap_mkt.get("last") is not None else None,
        "change": round(fnum(cap_mkt.get("variation")) or 0.0, 2) if cap_mkt.get("variation") is not None else None,
        "percentChange": round(fnum(cap_mkt.get("percentChange")) or 0.0, 2) if cap_mkt.get("percentChange") is not None else None,
        "status": cap_mkt.get("marketStatus") or "Close",
        "tradeDate": cap_mkt.get("tradeDate") or "",
        "marketCapLakhsCr": mcap.get("marketCapinLACCRRupeesFormatted"),
    }


def registrar_url_for(name: str | None) -> str:
    """रजिस्ट्रार नावावरून अधिकृत अलॉटमेंट लिंक देतो."""
    low = (name or "").lower()
    for keywords, url in EXTENDED_REGISTRAR_URLS:
        if any(k in low for k in keywords):
            return url
    return REGISTRAR_LINKS[3]["url"]


def normalize_issue(
    raw: dict[str, Any],
    source_status: str,
    today_ist: dt.date,
    overrides: dict[str, Any],
    detail: dict[str, Any] | None = None,
    enriched: dict[str, Any] | None = None,
) -> dict[str, Any]:
    """NSE + IPOPlatform + मॅन्युअल नोंदी एकाच प्रमाणित schema मध्ये एकत्र करतो."""
    enr = enriched or {}
    symbol = clean_text(raw.get("symbol")).upper()
    company_name = clean_text(raw.get("companyName") or raw.get("company") or symbol)
    start_d = parse_nse_date(raw.get("issueStartDate") or raw.get("ipoStartDate"))
    end_d = parse_nse_date(raw.get("issueEndDate") or raw.get("ipoEndDate"))
    list_d = parse_nse_date(raw.get("listingDate"))

    sub = parse_bid_details(detail.get("bidDetails") if isinstance(detail, dict) else None)
    info = parse_issue_info(detail.get("issueInfo") if isinstance(detail, dict) else None)

    price_band = "TBA"
    for cand in (overrides.get("priceBand"), raw.get("issuePrice"), raw.get("priceRange"), info.get("priceRange")):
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

    status = source_status
    if overrides.get("status"):
        status = str(overrides["status"])
    elif source_status == "Past":
        status = "Listed" if (list_d is not None and list_d <= today_ist) else "Closed"
    elif source_status == "Upcoming" and start_d is not None and end_d is not None:
        if start_d <= today_ist <= end_d:
            status = "Open"
        elif end_d < today_ist:
            status = "Closed"

    lot_size = overrides.get("lotSize") or info.get("lotSize")
    registrar = clean_text(overrides.get("registrar") or info.get("registrar")) or "Verify in RHP"
    min_inv = round(float(lot_size) * float(p_high)) if (lot_size and p_high) else None

    issue_size_label = enr.get("issueSizeCr") or info.get("issueSizeLabel")
    if not issue_size_label:
        issue_size_raw = clean_text(raw.get("issueSize"))
        if issue_size_raw and issue_size_raw != "-":
            n = fnum(issue_size_raw)
            if n is not None and p_high:
                cr_est = (n * p_high) / 1e7
                issue_size_label = f"~INR {cr_est:,.1f} Cr" if cr_est >= 1 else f"{int(n):,} shares"
            else:
                issue_size_label = issue_size_raw

    pe = fnum(overrides.get("pe")) if overrides.get("pe") is not None else fnum(enr.get("pe"))
    roce = fnum(overrides.get("roce")) if overrides.get("roce") is not None else fnum(enr.get("roce"))

    slug_base = re.sub(r"[^a-z0-9]+", "-", company_name.lower()).strip("-")
    slug = slug_base or re.sub(r"[^a-z0-9]+", "-", symbol.lower()).strip("-")

    item: dict[str, Any] = {
        "symbol": symbol,
        "slug": slug,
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
        "freshVsOfs": enr.get("freshVsOfs"),
        "freshPct": enr.get("freshPct"),
        "ofsPct": enr.get("ofsPct"),
        "faceValue": enr.get("faceValue") or info.get("faceValue"),
        "upiCutoff": info.get("upiCutoff"),
        "subscription": sub,
        "pe": pe,
        "roce": roce,
        "peerPe": fnum(overrides.get("peerPe")),
        "kpis": enr.get("kpis"),
        "financials": enr.get("financials"),
        "objectives": enr.get("objectives"),
        "about": enr.get("about"),
        "listingGain": enr.get("listingGain"),
        "registrar": registrar,
        "registrarUrl": registrar_url_for(registrar),
        "rhpUrl": overrides.get("rhpUrl"),
        "rhpRiskNote": overrides.get("rhpRiskNote"),
        "gmpReference": overrides.get("gmpReference"),
        "source": "NSE + IPOPlatform" if enr else ("NSE + Overrides" if overrides else "NSE India"),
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

    if len(sent) > 200:
        sent = dict(list(sent.items())[-200:])
    write_json(state_path, {"sent": sent}, indent=2)


def fetch_dashboard(fetch_details: bool = True, enrich_financials: bool = True, max_past: int = DEFAULT_MAX_PAST) -> tuple[dict[str, Any] | None, bool]:
    """NSE + IPOPlatform मधून समृद्ध IPO dashboard JSON बनवतो."""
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
    time.sleep(REQUEST_DELAY_SEC)
    ms_raw = session.get_json("/api/marketStatus") if warmed else None

    if cur_raw is None and upc_raw is None and past_raw is None:
        print("All NSE endpoints failed; keeping previous snapshot.")
        return None, False

    cur_list = cur_raw if isinstance(cur_raw, list) else []
    upc_list = upc_raw if isinstance(upc_raw, list) else []
    past_list = past_raw if isinstance(past_raw, list) else []
    market_context = parse_market_context(ms_raw)

    ipop_index = fetch_ipoplatform_index() if enrich_financials else []
    enriched_count = 0

    def maybe_enrich(company_name: str, ov: dict[str, Any]) -> dict[str, Any]:
        nonlocal enriched_count
        if not enrich_financials or enriched_count >= DEFAULT_MAX_ENRICH:
            return {}
        target_url = ov.get("ipoPlatformUrl") or match_ipoplatform_url(company_name, ipop_index)
        if not target_url:
            return {}
        time.sleep(REQUEST_DELAY_SEC)
        res = fetch_ipoplatform_detail(str(target_url))
        if res:
            enriched_count += 1
        return res

    past_sorted = sorted(
        [x for x in past_list if isinstance(x, dict) and is_equity_ipo(x)],
        key=lambda x: parse_nse_date(x.get("ipoEndDate")) or dt.date.min,
        reverse=True,
    )[:max_past]

    normalized: list[dict[str, Any]] = []
    for idx, raw in enumerate(cur_list):
        if not isinstance(raw, dict) or not is_equity_ipo(raw):
            continue
        sym = clean_text(raw["symbol"]).upper()
        name = clean_text(raw.get("companyName") or sym)
        ov = overrides_map.get(sym, {})
        det = None
        if fetch_details and idx < DEFAULT_MAX_DETAIL_OPEN:
            time.sleep(REQUEST_DELAY_SEC)
            det = session.get_json(f"/api/ipo-detail?symbol={urllib.parse.quote(sym)}")
        normalized.append(normalize_issue(raw, "Open", today_ist, ov, det, maybe_enrich(name, ov)))

    for idx, raw in enumerate(upc_list):
        if not isinstance(raw, dict) or not is_equity_ipo(raw):
            continue
        sym = clean_text(raw["symbol"]).upper()
        name = clean_text(raw.get("companyName") or sym)
        ov = overrides_map.get(sym, {})
        det = None
        if fetch_details and idx < DEFAULT_MAX_DETAIL_OTHER:
            time.sleep(REQUEST_DELAY_SEC)
            det = session.get_json(f"/api/ipo-detail?symbol={urllib.parse.quote(sym)}")
        normalized.append(normalize_issue(raw, "Upcoming", today_ist, ov, det, maybe_enrich(name, ov)))

    for idx, raw in enumerate(past_sorted):
        sym = clean_text(raw["symbol"]).upper()
        name = clean_text(raw.get("company") or raw.get("companyName") or sym)
        ov = overrides_map.get(sym, {})
        det = None
        if fetch_details and idx < DEFAULT_MAX_DETAIL_OTHER:
            time.sleep(REQUEST_DELAY_SEC)
            det = session.get_json(f"/api/ipo-detail?symbol={urllib.parse.quote(sym)}")
        normalized.append(normalize_issue(raw, "Past", today_ist, ov, det, maybe_enrich(name, ov)))

    for custom in custom_issues:
        sym = clean_text(custom.get("symbol")).upper()
        if not sym:
            continue
        ov = overrides_map.get(sym, {})
        normalized.append(normalize_issue(custom, str(custom.get("status") or "Upcoming"), today_ist, ov, None, {}))

    issues = dedupe_issues(normalized)
    status_order = {"Open": 0, "Upcoming": 1, "Closed": 2, "Listed": 3}
    issues.sort(
        key=lambda x: (
            status_order.get(x["status"], 9),
            (x["endIso"] or "9999-99-99") if x["status"] in ("Open", "Upcoming") else -int((x["endIso"] or "0000-00-00").replace("-", "")),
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
        "enriched": sum(1 for x in issues if x.get("financials") or x.get("kpis")),
    }

    payload = {
        "schemaVersion": 2,
        "updatedAtIst": now_ist.strftime("%d %b %Y, %H:%M IST"),
        "updatedIso": now_ist.isoformat(),
        "dataNotice": "Indicative snapshot compiled from exchange feeds and public IPO filings/summaries. Always verify final figures in the official DRHP/RHP and registrar portals.",
        "gmpNotice": "GMP (Grey Market Premium) is unofficial and unregulated. Never make an IPO application decision based solely on GMP.",
        "marketContext": market_context,
        "counts": counts,
        "registrars": REGISTRAR_LINKS,
        "issues": issues,
    }
    return payload, True


def main() -> int:
    parser = argparse.ArgumentParser(description="Fetch and build enriched IPO decision dashboard JSON (v2.0.0).")
    parser.add_argument("--dry-run", action="store_true", help="Do not write JSON files.")
    parser.add_argument("--no-detail", action="store_true", help="Skip NSE per-symbol detail API calls.")
    parser.add_argument("--no-enrich", action="store_true", help="Skip IPOPlatform financial enrichment.")
    parser.add_argument("--max-past", type=int, default=DEFAULT_MAX_PAST, help="Max recent past/closed IPOs to include.")
    parser.add_argument("--send-telegram", action="store_true", help="Evaluate S1 Telegram alerts.")
    args = parser.parse_args()

    payload, ok = fetch_dashboard(
        fetch_details=not args.no_detail,
        enrich_financials=not args.no_enrich,
        max_past=max(5, args.max_past),
    )
    if not ok or payload is None:
        return 0 if OUT_JSON.exists() else 1

    print(f"IPO v2 snapshot built: {payload['counts']}")
    if payload.get("marketContext"):
        mc = payload["marketContext"]
        print(f"Market context: {mc['index']} {mc['last']} ({mc['percentChange']}%) | Status: {mc['status']} | MCap: {mc['marketCapLakhsCr']} L Cr")
    if not args.dry_run:
        DATA.mkdir(parents=True, exist_ok=True)
        write_json(OUT_JSON, payload, indent=2)
        print(f"Wrote {OUT_JSON}")
        if args.send_telegram:
            send_telegram_alerts(payload)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
