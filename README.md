# ps8_replace_text

PrestaShop 8 module — Find and replace text or URLs across all database text columns.

## Features

- Generic find & replace across all text columns (VARCHAR, TEXT, LONGTEXT)
- **Presets**: domain change, brand migration
- Automatic backup before each operation (enriched: timestamp, label, row count)
- Backup management: list operations, restore by operation, delete backup
- Large restore warning (>1000 rows) with estimated impact
- Excludes PII/finance tables and specific sensitive column pairs
- CSRF protection on all write operations

## Presets

| Preset | Use case |
|--------|----------|
| Domain change | Replace old domain URL with new domain across all tables |
| Brand migration | Replace old brand name with new brand name |
| Custom | Free-form old → new replacement |

## Security

- All user input passed as bound parameters (no SQL injection)
- Table/column identifiers validated against `[a-zA-Z0-9_]` regex
- Backup created before every replace operation
- Rollback available per operation via the backup manager

## Requirements

- PrestaShop 8.x
- PHP 8.1+
- Doctrine DBAL (provided by PrestaShop)

## Installation

Upload to `modules/sc_replace_text/` and install from Back Office > Modules.

The module registers under **Advanced Parameters > Scriptami** using the shared `AdminScriptami` parent tab.

## Architecture

```
src/
├── Controller/Admin/     # ReplaceTextController (6 actions)
├── Service/              # ReplaceTextService, ReplaceTextConfig, Presets
└── Traits/               # HaveScriptamiTab
```

## Tests

```bash
composer install
./vendor/bin/phpunit --testdox
```

46 tests, 101 assertions.

## Part of the Scriptami Suite

This module is part of the **Scriptami** suite of PrestaShop 8 maintenance tools:

- [ps8_verify_multishop](https://github.com/RebelliousSmile/ps8_verify_multishop) — Multishop data integrity
- [ps8_replace_text](https://github.com/RebelliousSmile/ps8_replace_text) — Find & replace across the database
- [ps8_giftcard_repair](https://github.com/RebelliousSmile/ps8_giftcard_repair) — Gift card data repair
- [ps8_iqit_repair](https://github.com/RebelliousSmile/ps8_iqit_repair) — IQIT Warehouse theme module repair
