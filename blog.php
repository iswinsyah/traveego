<?php
/**
 * DROPOFF.ID - HALAMAN KHUSUS ARSIP SEMUA ARTIKEL & PANDUAN (/blog & /artikel)
 * Menampilkan seluruh artikel SEO yang pernah diterbitkan secara server-side (ramah Googlebot)
 * dilengkapi pencarian instan & filter kategori.
 */
date_default_timezone_set('Asia/Jakarta');

$baseDir = __DIR__;
$dataDir = $baseDir . '/data';
$postsDir = $dataDir . '/generated_posts';
$siteContentFile = $dataDir . '/site_content.json';

// Load Nomor CS AI WhatsApp Resmi
$siteContent = file_exists($siteContentFile) ? (json_decode(@file_get_contents($siteContentFile), true) ?: []) : [];
$csAiPhone = $siteContent['head']['hotline_wa'] ?? ($siteContent['hero']['wa_number'] ?? '6281234567891');
$csAiPhone = preg_replace('/[^0-9]/', '', $csAiPhone) ?: '6281234567891';

// Helper aman membaca semua file JSON artikel tanpa bergantung pada glob()
function blogListJsonFiles(string $dir): array {
    $realDir = realpath($dir) ?: $dir;
    if (!is_dir($realDir)) return [];
    $entries = @scandir($realDir);
    if (!is_array($entries)) return [];
    $files = [];
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        if (strtolower(substr($entry, -5)) === '.json') {
            $full = $realDir . DIRECTORY_SEPARATOR . $entry;
            if (is_file($full)) $files[] = $full;
        }
    }
    return $files;
}

// Format tanggal Indonesia ringkas (misal: 10 Des 2026)
function formatIndoDate(string $dateStr): string {
    $ts = strtotime($dateStr);
    if (!$ts) return $dateStr;
    $bulan = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun',
        7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'
    ];
    $d = date('d', $ts);
    $m = $bulan[(int)date('n', $ts)] ?? date('M', $ts);
    $y = date('Y', $ts);
    return "{$d} {$m} {$y}";
}

// Kumpulkan seluruh artikel yang telah terbit
$articles = [];
$categoriesCount = [];

foreach (blogListJsonFiles($postsDir) as $file) {
    $raw = @file_get_contents($file);
    if (!$raw) continue;
    $data = json_decode($raw, true);
    if (!$data || empty($data['slug']) || empty($data['title'])) continue;

    $cat = trim($data['category'] ?? 'Info Tarif & Perjalanan');
    if ($cat === '') $cat = 'Info Tarif & Perjalanan';
    $categoriesCount[$cat] = ($categoriesCount[$cat] ?? 0) + 1;

    $pubAt = $data['published_at'] ?? date('Y-m-d H:i:s', filemtime($file));
    $articles[] = [
        'slug' => $data['slug'],
        'title' => $data['title'],
        'category' => $cat,
        'published_at' => $pubAt,
        'date_label' => formatIndoDate($pubAt),
        'ts' => strtotime($pubAt) ?: filemtime($file),
        'meta_description' => $data['meta_description'] ?? '',
        'featured_image' => $data['featured_image'] ?? 'https://images.unsplash.com/photo-1506015391300-4802dc74de2e?auto=format&fit=crop&w=800&q=80',
        'url' => '/blog/' . $data['slug']
    ];
}

// Urutkan dari yang paling baru diterbitkan
usort($articles, function ($a, $b) {
    return $b['ts'] - $a['ts'];
});

// Urutkan kategori dari jumlah artikel terbanyak
arsort($categoriesCount);

