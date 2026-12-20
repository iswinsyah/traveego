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
$oauthFile   = $dataDir . '/gsc_oauth.json';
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

function loadGscOAuth(string $oauthFile): ?array {
    if (!file_exists($oauthFile)) return null;
    $d = json_decode(@file_get_contents($oauthFile), true);
    return is_array($d) ? $d : null;
}

function saveGscOAuth(string $oauthFile, array $data): void {
    @file_put_contents($oauthFile, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

function getGscOAuthAccessToken(string $oauthFile): array {
    $oa = loadGscOAuth($oauthFile);
    if (!$oa || empty($oa['client_id']) || empty($oa['client_secret']) || empty($oa['refresh_token'])) {
        return ['error' => true, 'message' => 'OAuth Google belum login.'];
    }
    if (!empty($oa['access_token']) && !empty($oa['expires_at']) && time() < ($oa['expires_at'] - 60)) {
        return ['error' => false, 'access_token' => $oa['access_token']];
    }

    $ch = curl_init('https://oauth2.googleapis.com/token');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'client_id'     => $oa['client_id'],
            'client_secret' => $oa['client_secret'],
            'refresh_token' => $oa['refresh_token'],
            'grant_type'    => 'refresh_token'
        ]),
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded']
    ]);
    $raw = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $json = json_decode((string)$raw, true);
    if ($httpCode !== 200 || empty($json['access_token'])) {
        return ['error' => true, 'message' => 'Gagal refresh token Google OAuth: ' . ($json['error_description'] ?? $json['error'] ?? "HTTP {$httpCode}")];
    }

    $oa['access_token'] = $json['access_token'];
    $oa['expires_at']   = time() + intval($json['expires_in'] ?? 3500);
    saveGscOAuth($oauthFile, $oa);
    return ['error' => false, 'access_token' => $json['access_token']];
}

function resolveGscAccessToken(string $oauthFile, string $saFile): array {
    $oa = loadGscOAuth($oauthFile);
    if ($oa && !empty($oa['refresh_token'])) {
        return getGscOAuthAccessToken($oauthFile);
    }
    $sa = loadGscServiceAccount($saFile);
    if ($sa) {
        return getGscAccessToken($sa);
    }
    return ['error' => true, 'need_setup' => true, 'message' => 'Google Search Console belum dihubungkan. Silakan hubungkan lewat Login Google OAuth di panel pengaturan GSC.'];
}

// =========================================================================
// ROUTER AKSI API GSC
// =========================================================================
$rawInput = file_get_contents('php://input');
$jsonBody = $rawInput ? (json_decode($rawInput, true) ?: []) : [];
$action = $_GET['action'] ?? $_POST['action'] ?? ($jsonBody['action'] ?? 'status');

// 0a. SIMPAN OAUTH CLIENT ID & SECRET (ATAU AMBIL AUTH URL YANG SUDAH TERSIMPAN)
if ($action === 'save_oauth_client') {
    $oa = loadGscOAuth($oauthFile) ?: [];
    $clientId = trim((string)($jsonBody['client_id'] ?? $_POST['client_id'] ?? ($oa['client_id'] ?? '')));
    $clientSecret = trim((string)($jsonBody['client_secret'] ?? $_POST['client_secret'] ?? ($oa['client_secret'] ?? '')));
    if ($clientId === '' || $clientSecret === '') {
        sendJson(['success' => false, 'message' => 'Client ID dan Client Secret wajib diisi.'], 400);
    }
    $oa['client_id'] = $clientId;
    $oa['client_secret'] = $clientSecret;
    saveGscOAuth($oauthFile, $oa);

    $redirectUri = 'https://dropoff.id/api/gsc_tracker.php?action=oauth_callback';
    $authUrl = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
        'client_id'     => $clientId,
        'redirect_uri'  => $redirectUri,
        'response_type' => 'code',
        'scope'         => 'https://www.googleapis.com/auth/webmasters.readonly',
        'access_type'   => 'offline',
        'prompt'        => 'consent'
    ]);

    sendJson(['success' => true, 'auth_url' => $authUrl]);
}

// 0b. CALLBACK OAUTH DARI GOOGLE (TUKAR CODE -> REFRESH TOKEN PERMANEN)
if ($action === 'oauth_callback') {
    header('Content-Type: text/html; charset=utf-8');
    $code = trim((string)($_GET['code'] ?? ''));
    $err  = trim((string)($_GET['error'] ?? ''));
    if ($err !== '' || $code === '') {
        echo "<h2>Gagal Login Google</h2><p>" . htmlspecialchars($err ?: 'Kode otorisasi tidak ditemukan.') . "</p><a href='/admin?tab=stats'>← Kembali ke Statistik</a>";
        exit;
    }

    $oa = loadGscOAuth($oauthFile);
    if (!$oa || empty($oa['client_id']) || empty($oa['client_secret'])) {
        echo "<h2>Konfigurasi OAuth belum tersimpan</h2><a href='/admin?tab=stats'>← Kembali ke Statistik</a>";
        exit;
    }

    $redirectUri = 'https://dropoff.id/api/gsc_tracker.php?action=oauth_callback';
    $ch = curl_init('https://oauth2.googleapis.com/token');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'code'          => $code,
            'client_id'     => $oa['client_id'],
            'client_secret' => $oa['client_secret'],
            'redirect_uri'  => $redirectUri,
            'grant_type'    => 'authorization_code'
        ]),
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded']
    ]);
    $raw = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $json = json_decode((string)$raw, true);
    if ($httpCode !== 200 || empty($json['access_token'])) {
        $msg = $json['error_description'] ?? $json['error'] ?? "HTTP {$httpCode}";
        echo "<h2>Gagal menukar token Google</h2><p>" . htmlspecialchars($msg) . "</p><a href='/admin?tab=stats'>← Kembali ke Statistik</a>";
        exit;
    }

    $oa['access_token'] = $json['access_token'];
    $oa['expires_at']   = time() + intval($json['expires_in'] ?? 3500);
    if (!empty($json['refresh_token'])) {
        $oa['refresh_token'] = $json['refresh_token'];
    }
    $oa['connected_at'] = date('Y-m-d H:i:s');
    saveGscOAuth($oauthFile, $oa);

    echo "<script>window.location.href='/admin?tab=stats&gsc_connected=1';</script><p>Berhasil terhubung ke Google Search Console! Mengalihkan kembali...</p>";
    exit;
}

