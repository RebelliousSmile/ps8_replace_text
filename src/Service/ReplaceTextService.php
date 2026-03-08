<?php
/**
 * SC Replace Text - PrestaShop 8 Module
 *
 * @author    Scriptami
 * @copyright Scriptami
 * @license   Academic Free License version 3.0
 */

declare(strict_types=1);

namespace ScReplaceText\Service;

use Doctrine\DBAL\Connection;

/**
 * Generic find-and-replace service for all text columns in the database.
 *
 * Discovers text columns dynamically via information_schema for full coverage
 * of third-party module tables.
 *
 * Security guarantees:
 *   - All user-supplied values (search terms, replacements) are passed as bound parameters.
 *   - All table/column identifiers from information_schema are validated against
 *     [a-zA-Z0-9_] before being concatenated into SQL (assertValidSqlIdentifier).
 *   - All identifiers read back from the backup table are validated the same way.
 */
class ReplaceTextService
{
    private const BATCH_SIZE = 500;

    /**
     * Maximum number of SELECT … UNION ALL members per round-trip.
     * Keeps the generated SQL statement under ~64 KB and avoids MySQL
     * "too many tables" limitations.
     */
    private const UNION_BATCH_SIZE = 100;

    private const BACKUP_TABLE = 'sc_replace_text_backup';

    /**
     * Tables excluded for PII, financial, or technical reasons.
     * Also injected into the discovery SQL as a REGEXP to avoid fetching
     * useless metadata rows from information_schema.
     *
     * @var array<string>
     */
    private const EXCLUDED_TABLES = [
        // Level 1 – Financial & transactional
        'orders', 'order_detail', 'order_payment', 'order_invoice',
        'order_slip', 'order_return', 'order_history', 'order_message',
        // Level 2 – PII
        'customer', 'customer_group', 'employee', 'guest',
        'address', 'customer_message', 'customer_message_sync_imap',
        // Level 3 – Logs & stats (do not alter historical data)
        'log', 'statssearch', 'pagenotfound', 'connections',
        'connections_source', 'connections_page', 'tracker', 'request_sql',
        'referrer', 'referrer_shop',
        // Level 5 – Search index (rebuilt automatically by PrestaShop on reindex)
        'search_word', 'search_index',
        // Level 6 – Module internal tables (must never be altered)
        'sc_replace_text_backup',
        // Level 4 – Shipping/payment technical config
        'delivery', 'range_price', 'range_weight', 'zone',
    ];

    /**
     * Individual (table, column) pairs excluded post-discovery.
     *
     * @var array<array{0: string, 1: string}>
     */
    private const EXCLUDED_PAIRS = [
        ['product_lang', 'link_rewrite'],  // SEO slug – never touch
    ];

    public function __construct(
        private Connection $connection,
        private string $prefix
    ) {
    }

    // ─── Preview ─────────────────────────────────────────────────────────────────

