<?php
/**
 * DROPOFF.ID DYNAMIC XML SITEMAP
 * Otomatis mendaftarkan Beranda, seluruh Landing Page Rute, dan seluruh Artikel Blog untuk Googlebot.
 */
header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=3600');

date_default_timezone_set('Asia/Jakarta');

$baseUrl = 'https://dropoff.id';
$dataDir = __DIR__ . '/data';
$pagesDir = $dataDir . '/generated_pages';
$postsDir = $dataDir . '/generated_posts';

function sitemapListJson(string $dir): array {
    $realDir = realpath($dir) ?: $dir;
    if (!is_dir($realDir)) return [];
    $entries = @scandir($realDir);
    if (!is_array($entries)) return [];
    $files = [];
    foreach ($entries as $e) {
        if ($e === '.' || $e === '..') continue;
        if (strtolower(substr($e, -5)) === '.json') {
            $full = $realDir . DIRECTORY_SEPARATOR . $e;
            if (is_file($full)) $files[] = $full;
        }
    }
    return $files;
}

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

// 1. Beranda & Halaman Arsip Blog
echo "  <url>\n";
echo "    <loc>{$baseUrl}/</loc>\n";
echo "    <lastmod>" . date('Y-m-d') . "</lastmod>\n";
echo "    <changefreq>daily</changefreq>\n";
echo "    <priority>1.0</priority>\n";
echo "  </url>\n";
echo "  <url>\n";
echo "    <loc>{$baseUrl}/blog</loc>\n";
echo "    <lastmod>" . date('Y-m-d') . "</lastmod>\n";
echo "    <changefreq>daily</changefreq>\n";
echo "    <priority>0.9</priority>\n";
echo "  </url>\n";
echo "  <url>\n";
echo "    <loc>{$baseUrl}/pesan</loc>\n";
echo "    <lastmod>" . date('Y-m-d') . "</lastmod>\n";
echo "    <changefreq>weekly</changefreq>\n";
echo "    <priority>0.95</priority>\n";
echo "  </url>\n";

// 2. Landing Pages Rute
foreach (sitemapListJson($pagesDir) as $pf) {
    $d = json_decode(@file_get_contents($pf), true);
    $slug = $d['slug'] ?? basename($pf, '.json');
    $lastmod = isset($d['generated_at']) ? date('Y-m-d', strtotime($d['generated_at'])) : date('Y-m-d', filemtime($pf));
    echo "  <url>\n";
    echo "    <loc>" . htmlspecialchars("{$baseUrl}/{$slug}", ENT_XML1) . "</loc>\n";
    echo "    <lastmod>{$lastmod}</lastmod>\n";
    echo "    <changefreq>weekly</changefreq>\n";
    echo "    <priority>0.9</priority>\n";
    echo "  </url>\n";
}

// 3. Artikel Blog SEO
$posts = [];
foreach (sitemapListJson($postsDir) as $bf) {
    $d = json_decode(@file_get_contents($bf), true);
    if (!$d || empty($d['slug'])) continue;
    $pub = $d['published_at'] ?? date('Y-m-d H:i:s', filemtime($bf));
    $posts[] = [
        'slug' => $d['slug'],
        'lastmod' => date('Y-m-d', strtotime($pub)),
        'ts' => strtotime($pub)
    ];
}
usort($posts, fn($a, $b) => $b['ts'] - $a['ts']);

foreach ($posts as $p) {
    echo "  <url>\n";
    echo "    <loc>" . htmlspecialchars("{$baseUrl}/blog/{$p['slug']}", ENT_XML1) . "</loc>\n";
    echo "    <lastmod>{$p['lastmod']}</lastmod>\n";
    echo "    <changefreq>monthly</changefreq>\n";
    echo "    <priority>0.8</priority>\n";
    echo "  </url>\n";
}

echo "</urlset>\n";