$totalArticles = count($articles);
$latestDateLabel = $totalArticles > 0 ? $articles[0]['date_label'] : date('d M Y');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Artikel &amp; Panduan Sewa Mobil Drop-Off Antar Kota | Dropoff.id</title>
    <meta name="description" content="Kumpulan lengkap <?= $totalArticles ?> artikel panduan tarif tol, rute drop-off Jakarta, Bandung, Bandara Soekarno-Hatta (Soetta), Halim, Puncak, dan Jabodetabek All-In tanpa DP di Dropoff.id.">
    <link rel="canonical" href="https://dropoff.id/blog">
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" type="image/png" sizes="32x32" href="/assets/favicon-32x32.png">
    <link rel="icon" type="image/png" sizes="16x16" href="/assets/favicon-16x16.png">
    <link rel="apple-touch-icon" sizes="180x180" href="/assets/apple-touch-icon.png">
    <meta property="og:title" content="Artikel &amp; Panduan Perjalanan Drop-Off Privat | Dropoff.id">
    <meta property="og:description" content="Jelajahi <?= $totalArticles ?> panduan rute, rincian tarif tol, dan tips sewa mobil drop-off antar kota All-In 0% DP.">
    <meta property="og:type" content="website">
    <meta property="og:url" content="https://dropoff.id/blog">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">

    <!-- Schema.org Blog CollectionPage -->
    <script type="application/ld+json">
    {
      "@context": "https://schema.org",
      "@type": "Blog",
      "name": "Blog & Panduan Perjalanan Dropoff.id",
      "description": "Kumpulan artikel panduan tarif tol, rute drop-off antar kota, bandara 24 jam, dan tips sewa mobil privat All-In.",
      "url": "https://dropoff.id/blog",
      "publisher": {
        "@type": "Organization",
        "name": "Dropoff.id",
        "url": "https://dropoff.id"
      }
    }
    </script>

    <style>
        :root {
            --brand-blue: #0B4FD8;
            --brand-blue-dark: #0739A1;
            --brand-navy: #0F172A;
            --text-body: #334155;
            --text-muted: #64748B;
            --bg-page: #F8FAFC;
            --border-subtle: #E2E8F0;
            --wa-green: #16A34A;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Plus Jakarta Sans', sans-serif; }
        body { background: var(--bg-page); color: var(--text-body); line-height: 1.6; }

        /* TOPBAR NAVIGATION */
        .topbar {
            background: #FFFFFF;
            border-bottom: 1px solid var(--border-subtle);
            padding: 14px 28px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            position: sticky;
            top: 0;
            z-index: 100;
            box-shadow: 0 2px 12px rgba(15, 23, 42, 0.04);
        }
        .topbar-brand {
            display: flex;
            align-items: center;
            gap: 10px;
            text-decoration: none;
            color: var(--brand-navy);
            font-weight: 900;
            font-size: 18px;
            letter-spacing: -0.3px;
            white-space: nowrap;
        }
        .nav-menu {
            list-style: none;
            display: flex;
            align-items: center;
            gap: 24px;
        }
        .nav-link {
            text-decoration: none;
            color: var(--text-body);
            font-size: 14px;
            font-weight: 700;
            transition: color 0.2s;
            position: relative;
            padding: 4px 0;
        }
        .nav-link:hover, .nav-link.active {
            color: var(--brand-blue);
        }
        .nav-link.active::after {
            content: '';
            position: absolute;
            bottom: -4px;
            left: 0;
            right: 0;
            height: 2.5px;
            background: var(--brand-blue);
            border-radius: 2px;
        }
        .btn-topbar-wa {
            background: var(--wa-green);
            color: #FFFFFF;
            text-decoration: none;
            padding: 9px 18px;
            border-radius: 999px;
            font-size: 13px;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            gap: 7px;
            white-space: nowrap;
            transition: background 0.2s, transform 0.2s;
        }
        .btn-topbar-wa:hover { background: #15803D; transform: translateY(-1px); }

        /* HERO SECTION */
        .blog-hero {
            background: linear-gradient(135deg, #0F172A 0%, #0B4FD8 100%);
            color: #FFFFFF;
            padding: 56px 24px 64px;
            text-align: center;
        }
        .blog-hero-inner {
            max-width: 820px;
            margin: 0 auto;
        }
        .hero-badge {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: rgba(255, 255, 255, 0.14);
            border: 1px solid rgba(255, 255, 255, 0.24);
            padding: 6px 16px;
            border-radius: 999px;
            font-size: 12.5px;
            font-weight: 700;
            margin-bottom: 18px;
            letter-spacing: 0.2px;
        }
        .blog-hero h1 {
            font-size: clamp(26px, 4vw, 40px);
            font-weight: 900;
            line-height: 1.2;
            margin-bottom: 14px;
            letter-spacing: -0.5px;
        }
        .blog-hero p {
            font-size: 15.5px;
            color: rgba(255, 255, 255, 0.88);
            max-width: 660px;
            margin: 0 auto 28px;
        }

        /* SEARCH BAR */
        .search-wrap {
            max-width: 560px;
            margin: 0 auto;
            position: relative;
        }
        .search-input {
            width: 100%;
            padding: 14px 20px 14px 48px;
            border-radius: 14px;
            border: 2px solid transparent;
            font-size: 14.5px;
            font-weight: 500;
            color: var(--brand-navy);
            background: #FFFFFF;
            box-shadow: 0 12px 30px rgba(15, 23, 42, 0.22);
            outline: none;
            transition: border-color 0.2s;
        }
        .search-input:focus { border-color: #93C5FD; }
        .search-icon {
            position: absolute;
            left: 16px;
            top: 50%;
            transform: translateY(-50%);
            font-size: 18px;
            color: var(--text-muted);
            pointer-events: none;
        }

        /* MAIN CONTENT */
        .main-wrap {
            max-width: 1200px;
            margin: 0 auto;
            padding: 36px 24px 72px;
        }

        /* CATEGORY FILTER BAR */
        .filter-bar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            margin-bottom: 28px;
        }
        .cat-pills {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }
        .cat-pill {
            background: #FFFFFF;
            border: 1px solid var(--border-subtle);
            color: var(--text-body);
            padding: 8px 15px;
            border-radius: 999px;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.2s;
        }
        .cat-pill:hover {
            border-color: var(--brand-blue);
            color: var(--brand-blue);
        }
        .cat-pill.active {
            background: var(--brand-blue);
            border-color: var(--brand-blue);
            color: #FFFFFF;
        }
        .result-count {
            font-size: 13.5px;
            font-weight: 700;
            color: var(--text-muted);
        }

        /* ARTICLES GRID */
        .articles-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 24px;
        }
        .article-card {
            background: #FFFFFF;
            border: 1px solid var(--border-subtle);
            border-radius: 18px;
            overflow: hidden;
            text-decoration: none;
            color: inherit;
            display: flex;
            flex-direction: column;
            transition: transform 0.22s ease, box-shadow 0.22s ease, border-color 0.22s ease;
        }
        .article-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 16px 36px rgba(15, 23, 42, 0.08);
            border-color: #BFDBFE;
        }
        .article-thumb {
            position: relative;
            height: 196px;
            background: #E2E8F0;
            overflow: hidden;
        }
        .article-thumb img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
            transition: transform 0.35s ease;
        }
        .article-card:hover .article-thumb img {
            transform: scale(1.04);
        }
        .article-cat-badge {
            position: absolute;
            top: 12px;
            left: 12px;
            background: rgba(15, 23, 42, 0.78);
            backdrop-filter: blur(6px);
            color: #FFFFFF;
            padding: 5px 11px;
            border-radius: 999px;
            font-size: 11.5px;
            font-weight: 700;
        }
        .article-body {
            padding: 18px 20px 14px;
            flex: 1;
            display: flex;
            flex-direction: column;
        }
        .article-title {
            font-size: 16.5px;
            font-weight: 800;
            color: var(--brand-navy);
            line-height: 1.4;
            margin-bottom: 10px;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }
        .article-desc {
            font-size: 13.5px;
            color: var(--text-muted);
            line-height: 1.55;
            display: -webkit-box;
            -webkit-line-clamp: 3;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }
        .article-footer {
            padding: 14px 20px 16px;
            border-top: 1px solid #F1F5F9;
            display: flex;
            align-items: center;
            justify-content: space-between;
            font-size: 12.5px;
            font-weight: 700;
            color: var(--text-muted);
        }
        .read-more {
            color: var(--brand-blue);
            font-weight: 800;
        }

        .empty-state {
            display: none;
            text-align: center;
            padding: 56px 24px;
            background: #FFFFFF;
            border-radius: 18px;
            border: 1px dashed #CBD5E1;
            color: var(--text-muted);
        }

        /* FOOTER */
        .site-footer {
            background: var(--brand-navy);
            color: #94A3B8;
            padding: 36px 24px;
            text-align: center;
            font-size: 13.5px;
        }
        .site-footer a {
            color: #93C5FD;
            text-decoration: none;
            margin: 0 10px;
            font-weight: 600;
        }
        .site-footer a:hover { text-decoration: underline; }

        /* RESPONSIVE */
        @media (max-width: 1024px) {
            .articles-grid { grid-template-columns: repeat(2, 1fr); }
            .nav-menu { display: none; }
        }
        @media (max-width: 640px) {
            .topbar { padding: 12px 16px; }
            .topbar-brand { font-size: 16px; }
            .btn-topbar-wa { padding: 8px 13px; font-size: 12px; }
            .blog-hero { padding: 40px 16px 48px; }
            .main-wrap { padding: 24px 16px 56px; }
            .articles-grid { grid-template-columns: 1fr; gap: 18px; }
        }
    </style>
