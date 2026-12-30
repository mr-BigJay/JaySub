<?php
declare(strict_types=1);

use App\Services\ServerMonitor;
use App\View\ServerPage;
use PHPUnit\Framework\TestCase;

final class ServerMonitorTest extends TestCase
{
    public function testLatestIsPerServerAndSorted(): void
    {
        $files = [['server_id'=>4,'mtime'=>10],['server_id'=>5,'mtime'=>20],['server_id'=>4,'mtime'=>30]];
        self::assertSame([$files[2],$files[1]],ServerMonitor::latest($files));
    }

    public function testDnsMoveKeepsOriginalKeyAndCustomPort(): void
    {
        $server = ['host'=>'192.0.2.1','ssh_username'=>'admin','ssh_port'=>2222,'panel_base_url'=>'https://vpn.example.org:1234/x'];
        $s = ServerMonitor::endpoint($server,'192.0.2.2');
        self::assertSame('192.0.2.2',$s['host']);
        self::assertSame('[192.0.2.1]:2222',$s['host_alias']);
        self::assertTrue($s['require_known']);
        self::assertSame('vpn.example.org',ServerMonitor::domain($server['panel_base_url']));
    }

    public function testSamplingAndCooldown(): void
    {
        $sample = ['boot'=>'a','bytes'=>12];
        self::assertNull(ServerMonitor::delta([],$sample));
        self::assertNull(ServerMonitor::delta($sample,['boot'=>'b','bytes'=>24]));
        self::assertNull(ServerMonitor::delta($sample,['boot'=>'a','bytes'=>10]));
        self::assertSame(12,ServerMonitor::delta($sample,['boot'=>'a','bytes'=>24]));
        $now = 1800000000;
        self::assertTrue(ServerMonitor::due($now+21*86400,0,$now));
        self::assertFalse(ServerMonitor::due($now+22*86400,0,$now));
        self::assertFalse(ServerMonitor::due($now+3600,$now-86400,$now));
    }

    public function testViewEscapesNamesAndDoesNotReturnSecrets(): void
    {
        $p = [['id'=>123456,'name'=>'<img>','base_url'=>'https://example.org']];
        $html = ServerPage::render($p,[],'token');
        self::assertStringContainsString('value="root"',$html);
        self::assertStringContainsString('value="22"',$html);
        self::assertStringNotContainsString('<img>',$html);
        $html = ServerPage::render($p,[['vpn_panel_id'=>123456,'ssh_secret_encrypted'=>'secret-value','is_active'=>1]],'token');
        self::assertStringNotContainsString('secret-value',$html);
    }
}
