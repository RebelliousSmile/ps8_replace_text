<?php

declare(strict_types=1);

namespace ScReplaceText\Tests\Unit\Service;

use ScReplaceText\Service\ReplaceTextConfig;

class ReplaceTextConfigTest extends AbstractServiceTestCase
{
    private ReplaceTextConfig $config;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = new ReplaceTextConfig($this->connection, $this->prefix);
    }

    // ─── getOldValue ─────────────────────────────────────────────────────────────

    public function testGetOldValueReturnsStoredValue(): void
    {
        $this->connection
            ->method('fetchOne')
            ->willReturn('bikly');

        $this->assertSame('bikly', $this->config->getOldValue());
    }

    public function testGetOldValueReturnsEmptyStringWhenNotSet(): void
    {
        $this->connection
            ->method('fetchOne')
            ->willReturn(false);

        $this->assertSame('', $this->config->getOldValue());
    }

    // ─── isConfigured ────────────────────────────────────────────────────────────

    public function testIsConfiguredReturnsTrueWhenBothValuesSet(): void
    {
        $this->connection
            ->method('fetchOne')
            ->willReturnOnConsecutiveCalls('bikly', 'kelenaya', 'Domain migration');

        $this->assertTrue($this->config->isConfigured());
    }

    public function testIsConfiguredReturnsFalseWhenOldValueMissing(): void
    {
        $this->connection
            ->method('fetchOne')
            ->willReturnOnConsecutiveCalls(false, 'kelenaya');

        $this->assertFalse($this->config->isConfigured());
    }

    public function testIsConfiguredReturnsFalseWhenNewValueMissing(): void
    {
        $this->connection
            ->method('fetchOne')
            ->willReturnOnConsecutiveCalls('bikly', false);

        $this->assertFalse($this->config->isConfigured());
    }

    // ─── Presets ─────────────────────────────────────────────────────────────────

    public function testPresetsContainsDomainPreset(): void
    {
        $this->assertArrayHasKey('domain', ReplaceTextConfig::PRESETS);
        $this->assertArrayHasKey('label', ReplaceTextConfig::PRESETS['domain']);
        $this->assertArrayHasKey('placeholder_old', ReplaceTextConfig::PRESETS['domain']);
        $this->assertArrayHasKey('placeholder_new', ReplaceTextConfig::PRESETS['domain']);
    }

    public function testPresetsContainsBrandPreset(): void
    {
        $this->assertArrayHasKey('brand', ReplaceTextConfig::PRESETS);
        $this->assertArrayHasKey('label', ReplaceTextConfig::PRESETS['brand']);
        $this->assertArrayHasKey('description', ReplaceTextConfig::PRESETS['brand']);
    }

    // ─── save ────────────────────────────────────────────────────────────────────

    public function testSaveUsesTransaction(): void
    {
        $this->connection
            ->method('fetchOne')
            ->willReturn(false); // keys don't exist yet

        $this->connection->expects($this->once())->method('beginTransaction');
        $this->connection->expects($this->once())->method('commit');
        $this->connection->expects($this->atLeast(2))->method('executeStatement');

        $this->config->save('bikly', 'kelenaya', 'Test migration');
    }

    public function testSaveRollsBackOnException(): void
    {
        $this->connection
            ->method('fetchOne')
            ->willReturn(false);

        $this->connection->method('beginTransaction');
        $this->connection->method('executeStatement')
            ->will($this->throwException(new \RuntimeException('DB error')));
        $this->connection->expects($this->once())->method('rollBack');

        $this->expectException(\RuntimeException::class);
        $this->config->save('bikly', 'kelenaya', 'Test');
    }
}
