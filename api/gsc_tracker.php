<?php
/**
 * GOOGLE SEARCH CONSOLE (GSC) OFFICIAL RANK TRACKER ENGINE
 * Native PHP 8.x (Tanpa Composer) - Autentikasi JWT RS256 Service Account
 * Menarik data posisi resmi 100% langsung dari Google Search Console API untuk dropoff.id.
 */
require_once __DIR__ . '/../config.php';

header('Content-Type: application/json; charset=utf-8');
date_default_timezone_set('Asia/Jakarta');

$baseDir   = dirname(__DIR__);
$dataDir   = $baseDir . '/data';
if (!is_dir($dataDir)) @mkdir($dataDir, 0755, true);

$saFile      = $dataDir . '/gsc_service_account.json';
$cacheFile   = $dataDir . '/gsc_cache.json';
$trackerFile = $dataDir . '/serp_tracker.json';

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

function b64urlEncode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function loadGscServiceAccount(string $saFile): ?array {
    if (!file_exists($saFile)) return null;
    $d = json_decode(@file_get_contents($saFile), true);
    if (!is_array($d) || empty($d['client_email']) || empty($d['private_key'])) return null;
    return $d;
}

/**
 * Tukar Service Account JSON -> OAuth2 Access Token Google (berlaku 1 jam)
 */
function getGscAccessToken(array $sa): array {
    if (!function_exists('openssl_sign')) {
        return ['error' => true, 'message' => 'Ekstensi OpenSSL PHP tidak tersedia di server.'];
    }

    $now = time();
    $header = b64urlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $claim  = b64urlEncode(json_encode([
        'iss'   => $sa['client_email'],
        'scope' => 'https://www.googleapis.com/auth/webmasters.readonly',
        'aud'   => 'https://oauth2.googleapis.com/token',
        'exp'   => $now + 3600,
        'iat'   => $now
    ]));

    $signingInput = $header . '.' . $claim;
    $privateKey = $sa['private_key'];
    $signature = '';
    $ok = @openssl_sign($signingInput, $signature, $privateKey, OPENSSL_ALGO_SHA256);
    if (!$ok) {
        return ['error' => true, 'message' => 'Gagal menandatangani JWT dengan private_key Service Account. Pastikan format JSON key asli dari Google Cloud tidak terpotong.'];
    }

    $jwt = $signingInput . '.' . b64urlEncode($signature);

    $ch = curl_init('https://oauth2.googleapis.com/token');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $jwt
        ]),
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded']
    ]);
    $raw = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($err || !$raw) {
        return ['error' => true, 'message' => 'Gagal terhubung ke Google OAuth2: ' . ($err ?: 'Respon kosong')];
    }

    $json = json_decode($raw, true);
    if ($httpCode !== 200 || empty($json['access_token'])) {
        $msg = $json['error_description'] ?? $json['error'] ?? "HTTP {$httpCode}";
        return ['error' => true, 'message' => 'Autentikasi Google ditolak: ' . $msg];
    }

    return ['error' => false, 'access_token' => $json['access_token']];
}

/**
 * Deteksi otomatis properti situs dropoff.id di akun GSC Service Account
 */
function detectGscSiteUrl(string $accessToken, string $preferredDomain = 'dropoff.id'): array {
    $ch = curl_init('https://www.googleapis.com/webmasters/v3/sites');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $accessToken]
    ]);
    $raw = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 200 || !$raw) {
        return ['error' => true, 'message' => "Gagal membaca daftar properti GSC (HTTP {$httpCode}). Pastikan Google Search Console API sudah diaktifkan di Google Cloud Console."];
    }

    $json = json_decode($raw, true);
    $entries = $json['siteEntry'] ?? [];
    if (empty($entries)) {
        return [
            'error' => true,
            'message' => 'Akun Service Account belum ditambahkan sebagai pengguna di Google Search Console! Buka GSC -> Pengaturan -> Pengguna dan izin -> Tambahkan email Service Account ini.'
        ];
    }

    // Prioritaskan properti yang mengandung dropoff.id
    $selected = null;
    foreach ($entries as $e) {
        $siteUrl = $e['siteUrl'] ?? '';
        if (stripos($siteUrl, $preferredDomain) !== false) {
            $selected = $siteUrl;
            if (stripos($siteUrl, 'sc-domain:') === 0) break; // Domain property paling lengkap
        }
    }
    if (!$selected) {
        $selected = $entries[0]['siteUrl'] ?? '';
    }

    return ['error' => false, 'site_url' => $selected, 'all_sites' => array_column($entries, 'siteUrl')];
}

/**
 * Tarik data query & posisi resmi dari Google Search Console Search Analytics API
 */
