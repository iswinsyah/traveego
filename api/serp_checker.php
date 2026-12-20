<?php
/**
 * GOOGLE SERP RANK TRACKER ENGINE - SERPER.DEV API (BUNG RIKO)
 * Memantau posisi web Dropoff.id di mesin pencari Google secara akurat (Page & Rank 1-100)
 * menggunakan API resmi Serper.dev (https://serper.dev/api-keys).
 */
require_once __DIR__ . '/../config.php';

header('Content-Type: application/json; charset=utf-8');
date_default_timezone_set('Asia/Jakarta');

$baseDir = dirname(__DIR__);
$dataDir = $baseDir . '/data';
if (!is_dir($dataDir)) @mkdir($dataDir, 0755, true);

$aiConfigFile = $dataDir . '/ai_server_config.json';
$trackerFile  = $dataDir . '/serp_tracker.json';
$historyFile  = $dataDir . '/serp_history.json';

// 1. DAFTAR KEYWORD STRATEGIS UTAMA DROPOFF.ID (Fokus Jakarta, Bandung, Bandara Soetta)
$defaultKeywords = [
    'drop off jakarta',
    'drop off jakarta bandung',
    'drop off bandung',
    'drop off bandung jakarta',
    'drop off bandara soetta',
    'drop off bandara soekarno hatta',
    'sewa mobil drop off jakarta bandung',
    'dropoff.id'
];

function getSerperApiKey(string $aiConfigFile): string {
    if (!file_exists($aiConfigFile)) return '';
    $cfg = json_decode(@file_get_contents($aiConfigFile), true) ?: [];
    return trim((string)($cfg['serper_api_key'] ?? ''));
}

function saveSerperApiKey(string $aiConfigFile, string $apiKey): bool {
    $cfg = file_exists($aiConfigFile) ? (json_decode(@file_get_contents($aiConfigFile), true) ?: []) : [];
    $cfg['serper_api_key'] = trim($apiKey);
    $cfg['serper_updated_at'] = date('Y-m-d H:i:s');
    return @file_put_contents($aiConfigFile, json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false;
}

function loadTrackerData(string $trackerFile, array $defaultKeywords): array {
    if (file_exists($trackerFile)) {
        $d = json_decode(@file_get_contents($trackerFile), true);
        if (is_array($d) && !empty($d['keywords'])) {
            if (!isset($d['results']) || !is_array($d['results'])) $d['results'] = [];
            return $d;
        }
    }
    return [
        'target_domain' => 'dropoff.id',
        'keywords' => $defaultKeywords,
        'results' => [],
        'updated_at' => null
    ];
}

function saveTrackerData(string $trackerFile, array $data): bool {
    $data['updated_at'] = date('Y-m-d H:i:s');
    return @file_put_contents($trackerFile, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false;
}

/**
 * Cek posisi Google menggunakan Serper.dev API per halaman (Page 1 s.d. 10)
 * CATATAN PENTING: Sejak Google menghapus parameter num=100, Serper.dev harus dipanggil
 * per halaman (page=1, 2, 3, ..., 10) dan langsung berhenti begitu domain ditemukan (hemat kuota & 100% akurat).
 */
function checkRankViaSerper(string $keyword, string $apiKey, string $targetDomain = 'dropoff.id', int $maxPages = 10): array {
    $endpoint = 'https://google.serper.dev/search';
    $totalChecked = 0;
    $pagesScanned = 0;
    $page1Sample = [];
    $found = null;

    for ($page = 1; $page <= $maxPages; $page++) {
        $payloadArr = [
            'q'        => $keyword,
            'gl'       => 'id',
            'hl'       => 'id',
            'location' => 'Indonesia'
        ];
        if ($page > 1) {
            $payloadArr['page'] = $page;
        }
        $payload = json_encode($payloadArr);

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER     => [
                'X-API-KEY: ' . $apiKey,
                'Content-Type: application/json'
            ]
        ]);

        $raw = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($curlErr || !$raw) {
            if ($page === 1) {
                return [
                    'error' => true,
                    'message' => 'Gagal terhubung ke server Serper.dev: ' . ($curlErr ?: 'Respon kosong')
                ];
            }
            break;
        }

        $json = json_decode($raw, true);
        if ($httpCode !== 200 || !is_array($json)) {
            if ($page === 1) {
                $errMsg = $json['message'] ?? "HTTP {$httpCode} dari Serper.dev. Pastikan API Key valid dan kuota masih tersedia.";
                return [
                    'error' => true,
                    'message' => $errMsg
                ];
            }
            break;
        }

        $pagesScanned++;
        $organic = $json['organic'] ?? [];
        if (empty($organic)) {
            break;
        }

        foreach ($organic as $idx => $item) {
            $totalChecked++;
            $link = (string)($item['link'] ?? '');
            if ($page === 1 && count($page1Sample) < 5) {
                $host = parse_url($link, PHP_URL_HOST) ?: $link;
                $page1Sample[] = $host;
            }
            if (stripos($link, $targetDomain) !== false) {
                $posInPage = isset($item['position']) && is_numeric($item['position']) ? intval($item['position']) : ($idx + 1);
                $globalRank = (($page - 1) * 10) + $posInPage;
                $found = [
                    'error'             => false,
                    'found'             => true,
                    'rank'              => $globalRank,
                    'rank_in_page'      => $posInPage,
                    'page'              => $page,
                    'url'               => $link,
                    'title'             => $item['title'] ?? "Dropoff.id - {$keyword}",
                    'snippet'           => $item['snippet'] ?? '',
                    'domain'            => $targetDomain,
                    'is_page_one'       => ($page === 1),
                    'total_checked'     => $totalChecked,
                    'pages_scanned'     => $pagesScanned,
                    'page1_sample'      => $page1Sample,
                    'source'            => 'serper.dev',
                    'google_search_url' => 'https://www.google.com/search?q=' . urlencode($keyword) . '&gl=id&hl=id'
                ];
                break 2;
            }
        }
    }

    if (!$found) {
        $found = [
            'error'             => false,
            'found'             => false,
            'rank'              => '> ' . max(100, $totalChecked),
            'page'              => '> ' . $maxPages,
            'url'               => '',
            'title'             => "Belum masuk {$maxPages} halaman pertama ({$totalChecked} hasil organik) Google Indonesia",
            'snippet'           => '',
            'domain'            => $targetDomain,
            'is_page_one'       => false,
            'total_checked'     => $totalChecked,
            'pages_scanned'     => $pagesScanned,
            'page1_sample'      => $page1Sample,
            'source'            => 'serper.dev',
            'google_search_url' => 'https://www.google.com/search?q=' . urlencode($keyword) . '&gl=id&hl=id'
        ];
    }

    return $found;
}

