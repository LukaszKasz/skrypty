<?php
/**
 * meta_ads_sync.php
 *
 * Cron:
 *   php /home/lkasztel/domains/medmelook.pl/public_html/meta_ads_sync.php
 *
 * Wymaga:
 * - PHP curl
 * - PDO MySQL
 *
 * Konfiguracja na gĂłrze pliku.
 */

declare(strict_types=1);
date_default_timezone_set('Europe/Warsaw');

/** =========================
 *  KONFIGURACJA
 *  ========================= */
$config = [
    // Meta
    'graph_version' => 'v19.0',                     // moĹĽesz podbiÄ‡ jak zechcesz
    'ad_account_id' => 'act_1184499179624028',       // np. act_123456789012345
    'access_token'  => 'EAAVAyUeVDHABQxbZB9DCGkZBZBg4buF0Xs7ZBhFx0YmJZBOaTveBSjacOZCnnwhKAlAbsQ8JaKaTqHbg1Cy6qedKHW0uSoOcBzaZBCTG92vwypQ9pr9ZBXKRfic9T35BZAL8DGmIvasJ24LJ0hh8h2kS0hYZALABKhgr0lMQL9CjZB8epK3IZAKfrbkQRMCIuoSeGSZCbKvAWCuVUZCkhMauLj5lc9kLDlRSz210ZCSOrUC43bWYbZBDJTHNTYPye6POIEVTtNvjYITG8xXol7XAVudZCsK4RQP1m',    // token dĹ‚ugoterminowy (lub odĹ›wieĹĽany u Ciebie)
    'level'         => 'campaign',                  // campaign / adset / ad
    'fields'        => [
        'date_start',
        'campaign_id',
        'campaign_name',
        'impressions',
        'clicks',
        'spend'
    ],
    'time_increment' => 1,                          // 1 = dziennie
    'sync_days_back' => 14,                         // ile dni wstecz pobieraÄ‡ przy kaĹĽdym cronie (bezpieczne na opĂłĹşnienia atrybucji)

    // DB
    'db' => [
        'host' => 'c5361.lh.pl',
        'name' => 'lkasztel_medmelook',
        'user' => 'lkasztel_medmelook',
        'pass' => 'Olunia240120)^',
        'charset' => 'utf8mb4',
        'table' => 'a_marketing_meta_ads_daily',
    ],

    // Runtime
    'lock_file' => '/tmp/meta_ads_sync.lock',
    'log_file'  => '/home/lkasztel/meta_ads_sync.log',
    'http_timeout' => 45,
    'http_retries' => 3,
];

/** =========================
 *  HELPERS
 *  ========================= */
function logLine(string $msg, array $config): void {
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
    file_put_contents($config['log_file'], $line, FILE_APPEND);
}

function acquireLock(array $config): void {
    $lock = $config['lock_file'];

    if (file_exists($lock)) {
        $age = time() - (int)@filemtime($lock);
        // JeĹ›li lock ma > 2h, uznajemy go za "martwy"
        if ($age < 7200) {
            logLine("LOCK exists (age {$age}s). Exit.", $config);
            exit(0);
        }
        @unlink($lock);
    }

    if (@file_put_contents($lock, (string)getmypid()) === false) {
        logLine("Cannot create lock file: {$lock}. Exit.", $config);
        exit(1);
    }
}

function releaseLock(array $config): void {
    @unlink($config['lock_file']);
}

function pdoConnect(array $config): PDO {
    $db = $config['db'];
    $dsn = "mysql:host={$db['host']};dbname={$db['name']};charset={$db['charset']}";
    $pdo = new PDO($dsn, $db['user'], $db['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    return $pdo;
}

function httpGetJson(string $url, array $config): array {
    $retries = (int)$config['http_retries'];
    $timeout = (int)$config['http_timeout'];

    for ($attempt = 1; $attempt <= $retries; $attempt++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);

        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false) {
            logLine("HTTP attempt {$attempt}/{$retries} failed: {$err}", $config);
            sleep(2);
            continue;
        }

        $json = json_decode($raw, true);

        // Meta czasem zwraca error w JSON
        if ($code >= 400 || isset($json['error'])) {
            $errMsg = $json['error']['message'] ?? "HTTP {$code}";
            $errType = $json['error']['type'] ?? '';
            $errCode = $json['error']['code'] ?? '';
            logLine("Meta API error attempt {$attempt}/{$retries}: {$errMsg} ({$errType}/{$errCode})", $config);

            // JeĹ›li to typowy rate limit / transient â€” retry
            if ($attempt < $retries) {
                sleep(3);
                continue;
            }

            return ['__error' => true, '__raw' => $raw, '__code' => $code];
        }

        if (!is_array($json)) {
            logLine("Invalid JSON attempt {$attempt}/{$retries}. Raw: " . substr($raw, 0, 500), $config);
            sleep(2);
            continue;
        }

        return $json;
    }

    return ['__error' => true, '__raw' => null, '__code' => 0];
}