/**
 * Jalankan sinkronisasi penuh ke Google Search Console dan simpan ke cache lokal
 */
function runGscSync(string $oauthFile, string $saFile, string $trackerFile, string $cacheFile, array $defaultKeywords, int $days = 28): array {
    $tok = resolveGscAccessToken($oauthFile, $saFile);
    if (!empty($tok['error'])) {
        return ['success' => false, 'need_setup' => !empty($tok['need_setup']), 'message' => $tok['message']];
    }

    $site = detectGscSiteUrl($tok['access_token'], 'dropoff.id');
    if (!empty($site['error'])) {
        return ['success' => false, 'message' => $site['message']];
    }

    $gsc = fetchGscSearchAnalytics($tok['access_token'], $site['site_url'], $days);
    if (!empty($gsc['error'])) {
        return ['success' => false, 'message' => $gsc['message']];
    }

    $allRows = $gsc['rows'];
    usort($allRows, function ($a, $b) {
        if ($a['position'] == $b['position']) return $b['impressions'] - $a['impressions'];
        return ($a['position'] < $b['position']) ? -1 : 1;
    });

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

    return [
        'success'       => true,
        'site_url'      => $site['site_url'],
        'last_sync'     => $syncedAtLabel,
        'period'        => $gsc['start_date'] . ' s.d. ' . $gsc['end_date'],
        'target_rows'   => $targetRows,
        'all_gsc_rows'  => array_slice($allRows, 0, 100),
        'total_gsc_kws' => count($allRows)
    ];
}

// 1. STATUS & DATA CACHE TERAKHIR (AUTO-SYNC OTOMATIS 1X SEHARI)
if ($action === 'status') {
    $oa = loadGscOAuth($oauthFile);
    $sa = loadGscServiceAccount($saFile);
    $isConnected = (($oa && !empty($oa['refresh_token'])) || $sa !== null);
    $cache = file_exists($cacheFile) ? (json_decode(@file_get_contents($cacheFile), true) ?: null) : null;

    // Auto-sync otomatis 1x sehari jika sudah terhubung dan belum sinkronisasi hari ini
    $todayStr = date('Y-m-d');
    $lastSyncDate = !empty($cache['synced_at']) ? substr((string)$cache['synced_at'], 0, 10) : '';
    $autoSyncedNow = false;
    if ($isConnected && $lastSyncDate !== $todayStr) {
        $syncRes = runGscSync($oauthFile, $saFile, $trackerFile, $cacheFile, $defaultKeywords, 28);
        if (!empty($syncRes['success'])) {
            $cache = file_exists($cacheFile) ? (json_decode(@file_get_contents($cacheFile), true) ?: null) : null;
            $autoSyncedNow = true;
        }
    }

    $keywords = loadTrackedKeywords($trackerFile, $defaultKeywords);

    sendJson([
        'success'         => true,
        'connected'       => $isConnected,
        'auto_sync_daily' => true,
        'auto_synced_now' => $autoSyncedNow,
        'auth_mode'       => ($oa && !empty($oa['refresh_token'])) ? 'oauth' : ($sa ? 'service_account' : 'none'),
        'has_oauth_id'    => ($oa && !empty($oa['client_id'])),
        'client_id'       => $oa['client_id'] ?? '',
        'client_email'    => $sa['client_email'] ?? '',
        'site_url'        => $cache['site_url'] ?? '',
        'keywords'        => $keywords,
        'last_sync'       => $cache['synced_at_label'] ?? null,
        'period'          => $cache ? ($cache['start_date'] . ' s.d. ' . $cache['end_date']) : null,
        'target_rows'     => $cache['target_rows'] ?? [],
        'all_gsc_rows'    => $cache['all_gsc_rows'] ?? [],
        'total_gsc_kws'   => count($cache['all_gsc_rows'] ?? [])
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

    $tok = resolveGscAccessToken($oauthFile, $saFile);
    if (!empty($tok['error'])) {
        sendJson(['success' => false, 'need_setup' => !empty($tok['need_setup']), 'message' => $tok['message']], !empty($tok['need_setup']) ? 400 : 502);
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