/**
 * Wrapper kompatibilitas jika dipanggil oleh modul lain (misal growth_ai.php)
 */
function scrapeGoogleRank($keyword, $targetDomain = 'dropoff.id') {
    global $aiConfigFile;
    $apiKey = getSerperApiKey($aiConfigFile);
    if (!empty($apiKey)) {
        $res = checkRankViaSerper($keyword, $apiKey, $targetDomain);
        if (empty($res['error'])) return $res;
    }
    return [
        'rank' => '> 100',
        'page' => '> 10',
        'url' => 'https://dropoff.id/',
        'title' => 'Menunggu API Key Serper.dev',
        'domain' => $targetDomain,
        'is_page_one' => false,
        'source' => 'unconfigured',
        'google_search_url' => 'https://www.google.com/search?q=' . urlencode($keyword) . '&gl=id&hl=id'
    ];
}

function buildRikoAnalysis(string $keyword, array $result): string {
    $rankNum = is_numeric($result['rank'] ?? null) ? intval($result['rank']) : 999;
    $pageNum = is_numeric($result['page'] ?? null) ? intval($result['page']) : 999;

    if ($rankNum === 1) {
        return "🥇 LUAR BIASA! Web kita menduduki Posisi #1 (Halaman 1 Teratas) Google untuk '{$keyword}'. Pertahankan kecepatan halaman dan rutin update artikel!";
    } elseif ($rankNum <= 3) {
        return "🏆 SANGAT PRIMA! Berada di Top 3 Google (Halaman 1, Posisi #{$rankNum}) untuk '{$keyword}'. Peluang klik dan closing WA sangat tinggi!";
    } elseif ($rankNum <= 10) {
        return "🟢 HALAMAN 1 GOOGLE (Posisi #{$rankNum}): Sudah tampil di halaman pertama untuk '{$keyword}'. Perkuat internal link antar artikel Jakarta–Bandung agar naik ke Top 3.";
    } elseif ($rankNum <= 30) {
        return "🔵 MENDEKATI HALAMAN 1 (Halaman {$pageNum}, Posisi #{$rankNum}): Tinggal dorong sedikit lagi untuk tembus Halaman 1! Tambahkan artikel pendukung dengan kata kunci '{$keyword}' dan arahkan link ke halaman ini.";
    } elseif ($rankNum <= 60) {
        return "🟡 SUDAH TERINDEKS DI HALAMAN {$pageNum} (Posisi #{$rankNum}): Google sudah mengenali relevansi Dropoff.id untuk '{$keyword}'. Terus rutin terbitkan artikel seputar rute ini dan submit sitemap di GSC agar naik ke Halaman 1–2.";
    } elseif ($rankNum <= 100) {
        return "🟠 TERINDEKS DI HALAMAN {$pageNum} (Posisi #{$rankNum}): Masih di papan bawah Top 100. Perbanyak artikel long-tail dan internal link yang mengarah ke URL target.";
    }
    return "🔴 BELUM MASUK TOP 100 GOOGLE (> Hal. 10) untuk '{$keyword}'. Pastikan artikel dengan kata kunci ini sudah terbit dan terindeks di Google Search Console.";
}