    /**
     * Dry-run: find all occurrences of $oldValue without modifying data.
     *
     * @return array<string, mixed>
     */
    public function preview(string $oldValue, string $newValue): array
    {
        if ($oldValue === '' || $newValue === '') {
            return ['success' => false, 'error' => 'Old value and new value are required.'];
        }

        if (mb_strtolower($oldValue) === mb_strtolower($newValue)) {
            return ['success' => false, 'error' => 'Old value and new value are identical.'];
        }

        $columns = $this->discoverColumns();
        $escapedTerm = $this->escapeLikeTerm($oldValue);

        $steps = [];
        $samples = [];
        $totalRows = 0;
        $columnsWithMatches = 0;

        // Build UNION queries in batches of UNION_BATCH_SIZE
        $chunks = array_chunk($columns, self::UNION_BATCH_SIZE);
        $counts = []; // keyed by "table|column"

        foreach ($chunks as $chunk) {
            $unionParts = [];
            $params = [];
            foreach ($chunk as [$table, $column]) {
                // Identifiers already validated by discoverColumns() – assert again for safety
                $this->assertValidSqlIdentifier($table);
                $this->assertValidSqlIdentifier($column);

                $unionParts[] = sprintf(
                    "SELECT '%s' AS tbl, '%s' AS col, COUNT(*) AS cnt FROM `%s` WHERE LOWER(`%s`) LIKE LOWER(?)",
                    $table,
                    $column,
                    $table,
                    $column
                );
                $params[] = '%' . $escapedTerm . '%';
            }
            $sql = implode(' UNION ALL ', $unionParts);
            $rows = $this->connection->fetchAllAssociative($sql, $params);
            foreach ($rows as $row) {
                $counts[$row['tbl'] . '|' . $row['col']] = (int) $row['cnt'];
            }
        }

        // Build steps from count results
        $stepIdx = 1;
        foreach ($columns as [$table, $column]) {
            $cnt = $counts[$table . '|' . $column] ?? 0;
            if ($cnt === 0) {
                continue;
            }
            $columnsWithMatches++;
            $totalRows += $cnt;
            $tableWithoutPrefix = substr($table, strlen($this->prefix));
            $steps[] = [
                'step' => $stepIdx++,
                'table' => $tableWithoutPrefix,
                'label' => $tableWithoutPrefix . '.' . $column . ' — ' . $cnt . ' row(s)',
                'to_update' => $cnt,
                'status' => 'pending',
            ];

            // Fetch sample rows (max 5) for this column
            if (count($samples) < 20) {
                $sampleRows = $this->connection->fetchAllAssociative(
                    sprintf(
                        'SELECT `%s` FROM `%s` WHERE LOWER(`%s`) LIKE LOWER(?) LIMIT 5',
                        $column,
                        $table,
                        $column
                    ),
                    ['%' . $escapedTerm . '%']
                );
                foreach ($sampleRows as $sampleRow) {
                    $original = (string) ($sampleRow[$column] ?? '');
                    $excerpt = $this->extractExcerpt($original, $oldValue);
                    $replaced = $this->replacePreservingCase($excerpt, $oldValue, $newValue);
                    $samples[] = [
                        'table' => $tableWithoutPrefix,
                        'column' => $column,
                        'before' => strip_tags($excerpt),
                        'after' => strip_tags($replaced),
                    ];
                }
            }
        }

        return [
            'success' => true,
            'old_value' => $oldValue,
            'new_value' => $newValue,
            'description' => 'Replace "' . $oldValue . '" with "' . $newValue . '" (case-insensitive, preserves original case) in all text columns',
            'changes' => [
                'columns_scanned' => count($columns),
                'columns_with_matches' => $columnsWithMatches,
                'total_rows_affected' => $totalRows,
            ],
            'steps' => $steps,
            'samples' => $samples,
        ];
    }

    // ─── Apply ───────────────────────────────────────────────────────────────────

