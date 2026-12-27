# IPO Decision Dashboard — मार्गदर्शक (मराठी)

या फोल्डरमधील फाइल `www.advisor4u.in/ipo-decision-dashboard/` पानासाठी तयार केली आहे.

## 1. WPCode मध्ये जोडण्याची पद्धत
1. WP Dashboard → डावा मेनू `Code Snippets` → `+ Add Snippet` → `Add Your Custom Code`.
2. **Code Type:** `PHP Snippet` निवडा.
3. `a4u-ipo-dashboard.php` मधील कोड paste करा *(WPCode च्या एडिटरमध्ये पहिली `<?php` ओळ वगळून paste करा)* आणि **Insert Method:** `Auto Insert` → `Run Everywhere` ठेवा, नाव `A4U IPO Decision Dashboard` द्या व **Active** करून Save करा.
4. WP Dashboard → `Pages` → `Add New`:
   - **Title:** `IPO Decision Dashboard`
   - **Slug:** `ipo-decision-dashboard`
   - Content block मध्ये फक्त `[a4u_ipo_dashboard]` paste करा व **Publish** करा.
5. LiteSpeed Cache असल्यास `LiteSpeed` → `Toolbox` → `Purge By URL` मधून फक्त `/ipo-decision-dashboard/` साफ करा (Global `CSS Combine External and Inline` सेटिंग बदलू नका).

## 2. S3 — Google Sheet मधून मॅन्युअल माहिती भरणे (P/E, ROCE, Registrar, अनधिकृत GMP)
1. Google Sheet तयार करा आणि पहिली ओळ `data/ipo_manual_overrides_template.csv` मधील स्तंभ (headers) जशीच्या तशी ठेवा.
2. **File → Share → Publish to web → CSV** करा आणि मिळालेली लिंक कॉपी करा.
3. GitHub repo `sahare-market-hub` → **Settings → Secrets and variables → Actions → Variables** मध्ये:
   - नाव: `IPO_OVERRIDES_SHEET_CSV_URL`
   - Value: Google Sheet CSV लिंक
4. पर्यायीरीत्या थेट `data/ipo_manual_overrides.json` मध्येही `overrides` (symbol नुसार) आणि `customIssues` (BSE-only/SME साठी) भरता येते.

## 3. S1 — Telegram अलर्ट सुरू करणे (सुरक्षित चाचणीनंतर)
- GitHub repo `sahare-market-hub` → **Actions → Update IPO Decision Dashboard → Run workflow** मध्ये `send_telegram = true` करून आधी स्वतःच्या चाचणी chat वर खात्री करा.
- रोज स्वयंचलित पाठवायचे असल्यास Repo **Variables** मध्ये `IPO_TG_SEND_ENABLED` = `true` करा. (Bots/Secrets: आधीचे `TELEGRAM_BOT_TOKEN`, `TELEGRAM_CHANNEL_ID`/`TELEGRAM_CHAT_ID` वापरले जातात — कोडमध्ये कोणतेही token नाही.)

## 4. S5 — अंतर्गत जोडणी (Hub-links — तयार HTML नमुने)
Home पान आणि `/stocks/` पानावर खालीलपैकी योग्य जागी दुवा जोडा (`target="_blank"` नाही, relative path):
- `<a href="/ipo-decision-dashboard/" data-sw-cta="home_to_ipo">Check live IPO demand &amp; allotment links</a>`
- `<a href="/ipo-decision-dashboard/" data-sw-cta="stocks_to_ipo">Open IPO Decision Dashboard</a>`

## 5. TODO [मॅन्युअल बदल]
- `TODO [मॅन्युअल बदल]: WPCode प्रकाशित आवृत्ती नोंदवा | उदा.: 1.0.0 ← येथे बदला`
  - कुठे मिळेल: `WP Dashboard → Code Snippets → A4U IPO Decision Dashboard`
  - न बदलल्यास: पुढच्या बदलावेळी चुकीची आवृत्ती गृहीत धरली जाऊ शकते.
- `TODO [मॅन्युअल बदल]: IPO_OVERRIDES_SHEET_CSV_URL (ऐच्छिक) | उदा.: https://docs.google.com/spreadsheets/d/.../pub?output=csv ← येथे बदला`
  - कुठे मिळेल: `GitHub → sahare-market-hub → Settings → Secrets and variables → Actions → Variables`
  - न बदलल्यास: स्क्रिप्ट फक्त NSE डेटा + `data/ipo_manual_overrides.json` वापरेल (एरर येत नाही).
