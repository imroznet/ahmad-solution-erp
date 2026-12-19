-- Ahmad Solution Ltd. ERP employees upgrade.
-- Use this when the access-control tables are already imported and the employee tables are not.
-- This script creates the employees and employee_verification_controls tables, adds the employee
-- permissions, grants them to the administrator and super administrator, and stores the default
-- public-page visibility choices. No employee record is created.
-- It does not delete rows, grants, or customized permissions. It is safe to import again.
-- It expects users, roles, permissions, permission_role, and migrations.

SET NAMES utf8mb4;
SET SESSION sql_mode = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', @@SESSION.sql_mode, ','), ',NO_BACKSLASH_ESCAPES,', ','));

CREATE TABLE IF NOT EXISTS `employees` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `employee_code` varchar(20) NOT NULL,
  `full_name` varchar(120) NOT NULL,
  `designation` varchar(120) NOT NULL,
  `department` varchar(120) DEFAULT NULL,
  `photo_path` varchar(255) DEFAULT NULL,
  `blood_group` varchar(10) DEFAULT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `email` varchar(120) DEFAULT NULL,
  `joining_date` date DEFAULT NULL,
  `id_valid_until` date DEFAULT NULL,
  `emergency_contact_name` varchar(120) DEFAULT NULL,
  `emergency_contact_phone` varchar(30) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `verification_code` char(32) NOT NULL,
  `created_by` bigint unsigned DEFAULT NULL,
  `updated_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `employees_employee_code_unique` (`employee_code`),
  UNIQUE KEY `employees_verification_code_unique` (`verification_code`),
  KEY `employees_status_index` (`status`),
  KEY `employees_created_by_foreign` (`created_by`),
  KEY `employees_updated_by_foreign` (`updated_by`),
  CONSTRAINT `employees_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `employees_updated_by_foreign` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `employee_verification_controls` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `show_photo` tinyint(1) NOT NULL DEFAULT 1,
  `show_designation` tinyint(1) NOT NULL DEFAULT 1,
  `show_department` tinyint(1) NOT NULL DEFAULT 1,
  `show_employee_code` tinyint(1) NOT NULL DEFAULT 1,
  `show_blood_group` tinyint(1) NOT NULL DEFAULT 1,
  `show_phone` tinyint(1) NOT NULL DEFAULT 0,
  `show_email` tinyint(1) NOT NULL DEFAULT 0,
  `show_joining_date` tinyint(1) NOT NULL DEFAULT 0,
  `show_id_valid_until` tinyint(1) NOT NULL DEFAULT 1,
  `show_emergency_contact` tinyint(1) NOT NULL DEFAULT 0,
  `updated_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `employee_verification_controls_updated_by_foreign` (`updated_by`),
  CONSTRAINT `employee_verification_controls_updated_by_foreign` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `employee_verification_controls` (`id`, `show_photo`, `show_designation`, `show_department`, `show_employee_code`, `show_blood_group`, `show_phone`, `show_email`, `show_joining_date`, `show_id_valid_until`, `show_emergency_contact`, `created_at`, `updated_at`)
SELECT 1, 1, 1, 1, 1, 1, 0, 0, 0, 1, 0, NOW(), NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `id` FROM `employee_verification_controls`) AS `existing_controls` WHERE `existing_controls`.`id` = 1);

INSERT INTO `permissions` (`id`, `name`, `slug`, `permission_group`, `description`, `created_at`, `updated_at`)
SELECT 92, 'View employees', 'employees.view', 'Employees', 'View employee records, their verification links, and QR codes.', NOW(), NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `id`, `slug` FROM `permissions`) AS `existing_permissions` WHERE `existing_permissions`.`id` = 92 OR `existing_permissions`.`slug` = 'employees.view');

INSERT INTO `permissions` (`id`, `name`, `slug`, `permission_group`, `description`, `created_at`, `updated_at`)
SELECT 93, 'Create employees', 'employees.create', 'Employees', 'Add an employee record. A verification code is assigned when the record is created.', NOW(), NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `id`, `slug` FROM `permissions`) AS `existing_permissions` WHERE `existing_permissions`.`id` = 93 OR `existing_permissions`.`slug` = 'employees.create');

INSERT INTO `permissions` (`id`, `name`, `slug`, `permission_group`, `description`, `created_at`, `updated_at`)
SELECT 94, 'Update employees', 'employees.update', 'Employees', 'Update an employee record, mark an employee as left or reactivate them, and regenerate a verification code. Regenerating stops the old QR link from working.', NOW(), NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `id`, `slug` FROM `permissions`) AS `existing_permissions` WHERE `existing_permissions`.`id` = 94 OR `existing_permissions`.`slug` = 'employees.update');

INSERT INTO `permissions` (`id`, `name`, `slug`, `permission_group`, `description`, `created_at`, `updated_at`)
SELECT 95, 'Delete employees', 'employees.delete', 'Employees', 'Delete an employee record. The record is kept and its verification link stops working.', NOW(), NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `id`, `slug` FROM `permissions`) AS `existing_permissions` WHERE `existing_permissions`.`id` = 95 OR `existing_permissions`.`slug` = 'employees.delete');

INSERT INTO `permissions` (`id`, `name`, `slug`, `permission_group`, `description`, `created_at`, `updated_at`)
SELECT 96, 'Manage employee verification visibility', 'employees.visibility.manage', 'Employees', 'Choose which employee fields the public verification page shows. The name and verification status are always shown.', NOW(), NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `id`, `slug` FROM `permissions`) AS `existing_permissions` WHERE `existing_permissions`.`id` = 96 OR `existing_permissions`.`slug` = 'employees.visibility.manage');

INSERT INTO `permission_role` (`role_id`, `permission_id`)
SELECT 1, 92 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `role_id`, `permission_id` FROM `permission_role`) AS `existing_grants` WHERE `existing_grants`.`role_id` = 1 AND `existing_grants`.`permission_id` = 92);

INSERT INTO `permission_role` (`role_id`, `permission_id`)
SELECT 1, 93 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `role_id`, `permission_id` FROM `permission_role`) AS `existing_grants` WHERE `existing_grants`.`role_id` = 1 AND `existing_grants`.`permission_id` = 93);

INSERT INTO `permission_role` (`role_id`, `permission_id`)
SELECT 1, 94 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `role_id`, `permission_id` FROM `permission_role`) AS `existing_grants` WHERE `existing_grants`.`role_id` = 1 AND `existing_grants`.`permission_id` = 94);

INSERT INTO `permission_role` (`role_id`, `permission_id`)
SELECT 1, 95 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `role_id`, `permission_id` FROM `permission_role`) AS `existing_grants` WHERE `existing_grants`.`role_id` = 1 AND `existing_grants`.`permission_id` = 95);

INSERT INTO `permission_role` (`role_id`, `permission_id`)
SELECT 1, 96 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `role_id`, `permission_id` FROM `permission_role`) AS `existing_grants` WHERE `existing_grants`.`role_id` = 1 AND `existing_grants`.`permission_id` = 96);

INSERT INTO `permission_role` (`role_id`, `permission_id`)
SELECT 2, 92 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `role_id`, `permission_id` FROM `permission_role`) AS `existing_grants` WHERE `existing_grants`.`role_id` = 2 AND `existing_grants`.`permission_id` = 92);

INSERT INTO `permission_role` (`role_id`, `permission_id`)
SELECT 2, 93 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `role_id`, `permission_id` FROM `permission_role`) AS `existing_grants` WHERE `existing_grants`.`role_id` = 2 AND `existing_grants`.`permission_id` = 93);

INSERT INTO `permission_role` (`role_id`, `permission_id`)
SELECT 2, 94 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `role_id`, `permission_id` FROM `permission_role`) AS `existing_grants` WHERE `existing_grants`.`role_id` = 2 AND `existing_grants`.`permission_id` = 94);

INSERT INTO `permission_role` (`role_id`, `permission_id`)
SELECT 2, 95 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `role_id`, `permission_id` FROM `permission_role`) AS `existing_grants` WHERE `existing_grants`.`role_id` = 2 AND `existing_grants`.`permission_id` = 95);

INSERT INTO `permission_role` (`role_id`, `permission_id`)
SELECT 2, 96 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `role_id`, `permission_id` FROM `permission_role`) AS `existing_grants` WHERE `existing_grants`.`role_id` = 2 AND `existing_grants`.`permission_id` = 96);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_19_100001_create_employee_tables', COALESCE((SELECT MAX(`batch`) FROM (SELECT `batch` FROM `migrations`) AS `migration_batch`), 0) + 1 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `migration` FROM `migrations`) AS `existing_migrations` WHERE `existing_migrations`.`migration` = '2026_12_19_100001_create_employee_tables');