</head>
<body>

<header class="topbar">
    <a href="/" class="topbar-brand">
        <img src="/assets/logo.png" alt="Dropoff.id" style="width:32px;height:32px;border-radius:8px;object-fit:cover;">
        <span>DROPOFF.ID</span>
    </a>

    <ul class="nav-menu">
        <li><a href="/#hero" class="nav-link">Home</a></li>
        <li><a href="/#carakerja" class="nav-link">Cara Kerja</a></li>
        <li><a href="/#katalog" class="nav-link">Pilihan Armada</a></li>
        <li><a href="/#keunggulan" class="nav-link">Keunggulan</a></li>
        <li><a href="/blog" class="nav-link active">Artikel &amp; Panduan</a></li>
        <li><a href="/#faq" class="nav-link">FAQ</a></li>
    </ul>

    <a href="https://wa.me/<?= htmlspecialchars($csAiPhone) ?>?text=<?= urlencode('Halo Admin Dropoff.id, saya sedang melihat halaman artikel & panduan. Mau tanya tarif drop-off.') ?>" class="btn-topbar-wa" target="_blank" rel="noopener">
        <span>💬</span>
        <span>Hubungi CS</span>
    </a>
</header>

<section class="blog-hero">
    <div class="blog-hero-inner">
        <div class="hero-badge">
            <span>📚</span>
            <span><?= $totalArticles ?> Artikel Diterbitkan &bull; Update Terakhir <?= htmlspecialchars($latestDateLabel) ?></span>
        </div>
        <h1>Semua Artikel &amp; Panduan Drop-Off</h1>
        <p>Kumpulan lengkap informasi tarif tol, tips sewa mobil drop-off bandara 24 jam, pilihan armada, dan panduan perjalanan antar kota All-In tanpa DP.</p>

        <div class="search-wrap">
            <span class="search-icon">🔍</span>
            <input type="text" id="articleSearchInput" class="search-input" placeholder="Cari rute atau topik... (misal: Jakarta, Bandung, Bandara Soetta, Puncak, Lembang)" autocomplete="off">
        </div>
    </div>