function fetchGscSearchAnalytics(string $accessToken, string $siteUrl, int $days = 28): array {
    $endDate   = date('Y-m-d');
    $startDate = date('Y-m-d', strtotime("-{$days} days"));
    $encodedSite = rawurlencode($siteUrl);
    $endpoint = "https://www.googleapis.com/webmasters/v3/sites/{$encodedSite}/searchAnalytics/query";

    $payload = json_encode([
        'startDate'  => $startDate,
        'endDate'    => $endDate,
        'dimensions' => ['query'],
        'rowLimit'   => 500
    ]);

    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: application/json'
        ]
    ]);
    $raw = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($err || !$raw) {
        return ['error' => true, 'message' => 'Gagal menghubungi GSC Search Analytics API: ' . ($err ?: 'Respon kosong')];
    }

    $json = json_decode($raw, true);
    if ($httpCode !== 200 || !is_array($json)) {
        $msg = $json['error']['message'] ?? "HTTP {$httpCode}";
        return ['error' => true, 'message' => 'Error GSC API: ' . $msg];
    }

    $rows = $json['rows'] ?? [];
    $parsed = [];
    foreach ($rows as $r) {
        $q = trim((string)($r['keys'][0] ?? ''));
        if ($q === '') continue;
        $pos = round((float)($r['position'] ?? 0), 1);
        $rankInt = max(1, (int)round($pos));
        $pageNum = (int)ceil($rankInt / 10);
        $parsed[] = [
            'keyword'     => $q,
            'position'    => $pos,
            'rank'        => $rankInt,
            'page'        => $pageNum,
            'clicks'      => intval($r['clicks'] ?? 0),
            'impressions' => intval($r['impressions'] ?? 0),
            'ctr'         => round(((float)($r['ctr'] ?? 0)) * 100, 1)
        ];
    }

    return [
        'error'      => false,
        'site_url'   => $siteUrl,
        'start_date' => $startDate,
        'end_date'   => $endDate,
        'days'       => $days,
        'rows'       => $parsed
    ];
}

function loadTrackedKeywords(string $trackerFile, array $defaultKeywords): array {
    if (file_exists($trackerFile)) {
        $d = json_decode(@file_get_contents($trackerFile), true);
        if (is_array($d) && !empty($d['keywords'])) return $d['keywords'];
    }
    return $defaultKeywords;
}