    /**
     * Execute the replacement with backup.
     *
     * @return array<string, mixed>
     */
    public function apply(string $oldValue, string $newValue, string $label = ''): array
    {
        if ($oldValue === '' || $newValue === '') {
            return ['success' => false, 'error' => 'Old value and new value are required.'];
        }

        if (mb_strtolower($oldValue) === mb_strtolower($newValue)) {
            return ['success' => false, 'error' => 'Old value and new value are identical.'];
        }

        $operationId = $this->generateOperationId();
        $escapedTerm = $this->escapeLikeTerm($oldValue);
        $columns = $this->discoverColumns();

        $rowsUpdated = 0;
        $rowsSkippedSerialized = 0;
        $rowsSkippedPsConfig = 0;
        $columnsSkippedNoPk = 0;
        $byTable = [];

        // Outer try/catch ensures any uncaught exception (e.g. from fetchAllAssociative
        // between two committed batches) returns a proper error response.
        try {
            foreach ($columns as [$table, $column]) {
                $pkColumn = $this->getPrimaryKey($table);

                // Skip columns on tables without a single-column PK.
                // An UPDATE without a reliable PK would affect ALL rows with the same
                // value, including rows not yet processed in subsequent batches.
                if ($pkColumn === null) {
                    $columnsSkippedNoPk++;
                    continue;
                }

                $tableWithoutPrefix = substr($table, strlen($this->prefix));

                $offset = 0;
                do {
                    $rows = $this->connection->fetchAllAssociative(
                        sprintf(
                            'SELECT * FROM `%s` WHERE LOWER(`%s`) LIKE LOWER(?) LIMIT %d OFFSET %d',
                            $table,
                            $column,
                            self::BATCH_SIZE,
                            $offset
                        ),
                        ['%' . $escapedTerm . '%']
                    );

                    if (empty($rows)) {
                        break;
                    }

                    // One transaction per batch: limits lock duration while keeping
                    // backup + update atomic for each chunk of rows.
                    $this->connection->beginTransaction();
                    try {
                        foreach ($rows as $row) {
                            // Skip PS_ and SC_REPLACE_TEXT_ config keys
                            if ($tableWithoutPrefix === 'configuration') {
                                $configName = (string) ($row['name'] ?? '');
                                if (str_starts_with($configName, 'PS_') || str_starts_with($configName, 'SC_REPLACE_')) {
                                    $rowsSkippedPsConfig++;
                                    continue;
                                }
                            }

                            $original = (string) ($row[$column] ?? '');

                            // Skip PHP-serialized data (unsafe to string-replace)
                            if ($this->isSerialized($original)) {
                                $rowsSkippedSerialized++;
                                continue;
                            }

                            $newContent = $this->replacePreservingCase($original, $oldValue, $newValue);

                            if ($newContent === $original) {
                                continue;
                            }

                            $pkValue = (string) ($row[$pkColumn] ?? '');
                            if ($pkValue === '') {
                                // PK value is unexpectedly empty – skip to avoid ambiguous UPDATE
                                $columnsSkippedNoPk++;
                                continue;
                            }

                            // Backup before update
                            $this->connection->executeStatement(
                                'INSERT INTO `' . $this->prefix . self::BACKUP_TABLE . '`
                                 (`operation_id`, `operation_label`, `table_name`, `column_name`, `pk_column`, `pk_value`, `old_value`, `new_value`, `created_at`)
                                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())',
                                [
                                    $operationId,
                                    $label,
                                    $tableWithoutPrefix,
                                    $column,
                                    $pkColumn,
                                    $pkValue,
                                    $original,
                                    $newContent,
                                ]
                            );

                            // Apply update
                            $this->connection->executeStatement(
                                sprintf('UPDATE `%s` SET `%s` = ? WHERE `%s` = ?', $table, $column, $pkColumn),
                                [$newContent, $row[$pkColumn]]
                            );

                            $rowsUpdated++;
                            $byTable[$tableWithoutPrefix] = ($byTable[$tableWithoutPrefix] ?? 0) + 1;
                        }
                        $this->connection->commit();
                    } catch (\Throwable $e) {
                        $this->connection->rollBack();
                        throw $e; // re-throw to outer catch
                    }

                    $offset += self::BATCH_SIZE;
                } while (count($rows) === self::BATCH_SIZE);
            }
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        return [
            'success' => true,
            'operation_id' => $operationId,
            'rows_updated' => $rowsUpdated,
            'rows_skipped_serialized' => $rowsSkippedSerialized,
            'rows_skipped_ps_config' => $rowsSkippedPsConfig,
            'columns_skipped_no_pk' => $columnsSkippedNoPk,
            'by_table' => $byTable,
        ];
    }

    // ─── Backup operations ───────────────────────────────────────────────────────

    /**
     * List all distinct backup operations (grouped by operation_id).
     *
     * @return array<array{operation_id: string, operation_label: string, created_at: string, rows: int}>
     */
    public function getBackupOperations(): array
    {
        $tableExists = $this->backupTableExists();
        if (!$tableExists) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT `operation_id`, `operation_label`, MIN(`created_at`) AS `created_at`, COUNT(*) AS `rows`
             FROM `' . $this->prefix . self::BACKUP_TABLE . '`
             GROUP BY `operation_id`, `operation_label`
             ORDER BY MIN(`created_at`) DESC'
        );

        $operations = [];
        foreach ($rows as $row) {
            $operations[] = [
                'operation_id' => (string) $row['operation_id'],
                'operation_label' => (string) $row['operation_label'],
                'created_at' => (string) $row['created_at'],
                'rows' => (int) $row['rows'],
            ];
        }

