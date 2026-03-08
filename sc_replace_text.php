<?php
/**
 * SC Replace Text - PrestaShop 8 Module
 *
 * @author    Scriptami
 * @copyright Scriptami
 * @license   Academic Free License version 3.0
 */

declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

$autoloadPath = __DIR__ . '/vendor/autoload.php';
if (file_exists($autoloadPath)) {
    require_once $autoloadPath;
}

use ScReplaceText\Traits\HaveScriptamiTab;

class sc_replace_text extends Module
{
    use HaveScriptamiTab;

    public const VERSION = '1.0.0';

    private const BACKUP_TABLE = 'sc_replace_text_backup';

    public function __construct()
    {
        $this->name = 'sc_replace_text';
        $this->version = self::VERSION;
        $this->author = 'Scriptami';
        $this->tab = 'administration';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = [
            'min' => '8.0.0',
            'max' => '8.99.99',
        ];

        parent::__construct();

        $this->displayName = $this->trans('SC Replace Text', [], 'Modules.Screplacetext.Admin');
        $this->description = $this->trans(
            'Find and replace text or URLs across all database text columns.',
            [],
            'Modules.Screplacetext.Admin'
        );
    }

    /**
     * Install module: create backup table + Scriptami tab
     */
    public function install(): bool
    {
        return parent::install()
            && $this->createBackupTable()
            && $this->installScriptamiTab();
    }

    /**
     * Uninstall module: drop backup table + remove Scriptami tab
     */
    public function uninstall(): bool
    {
        return $this->dropBackupTable()
            && $this->uninstallScriptamiTab()
            && parent::uninstall();
    }

    private function createBackupTable(): bool
    {
        $prefix = _DB_PREFIX_;
        $sql = 'CREATE TABLE IF NOT EXISTS `' . $prefix . self::BACKUP_TABLE . '` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `operation_id` VARCHAR(36) NOT NULL,
            `operation_label` VARCHAR(255) NOT NULL DEFAULT \'\',
            `table_name` VARCHAR(255) NOT NULL,
            `column_name` VARCHAR(255) NOT NULL,
            `pk_column` VARCHAR(255) NOT NULL,
            `pk_value` VARCHAR(255) NOT NULL,
            `old_value` MEDIUMTEXT,
            `new_value` MEDIUMTEXT,
            `created_at` DATETIME NOT NULL,
            `id_shop` INT NOT NULL DEFAULT 0,
            INDEX `idx_operation` (`operation_id`),
            INDEX `idx_table_col` (`table_name`, `column_name`),
            INDEX `idx_id_shop` (`id_shop`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

        return Db::getInstance()->execute($sql);
    }

    private function dropBackupTable(): bool
    {
        $prefix = _DB_PREFIX_;

        return Db::getInstance()->execute('DROP TABLE IF EXISTS `' . $prefix . self::BACKUP_TABLE . '`');
    }

    /**
     * Check if module is active
     */
    public static function checkModuleStatus(): bool
    {
        $module = Module::getInstanceByName('sc_replace_text');

        return $module instanceof Module && (bool) $module->active;
    }
}