</section>

<main class="main-wrap">
    <div class="filter-bar">
        <div class="cat-pills" id="categoryPills">
            <button type="button" class="cat-pill active" data-cat="ALL">Semua (<?= $totalArticles ?>)</button>
            <?php foreach ($categoriesCount as $catName => $cnt): ?>
            <button type="button" class="cat-pill" data-cat="<?= htmlspecialchars(strtolower($catName)) ?>">
                <?= htmlspecialchars($catName) ?> (<?= $cnt ?>)
            </button>
            <?php endforeach; ?>
        </div>
        <div class="result-count" id="resultCountLabel">Menampilkan <?= $totalArticles ?> artikel</div>
    </div>

    <div class="articles-grid" id="articlesGrid">
        <?php foreach ($articles as $art): ?>
        <a href="<?= htmlspecialchars($art['url']) ?>"
           class="article-card"
           data-cat="<?= htmlspecialchars(strtolower($art['category'])) ?>"
           data-search="<?= htmlspecialchars(strtolower($art['title'] . ' ' . $art['meta_description'] . ' ' . $art['category'])) ?>">
            <div class="article-thumb">
                <img src="<?= htmlspecialchars($art['featured_image']) ?>" alt="<?= htmlspecialchars($art['title']) ?>" loading="lazy">
                <span class="article-cat-badge"><?= htmlspecialchars($art['category']) ?></span>
            </div>
            <div class="article-body">
                <h2 class="article-title"><?= htmlspecialchars($art['title']) ?></h2>
                <p class="article-desc"><?= htmlspecialchars($art['meta_description']) ?></p>
            </div>
            <div class="article-footer">
                <span>📅 <?= htmlspecialchars($art['date_label']) ?></span>
                <span class="read-more">Baca Panduan &rarr;</span>
            </div>
        </a>
        <?php endforeach; ?>
    </div>

    <div class="empty-state" id="emptyState">
        <div style="font-size: 36px; margin-bottom: 10px;">🔎</div>
        <h3 style="color: #0F172A; margin-bottom: 6px;">Artikel tidak ditemukan</h3>
        <p>Coba gunakan kata kunci rute lain seperti <strong>Jakarta</strong>, <strong>Bandung</strong>, <strong>Bandara Soetta</strong>, atau <strong>Puncak</strong>.</p>
    </div>
