<?php

declare(strict_types=1);

namespace ScReplaceText\Tests\Unit\Service;

use ScReplaceText\Service\ReplaceTextService;

class ReplaceTextServiceTest extends AbstractServiceTestCase
{
    private ReplaceTextService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new ReplaceTextService($this->connection, $this->prefix);
    }

    // ─── preview – validation guards ─────────────────────────────────────────────

    public function testPreviewReturnsErrorWhenOldValueEmpty(): void
    {
        $result = $this->service->preview('', 'newvalue');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('required', $result['error']);
    }

    public function testPreviewReturnsErrorWhenNewValueEmpty(): void
    {
        $result = $this->service->preview('oldvalue', '');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('required', $result['error']);
    }

    public function testPreviewReturnsErrorWhenOldEqualsNew(): void
    {
        $result = $this->service->preview('bikly', 'Bikly');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('identical', $result['error']);
    }

    // ─── preview – discovery & UNION query ──────────────────────────────────────

    public function testPreviewBuildsUnionQuery(): void
    {
        $this->connection
            ->method('fetchAllAssociative')
            ->willReturnCallback(function (string $sql, array $params = []) {
                if (stripos($sql, 'information_schema') !== false && stripos($sql, 'COLUMN_KEY') === false) {
                    return [
                        ['TABLE_NAME' => 'ps_cms_lang', 'COLUMN_NAME' => 'content'],
                        ['TABLE_NAME' => 'ps_cms_lang', 'COLUMN_NAME' => 'meta_title'],
                    ];
                }
                if (stripos($sql, 'UNION ALL') !== false || stripos($sql, 'UNION') !== false) {
                    return [
                        ['tbl' => 'ps_cms_lang', 'col' => 'content', 'cnt' => '3'],
                        ['tbl' => 'ps_cms_lang', 'col' => 'meta_title', 'cnt' => '0'],
                    ];
                }

                return [
                    ['content' => 'Welcome to bikly shop'],
                ];
            });

        $result = $this->service->preview('bikly', 'kelenaya');

        $this->assertTrue($result['success']);
        $this->assertSame(2, $result['changes']['columns_scanned']);
        $this->assertSame(1, $result['changes']['columns_with_matches']);
        $this->assertSame(3, $result['changes']['total_rows_affected']);
        $this->assertCount(1, $result['steps']);
        $this->assertSame('cms_lang', $result['steps'][0]['table']);
    }

    public function testPreviewReturnsSamples(): void
    {
        // 2 columns so the UNION ALL query has 2 SELECT parts
        $this->connection
            ->method('fetchAllAssociative')
            ->willReturnCallback(function (string $sql, array $params = []) {
                if (stripos($sql, 'information_schema') !== false && stripos($sql, 'COLUMN_KEY') === false) {
                    return [
                        ['TABLE_NAME' => 'ps_cms_lang', 'COLUMN_NAME' => 'content'],
                        ['TABLE_NAME' => 'ps_cms_lang', 'COLUMN_NAME' => 'meta_title'],
                    ];
                }
                // Count query (UNION ALL or single SELECT with tbl/col/cnt)
                if (stripos($sql, 'tbl') !== false && stripos($sql, 'cnt') !== false) {
                    return [
                        ['tbl' => 'ps_cms_lang', 'col' => 'content', 'cnt' => '1'],
                        ['tbl' => 'ps_cms_lang', 'col' => 'meta_title', 'cnt' => '0'],
                    ];
                }
                // Sample rows query for 'content' column
                if (stripos($sql, 'SELECT `content`') !== false) {
                    return [['content' => 'Welcome to bikly shop']];
                }

                return [];
            });

        $result = $this->service->preview('bikly', 'kelenaya');

        $this->assertTrue($result['success']);
        $this->assertNotEmpty($result['samples']);
        $this->assertSame('cms_lang', $result['samples'][0]['table']);
        $this->assertStringContainsString('bikly', $result['samples'][0]['before']);
        $this->assertStringContainsString('kelenaya', $result['samples'][0]['after']);
    }

    // ─── apply – validation guards ───────────────────────────────────────────────

    public function testApplyReturnsErrorWhenOldValueEmpty(): void
    {
        $result = $this->service->apply('', 'newvalue');

        $this->assertFalse($result['success']);
    }

    public function testApplyReturnsErrorWhenOldEqualsNew(): void
    {
        $result = $this->service->apply('bikly', 'BIKLY');

        $this->assertFalse($result['success']);
    }

    // ─── apply – no columns → no transaction ─────────────────────────────────────

    public function testApplyWithNoColumnsDoesNotBeginTransaction(): void
    {
        $this->connection
            ->method('fetchAllAssociative')
            ->willReturnCallback(function (string $sql) {
                if (stripos($sql, 'information_schema') !== false) {
                    return [];
                }

                return [];
            });

        $this->connection->expects($this->never())->method('beginTransaction');

        $result = $this->service->apply('bikly', 'kelenaya');

        $this->assertTrue($result['success']);
        $this->assertSame(0, $result['rows_updated']);
    }

    // ─── apply – transaction rollback on exception ────────────────────────────────

    public function testApplyRollsBackOnException(): void
    {
        $this->connection
            ->method('fetchOne')
            ->willReturnCallback(function (string $sql) {
                if (stripos($sql, 'COLUMN_KEY') !== false) {
                    return 'id_content';
                }

                return false;
            });

        $this->connection
            ->method('fetchAllAssociative')
            ->willReturnCallback(function (string $sql) {
                if (stripos($sql, 'information_schema') !== false) {
                    return [['TABLE_NAME' => 'ps_cms_lang', 'COLUMN_NAME' => 'content']];
                }

                return [['id_content' => 1, 'content' => 'welcome to bikly']];
            });

        $this->connection->method('beginTransaction');
        $this->connection->method('executeStatement')
            ->will($this->throwException(new \RuntimeException('DB error')));
        $this->connection->expects($this->once())->method('rollBack');

        $result = $this->service->apply('bikly', 'kelenaya');

        $this->assertFalse($result['success']);
        $this->assertSame('DB error', $result['error']);
    }

    // ─── apply – serialized values are skipped ────────────────────────────────────

    public function testApplySkipsSerializedValues(): void
    {
        $serialized = 'a:1:{s:4:"name";s:5:"bikly";}';

        $this->connection
            ->method('fetchOne')
            ->willReturnCallback(function (string $sql) {
                if (stripos($sql, 'COLUMN_KEY') !== false) {
                    return 'id_val';
                }

                return false;
            });

        $this->connection
            ->method('fetchAllAssociative')
            ->willReturnCallback(function (string $sql) use ($serialized) {
                if (stripos($sql, 'information_schema') !== false) {
                    return [['TABLE_NAME' => 'ps_configuration', 'COLUMN_NAME' => 'value']];
                }

                return [['id_val' => 1, 'value' => $serialized, 'name' => 'MY_MODULE_SETTING']];
            });

        $this->connection->method('beginTransaction');
        $this->connection->method('commit');
        $this->connection->expects($this->never())->method('executeStatement');

        $result = $this->service->apply('bikly', 'kelenaya');

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['rows_skipped_serialized']);
    }

    // ─── apply – PS_ config keys are skipped ────────────────────────────────────

    public function testApplySkipsPsConfigKeys(): void
    {
        $this->connection
            ->method('fetchOne')
            ->willReturnCallback(function (string $sql) {
                if (stripos($sql, 'COLUMN_KEY') !== false) {
                    return 'id_configuration';
                }

                return false;
            });

        $this->connection
            ->method('fetchAllAssociative')
            ->willReturnCallback(function (string $sql) {
                if (stripos($sql, 'information_schema') !== false) {
                    return [['TABLE_NAME' => 'ps_configuration', 'COLUMN_NAME' => 'value']];
                }

                return [['id_configuration' => 1, 'value' => 'bikly.fr', 'name' => 'PS_SHOP_DOMAIN']];
            });

        $this->connection->method('beginTransaction');
        $this->connection->method('commit');
        $this->connection->expects($this->never())->method('executeStatement');

        $result = $this->service->apply('bikly', 'kelenaya');

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['rows_skipped_ps_config']);
    }

    // ─── apply – backup schema ───────────────────────────────────────────────────

    public function testApplyInsertsBackupRow(): void
    {
        $capturedInsertSql = '';
        $capturedInsertParams = [];

        $this->connection
            ->method('fetchOne')
            ->willReturnCallback(function (string $sql) {
                if (stripos($sql, 'COLUMN_KEY') !== false) {
                    return 'id_cms_lang';
                }

                return false;
            });

        $this->connection
            ->method('fetchAllAssociative')
            ->willReturnCallback(function (string $sql) {
                if (stripos($sql, 'information_schema') !== false) {
                    return [['TABLE_NAME' => 'ps_cms_lang', 'COLUMN_NAME' => 'content']];
                }

                return [['id_cms_lang' => 1, 'content' => 'welcome to bikly shop']];
            });

        $this->connection->method('beginTransaction');
        $this->connection->method('commit');
        $this->connection
            ->method('executeStatement')
            ->willReturnCallback(function (string $sql, array $params = []) use (&$capturedInsertSql, &$capturedInsertParams) {
                if (stripos($sql, 'INSERT INTO') !== false) {
                    $capturedInsertSql = $sql;
                    $capturedInsertParams = $params;
                }
            });

        $result = $this->service->apply('bikly', 'kelenaya', 'Test migration');

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['rows_updated']);
        $this->assertStringContainsString('sc_replace_text_backup', $capturedInsertSql);
        $this->assertStringContainsString('operation_id', $capturedInsertSql);
        $this->assertStringContainsString('operation_label', $capturedInsertSql);
        $this->assertContains('Test migration', $capturedInsertParams);
        $this->assertContains('welcome to bikly shop', $capturedInsertParams); // old_value
        $this->assertContains('welcome to kelenaya shop', $capturedInsertParams); // new_value
    }

    // ─── apply – pagination ─────────────────────────────────────────────────────

    public function testApplyPaginatesBatches(): void
    {
        $batchSize = 500;
        $callCount = 0;

        $this->connection
            ->method('fetchOne')
            ->willReturnCallback(function (string $sql) {
                if (stripos($sql, 'COLUMN_KEY') !== false) {
                    return 'id_cms_lang';
                }

                return false;
            });

        $this->connection
            ->method('fetchAllAssociative')
            ->willReturnCallback(function (string $sql) use ($batchSize, &$callCount) {
                if (stripos($sql, 'information_schema') !== false) {
                    return [['TABLE_NAME' => 'ps_cms_lang', 'COLUMN_NAME' => 'content']];
                }
                $callCount++;
                if ($callCount === 1) {
                    return array_fill(0, $batchSize, ['id_cms_lang' => 1, 'content' => 'no match here']);
                }

                return [];
            });

        $this->connection->method('beginTransaction');
        $this->connection->method('commit');

        $result = $this->service->apply('bikly', 'kelenaya');

        $this->assertTrue($result['success']);
        $this->assertGreaterThanOrEqual(2, $callCount);
    }

    // ─── replacePreservingCase ───────────────────────────────────────────────────

    public function testReplacePreservingCaseLowercase(): void
    {
        $result = $this->service->replacePreservingCase('welcome to bikly shop', 'bikly', 'kelenaya');
        $this->assertSame('welcome to kelenaya shop', $result);
    }

    public function testReplacePreservingCaseTitleCase(): void
    {
        $result = $this->service->replacePreservingCase('Welcome to Bikly Shop', 'bikly', 'kelenaya');
        $this->assertSame('Welcome to Kelenaya Shop', $result);
    }

    public function testReplacePreservingCaseUppercase(): void
    {
        $result = $this->service->replacePreservingCase('WELCOME TO BIKLY SHOP', 'bikly', 'kelenaya');
        $this->assertSame('WELCOME TO KELENAYA SHOP', $result);
    }

    public function testReplacePreservingCaseNoDoubleReplacement(): void
    {
        // old="bike", new="mybike" — "mybike" contains "bike" as a suffix.
        // A naive 3-pass str_replace would cascade: "bike" → "mybike" → "mymybike"
        $result = $this->service->replacePreservingCase('buy bike here', 'bike', 'mybike');
        $this->assertSame('buy mybike here', $result);

        $result = $this->service->replacePreservingCase('Buy Bike Here', 'bike', 'mybike');
        $this->assertSame('Buy Mybike Here', $result);
    }

    // ─── escapeLikeTerm ─────────────────────────────────────────────────────────

    public function testLikeTermEscaping(): void
    {
        $this->assertSame('hello\\\\world', $this->service->escapeLikeTerm('hello\\world'));
        $this->assertSame('50\\%off', $this->service->escapeLikeTerm('50%off'));
        $this->assertSame('some\\_value', $this->service->escapeLikeTerm('some_value'));
    }

    // ─── assertValidSqlIdentifier ────────────────────────────────────────────────

    public function testAssertValidSqlIdentifierRejectsInvalidNames(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->service->assertValidSqlIdentifier('table`; DROP TABLE users; --');
    }

    public function testAssertValidSqlIdentifierAcceptsValidNames(): void
    {
        $this->service->assertValidSqlIdentifier('ps_cms_lang');
        $this->service->assertValidSqlIdentifier('content');
        $this->service->assertValidSqlIdentifier('id_product');
        $this->assertTrue(true); // reached here = no exception
    }

    // ─── discoverColumns – exclusions ────────────────────────────────────────────

    public function testDiscoverColumnsExcludesProductLangLinkRewrite(): void
    {
        $this->connection
            ->method('fetchAllAssociative')
            ->willReturnCallback(function (string $sql) {
                if (stripos($sql, 'information_schema') !== false) {
                    return [
                        ['TABLE_NAME' => 'ps_product_lang', 'COLUMN_NAME' => 'link_rewrite'],
                        ['TABLE_NAME' => 'ps_product_lang', 'COLUMN_NAME' => 'name'],
                    ];
                }

                return [];
            });

        $columns = $this->service->discoverColumns();

        // link_rewrite must be excluded
        $columnNames = array_column($columns, 1);
        $this->assertNotContains('link_rewrite', $columnNames);
        $this->assertContains('name', $columnNames);
    }

    public function testDiscoverColumnsExcludesPiiTables(): void
    {
        $capturedSql = '';
        $this->connection
            ->method('fetchAllAssociative')
            ->willReturnCallback(function (string $sql) use (&$capturedSql) {
                if (stripos($sql, 'information_schema') !== false) {
                    $capturedSql = $sql;

                    return [
                        ['TABLE_NAME' => 'ps_customer', 'COLUMN_NAME' => 'firstname'],
                        ['TABLE_NAME' => 'ps_cms_lang', 'COLUMN_NAME' => 'content'],
                    ];
                }

                return [];
            });

        $columns = $this->service->discoverColumns();

        // customer table must be excluded by PHP-level check
        $tableNames = array_column($columns, 0);
        $this->assertNotContains('ps_customer', $tableNames);
        $this->assertContains('ps_cms_lang', $tableNames);
    }

    public function testDiscoverColumnsExcludesViews(): void
    {
        $capturedSql = '';
        $this->connection
            ->method('fetchAllAssociative')
            ->willReturnCallback(function (string $sql) use (&$capturedSql) {
                if (stripos($sql, 'information_schema') !== false) {
                    $capturedSql = $sql;

                    return [];
                }

                return [];
            });

        $this->service->discoverColumns();

        $this->assertStringContainsString("TABLE_TYPE = 'BASE TABLE'", $capturedSql);
    }

    public function testDiscoverColumnsSkipsInvalidIdentifiers(): void
    {
        $this->connection
            ->method('fetchAllAssociative')
            ->willReturnCallback(function (string $sql) {
                if (stripos($sql, 'information_schema') !== false) {
                    return [
                        ['TABLE_NAME' => 'ps_cms_lang', 'COLUMN_NAME' => 'content'],
                        ['TABLE_NAME' => 'ps_evil`table', 'COLUMN_NAME' => 'col'],
                    ];
                }

                return [];
            });

        $columns = $this->service->discoverColumns();

        $tableNames = array_column($columns, 0);
        $this->assertContains('ps_cms_lang', $tableNames);
        $this->assertNotContains('ps_evil`table', $tableNames);
    }

    // ─── extractExcerpt ─────────────────────────────────────────────────────────

    public function testExtractExcerptIsCenteredOnMatch(): void
    {
        $longText = str_repeat('a', 100) . 'bikly' . str_repeat('b', 200);
        $excerpt = $this->service->extractExcerpt($longText, 'bikly');

        $this->assertStringContainsString('bikly', $excerpt);
        $this->assertLessThanOrEqual(200, strlen($excerpt));
    }

    // ─── getBackupOperations ─────────────────────────────────────────────────────

    public function testGetBackupOperationsReturnsEmptyWhenNoTable(): void
    {
        $this->connection
            ->method('fetchOne')
            ->willReturn('0'); // table doesn't exist

        $operations = $this->service->getBackupOperations();

        $this->assertSame([], $operations);
    }

    public function testGetBackupOperationsReturnsList(): void
    {
        $this->connection
            ->method('fetchOne')
            ->willReturn('1'); // table exists

        $this->connection
            ->method('fetchAllAssociative')
            ->willReturn([
                [
                    'operation_id' => 'abc123',
                    'operation_label' => 'Test migration',
                    'created_at' => '2025-01-01 12:00:00',
                    'rows' => '42',
                ],
            ]);

        $operations = $this->service->getBackupOperations();

        $this->assertCount(1, $operations);
        $this->assertSame('abc123', $operations[0]['operation_id']);
        $this->assertSame('Test migration', $operations[0]['operation_label']);
        $this->assertSame(42, $operations[0]['rows']);
    }

    // ─── getRestoreEstimate ──────────────────────────────────────────────────────

    public function testGetRestoreEstimateReturnsZeroWhenNoTable(): void
    {
        $this->connection
            ->method('fetchOne')
            ->willReturn('0');

        $this->assertSame(0, $this->service->getRestoreEstimate('abc123'));
    }

    public function testGetRestoreEstimateReturnsCount(): void
    {
        $this->connection
            ->method('fetchOne')
            ->willReturnOnConsecutiveCalls('1', '150');

        $this->assertSame(150, $this->service->getRestoreEstimate('abc123'));
    }

    // ─── restoreOperation ────────────────────────────────────────────────────────

    public function testRestoreOperationReturnsErrorWhenNoTable(): void
    {
        $this->connection
            ->method('fetchOne')
            ->willReturn('0');

        $result = $this->service->restoreOperation('abc123');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('No backup', $result['error']);
    }

    public function testRestoreOperationReturnsErrorWhenOperationNotFound(): void
    {
        $this->connection
            ->method('fetchOne')
            ->willReturn('1'); // table exists

        $this->connection
            ->method('fetchAllAssociative')
            ->willReturn([]); // no entries

        $result = $this->service->restoreOperation('abc123');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('not found', $result['error']);
    }

    public function testRestoreOperationRestoresRows(): void
    {
        $this->connection
            ->method('fetchOne')
            ->willReturn('1'); // table exists

        $this->connection
            ->method('fetchAllAssociative')
            ->willReturn([
                [
                    'operation_id' => 'abc123',
                    'table_name' => 'cms_lang',
                    'column_name' => 'content',
                    'pk_column' => 'id_cms_lang',
                    'pk_value' => '1',
                    'old_value' => 'original content',
                    'new_value' => 'replaced content',
                ],
            ]);

        $this->connection->method('beginTransaction');
        $this->connection->method('commit');
        $this->connection->expects($this->atLeast(2))->method('executeStatement'); // UPDATE + DELETE

        $result = $this->service->restoreOperation('abc123');

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['rows_restored']);
        $this->assertSame(0, $result['rows_skipped']);
    }

    public function testRestoreOperationRollsBackOnException(): void
    {
        $this->connection
            ->method('fetchOne')
            ->willReturn('1');

        $this->connection
            ->method('fetchAllAssociative')
            ->willReturn([
                [
                    'operation_id' => 'abc123',
                    'table_name' => 'cms_lang',
                    'column_name' => 'content',
                    'pk_column' => 'id_cms_lang',
                    'pk_value' => '1',
                    'old_value' => 'original content',
                    'new_value' => 'replaced content',
                ],
            ]);

        $this->connection->method('beginTransaction');
        $this->connection->method('executeStatement')
            ->will($this->throwException(new \RuntimeException('DB error')));
        $this->connection->expects($this->once())->method('rollBack');

        $result = $this->service->restoreOperation('abc123');

        $this->assertFalse($result['success']);
        $this->assertSame('DB error', $result['error']);
    }

    // ─── deleteOperation ─────────────────────────────────────────────────────────

    public function testDeleteOperationDoesNothingWhenNoTable(): void
    {
        $this->connection
            ->method('fetchOne')
            ->willReturn('0');

        $this->connection->expects($this->never())->method('executeStatement');

        $this->service->deleteOperation('abc123');
    }

    public function testDeleteOperationExecutesDelete(): void
    {
        $this->connection
            ->method('fetchOne')
            ->willReturn('1');

        $capturedSql = '';
        $this->connection
            ->method('executeStatement')
            ->willReturnCallback(function (string $sql) use (&$capturedSql) {
                $capturedSql = $sql;
            });

        $this->service->deleteOperation('abc123');

        $this->assertStringContainsString('DELETE', $capturedSql);
        $this->assertStringContainsString('sc_replace_text_backup', $capturedSql);
    }

    // ─── LOWER() in LIKE queries ─────────────────────────────────────────────────

    public function testLikeIsCaseInsensitiveViaLower(): void
    {
        $capturedUnionSql = '';

        $this->connection
            ->method('fetchAllAssociative')
            ->willReturnCallback(function (string $sql) use (&$capturedUnionSql) {
                if (stripos($sql, 'information_schema') !== false) {
                    return [['TABLE_NAME' => 'ps_cms_lang', 'COLUMN_NAME' => 'content']];
                }
                if (stripos($sql, 'LOWER') !== false) {
                    $capturedUnionSql = $sql;

                    return [['tbl' => 'ps_cms_lang', 'col' => 'content', 'cnt' => '0']];
                }

                return [];
            });

        $this->service->preview('bikly', 'kelenaya');

        $this->assertStringContainsString('LOWER', $capturedUnionSql);
    }

    // ─── excluded tables in SQL ──────────────────────────────────────────────────

    public function testExcludedTablesAreInDiscoverySql(): void
    {
        $capturedSql = '';

        $this->connection
            ->method('fetchAllAssociative')
            ->willReturnCallback(function (string $sql) use (&$capturedSql) {
                if (stripos($sql, 'information_schema') !== false) {
                    $capturedSql = $sql;

                    return [];
                }

                return [];
            });

        $this->service->discoverColumns();

        $this->assertStringContainsString('orders', $capturedSql);
        $this->assertStringContainsString('customer', $capturedSql);
    }
}
