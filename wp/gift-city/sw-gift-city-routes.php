/**
 * SW | GIFT City Funds Dynamic Router (Option A — Zero manual WP pages)
 * Paste into WPCode as a PHP Snippet (Auto Insert -> Run Everywhere). No opening PHP tag needed.
 *
 * Routes handled:
 *   /gift-city-sitemap.xml          -> Dynamic XML sitemap of all GIFT City funds
 *   /gift-city-funds/               -> SSR Hub page (piggybacks on WP page slug 'gift-city-funds')
 *   /gift-city-funds/<slug>/        -> Dynamic SSR micro-page for ANY fund in daily_market_hub.json
 *   /gift-city-fund/?fund=<slug>    -> 301 redirect to clean /gift-city-funds/<slug>/ URL
 *
 * Assets loaded from GitHub Pages (update UI in Git without touching WPCode):
 *   https://pankajsahare.github.io/sahare-market-hub/assets/gift-city/gift-city.css
 *   https://pankajsahare.github.io/sahare-market-hub/assets/gift-city/gift-city.js
 */
(function () {
  'use strict';

  $path = trim((string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');

  $is_xml      = ($path === 'gift-city-sitemap.xml');
  $is_hub      = ($path === 'gift-city-funds');
  $is_old_base = ($path === 'gift-city-fund');
  $fund_slug   = '';

  if (strpos($path, 'gift-city-funds/') === 0) {
    $rest = substr($path, strlen('gift-city-funds/'));
    if ($rest !== '' && strpos($rest, '/') === false) {
      $fund_slug = strtolower(sanitize_title_for_query($rest));
    }
  }

  // Always add our custom sitemap to WordPress robots_txt output (in case ThinkRank honors the filter)
  add_filter('robots_txt', static function ($output) {
    $line = 'Sitemap: ' . home_url('/gift-city-sitemap.xml');
    if (strpos((string) $output, $line) === false) {
      $output = rtrim((string) $output) . "\n\n" . $line . "\n";
    }
    return $output;
  }, 99);

  if (!$is_xml && !$is_hub && !$is_old_base && $fund_slug === '') {
    return;
  }

  $json_url = 'https://pankajsahare.github.io/sahare-market-hub/daily_market_hub.json';
  $css_url  = 'https://pankajsahare.github.io/sahare-market-hub/assets/gift-city/gift-city.css';
  $js_url   = 'https://pankajsahare.github.io/sahare-market-hub/assets/gift-city/gift-city.js';
  $asset_v  = '1.0.0';
  $wa_base  = 'https://wa.me/917264929001';

  $slugify = static function (string $name): string {
    $s = strtolower($name);
    $s = preg_replace('/s\s*&\s*p/', 'sp', $s);
    $s = str_replace('&', '-and-', $s);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return trim((string) $s, '-');
  };

  $parse_fee = static function ($val): float {
    if (preg_match('/[\d.]+/', (string) $val, $m)) return (float) $m[0];
    return 999.0;
  };

  $parse_min = static function ($val): float {
    $clean = str_replace(',', '', (string) $val);
    if (preg_match('/[\d.]+/', $clean, $m)) return (float) $m[0];
    return 999999.0;
  };

  $cat_of = static function (array $f): string {
    $txt = strtolower(($f['name'] ?? '') . ' ' . ($f['details']['benchmark'] ?? ''));
    if (strpos($txt, 's&p') !== false || strpos($txt, 'nasdaq') !== false) return 'us';
    if (strpos($txt, 'china') !== false || strpos($txt, 'emerging') !== false || strpos($txt, 'msci em') !== false) return 'em';
    return 'global';
  };

  $risk_cls = static function (string $risk): string {
    $r = strtolower($risk);
    if (strpos($r, 'very high') !== false) return 'bad';
    if (strpos($r, 'high') !== false) return 'warn';
    return 'ok';
  };

  $wa_link = static function (string $msg) use ($wa_base): string {
    return $wa_base . '?text=' . rawurlencode($msg);
  };

  // Cached fetch matching SW | Global market routes S5 (stale-while-revalidate option + transient)
  $get_hub = static function () use ($json_url, $slugify, $parse_fee, $parse_min, $cat_of): array {
    static $memo = null;
    if ($memo !== null) return $memo;

    $snap = get_option('sfs_gift_snapshot_1', []);
    if (!get_transient('sfs_gift_next_1')) {
      set_transient('sfs_gift_next_1', 1, 90); // 90s retry backoff if fetch fails
      $res = wp_safe_remote_get($json_url, ['timeout' => 4, 'limit_response_size' => 1000000]);
      if (!is_wp_error($res) && (int) wp_remote_retrieve_response_code($res) === 200) {
        $d = json_decode(wp_remote_retrieve_body($res), true);
        if (is_array($d) && !empty($d['gift_city_funds']) && is_array($d['gift_city_funds'])) {
          $snap = $d;
          update_option('sfs_gift_snapshot_1', $snap, false);
          set_transient('sfs_gift_next_1', 1, 900); // 15-min TTL on success
        }
      }
    }

    $funds = [];
    foreach ((array) ($snap['gift_city_funds'] ?? []) as $item) {
      if (!is_array($item) || empty($item['name'])) continue;
      $name = (string) $item['name'];
      $d    = is_array($item['details'] ?? null) ? $item['details'] : [];
      $funds[] = [
        'name'      => $name,
        'slug'      => $slugify($name),
        'benchmark' => (string) ($d['benchmark'] ?? '—'),
        'fee_text'  => (string) ($d['expense_ratio'] ?? '—'),
        'fee_num'   => $parse_fee($d['expense_ratio'] ?? ''),
        'min_text'  => (string) ($d['min_investment'] ?? '—'),
        'min_num'   => $parse_min($d['min_investment'] ?? ''),
        'risk'      => (string) ($d['risk'] ?? '—'),
        'cat'       => $cat_of($item),
      ];
    }

    $memo = [
      'as_of' => (string) ($snap['as_of_date'] ?? gmdate('Y-m-d')),
      'funds' => $funds,
    ];
    return $memo;
  };

  // Output-buffer SEO meta rewriter (mirrors WPCode 4334 ThinkRank-compatible approach)
  $replace_seo_head = static function (string $html, string $canonical, string $desc, string $title): string {
    // Canonical (single tag)
    $canon_tag = '<link rel="canonical" href="' . esc_url($canonical) . '" />';
    $seen_c = 0;
    $html = preg_replace_callback('/<link\b[^>]*\brel\s*=\s*["\']canonical["\'][^>]*>\s*/i', static function () use (&$seen_c, $canon_tag) {
      return 0 === $seen_c++ ? $canon_tag . "\n" : '';
    }, $html);
    if (0 === $seen_c) {
      $html = preg_replace('/<\/head>/i', $canon_tag . "\n</head>", $html, 1);
    }

    // Meta description (single tag)
    $desc_tag = '<meta name="description" content="' . esc_attr($desc) . '" />';
    $seen_d = 0;
    $html = preg_replace_callback('/<meta\b[^>]*\bname\s*=\s*["\']description["\'][^>]*>\s*/i', static function () use (&$seen_d, $desc_tag) {
      return 0 === $seen_d++ ? $desc_tag . "\n" : '';
    }, $html);
    if (0 === $seen_d) {
      $html = preg_replace('/<\/head>/i', $desc_tag . "\n</head>", $html, 1);
    }

    // OpenGraph & Twitter tags
    $safe_d = esc_attr($desc);
    $safe_t = esc_attr($title);
    $safe_u = esc_url($canonical);
    $html = preg_replace('/(<meta\b[^>]*\bproperty\s*=\s*["\']og:description["\'][^>]*\bcontent\s*=\s*["\'])[^"\']*/i', '${1}' . $safe_d, $html);
    $html = preg_replace('/(<meta\b[^>]*\bproperty\s*=\s*["\']og:title["\'][^>]*\bcontent\s*=\s*["\'])[^"\']*/i', '${1}' . $safe_t, $html);
    $html = preg_replace('/(<meta\b[^>]*\bproperty\s*=\s*["\']og:url["\'][^>]*\bcontent\s*=\s*["\'])[^"\']*/i', '${1}' . $safe_u, $html);
    $html = preg_replace('/(<meta\b[^>]*\bname\s*=\s*["\']twitter:description["\'][^>]*\bcontent\s*=\s*["\'])[^"\']*/i', '${1}' . $safe_d, $html);
    $html = preg_replace('/(<meta\b[^>]*\bname\s*=\s*["\']twitter:title["\'][^>]*\bcontent\s*=\s*["\'])[^"\']*/i', '${1}' . $safe_t, $html);

    return $html;
  };

  // 1) Dynamic XML sitemap: /gift-city-sitemap.xml
  if ($is_xml) {
    add_action('template_redirect', static function () use ($get_hub) {
      $data    = $get_hub();
      $lastmod = preg_match('/^\d{4}-\d{2}-\d{2}/', $data['as_of']) ? substr($data['as_of'], 0, 10) : gmdate('Y-m-d');
      status_header(200);
      header('Content-Type: application/xml; charset=UTF-8');
      header('Cache-Control: public, max-age=1800');
      echo '<' . '?xml version="1.0" encoding="UTF-8"?' . '>' . "\n";
      echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
      echo '  <url><loc>' . esc_xml(home_url('/gift-city-funds/')) . '</loc><lastmod>' . esc_xml($lastmod) . '</lastmod><changefreq>daily</changefreq><priority>0.9</priority></url>' . "\n";
      foreach ($data['funds'] as $f) {
        $loc = home_url('/gift-city-funds/' . $f['slug'] . '/');
        echo '  <url><loc>' . esc_xml($loc) . '</loc><lastmod>' . esc_xml($lastmod) . '</lastmod><changefreq>daily</changefreq><priority>0.9</priority></url>' . "\n";
      }
      echo '</urlset>';
      exit;
    }, -40);
    return;
  }

  // 2) Legacy /gift-city-fund/?fund=... -> 301 redirect to clean dynamic URL
  if ($is_old_base) {
    add_action('template_redirect', static function () use ($get_hub) {
      $raw = isset($_GET['fund']) ? strtolower(sanitize_title_for_query((string) wp_unslash($_GET['fund']))) : '';
      // Map legacy "sandp" URL to "sp"
      $raw = str_replace('sandp', 'sp', $raw);
      $data = $get_hub();
      foreach ($data['funds'] as $f) {
        if ($f['slug'] === $raw) {
          wp_safe_redirect(home_url('/gift-city-funds/' . $f['slug'] . '/'), 301);
          exit;
        }
      }
      wp_safe_redirect(home_url('/gift-city-funds/'), 301);
      exit;
    }, -38);
    return;
  }

  // Do NOT shadow an existing published WordPress child page while migrating
  if ($fund_slug !== '' && get_page_by_path($path)) {
    return;
  }

  // Route dynamic child URL to base WP page 'gift-city-funds'
  if ($fund_slug !== '') {
    add_filter('request', static function () {
      return ['pagename' => 'gift-city-funds'];
    }, 101);
  }

  // Shared asset enqueue & body class & hide Astra duplicate title
  add_filter('body_class', static function ($classes) {
    $classes[] = 'sfs-gift-route';
    return $classes;
  });
  add_filter('astra_the_title_enabled', '__return_false');
  add_action('wp_enqueue_scripts', static function () use ($css_url, $js_url, $asset_v) {
    wp_enqueue_style('sfs-gift-fonts', 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap', [], null);
    wp_enqueue_style('sfs-gift-city', $css_url, [], $asset_v);
    wp_enqueue_script('sfs-gift-city', $js_url, [], $asset_v, true);
  }, 20);

  // 3) Hub route: /gift-city-funds/
  if ($is_hub) {
    $data  = $get_hub();
    $funds = $data['funds'];
    $url   = home_url('/gift-city-funds/');
    $title = 'GIFT City Funds (USD) | Compare IFSC Global Equity Funds — Sahare Financial Services';
    $desc  = 'Compare ' . count($funds) . ' USD-denominated GIFT City (IFSC) retail funds — benchmarks, expense ratios, minimum investment, risk profile, and LRS onboarding support from Sahare Financial Services (ARN-151469).';

    add_action('template_redirect', static function () use ($url, $desc, $title, $replace_seo_head) {
      if (!is_page('gift-city-funds')) return;
      remove_action('template_redirect', 'redirect_canonical');
      remove_action('wp_head', 'rel_canonical');
      add_filter('pre_get_document_title', static function () use ($title) { return $title; }, 1000);
      ob_start(static function ($html) use ($url, $desc, $title, $replace_seo_head) {
        return $replace_seo_head((string) $html, $url, $desc, $title);
      });
    }, -35);

    add_action('wp_head', static function () use ($url) {
      $schema = [
        '@context' => 'https://schema.org',
        '@type' => 'BreadcrumbList',
        'itemListElement' => [
          ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => home_url('/')],
          ['@type' => 'ListItem', 'position' => 2, 'name' => 'GIFT City Funds (USD)', 'item' => $url],
        ],
      ];
      echo '<script type="application/ld+json">' . wp_json_encode($schema, JSON_HEX_TAG) . '</script>' . "\n";
    });

    add_filter('the_content', static function ($content) use ($data, $funds, $risk_cls, $wa_link) {
      if (!is_main_query() || !in_the_loop() || !is_page('gift-city-funds')) return $content;

      $fees = array_filter(array_column($funds, 'fee_num'), static function ($v) { return $v < 900; });
      $mins = array_filter(array_column($funds, 'min_num'), static function ($v) { return $v < 900000; });
      $min_fee = $fees ? number_format(min($fees), 2) . '%' : '—';
      $min_tkt = $mins ? '$' . number_format(min($mins), 0) : '—';

      $cards = '';
      foreach ($funds as $f) {
        $f_url = home_url('/gift-city-funds/' . $f['slug'] . '/');
        $cat_label = $f['cat'] === 'us' ? 'US Index' : ($f['cat'] === 'em' ? 'Emerging / China' : 'Global Equity');
        $search_blob = $f['name'] . ' ' . $f['benchmark'] . ' ' . $f['risk'];
        $wa = $wa_link('Hello Sahare Financial Services, I checked GIFT City Fund (' . $f['name'] . ') on advisor4u.in and would like details on investing in USD.');
        $cards .= '<article class="sfs-card"'
          . ' data-slug="' . esc_attr($f['slug']) . '"'
          . ' data-name="' . esc_attr($f['name']) . '"'
          . ' data-cat="' . esc_attr($f['cat']) . '"'
          . ' data-fee="' . esc_attr((string) $f['fee_num']) . '"'
          . ' data-fee-text="' . esc_attr($f['fee_text']) . '"'
          . ' data-min="' . esc_attr((string) $f['min_num']) . '"'
          . ' data-min-text="' . esc_attr($f['min_text']) . '"'
          . ' data-benchmark="' . esc_attr($f['benchmark']) . '"'
          . ' data-risk="' . esc_attr($f['risk']) . '"'
          . ' data-search="' . esc_attr($search_blob) . '">'
          . '<div class="sfs-card-top">'
          . '<span class="sfs-badge info">' . esc_html($cat_label) . '</span>'
          . '<label class="sfs-cmp-label"><input type="checkbox" data-cmp="' . esc_attr($f['slug']) . '"> Compare</label>'
          . '</div>'
          . '<h2><a href="' . esc_url($f_url) . '">' . esc_html($f['name']) . '</a></h2>'
          . '<div class="sfs-kv"><span class="sfs-kv-k">Benchmark</span><span class="sfs-kv-v">' . esc_html($f['benchmark']) . '</span></div>'
          . '<div class="sfs-kv"><span class="sfs-kv-k">Expense Ratio</span><span class="sfs-kv-v">' . esc_html($f['fee_text']) . '</span></div>'
          . '<div class="sfs-kv"><span class="sfs-kv-k">Min Investment</span><span class="sfs-kv-v">' . esc_html($f['min_text']) . '</span></div>'
          . '<div class="sfs-kv"><span class="sfs-kv-k">Risk Level</span><span class="sfs-kv-v"><span class="sfs-badge ' . esc_attr($risk_cls($f['risk'])) . '" style="margin:0;">' . esc_html($f['risk']) . '</span></span></div>'
          . '<div class="sfs-card-actions">'
          . '<a class="sfs-btn sfs-btn-primary" href="' . esc_url($f_url) . '">View Fund Page →</a>'
          . '<a class="sfs-btn sfs-btn-wa" rel="noopener" target="_blank" href="' . esc_url($wa) . '">💬 Enquire</a>'
          . '</div>'
          . '</article>';
      }

      $wa_gen = $wa_link('Hello Sahare Financial Services, I would like to understand GIFT City USD Funds and LRS process.');

      return '<div class="sfs-gift-wrap">'
        . '<div class="sfs-gmoffset"></div>'
        . '<nav class="sfs-crumb" aria-label="Breadcrumb"><a href="' . esc_url(home_url('/')) . '">Home</a> <span>/</span> <a href="' . esc_url(home_url('/mutual-fund-analyzer/#gift')) . '">Market Hub</a> <span>/</span> <span aria-current="page">GIFT City Funds (USD)</span></nav>'
        . '<header class="sfs-g-hero">'
          . '<div>'
            . '<span class="sfs-g-eyebrow">GIFT IFSC · Global USD Investing</span>'
            . '<h1>GIFT City Funds (USD)</h1>'
            . '<p>Explore USD-denominated retail funds domiciled in GIFT IFSC India for global equity diversification — compare benchmarks, fees, minimum ticket sizes, and open dedicated fund pages.</p>'
            . '<div class="sfs-g-meta">AMFI ARN-151469 | EUIN: E266872 • Data (As of: ' . esc_html($data['as_of']) . ')</div>'
          . '</div>'
          . '<div class="sfs-g-stats" aria-label="Summary stats">'
            . '<div><div class="sfs-g-stat-v">' . esc_html((string) count($funds)) . '</div><div class="sfs-g-stat-k">Funds Listed</div></div>'
            . '<div><div class="sfs-g-stat-v">' . esc_html($min_fee) . '</div><div class="sfs-g-stat-k">Lowest Fee</div></div>'
            . '<div><div class="sfs-g-stat-v">' . esc_html($min_tkt) . '</div><div class="sfs-g-stat-k">Min Ticket</div></div>'
          . '</div>'
        . '</header>'
        . '<section class="sfs-g-highlights" aria-label="Key features">'
          . '<div class="sfs-g-hl"><strong>💵 USD Denominated</strong>Exposure to global markets in US Dollars without opening an overseas brokerage account.</div>'
          . '<div class="sfs-g-hl"><strong>🏛️ Regulated in India</strong>Funds operate inside GIFT City IFSC under the IFSCA regulatory framework.</div>'
          . '<div class="sfs-g-hl"><strong>📄 Low Entry Ticket</strong>Most retail funds start from USD 100, making phased global allocation practical.</div>'
          . '<div class="sfs-g-hl"><strong>🧭 Guided Onboarding</strong>Support with KYC, LRS remittance guidance, and documentation from Sahare Financial Services.</div>'
        . '</section>'
        . '<section class="sfs-g-controls" aria-label="Filter and sort funds">'
          . '<div class="sfs-g-row">'
            . '<label class="sfs-sr-only" for="sfs-g-search">Search GIFT City funds</label>'
            . '<input type="search" id="sfs-g-search" class="sfs-input" placeholder="Search fund name or benchmark (e.g., S&amp;P 500, Nasdaq, MSCI)…" autocomplete="off" />'
            . '<label class="sfs-sr-only" for="sfs-g-sort">Sort funds</label>'
            . '<select id="sfs-g-sort" class="sfs-select">'
              . '<option value="fee-asc">Sort: Lowest Expense Ratio</option>'
              . '<option value="fee-desc">Sort: Highest Expense Ratio</option>'
              . '<option value="min-asc">Sort: Lowest Min Investment</option>'
              . '<option value="name-asc">Sort: Name (A–Z)</option>'
            . '</select>'
          . '</div>'
          . '<div class="sfs-chips" role="group" aria-label="Category filters">'
            . '<button type="button" class="sfs-chip active" data-filter="all">All Funds</button>'
            . '<button type="button" class="sfs-chip" data-filter="us">US Indices</button>'
            . '<button type="button" class="sfs-chip" data-filter="global">Global / Developed</button>'
            . '<button type="button" class="sfs-chip" data-filter="em">Emerging &amp; China</button>'
            . '<button type="button" class="sfs-chip" data-filter="lowfee">Low Fee (≤ 0.50%)</button>'
          . '</div>'
        . '</section>'
        . '<main id="sfs-g-grid" class="sfs-grid">' . $cards . '<div id="sfs-g-empty" class="sfs-empty" hidden>No GIFT City funds match your current filter. Try clearing the search box.</div></main>'
        . '<section id="sfs-cmp-box" class="sfs-cmp-box" aria-live="polite"><div class="sfs-cmp-head"><h3>Side-by-Side Comparison (<span id="sfs-cmp-count">0</span>/3)</h3><button type="button" class="sfs-btn sfs-btn-ghost" id="sfs-cmp-clear">Clear Comparison</button></div><div class="sfs-table-scroll" id="sfs-cmp-table-wrap"></div></section>'
        . '<section class="sfs-cta-banner"><div><h3>Need help choosing or remitting under LRS?</h3><p>Get personalised documentation, KYC, and global allocation guidance from Pankaj Digambar Sahare.</p></div><a class="sfs-btn sfs-btn-wa" rel="noopener" target="_blank" href="' . esc_url($wa_gen) . '">💬 Discuss on WhatsApp</a></section>'
        . '<section class="sfs-faq" aria-label="Frequently Asked Questions"><h2>Frequently Asked Questions</h2>'
          . '<details><summary>What are GIFT City retail funds?</summary><p>They are investment schemes domiciled in Gujarat International Finance Tec-City (GIFT IFSC) and regulated by IFSCA. They allow eligible resident Indians (via LRS) and NRIs to invest in global markets using US Dollars (USD).</p></details>'
          . '<details><summary>What should I consider before investing in USD funds?</summary><p>Consider equity market volatility, USD/INR currency movement, expense ratios, tax treatment (consult your CA for current capital gains/TCS rules), and your investment horizon. This page is for educational information only.</p></details>'
          . '<details><summary>How is the minimum investment funded?</summary><p>Resident Indian investors typically fund investments in USD under the RBI Liberalised Remittance Scheme (LRS). Actual eligibility, KYC requirements, and transfer limits depend on the specific AMC/IFSC scheme rules.</p></details>'
        . '</section>'
        . '<div class="sfs-disclaimer"><strong>Regulatory Disclaimer:</strong> Investments in securities and GIFT IFSC funds are subject to market and currency risks; read all scheme-related documents carefully before investing. Past performance may or may not be sustained. Data shown is for educational purposes only and does not constitute investment advice. Pankaj Digambar Sahare is an AMFI-registered Mutual Fund Distributor and not a SEBI-registered Investment Adviser. (Sahare Financial Services | AMFI ARN-151469 | EUIN: E266872 | New India Assurance Code: AG00121521).</div>'
        . '</div>';
    }, 110);

    return;
  }

  // 4) Dynamic Fund Micro-Page route: /gift-city-funds/<slug>/
  $data  = $get_hub();
  $funds = $data['funds'];
  $fund  = null;
  foreach ($funds as $f) {
    if ($f['slug'] === $fund_slug) { $fund = $f; break; }
  }

  $url   = home_url('/gift-city-funds/' . $fund_slug . '/');
  $title = $fund
    ? $fund['name'] . ' | GIFT City USD Fund — Sahare Financial Services'
    : 'Fund Not Found | GIFT City Funds — Sahare Financial Services';
  $desc  = $fund
    ? 'Explore ' . $fund['name'] . ' (GIFT IFSC, USD denominated) benchmarked to ' . $fund['benchmark'] . '. Expense ratio ' . $fund['fee_text'] . ', min investment ' . $fund['min_text'] . ', risk: ' . $fund['risk'] . '. Guided LRS onboarding by Sahare Financial Services (ARN-151469).'
    : 'Browse USD-denominated GIFT City IFSC retail funds from Sahare Financial Services.';

  add_action('template_redirect', static function () use ($fund, $url, $desc, $title, $replace_seo_head) {
    if (!is_page('gift-city-funds')) return;
    remove_action('template_redirect', 'redirect_canonical');
    remove_action('wp_head', 'rel_canonical');
    if (!$fund) {
      status_header(404);
      nocache_headers();
    }
    add_filter('pre_get_document_title', static function () use ($title) { return $title; }, 1000);
    ob_start(static function ($html) use ($fund, $url, $desc, $title, $replace_seo_head) {
      $html = $replace_seo_head((string) $html, $url, $desc, $title);
      if (!$fund) {
        $html = preg_replace('/<meta\b[^>]*\bname\s*=\s*["\']robots["\'][^>]*>/i', '<meta name="robots" content="noindex, follow" />', $html);
      }
      return $html;
    });
  }, -35);

  if ($fund) {
    add_action('wp_head', static function () use ($fund, $url) {
      $schema = [
        '@context' => 'https://schema.org',
        '@type' => 'BreadcrumbList',
        'itemListElement' => [
          ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => home_url('/')],
          ['@type' => 'ListItem', 'position' => 2, 'name' => 'GIFT City Funds', 'item' => home_url('/gift-city-funds/')],
          ['@type' => 'ListItem', 'position' => 3, 'name' => $fund['name'], 'item' => $url],
        ],
      ];
      echo '<script type="application/ld+json">' . wp_json_encode($schema, JSON_HEX_TAG) . '</script>' . "\n";
    });
  }

  add_filter('the_content', static function ($content) use ($fund, $funds, $data, $risk_cls, $wa_link) {
    if (!is_main_query() || !in_the_loop() || !is_page('gift-city-funds')) return $content;

    $hub_url = home_url('/gift-city-funds/');

    if (!$fund) {
      $list = '';
      foreach ($funds as $f) {
        $list .= '<a class="sfs-rel-card" href="' . esc_url(home_url('/gift-city-funds/' . $f['slug'] . '/')) . '"><strong>' . esc_html($f['name']) . '</strong><span>' . esc_html($f['benchmark']) . ' · Fee ' . esc_html($f['fee_text']) . '</span></a>';
      }
      return '<div class="sfs-mp-wrap"><div class="sfs-gmoffset"></div>'
        . '<div class="sfs-error-box"><h1>GIFT City Fund Not Found</h1><p>This fund URL does not match any currently listed GIFT City fund.</p><p style="margin-top:12px;"><a class="sfs-btn sfs-btn-primary" href="' . esc_url($hub_url) . '">← View All GIFT City Funds</a></p></div>'
        . '<div class="sfs-box" style="margin-top:18px;"><h2>Available GIFT City Funds</h2><div class="sfs-rel-grid">' . $list . '</div></div></div>';
    }

    $fee_pct = $fund['fee_num'] < 900 ? $fund['fee_num'] : 0;
    $wa = $wa_link('Hello Sahare Financial Services, I viewed the ' . $fund['name'] . ' page on advisor4u.in and would like help investing in USD via GIFT City.');
    $others = '';
    foreach ($funds as $f) {
      if ($f['slug'] === $fund['slug']) continue;
      $others .= '<a class="sfs-rel-card" href="' . esc_url(home_url('/gift-city-funds/' . $f['slug'] . '/')) . '">'
        . '<strong>' . esc_html($f['name']) . '</strong>'
        . '<span>' . esc_html($f['benchmark']) . ' · Fee ' . esc_html($f['fee_text']) . ' · Min ' . esc_html($f['min_text']) . '</span>'
        . '</a>';
    }

    $est_yr  = number_format(5000 * ($fee_pct / 100), 2);
    $est_tot = number_format(5000 * ($fee_pct / 100) * 5, 2);

    return '<div class="sfs-mp-wrap">'
      . '<div class="sfs-gmoffset"></div>'
      . '<nav class="sfs-crumb" aria-label="Breadcrumb"><a href="' . esc_url(home_url('/')) . '">Home</a> <span>/</span> <a href="' . esc_url($hub_url) . '">GIFT City Funds</a> <span>/</span> <span aria-current="page">' . esc_html($fund['name']) . '</span></nav>'
      . '<header class="sfs-mp-hero">'
        . '<span class="sfs-mp-pill">GIFT IFSC · USD Denominated · Data ' . esc_html($data['as_of']) . '</span>'
        . '<h1>' . esc_html($fund['name']) . '</h1>'
        . '<p>Benchmark: ' . esc_html($fund['benchmark']) . '. Review key parameters, estimate annual fee cost in USD, and connect for LRS &amp; onboarding guidance.</p>'
        . '<div class="sfs-mp-actions">'
          . '<a class="sfs-btn sfs-btn-wa" rel="noopener" target="_blank" href="' . esc_url($wa) . '">💬 Enquire on WhatsApp</a>'
          . '<a class="sfs-btn sfs-btn-light" href="' . esc_url($hub_url) . '">← Compare All GIFT Funds</a>'
        . '</div>'
      . '</header>'
      . '<section class="sfs-kpi-grid" aria-label="Fund key metrics">'
        . '<div class="sfs-kpi"><div class="sfs-kpi-k">Benchmark</div><div class="sfs-kpi-v" style="font-size:16px;">' . esc_html($fund['benchmark']) . '</div></div>'
        . '<div class="sfs-kpi"><div class="sfs-kpi-k">Expense Ratio</div><div class="sfs-kpi-v">' . esc_html($fund['fee_text']) . '</div></div>'
        . '<div class="sfs-kpi"><div class="sfs-kpi-k">Min Investment</div><div class="sfs-kpi-v">' . esc_html($fund['min_text']) . '</div></div>'
        . '<div class="sfs-kpi"><div class="sfs-kpi-k">Risk Profile</div><div class="sfs-kpi-v"><span class="sfs-badge ' . esc_attr($risk_cls($fund['risk'])) . '">' . esc_html($fund['risk']) . '</span></div></div>'
      . '</section>'
      . '<section class="sfs-two-col">'
        . '<div class="sfs-box"><h2>Key Highlights &amp; Considerations</h2><ul>'
          . '<li><strong>Currency Exposure:</strong> Invested and denominated in US Dollars (USD); INR returns reflect both market movement and USD/INR exchange rate changes.</li>'
          . '<li><strong>Horizon:</strong> Global equity funds generally suit long-term financial goals (5+ years) due to short-term volatility.</li>'
          . '<li><strong>Tax &amp; LRS:</strong> Resident Indians typically invest under RBI LRS rules; consult a qualified tax adviser for current TCS and capital gains treatment.</li>'
          . '<li><strong>Assisted Onboarding:</strong> Sahare Financial Services (ARN-151469) supports KYC, remittance paperwork, and ongoing portfolio review.</li>'
        . '</ul></div>'
        . '<div class="sfs-box"><h2>Annual Fee Estimator (Illustrative)</h2>'
          . '<p style="margin-bottom:14px;">Estimate the flat annual expense impact using this fund\'s current ratio (<strong>' . esc_html($fund['fee_text']) . '</strong>), ignoring market returns.</p>'
          . '<div class="sfs-calc-row">'
            . '<div><label for="sfs-usd-amt">Investment Amount: <strong id="sfs-usd-amt-lbl">$5,000</strong></label><input type="range" id="sfs-usd-amt" data-fee-pct="' . esc_attr((string) $fee_pct) . '" min="100" max="50000" step="100" value="5000" /></div>'
            . '<div><label for="sfs-usd-yrs">Holding Period: <strong id="sfs-usd-yrs-lbl">5 yrs</strong></label><input type="range" id="sfs-usd-yrs" min="1" max="15" step="1" value="5" /></div>'
          . '</div>'
          . '<div class="sfs-calc-out"><div>Estimated Annual Fee<strong id="sfs-fee-yr">$' . esc_html($est_yr) . ' / yr</strong></div><div>Over Selected Period<strong id="sfs-fee-tot">$' . esc_html($est_tot) . '</strong></div></div>'
        . '</div>'
      . '</section>'
      . '<section class="sfs-box"><h2>Explore Other GIFT City Funds</h2><div class="sfs-rel-grid">' . $others . '</div></section>'
      . '<div class="sfs-disclaimer"><strong>Regulatory Disclaimer:</strong> Investments in GIFT IFSC funds are subject to market and currency risks; read all scheme-related documents carefully. Past performance may or may not be sustained. All figures are for educational purposes only and do not constitute investment advice. Distributed by Pankaj Digambar Sahare (Sahare Financial Services | AMFI ARN-151469 | EUIN: E266872 | New India Assurance Code: AG00121521).</div>'
      . '</div>';
  }, 110);
})();
