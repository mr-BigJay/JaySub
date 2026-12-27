<?php
declare(strict_types=1);

use App\Services\MigrationSwitch;
use App\Services\MigrationJobStore;
use App\View\ServerPage;
use PHPUnit\Framework\TestCase;

final class MigrationSwitchTest extends TestCase
{
    public function testRejectSourceAndAdditionalAddresses(): void
    {
        $source=['host'=>'192.0.2.1','current'=>'192.0.2.2','addresses'=>'192.0.2.3/24,2001:db8::1/64'];
        foreach (['192.0.2.1','192.0.2.2','192.0.2.3','2001:db8::1'] as $ip) {
            self::assertTrue(MigrationSwitch::sameMachine($source,$ip));
        }
        self::assertFalse(MigrationSwitch::sameMachine($source,'192.0.2.4'));
    }

    public function testDetectSourceChangeWithoutBlockingBackupTimestamp(): void
    {
        $src=['id'=>1,'vpn_panel_id'=>9,'host'=>'192.0.2.2','ssh_port'=>22,'ssh_secret_encrypted'=>'first'];
        $version=MigrationSwitch::revision($src);
        self::assertSame($version,MigrationSwitch::revision($src+['last_backup_at'=>'today']));
        foreach (['vpn_panel_id'=>10,'ssh_port'=>2200,'ssh_secret_encrypted'=>'next','panel_base_url'=>'https://new.example.org'] as $key=>$value) {
            self::assertNotSame($version,MigrationSwitch::revision(array_replace($src,[$key=>$value])));
        }
    }

    public function testStatusHandlesUnconfiguredPanels(): void
    {
        $html=ServerPage::render([['id'=>1987654,'name'=>'<Bell>','base_url'=>'https://bell.example.org']],[],'csrf',true);
        self::assertStringContainsString('cert-grid',$html);
        self::assertStringContainsString('&lt;Bell&gt;',$html);
        self::assertStringContainsString('نیاز به بررسی',$html);
        self::assertStringContainsString('/admin/servers#server-1987654',$html);
    }
}