</main>

<footer class="site-footer">
    <div style="margin-bottom: 14px;">
        <a href="/">Beranda</a>
        <a href="/blog">Semua Artikel</a>
        <a href="/trip.html">Lacak Pesanan</a>
        <a href="/driver.html">Mitra Sopir</a>
    </div>
    <div>&copy; <?= date('Y') ?> Dropoff.id Mobilitas Indonesia. Layanan Sewa Mobil Drop-Off Privat All-In Tanpa DP.</div>
</footer>

<script>
(function() {
    const searchInput = document.getElementById('articleSearchInput');
    const pills = document.querySelectorAll('#categoryPills .cat-pill');
    const cards = document.querySelectorAll('#articlesGrid .article-card');
    const countLabel = document.getElementById('resultCountLabel');
    const emptyState = document.getElementById('emptyState');

    let activeCat = 'ALL';

    function applyFilter() {
        const q = (searchInput.value || '').trim().toLowerCase();
        let visible = 0;

        cards.forEach(card => {
            const cCat = card.getAttribute('data-cat') || '';
            const cText = card.getAttribute('data-search') || '';
            const matchCat = (activeCat === 'ALL' || cCat === activeCat);
            const matchQuery = (!q || cText.includes(q));

            if (matchCat && matchQuery) {
                card.style.display = 'flex';
                visible++;
            } else {
                card.style.display = 'none';
            }
        });

        countLabel.textContent = 'Menampilkan ' + visible + ' artikel';
        emptyState.style.display = visible === 0 ? 'block' : 'none';
    }

    pills.forEach(btn => {
        btn.addEventListener('click', () => {
            pills.forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            activeCat = btn.getAttribute('data-cat') || 'ALL';
            applyFilter();
        });
    });

    searchInput.addEventListener('input', applyFilter);
})();
</script>

<!-- Visitor Analytics Tracker -->
<script src="/api/tracker.php?mode=js" defer></script>
</body>
</html>