        return $operations;
    }

    /**
     * Get the number of rows that would be restored for an operation.
     */
    public function getRestoreEstimate(string $operationId): int
    {
        if (!$this->backupTableExists()) {
            return 0;
        }

        $count = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM `' . $this->prefix . self::BACKUP_TABLE . '` WHERE `operation_id` = ?',
            [$operationId]
        );

        return $count !== false ? (int) $count : 0;
    }

    /**
     * Restore all rows from a specific backup operation.
     *
     * @return array<string, mixed>
     */
    public function restoreOperation(string $operationId): array
    {
        if (!$this->backupTableExists()) {
            return ['success' => false, 'error' => 'No backup available.'];
        }

        $entries = $this->connection->fetchAllAssociative(
            'SELECT * FROM `' . $this->prefix . self::BACKUP_TABLE . '` WHERE `operation_id` = ?',
            [$operationId]
        );

        if (empty($entries)) {
            return ['success' => false, 'error' => 'Operation not found or already deleted.'];
        }

        $rowsRestored = 0;
        $rowsSkipped = 0;

        $this->connection->beginTransaction();
        try {
            foreach ($entries as $entry) {
                $tableWithoutPrefix = (string) $entry['table_name'];
                $column = (string) $entry['column_name'];
                $pkColumn = (string) $entry['pk_column'];
                $pkValue = (string) $entry['pk_value'];
                $oldValue = $entry['old_value'];

                // Validate all identifiers from backup before constructing SQL
                if ($pkColumn === '' || $pkValue === '') {
                    $rowsSkipped++;
                    continue;
                }

                try {
                    $this->assertValidSqlIdentifier($tableWithoutPrefix);
                    $this->assertValidSqlIdentifier($column);
                    $this->assertValidSqlIdentifier($pkColumn);
                } catch (\RuntimeException) {
                    $rowsSkipped++;
                    continue;
                }

                $fullTable = $this->prefix . $tableWithoutPrefix;

                $this->connection->executeStatement(
                    sprintf('UPDATE `%s` SET `%s` = ? WHERE `%s` = ?', $fullTable, $column, $pkColumn),
                    [$oldValue, $pkValue]
                );
                $rowsRestored++;
            }

            // Delete backup entries for this operation
            $this->connection->executeStatement(
                'DELETE FROM `' . $this->prefix . self::BACKUP_TABLE . '` WHERE `operation_id` = ?',
                [$operationId]
            );

            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->connection->rollBack();

            return ['success' => false, 'error' => $e->getMessage()];
        }

        return [
            'success' => true,
            'rows_restored' => $rowsRestored,
            'rows_skipped' => $rowsSkipped,
        ];
    }

    /**
     * Delete all backup rows for a specific operation (without restoring).
     */
    public function deleteOperation(string $operationId): void
    {
        if (!$this->backupTableExists()) {
            return;
        }

        $this->connection->executeStatement(
            'DELETE FROM `' . $this->prefix . self::BACKUP_TABLE . '` WHERE `operation_id` = ?',
            [$operationId]
        );
    }

    // ─── Discovery ──────────────────────────────────────────────────────────────

    /**
     * Discover all text columns in prefixed tables, with exclusions applied.
     *
     * EXCLUDED_TABLES is enforced both in SQL (as a REGEXP) and in PHP (as a
     * safeguard), so information_schema never returns rows for excluded tables.
     *
     * All returned identifiers are validated by assertValidSqlIdentifier() so
     * they can be safely concatenated into subsequent SQL statements.
     *
     * @return array<array{0: string, 1: string}> List of [fullTableName, columnName]
     */
    public function discoverColumns(): array
    {
        $prefixLike = $this->connection->quote($this->prefix . '%');
        $escapedPrefix = preg_quote($this->prefix, '/');

        // Build a REGEXP that excludes all tables in EXCLUDED_TABLES directly in SQL.
        $excludedSuffixRegexp = implode(
            '|',
            array_map(static fn (string $t): string => preg_quote($t, '/'), self::EXCLUDED_TABLES)
        );

        $sql = "SELECT c.TABLE_NAME, c.COLUMN_NAME
                FROM information_schema.COLUMNS c
                INNER JOIN information_schema.TABLES t
                    ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME
                WHERE c.TABLE_SCHEMA = DATABASE()
                  AND c.TABLE_NAME LIKE {$prefixLike}
                  AND t.TABLE_TYPE = 'BASE TABLE'
                  AND c.DATA_TYPE IN ('varchar', 'text', 'mediumtext', 'longtext', 'tinytext')
                  AND c.COLUMN_NAME NOT REGEXP '^(id_|date_|passwd|token|secure_key|reference|isbn|ean13|upc|img|color)'
                  AND NOT (c.TABLE_NAME = '" . $this->prefix . "configuration' AND c.COLUMN_NAME = 'name')
                  AND c.TABLE_NAME NOT REGEXP '^{$escapedPrefix}({$excludedSuffixRegexp})$'
                  AND c.TABLE_NAME NOT REGEXP '^{$escapedPrefix}(stripe|paypal|oney|alma|klarna|colissimo|mondialrelay|ups|dhl)'
                ORDER BY c.TABLE_NAME, c.COLUMN_NAME";

        $rows = $this->connection->fetchAllAssociative($sql);

        $results = [];
        foreach ($rows as $row) {
            $tableName = (string) $row['TABLE_NAME'];
            $columnName = (string) $row['COLUMN_NAME'];

            // PHP-level safeguard: re-check excluded tables even if SQL regexp missed any
            $tableWithoutPrefix = substr($tableName, strlen($this->prefix));
            if (in_array($tableWithoutPrefix, self::EXCLUDED_TABLES, true)) {
                continue;
            }

            // Exclude specific (table, column) pairs
            foreach (self::EXCLUDED_PAIRS as [$exTable, $exCol]) {
                if ($tableWithoutPrefix === $exTable && $columnName === $exCol) {
                    continue 2;
                }
            }

            // Validate identifiers before accepting them for SQL concatenation
            try {
                $this->assertValidSqlIdentifier($tableName);
                $this->assertValidSqlIdentifier($columnName);
            } catch (\RuntimeException) {
                // Skip any malformed identifier rather than failing the whole discovery
                continue;
            }

            $results[] = [$tableName, $columnName];
        }

        return $results;
    }

    /**
     * Get the primary key column name for a table, or null if not found.
     */
    private function getPrimaryKey(string $table): ?string
    {
        $result = $this->connection->fetchOne(
            "SELECT COLUMN_NAME
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?
               AND COLUMN_KEY = 'PRI'
             ORDER BY ORDINAL_POSITION
             LIMIT 1",
            [$table]
        );

        return $result !== false ? (string) $result : null;
    }

    // ─── Text replacement ────────────────────────────────────────────────────────

    /**
     * Replace all case-insensitive occurrences of $old with $new, preserving
     * the original case of each match (uppercase, title-case, or lowercase).
     *
     * Uses a single left-to-right pass so the replacement string is never
     * re-scanned — avoids double-replacement when $new contains $old as a
     * substring (e.g. old="bike" new="mybike").
     */
    public function replacePreservingCase(string $text, string $old, string $new): string
    {
        $result = '';
        $offset = 0;
        $oldLen = mb_strlen($old);
        $textLen = mb_strlen($text);

        while ($offset < $textLen) {
            $pos = mb_stripos($text, $old, $offset);
            if ($pos === false) {
                $result .= mb_substr($text, $offset);
                break;
            }

            $result .= mb_substr($text, $offset, $pos - $offset);
            $match = mb_substr($text, $pos, $oldLen);

            // Determine replacement variant based on the case of the matched token
            if ($match === mb_strtoupper($match)) {
                $result .= mb_strtoupper($new);                        // OLDBRAND → NEWBRAND
            } elseif (mb_substr($match, 0, 1) === mb_strtoupper(mb_substr($match, 0, 1))
                && mb_strtolower(mb_substr($match, 1)) === mb_substr($match, 1)
            ) {
                $result .= ucfirst(mb_strtolower($new));               // Oldbrand → Newbrand
            } else {
                $result .= mb_strtolower($new);                        // oldbrand → newbrand
            }

            $offset = $pos + $oldLen;
        }

        return $result;
    }

    // ─── Helpers ────────────────────────────────────────────────────────────────

    private function backupTableExists(): bool
    {
        $count = $this->connection->fetchOne(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?",
            [$this->prefix . self::BACKUP_TABLE]
        );

        return (int) $count > 0;
    }

    private function generateOperationId(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function escapeLikeTerm(string $term): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
    }

    private function isSerialized(string $value): bool
    {
        return preg_match('/^[aOs]:[0-9]+[:{]/', $value) === 1;
    }

    public function extractExcerpt(string $text, string $term): string
    {
        $pos = stripos($text, $term);
        if ($pos === false) {
            return substr($text, 0, 200);
        }

        return substr($text, max(0, $pos - 60), 200);
    }

    /**
     * Assert that a string is a safe SQL identifier (table or column name).
     * Only letters, digits and underscores are allowed.
     *
     * Prevents SQL injection via information_schema-sourced or backup-sourced
     * identifiers that are concatenated into dynamic SQL statements.
     *
     * @throws \RuntimeException
     */
    public function assertValidSqlIdentifier(string $name): void
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
            throw new \RuntimeException(
                sprintf(
                    'Invalid SQL identifier "%s": only letters, digits and underscores are allowed.',
                    $name
                )
            );
        }
    }
}
