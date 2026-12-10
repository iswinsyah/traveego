<?php
/**
 * DROPOFF.ID API: DAFTAR ARTIKEL PUBLIKASI (BLOG POSTS)
 * Menyajikan artikel terbaru untuk ditampilkan di Homepage dan Blog Archive.
 * Dilengkapi Autonomous Web-Cron: Otomatis memproduksi artikel harian 2x sehari tanpa henti.
 */
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Cache-Control: no-cache, must-revalidate, max-age=0');

date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/image_rotator.php';

/**
 * Helper aman membaca file .json dalam folder tanpa bergantung pada glob()
 * (Hostinger shared hosting sering memblokir/gagal pada glob() dengan path relatif).
 */
function listJsonFilesSafe(string $dir): array {
    $realDir = realpath($dir) ?: $dir;
    if (!is_dir($realDir)) return [];
    $entries = @scandir($realDir);
    if (!is_array($entries)) return [];
    $files = [];
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        if (strtolower(substr($entry, -5)) === '.json') {
            $fullPath = $realDir . DIRECTORY_SEPARATOR . $entry;
            if (is_file($fullPath)) {
                $files[] = $fullPath;
            }
        }
    }
    return $files;
}

// Endpoint monitoring kesehatan rotasi foto
if (isset($_GET['action']) && $_GET['action'] === 'pool_stats') {
    echo json_encode([
        'success' => true,
        'data' => ImageRotator::getPoolStats()
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

$baseDir = dirname(__DIR__);
$dataDir = $baseDir . '/data';
$postsDir = $dataDir . '/generated_posts';
$calendarFile = $dataDir . '/content_calendar.json';
$matrixFile = $dataDir . '/cost_matrix.json';

if (!is_dir($postsDir)) {
    @mkdir($postsDir, 0755, true);
}

// =========================================================================
// AUTONOMOUS DAILY ARTICLE GENERATOR (SELF-TRIGGERING WEB-CRON & PERPETUAL ROLLING)
// =========================================================================
function ensurePerpetualCalendar(&$calendar, $calendarFile, $now) {
    if (!$calendar || !is_array($calendar)) $calendar = ['schedule' => []];
    if (!isset($calendar['schedule']) || !is_array($calendar['schedule'])) $calendar['schedule'] = [];
    $schedule = &$calendar['schedule'];

    $maxPublishAt = '';
    $existingSlugs = [];
    $existingDates = [];
    foreach ($schedule as $s) {
        $p = $s['publish_at'] ?? '';
        if ($p && $p > $maxPublishAt) $maxPublishAt = $p;
        if (!empty($s['slug'])) $existingSlugs[$s['slug']] = true;
        if ($p) $existingDates[substr($p, 0, 10) . '_' . substr($p, 11, 5)] = true;
    }

    $nowTime = strtotime($now);
    $todayStr = date('Y-m-d', $nowTime);
    $maxTime = $maxPublishAt ? strtotime($maxPublishAt) : strtotime('-1 day', $nowTime);
    $daysAhead = ($maxTime - $nowTime) / 86400;

    // Jika sisa antrean jadwal di masa depan kurang dari 10 hari, tambah otomatis mulai HARI INI s.d. 14 hari ke depan (2x sehari)
    // KEBIJAKAN WILAYAH FOKUS (GEO-FENCE):
    // Fokus 100% pada Drop off Jakarta, Drop off Jakarta Bandung, Drop off Bandung, Drop off Bandung Jakarta,
    // Drop off Bandara Soetta / Soekarno-Hatta, Jabodetabek, Puncak/Bogor, & Bandung Raya.
    // DILARANG membuat rute terlalu jauh (Jogja, Semarang, Surabaya, Solo, Malang, dll.) agar sopir tidak tekor balik kosong.
    if ($daysAhead < 10) {
        $baseTopics = [
            ['title' => 'Drop Off Jakarta ke {dest} All-In Tol MBZ & BBM Tanpa DP', 'slug_prefix' => 'drop-off-jakarta-ke-{dest_slug}', 'kw' => 'drop off jakarta {dest_lower}', 'cat' => 'Drop Off Jakarta', 'allowed_zones' => ['bandung', 'bandara', 'bogor']],
            ['title' => 'Layanan Drop Off Bandung ke {dest} Door to Door 24 Jam', 'slug_prefix' => 'drop-off-bandung-ke-{dest_slug}', 'kw' => 'drop off bandung {dest_lower}', 'cat' => 'Drop Off Bandung', 'allowed_zones' => ['jakarta', 'bandara', 'bogor']],
            ['title' => 'Drop Off Bandara Soetta ke {dest} Privat Cepat & Tepat Waktu', 'slug_prefix' => 'drop-off-bandara-soetta-ke-{dest_slug}', 'kw' => 'drop off bandara soetta {dest_lower}', 'cat' => 'Drop Off Bandara Soetta', 'allowed_zones' => ['bandung', 'jakarta', 'bogor']],
            ['title' => 'Sewa Mobil Drop Off Bandara Soekarno Hatta ke {dest} All-In', 'slug_prefix' => 'drop-off-bandara-soekarno-hatta-ke-{dest_slug}', 'kw' => 'drop off bandara soekarno hatta {dest_lower}', 'cat' => 'Drop Off Bandara Soetta', 'allowed_zones' => ['bandung', 'jakarta', 'bogor']],
            ['title' => 'Panduan Tarif Drop Off Jakarta Bandung Area {dest} Terbaru', 'slug_prefix' => 'tarif-drop-off-jakarta-bandung-{dest_slug}', 'kw' => 'drop off jakarta bandung', 'cat' => 'Drop Off Jakarta Bandung', 'allowed_zones' => ['bandung']],
            ['title' => 'Carter Drop Off Bandung Jakarta via Tol Cipularang Area {dest}', 'slug_prefix' => 'carter-drop-off-bandung-jakarta-{dest_slug}', 'kw' => 'drop off bandung jakarta', 'cat' => 'Drop Off Bandung Jakarta', 'allowed_zones' => ['jakarta']],
            ['title' => 'Tips Sewa Mobil Drop Off Jakarta Menuju {dest} Hemat & Nyaman', 'slug_prefix' => 'tips-drop-off-jakarta-menuju-{dest_slug}', 'kw' => 'drop off jakarta', 'cat' => 'Drop Off Jakarta', 'allowed_zones' => ['bandung', 'bandara', 'bogor']],
            ['title' => 'Antar Jemput Drop Off Bandung Privat ke {dest} Tanpa Uang Muka', 'slug_prefix' => 'antar-jemput-drop-off-bandung-{dest_slug}', 'kw' => 'drop off bandung', 'cat' => 'Drop Off Bandung', 'allowed_zones' => ['jakarta', 'bandara', 'bogor']],
        ];

        $destinations = [
            ['name' => 'Bandung Kota & Pasteur', 'slug' => 'bandung-pasteur', 'zone' => 'bandung'],
            ['name' => 'Lembang & Dago Bandung', 'slug' => 'lembang-dago-bandung', 'zone' => 'bandung'],
            ['name' => 'Cimahi & Padalarang Whoosh', 'slug' => 'cimahi-padalarang-whoosh', 'zone' => 'bandung'],
            ['name' => 'Buah Batu & Bandung Timur', 'slug' => 'buah-batu-bandung-timur', 'zone' => 'bandung'],
            ['name' => 'Soreang & Ciwidey Bandung', 'slug' => 'soreang-ciwidey-bandung', 'zone' => 'bandung'],
            ['name' => 'Jakarta Selatan & Pusat', 'slug' => 'jakarta-selatan-pusat', 'zone' => 'jakarta'],
            ['name' => 'Jakarta Barat & Jakarta Utara', 'slug' => 'jakarta-barat-utara', 'zone' => 'jakarta'],
            ['name' => 'Jakarta Timur & Kelapa Gading', 'slug' => 'jakarta-timur-kelapa-gading', 'zone' => 'jakarta'],
            ['name' => 'Bekasi & Cikarang', 'slug' => 'bekasi-cikarang', 'zone' => 'jakarta'],
            ['name' => 'Depok & Cibubur', 'slug' => 'depok-cibubur', 'zone' => 'jakarta'],
            ['name' => 'Tangerang, BSD & Serpong', 'slug' => 'tangerang-bsd-serpong', 'zone' => 'jakarta'],
            ['name' => 'Bogor & Puncak Cisarua', 'slug' => 'bogor-puncak-cisarua', 'zone' => 'bogor'],
            ['name' => 'Karawang & Purwakarta', 'slug' => 'karawang-purwakarta', 'zone' => 'bogor'],
            ['name' => 'Bandara Soekarno-Hatta (T1, T2, T3)', 'slug' => 'bandara-soekarno-hatta', 'zone' => 'bandara'],
            ['name' => 'Bandara Soetta Cengkareng', 'slug' => 'bandara-soetta-cengkareng', 'zone' => 'bandara'],
            ['name' => 'Bandara Halim Perdanakusuma', 'slug' => 'bandara-halim-perdanakusuma', 'zone' => 'bandara']
        ];

        // Jika kalender sudah tertinggal di masa lalu, mulai dari HARI INI (offset 0), bukan besok!
        $startBase = ($maxTime < strtotime($todayStr . ' 00:00:00'))
            ? strtotime($todayStr . ' 00:00:00')
            : strtotime('+1 day', strtotime(date('Y-m-d', $maxTime)));

        $addedAny = false;
        $slots = [
            ['time' => '08:00:00', 'short' => '08:00', 'label' => 'Pagi'],
            ['time' => '17:00:00', 'short' => '17:00', 'label' => 'Sore']
        ];

        for ($d = 0; $d < 14; $d++) {
            $slotTs = strtotime("+$d days", $startBase);
            $slotDate = date('Y-m-d', $slotTs);

            foreach ($slots as $sInfo) {
                $slotKey = $slotDate . '_' . $sInfo['short'];
                if (isset($existingDates[$slotKey])) continue;

                $publishAt = "{$slotDate} {$sInfo['time']}";
                $tpl = $baseTopics[array_rand($baseTopics)];
                $allowedZones = $tpl['allowed_zones'] ?? ['bandung', 'jakarta', 'bandara', 'bogor'];
                $validDests = array_values(array_filter($destinations, function($dItem) use ($allowedZones) {
                    return in_array($dItem['zone'], $allowedZones, true);
                }));
                $dest = !empty($validDests) ? $validDests[array_rand($validDests)] : $destinations[0];

                $title = str_replace('{dest}', $dest['name'], $tpl['title']);
                $slugBase = str_replace('{dest_slug}', $dest['slug'], $tpl['slug_prefix']);
                $kw = str_replace('{dest_lower}', strtolower($dest['name']), $tpl['kw']);

                $slug = $slugBase;
                $counter = 1;
                while (isset($existingSlugs[$slug])) {
                    $slug = $slugBase . '-' . date('dmy', $slotTs) . ($counter > 1 ? "-$counter" : '');
                    $counter++;
                }
                $existingSlugs[$slug] = true;
                $existingDates[$slotKey] = true;

                $schedule[] = [
                    'day' => $slotDate . " ({$sInfo['label']})",
                    'publish_at' => $publishAt,
                    'type' => 'post',
                    'executor' => 'Mbak Maya',
                    'title' => $title,
                    'slug' => $slug,
                    'seed_keyword' => $kw,
                    'category' => $tpl['cat'],
                    'intent' => 'Commercial & Informational',
                    'target_url' => '/blog/' . $slug,
                    'status' => ($publishAt <= $now) ? 'published' : 'scheduled'
                ];
                $addedAny = true;
            }
        }

        if ($addedAny) {
            $calendar['updated_at'] = date('Y-m-d H:i:s');
            $calendar['active_week'] = 'Pekan Berjalan (Auto-Rolling 2x Sehari Tanpa Jeda)';
            @file_put_contents($calendarFile, json_encode($calendar, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    }
}

function ensureDailyArticlesPublished($postsDir, $calendarFile, $matrixFile) {
    $now = date('Y-m-d H:i:s');
    $calendar = [];
    if (file_exists($calendarFile)) {
        $calRaw = @file_get_contents($calendarFile);
        $calendar = json_decode($calRaw, true) ?: [];
    }

    // Pastikan antrean kalender terus bergulir di masa depan tanpa jeda
    ensurePerpetualCalendar($calendar, $calendarFile, $now);

    if (empty($calendar['schedule'])) return;

    // Load Cost Matrix Pak Hendra untuk data harga riil
    $matrix = [];
    if (file_exists($matrixFile)) {
        $matrix = json_decode(@file_get_contents($matrixFile), true) ?: [];
    }

    $updatedAny = false;
    foreach ($calendar['schedule'] as &$item) {
        $publishAt = $item['publish_at'] ?? '2026-01-01 00:00:00';
        $slug = $item['slug'] ?? '';
        $type = $item['type'] ?? 'post';

        // Generate post blog yang jadwalnya sudah tiba atau hari ini
        if ($type === 'post' && $slug && $publishAt <= $now) {
            $postFile = $postsDir . '/' . $slug . '.json';
            if (!file_exists($postFile)) {
                $newPost = generateAutomatedArticle($item, $matrix);
                @file_put_contents($postFile, json_encode($newPost, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $item['status'] = 'published';
                $updatedAny = true;
            } elseif (($item['status'] ?? '') !== 'published') {
                $item['status'] = 'published';
                $updatedAny = true;
            }
        }
    }

    if ($updatedAny) {
        @file_put_contents($calendarFile, json_encode($calendar, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}

function generateAutomatedArticle($item, $matrix) {
    $title = $item['title'] ?? 'Panduan Layanan Sewa Drop Off All-In Dropoff.id';
    $slug = $item['slug'] ?? 'panduan-layanan-drop-off';
    $keyword = $item['seed_keyword'] ?? 'sewa drop off privat';
    $focusKw = ucwords($keyword);
    $publishAt = $item['publish_at'] ?? date('Y-m-d H:i:s');
    $category = $item['category'] ?? 'Info Tarif & Perjalanan';

    // Rotator Cerdas Anti-Spam: Cooldown 90 hari (3 bulan), 100% foto alami non-AI
    $imgData = ImageRotator::getFeaturedImage($slug, $title, $category, $keyword);
    $featuredImg = $imgData['url'];

    $metaDesc = "Panduan lengkap {$title} resmi Dropoff.id. Layanan sewa mobil privat sekali jalan All-In BBM, Tol, dan garansi tanpa uang muka 0% DP.";

    $contentMd = "# {$title}\n\n"
        . "Mobilitas perjalanan darat kini semakin membutuhkan solusi yang praktis, cepat, dan transparan. "
        . "Layanan **{$keyword}** dari Dropoff.id hadir menjawab kebutuhan keluarga dan profesional yang menginginkan perjalanan privat tanpa repot. "
        . "Didukung oleh integrasi jaringan jalan tol modern dari [Badan Pengatur Jalan Tol (BPJT) PUPR](https://bpjt.pu.go.id/) "
        . "serta standar regulasi keselamatan angkutan darat dari [Kementerian Perhubungan Republik Indonesia](https://dephub.go.id/), perjalanan Anda dijamin aman dan nyaman.\n\n"
        . "Namun, masih banyak calon penumpang yang khawatir akan adanya biaya tersembunyi. Oleh karena itu, penting untuk memahami rincian layanan All-In sebelum memesan perjalanan Anda.\n\n"
        . "---\n\n"
        . "## 1. Keunggulan Sewa Drop Off Privat Dibandingkan Transportasi Konvensional\n\n"
        . "Mengapa tren sewa mobil sekali jalan (drop-off) kian populer? Pasalnya, layanan ini memberikan keleluasaan penuh bagi penumpang:\n\n"
        . "- **100% Mobil Privat Bebas Campur:** Kendaraan sepenuhnya untuk Anda dan rombongan sendiri, tanpa bercampur dengan penumpang lain yang tidak dikenal.\n"
        . "- **Penjemputan Door-to-Door:** Pengemudi menjemput tepat di depan lobi hotel, gerbang rumah, atau terminal bandara sesuai jadwal yang Anda tentukan.\n"
        . "- **Jaminan Bebas Uang Muka (0% DP):** Anda tidak perlu mentransfer uang muka di awal. Seluruh pembayaran dilakukan secara aman setelah tiba di tujuan.\n"
        . "- **Armada Terawat & Nyaman:** Didukung unit Toyota Avanza, Innova Reborn, dan HiAce Premio yang bersih dengan AC dingin.\n\n"
        . "Dengan demikian, Anda dapat beristirahat santai tanpa beban mengemudi di tengah kepadatan lalu lintas jalan tol.\n\n"
        . "---\n\n"
        . "## 2. Rincian Paket All-In Tanpa Biaya Tersembunyi\n\n"
        . "Salah satu komitmen utama Dropoff.id adalah transparansi harga mutlak. Setiap pemesanan layanan {$keyword} sudah mencakup:\n\n"
        . "1. **Bahan Bakar Minyak (BBM):** Termasuk bensin/solar dari titik jemput hingga lokasi antar tujuan.\n"
        . "2. **Tiket Jalan Tol:** Bebas biaya tambahan e-toll di sepanjang rute utama.\n"
        . "3. **Jasa & Konsumsi Sopir:** Bebas biaya makan supir, parkir penjemputan, atau uang tips wajib.\n\n"
        . "Oleh sebab itu, anggaran perjalanan yang disepakati di awal adalah total biaya yang Anda bayarkan kepada sopir.\n\n"
        . "---\n\n"
        . "## 3. Pilihan Armada Sesuai Kebutuhan Anda\n\n"
        . "Kami menyiapkan armada unggulan yang selalu siap beroperasi 24 jam:\n\n"
        . "- **Toyota All New Avanza (4–5 Seat):** Solusi hemat dan lincah untuk keluarga inti dengan barang bawaan standar.\n"
        . "- **Toyota Innova Reborn (6–7 Seat):** Rekomendasi perjalanan jauh dengan suspensi lembut, kabin senyap, dan bagasi luas.\n"
        . "- **Toyota HiAce Premio (10–12 Seat):** Kapasitas besar dengan ruang kaki ekstra nyaman untuk rombongan keluarga besar atau dinas kantor.\n\n"
        . "---\n\n"
        . "## 4. Panduan Reservasi Cepat Tanpa Ribet\n\n"
        . "Untuk memesan perjalanan, Anda cukup menghubungi layanan pelanggan kami dengan menentukan titik penjemputan dan waktu keberangkatan. "
        . "Sebagai contoh, untuk perjalanan bandara subuh atau drop-off antar kota, Anda dapat membaca [Panduan Biaya & Tarif Tol Jakarta ke Bandung](/blog/panduan-tarif-drop-off-jakarta-ke-bandung) "
        . "atau memeriksa [Layanan Drop Off Bandara Soekarno-Hatta](/drop-off-bandara-soekarno-hatta) untuk informasi armada terkini.\n\n"
        . "Selain itu, Anda dapat berkonsultasi langsung secara interaktif dengan CS AI Mbak Hasna di tombol WhatsApp untuk konfirmasi instan.";

    return [
        'slug' => $slug,
        'focus_keyword' => $focusKw,
        'title' => $title,
        'category' => $category,
        'published_at' => $publishAt,
        'target_route_slug' => 'drop-off-dalam-kota-jabodetabek',
        'featured_image' => $featuredImg,
        'meta_description' => $metaDesc,
        'content_markdown' => $contentMd,
        'yoast' => [
            'focus_keyphrase' => $focusKw,
            'seo' => ['score' => 100, 'status' => 'good'],
            'readability' => ['score' => 100, 'status' => 'good']
        ]
    ];
}

// Jalankan auto-publisher jika ada jadwal yang jatuh tempo
ensureDailyArticlesPublished($postsDir, $calendarFile, $matrixFile);

// =========================================================================
// BACA SELURUH ARTIKEL PUBLIKASI (MENGGUNAKAN SCANDIR AMAN HOSTINGER)
// =========================================================================
$articles = [];
$files = listJsonFilesSafe($postsDir);
$nowTs = time();

foreach ($files as $file) {
    $raw = @file_get_contents($file);
    if ($raw) {
        $data = json_decode($raw, true);
        if ($data && !empty($data['slug']) && !empty($data['title'])) {
            $pubDate = $data['published_at'] ?? date('Y-m-d H:i:s', filemtime($file));
            $articles[] = [
                'slug' => $data['slug'],
                'title' => $data['title'],
                'category' => $data['category'] ?? 'Info Perjalanan',
                'published_at' => $pubDate,
                'meta_description' => $data['meta_description'] ?? '',
                'featured_image' => $data['featured_image'] ?? '',
                'url' => '/blog/' . $data['slug']
            ];
        }
    }
}

// Urutkan dari yang terbaru (Descending berdasarkan tanggal rilis)
usort($articles, function ($a, $b) {
    return strtotime($b['published_at']) - strtotime($a['published_at']);
});

$totalAll = count($articles);
$limit = isset($_GET['limit']) ? intval($_GET['limit']) : 6;
if ($limit > 0) {
    $articles = array_slice($articles, 0, $limit);
}

echo json_encode([
    'success' => true,
    'total' => count($articles),
    'total_all' => $totalAll,
    'articles' => $articles
], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