function saveTrackedKeywords(string $trackerFile, array $keywords): void {
    $d = file_exists($trackerFile) ? (json_decode(@file_get_contents($trackerFile), true) ?: []) : [];
    $d['target_domain'] = 'dropoff.id';
    $d['keywords'] = $keywords;
    $d['updated_at'] = date('Y-m-d H:i:s');
    @file_put_contents($trackerFile, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

// =========================================================================
// ROUTER AKSI API GSC
// =========================================================================
$rawInput = file_get_contents('php://input');
$jsonBody = $rawInput ? (json_decode($rawInput, true) ?: []) : [];
$action = $_GET['action'] ?? $_POST['action'] ?? ($jsonBody['action'] ?? 'status');

// 1. STATUS & DATA CACHE TERAKHIR
if ($action === 'status') {
    $sa = loadGscServiceAccount($saFile);
    $cache = file_exists($cacheFile) ? (json_decode(@file_get_contents($cacheFile), true) ?: null) : null;
    $keywords = loadTrackedKeywords($trackerFile, $defaultKeywords);

    sendJson([
        'success'        => true,
        'connected'      => ($sa !== null),
        'client_email'   => $sa['client_email'] ?? '',
        'site_url'       => $cache['site_url'] ?? '',
        'keywords'       => $keywords,
        'last_sync'      => $cache['synced_at_label'] ?? null,
        'period'         => $cache ? ($cache['start_date'] . ' s.d. ' . $cache['end_date']) : null,
        'target_rows'    => $cache['target_rows'] ?? [],
        'all_gsc_rows'   => $cache['all_gsc_rows'] ?? [],
        'total_gsc_kws'  => count($cache['all_gsc_rows'] ?? [])
    ]);
}

// 2. SIMPAN SERVICE ACCOUNT JSON & TES KONEKSI LANGSUNG KE GSC
if ($action === 'save_credentials') {
    $rawJson = trim((string)($jsonBody['service_account_json'] ?? $_POST['service_account_json'] ?? ''));
    if ($rawJson === '') {
        sendJson(['success' => false, 'message' => 'Isi file Service Account JSON tidak boleh kosong.'], 400);
    }

    $decoded = json_decode($rawJson, true);
    if (!is_array($decoded) || empty($decoded['client_email']) || empty($decoded['private_key'])) {
        sendJson(['success' => false, 'message' => 'Format JSON tidak valid. Pastikan Anda menempel seluruh isi file .json Service Account dari Google Cloud.'], 400);
    }

    // Tes autentikasi OAuth2
    $tok = getGscAccessToken($decoded);
    if (!empty($tok['error'])) {
        sendJson(['success' => false, 'message' => $tok['message']], 400);
    }

    // Tes deteksi properti GSC
    $site = detectGscSiteUrl($tok['access_token'], 'dropoff.id');
    if (!empty($site['error'])) {
        // Tetap simpan SA agar user tahu emailnya dan bisa menambahkannya di GSC
        @file_put_contents($saFile, json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        sendJson([
            'success'      => false,
            'saved_only'   => true,
            'client_email' => $decoded['client_email'],
            'message'      => $site['message'] . " (Email Service Account Anda: {$decoded['client_email']})"
        ], 400);
    }

    @file_put_contents($saFile, json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    sendJson([
        'success'      => true,
        'client_email' => $decoded['client_email'],
        'site_url'     => $site['site_url'],
        'message'      => "Terhubung resmi ke Google Search Console! Properti aktif: {$site['site_url']}"
    ]);
}

// 3. TARIK DATA POSISI RESMI DARI GOOGLE SEARCH CONSOLE (SYNC)
if ($action === 'sync') {
    $days = intval($_GET['days'] ?? $jsonBody['days'] ?? 28);
    if (!in_array($days, [7, 28, 90], true)) $days = 28;

    $sa = loadGscServiceAccount($saFile);
    if (!$sa) {
        sendJson([
            'success'    => false,
            'need_setup' => true,
            'message'    => 'Google Search Console belum dihubungkan. Silakan tempel file Service Account JSON dari Google Cloud pada panel pengaturan GSC.'
        ], 400);
    }

    $tok = getGscAccessToken($sa);
    if (!empty($tok['error'])) {
        sendJson(['success' => false, 'message' => $tok['message']], 502);
    }

    $site = detectGscSiteUrl($tok['access_token'], 'dropoff.id');
    if (!empty($site['error'])) {
        sendJson(['success' => false, 'message' => $site['message']], 403);
    }

    $gsc = fetchGscSearchAnalytics($tok['access_token'], $site['site_url'], $days);
    if (!empty($gsc['error'])) {
        sendJson(['success' => false, 'message' => $gsc['message']], 502);
    }

    $allRows = $gsc['rows'];
    // Urutkan semua query GSC berdasarkan posisi terbaik (rank paling kecil) lalu impressions terbanyak
    usort($allRows, function ($a, $b) {
        if ($a['position'] == $b['position']) return $b['impressions'] - $a['impressions'];
        return ($a['position'] < $b['position']) ? -1 : 1;
    });

    // Buat lookup map berdasarkan lowercase keyword
    $gscMap = [];
    foreach ($allRows as $row) {
        $gscMap[strtolower($row['keyword'])] = $row;
    }

    $keywords = loadTrackedKeywords($trackerFile, $defaultKeywords);
    $targetRows = [];
    foreach ($keywords as $kw) {
        $key = strtolower(trim($kw));
        if (isset($gscMap[$key])) {
            $m = $gscMap[$key];
            $targetRows[] = [
                'keyword'     => $kw,
                'found'       => true,
                'match_type'  => 'exact',
                'page'        => $m['page'],
                'rank'        => $m['rank'],
                'position'    => $m['position'],
                'clicks'      => $m['clicks'],
                'impressions' => $m['impressions']
            ];
        } else {
            // Cek partial match terdekat di GSC jika belum ada exact match
            $bestPartial = null;
            foreach ($allRows as $row) {
                if (stripos($row['keyword'], $key) !== false) {
                    if (!$bestPartial || $row['position'] < $bestPartial['position']) {
                        $bestPartial = $row;
                    }
                }
            }
            if ($bestPartial) {
                $targetRows[] = [
                    'keyword'         => $kw,
                    'found'           => true,
                    'match_type'      => 'related',
                    'matched_query'   => $bestPartial['keyword'],
                    'page'            => $bestPartial['page'],
                    'rank'            => $bestPartial['rank'],
                    'position'        => $bestPartial['position'],
                    'clicks'          => $bestPartial['clicks'],
                    'impressions'     => $bestPartial['impressions']
                ];
            } else {
                $targetRows[] = [
                    'keyword'     => $kw,
                    'found'       => false,
                    'match_type'  => 'none',
                    'page'        => 'Belum ada tayangan',
                    'rank'        => '-',
                    'position'    => null,
                    'clicks'      => 0,
                    'impressions' => 0
                ];
            }
        }
    }

    $syncedAtLabel = date('d M Y, H:i') . ' WIB';
    $cachePayload = [
        'site_url'        => $site['site_url'],
        'days'            => $days,
        'start_date'      => $gsc['start_date'],
        'end_date'        => $gsc['end_date'],
        'synced_at'       => date('Y-m-d H:i:s'),
        'synced_at_label' => $syncedAtLabel,
        'target_rows'     => $targetRows,
        'all_gsc_rows'    => array_slice($allRows, 0, 100)
    ];
    @file_put_contents($cacheFile, json_encode($cachePayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    sendJson([
        'success'       => true,
        'site_url'      => $site['site_url'],
        'last_sync'     => $syncedAtLabel,
        'period'        => $gsc['start_date'] . ' s.d. ' . $gsc['end_date'],
        'target_rows'   => $targetRows,
        'all_gsc_rows'  => array_slice($allRows, 0, 100),
        'total_gsc_kws' => count($allRows)
    ]);
}

// 4. SIMPAN DAFTAR KEYWORD SASARAN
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
    if (empty($cleaned)) $cleaned = $defaultKeywords;
    saveTrackedKeywords($trackerFile, $cleaned);

    sendJson(['success' => true, 'keywords' => $cleaned]);
}

sendJson(['success' => false, 'message' => 'Aksi tidak dikenal.'], 400);
