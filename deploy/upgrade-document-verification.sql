-- Public verification codes for system-generated documents.
-- Import once on a database that already has the six document tables.
-- Importing again does not add a second table, does not change an existing code,
-- and does not duplicate the migration row.

CREATE TABLE IF NOT EXISTS `document_verifications` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `code` char(32) NOT NULL,
  `document_type` varchar(40) NOT NULL,
  `document_id` bigint unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `document_verifications_code_unique` (`code`),
  UNIQUE KEY `document_verifications_document_type_document_id_unique` (`document_type`, `document_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `document_verifications` (`code`, `document_type`, `document_id`, `created_at`)
SELECT LOWER(HEX(RANDOM_BYTES(16))), 'quotation_revision', `id`, NOW()
FROM `quotation_revisions` AS `source`
WHERE NOT EXISTS (
  SELECT 1 FROM `document_verifications` AS `existing`
  WHERE `existing`.`document_type` = 'quotation_revision' AND `existing`.`document_id` = `source`.`id`
);

INSERT INTO `document_verifications` (`code`, `document_type`, `document_id`, `created_at`)
SELECT LOWER(HEX(RANDOM_BYTES(16))), 'delivery_challan', `id`, NOW()
FROM `delivery_challans` AS `source`
WHERE NOT EXISTS (
  SELECT 1 FROM `document_verifications` AS `existing`
  WHERE `existing`.`document_type` = 'delivery_challan' AND `existing`.`document_id` = `source`.`id`
);

INSERT INTO `document_verifications` (`code`, `document_type`, `document_id`, `created_at`)
SELECT LOWER(HEX(RANDOM_BYTES(16))), 'commercial_invoice', `id`, NOW()
FROM `commercial_invoices` AS `source`
WHERE NOT EXISTS (
  SELECT 1 FROM `document_verifications` AS `existing`
  WHERE `existing`.`document_type` = 'commercial_invoice' AND `existing`.`document_id` = `source`.`id`
);

INSERT INTO `document_verifications` (`code`, `document_type`, `document_id`, `created_at`)
SELECT LOWER(HEX(RANDOM_BYTES(16))), 'mushak_invoice', `id`, NOW()
FROM `mushak_invoices` AS `source`
WHERE NOT EXISTS (
  SELECT 1 FROM `document_verifications` AS `existing`
  WHERE `existing`.`document_type` = 'mushak_invoice' AND `existing`.`document_id` = `source`.`id`
);

INSERT INTO `document_verifications` (`code`, `document_type`, `document_id`, `created_at`)
SELECT LOWER(HEX(RANDOM_BYTES(16))), 'vds_record', `id`, NOW()
FROM `vds_records` AS `source`
WHERE NOT EXISTS (
  SELECT 1 FROM `document_verifications` AS `existing`
  WHERE `existing`.`document_type` = 'vds_record' AND `existing`.`document_id` = `source`.`id`
);

INSERT INTO `document_verifications` (`code`, `document_type`, `document_id`, `created_at`)
SELECT LOWER(HEX(RANDOM_BYTES(16))), 'ait_record', `id`, NOW()
FROM `ait_records` AS `source`
WHERE NOT EXISTS (
  SELECT 1 FROM `document_verifications` AS `existing`
  WHERE `existing`.`document_type` = 'ait_record' AND `existing`.`document_id` = `source`.`id`
);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_11_29_100001_create_document_verifications', COALESCE((SELECT MAX(`batch`) FROM (SELECT `batch` FROM `migrations`) AS `migration_batch`), 0) + 1 FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM (SELECT `migration` FROM `migrations`) AS `existing_migrations`
  WHERE `existing_migrations`.`migration` = '2026_11_29_100001_create_document_verifications'
);
