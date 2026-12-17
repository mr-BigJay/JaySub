<?php
declare(strict_types=1);

// CLI only: optional online index and read-only performance measurements.
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__).'/vendor/autoload.php';
$config=require dirname(__DIR__).'/config/config.php';
date_default_timezone_set($config['app']['timezone'] ?? 'Asia/Tehran');
\App\Core\Database::init($config['database']);
$pdo=\App\Core\Database::pdo();
echo "DATABASE: ".$pdo->getAttribute(PDO::ATTR_SERVER_VERSION).PHP_EOL;
$indexes=$pdo->query("SHOW INDEX FROM traffic_snapshots")->fetchAll();
$hasTimeIndex=false;
foreach ($indexes as $index) {
    if ((int)$index['Seq_in_index']===1 && $index['Column_name']==='recorded_at') $hasTimeIndex=true;
}
echo "TIME INDEX: ".($hasTimeIndex?'present':'missing').PHP_EOL;
if (in_array('--add-index',$argv,true) && !$hasTimeIndex) {
    $pdo->exec('SET SESSION lock_wait_timeout=5');
    try {
        $pdo->exec('ALTER TABLE traffic_snapshots ADD INDEX idx_snapshots_recorded_at (recorded_at), ALGORITHM=INPLACE, LOCK=NONE');
        echo "ONLINE INDEX: created".PHP_EOL;
    } catch (Throwable $e) {
        fwrite(STDERR,"ONLINE INDEX: not created; no blocking fallback used: ".$e->getMessage().PHP_EOL);
        exit(2);
    }
}
$meta=$pdo->query("SELECT TABLE_ROWS, DATA_LENGTH, INDEX_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='traffic_snapshots'")->fetch();
echo "SNAPSHOTS (estimated): ".json_encode($meta).PHP_EOL;
function measured(string $label, callable $fn): mixed {
    $start=hrtime(true);
    $value=$fn();
    printf("%s: %.1f ms\n",$label,(hrtime(true)-$start)/1e6);
    return $value;
}
$summary=measured('SUMMARY',static fn()=>\App\Services\DashboardService::adminSummary());
if (!in_array('--summary-only',$argv,true)) {
    measured('PERIODS (uncached)',static fn()=>\App\Services\DashboardService::trafficPeriods());
    measured('CHART (uncached)',static fn()=>\App\Services\DashboardService::trafficChartLastDays(7));
}
echo "PEAK PHP MEMORY: ".round(memory_get_peak_usage(true)/1048576,1)." MiB\n";
