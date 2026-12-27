<?php
declare(strict_types=1);

use App\Core\Encryption;
use App\Services\DashboardService;
use App\Services\ServerMonitor;

if (PHP_SAPI !== 'cli') exit(1);
$config = require dirname(__DIR__).'/src/bootstrap.php';
session_write_close();
$enc = new Encryption($config['security']['encryption_key']);
$failed = 0;
foreach (DashboardService::allPanels() as $p) {
    $id = (int)$p['id'];
    try {
        ServerMonitor::check($id,$config,$enc,true);
    } catch (Throwable $e) {
        fwrite(STDERR,"Server check failed: $id\n");
        $failed++;
    }
}
exit($failed ? 1 : 0);
