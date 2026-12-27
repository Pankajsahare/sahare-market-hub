<?php
/**
 * A4U | IPO Decision Dashboard (Shortcode: [a4u_ipo_dashboard])
 * Version: 2.0.0
 *
 * बदल (v2.0.0):
 *  - प्रत्येक IPO कार्डवर 5-point checklist, KPIs, 3-वर्षीय आर्थिक तक्ता व Registrar नेहमी OPEN ठेवले.
 *  - कार्डवरून Chittorgarh, NSE Bids, Screener हे दुवे काढले; त्याऐवजी `Load in Calculator` + `Allotment Check`.
 *  - HAR विश्लेषणातून NSE `/api/marketStatus` (NIFTY 50 + MCap) आणि IPOPlatform आर्थिक/KPI/Fresh-OFS डेटा जोडला.
 *  - पूर्ण संस्थात्मक Redesign + `Rating` फिल्टर + मोबाईल `375px` 0px ओव्हरफ्लो सुरक्षितता.
 *
 * WPCode मध्ये जोडताना पहिली `<?php` ओळ वगळून paste करा.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('A4U_IPO_DASHBOARD_VERSION')) {
    define('A4U_IPO_DASHBOARD_VERSION', '2.0.0');

    add_action('customize_save_after', 'a4u_ipo_flush_caches');
    add_action('switch_theme', 'a4u_ipo_flush_caches');

    function a4u_ipo_flush_caches() {
        $v = A4U_IPO_DASHBOARD_VERSION;
        delete_transient('a4u_ipo_css_' . $v);
        delete_transient('a4u_ipo_js_' . $v);
        delete_transient('a4u_ipo_data_next_' . $v);
    }

    function a4u_ipo_minify_css($css) {
        $css = preg_replace('/\/\*[\s\S]*?\*\//', '', (string) $css);
        $css = preg_replace('/\s+/', ' ', (string) $css);
        $css = str_replace(array(' {', '{ ', ' }', '} ', ': ', '; ', ', ', ' ;'), array('{', '{', '}', '}', ':', ';', ',', ';'), (string) $css);
        return trim((string) $css);
    }

    function a4u_ipo_minify_js($js) {
        $lines = preg_split('/\r?\n/', (string) $js);
        $out = array();
        foreach ($lines as $line) {
            $t = trim($line);
            if ($t === '' || strpos($t, '//') === 0) {
                continue;
            }
            $out[] = $t;
        }
        return implode("\n", $out);
    }

    function a4u_ipo_default_platforms() {
        return array(
            array('id' => 'chittorgarh', 'name' => 'Chittorgarh.com', 'bestFor' => 'Complete Data', 'summary' => 'Mainboard and SME IPO directory, broker reviews, DRHP/RHP filings, and historical tables.', 'url' => 'https://www.chittorgarh.com/report/ipo-in-india-list-main-board-sme/82/'),
            array('id' => 'nse', 'name' => 'NSE India', 'bestFor' => 'Official Bids', 'summary' => 'Exchange-published live bidding data across QIB, NII, and Retail investor categories.', 'url' => 'https://www.nseindia.com/market-data/all-upcoming-issues-ipo'),
            array('id' => 'screener', 'name' => 'Screener.in', 'bestFor' => 'Valuation Check', 'summary' => 'Quick checks of P/E, ROCE, market cap, and post-listing financial ratios.', 'url' => 'https://www.screener.in/screens/'),
            array('id' => 'trendlyne', 'name' => 'Trendlyne', 'bestFor' => 'Peers & History', 'summary' => 'Peer comparison metrics and historical listing-gain performance trackers.', 'url' => 'https://trendlyne.com/ipo/'),
            array('id' => 'moneycontrol', 'name' => 'Moneycontrol', 'bestFor' => 'News & Dates', 'summary' => 'Daily IPO news coverage, subscription updates, allotment dates, and listing calendars.', 'url' => 'https://www.moneycontrol.com/ipo/'),
            array('id' => 'groww', 'name' => 'Groww', 'bestFor' => 'Simple Tracker', 'summary' => 'Clean interface to browse Open, Upcoming, and Closed IPOs in one view.', 'url' => 'https://groww.in/ipo'),
            array('id' => 'ipoplatform', 'name' => 'IPOPlatform', 'bestFor' => 'Financials & KPIs', 'summary' => '3-year financials, DRHP/RHP highlights, objects of issue, and post-listing trackers.', 'url' => 'https://www.ipoplatform.com/'),
            array('id' => 'valueresearch', 'name' => 'Value Research', 'bestFor' => 'Expert Analysis', 'summary' => 'Deep-dive valuation and business-quality articles for major Mainboard IPOs.', 'url' => 'https://www.valueresearchonline.com/'),
        );
    }

    function a4u_ipo_default_registrars() {
        return array(
            array('id' => 'kfintech', 'name' => 'KFintech', 'role' => 'Registrar', 'url' => 'https://ipostatus.kfintech.com/'),
            array('id' => 'mufg', 'name' => 'MUFG Intime (Link Intime)', 'role' => 'Registrar', 'url' => 'https://in.mpms.mufg.com/Initial_Offer/public-issues.html'),
            array('id' => 'bse', 'name' => 'BSE India Allotment', 'role' => 'Exchange', 'url' => 'https://www.bseindia.com/investors/appli_check.aspx'),
            array('id' => 'nse_bids', 'name' => 'NSE Bid Verification', 'role' => 'Exchange', 'url' => 'https://www.nseindia.com/invest/check-trades-bids-verify-ipo-bids'),
        );
    }

    function a4u_ipo_get_data() {
        $v = A4U_IPO_DASHBOARD_VERSION;
        $snap = get_option('a4u_ipo_snapshot_v2', array());
        $next_key = 'a4u_ipo_data_next_' . $v;

        if (!get_transient($next_key)) {
            set_transient($next_key, 1, 120);
            $url = 'https://raw.githubusercontent.com/Pankajsahare/sahare-market-hub/main/data/ipo_dashboard.json';
            $res = wp_safe_remote_get($url, array(
                'timeout' => 6,
                'limit_response_size' => 1572864,
            ));
            if (!is_wp_error($res) && (int) wp_remote_retrieve_response_code($res) === 200) {
                $decoded = json_decode((string) wp_remote_retrieve_body($res), true);
                if (is_array($decoded) && isset($decoded['issues']) && is_array($decoded['issues'])) {
                    $snap = $decoded;
                    update_option('a4u_ipo_snapshot_v2', $snap, false);
                    set_transient($next_key, 1, 900);
                }
            }
        }

        if (!is_array($snap) || empty($snap)) {
            $legacy = get_option('a4u_ipo_snapshot_v1', array());
            $snap = is_array($legacy) && !empty($legacy) ? $legacy : array(
                'updatedAtIst' => 'Pending first sync',
                'marketContext' => null,
                'counts' => array('total' => 0, 'open' => 0, 'upcoming' => 0, 'closed' => 0, 'listed' => 0, 'mainboard' => 0, 'sme' => 0, 'enriched' => 0),
                'referencePlatforms' => a4u_ipo_default_platforms(),
                'registrars' => a4u_ipo_default_registrars(),
                'issues' => array(),
            );
        }
        if (empty($snap['referencePlatforms'])) {
            $snap['referencePlatforms'] = a4u_ipo_default_platforms();
        }
        if (empty($snap['registrars'])) {
            $snap['registrars'] = a4u_ipo_default_registrars();
        }
        return $snap;
    }

    function a4u_ipo_css() {
        $v = A4U_IPO_DASHBOARD_VERSION;
        $key = 'a4u_ipo_css_' . $v;
        $cached = get_transient($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $raw = '
#a4u-ipo-decision-dashboard{display:flow-root;position:relative;overflow-x:clip;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;color:#0f172a;line-height:1.5;background:linear-gradient(#061428,#061428) top/100% var(--ipo-topfill,420px) no-repeat,#f4f7fb}
#a4u-ipo-decision-dashboard>.sw-sec,#a4u-ipo-decision-dashboard>nav{max-width:none!important;width:100%!important;margin-inline:0!important;box-sizing:border-box}
#a4u-ipo-decision-dashboard .sw-in{max-width:1280px;margin-inline:auto;padding-inline:20px;box-sizing:border-box}
#a4u-ipo-decision-dashboard .ipo-hero{background:radial-gradient(900px 420px at 88% 12%,rgba(242,201,76,.14),transparent 62%),linear-gradient(180deg,#061428 0%,#0b1f3b 100%);color:#f8fafc;padding:38px 0 34px;position:relative}
#a4u-ipo-decision-dashboard .ipo-mkt-strip{display:flex;flex-wrap:wrap;gap:10px 18px;align-items:center;padding:9px 14px;border-radius:10px;background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.12);font-size:12.5px;color:#e2e8f0;margin-bottom:22px;font-variant-numeric:tabular-nums}
#a4u-ipo-decision-dashboard .ipo-mkt-pill{display:inline-flex;align-items:center;gap:6px;font-weight:700;color:#fff}
#a4u-ipo-decision-dashboard .ipo-mkt-up{color:#4ade80;font-weight:700}
#a4u-ipo-decision-dashboard .ipo-mkt-dn{color:#f87171;font-weight:700}
#a4u-ipo-decision-dashboard .ipo-hero-grid{display:grid;grid-template-columns:1.28fr .92fr;gap:28px;align-items:center}
#a4u-ipo-decision-dashboard .ipo-hero-grid>*{min-width:0}
#a4u-ipo-decision-dashboard .ipo-eyebrow{display:inline-flex;align-items:center;gap:7px;padding:5px 12px;border-radius:999px;background:rgba(242,201,76,.15);border:1px solid rgba(242,201,76,.45);color:#f2c94c;font-size:11.5px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;margin-bottom:14px}
#a4u-ipo-decision-dashboard .ipo-h1{margin:0 0 12px;font-size:clamp(30px,4vw,44px);line-height:1.1;font-weight:800;color:#fff;letter-spacing:-.025em}
#a4u-ipo-decision-dashboard .ipo-lead{margin:0 0 22px;font-size:15.5px;color:#cbd5e1;max-width:60ch}
#a4u-ipo-decision-dashboard .ipo-hero-actions{display:flex;flex-wrap:wrap;gap:10px;align-items:center}
#a4u-ipo-decision-dashboard .ipo-updated{margin-top:14px;font-size:12.5px;color:#94a3b8;display:flex;flex-wrap:wrap;gap:8px;align-items:center}
#a4u-ipo-decision-dashboard .ipo-dot{width:8px;height:8px;border-radius:999px;background:#22c55e;display:inline-block}
#a4u-ipo-decision-dashboard .ipo-dot--closed{background:#f59e0b}
#a4u-ipo-decision-dashboard .ipo-kpi-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
#a4u-ipo-decision-dashboard .ipo-kpi{background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.14);border-radius:14px;padding:16px 18px;position:relative;overflow:hidden}
#a4u-ipo-decision-dashboard .ipo-kpi--accent{border-color:rgba(242,201,76,.42);background:rgba(242,201,76,.08)}
#a4u-ipo-decision-dashboard .ipo-kpi-num{font-size:30px;font-weight:800;color:#fff;font-variant-numeric:tabular-nums;line-height:1.05}
#a4u-ipo-decision-dashboard .ipo-kpi-num--gold{color:#f2c94c}
#a4u-ipo-decision-dashboard .ipo-kpi-lbl{margin-top:5px;font-size:11.5px;color:#cbd5e1;text-transform:uppercase;letter-spacing:.05em;font-weight:600}
#a4u-ipo-decision-dashboard .ipo-kpi-sub{margin-top:2px;font-size:11.5px;color:#94a3b8}
#a4u-ipo-decision-dashboard .ipo-subnav{position:sticky;z-index:999;margin-top:0;background:#0a1c36;border-top:1px solid rgba(242,201,76,.45);border-bottom:1px solid rgba(242,201,76,.45);box-shadow:0 8px 24px rgba(6,20,40,.16)}
#a4u-ipo-decision-dashboard .ipo-subnav-in{display:flex;gap:6px;overflow-x:auto;padding:10px 20px;max-width:1280px;margin-inline:auto;scrollbar-width:none;-ms-overflow-style:none}
#a4u-ipo-decision-dashboard .ipo-subnav-in::-webkit-scrollbar{display:none}
#a4u-ipo-decision-dashboard a.ipo-navlink,#a4u-ipo-decision-dashboard a.ipo-navlink:visited{color:#e2e8f0!important;text-decoration:none;white-space:nowrap;font-size:13px;font-weight:600;padding:8px 13px;border-radius:8px;transition:background .15s ease,color .15s ease}
#a4u-ipo-decision-dashboard a.ipo-navlink:hover,#a4u-ipo-decision-dashboard a.ipo-navlink:focus,#a4u-ipo-decision-dashboard a.ipo-navlink[aria-current="true"]{background:rgba(242,201,76,.18);color:#f2c94c!important;outline:none}
#a4u-ipo-decision-dashboard .ipo-sec{padding:48px 0;scroll-margin-top:148px}
#a4u-ipo-decision-dashboard .ipo-sec--white{background:#fff}
#a4u-ipo-decision-dashboard .ipo-sec--soft{background:#edf1f6}
#a4u-ipo-decision-dashboard .ipo-sec--navy{background:#061428;color:#f8fafc}
#a4u-ipo-decision-dashboard .ipo-sec-head{margin-bottom:22px;display:flex;justify-content:space-between;align-items:flex-end;gap:16px;flex-wrap:wrap}
#a4u-ipo-decision-dashboard .ipo-badge{display:inline-block;font-size:11.5px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#8a6508;background:#fef3c7;border:1px solid #f2c94c;padding:4px 10px;border-radius:999px;margin-bottom:8px}
#a4u-ipo-decision-dashboard .ipo-h2{margin:0;font-size:clamp(22px,2.8vw,30px);line-height:1.18;font-weight:800;color:#061428;letter-spacing:-.015em}
#a4u-ipo-decision-dashboard .ipo-sec--navy .ipo-h2{color:#fff}
#a4u-ipo-decision-dashboard .ipo-sub{margin:6px 0 0;font-size:14.5px;color:#475569;max-width:68ch}
#a4u-ipo-decision-dashboard .ipo-sec--navy .ipo-sub{color:#cbd5e1}
#a4u-ipo-decision-dashboard a.ipo-btn,#a4u-ipo-decision-dashboard a.ipo-btn:visited,#a4u-ipo-decision-dashboard button.ipo-btn{display:inline-flex;align-items:center;justify-content:center;gap:7px;padding:11px 18px;border-radius:10px;font-size:13.5px;font-weight:700;text-decoration:none;cursor:pointer;border:1.5px solid transparent;line-height:1.2;box-sizing:border-box;transition:background .15s ease,border-color .15s ease,transform .12s ease}
#a4u-ipo-decision-dashboard a.ipo-btn--gold,#a4u-ipo-decision-dashboard a.ipo-btn--gold:visited,#a4u-ipo-decision-dashboard a.ipo-btn--gold:hover,#a4u-ipo-decision-dashboard a.ipo-btn--gold:focus{background:#f2c94c;color:#061428!important;border-color:#f2c94c}
#a4u-ipo-decision-dashboard a.ipo-btn--navy,#a4u-ipo-decision-dashboard a.ipo-btn--navy:visited,#a4u-ipo-decision-dashboard a.ipo-btn--navy:hover,#a4u-ipo-decision-dashboard a.ipo-btn--navy:focus,#a4u-ipo-decision-dashboard button.ipo-btn--navy{background:#061428;color:#fff!important;border-color:#061428}
#a4u-ipo-decision-dashboard a.ipo-btn--ghost-dark,#a4u-ipo-decision-dashboard a.ipo-btn--ghost-dark:visited,#a4u-ipo-decision-dashboard a.ipo-btn--ghost-dark:hover,#a4u-ipo-decision-dashboard a.ipo-btn--ghost-dark:focus{background:rgba(255,255,255,.08);color:#fff!important;border-color:rgba(255,255,255,.28)}
#a4u-ipo-decision-dashboard a.ipo-btn--outline,#a4u-ipo-decision-dashboard a.ipo-btn--outline:visited,#a4u-ipo-decision-dashboard a.ipo-btn--outline:hover,#a4u-ipo-decision-dashboard a.ipo-btn--outline:focus,#a4u-ipo-decision-dashboard button.ipo-btn--outline{background:#fff;color:#061428!important;border-color:#cbd5e1}
#a4u-ipo-decision-dashboard a.ipo-btn--wa,#a4u-ipo-decision-dashboard a.ipo-btn--wa:visited,#a4u-ipo-decision-dashboard a.ipo-btn--wa:hover,#a4u-ipo-decision-dashboard a.ipo-btn--wa:focus{background:#128c4b;color:#fff!important;border-color:#128c4b}
#a4u-ipo-decision-dashboard a.ipo-btn--sm,#a4u-ipo-decision-dashboard a.ipo-btn--sm:visited,#a4u-ipo-decision-dashboard button.ipo-btn--sm{padding:8px 13px;font-size:12.5px;border-radius:8px}
#a4u-ipo-decision-dashboard .ipo-alert{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:20px}
#a4u-ipo-decision-dashboard .ipo-alert-box{border-radius:12px;padding:12px 15px;font-size:13px;display:flex;gap:10px;align-items:flex-start;border:1px solid #cbd5e1;background:#fff}
#a4u-ipo-decision-dashboard .ipo-alert-box--warn{background:#fffbeb;border-color:#f59e0b;color:#78350f}
#a4u-ipo-decision-dashboard .ipo-alert-box--info{background:#eff6ff;border-color:#93c5fd;color:#1e3a8a}
#a4u-ipo-decision-dashboard .ipo-toolbar{background:#fff;border:1px solid #d7e0ea;border-radius:14px;padding:14px;margin-bottom:20px;display:flex;flex-direction:column;gap:12px;box-shadow:0 2px 10px rgba(6,20,40,.03)}
#a4u-ipo-decision-dashboard .ipo-toolbar-row{display:flex;flex-wrap:wrap;gap:10px;justify-content:space-between;align-items:center}
#a4u-ipo-decision-dashboard .ipo-tabs{display:flex;flex-wrap:wrap;gap:6px}
#a4u-ipo-decision-dashboard .ipo-tab{border:1px solid #cbd5e1;background:#f8fafc;color:#0f172a;padding:8px 13px;border-radius:9px;font-size:13px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:6px}
#a4u-ipo-decision-dashboard .ipo-tab[aria-selected="true"]{background:#061428;color:#fff;border-color:#061428}
#a4u-ipo-decision-dashboard .ipo-tab-cnt{font-size:11px;padding:2px 6px;border-radius:999px;background:#e2e8f0;color:#0f172a;font-variant-numeric:tabular-nums}
#a4u-ipo-decision-dashboard .ipo-tab[aria-selected="true"] .ipo-tab-cnt{background:rgba(242,201,76,.22);color:#f2c94c}
#a4u-ipo-decision-dashboard .ipo-filters{display:flex;flex-wrap:wrap;gap:7px;align-items:center}
#a4u-ipo-decision-dashboard .ipo-seg-btn,#a4u-ipo-decision-dashboard .ipo-rate-sel{border:1px solid #cbd5e1;background:#fff;color:#334155;padding:7px 11px;border-radius:8px;font-size:12.5px;font-weight:600;cursor:pointer}
#a4u-ipo-decision-dashboard .ipo-seg-btn[aria-pressed="true"]{background:#dbeafe;border-color:#2563eb;color:#1e3a8a}
#a4u-ipo-decision-dashboard .ipo-search{border:1px solid #cbd5e1;border-radius:8px;padding:8px 12px;font-size:13px;min-width:220px;flex:1;max-width:300px;background:#f8fafc;color:#0f172a;box-sizing:border-box}
#a4u-ipo-decision-dashboard .ipo-cards{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px;align-items:start}
#a4u-ipo-decision-dashboard .ipo-card{background:#fff;border:1px solid #d5dfe9;border-top:4px solid #94a3b8;border-radius:16px;padding:18px;display:flex;flex-direction:column;gap:14px;box-shadow:0 4px 16px rgba(6,20,40,.05);min-width:0;max-width:100%;box-sizing:border-box;overflow-x:clip}
#a4u-ipo-decision-dashboard .ipo-card--strong{border-top-color:#0f7b55}
#a4u-ipo-decision-dashboard .ipo-card--watch{border-top-color:#d97706}
#a4u-ipo-decision-dashboard .ipo-card--caution{border-top-color:#b42318}
#a4u-ipo-decision-dashboard .ipo-card[hidden]{display:none!important}
#a4u-ipo-decision-dashboard .ipo-card-top{display:flex;justify-content:space-between;gap:12px;align-items:flex-start}
#a4u-ipo-decision-dashboard .ipo-card-top>*{min-width:0}
#a4u-ipo-decision-dashboard .ipo-name{margin:0;font-size:18px;font-weight:800;color:#061428;line-height:1.25}
#a4u-ipo-decision-dashboard .ipo-meta{margin-top:5px;font-size:12px;color:#64748b;display:flex;flex-wrap:wrap;gap:6px;align-items:center}
#a4u-ipo-decision-dashboard .ipo-pill{display:inline-flex;align-items:center;padding:3px 9px;border-radius:999px;font-size:11px;font-weight:700;letter-spacing:.02em;white-space:nowrap}
#a4u-ipo-decision-dashboard .ipo-pill--main{background:#e0f2fe;color:#075985}
#a4u-ipo-decision-dashboard .ipo-pill--sme{background:#fef3c7;color:#92400e}
#a4u-ipo-decision-dashboard .ipo-pill--open{background:#dcfce7;color:#166534}
#a4u-ipo-decision-dashboard .ipo-pill--upcoming{background:#ede9fe;color:#5b21b6}
#a4u-ipo-decision-dashboard .ipo-pill--closed{background:#f1f5f9;color:#334155}
#a4u-ipo-decision-dashboard .ipo-pill--listed{background:#e2e8f0;color:#1e293b}
#a4u-ipo-decision-dashboard .ipo-pill--strong{background:#dcfce7;color:#166534;border:1px solid #86efac}
#a4u-ipo-decision-dashboard .ipo-pill--watch{background:#fef9c3;color:#854d0e;border:1px solid #fde047}
#a4u-ipo-decision-dashboard .ipo-pill--caution{background:#fee2e2;color:#991b1b;border:1px solid #fca5a5}
#a4u-ipo-decision-dashboard .ipo-pill--pending{background:#f1f5f9;color:#475569;border:1px solid #cbd5e1}
#a4u-ipo-decision-dashboard .ipo-score-box{text-align:right;flex-shrink:0}
#a4u-ipo-decision-dashboard .ipo-score-dots{display:flex;gap:3px;justify-content:flex-end;margin-top:5px}
#a4u-ipo-decision-dashboard .ipo-sdot{width:14px;height:5px;border-radius:999px;background:#e2e8f0}
#a4u-ipo-decision-dashboard .ipo-sdot--on{background:#0f7b55}
#a4u-ipo-decision-dashboard .ipo-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:11px;padding:11px}
#a4u-ipo-decision-dashboard .ipo-stat-lbl{font-size:10.5px;color:#64748b;text-transform:uppercase;letter-spacing:.04em;font-weight:700}
#a4u-ipo-decision-dashboard .ipo-stat-val{font-size:13px;font-weight:800;color:#0f172a;font-variant-numeric:tabular-nums;margin-top:2px}
#a4u-ipo-decision-dashboard .ipo-split-wrap{background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:9px 11px}
#a4u-ipo-decision-dashboard .ipo-split-lbl{display:flex;justify-content:space-between;font-size:11.5px;font-weight:700;color:#334155;margin-bottom:5px;font-variant-numeric:tabular-nums}
#a4u-ipo-decision-dashboard .ipo-split-bar{display:flex;height:7px;border-radius:999px;overflow:hidden;background:#e2e8f0}
#a4u-ipo-decision-dashboard .ipo-split-fresh{background:#0f7b55;height:100%}
#a4u-ipo-decision-dashboard .ipo-split-ofs{background:#f59e0b;height:100%}
#a4u-ipo-decision-dashboard .ipo-subbars{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}
#a4u-ipo-decision-dashboard .ipo-bar-lbl{display:flex;justify-content:space-between;font-size:11.5px;color:#334155;font-weight:700;margin-bottom:4px;font-variant-numeric:tabular-nums}
#a4u-ipo-decision-dashboard .ipo-bar-track{height:7px;background:#e2e8f0;border-radius:999px;overflow:hidden}
#a4u-ipo-decision-dashboard .ipo-bar-fill{height:100%;background:#1d4ed8;border-radius:999px}
#a4u-ipo-decision-dashboard .ipo-bar-fill--qib{background:#0f7b55}
#a4u-ipo-decision-dashboard .ipo-bar-fill--nii{background:#d97706}
#a4u-ipo-decision-dashboard .ipo-card-details{border-top:1px solid #e2e8f0;padding-top:12px}
#a4u-ipo-decision-dashboard .ipo-card-details summary{cursor:pointer;font-size:12.5px;font-weight:800;color:#061428;list-style:none;letter-spacing:.02em;text-transform:uppercase;display:flex;align-items:center;gap:6px}
#a4u-ipo-decision-dashboard .ipo-card-details summary::-webkit-details-marker{display:none}
#a4u-ipo-decision-dashboard .ipo-card-details summary::before{content:"▸";color:#8a6508;font-size:13px}
#a4u-ipo-decision-dashboard .ipo-card-details[open] summary::before{content:"▾"}
#a4u-ipo-decision-dashboard .ipo-kpi-chips{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:7px;margin-top:10px}
#a4u-ipo-decision-dashboard .ipo-chip{background:#f1f5f9;border:1px solid #dbe4ee;border-radius:8px;padding:7px 9px;min-width:0}
#a4u-ipo-decision-dashboard .ipo-chip-k{font-size:10px;text-transform:uppercase;letter-spacing:.04em;color:#64748b;font-weight:700}
#a4u-ipo-decision-dashboard .ipo-chip-v{font-size:13px;font-weight:800;color:#061428;font-variant-numeric:tabular-nums;margin-top:1px}
#a4u-ipo-decision-dashboard .ipo-fin-wrap{margin-top:10px;width:100%;max-width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch;border:1px solid #e2e8f0;border-radius:9px}
#a4u-ipo-decision-dashboard .ipo-fin-tbl{width:100%;border-collapse:collapse;font-size:12px;font-variant-numeric:tabular-nums}
#a4u-ipo-decision-dashboard .ipo-fin-tbl th,#a4u-ipo-decision-dashboard .ipo-fin-tbl td{padding:6px 8px;border-bottom:1px solid #e2e8f0;text-align:right;white-space:nowrap}
#a4u-ipo-decision-dashboard .ipo-fin-tbl th:first-child,#a4u-ipo-decision-dashboard .ipo-fin-tbl td:first-child{text-align:left;font-weight:700;color:#0f172a}
#a4u-ipo-decision-dashboard .ipo-fin-tbl th{background:#f8fafc;color:#475569;font-size:11px;text-transform:uppercase;letter-spacing:.02em}
#a4u-ipo-decision-dashboard .ipo-fin-tbl tr:last-child td{border-bottom:0}
#a4u-ipo-decision-dashboard .ipo-check-list{margin:10px 0 0;padding:0;list-style:none;display:grid;gap:5px}
#a4u-ipo-decision-dashboard .ipo-check-item{font-size:12px;display:flex;justify-content:space-between;gap:8px;padding:6px 9px;border-radius:7px;background:#f8fafc;border:1px solid #e8eef5;align-items:center}
#a4u-ipo-decision-dashboard .ipo-check-lbl{display:inline-flex;align-items:center;gap:6px;font-weight:700;color:#0f172a;min-width:0}
#a4u-ipo-decision-dashboard .ipo-st-dot{width:7px;height:7px;border-radius:999px;flex-shrink:0}
#a4u-ipo-decision-dashboard .ipo-st-dot--pass{background:#16a34a}
#a4u-ipo-decision-dashboard .ipo-st-dot--warn{background:#d97706}
#a4u-ipo-decision-dashboard .ipo-st-dot--fail{background:#dc2626}
#a4u-ipo-decision-dashboard .ipo-st-dot--pending{background:#94a3b8}
#a4u-ipo-decision-dashboard .ipo-st-pass{color:#166534;font-weight:700;text-align:right}
#a4u-ipo-decision-dashboard .ipo-st-warn{color:#92400e;font-weight:700;text-align:right}
#a4u-ipo-decision-dashboard .ipo-st-fail{color:#991b1b;font-weight:700;text-align:right}
#a4u-ipo-decision-dashboard .ipo-st-pending{color:#64748b;font-weight:600;text-align:right}
#a4u-ipo-decision-dashboard .ipo-obj-list{margin:10px 0 0;padding-left:16px;font-size:12px;color:#334155;display:grid;gap:3px}
#a4u-ipo-decision-dashboard .ipo-about{margin:8px 0 0;font-size:12.5px;color:#475569;line-height:1.45}
#a4u-ipo-decision-dashboard .ipo-meta-foot{margin-top:9px;font-size:12px;color:#475569;background:#f8fafc;border-radius:8px;padding:8px 10px;border:1px solid #e2e8f0}
#a4u-ipo-decision-dashboard .ipo-gmp-ref{font-size:12px;background:#fffbeb;border:1px solid #fde68a;color:#78350f;padding:7px 10px;border-radius:8px}
#a4u-ipo-decision-dashboard .ipo-card-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:auto;padding-top:10px;border-top:1px solid #eef2f6}
#a4u-ipo-decision-dashboard .ipo-card-actions>*{flex:1;min-width:130px}
#a4u-ipo-decision-dashboard .ipo-empty{grid-column:1/-1;background:#fff;border:1px dashed #94a3b8;border-radius:12px;padding:28px;text-align:center;color:#475569;font-size:14px}
#a4u-ipo-decision-dashboard .ipo-calc-grid{display:grid;grid-template-columns:1fr 1.15fr;gap:20px;align-items:start}
#a4u-ipo-decision-dashboard .ipo-calc-grid>*{min-width:0;max-width:100%}
#a4u-ipo-decision-dashboard .ipo-panel{background:#fff;border:1px solid #d5dfe9;border-radius:16px;padding:20px;min-width:0;max-width:100%;box-sizing:border-box;overflow-x:clip;box-shadow:0 4px 14px rgba(6,20,40,.04)}
#a4u-ipo-decision-dashboard .ipo-form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
#a4u-ipo-decision-dashboard .ipo-field{min-width:0}
#a4u-ipo-decision-dashboard .ipo-field label{display:block;font-size:12px;font-weight:700;color:#334155;margin-bottom:5px;text-transform:uppercase;letter-spacing:.03em}
#a4u-ipo-decision-dashboard .ipo-field input,#a4u-ipo-decision-dashboard .ipo-field select{width:100%;max-width:100%;min-width:0;box-sizing:border-box;padding:10px 12px;border:1px solid #cbd5e1;border-radius:9px;font-size:14px;color:#0f172a;background:#f8fafc;font-variant-numeric:tabular-nums}
#a4u-ipo-decision-dashboard .ipo-calc-loaded{display:inline-flex;align-items:center;gap:6px;margin-bottom:12px;padding:5px 10px;border-radius:999px;background:#e0f2fe;color:#075985;font-size:12px;font-weight:700}
#a4u-ipo-decision-dashboard .ipo-calc-summary{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin-bottom:14px}
#a4u-ipo-decision-dashboard .ipo-sum-box{background:#f8fafc;border:1px solid #e2e8f0;border-radius:11px;padding:12px 14px;min-width:0}
#a4u-ipo-decision-dashboard .ipo-sum-val{display:block;font-size:22px;font-weight:800;color:#061428;font-variant-numeric:tabular-nums;margin-top:2px;overflow-wrap:anywhere}
#a4u-ipo-decision-dashboard .ipo-table-wrap{width:100%;max-width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch;box-sizing:border-box}
#a4u-ipo-decision-dashboard .ipo-table{width:100%;border-collapse:collapse;font-size:13px;font-variant-numeric:tabular-nums}
#a4u-ipo-decision-dashboard .ipo-table th,#a4u-ipo-decision-dashboard .ipo-table td{padding:10px 11px;border-bottom:1px solid #e2e8f0;text-align:left;white-space:nowrap}
#a4u-ipo-decision-dashboard .ipo-table th{background:#f1f5f9;font-size:11.5px;text-transform:uppercase;letter-spacing:.03em;color:#334155}
#a4u-ipo-decision-dashboard .ipo-ref-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px}
#a4u-ipo-decision-dashboard .ipo-ref-card{background:#f8fafc;border:1px solid #d7e0ea;border-radius:13px;padding:16px;display:flex;flex-direction:column;gap:8px}
#a4u-ipo-decision-dashboard .ipo-ref-tag{font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:#075985;background:#e0f2fe;padding:3px 8px;border-radius:999px;align-self:flex-start}
#a4u-ipo-decision-dashboard .ipo-ref-title{margin:0;font-size:15.5px;font-weight:800;color:#061428}
#a4u-ipo-decision-dashboard .ipo-ref-desc{margin:0;font-size:12.5px;color:#475569;flex:1}
#a4u-ipo-decision-dashboard .ipo-reg-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px}
#a4u-ipo-decision-dashboard .ipo-reg-card{background:rgba(255,255,255,.07);border:1px solid rgba(255,255,255,.16);border-radius:13px;padding:16px;display:flex;flex-direction:column;gap:10px}
#a4u-ipo-decision-dashboard .ipo-reg-role{font-size:11px;color:#f2c94c;font-weight:700;text-transform:uppercase;letter-spacing:.05em}
#a4u-ipo-decision-dashboard .ipo-reg-name{margin:0;font-size:16px;font-weight:700;color:#fff}
#a4u-ipo-decision-dashboard .ipo-chk-grid{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:12px}
#a4u-ipo-decision-dashboard .ipo-chk-card{background:#fff;border:1px solid #d7e0ea;border-radius:13px;padding:15px}
#a4u-ipo-decision-dashboard .ipo-chk-num{font-size:12px;font-weight:800;color:#8a6508;background:#fef3c7;display:inline-flex;width:26px;height:26px;border-radius:999px;align-items:center;justify-content:center;margin-bottom:8px}
#a4u-ipo-decision-dashboard .ipo-chk-card h3{margin:0 0 6px;font-size:14px;color:#061428}
#a4u-ipo-decision-dashboard .ipo-chk-card p{margin:0;font-size:12.5px;color:#475569}
#a4u-ipo-decision-dashboard .ipo-faq-list{display:grid;gap:10px;max-width:920px}
#a4u-ipo-decision-dashboard .ipo-faq-item{background:#fff;border:1px solid #d7e0ea;border-radius:12px;padding:14px 18px}
#a4u-ipo-decision-dashboard .ipo-faq-item summary{cursor:pointer;font-size:14.5px;font-weight:700;color:#061428}
#a4u-ipo-decision-dashboard .ipo-faq-item div{margin-top:8px;font-size:13.5px;color:#334155}
#a4u-ipo-decision-dashboard .ipo-related{display:flex;flex-wrap:wrap;gap:9px;margin-top:16px}
#a4u-ipo-decision-dashboard .ipo-cta-band{margin-top:24px;background:#fff;border:1px solid #cbd5e1;border-radius:15px;padding:22px;display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap}
#a4u-ipo-decision-dashboard .ipo-gain{color:#166534;font-weight:700}
#a4u-ipo-decision-dashboard .ipo-loss{color:#991b1b;font-weight:700}
#a4u-ipo-decision-dashboard .ipo-muted{color:#64748b;font-size:12px}
#a4u-ipo-decision-dashboard .ipo-ico{width:17px;height:17px;flex-shrink:0;display:inline-block}
@media (max-width:1024px){
#a4u-ipo-decision-dashboard .ipo-hero-grid,#a4u-ipo-decision-dashboard .ipo-calc-grid,#a4u-ipo-decision-dashboard .ipo-cards{grid-template-columns:1fr}
#a4u-ipo-decision-dashboard .ipo-ref-grid,#a4u-ipo-decision-dashboard .ipo-reg-grid,#a4u-ipo-decision-dashboard .ipo-chk-grid{grid-template-columns:repeat(2,minmax(0,1fr))}
}
@media (max-width:760px){
#a4u-ipo-decision-dashboard .sw-in{padding-inline:14px}
#a4u-ipo-decision-dashboard .ipo-alert,#a4u-ipo-decision-dashboard .ipo-ref-grid,#a4u-ipo-decision-dashboard .ipo-reg-grid,#a4u-ipo-decision-dashboard .ipo-chk-grid,#a4u-ipo-decision-dashboard .ipo-form-grid,#a4u-ipo-decision-dashboard .ipo-calc-summary{grid-template-columns:1fr}
#a4u-ipo-decision-dashboard .ipo-stats{grid-template-columns:repeat(2,minmax(0,1fr))}
#a4u-ipo-decision-dashboard .ipo-subbars{grid-template-columns:1fr}
#a4u-ipo-decision-dashboard .ipo-kpi-chips{grid-template-columns:repeat(2,minmax(0,1fr))}
#a4u-ipo-decision-dashboard .ipo-check-item{flex-direction:column;align-items:flex-start;gap:2px}
#a4u-ipo-decision-dashboard .ipo-st-pass,#a4u-ipo-decision-dashboard .ipo-st-warn,#a4u-ipo-decision-dashboard .ipo-st-fail,#a4u-ipo-decision-dashboard .ipo-st-pending{text-align:left}
#a4u-ipo-decision-dashboard .ipo-panel,#a4u-ipo-decision-dashboard .ipo-card{padding:15px}
#a4u-ipo-decision-dashboard .ipo-table{font-size:12px}
#a4u-ipo-decision-dashboard .ipo-table th,#a4u-ipo-decision-dashboard .ipo-table td{padding:8px 6px}
#a4u-ipo-decision-dashboard .ipo-table th{font-size:10.5px}
#a4u-ipo-decision-dashboard .ipo-search{min-width:0;max-width:none;width:100%}
#a4u-ipo-decision-dashboard .ipo-card-top{flex-direction:column}
#a4u-ipo-decision-dashboard .ipo-score-box{text-align:left}
#a4u-ipo-decision-dashboard .ipo-score-dots{justify-content:flex-start}
#a4u-ipo-decision-dashboard .ipo-sec{padding:34px 0}
}
@media (prefers-reduced-motion:reduce){
#a4u-ipo-decision-dashboard a.ipo-btn,#a4u-ipo-decision-dashboard a.ipo-navlink{transition:none!important}
}
';
        $min = a4u_ipo_minify_css($raw);
        set_transient($key, $min, 12 * HOUR_IN_SECONDS);
        return $min;
    }

    function a4u_ipo_js() {
        $v = A4U_IPO_DASHBOARD_VERSION;
        $key = 'a4u_ipo_js_' . $v;
        $cached = get_transient($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $raw = '
(function(){
  try{
    var root = document.getElementById("a4u-ipo-decision-dashboard");
    if (!root) return;

    var hero = root.querySelector(".ipo-hero");
    var subnav = root.querySelector(".ipo-subnav");
    var swh = document.getElementById("swh");
    var adminBar = document.getElementById("wpadminbar");
    var navLinks = Array.prototype.slice.call(root.querySelectorAll(".ipo-navlink"));
    var sections = navLinks.map(function(a){
      var id = (a.getAttribute("href") || "").replace("#", "");
      return id ? root.querySelector("#" + id) : null;
    }).filter(Boolean);

    function syncLayout(){
      try{
        var rRect = root.getBoundingClientRect();
        var curPad = parseFloat(root.style.paddingTop || "0") || 0;
        var baseTop = rRect.top - curPad;
        var hBot = 0;
        if (swh && swh.offsetHeight > 0) {
          var hs = window.getComputedStyle(swh);
          if (hs.display !== "none" && hs.visibility !== "hidden" && parseFloat(hs.opacity || "1") > 0.05) {
            hBot = Math.max(0, swh.getBoundingClientRect().bottom);
          }
        }
        var aBot = 0;
        if (adminBar && adminBar.offsetHeight > 0) {
          var as = window.getComputedStyle(adminBar);
          if (as.display !== "none" && as.visibility !== "hidden") {
            aBot = Math.max(0, adminBar.getBoundingClientRect().bottom);
          }
        }
        var topObstacle = Math.max(hBot, aBot, 0);

        if (window.scrollY < 2 && hBot > 0) {
          var needPad = Math.min(200, Math.max(0, Math.round(hBot - baseTop)));
          root.style.paddingTop = needPad + "px";
        }
        if (hero) {
          var hRect = hero.getBoundingClientRect();
          var fill = Math.max(240, Math.round(hRect.bottom - root.getBoundingClientRect().top));
          root.style.setProperty("--ipo-topfill", fill + "px");
        }
        if (subnav) {
          subnav.style.top = Math.round(topObstacle) + "px";
        }
      } catch(e){}
    }

    var settleTimer = 0;
    function scheduleSettle(){
      syncLayout();
      if (settleTimer) window.clearTimeout(settleTimer);
      settleTimer = window.setTimeout(syncLayout, 280);
    }

    var ticking = false;
    function onScroll(){
      if (ticking) return;
      ticking = true;
      window.requestAnimationFrame(function(){
        scheduleSettle();
        var activeId = "";
        var probe = 190;
        for (var i = 0; i < sections.length; i++) {
          if (sections[i].getBoundingClientRect().top <= probe) {
            activeId = sections[i].id;
          }
        }
        navLinks.forEach(function(a){
          if (a.getAttribute("href") === "#" + activeId) {
            a.setAttribute("aria-current", "true");
          } else {
            a.removeAttribute("aria-current");
          }
        });
        ticking = false;
      });
    }

    syncLayout();
    window.addEventListener("load", syncLayout);
    window.addEventListener("resize", syncLayout);
    window.addEventListener("scroll", onScroll, { passive: true });
    if (swh) {
      swh.addEventListener("transitionend", syncLayout);
      if (typeof MutationObserver === "function") {
        var mo = new MutationObserver(scheduleSettle);
        mo.observe(swh, { attributes: true, attributeFilter: ["class", "style"] });
      }
    }
    document.addEventListener("visibilitychange", function(){
      if (document.hidden && settleTimer) {
        window.clearTimeout(settleTimer);
        settleTimer = 0;
      } else if (!document.hidden) {
        syncLayout();
      }
    });

    var tabs = Array.prototype.slice.call(root.querySelectorAll(".ipo-tab"));
    var segBtns = Array.prototype.slice.call(root.querySelectorAll(".ipo-seg-btn"));
    var rateSel = root.querySelector("#ipo-rate-filter");
    var searchInp = root.querySelector("#ipo-search-input");
    var cards = Array.prototype.slice.call(root.querySelectorAll(".ipo-card"));
    var emptyMsg = root.querySelector("#ipo-empty-state");
    var countNote = root.querySelector("#ipo-visible-count");
    var activeStatus = "Open";
    var activeSeg = "All";

    var openCount = cards.filter(function(c){ return c.getAttribute("data-status") === "Open"; }).length;
    if (openCount === 0) {
      var upcCount = cards.filter(function(c){ return c.getAttribute("data-status") === "Upcoming"; }).length;
      activeStatus = upcCount > 0 ? "Upcoming" : "All";
    }

    function applyFilters(){
      var q = searchInp ? searchInp.value.trim().toLowerCase() : "";
      var rt = rateSel ? rateSel.value : "All";
      var visible = 0;
      cards.forEach(function(card){
        var st = card.getAttribute("data-status") || "";
        var sg = card.getAttribute("data-segment") || "";
        var cr = card.getAttribute("data-rating") || "";
        var hay = (card.getAttribute("data-search") || "").toLowerCase();
        var show = (activeStatus === "All" || st === activeStatus)
          && (activeSeg === "All" || sg === activeSeg)
          && (rt === "All" || cr === rt)
          && (!q || hay.indexOf(q) !== -1);
        card.hidden = !show;
        if (show) visible++;
      });
      tabs.forEach(function(t){
        t.setAttribute("aria-selected", t.getAttribute("data-tab") === activeStatus ? "true" : "false");
      });
      segBtns.forEach(function(b){
        b.setAttribute("aria-pressed", b.getAttribute("data-seg") === activeSeg ? "true" : "false");
      });
      if (countNote) {
        countNote.textContent = "Showing " + visible + " IPO" + (visible === 1 ? "" : "s");
      }
      if (emptyMsg) {
        emptyMsg.hidden = visible > 0;
        if (visible === 0) {
          emptyMsg.textContent = "No IPOs match your current filter (" + activeStatus + " / " + activeSeg + " / " + rt + "). Try another tab or reset filters.";
        }
      }
    }

    tabs.forEach(function(btn){
      btn.addEventListener("click", function(){
        activeStatus = btn.getAttribute("data-tab") || "All";
        applyFilters();
      });
    });
    segBtns.forEach(function(btn){
      btn.addEventListener("click", function(){
        activeSeg = btn.getAttribute("data-seg") || "All";
        applyFilters();
      });
    });
    if (rateSel) rateSel.addEventListener("change", applyFilters);
    if (searchInp) searchInp.addEventListener("input", applyFilters);
    applyFilters();

    var calcPrice = root.querySelector("#ipo-calc-price");
    var calcLot = root.querySelector("#ipo-calc-lot");
    var calcLots = root.querySelector("#ipo-calc-lots");
    var calcCat = root.querySelector("#ipo-calc-cat");
    var calcLoaded = root.querySelector("#ipo-calc-loaded");
    var calcOutShares = root.querySelector("#ipo-calc-shares");
    var calcOutAmt = root.querySelector("#ipo-calc-amount");
    var calcOutCap = root.querySelector("#ipo-calc-cap-note");
    var calcRows = root.querySelector("#ipo-calc-scenarios");
    var inr = new Intl.NumberFormat("en-IN", { maximumFractionDigits: 0 });

    function updateCalc(){
      if (!calcPrice || !calcLot || !calcLots || !calcCat) return;
      var price = Math.max(1, parseFloat(calcPrice.value) || 0);
      var lot = Math.max(1, parseInt(calcLot.value, 10) || 1);
      var lots = Math.max(1, parseInt(calcLots.value, 10) || 1);
      var cat = calcCat.value || "Retail";
      var shares = lot * lots;
      var amount = Math.round(shares * price);

      if (calcOutShares) calcOutShares.textContent = inr.format(shares) + " shares";
      if (calcOutAmt) calcOutAmt.textContent = "INR " + inr.format(amount);

      if (calcOutCap) {
        if (cat === "Retail" && amount > 200000) {
          calcOutCap.textContent = "Exceeds Retail cap (INR 2,00,000). Switch to sHNI or reduce lots.";
          calcOutCap.className = "ipo-loss";
        } else if (cat === "sHNI" && (amount <= 200000 || amount > 1000000)) {
          calcOutCap.textContent = "sHNI range is above INR 2,00,000 up to INR 10,00,000.";
          calcOutCap.className = "ipo-st-warn";
        } else if (cat === "bHNI" && amount <= 1000000) {
          calcOutCap.textContent = "bHNI category applies above INR 10,00,000.";
          calcOutCap.className = "ipo-st-warn";
        } else {
          calcOutCap.textContent = "Within standard " + cat + " application band.";
          calcOutCap.className = "ipo-gain";
        }
      }

      if (calcRows) {
        var moves = [-15, 0, 15, 35, 60];
        calcRows.innerHTML = moves.map(function(m){
          var listPrice = price * (1 + m / 100);
          var val = Math.round(shares * listPrice);
          var pnl = val - amount;
          var cls = pnl > 0 ? "ipo-gain" : (pnl < 0 ? "ipo-loss" : "");
          var sign = pnl > 0 ? "+" : "";
          return "<tr><td>" + (m > 0 ? "+" : "") + m + "%</td><td>INR " + listPrice.toFixed(1) + "</td><td>INR " + inr.format(val) + "</td><td class=\"" + cls + "\">" + sign + "INR " + inr.format(pnl) + "</td></tr>";
        }).join("");
      }
    }

    Array.prototype.slice.call(root.querySelectorAll(".ipo-load-calc")).forEach(function(btn){
      btn.addEventListener("click", function(){
        var p = parseFloat(btn.getAttribute("data-price") || "");
        var l = parseInt(btn.getAttribute("data-lot") || "", 10);
        var nm = btn.getAttribute("data-name") || "Selected IPO";
        if (calcPrice && p > 0) calcPrice.value = String(p);
        if (calcLot && l > 0) calcLot.value = String(l);
        if (calcLots) calcLots.value = "1";
        if (calcCat) calcCat.value = "Retail";
        if (calcLoaded) {
          calcLoaded.textContent = "Loaded: " + nm;
          calcLoaded.hidden = false;
        }
        updateCalc();
        var sec = root.querySelector("#ipo-calculator");
        if (sec && sec.scrollIntoView) sec.scrollIntoView({ behavior: "smooth", block: "start" });
      });
    });

    [calcPrice, calcLot, calcLots, calcCat].forEach(function(el){
      if (el) {
        el.addEventListener("input", updateCalc);
        el.addEventListener("change", updateCalc);
      }
    });
    updateCalc();
  } catch(err){}
})();
';
        $min = a4u_ipo_minify_js($raw);
        set_transient($key, $min, 12 * HOUR_IN_SECONDS);
        return $min;
    }

    function a4u_ipo_score_class($rating) {
        $r = strtolower((string) $rating);
        if ($r === 'strong') return 'ipo-pill--strong';
        if ($r === 'watch') return 'ipo-pill--watch';
        if ($r === 'caution') return 'ipo-pill--caution';
        return 'ipo-pill--pending';
    }

    function a4u_ipo_card_accent($rating) {
        $r = strtolower((string) $rating);
        if ($r === 'strong') return 'ipo-card--strong';
        if ($r === 'watch') return 'ipo-card--watch';
        if ($r === 'caution') return 'ipo-card--caution';
        return '';
    }

    function a4u_ipo_status_class($st) {
        $s = strtolower((string) $st);
        if ($s === 'open') return 'ipo-pill--open';
        if ($s === 'upcoming') return 'ipo-pill--upcoming';
        if ($s === 'closed') return 'ipo-pill--closed';
        return 'ipo-pill--listed';
    }

    function a4u_ipo_fmt_x($v) {
        if ($v === null || $v === '') return '—';
        return number_format((float) $v, 2) . 'x';
    }

    function a4u_ipo_bar_width($v) {
        if ($v === null || $v === '') return 0;
        $n = (float) $v;
        if ($n <= 0) return 0;
        return min(100, max(4, (int) round(min(100, ($n / 20.0) * 100))));
    }

    function a4u_ipo_shortcode() {
        $data = a4u_ipo_get_data();
        $counts = is_array($data['counts'] ?? null) ? $data['counts'] : array();
        $issues = is_array($data['issues'] ?? null) ? $data['issues'] : array();
        $mkt = is_array($data['marketContext'] ?? null) ? $data['marketContext'] : null;
        $platforms = is_array($data['referencePlatforms'] ?? null) ? $data['referencePlatforms'] : a4u_ipo_default_platforms();
        $registrars = is_array($data['registrars'] ?? null) ? $data['registrars'] : a4u_ipo_default_registrars();
        $updated = (string) ($data['updatedAtIst'] ?? 'Pending sync');
        $wa_url = 'https://wa.me/917264929001?text=' . rawurlencode('Hi Advisor4u, I need help evaluating an upcoming IPO or checking allotment guidance.');

        $faqs = array(
            array(
                'q' => 'Should I apply for an IPO based solely on GMP (Grey Market Premium)?',
                'a' => 'No. GMP is unofficial, unregulated, and can shift sharply before listing. Always review QIB/NII subscription data, P/E, ROCE, 3-year financials, and risk factors in the DRHP/RHP before deciding.'
            ),
            array(
                'q' => 'Where should I check official IPO allotment status?',
                'a' => 'Always check allotment on the official registrar website (such as KFintech or MUFG Intime / Link Intime) or on the NSE/BSE verification portals using your PAN or application number.'
            ),
            array(
                'q' => 'What is the difference between Fresh Issue and Offer for Sale (OFS)?',
                'a' => 'In a Fresh Issue, proceeds go to the company for expansion, capex, or debt reduction. In an OFS, existing shareholders sell their stake and no new capital enters the company.'
            ),
            array(
                'q' => 'What is the difference between Mainboard and SME IPOs?',
                'a' => 'Mainboard IPOs list on NSE/BSE main segments with higher liquidity and smaller minimum retail lots (around INR 14,000-15,000). SME IPOs have larger minimum lot sizes, lower liquidity, and higher volatility risk.'
            ),
            array(
                'q' => 'Does this dashboard provide SEBI-registered investment advice?',
                'a' => 'No. This page is an educational decision-support tracker and research hub. Review the official prospectus and read our Disclaimer before making investment decisions.'
            ),
        );

        $faq_ld = array(
            '@context' => 'https://schema.org',
            '@type' => 'FAQPage',
            'mainEntity' => array(),
        );
        foreach ($faqs as $f) {
            $faq_ld['mainEntity'][] = array(
                '@type' => 'Question',
                'name' => $f['q'],
                'acceptedAnswer' => array(
                    '@type' => 'Answer',
                    'text' => $f['a'],
                ),
            );
        }

        ob_start();
        ?>
<style id="a4u-ipo-style"><?php echo a4u_ipo_css(); ?></style>
<div id="a4u-ipo-decision-dashboard" data-version="<?php echo esc_attr(A4U_IPO_DASHBOARD_VERSION); ?>">
  <svg width="0" height="0" style="position:absolute;overflow:hidden" aria-hidden="true">
    <defs>
      <symbol id="ipo-ic-shield" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></symbol>
      <symbol id="ipo-ic-alert" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></symbol>
      <symbol id="ipo-ic-ext" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></symbol>
      <symbol id="ipo-ic-check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></symbol>
      <symbol id="ipo-ic-calc" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="2" width="16" height="20" rx="2"/><line x1="8" y1="6" x2="16" y2="6"/><line x1="8" y1="11" x2="10" y2="11"/><line x1="14" y1="11" x2="16" y2="11"/><line x1="8" y1="15" x2="10" y2="15"/><line x1="14" y1="15" x2="16" y2="15"/></symbol>
    </defs>
  </svg>

  <section class="sw-sec ipo-hero" id="ipo-overview">
    <div class="sw-in">
      <?php if ($mkt && !empty($mkt['last'])):
          $is_open_mkt = (stripos((string) ($mkt['status'] ?? ''), 'open') !== false);
          $chg_pct = (float) ($mkt['percentChange'] ?? 0);
          $chg_cls = $chg_pct >= 0 ? 'ipo-mkt-up' : 'ipo-mkt-dn';
          $chg_sign = $chg_pct > 0 ? '+' : '';
      ?>
      <div class="ipo-mkt-strip" aria-label="Live Market Context">
        <span class="ipo-mkt-pill"><span class="ipo-dot <?php echo $is_open_mkt ? '' : 'ipo-dot--closed'; ?>" aria-hidden="true"></span><?php echo esc_html((string) ($mkt['index'] ?? 'NIFTY 50')); ?>: <?php echo number_format((float) $mkt['last'], 2); ?></span>
        <span class="<?php echo esc_attr($chg_cls); ?>"><?php echo $chg_sign . number_format($chg_pct, 2); ?>%</span>
        <?php if (!empty($mkt['marketCapLakhsCr'])): ?><span>India MCap: <strong>INR <?php echo esc_html((string) $mkt['marketCapLakhsCr']); ?> L Cr</strong></span><?php endif; ?>
        <span>Market: <strong><?php echo esc_html((string) ($mkt['status'] ?? 'Close')); ?></strong><?php echo !empty($mkt['tradeDate']) ? ' (' . esc_html((string) $mkt['tradeDate']) . ')' : ''; ?></span>
      </div>
      <?php endif; ?>

      <div class="ipo-hero-grid">
        <div>
          <div class="ipo-eyebrow">
            <svg class="ipo-ico" aria-hidden="true"><use href="#ipo-ic-shield"/></svg>
            Indian Equity IPO Command Centre
          </div>
          <h1 class="ipo-h1">IPO Decision Dashboard</h1>
          <p class="ipo-lead">Complete, open-by-default 5-point checklists, 3-year financials, valuation KPIs (P/E, ROE, ROCE, D/E), Fresh vs OFS split, category demand, lot calculator, and official allotment links—without clutter.</p>
          <div class="ipo-hero-actions">
            <a class="ipo-btn ipo-btn--gold" href="#ipo-board">View IPO Board</a>
            <a class="ipo-btn ipo-btn--ghost-dark" href="#ipo-calculator">Lot Calculator</a>
            <a class="ipo-btn ipo-btn--ghost-dark" href="#ipo-allotment">Allotment Check</a>
          </div>
          <div class="ipo-updated">
            <span class="ipo-dot" aria-hidden="true"></span>
            <span>Updated: <strong><?php echo esc_html($updated); ?></strong></span>
            <span>· Always verify final terms in DRHP/RHP</span>
          </div>
        </div>
        <div class="ipo-kpi-grid" aria-label="IPO Snapshot Counts">
          <div class="ipo-kpi ipo-kpi--accent">
            <div class="ipo-kpi-num ipo-kpi-num--gold"><?php echo (int) ($counts['open'] ?? 0); ?></div>
            <div class="ipo-kpi-lbl">Open Now</div>
            <div class="ipo-kpi-sub">Live bidding issues</div>
          </div>
          <div class="ipo-kpi">
            <div class="ipo-kpi-num"><?php echo (int) ($counts['upcoming'] ?? 0); ?></div>
            <div class="ipo-kpi-lbl">Upcoming</div>
            <div class="ipo-kpi-sub">Price band announced</div>
          </div>
          <div class="ipo-kpi">
            <div class="ipo-kpi-num"><?php echo (int) ($counts['closed'] ?? 0); ?></div>
            <div class="ipo-kpi-lbl">Closed / Awaiting List</div>
            <div class="ipo-kpi-sub">Check registrar allotment</div>
          </div>
          <div class="ipo-kpi">
            <div class="ipo-kpi-num"><?php echo (int) ($counts['listed'] ?? 0); ?></div>
            <div class="ipo-kpi-lbl">Recently Listed</div>
            <div class="ipo-kpi-sub"><?php echo (int) ($counts['enriched'] ?? 0); ?> with financials &amp; KPIs</div>
          </div>
        </div>
      </div>
    </div>
  </section>

  <nav class="ipo-subnav" aria-label="IPO Dashboard Sections">
    <div class="ipo-subnav-in">
      <a class="ipo-navlink" href="#ipo-overview">Overview</a>
      <a class="ipo-navlink" href="#ipo-board">IPO Board</a>
      <a class="ipo-navlink" href="#ipo-calculator">Lot Calculator</a>
      <a class="ipo-navlink" href="#ipo-checklist">5-Point Framework</a>
      <a class="ipo-navlink" href="#ipo-research">Research Sites</a>
      <a class="ipo-navlink" href="#ipo-allotment">Allotment Portals</a>
      <a class="ipo-navlink" href="#ipo-faq">FAQ</a>
    </div>
  </nav>

  <section class="sw-sec ipo-sec ipo-sec--soft" id="ipo-board">
    <div class="sw-in">
      <div class="ipo-sec-head">
        <div>
          <span class="ipo-badge">Live IPO Cards</span>
          <h2 class="ipo-h2">Open, Upcoming, Closed &amp; Listed IPOs</h2>
          <p class="ipo-sub">Every card opens with its full 5-point checklist, valuation KPIs, Fresh vs OFS breakdown, and 3-year financial highlights ready to scan.</p>
        </div>
        <output id="ipo-visible-count" class="ipo-muted" style="font-weight:700"></output>
      </div>

      <div class="ipo-alert" role="note">
        <div class="ipo-alert-box ipo-alert-box--warn">
          <svg class="ipo-ico" aria-hidden="true"><use href="#ipo-ic-alert"/></svg>
          <div><strong>GMP Warning (Unofficial):</strong> Grey Market Premium is unofficial and unregulated. Never apply for an IPO based solely on GMP.</div>
        </div>
        <div class="ipo-alert-box ipo-alert-box--info">
          <svg class="ipo-ico" aria-hidden="true"><use href="#ipo-ic-check"/></svg>
          <div><strong>Official Allotment Only:</strong> Verify share allotment strictly on KFintech, MUFG Intime (Link Intime), or NSE/BSE official portals.</div>
        </div>
      </div>

      <div class="ipo-toolbar">
        <div class="ipo-toolbar-row">
          <div class="ipo-tabs" role="tablist" aria-label="IPO Status">
            <button type="button" class="ipo-tab" role="tab" data-tab="Open" aria-selected="true">Open <span class="ipo-tab-cnt"><?php echo (int) ($counts['open'] ?? 0); ?></span></button>
            <button type="button" class="ipo-tab" role="tab" data-tab="Upcoming" aria-selected="false">Upcoming <span class="ipo-tab-cnt"><?php echo (int) ($counts['upcoming'] ?? 0); ?></span></button>
            <button type="button" class="ipo-tab" role="tab" data-tab="Closed" aria-selected="false">Closed <span class="ipo-tab-cnt"><?php echo (int) ($counts['closed'] ?? 0); ?></span></button>
            <button type="button" class="ipo-tab" role="tab" data-tab="Listed" aria-selected="false">Listed <span class="ipo-tab-cnt"><?php echo (int) ($counts['listed'] ?? 0); ?></span></button>
            <button type="button" class="ipo-tab" role="tab" data-tab="All" aria-selected="false">All <span class="ipo-tab-cnt"><?php echo (int) ($counts['total'] ?? 0); ?></span></button>
          </div>
          <input id="ipo-search-input" class="ipo-search" type="search" placeholder="Search company, symbol, registrar..." aria-label="Search IPO by company or symbol">
        </div>
        <div class="ipo-toolbar-row">
          <div class="ipo-filters">
            <button type="button" class="ipo-seg-btn" data-seg="All" aria-pressed="true">All Segments</button>
            <button type="button" class="ipo-seg-btn" data-seg="Mainboard" aria-pressed="false">Mainboard (<?php echo (int) ($counts['mainboard'] ?? 0); ?>)</button>
            <button type="button" class="ipo-seg-btn" data-seg="SME" aria-pressed="false">SME (<?php echo (int) ($counts['sme'] ?? 0); ?>)</button>
          </div>
          <select id="ipo-rate-filter" class="ipo-rate-sel" aria-label="Filter by Score Rating">
            <option value="All">All Ratings</option>
            <option value="Strong">Strong (4-5/5)</option>
            <option value="Watch">Watch (2-3/5)</option>
            <option value="Caution">Caution (0-1/5)</option>
            <option value="Pending Data">Pending Data</option>
          </select>
        </div>
      </div>

      <div class="ipo-cards" id="ipo-cards-grid">
        <?php foreach ($issues as $ipo):
            $sym = (string) ($ipo['symbol'] ?? '');
            $name = (string) ($ipo['companyName'] ?? $sym);
            $seg = (string) ($ipo['segment'] ?? 'Mainboard');
            $st = (string) ($ipo['status'] ?? 'Upcoming');
            $sub = is_array($ipo['subscription'] ?? null) ? $ipo['subscription'] : array();
            $score = is_array($ipo['score'] ?? null) ? $ipo['score'] : array('rating' => 'Pending Data', 'points' => 0, 'maxPoints' => 5, 'checks' => array());
            $rating = (string) ($score['rating'] ?? 'Pending Data');
            $pts = (int) ($score['points'] ?? 0);
            $max_pts = (int) ($score['maxPoints'] ?? 5);
            $kpis = is_array($ipo['kpis'] ?? null) ? $ipo['kpis'] : array();
            $fin = is_array($ipo['financials'] ?? null) ? $ipo['financials'] : null;
            $objs = is_array($ipo['objectives'] ?? null) ? $ipo['objectives'] : array();
            $min_inv = $ipo['minInvestment'] ?? null;
            $fresh_pct = $ipo['freshPct'] ?? null;
            $ofs_pct = $ipo['ofsPct'] ?? null;
            $gmp = is_array($ipo['gmpReference'] ?? null) ? $ipo['gmpReference'] : null;
            $p_high = $ipo['priceHigh'] ?? null;
            $lot_sz = $ipo['lotSize'] ?? null;
            $search_blob = $name . ' ' . $sym . ' ' . $seg . ' ' . $st . ' ' . ($ipo['registrar'] ?? '');
        ?>
        <article class="ipo-card <?php echo esc_attr(a4u_ipo_card_accent($rating)); ?>" data-status="<?php echo esc_attr($st); ?>" data-segment="<?php echo esc_attr($seg); ?>" data-rating="<?php echo esc_attr($rating); ?>" data-search="<?php echo esc_attr($search_blob); ?>">
          <div class="ipo-card-top">
            <div>
              <h3 class="ipo-name"><?php echo esc_html($name); ?></h3>
              <div class="ipo-meta">
                <span><strong><?php echo esc_html($sym); ?></strong></span>
                <span class="ipo-pill <?php echo $seg === 'SME' ? 'ipo-pill--sme' : 'ipo-pill--main'; ?>"><?php echo esc_html($seg); ?></span>
                <span class="ipo-pill <?php echo esc_attr(a4u_ipo_status_class($st)); ?>"><?php echo esc_html($st); ?></span>
                <?php if (!empty($ipo['listingDate']) && $ipo['listingDate'] !== 'TBA'): ?><span>Listed <?php echo esc_html((string) $ipo['listingDate']); ?></span><?php endif; ?>
              </div>
            </div>
            <div class="ipo-score-box">
              <span class="ipo-pill <?php echo esc_attr(a4u_ipo_score_class($rating)); ?>"><?php echo esc_html($rating); ?> (<?php echo $pts; ?>/<?php echo $max_pts; ?>)</span>
              <div class="ipo-score-dots" aria-hidden="true">
                <?php for ($di = 1; $di <= 5; $di++): ?>
                <span class="ipo-sdot <?php echo $di <= $pts ? 'ipo-sdot--on' : ''; ?>"></span>
                <?php endfor; ?>
              </div>
            </div>
          </div>

          <div class="ipo-stats">
            <div>
              <div class="ipo-stat-lbl">Dates</div>
              <div class="ipo-stat-val"><?php echo esc_html((string) ($ipo['issueStartDate'] ?? 'TBA')); ?> – <?php echo esc_html((string) ($ipo['issueEndDate'] ?? 'TBA')); ?></div>
            </div>
            <div>
              <div class="ipo-stat-lbl">Price Band</div>
              <div class="ipo-stat-val"><?php echo esc_html((string) ($ipo['priceBand'] ?? 'TBA')); ?></div>
            </div>
            <div>
              <div class="ipo-stat-lbl">Lot / Min Inv</div>
              <div class="ipo-stat-val"><?php echo $lot_sz ? (int) $lot_sz . ' sh' : 'TBA'; ?><?php echo $min_inv ? ' · INR ' . number_format((float) $min_inv) : ''; ?></div>
            </div>
            <div>
              <div class="ipo-stat-lbl">Issue Size</div>
              <div class="ipo-stat-val"><?php echo esc_html((string) ($ipo['issueSize'] ?? 'Check RHP')); ?></div>
            </div>
          </div>

          <?php if ($fresh_pct !== null && $ofs_pct !== null): ?>
          <div class="ipo-split-wrap">
            <div class="ipo-split-lbl">
              <span>Fresh Issue: <?php echo (int) $fresh_pct; ?>%</span>
              <span>OFS: <?php echo (int) $ofs_pct; ?>%</span>
            </div>
            <div class="ipo-split-bar" aria-label="Fresh Issue vs OFS Split">
              <div class="ipo-split-fresh" style="width:<?php echo (int) $fresh_pct; ?>%"></div>
              <div class="ipo-split-ofs" style="width:<?php echo (int) $ofs_pct; ?>%"></div>
            </div>
          </div>
          <?php endif; ?>

          <div class="ipo-subbars" aria-label="Category Subscription">
            <div>
              <div class="ipo-bar-lbl"><span>QIB</span><span><?php echo esc_html(a4u_ipo_fmt_x($sub['qib'] ?? null)); ?></span></div>
              <div class="ipo-bar-track"><div class="ipo-bar-fill ipo-bar-fill--qib" style="width:<?php echo (int) a4u_ipo_bar_width($sub['qib'] ?? null); ?>%"></div></div>
            </div>
            <div>
              <div class="ipo-bar-lbl"><span>NII</span><span><?php echo esc_html(a4u_ipo_fmt_x($sub['nii'] ?? null)); ?></span></div>
              <div class="ipo-bar-track"><div class="ipo-bar-fill ipo-bar-fill--nii" style="width:<?php echo (int) a4u_ipo_bar_width($sub['nii'] ?? null); ?>%"></div></div>
            </div>
            <div>
              <div class="ipo-bar-lbl"><span>Retail</span><span><?php echo esc_html(a4u_ipo_fmt_x($sub['retail'] ?? null)); ?></span></div>
              <div class="ipo-bar-track"><div class="ipo-bar-fill" style="width:<?php echo (int) a4u_ipo_bar_width($sub['retail'] ?? null); ?>%"></div></div>
            </div>
          </div>

          <?php if ($gmp && !empty($gmp['value'])): ?>
          <div class="ipo-gmp-ref">
            <strong>Unofficial Reference (GMP):</strong> <?php echo esc_html((string) $gmp['value']); ?><?php echo !empty($gmp['asOf']) ? ' (as of ' . esc_html((string) $gmp['asOf']) . ')' : ''; ?> — Unregulated; do not decide solely on GMP.
          </div>
          <?php endif; ?>

          <details class="ipo-card-details" open>
            <summary>5-Point Checklist, Financials &amp; Registrar</summary>

            <?php if ($ipo['pe'] !== null || $ipo['roce'] !== null || !empty($kpis)): ?>
            <div class="ipo-kpi-chips">
              <div class="ipo-chip"><div class="ipo-chip-k">P/E</div><div class="ipo-chip-v"><?php echo $ipo['pe'] !== null ? esc_html((string) $ipo['pe']) . 'x' : '—'; ?></div></div>
              <div class="ipo-chip"><div class="ipo-chip-k">ROCE</div><div class="ipo-chip-v"><?php echo $ipo['roce'] !== null ? esc_html((string) $ipo['roce']) . '%' : '—'; ?></div></div>
              <div class="ipo-chip"><div class="ipo-chip-k">ROE</div><div class="ipo-chip-v"><?php echo isset($kpis['roe']) ? esc_html((string) $kpis['roe']) . '%' : '—'; ?></div></div>
              <div class="ipo-chip"><div class="ipo-chip-k">D/E</div><div class="ipo-chip-v"><?php echo isset($kpis['de']) ? esc_html((string) $kpis['de']) . 'x' : '—'; ?></div></div>
              <div class="ipo-chip"><div class="ipo-chip-k">P/BV</div><div class="ipo-chip-v"><?php echo isset($kpis['pbv']) ? esc_html((string) $kpis['pbv']) . 'x' : '—'; ?></div></div>
              <div class="ipo-chip"><div class="ipo-chip-k">PAT Margin</div><div class="ipo-chip-v"><?php echo isset($kpis['patMargin']) ? esc_html((string) $kpis['patMargin']) . '%' : '—'; ?></div></div>
            </div>
            <?php endif; ?>

            <?php if ($fin && !empty($fin['headers']) && !empty($fin['rows'])): ?>
            <div class="ipo-fin-wrap">
              <table class="ipo-fin-tbl">
                <thead>
                  <tr><?php foreach ($fin['headers'] as $fh): ?><th><?php echo esc_html((string) $fh); ?></th><?php endforeach; ?></tr>
                </thead>
                <tbody>
                  <?php foreach ($fin['rows'] as $fr): ?>
                  <tr><?php foreach ($fr as $fc): ?><td><?php echo esc_html((string) $fc); ?></td><?php endforeach; ?></tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
            <?php endif; ?>

            <?php if (!empty($score['checks']) && is_array($score['checks'])): ?>
            <ul class="ipo-check-list">
              <?php foreach ($score['checks'] as $chk):
                  $cst = (string) ($chk['state'] ?? 'pending');
                  $cls = $cst === 'pass' ? 'ipo-st-pass' : ($cst === 'warn' ? 'ipo-st-warn' : ($cst === 'fail' ? 'ipo-st-fail' : 'ipo-st-pending'));
                  $dot = $cst === 'pass' ? 'ipo-st-dot--pass' : ($cst === 'warn' ? 'ipo-st-dot--warn' : ($cst === 'fail' ? 'ipo-st-dot--fail' : 'ipo-st-dot--pending'));
              ?>
              <li class="ipo-check-item">
                <span class="ipo-check-lbl"><span class="ipo-st-dot <?php echo esc_attr($dot); ?>" aria-hidden="true"></span><?php echo esc_html((string) ($chk['label'] ?? '')); ?></span>
                <span class="<?php echo esc_attr($cls); ?>"><?php echo esc_html((string) ($chk['detail'] ?? '')); ?></span>
              </li>
              <?php endforeach; ?>
            </ul>
            <?php endif; ?>

            <?php if (!empty($objs)): ?>
            <ul class="ipo-obj-list">
              <?php foreach (array_slice($objs, 0, 3) as $ob): ?>
              <li><strong><?php echo esc_html((string) ($ob['label'] ?? '')); ?></strong><?php echo !empty($ob['amount']) && $ob['amount'] !== 'TBD' ? ' (INR ' . esc_html((string) $ob['amount']) . ' Cr)' : ''; ?></li>
              <?php endforeach; ?>
            </ul>
            <?php endif; ?>

            <?php if (!empty($ipo['about'])): ?>
            <div class="ipo-about"><?php echo esc_html((string) $ipo['about']); ?></div>
            <?php endif; ?>

            <div class="ipo-meta-foot">
              <strong>Registrar:</strong> <?php echo esc_html((string) ($ipo['registrar'] ?? 'Verify in RHP')); ?>
              <?php if (!empty($ipo['faceValue'])): ?> · <strong>Face Value:</strong> <?php echo esc_html((string) $ipo['faceValue']); ?><?php endif; ?>
              <?php if ($sub['total'] !== null): ?> · <strong>Total Sub:</strong> <?php echo esc_html(a4u_ipo_fmt_x($sub['total'])); ?><?php endif; ?>
            </div>
          </details>

          <div class="ipo-card-actions">
            <?php if ($p_high && $lot_sz): ?>
            <button type="button" class="ipo-btn ipo-btn--outline ipo-btn--sm ipo-load-calc" data-price="<?php echo esc_attr((string) $p_high); ?>" data-lot="<?php echo (int) $lot_sz; ?>" data-name="<?php echo esc_attr($name); ?>">
              <svg class="ipo-ico" style="width:14px;height:14px" aria-hidden="true"><use href="#ipo-ic-calc"/></svg>
              Load in Calculator
            </button>
            <?php endif; ?>
            <?php if (!empty($ipo['registrarUrl'])): ?>
            <a class="ipo-btn ipo-btn--navy ipo-btn--sm" href="<?php echo esc_url($ipo['registrarUrl']); ?>" target="_blank" rel="noopener noreferrer">
              Allotment Check
              <svg class="ipo-ico" style="width:13px;height:13px" aria-hidden="true"><use href="#ipo-ic-ext"/></svg>
            </a>
            <?php endif; ?>
          </div>
        </article>
        <?php endforeach; ?>
        <div id="ipo-empty-state" class="ipo-empty" <?php echo empty($issues) ? '' : 'hidden'; ?>>No IPOs currently available for this filter. Please check another tab or review the portals below.</div>
      </div>
    </div>
  </section>

  <section class="sw-sec ipo-sec ipo-sec--white" id="ipo-calculator">
    <div class="sw-in">
      <div class="ipo-sec-head">
        <div>
          <span class="ipo-badge">Decision Tool</span>
          <h2 class="ipo-h2">IPO Lot &amp; Listing Scenario Calculator</h2>
          <p class="ipo-sub">Click “Load in Calculator” on any IPO card above—or enter numbers manually—to verify blocked funds, Retail/sHNI/bHNI eligibility, and listing-day P&amp;L.</p>
        </div>
      </div>
      <div class="ipo-calc-grid">
        <div class="ipo-panel">
          <div id="ipo-calc-loaded" class="ipo-calc-loaded" hidden></div>
          <div class="ipo-form-grid">
            <div class="ipo-field">
              <label for="ipo-calc-price">Upper Band Price (INR)</label>
              <input id="ipo-calc-price" type="number" min="1" step="0.5" value="106">
            </div>
            <div class="ipo-field">
              <label for="ipo-calc-lot">Shares per Lot</label>
              <input id="ipo-calc-lot" type="number" min="1" step="1" value="141">
            </div>
            <div class="ipo-field">
              <label for="ipo-calc-lots">Number of Lots</label>
              <input id="ipo-calc-lots" type="number" min="1" max="500" step="1" value="1">
            </div>
            <div class="ipo-field">
              <label for="ipo-calc-cat">Investor Category</label>
              <select id="ipo-calc-cat">
                <option value="Retail">Retail (up to INR 2,00,000)</option>
                <option value="sHNI">sHNI (INR 2L to 10L)</option>
                <option value="bHNI">bHNI (above INR 10L)</option>
              </select>
            </div>
          </div>
          <div class="ipo-muted" style="margin-top:12px">Note: Retail applicants typically bid at Cut-off price for 1 lot in oversubscribed Mainboard IPOs to preserve lottery odds.</div>
        </div>
        <div class="ipo-panel">
          <div class="ipo-calc-summary">
            <div class="ipo-sum-box">
              <div class="ipo-stat-lbl">Total Shares Applied</div>
              <output id="ipo-calc-shares" class="ipo-sum-val">141 shares</output>
            </div>
            <div class="ipo-sum-box">
              <div class="ipo-stat-lbl">Amount Blocked (ASBA/UPI)</div>
              <output id="ipo-calc-amount" class="ipo-sum-val">INR 14,946</output>
            </div>
          </div>
          <div id="ipo-calc-cap-note" class="ipo-gain" style="font-size:13px;margin-bottom:12px">Within standard Retail application band.</div>
          <div class="ipo-table-wrap">
            <table class="ipo-table">
              <thead>
                <tr><th>Listing Move</th><th>Est. Price</th><th>Position Value</th><th>Indicative P&amp;L</th></tr>
              </thead>
              <tbody id="ipo-calc-scenarios">
                <tr><td>-15%</td><td>INR 90.1</td><td>INR 12,704</td><td class="ipo-loss">-INR 2,242</td></tr>
                <tr><td>0%</td><td>INR 106.0</td><td>INR 14,946</td><td>INR 0</td></tr>
                <tr><td>+15%</td><td>INR 121.9</td><td>INR 17,188</td><td class="ipo-gain">+INR 2,242</td></tr>
                <tr><td>+35%</td><td>INR 143.1</td><td>INR 20,177</td><td class="ipo-gain">+INR 5,231</td></tr>
                <tr><td>+60%</td><td>INR 169.6</td><td>INR 23,914</td><td class="ipo-gain">+INR 8,968</td></tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
  </section>

  <section class="sw-sec ipo-sec ipo-sec--soft" id="ipo-checklist">
    <div class="sw-in">
      <div class="ipo-sec-head">
        <div>
          <span class="ipo-badge">Scoring Framework</span>
          <h2 class="ipo-h2">5-Point IPO Decision Checklist</h2>
          <p class="ipo-sub">Every card score (Strong / Watch / Caution) comes from these transparent, rules-based benchmarks.</p>
        </div>
      </div>
      <div class="ipo-chk-grid">
        <div class="ipo-chk-card"><span class="ipo-chk-num">1</span><h3>Institutional Demand</h3><p>Strong benchmark: QIB 5x+ or Total subscription 3x+ by final bidding day.</p></div>
        <div class="ipo-chk-card"><span class="ipo-chk-num">2</span><h3>Broad Participation</h3><p>Healthy interest across NII (2x+) and Retail (1.5x+) investor categories.</p></div>
        <div class="ipo-chk-card"><span class="ipo-chk-num">3</span><h3>Valuation (P/E)</h3><p>Reasonable P/E (30x or lower, or aligned within 15% of listed sector peers).</p></div>
        <div class="ipo-chk-card"><span class="ipo-chk-num">4</span><h3>Capital Efficiency</h3><p>ROCE of 15%+ supported by steady 3-year Revenue, EBITDA, and PAT trends.</p></div>
        <div class="ipo-chk-card"><span class="ipo-chk-num">5</span><h3>Issue Structure &amp; Risk</h3><p>Fresh Issue preferred over 100% OFS; SME issues carry larger lots and higher risk.</p></div>
      </div>
    </div>
  </section>

  <section class="sw-sec ipo-sec ipo-sec--white" id="ipo-research">
    <div class="sw-in">
      <div class="ipo-sec-head">
        <div>
          <span class="ipo-badge">External Reference</span>
          <h2 class="ipo-h2">8 Best Indian IPO Research Websites</h2>
          <p class="ipo-sub">Optional specialist portals for deeper peer checks, RHP PDFs, and daily news.</p>
        </div>
      </div>
      <div class="ipo-ref-grid">
        <?php foreach ($platforms as $pf): ?>
        <div class="ipo-ref-card">
          <span class="ipo-ref-tag"><?php echo esc_html((string) ($pf['bestFor'] ?? 'Research')); ?></span>
          <h3 class="ipo-ref-title"><?php echo esc_html((string) ($pf['name'] ?? '')); ?></h3>
          <p class="ipo-ref-desc"><?php echo esc_html((string) ($pf['summary'] ?? '')); ?></p>
          <a class="ipo-btn ipo-btn--outline ipo-btn--sm" href="<?php echo esc_url((string) ($pf['url'] ?? '#')); ?>" target="_blank" rel="noopener noreferrer">
            Open Site
            <svg class="ipo-ico" style="width:13px;height:13px" aria-hidden="true"><use href="#ipo-ic-ext"/></svg>
          </a>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </section>

  <section class="sw-sec ipo-sec ipo-sec--navy" id="ipo-allotment">
    <div class="sw-in">
      <div class="ipo-sec-head">
        <div>
          <span class="ipo-badge">Official Verification</span>
          <h2 class="ipo-h2">Official Registrar &amp; Exchange Allotment Portals</h2>
          <p class="ipo-sub">Never enter your PAN on unknown third-party sites. Use only these official portals.</p>
        </div>
      </div>
      <div class="ipo-reg-grid">
        <?php foreach ($registrars as $rg): ?>
        <div class="ipo-reg-card">
          <div class="ipo-reg-role"><?php echo esc_html((string) ($rg['role'] ?? 'Official')); ?></div>
          <h3 class="ipo-reg-name"><?php echo esc_html((string) ($rg['name'] ?? '')); ?></h3>
          <a class="ipo-btn ipo-btn--gold ipo-btn--sm" href="<?php echo esc_url((string) ($rg['url'] ?? '#')); ?>" target="_blank" rel="noopener noreferrer">
            Check Status
            <svg class="ipo-ico" style="width:13px;height:13px" aria-hidden="true"><use href="#ipo-ic-ext"/></svg>
          </a>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </section>

  <section class="sw-sec ipo-sec ipo-sec--soft" id="ipo-faq">
    <div class="sw-in">
      <div class="ipo-sec-head">
        <div>
          <span class="ipo-badge">FAQ</span>
          <h2 class="ipo-h2">Frequently Asked Questions</h2>
        </div>
      </div>
      <div class="ipo-faq-list">
        <?php foreach ($faqs as $f): ?>
        <details class="ipo-faq-item">
          <summary><?php echo esc_html($f['q']); ?></summary>
          <div><?php echo esc_html($f['a']); ?></div>
        </details>
        <?php endforeach; ?>
      </div>

      <div class="ipo-cta-band">
        <div>
          <h3 style="margin:0 0 4px;font-size:19px;color:#061428">Need a second look before applying?</h3>
          <p style="margin:0;font-size:14px;color:#475569">Message Advisor4u on official WhatsApp for Demat setup, ASBA/UPI guidance, or equity allocation planning.</p>
        </div>
        <a class="ipo-btn ipo-btn--wa" href="<?php echo esc_url($wa_url); ?>" target="_blank" rel="noopener noreferrer">WhatsApp Support (+91 72649 29001)</a>
      </div>

      <div class="ipo-related" aria-label="Related Advisor4u Pages">
        <a class="ipo-btn ipo-btn--outline ipo-btn--sm" href="/stocks/" data-sw-cta="ipo_to_stocks">Explore Stocks Hub</a>
        <a class="ipo-btn ipo-btn--outline ipo-btn--sm" href="/stock-broking/" data-sw-cta="ipo_to_broking">Open Demat / Broking</a>
        <a class="ipo-btn ipo-btn--outline ipo-btn--sm" href="/fund-decision-dashboard/" data-sw-cta="ipo_to_fund_dash">Compare Mutual Fund Dashboard</a>
        <a class="ipo-btn ipo-btn--outline ipo-btn--sm" href="/unlisted-equity/" data-sw-cta="ipo_to_unlisted">View Unlisted Equity</a>
        <a class="ipo-btn ipo-btn--outline ipo-btn--sm" href="/disclaimer/" data-sw-cta="ipo_to_disclaimer">Read Disclaimer</a>
      </div>
    </div>
  </section>
</div>
<script type="application/ld+json"><?php echo wp_json_encode($faq_ld, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?></script>
<script id="a4u-ipo-script"><?php echo a4u_ipo_js(); ?></script>
        <?php
        return (string) ob_get_clean();
    }

    add_shortcode('a4u_ipo_dashboard', 'a4u_ipo_shortcode');
}
