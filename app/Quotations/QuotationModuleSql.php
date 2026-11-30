<?php

namespace App\Quotations;

use App\Authorization\AccessSqlExporter;
use App\Authorization\PermissionCatalog;

/**
 * phpMyAdmin script for a database that already has the foundation, company, and party tables.
 * A clean install uses mysql-schema.sql and reference-data.sql instead.
 */
final class QuotationModuleSql
{
    public static function upgrade(): string
    {
        $lines = [
            '-- Ahmad Solution Ltd. ERP quotations upgrade.',
            '-- Use this when the party tables are already imported and the quotation tables are not.',
            '-- A clean database should import mysql-schema.sql, reference-data.sql, and company-reference-data.sql instead.',
            '-- This script creates the quotation tables, adds the quotation tax columns and the grossed-up base columns when those tables already exist, adds the quotation permissions, and grants the default role set.',
            '-- It does not delete rows, grants, or customized permissions. It is safe to import again.',
            '-- It expects users, roles, permissions, permission_role, parties, and migrations.',
            '',
            'SET NAMES utf8mb4;',
            "SET SESSION sql_mode = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', @@SESSION.sql_mode, ','), ',NO_BACKSLASH_ESCAPES,', ','));",
            '',
            self::ddl(),
            '',
        ];

        foreach (PermissionCatalog::permissions() as $permission) {
            if ($permission['group'] !== 'Quotations') {
                continue;
            }

            $lines[] = 'INSERT INTO `permissions` (`id`, `name`, `slug`, `permission_group`, `description`, `created_at`, `updated_at`)';
            $lines[] = sprintf(
                'SELECT %d, %s, %s, %s, %s, NOW(), NOW() FROM DUAL',
                $permission['id'],
                AccessSqlExporter::sqlLiteral($permission['name']),
                AccessSqlExporter::sqlLiteral($permission['slug']),
                AccessSqlExporter::sqlLiteral($permission['group']),
                AccessSqlExporter::sqlLiteral($permission['description']),
            );
            $lines[] = sprintf(
                'WHERE NOT EXISTS (SELECT 1 FROM (SELECT `id`, `slug` FROM `permissions`) AS `existing_permissions` WHERE `existing_permissions`.`id` = %d OR `existing_permissions`.`slug` = %s);',
                $permission['id'],
                AccessSqlExporter::sqlLiteral($permission['slug']),
            );
            $lines[] = '';
        }

        $quotationIds = [];

        foreach (PermissionCatalog::permissions() as $permission) {
            if ($permission['group'] === 'Quotations') {
                $quotationIds[] = $permission['id'];
            }
        }

        foreach (PermissionCatalog::roles() as $role) {
            $grants = array_values(array_intersect(
                PermissionCatalog::permissionIdsForRole($role['slug']),
                $quotationIds,
            ));

            foreach ($grants as $permissionId) {
                $lines[] = 'INSERT INTO `permission_role` (`role_id`, `permission_id`)';
                $lines[] = sprintf('SELECT %d, %d FROM DUAL', $role['id'], $permissionId);
                $lines[] = sprintf(
                    'WHERE NOT EXISTS (SELECT 1 FROM (SELECT `role_id`, `permission_id` FROM `permission_role`) AS `existing_grants` WHERE `existing_grants`.`role_id` = %d AND `existing_grants`.`permission_id` = %d);',
                    $role['id'],
                    $permissionId,
                );
                $lines[] = '';
            }
        }

        foreach ([
            '2026_11_06_100001_create_quotation_tables',
            '2026_11_06_100002_grant_quotation_module_access',
            '2026_11_19_100001_add_quotation_tax_columns',
            '2026_11_30_100001_add_quotation_grossed_base_columns',
        ] as $migration) {
            $literal = AccessSqlExporter::sqlLiteral($migration);
            $lines[] = 'INSERT INTO `migrations` (`migration`, `batch`)';
            $lines[] = "SELECT {$literal}, COALESCE((SELECT MAX(`batch`) FROM (SELECT `batch` FROM `migrations`) AS `migration_batch`), 0) + 1 FROM DUAL";
            $lines[] = "WHERE NOT EXISTS (SELECT 1 FROM (SELECT `migration` FROM `migrations`) AS `existing_migrations` WHERE `existing_migrations`.`migration` = {$literal});";
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    private static function ddl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS `quotation_number_sequences` (
  `year` smallint unsigned NOT NULL,
  `last_number` int unsigned NOT NULL DEFAULT 0,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`year`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `quotations` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `number` varchar(32) NOT NULL,
  `party_id` bigint unsigned NOT NULL,
  `party_role` varchar(20) NOT NULL,
  `current_revision_id` bigint unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL,
  `created_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `quotations_number_unique` (`number`),
  KEY `quotations_party_id_foreign` (`party_id`),
  KEY `quotations_created_by_foreign` (`created_by`),
  KEY `quotations_current_revision_id_index` (`current_revision_id`),
  KEY `quotations_status_id_index` (`status`, `id`),
  KEY `quotations_created_at_index` (`created_at`),
  CONSTRAINT `quotations_party_id_foreign` FOREIGN KEY (`party_id`) REFERENCES `parties` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `quotations_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `quotation_revisions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `quotation_id` bigint unsigned NOT NULL,
  `revision_number` int unsigned NOT NULL,
  `status` varchar(20) NOT NULL,
  `quotation_date` date NOT NULL,
  `valid_until` date NOT NULL,
  `currency_code` char(3) NOT NULL DEFAULT 'BDT',
  `party_legal_name` varchar(200) NOT NULL,
  `party_trading_name` varchar(200) DEFAULT NULL,
  `party_kind` varchar(40) NOT NULL,
  `party_tin` varchar(30) DEFAULT NULL,
  `party_bin` varchar(30) DEFAULT NULL,
  `party_vat_registration_number` varchar(40) DEFAULT NULL,
  `party_email` varchar(255) DEFAULT NULL,
  `party_phone` varchar(40) DEFAULT NULL,
  `contact_name` varchar(160) DEFAULT NULL,
  `contact_designation` varchar(120) DEFAULT NULL,
  `contact_email` varchar(255) DEFAULT NULL,
  `contact_phone` varchar(40) DEFAULT NULL,
  `billing_address` json DEFAULT NULL,
  `shipping_address` json DEFAULT NULL,
  `terms` text,
  `customer_notes` text,
  `internal_notes` text,
  `tax_notice` text NOT NULL,
  `tax_treatment` varchar(40) NOT NULL,
  `subtotal` decimal(18,2) NOT NULL,
  `total` decimal(18,2) NOT NULL,
  `vat_rate_percent` decimal(7,4) DEFAULT NULL,
  `tax_rate_percent` decimal(7,4) DEFAULT NULL,
  `vat_amount` decimal(18,2) DEFAULT NULL,
  `tax_amount` decimal(18,2) DEFAULT NULL,
  `grossed_base` decimal(18,2) DEFAULT NULL,
  `net_payable` decimal(18,2) DEFAULT NULL,
  `adjustment_amount` decimal(18,2) NOT NULL DEFAULT 0.00,
  `adjustment_reason` text,
  `cancel_reason` text,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `cancelled_by` bigint unsigned DEFAULT NULL,
  `expired_at` timestamp NULL DEFAULT NULL,
  `expired_by` bigint unsigned DEFAULT NULL,
  `created_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `quotation_revisions_quotation_revision_unique` (`quotation_id`, `revision_number`),
  KEY `quotation_revisions_quotation_id_foreign` (`quotation_id`),
  KEY `quotation_revisions_cancelled_by_foreign` (`cancelled_by`),
  KEY `quotation_revisions_expired_by_foreign` (`expired_by`),
  KEY `quotation_revisions_created_by_foreign` (`created_by`),
  KEY `quotation_revisions_quotation_date_index` (`quotation_date`),
  KEY `quotation_revisions_quotation_status_index` (`quotation_id`, `status`),
  CONSTRAINT `quotation_revisions_quotation_id_foreign` FOREIGN KEY (`quotation_id`) REFERENCES `quotations` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `quotation_revisions_cancelled_by_foreign` FOREIGN KEY (`cancelled_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `quotation_revisions_expired_by_foreign` FOREIGN KEY (`expired_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `quotation_revisions_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `quotation_lines` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `quotation_revision_id` bigint unsigned NOT NULL,
  `position` smallint unsigned NOT NULL,
  `description` text NOT NULL,
  `unit` varchar(40) NOT NULL,
  `quantity` decimal(16,4) NOT NULL,
  `unit_price` decimal(16,2) NOT NULL,
  `line_total` decimal(18,2) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `quotation_lines_revision_position_unique` (`quotation_revision_id`, `position`),
  KEY `quotation_lines_quotation_revision_id_foreign` (`quotation_revision_id`),
  CONSTRAINT `quotation_lines_quotation_revision_id_foreign` FOREIGN KEY (`quotation_revision_id`) REFERENCES `quotation_revisions` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `quotation_approvals` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `quotation_revision_id` bigint unsigned NOT NULL,
  `action` varchar(20) NOT NULL,
  `user_id` bigint unsigned DEFAULT NULL,
  `remarks` text,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `quotation_approvals_quotation_revision_id_foreign` (`quotation_revision_id`),
  KEY `quotation_approvals_user_id_foreign` (`user_id`),
  KEY `quotation_approvals_revision_id_index` (`quotation_revision_id`, `id`),
  CONSTRAINT `quotation_approvals_quotation_revision_id_foreign` FOREIGN KEY (`quotation_revision_id`) REFERENCES `quotation_revisions` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `quotation_approvals_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `quotation_sends` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `quotation_revision_id` bigint unsigned NOT NULL,
  `sent_by` bigint unsigned DEFAULT NULL,
  `recipient_label` varchar(200) DEFAULT NULL,
  `delivery_status` varchar(40) NOT NULL,
  `remarks` text,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `quotation_sends_quotation_revision_id_foreign` (`quotation_revision_id`),
  KEY `quotation_sends_sent_by_foreign` (`sent_by`),
  CONSTRAINT `quotation_sends_quotation_revision_id_foreign` FOREIGN KEY (`quotation_revision_id`) REFERENCES `quotation_revisions` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `quotation_sends_sent_by_foreign` FOREIGN KEY (`sent_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `quotation_share_tokens` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `quotation_revision_id` bigint unsigned NOT NULL,
  `token_hash` char(64) NOT NULL,
  `expires_at` timestamp NOT NULL,
  `revoked_at` timestamp NULL DEFAULT NULL,
  `created_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `quotation_share_tokens_token_hash_unique` (`token_hash`),
  KEY `quotation_share_tokens_quotation_revision_id_foreign` (`quotation_revision_id`),
  KEY `quotation_share_tokens_created_by_foreign` (`created_by`),
  KEY `quotation_share_tokens_revision_revoked_index` (`quotation_revision_id`, `revoked_at`),
  CONSTRAINT `quotation_share_tokens_quotation_revision_id_foreign` FOREIGN KEY (`quotation_revision_id`) REFERENCES `quotation_revisions` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `quotation_share_tokens_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `quotation_responses` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `quotation_revision_id` bigint unsigned NOT NULL,
  `decision` varchar(20) NOT NULL,
  `source` varchar(20) NOT NULL,
  `respondent_name` varchar(160) NOT NULL,
  `respondent_designation` varchar(120) DEFAULT NULL,
  `remarks` text,
  `recorded_by` bigint unsigned DEFAULT NULL,
  `quotation_share_token_id` bigint unsigned DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` varchar(512) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `quotation_responses_revision_unique` (`quotation_revision_id`),
  KEY `quotation_responses_quotation_revision_id_foreign` (`quotation_revision_id`),
  KEY `quotation_responses_recorded_by_foreign` (`recorded_by`),
  KEY `quotation_responses_quotation_share_token_id_foreign` (`quotation_share_token_id`),
  CONSTRAINT `quotation_responses_quotation_revision_id_foreign` FOREIGN KEY (`quotation_revision_id`) REFERENCES `quotation_revisions` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `quotation_responses_recorded_by_foreign` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `quotation_responses_quotation_share_token_id_foreign` FOREIGN KEY (`quotation_share_token_id`) REFERENCES `quotation_share_tokens` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `quotation_share_access_logs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `quotation_share_token_id` bigint unsigned DEFAULT NULL,
  `event` varchar(40) NOT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` varchar(512) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `quotation_share_access_logs_token_foreign` (`quotation_share_token_id`),
  KEY `quotation_share_access_logs_token_index` (`quotation_share_token_id`, `id`),
  CONSTRAINT `quotation_share_access_logs_token_foreign` FOREIGN KEY (`quotation_share_token_id`) REFERENCES `quotation_share_tokens` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Add quotation tax columns on a database created before VAT-including quotations.
SET @quotation_tax := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'quotation_revisions'
    AND COLUMN_NAME = 'vat_rate_percent'
);
SET @sql := IF(@quotation_tax = 0,
  'ALTER TABLE `quotation_revisions` ADD COLUMN `vat_rate_percent` decimal(7,4) DEFAULT NULL AFTER `total`, ADD COLUMN `tax_rate_percent` decimal(7,4) DEFAULT NULL AFTER `vat_rate_percent`, ADD COLUMN `vat_amount` decimal(18,2) DEFAULT NULL AFTER `tax_rate_percent`, ADD COLUMN `tax_amount` decimal(18,2) DEFAULT NULL AFTER `vat_amount`, ADD COLUMN `adjustment_amount` decimal(18,2) NOT NULL DEFAULT 0.00 AFTER `tax_amount`, ADD COLUMN `adjustment_reason` text AFTER `adjustment_amount`',
  'SELECT 1');
PREPARE quotation_tax_columns FROM @sql;
EXECUTE quotation_tax_columns;
DEALLOCATE PREPARE quotation_tax_columns;

-- Add the grossed-up base and net payable on a database created before the NICCA gross-up.
SET @quotation_grossed_base := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'quotation_revisions'
    AND COLUMN_NAME = 'grossed_base'
);
SET @sql := IF(@quotation_grossed_base = 0,
  'ALTER TABLE `quotation_revisions` ADD COLUMN `grossed_base` decimal(18,2) DEFAULT NULL AFTER `tax_amount`, ADD COLUMN `net_payable` decimal(18,2) DEFAULT NULL AFTER `grossed_base`',
  'SELECT 1');
PREPARE quotation_grossed_base_columns FROM @sql;
EXECUTE quotation_grossed_base_columns;
DEALLOCATE PREPARE quotation_grossed_base_columns;
SQL;
    }
}
