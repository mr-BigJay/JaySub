<?php
declare(strict_types=1);

use App\Services\PanelHostKey;
use PHPUnit\Framework\TestCase;

final class PanelHostKeyTest extends TestCase
{
    public function testApprovalBoundToTargetAndKey(): void
    {
        $args = [7,'bell.example.org','192.0.2.1',22,'SHA256:one','known'];
        $expected = PanelHostKey::token(...$args);
        foreach ([8,'other.example.org','192.0.2.2',2022,'SHA256:two','new'] as $i=>$value) {
            $changed = $args;
            $changed[$i] = $value;
            self::assertNotSame($expected,PanelHostKey::token(...$changed));
        }
    }

    public function testPinsSeparatePanels(): void
    {
        self::assertNotSame(PanelHostKey::pin('/tmp',7),PanelHostKey::pin('/tmp',8));
    }

    public function testEd25519FingerprintAndMalformedInput(): void
    {
        $wire = pack('N',11).'ssh-ed25519'.pack('N',32).str_repeat('x',32);
        self::assertSame('SHA256:'.rtrim(base64_encode(hash('sha256',$wire,true)),'='),PanelHostKey::fingerprint(base64_encode($wire)));
        $this->expectException(RuntimeException::class);
        PanelHostKey::fingerprint('invalid');
    }
}
