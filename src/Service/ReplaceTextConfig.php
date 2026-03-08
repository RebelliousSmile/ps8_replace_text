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
 * Reads and writes replace text configuration from {prefix}configuration table.
 * Also provides preset definitions for the UI.
 */
class ReplaceTextConfig
{
    private const KEY_OLD_VALUE = 'SC_REPLACE_OLD_VALUE';
    private const KEY_NEW_VALUE = 'SC_REPLACE_NEW_VALUE';
    private const KEY_LABEL = 'SC_REPLACE_LABEL';

    /**
     * Available presets: pre-fill form with domain/brand scenario placeholders.
     *
     * @var array<string, array{label: string, description: string, placeholder_old: string, placeholder_new: string}>
     */
    public const PRESETS = [
        'domain' => [
            'label' => 'Domain change',
            'description' => 'Replace old domain with new domain across all text columns',
            'placeholder_old' => 'https://old-domain.com',
            'placeholder_new' => 'https://new-domain.com',
        ],
        'brand' => [
            'label' => 'Brand migration',
            'description' => 'Replace old brand name with new brand name',
            'placeholder_old' => 'OldBrandName',
            'placeholder_new' => 'NewBrandName',
        ],
    ];

    public function __construct(
        private Connection $connection,
        private string $prefix
    ) {
    }

    public function getOldValue(): string
    {
        return (string) $this->get(self::KEY_OLD_VALUE);
    }

    public function getNewValue(): string
    {
        return (string) $this->get(self::KEY_NEW_VALUE);
    }

    public function getLabel(): string
    {
        return (string) $this->get(self::KEY_LABEL);
    }

    public function isConfigured(): bool
    {
        return $this->getOldValue() !== ''
            && $this->getNewValue() !== '';
    }

    public function save(string $oldValue, string $newValue, string $label): void
    {
        $this->connection->beginTransaction();
        try {
            $this->set(self::KEY_OLD_VALUE, $oldValue);
            $this->set(self::KEY_NEW_VALUE, $newValue);
            $this->set(self::KEY_LABEL, $label);
            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }
    }

    private function get(string $key): ?string
    {
        $value = $this->connection->fetchOne(
            'SELECT `value` FROM `' . $this->prefix . 'configuration` WHERE `name` = ? LIMIT 1',
            [$key]
        );

        return $value !== false ? (string) $value : null;
    }

    private function set(string $key, string $value): void
    {
        $existing = $this->connection->fetchOne(
            'SELECT `id_configuration` FROM `' . $this->prefix . 'configuration` WHERE `name` = ? LIMIT 1',
            [$key]
        );

        if ($existing !== false) {
            $this->connection->executeStatement(
                'UPDATE `' . $this->prefix . 'configuration` SET `value` = ?, `date_upd` = NOW() WHERE `name` = ?',
                [$value, $key]
            );
        } else {
            $this->connection->executeStatement(
                'INSERT INTO `' . $this->prefix . 'configuration` (`name`, `value`, `date_add`, `date_upd`) VALUES (?, ?, NOW(), NOW())',
                [$key, $value]
            );
        }
    }
}