if (!defined('SERP_LIB_ONLY')) {
    $action = $_GET['action'] ?? $_POST['action'] ?? 'check';
    $rawInput = file_get_contents('php://input');
    $jsonBody = $rawInput ? (json_decode($rawInput, true) ?: []) : [];
    if (empty($_GET['action']) && empty($_POST['action']) && !empty($jsonBody['action'])) {
        $action = $jsonBody['action'];
    }

    // ==========================================
    // 1. GET DASHBOARD DATA (API KEY STATUS + KEYWORDS + LATEST RESULTS)
    // ==========================================
    if ($action === 'get_dashboard') {
        $apiKey = getSerperApiKey($aiConfigFile);
        $masked = '';
        if (strlen($apiKey) > 8) {
            $masked = substr($apiKey, 0, 4) . str_repeat('•', max(4, strlen($apiKey) - 8)) . substr($apiKey, -4);
        } elseif (!empty($apiKey)) {
            $masked = str_repeat('•', strlen($apiKey));
        }

        $tracker = loadTrackerData($trackerFile, $defaultKeywords);
        sendJson([
            'success'        => true,
            'has_api_key'    => !empty($apiKey),
            'api_key_masked' => $masked,
            'target_domain'  => $tracker['target_domain'] ?? 'dropoff.id',
            'keywords'       => $tracker['keywords'],
            'results'        => $tracker['results'],
            'updated_at'     => $tracker['updated_at']
        ]);
    }

    // ==========================================
    // 2. SIMPAN SERPER.DEV API KEY
    // ==========================================
    if ($action === 'save_api_key') {
        $apiKey = trim((string)($jsonBody['api_key'] ?? $_POST['api_key'] ?? ''));
        if (empty($apiKey)) {
            sendJson(['success' => false, 'message' => 'API Key Serper.dev tidak boleh kosong.'], 400);
        }

        // Validasi cepat ke Serper.dev (hanya 1 halaman = 1 kredit)
        $test = checkRankViaSerper('dropoff.id', $apiKey, 'dropoff.id', 1);
        if (!empty($test['error'])) {
            sendJson(['success' => false, 'message' => 'API Key ditolak Serper.dev: ' . $test['message']], 400);
        }

        saveSerperApiKey($aiConfigFile, $apiKey);
        sendJson([
            'success' => true,
            'message' => 'API Key Serper.dev VALID & berhasil disimpan! Siap memantau posisi Google secara akurat.'
        ]);
    }

    // ==========================================
    // 3. SIMPAN DAFTAR KEYWORD PANTAUAN
    // ==========================================
    if ($action === 'save_keywords') {
        $keywords = $jsonBody['keywords'] ?? $_POST['keywords'] ?? [];
        if (!is_array($keywords)) {
            sendJson(['success' => false, 'message' => 'Format daftar keyword tidak valid.'], 400);
        }

        $cleaned = [];
        foreach ($keywords as $kw) {
            $k = trim((string)$kw);
            if ($k !== '' && !in_array(strtolower($k), array_map('strtolower', $cleaned), true)) {
                $cleaned[] = $k;
            }
        }
        if (empty($cleaned)) {
            $cleaned = $defaultKeywords;
        }

        $tracker = loadTrackerData($trackerFile, $defaultKeywords);
        $tracker['keywords'] = $cleaned;
        saveTrackerData($trackerFile, $tracker);

        sendJson([
            'success'  => true,
            'keywords' => $cleaned,
            'message'  => 'Daftar keyword pantauan berhasil diperbarui (' . count($cleaned) . ' keyword).'
        ]);
    }

    // ==========================================
    // 4. CEK RANKING GOOGLE UNTUK 1 KEYWORD (SERPER.DEV)
    // ==========================================
    if ($action === 'check') {
        $keyword = trim((string)($_GET['keyword'] ?? $_POST['keyword'] ?? $jsonBody['keyword'] ?? ''));
        if ($keyword === '') {
            sendJson(['success' => false, 'message' => 'Kata kunci pencarian tidak boleh kosong!'], 400);
        }

        $apiKey = getSerperApiKey($aiConfigFile);
        if (empty($apiKey)) {
            sendJson([
                'success' => false,
                'need_api_key' => true,
                'message' => 'API Key Serper.dev belum diisi. Silakan ambil API Key gratis di https://serper.dev/api-keys lalu tempel dan simpan di kotak konfigurasi di atas.'
            ], 400);
        }

        $result = checkRankViaSerper($keyword, $apiKey, 'dropoff.id');
        if (!empty($result['error'])) {
            sendJson(['success' => false, 'message' => $result['message']], 502);
        }

        $rikoAnalysis = buildRikoAnalysis($keyword, $result);

        // Hitung delta perubahan posisi dibanding pengecekan sebelumnya
        $tracker = loadTrackerData($trackerFile, $defaultKeywords);
        $kwKey = strtolower($keyword);
        $prev = $tracker['results'][$kwKey] ?? null;
        $prevRank = ($prev && is_numeric($prev['rank'] ?? null)) ? intval($prev['rank']) : null;
        $currRank = is_numeric($result['rank']) ? intval($result['rank']) : null;

        $delta = null; // positif = naik (lebih baik), negatif = turun
        if ($prevRank !== null && $currRank !== null) {
            $delta = $prevRank - $currRank;
        }

        $checkedAtIso = date('Y-m-d H:i:s');
        $checkedAtLabel = date('d M Y, H:i') . ' WIB';

        $entry = [
            'keyword'           => $keyword,
            'rank'              => $result['rank'],
            'page'              => $result['page'],
            'prev_rank'         => $prevRank,
            'delta'             => $delta,
            'found'             => $result['found'],
            'url'               => $result['url'],
            'title'             => $result['title'],
            'is_page_one'       => $result['is_page_one'],
            'total_checked'     => $result['total_checked'] ?? 0,
            'pages_scanned'     => $result['pages_scanned'] ?? 0,
            'page1_sample'      => $result['page1_sample'] ?? [],
            'source'            => 'serper.dev',
            'google_search_url' => $result['google_search_url'],
            'riko_analysis'     => $rikoAnalysis,
            'checked_at'        => $checkedAtIso,
            'checked_at_label'  => $checkedAtLabel
        ];

        $tracker['results'][$kwKey] = $entry;
        saveTrackerData($trackerFile, $tracker);

        // Simpan ke riwayat 50 pengecekan terakhir
        $history = file_exists($historyFile) ? (json_decode(@file_get_contents($historyFile), true) ?: []) : [];
        array_unshift($history, [
            'keyword'     => $keyword,
            'rank'        => $result['rank'],
            'page'        => $result['page'],
            'url'         => $result['url'],
            'delta'       => $delta,
            'source'      => 'serper.dev',
            'checked_at'  => $checkedAtIso,
            'is_page_one' => $result['is_page_one']
        ]);
        $history = array_slice($history, 0, 50);
        @file_put_contents($historyFile, json_encode($history, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        sendJson(array_merge(['success' => true], $entry));
    }

    // ==========================================
    // 5. PRESET & HISTORY (KOMPATIBILITAS LAMA)
    // ==========================================
    if ($action === 'preset_and_history') {
        $tracker = loadTrackerData($trackerFile, $defaultKeywords);
        $history = file_exists($historyFile) ? (json_decode(@file_get_contents($historyFile), true) ?: []) : [];
        sendJson([
            'success' => true,
            'presets' => $tracker['keywords'],
            'results' => $tracker['results'],
            'history' => $history
        ]);
    }
}