function buildInsightsUrl(array $config, string $since, string $until, ?string $after = null): string {
    $base = "https://graph.facebook.com/{$config['graph_version']}/{$config['ad_account_id']}/insights";

    $params = [
        'fields' => implode(',', $config['fields']),
        'level' => $config['level'],
        'time_increment' => (string)$config['time_increment'],
        // time_range jako JSON string
        'time_range' => json_encode(['since' => $since, 'until' => $until], JSON_UNESCAPED_SLASHES),
        'limit' => '500',
        'access_token' => $config['access_token'],
    ];

    if ($after !== null && $after !== '') {
        // cursor jest w paging->cursors->after, ale najlepsze jest uĹĽycie paging->next (peĹ‚ny URL).
        // Ten parametr zostawiamy tylko gdybyĹ› chciaĹ‚ wymuszaÄ‡; zwykle uĹĽyjemy paging->next.
        $params['after'] = $after;
    }

    return $base . '?' . http_build_query($params);
}

function upsertRows(PDO $pdo, array $config, array $rows): int {
    if (!$rows) return 0;

    $table = $config['db']['table'];

    $sql = "
        INSERT INTO {$table}
            (date, account_id, campaign_id, campaign_name, impressions, clicks, spend)
        VALUES
            (:date, :account_id, :campaign_id, :campaign_name, :impressions, :clicks, :spend)
        ON DUPLICATE KEY UPDATE
            campaign_name = VALUES(campaign_name),
            impressions   = VALUES(impressions),
            clicks        = VALUES(clicks),
            spend         = VALUES(spend),
            updated_at    = CURRENT_TIMESTAMP
    ";

    $stmt = $pdo->prepare($sql);
    $count = 0;

    $pdo->beginTransaction();
    try {
        foreach ($rows as $r) {
            $stmt->execute([
                ':date' => $r['date'],
                ':account_id' => $r['account_id'],
                ':campaign_id' => $r['campaign_id'],
                ':campaign_name' => $r['campaign_name'],
                ':impressions' => $r['impressions'],
                ':clicks' => $r['clicks'],
                ':spend' => $r['spend'],
            ]);
            $count++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    return $count;
}

/** =========================
 *  MAIN
 *  ========================= */
acquireLock($config);
logLine("Start meta_ads_sync.php", $config);

try {
    // Daty: Meta time_range jest inclusive. Pobieramy od (today - sync_days_back) do today.
    $until = (new DateTimeImmutable('today'))->format('Y-m-d');
    $since = (new DateTimeImmutable('today'))->sub(new DateInterval('P' . (int)$config['sync_days_back'] . 'D'))->format('Y-m-d');

    logLine("Sync range: {$since} -> {$until}", $config);

    $pdo = pdoConnect($config);

    $totalUpserts = 0;
    $page = 0;

    $url = buildInsightsUrl($config, $since, $until, null);

    while ($url) {
        $page++;
        $json = httpGetJson($url, $config);

        if (!empty($json['__error'])) {
            logLine("Fatal Meta API error. Code={$json['__code']}. Raw=" . substr((string)$json['__raw'], 0, 800), $config);
            break;
        }

        $data = $json['data'] ?? [];
        if (!is_array($data)) $data = [];

        $rows = [];
        foreach ($data as $item) {
            // date_start to string YYYY-MM-DD
            $date = $item['date_start'] ?? null;
            $campaignId = $item['campaign_id'] ?? null;
            $campaignName = $item['campaign_name'] ?? '';

            if (!$date || !$campaignId) {
                continue;
            }

            $rows[] = [
                'date' => $date,
                'account_id' => $config['ad_account_id'],
                'campaign_id' => (string)$campaignId,
                'campaign_name' => (string)$campaignName,
                'impressions' => (int)($item['impressions'] ?? 0),
                'clicks' => (int)($item['clicks'] ?? 0),
                'spend' => (float)($item['spend'] ?? 0),
            ];
        }

        $upserts = upsertRows($pdo, $config, $rows);
        $totalUpserts += $upserts;

        logLine("Page {$page}: received=" . count($data) . " upserted={$upserts}", $config);

        // Paginacja: najpewniejsze jest uĹĽycie paging->next (peĹ‚ny URL)
        $next = $json['paging']['next'] ?? null;
        if (is_string($next) && $next !== '') {
            $url = $next;
        } else {
            $url = null;
        }
    }

    logLine("Done. Total upserted rows: {$totalUpserts}", $config);
} catch (Throwable $e) {
    logLine("EXCEPTION: " . $e->getMessage() . " | " . $e->getFile() . ":" . $e->getLine(), $config);
    // dla crona: niech bÄ™dzie exit code 1
    releaseLock($config);
    exit(1);
}

releaseLock($config);
exit(0);




