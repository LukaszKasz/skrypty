<?php
declare(strict_types=1);

date_default_timezone_set('Europe/Warsaw');

$config = [
    'db' => [
        'host' => 'c5361.lh.pl',
        'name' => 'lkasztel_medmelook',
        'user' => 'lkasztel_medmelook',
        'pass' => 'Olunia240120)^',
        'charset' => 'utf8mb4',
    ],
    'lock_file' => '/tmp/presta_stany_sync.lock',
    'log_file'  => '/home/lkasztel/presta_stany_sync.log',
];

function logLine(string $msg, array $config): void
{
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
    file_put_contents($config['log_file'], $line, FILE_APPEND);
}

function acquireLock(array $config): void
{
    $lock = $config['lock_file'];

    if (file_exists($lock)) {
        $age = time() - (int) @filemtime($lock);
        if ($age < 7200) {
            logLine("LOCK exists (age {$age}s). Exit.", $config);
            exit(0);
        }

        @unlink($lock);
    }

    if (@file_put_contents($lock, (string) getmypid()) === false) {
        logLine("Cannot create lock file: {$lock}. Exit.", $config);
        exit(1);
    }
}

function releaseLock(array $config): void
{
    @unlink($config['lock_file']);
}

function pdoConnect(array $config): PDO
{
    $db = $config['db'];
    $dsn = "mysql:host={$db['host']};dbname={$db['name']};charset={$db['charset']}";

    return new PDO($dsn, $db['user'], $db['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

function fetchProductsToSync(PDO $pdo): array
{
    $sql = <<<SQL
SELECT
    po.id_product_outlet,
    COALESCE(SUM(sm.ilosc), 0) AS ilosc_magazynowa,
    MAX(COALESCE(ps.active, 0)) AS active
FROM lkasztel_medmelook.a_produkty_outlet po
LEFT JOIN lkasztel_medmelook.a_stany_magazynowe sm
    ON sm.id_product = po.id_product
   AND sm.id_product_attribute = po.id_product_attribute
   AND sm.odcien = po.odcien
LEFT JOIN lkasztel_medmelook.ps_product ps
    ON ps.id_product = po.id_product_outlet
WHERE po.id_product_outlet IS NOT NULL
  AND po.id_product_outlet > 0
  AND (po.is_deleted IS NULL OR po.is_deleted <> 1)
GROUP BY po.id_product_outlet
SQL;

    return $pdo->query($sql)->fetchAll();
}

function splitProductIdsByTargetState(array $products): array
{
    $activate = [];
    $deactivate = [];

    foreach ($products as $product) {
        $idProduct = (int) ($product['id_product_outlet'] ?? 0);
        $stock = (int) ($product['ilosc_magazynowa'] ?? 0);
        $active = (int) ($product['active'] ?? 0);

        if ($idProduct <= 0) {
            continue;
        }

        if ($stock > 0 && $active === 0) {
            $activate[] = $idProduct;
        } elseif ($stock <= 0 && $active === 1) {
            $deactivate[] = $idProduct;
        }
    }

    return [
        'activate' => array_values(array_unique($activate)),
        'deactivate' => array_values(array_unique($deactivate)),
    ];
}

function updateActive(PDO $pdo, array $ids, int $activeValue): int
{
    if ($ids === []) {
        return 0;
    }

    $affected = 0;
    $chunks = array_chunk($ids, 500);

    foreach ($chunks as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '?'));

        $sqlProduct = "UPDATE lkasztel_medmelook.ps_product SET active = ? WHERE id_product IN ({$placeholders})";
        $stmtProduct = $pdo->prepare($sqlProduct);
        $stmtProduct->execute(array_merge([$activeValue], $chunk));
        $affected += $stmtProduct->rowCount();

        $sqlShop = "UPDATE lkasztel_medmelook.ps_product_shop SET active = ? WHERE id_product IN ({$placeholders})";
        $stmtShop = $pdo->prepare($sqlShop);
        $stmtShop->execute(array_merge([$activeValue], $chunk));
    }

    return $affected;
}

acquireLock($config);
logLine('Start presta_stany_sync.php', $config);

try {
    $pdo = pdoConnect($config);
    $products = fetchProductsToSync($pdo);
    $syncPlan = splitProductIdsByTargetState($products);

    logLine(
        'Fetched products=' . count($products)
        . ' activate=' . count($syncPlan['activate'])
        . ' deactivate=' . count($syncPlan['deactivate']),
        $config
    );

    if ($syncPlan['activate'] === [] && $syncPlan['deactivate'] === []) {
        logLine('No changes needed.', $config);
        releaseLock($config);
        exit(0);
    }

    $pdo->beginTransaction();

    try {
        $activated = updateActive($pdo, $syncPlan['activate'], 1);
        $deactivated = updateActive($pdo, $syncPlan['deactivate'], 0);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    logLine("Done. Activated={$activated} Deactivated={$deactivated}", $config);
} catch (Throwable $e) {
    logLine('EXCEPTION: ' . $e->getMessage() . ' | ' . $e->getFile() . ':' . $e->getLine(), $config);
    releaseLock($config);
    exit(1);
}

releaseLock($config);
exit(0);
