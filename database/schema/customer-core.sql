SET FOREIGN_KEY_CHECKS = 0
-- @@
CREATE TABLE `autonumbers` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `table_name` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `column_name` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `prefix` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `suffix` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `last_value` bigint unsigned NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `autonumbers_table_name_column_name_prefix_suffix_unique` (`table_name`,`column_name`,`prefix`,`suffix`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `bank_accounts` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `integration_id` bigint unsigned DEFAULT NULL,
  `bank_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `account_number` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `iban` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `currency` varchar(3) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `import_map` json DEFAULT NULL,
  `read_until` date DEFAULT NULL,
  `last_read_at` datetime DEFAULT NULL,
  `last_error` text COLLATE utf8mb4_unicode_ci,
  `last_error_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `bank_accounts_integration_id_account_number_unique` (`integration_id`,`account_number`),
  KEY `bank_accounts_integration_id_index` (`integration_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `bank_match_rules` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `meta_id` bigint unsigned NOT NULL,
  `reference_field` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `amount_field` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `set_field` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `set_value` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `bank_transactions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `bank_account_id` bigint unsigned NOT NULL,
  `bank_ref` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `posted_at` datetime DEFAULT NULL,
  `direction` varchar(3) COLLATE utf8mb4_unicode_ci NOT NULL,
  `amount` decimal(18,2) NOT NULL,
  `currency` varchar(3) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `balance` decimal(18,2) DEFAULT NULL,
  `description` text COLLATE utf8mb4_unicode_ci,
  `counterparty_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `counterparty_account` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `raw` json DEFAULT NULL,
  `matched_rule_id` bigint unsigned DEFAULT NULL,
  `matched_meta_id` bigint unsigned DEFAULT NULL,
  `matched_record_id` bigint unsigned DEFAULT NULL,
  `matched_previous` text COLLATE utf8mb4_unicode_ci,
  `matched_at` datetime DEFAULT NULL,
  `matched_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `bank_transactions_bank_account_id_bank_ref_unique` (`bank_account_id`,`bank_ref`),
  KEY `bank_transactions_matched_meta_id_matched_record_id_index` (`matched_meta_id`,`matched_record_id`),
  KEY `bank_transactions_bank_account_id_index` (`bank_account_id`),
  KEY `bank_transactions_posted_at_index` (`posted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `chat_members` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `chat_id` bigint unsigned NOT NULL,
  `user_id` bigint unsigned NOT NULL,
  `last_read_message_id` bigint unsigned NOT NULL DEFAULT '0',
  `typing_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `chat_members_chat_id_user_id_unique` (`chat_id`,`user_id`),
  KEY `chat_members_user_id_index` (`user_id`),
  CONSTRAINT `chat_members_chat_id_foreign` FOREIGN KEY (`chat_id`) REFERENCES `chats` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `chat_messages` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `chat_id` bigint unsigned NOT NULL,
  `user_id` bigint unsigned DEFAULT NULL,
  `kind` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'text',
  `body` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `chat_messages_user_id_foreign` (`user_id`),
  KEY `chat_messages_chat_id_id_index` (`chat_id`,`id`),
  CONSTRAINT `chat_messages_chat_id_foreign` FOREIGN KEY (`chat_id`) REFERENCES `chats` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chat_messages_chk_1` CHECK (json_valid(`data`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `chat_posts` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `integration_id` bigint unsigned DEFAULT NULL,
  `chat` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `text` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'queued',
  `attempts` tinyint unsigned NOT NULL DEFAULT '0',
  `provider` varchar(48) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `provider_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `error` text COLLATE utf8mb4_unicode_ci,
  `source` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `record_table` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `record_id` bigint unsigned DEFAULT NULL,
  `sent_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `chat_posts_record_table_record_id_index` (`record_table`,`record_id`),
  KEY `chat_posts_integration_id_index` (`integration_id`),
  KEY `chat_posts_status_index` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `chats` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `type` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `direct_key` varchar(41) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by` bigint unsigned DEFAULT NULL,
  `last_message_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `social_contact_id` bigint unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `chats_direct_key_unique` (`direct_key`),
  KEY `chats_created_by_foreign` (`created_by`),
  KEY `chats_last_message_at_index` (`last_message_at`),
  KEY `chats_social_contact_id_index` (`social_contact_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `config` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `value_type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'string',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `config_code_unique` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `config_user_value` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `config_id` bigint unsigned NOT NULL,
  `user_id` bigint unsigned DEFAULT NULL,
  `value` text COLLATE utf8mb4_unicode_ci,
  `customer_id` bigint unsigned DEFAULT NULL,
  `config_value_id` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `config_user_value_config_id_foreign` (`config_id`),
  KEY `config_user_value_config_value_id_foreign` (`config_value_id`),
  KEY `config_user_value_user_id_index` (`user_id`),
  KEY `config_user_value_customer_id_index` (`customer_id`),
  CONSTRAINT `config_user_value_config_id_foreign` FOREIGN KEY (`config_id`) REFERENCES `config` (`id`) ON DELETE CASCADE,
  CONSTRAINT `config_user_value_config_value_id_foreign` FOREIGN KEY (`config_value_id`) REFERENCES `config_value` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `config_value` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `config_id` bigint unsigned NOT NULL,
  `value` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `config_value_config_id_foreign` (`config_id`),
  CONSTRAINT `config_value_config_id_foreign` FOREIGN KEY (`config_id`) REFERENCES `config` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `content_map` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `content_id` bigint unsigned NOT NULL,
  `record_id` bigint unsigned NOT NULL,
  `workflow_meta_id` bigint unsigned NOT NULL,
  `param_id` bigint unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `content_map_content_id_record_id_param_id_unique` (`content_id`,`record_id`,`param_id`),
  KEY `content_map_workflow_meta_id_record_id_index` (`workflow_meta_id`,`record_id`),
  KEY `content_map_param_id_record_id_index` (`param_id`,`record_id`),
  CONSTRAINT `content_map_content_id_foreign` FOREIGN KEY (`content_id`) REFERENCES `contents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `contents` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `physical_path` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `file_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `file_extension` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `file_size` bigint unsigned NOT NULL DEFAULT '0',
  `description` text COLLATE utf8mb4_unicode_ci,
  `type_id` bigint unsigned DEFAULT NULL,
  `is_public` tinyint(1) NOT NULL DEFAULT '0',
  `created_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `contents_created_by_foreign` (`created_by`),
  KEY `contents_type_id_index` (`type_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `design_imports` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `uid` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `integration_id` bigint unsigned DEFAULT NULL,
  `provider` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `source_key` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `source_node` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `source_url` varchar(1000) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `format` varchar(8) COLLATE utf8mb4_unicode_ci NOT NULL,
  `scale` decimal(4,2) DEFAULT NULL,
  `path` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `mime` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL,
  `size` int unsigned NOT NULL DEFAULT '0',
  `width` int unsigned DEFAULT NULL,
  `height` int unsigned DEFAULT NULL,
  `synced_at` timestamp NULL DEFAULT NULL,
  `last_error` text COLLATE utf8mb4_unicode_ci,
  `created_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `design_imports_uid_unique` (`uid`),
  KEY `design_imports_provider_source_key_index` (`provider`,`source_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `ebarimt_receipts` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `integration_id` bigint unsigned DEFAULT NULL,
  `meta_id` bigint unsigned NOT NULL,
  `record_id` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `type` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL,
  `customer_tin` varchar(14) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `customer_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `consumer_no` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `total_amount` decimal(18,2) NOT NULL,
  `total_vat` decimal(18,2) NOT NULL DEFAULT '0.00',
  `total_city_tax` decimal(18,2) NOT NULL DEFAULT '0.00',
  `payment_code` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'CASH',
  `status` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'issued',
  `receipt_id` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `lottery` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `qr_data` text COLLATE utf8mb4_unicode_ci,
  `receipt_date` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `items` json DEFAULT NULL,
  `error` text COLLATE utf8mb4_unicode_ci,
  `returned_at` timestamp NULL DEFAULT NULL,
  `returned_by` bigint unsigned DEFAULT NULL,
  `created_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ebarimt_receipts_receipt_id_unique` (`receipt_id`),
  KEY `ebarimt_receipts_meta_id_record_id_index` (`meta_id`,`record_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `exchange_rates` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `rate_date` date NOT NULL,
  `currency` varchar(8) COLLATE utf8mb4_unicode_ci NOT NULL,
  `rate` decimal(20,6) NOT NULL,
  `source` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'mongolbank',
  `created_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `exchange_rates_rate_date_currency_source_unique` (`rate_date`,`currency`,`source`),
  KEY `exchange_rates_currency_rate_date_index` (`currency`,`rate_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `integrations` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `provider` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `settings` json DEFAULT NULL,
  `secrets` text COLLATE utf8mb4_unicode_ci,
  `last_used_at` datetime DEFAULT NULL,
  `last_error` text COLLATE utf8mb4_unicode_ci,
  `last_error_at` datetime DEFAULT NULL,
  `created_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `integrations_provider_index` (`provider`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `languages` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_source` tinyint(1) NOT NULL DEFAULT '0',
  `is_default` tinyint(1) NOT NULL DEFAULT '0',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `order_number` int unsigned NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `languages_code_unique` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `meta_actions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `grid_meta_id` bigint unsigned NOT NULL,
  `action` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `label` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `icon_cls` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `form_meta_id` bigint unsigned DEFAULT NULL,
  `get_meta_id` bigint unsigned DEFAULT NULL,
  `needs_row` tinyint(1) NOT NULL DEFAULT '0',
  `show_in_toolbar` tinyint(1) NOT NULL DEFAULT '1',
  `show_in_row` tinyint(1) NOT NULL DEFAULT '0',
  `order_number` int NOT NULL DEFAULT '1',
  `json_config` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `meta_actions_form_meta_id_foreign` (`form_meta_id`),
  KEY `meta_actions_get_meta_id_foreign` (`get_meta_id`),
  KEY `meta_actions_grid_meta_id_order_number_index` (`grid_meta_id`,`order_number`),
  CONSTRAINT `meta_actions_form_meta_id_foreign` FOREIGN KEY (`form_meta_id`) REFERENCES `metas` (`id`) ON DELETE SET NULL,
  CONSTRAINT `meta_actions_get_meta_id_foreign` FOREIGN KEY (`get_meta_id`) REFERENCES `metas` (`id`) ON DELETE SET NULL,
  CONSTRAINT `meta_actions_grid_meta_id_foreign` FOREIGN KEY (`grid_meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `meta_actions_chk_1` CHECK (json_valid(`json_config`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `meta_apps` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `meta_id` bigint unsigned NOT NULL,
  `menu_side` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `mobile` json DEFAULT NULL,
  `show_icon` tinyint(1) DEFAULT NULL,
  `show_cover` tinyint(1) DEFAULT NULL,
  `show_background` tinyint(1) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `meta_apps_meta_id_unique` (`meta_id`),
  CONSTRAINT `meta_apps_meta_id_foreign` FOREIGN KEY (`meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `meta_calendars` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `meta_id` bigint unsigned NOT NULL,
  `default_view` varchar(8) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `day_start` tinyint unsigned DEFAULT NULL,
  `day_end` tinyint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `meta_calendars_meta_id_unique` (`meta_id`),
  CONSTRAINT `meta_calendars_meta_id_foreign` FOREIGN KEY (`meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `meta_datagrids` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `meta_id` bigint unsigned NOT NULL,
  `sort` json DEFAULT NULL,
  `group_by` json DEFAULT NULL,
  `frozen_columns` smallint unsigned DEFAULT NULL,
  `row_numbers` tinyint(1) DEFAULT NULL,
  `row_height` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `row_actions` tinyint(1) DEFAULT NULL,
  `pagination` tinyint(1) DEFAULT NULL,
  `page_size` int unsigned DEFAULT NULL,
  `page_sizes` json DEFAULT NULL,
  `height` int unsigned DEFAULT NULL,
  `width` int unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `meta_datagrids_meta_id_unique` (`meta_id`),
  CONSTRAINT `meta_datagrids_meta_id_foreign` FOREIGN KEY (`meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `meta_forms` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `meta_id` bigint unsigned NOT NULL,
  `layout` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `save_and_add` tinyint(1) DEFAULT NULL,
  `remove_duplicates` tinyint(1) DEFAULT NULL,
  `process_main_at` json DEFAULT NULL,
  `print_meta_id` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `meta_forms_meta_id_unique` (`meta_id`),
  KEY `meta_forms_print_meta_id_foreign` (`print_meta_id`),
  CONSTRAINT `meta_forms_meta_id_foreign` FOREIGN KEY (`meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `meta_forms_print_meta_id_foreign` FOREIGN KEY (`print_meta_id`) REFERENCES `metas` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `meta_meta_map` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `src_meta_id` bigint unsigned NOT NULL,
  `trg_meta_id` bigint unsigned NOT NULL,
  `src_path` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `trg_path` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `src_param_id` bigint unsigned DEFAULT NULL,
  `trg_param_id` bigint unsigned DEFAULT NULL,
  `type` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `meta_meta_map_trg_meta_id_foreign` (`trg_meta_id`),
  KEY `meta_meta_map_src_param_id_foreign` (`src_param_id`),
  KEY `meta_meta_map_trg_param_id_foreign` (`trg_param_id`),
  KEY `meta_meta_map_src_meta_id_src_param_id_type_index` (`src_meta_id`,`src_param_id`,`type`),
  CONSTRAINT `meta_meta_map_src_meta_id_foreign` FOREIGN KEY (`src_meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `meta_meta_map_src_param_id_foreign` FOREIGN KEY (`src_param_id`) REFERENCES `meta_params` (`id`) ON DELETE CASCADE,
  CONSTRAINT `meta_meta_map_trg_meta_id_foreign` FOREIGN KEY (`trg_meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `meta_meta_map_trg_param_id_foreign` FOREIGN KEY (`trg_param_id`) REFERENCES `meta_params` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `meta_notification_map` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `notification_id` bigint unsigned NOT NULL,
  `meta_id` bigint unsigned DEFAULT NULL,
  `status_id` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `meta_notification_map_notification_id_unique` (`notification_id`),
  KEY `meta_notification_map_meta_id_foreign` (`meta_id`),
  KEY `meta_notification_map_status_id_foreign` (`status_id`),
  CONSTRAINT `meta_notification_map_meta_id_foreign` FOREIGN KEY (`meta_id`) REFERENCES `metas` (`id`) ON DELETE SET NULL,
  CONSTRAINT `meta_notification_map_notification_id_foreign` FOREIGN KEY (`notification_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `meta_notification_map_status_id_foreign` FOREIGN KEY (`status_id`) REFERENCES `wfm_status` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `meta_param_map` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `meta_map_id` bigint unsigned NOT NULL,
  `src_param_id` bigint unsigned NOT NULL,
  `trg_param_id` bigint unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `meta_param_map_meta_map_id_trg_param_id_unique` (`meta_map_id`,`trg_param_id`),
  KEY `meta_param_map_src_param_id_foreign` (`src_param_id`),
  KEY `meta_param_map_trg_param_id_foreign` (`trg_param_id`),
  CONSTRAINT `meta_param_map_meta_map_id_foreign` FOREIGN KEY (`meta_map_id`) REFERENCES `meta_meta_map` (`id`) ON DELETE CASCADE,
  CONSTRAINT `meta_param_map_src_param_id_foreign` FOREIGN KEY (`src_param_id`) REFERENCES `meta_params` (`id`) ON DELETE CASCADE,
  CONSTRAINT `meta_param_map_trg_param_id_foreign` FOREIGN KEY (`trg_param_id`) REFERENCES `meta_params` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `meta_params` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `order_number` int NOT NULL,
  `field_path` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `param_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `column_path` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `label_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `data_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `data_mask` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `render_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `position` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `icon_cls` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `main_meta_id` bigint unsigned NOT NULL,
  `parent_id` bigint unsigned DEFAULT NULL,
  `ref_meta_id` bigint unsigned DEFAULT NULL,
  `display_field` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `value_field` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_primary` tinyint(1) NOT NULL DEFAULT '0',
  `is_label` tinyint(1) NOT NULL DEFAULT '0',
  `is_parent` tinyint(1) NOT NULL DEFAULT '0',
  `is_show` tinyint(1) NOT NULL DEFAULT '1',
  `is_required` tinyint(1) NOT NULL DEFAULT '0',
  `is_criteria` tinyint(1) NOT NULL DEFAULT '0',
  `is_unique` tinyint(1) NOT NULL DEFAULT '0',
  `is_merge` tinyint(1) NOT NULL DEFAULT '0',
  `is_select` tinyint(1) NOT NULL DEFAULT '0',
  `is_mandatory_criteria` tinyint(1) NOT NULL DEFAULT '0',
  `default_value` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `min_value` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_value` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `column_width` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `expression_string` text COLLATE utf8mb4_unicode_ci,
  `group_type` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `json_config` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `meta_params_ref_meta_id_foreign` (`ref_meta_id`),
  KEY `meta_params_parent_id_foreign` (`parent_id`),
  KEY `meta_params_main_meta_id_parent_id_order_number_index` (`main_meta_id`,`parent_id`,`order_number`),
  CONSTRAINT `meta_params_main_meta_id_foreign` FOREIGN KEY (`main_meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `meta_params_parent_id_foreign` FOREIGN KEY (`parent_id`) REFERENCES `meta_params` (`id`) ON DELETE CASCADE,
  CONSTRAINT `meta_params_ref_meta_id_foreign` FOREIGN KEY (`ref_meta_id`) REFERENCES `metas` (`id`) ON DELETE SET NULL,
  CONSTRAINT `meta_params_chk_1` CHECK (json_valid(`json_config`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `meta_permissions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `meta_id` bigint unsigned NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  `can_view` tinyint(1) NOT NULL DEFAULT '1',
  `can_create` tinyint(1) NOT NULL DEFAULT '0',
  `can_edit` tinyint(1) NOT NULL DEFAULT '0',
  `can_delete` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `meta_permissions_meta_id_role_id_unique` (`meta_id`,`role_id`),
  KEY `meta_permissions_role_id_foreign` (`role_id`),
  CONSTRAINT `meta_permissions_meta_id_foreign` FOREIGN KEY (`meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `meta_permissions_role_id_foreign` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `meta_process_behaviour` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `workflow_id` bigint unsigned NOT NULL,
  `source_path` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `target_path` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `meta_process_behaviour_workflow_id_foreign` (`workflow_id`),
  CONSTRAINT `meta_process_behaviour_workflow_id_foreign` FOREIGN KEY (`workflow_id`) REFERENCES `meta_process_workflow` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `meta_process_transition` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `main_process_id` bigint unsigned NOT NULL,
  `source_id` bigint unsigned DEFAULT NULL,
  `target_id` bigint unsigned NOT NULL,
  `criteria` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `meta_process_transition_main_process_id_foreign` (`main_process_id`),
  KEY `meta_process_transition_source_id_foreign` (`source_id`),
  KEY `meta_process_transition_target_id_foreign` (`target_id`),
  CONSTRAINT `meta_process_transition_main_process_id_foreign` FOREIGN KEY (`main_process_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `meta_process_transition_source_id_foreign` FOREIGN KEY (`source_id`) REFERENCES `meta_process_workflow` (`id`) ON DELETE CASCADE,
  CONSTRAINT `meta_process_transition_target_id_foreign` FOREIGN KEY (`target_id`) REFERENCES `meta_process_workflow` (`id`) ON DELETE CASCADE,
  CONSTRAINT `meta_process_transition_chk_1` CHECK (json_valid(`criteria`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `meta_process_workflow` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `main_process_id` bigint unsigned NOT NULL,
  `process_id` bigint unsigned NOT NULL,
  `order_number` int NOT NULL DEFAULT '0',
  `pos_x` int DEFAULT NULL,
  `pos_y` int DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `meta_process_workflow_main_process_id_foreign` (`main_process_id`),
  KEY `meta_process_workflow_process_id_foreign` (`process_id`),
  CONSTRAINT `meta_process_workflow_main_process_id_foreign` FOREIGN KEY (`main_process_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `meta_process_workflow_process_id_foreign` FOREIGN KEY (`process_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `meta_schedules` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `schedule_id` bigint unsigned NOT NULL,
  `process_id` bigint unsigned NOT NULL,
  `view_id` bigint unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `meta_schedules_schedule_id_foreign` (`schedule_id`),
  KEY `meta_schedules_process_id_foreign` (`process_id`),
  KEY `meta_schedules_view_id_foreign` (`view_id`),
  CONSTRAINT `meta_schedules_process_id_foreign` FOREIGN KEY (`process_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `meta_schedules_schedule_id_foreign` FOREIGN KEY (`schedule_id`) REFERENCES `schedules` (`id`) ON DELETE CASCADE,
  CONSTRAINT `meta_schedules_view_id_foreign` FOREIGN KEY (`view_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `meta_shares` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `meta_id` bigint unsigned NOT NULL,
  `user_id` bigint unsigned NOT NULL,
  `shared_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `meta_shares_meta_id_user_id_unique` (`meta_id`,`user_id`),
  KEY `meta_shares_user_id_index` (`user_id`),
  CONSTRAINT `meta_shares_meta_id_foreign` FOREIGN KEY (`meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `meta_stars` (
  `user_id` bigint unsigned NOT NULL,
  `meta_id` bigint unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`user_id`,`meta_id`),
  KEY `meta_stars_meta_id_foreign` (`meta_id`),
  CONSTRAINT `meta_stars_meta_id_foreign` FOREIGN KEY (`meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `meta_structures` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `meta_id` bigint unsigned NOT NULL,
  `table_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `columns` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `applied_at` timestamp NULL DEFAULT NULL,
  `applied_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `meta_structures_meta_id_unique` (`meta_id`),
  UNIQUE KEY `meta_structures_table_name_unique` (`table_name`),
  CONSTRAINT `meta_structures_meta_id_foreign` FOREIGN KEY (`meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `meta_structures_chk_1` CHECK (json_valid(`columns`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `meta_styles` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `meta_id` bigint unsigned NOT NULL,
  `param_id` bigint unsigned DEFAULT NULL,
  `order_number` int unsigned NOT NULL DEFAULT '1',
  `criteria` text COLLATE utf8mb4_unicode_ci,
  `text_style` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `text_color` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `background_color` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `meta_styles_param_id_foreign` (`param_id`),
  KEY `meta_styles_meta_id_order_number_index` (`meta_id`,`order_number`),
  CONSTRAINT `meta_styles_meta_id_foreign` FOREIGN KEY (`meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `meta_styles_param_id_foreign` FOREIGN KEY (`param_id`) REFERENCES `meta_params` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `meta_tag_map` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `meta_id` bigint unsigned NOT NULL,
  `tag_id` bigint unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `meta_tag_map_meta_id_tag_id_unique` (`meta_id`,`tag_id`),
  KEY `meta_tag_map_tag_id_foreign` (`tag_id`),
  CONSTRAINT `meta_tag_map_meta_id_foreign` FOREIGN KEY (`meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `meta_tag_map_tag_id_foreign` FOREIGN KEY (`tag_id`) REFERENCES `tags` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `meta_types` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `parent_id` bigint unsigned DEFAULT NULL,
  `code` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `description` text COLLATE utf8mb4_unicode_ci,
  PRIMARY KEY (`id`),
  UNIQUE KEY `meta_types_code_unique` (`code`),
  KEY `meta_types_parent_id_foreign` (`parent_id`),
  CONSTRAINT `meta_types_parent_id_foreign` FOREIGN KEY (`parent_id`) REFERENCES `meta_types` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `meta_versions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `meta_id` bigint unsigned NOT NULL,
  `version_no` int unsigned NOT NULL,
  `code` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `snapshot` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `hash` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `is_auto` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `meta_versions_meta_id_version_no_unique` (`meta_id`,`version_no`),
  KEY `meta_versions_created_by_foreign` (`created_by`),
  KEY `meta_versions_meta_id_index` (`meta_id`),
  KEY `meta_versions_meta_id_hash_index` (`meta_id`,`hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `meta_views` (
  `user_id` bigint unsigned NOT NULL,
  `meta_id` bigint unsigned NOT NULL,
  `viewed_at` timestamp NOT NULL,
  PRIMARY KEY (`user_id`,`meta_id`),
  KEY `meta_views_meta_id_foreign` (`meta_id`),
  KEY `meta_views_user_id_viewed_at_index` (`user_id`,`viewed_at`),
  CONSTRAINT `meta_views_meta_id_foreign` FOREIGN KEY (`meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `metas` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `label_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `is_log` tinyint(1) NOT NULL DEFAULT '0',
  `is_public` tinyint(1) NOT NULL DEFAULT '0',
  `is_open` tinyint(1) NOT NULL DEFAULT '0',
  `created_by` bigint unsigned DEFAULT NULL,
  `updated_by` bigint unsigned DEFAULT NULL,
  `ref_meta_id` bigint unsigned DEFAULT NULL,
  `path` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `style` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `filter_layout` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `description` text COLLATE utf8mb4_unicode_ci,
  `table_name` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `image_path` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cover_path` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `background_path` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `query_string` longtext COLLATE utf8mb4_unicode_ci,
  `json_config` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `type_id` bigint unsigned DEFAULT NULL,
  `sub_meta_type_id` bigint unsigned DEFAULT NULL,
  `widget_id` bigint unsigned DEFAULT NULL,
  `load_expression_string` longtext COLLATE utf8mb4_unicode_ci,
  `event_expression_string` longtext COLLATE utf8mb4_unicode_ci,
  `before_save_expression_string` longtext COLLATE utf8mb4_unicode_ci,
  `after_save_expression_string` longtext COLLATE utf8mb4_unicode_ci,
  `var_fnc_expression_string` longtext COLLATE utf8mb4_unicode_ci,
  `service_url` varchar(2048) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `service_headers` text COLLATE utf8mb4_unicode_ci,
  `service_query` text COLLATE utf8mb4_unicode_ci,
  `service_list_path` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `service_total_path` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `service_record_path` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `service_update_method` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `service_list_body` text COLLATE utf8mb4_unicode_ci,
  PRIMARY KEY (`id`),
  UNIQUE KEY `metas_code_unique` (`code`),
  KEY `metas_created_by_foreign` (`created_by`),
  KEY `metas_updated_by_foreign` (`updated_by`),
  KEY `metas_ref_meta_id_foreign` (`ref_meta_id`),
  KEY `metas_type_id_foreign` (`type_id`),
  KEY `metas_widget_id_foreign` (`widget_id`),
  KEY `metas_table_name_index` (`table_name`),
  KEY `metas_sub_meta_type_id_foreign` (`sub_meta_type_id`),
  CONSTRAINT `metas_ref_meta_id_foreign` FOREIGN KEY (`ref_meta_id`) REFERENCES `metas` (`id`) ON DELETE SET NULL,
  CONSTRAINT `metas_sub_meta_type_id_foreign` FOREIGN KEY (`sub_meta_type_id`) REFERENCES `meta_types` (`id`) ON DELETE SET NULL,
  CONSTRAINT `metas_type_id_foreign` FOREIGN KEY (`type_id`) REFERENCES `meta_types` (`id`),
  CONSTRAINT `metas_widget_id_foreign` FOREIGN KEY (`widget_id`) REFERENCES `widgets` (`id`) ON DELETE SET NULL,
  CONSTRAINT `metas_chk_1` CHECK (json_valid(`json_config`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `patch_installs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `patch_code` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `patch_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` text COLLATE utf8mb4_unicode_ci,
  `hash` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `source` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `released_at` timestamp NULL DEFAULT NULL,
  `existing` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `result` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `package` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `installed_by` bigint unsigned DEFAULT NULL,
  `installed_at` timestamp NULL DEFAULT NULL,
  `rolled_back_at` timestamp NULL DEFAULT NULL,
  `rolled_back_by` bigint unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `patch_installs_installed_by_foreign` (`installed_by`),
  KEY `patch_installs_rolled_back_by_foreign` (`rolled_back_by`),
  KEY `patch_installs_hash_index` (`hash`),
  CONSTRAINT `patch_installs_chk_1` CHECK (json_valid(`result`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `patch_metas` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `patch_id` bigint unsigned NOT NULL,
  `meta_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `patch_metas_patch_id_meta_id_unique` (`patch_id`,`meta_id`),
  KEY `patch_metas_meta_id_foreign` (`meta_id`),
  CONSTRAINT `patch_metas_meta_id_foreign` FOREIGN KEY (`meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `patch_metas_patch_id_foreign` FOREIGN KEY (`patch_id`) REFERENCES `patches` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `patches` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` text COLLATE utf8mb4_unicode_ci,
  `with_used` tinyint(1) NOT NULL DEFAULT '0',
  `data_tables` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `status` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'draft',
  `package` longtext COLLATE utf8mb4_unicode_ci,
  `hash` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `released_at` timestamp NULL DEFAULT NULL,
  `released_by` bigint unsigned DEFAULT NULL,
  `created_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `patches_code_unique` (`code`),
  KEY `patches_released_by_foreign` (`released_by`),
  KEY `patches_created_by_foreign` (`created_by`),
  CONSTRAINT `patches_chk_1` CHECK (json_valid(`data_tables`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `payment_requests` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `integration_id` bigint unsigned NOT NULL,
  `meta_id` bigint unsigned NOT NULL,
  `record_id` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `amount` decimal(18,2) NOT NULL,
  `currency` varchar(3) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'MNT',
  `description` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `provider` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `invoice_id` varchar(128) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `qr_text` text COLLATE utf8mb4_unicode_ci,
  `qr_image` mediumtext COLLATE utf8mb4_unicode_ci,
  `pay_url` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `app_links` json DEFAULT NULL,
  `callback_token` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `paid_amount` decimal(18,2) DEFAULT NULL,
  `provider_payment_id` varchar(128) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `paid_at` datetime DEFAULT NULL,
  `checked_at` datetime DEFAULT NULL,
  `error` text COLLATE utf8mb4_unicode_ci,
  `created_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `payment_requests_callback_token_unique` (`callback_token`),
  KEY `payment_requests_meta_id_record_id_index` (`meta_id`,`record_id`),
  KEY `payment_requests_status_created_at_index` (`status`,`created_at`),
  KEY `payment_requests_integration_id_index` (`integration_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `record_log` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `meta_id` bigint unsigned DEFAULT NULL,
  `table_name` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `record_id` bigint unsigned NOT NULL,
  `action` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `changes` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `snapshot` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `user_id` bigint unsigned DEFAULT NULL,
  `source` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'form',
  `batch_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `record_log_user_id_foreign` (`user_id`),
  KEY `record_log_table_name_record_id_id_index` (`table_name`,`record_id`,`id`),
  KEY `record_log_meta_id_created_at_index` (`meta_id`,`created_at`),
  KEY `record_log_batch_id_index` (`batch_id`),
  CONSTRAINT `record_log_meta_id_foreign` FOREIGN KEY (`meta_id`) REFERENCES `metas` (`id`) ON DELETE SET NULL,
  CONSTRAINT `record_log_chk_1` CHECK (json_valid(`changes`)),
  CONSTRAINT `record_log_chk_2` CHECK (json_valid(`snapshot`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `role_log` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `role_id` bigint unsigned NOT NULL,
  `action` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `changes` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `user_id` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `role_log_user_id_foreign` (`user_id`),
  KEY `role_log_role_id_id_index` (`role_id`,`id`),
  CONSTRAINT `role_log_role_id_foreign` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `role_log_chk_1` CHECK (json_valid(`changes`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `roles` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` text COLLATE utf8mb4_unicode_ci,
  `features` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `roles_code_unique` (`code`),
  CONSTRAINT `roles_chk_1` CHECK (json_valid(`features`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `schedules` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `schedules_code_unique` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `session_values` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `path` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `query` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `param` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `session_values_path_unique` (`path`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `sheet_syncs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `meta_id` bigint unsigned NOT NULL,
  `integration_id` bigint unsigned NOT NULL,
  `spreadsheet_id` varchar(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sheet_name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `mode` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'replace',
  `schedule` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `last_synced_at` datetime DEFAULT NULL,
  `last_rows` int unsigned DEFAULT NULL,
  `last_error` text COLLATE utf8mb4_unicode_ci,
  `created_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `sheet_syncs_meta_id_index` (`meta_id`),
  KEY `sheet_syncs_integration_id_index` (`integration_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `site_domains` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `site_meta_id` bigint unsigned NOT NULL,
  `host` varchar(190) COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_primary` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `site_domains_host_unique` (`host`),
  KEY `site_domains_site_meta_id_foreign` (`site_meta_id`),
  CONSTRAINT `site_domains_site_meta_id_foreign` FOREIGN KEY (`site_meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `site_releases` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `site_meta_id` bigint unsigned NOT NULL,
  `param_id` bigint unsigned DEFAULT NULL,
  `page_meta_id` bigint unsigned DEFAULT NULL,
  `path` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `snapshot` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `hash` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `checks` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `note` text COLLATE utf8mb4_unicode_ci,
  `restored_from_id` bigint unsigned DEFAULT NULL,
  `publish_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `published_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `site_releases_site_meta_id_foreign` (`site_meta_id`),
  KEY `site_releases_page_meta_id_foreign` (`page_meta_id`),
  KEY `site_releases_restored_from_id_foreign` (`restored_from_id`),
  KEY `site_releases_published_by_foreign` (`published_by`),
  KEY `site_releases_param_id_publish_at_index` (`param_id`,`publish_at`),
  KEY `site_releases_publish_at_index` (`publish_at`),
  CONSTRAINT `site_releases_page_meta_id_foreign` FOREIGN KEY (`page_meta_id`) REFERENCES `metas` (`id`) ON DELETE SET NULL,
  CONSTRAINT `site_releases_param_id_foreign` FOREIGN KEY (`param_id`) REFERENCES `meta_params` (`id`) ON DELETE SET NULL,
  CONSTRAINT `site_releases_restored_from_id_foreign` FOREIGN KEY (`restored_from_id`) REFERENCES `site_releases` (`id`) ON DELETE SET NULL,
  CONSTRAINT `site_releases_site_meta_id_foreign` FOREIGN KEY (`site_meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `site_releases_chk_1` CHECK (json_valid(`snapshot`)),
  CONSTRAINT `site_releases_chk_2` CHECK (json_valid(`checks`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `site_visits` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `site_meta_id` bigint unsigned NOT NULL,
  `path` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `day` date NOT NULL,
  `views` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `site_visits_site_meta_id_path_day_unique` (`site_meta_id`,`path`,`day`),
  KEY `site_visits_site_meta_id_day_index` (`site_meta_id`,`day`),
  CONSTRAINT `site_visits_site_meta_id_foreign` FOREIGN KEY (`site_meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `sms_messages` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `to_number` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `body` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'queued',
  `send_before` datetime DEFAULT NULL,
  `attempts` tinyint unsigned NOT NULL DEFAULT '0',
  `provider` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `provider_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `error` text COLLATE utf8mb4_unicode_ci,
  `source` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `record_table` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `record_id` bigint unsigned DEFAULT NULL,
  `sent_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `sms_messages_record_table_record_id_index` (`record_table`,`record_id`),
  KEY `sms_messages_status_index` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `social_contacts` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `integration_id` bigint unsigned NOT NULL,
  `platform` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sender_id` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `username` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `picture` text COLLATE utf8mb4_unicode_ci,
  `chat_id` bigint unsigned DEFAULT NULL,
  `last_incoming_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `social_contacts_integration_id_platform_sender_id_unique` (`integration_id`,`platform`,`sender_id`),
  KEY `social_contacts_chat_id_index` (`chat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `tags` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `color` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tags_name_unique` (`name`),
  KEY `tags_created_by_foreign` (`created_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `translations` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `meta_id` bigint unsigned NOT NULL,
  `table_name` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `row_id` bigint unsigned NOT NULL,
  `field` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `locale` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `value` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `translations_table_name_row_id_field_locale_unique` (`table_name`,`row_id`,`field`,`locale`),
  KEY `translations_meta_id_locale_index` (`meta_id`,`locale`),
  CONSTRAINT `translations_meta_id_foreign` FOREIGN KEY (`meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `user_notifications` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `notification_meta_id` bigint unsigned DEFAULT NULL,
  `type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'info',
  `title` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `body` text COLLATE utf8mb4_unicode_ci,
  `link` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email_status` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email_error` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `emailed_at` timestamp NULL DEFAULT NULL,
  `read_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `user_notifications_user_id_read_at_index` (`user_id`,`read_at`),
  KEY `user_notifications_notification_meta_id_foreign` (`notification_meta_id`),
  CONSTRAINT `user_notifications_notification_meta_id_foreign` FOREIGN KEY (`notification_meta_id`) REFERENCES `metas` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `user_roles` (
  `user_id` bigint unsigned NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`user_id`,`role_id`),
  KEY `user_roles_role_id_foreign` (`role_id`),
  CONSTRAINT `user_roles_role_id_foreign` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `wfm_status` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `workflow_meta_id` bigint unsigned DEFAULT NULL,
  `color` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `meta_id` bigint unsigned DEFAULT NULL,
  `label_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `wfm_status_workflow_meta_id_code_unique` (`workflow_meta_id`,`code`),
  KEY `wfm_status_meta_id_foreign` (`meta_id`),
  CONSTRAINT `wfm_status_meta_id_foreign` FOREIGN KEY (`meta_id`) REFERENCES `metas` (`id`) ON DELETE SET NULL,
  CONSTRAINT `wfm_status_workflow_meta_id_foreign` FOREIGN KEY (`workflow_meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `wfm_status_log` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `workflow_meta_id` bigint unsigned NOT NULL,
  `record_id` bigint unsigned NOT NULL,
  `status_id` bigint unsigned NOT NULL,
  `created_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `prev_status_id` bigint unsigned DEFAULT NULL,
  `time_spent` bigint unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `wfm_status_log_status_id_foreign` (`status_id`),
  KEY `wfm_status_log_created_by_foreign` (`created_by`),
  KEY `wfm_status_log_prev_status_id_foreign` (`prev_status_id`),
  KEY `wfm_status_log_workflow_meta_id_record_id_index` (`workflow_meta_id`,`record_id`),
  CONSTRAINT `wfm_status_log_prev_status_id_foreign` FOREIGN KEY (`prev_status_id`) REFERENCES `wfm_status` (`id`),
  CONSTRAINT `wfm_status_log_status_id_foreign` FOREIGN KEY (`status_id`) REFERENCES `wfm_status` (`id`),
  CONSTRAINT `wfm_status_log_workflow_meta_id_foreign` FOREIGN KEY (`workflow_meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `wfm_status_permissions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `status_id` bigint unsigned NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  `can_enter` tinyint(1) NOT NULL DEFAULT '0',
  `can_see` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `wfm_status_permissions_status_id_role_id_unique` (`status_id`,`role_id`),
  KEY `wfm_status_permissions_role_id_foreign` (`role_id`),
  CONSTRAINT `wfm_status_permissions_role_id_foreign` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `wfm_status_permissions_status_id_foreign` FOREIGN KEY (`status_id`) REFERENCES `wfm_status` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `wfm_transition` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `prev_status_id` bigint unsigned DEFAULT NULL,
  `next_status_id` bigint unsigned NOT NULL,
  `criteria` text COLLATE utf8mb4_unicode_ci,
  `prev_id` bigint unsigned DEFAULT NULL,
  `next_id` bigint unsigned DEFAULT NULL,
  `source_id` bigint unsigned DEFAULT NULL,
  `is_transition` tinyint(1) NOT NULL DEFAULT '1',
  `workflow_meta_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`id`),
  KEY `wfm_transition_prev_status_id_foreign` (`prev_status_id`),
  KEY `wfm_transition_next_status_id_foreign` (`next_status_id`),
  KEY `wfm_transition_prev_id_foreign` (`prev_id`),
  KEY `wfm_transition_next_id_foreign` (`next_id`),
  KEY `wfm_transition_source_id_foreign` (`source_id`),
  KEY `wfm_transition_workflow_meta_id_foreign` (`workflow_meta_id`),
  CONSTRAINT `wfm_transition_next_id_foreign` FOREIGN KEY (`next_id`) REFERENCES `wfm_transition` (`id`) ON DELETE SET NULL,
  CONSTRAINT `wfm_transition_next_status_id_foreign` FOREIGN KEY (`next_status_id`) REFERENCES `wfm_status` (`id`) ON DELETE CASCADE,
  CONSTRAINT `wfm_transition_prev_id_foreign` FOREIGN KEY (`prev_id`) REFERENCES `wfm_transition` (`id`) ON DELETE SET NULL,
  CONSTRAINT `wfm_transition_prev_status_id_foreign` FOREIGN KEY (`prev_status_id`) REFERENCES `wfm_status` (`id`) ON DELETE CASCADE,
  CONSTRAINT `wfm_transition_source_id_foreign` FOREIGN KEY (`source_id`) REFERENCES `metas` (`id`) ON DELETE SET NULL,
  CONSTRAINT `wfm_transition_workflow_meta_id_foreign` FOREIGN KEY (`workflow_meta_id`) REFERENCES `metas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `wfm_transition_roles` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `transition_id` bigint unsigned NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `wfm_transition_roles_transition_id_role_id_unique` (`transition_id`,`role_id`),
  KEY `wfm_transition_roles_role_id_foreign` (`role_id`),
  CONSTRAINT `wfm_transition_roles_role_id_foreign` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `wfm_transition_roles_transition_id_foreign` FOREIGN KEY (`transition_id`) REFERENCES `wfm_transition` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE TABLE `widgets` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `category` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Content',
  `renderer` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `template_meta_id` bigint unsigned DEFAULT NULL,
  `icon` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `description` text COLLATE utf8mb4_unicode_ci,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `order_number` int NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `widgets_code_unique` (`code`),
  KEY `widgets_template_meta_id_foreign` (`template_meta_id`),
  CONSTRAINT `widgets_template_meta_id_foreign` FOREIGN KEY (`template_meta_id`) REFERENCES `metas` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
-- @@
CREATE FUNCTION `config_get`(p_code VARCHAR(191)) RETURNS text CHARSET utf8mb4 COLLATE utf8mb4_unicode_ci
    READS SQL DATA
BEGIN
                DECLARE v TEXT DEFAULT NULL;
                SELECT COALESCE(cv.value, u.value) INTO v
FROM config c
JOIN config_user_value u ON u.config_id = c.id AND u.user_id IS NULL
LEFT JOIN config_value cv ON cv.id = u.config_value_id AND cv.config_id = c.id
WHERE c.code = p_code
ORDER BY  u.id
LIMIT 1;
                RETURN v;
            END
-- @@
CREATE FUNCTION `config_get_user`(p_code VARCHAR(191), p_user BIGINT UNSIGNED) RETURNS text CHARSET utf8mb4 COLLATE utf8mb4_unicode_ci
    READS SQL DATA
BEGIN
                DECLARE v TEXT DEFAULT NULL;
                SELECT COALESCE(cv.value, u.value) INTO v
FROM config c
JOIN config_user_value u ON u.config_id = c.id AND (u.user_id = p_user OR u.user_id IS NULL)
LEFT JOIN config_value cv ON cv.id = u.config_value_id AND cv.config_id = c.id
WHERE c.code = p_code
ORDER BY u.user_id IS NULL, u.id
LIMIT 1;
                RETURN v;
            END
-- @@
CREATE TRIGGER `config_user_value_check_insert` BEFORE INSERT ON `config_user_value` FOR EACH ROW BEGIN
                    IF NEW.config_value_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM config_value v WHERE v.id = NEW.config_value_id AND v.config_id = NEW.config_id) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'That value belongs to another setting.';
                    END IF;
                    IF NEW.config_value_id IS NULL AND (SELECT c.value_type FROM config c WHERE c.id = NEW.config_id) = 'integer'
                       AND NOT (TRIM(COALESCE(NEW.value, '')) REGEXP '^[0-9]+$') THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This setting takes a whole number.';
                    END IF;
                END
-- @@
CREATE TRIGGER `config_user_value_check_update` BEFORE UPDATE ON `config_user_value` FOR EACH ROW BEGIN
                    IF NEW.config_value_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM config_value v WHERE v.id = NEW.config_value_id AND v.config_id = NEW.config_id) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'That value belongs to another setting.';
                    END IF;
                    IF NEW.config_value_id IS NULL AND (SELECT c.value_type FROM config c WHERE c.id = NEW.config_id) = 'integer'
                       AND NOT (TRIM(COALESCE(NEW.value, '')) REGEXP '^[0-9]+$') THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This setting takes a whole number.';
                    END IF;
                END
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('1', NULL, 'app', 'App', '1', 'An application with a menu that links to its screens.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('2', NULL, 'datagrid', 'Data grid', '1', 'A table of records with columns, sorting and filters.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('3', NULL, 'form', 'Form', '1', 'Fields for creating or editing one record.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('4', NULL, 'calendar', 'Calendar', '1', 'Records shown as events on a calendar.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('5', NULL, 'tabs', 'Tabs', '1', 'Several screens grouped under tabs.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('31', NULL, 'gantt', 'Gantt chart', '1', 'Records shown as bars on a timeline, like project tasks.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('55', NULL, 'get', 'Get', '1', 'A query that decides the values a form opens with.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('90', NULL, 'workflow', 'Workflow', '1', 'Statuses and the moves between them, for the records of a table.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('106', NULL, 'dashboard', 'Dashboard', '1', 'A layout of charts, each placed and sized on a grid.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('107', NULL, 'chart', 'Chart', '1', 'Numbers from a table or query, drawn as a chart or a single figure.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('126', NULL, 'statement', 'Statement', '1', 'Records grouped by columns, with subtotals and a grand total, to print or export.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('127', NULL, 'report', 'Report', '1', 'A printable document for one record, such as a purchase order.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('150', NULL, 'excel_import', 'Excel import', '1', 'Loads the rows of an Excel file into a table, each column mapped and checked by a row.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('163', NULL, 'page', 'Page', '1', 'A page built from widgets: headings, text, images, buttons, charts and grids.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('164', NULL, 'widget', 'Widget', '1', 'One widget from the library, with its settings, placed on pages.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('193', NULL, 'widget_template', 'Widget template', '1', 'The parts of a composite widget, laid out like a page.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('209', NULL, 'notification', 'Notification', '1', 'A message sent to people when records are added, changed or move to a status.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('243', NULL, 'workspace', 'Workspace', '1', 'One record and everything about it, such as a tender with its items, bidders and evaluation.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('244', NULL, 'matrix', 'Matrix', '1', 'A value for each pair of records from two grids, such as each bidder’s price for each item.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('281', NULL, 'stage_query', 'Stage query', '1', 'SQL that changes data (INSERT, UPDATE, DELETE) with named parameters, run by hand, after a form saves or on a schedule.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('421', NULL, 'query', 'Query', '1', 'A SELECT drawn by dragging tables and views, joining them and picking columns, filters, groups and order; grids and other queries read it.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('463', NULL, 'theme', 'Theme', '1', 'How the app looks: brand colour, greys, corners, font and size, in light and dark. Users pick one; one is the default, and an app can have its own.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('485', NULL, 'website', 'Website', '1', 'A public website: pages from the page builder with addresses, a menu, its own domains, publishing and visit counts.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('624', NULL, 'screen', 'Screen', '1', 'A built-in screen of the system, such as market contracts, placed in an app’s menu like any other meta.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('673', NULL, 'structure', 'Structure', '1', 'A database table: its params are the columns. Apply to database creates the table, then adds and changes columns.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('675', NULL, 'menu_style', 'Menu style', '1', 'A look for an app’s side menu: background, edge, corners, gap, width and items. Made once, picked by any app.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('677', NULL, 'project', 'Project', '1', 'A set of metas worked on together, in folders: its params map the metas to it. Opened in the project manager.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('678', '107', 'chart_column', 'Columns', '1', 'A chart drawn as Columns.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('679', '107', 'chart_bar', 'Bars', '1', 'A chart drawn as Bars.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('680', '107', 'chart_line', 'Line', '1', 'A chart drawn as Line.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('681', '107', 'chart_area', 'Area', '1', 'A chart drawn as Area.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('682', '107', 'chart_pie', 'Pie', '1', 'A chart drawn as Pie.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('683', '107', 'chart_donut', 'Donut', '1', 'A chart drawn as Donut.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('684', '107', 'chart_kpi', 'Figure', '1', 'A chart drawn as Figure.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('685', '107', 'chart_table', 'Table', '1', 'A chart drawn as Table.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('686', '150', 'excel_import_insert', 'Add rows', '1', NULL)
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('687', '150', 'excel_import_update', 'Update rows', '1', NULL)
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('688', '150', 'excel_import_upsert', 'Add or update rows', '1', NULL)
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('689', NULL, 'widget_def', 'Widget settings', '1', 'A library widget\'s settings, one param each.')
-- @@
INSERT INTO `meta_types` (`id`, `parent_id`, `code`, `name`, `is_active`, `description`) VALUES ('690', NULL, 'map', 'Map', '1', 'Records shown as pins on a map.')
-- @@
INSERT INTO `languages` (`id`, `code`, `name`, `is_source`, `is_default`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('1', 'en', 'English', '1', '1', '1', '1', '2026-10-25 16:26:50', '2026-10-27 07:15:05')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('1', 'section', 'Section', 'Layout', 'section', NULL, 'layout', 'A box that holds other widgets, with an optional title and background.', '1', '1', '2026-10-20 15:19:18', '2026-10-20 15:19:18')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('2', 'divider', 'Divider', 'Layout', 'divider', NULL, 'minus', 'A thin line between parts of the page.', '1', '2', '2026-10-20 15:19:18', '2026-10-20 15:19:18')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('3', 'spacer', 'Spacer', 'Layout', 'spacer', NULL, 'expand', 'Empty space.', '1', '3', '2026-10-20 15:19:18', '2026-10-20 15:19:18')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('4', 'hero', 'Banner', 'Content', 'hero', NULL, 'star', 'A large title and message with a button, to open a page.', '1', '4', '2026-10-20 15:19:18', '2026-10-20 15:19:18')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('5', 'heading', 'Heading', 'Content', 'heading', NULL, 'type', 'A title, with an optional line under it.', '1', '5', '2026-10-20 15:19:18', '2026-10-20 15:19:18')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('6', 'text', 'Text', 'Content', 'text', NULL, 'align-left', 'Paragraphs of text. A blank line starts a new paragraph.', '1', '6', '2026-10-20 15:19:18', '2026-10-20 15:19:18')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('7', 'image', 'Image', 'Content', 'image', NULL, 'image', 'A picture from a web address.', '1', '7', '2026-10-20 15:19:18', '2026-10-20 15:19:18')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('8', 'callout', 'Callout', 'Content', 'callout', NULL, 'info', 'A coloured note that stands out.', '1', '17', '2026-10-20 15:19:18', '2026-10-31 07:10:36')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('9', 'list', 'Feature list', 'Content', 'list', NULL, 'list', 'Short points, each with a title and a line of text.', '1', '18', '2026-10-20 15:19:18', '2026-10-31 07:10:36')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('10', 'button', 'Button', 'Navigation', 'button', NULL, 'cursor', 'A button that opens a screen or a link.', '1', '19', '2026-10-20 15:19:18', '2026-10-31 07:10:36')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('11', 'links', 'Quick links', 'Navigation', 'links', NULL, 'link', 'Tiles that open screens or links.', '1', '20', '2026-10-20 15:19:18', '2026-10-31 07:10:36')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('12', 'stat', 'Figure', 'Data', 'stat', NULL, 'hash', 'One number written in by hand, with a label and a change.', '1', '21', '2026-10-20 15:19:18', '2026-10-31 07:10:36')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('13', 'chart', 'Chart', 'Data', 'chart', NULL, 'chart', 'A chart meta, drawn live.', '1', '22', '2026-10-20 15:19:18', '2026-10-31 07:10:36')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('14', 'datagrid', 'Data grid', 'Data', 'meta', NULL, 'table', 'A grid of records, with its filters and buttons.', '1', '25', '2026-10-20 15:19:18', '2026-10-31 07:10:36')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('15', 'form', 'Form', 'Data', 'meta', NULL, 'form', 'A form to add a record.', '1', '26', '2026-10-20 15:19:18', '2026-10-31 07:10:36')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('16', 'screen', 'Any screen', 'Data', 'meta', NULL, 'layers', 'Any meta: a calendar, statement, dashboard, tabs…', '1', '28', '2026-10-20 15:19:18', '2026-10-31 07:10:36')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('17', 'iframe', 'Web page', 'Data', 'iframe', NULL, 'globe', 'Another web page or video, shown in a frame.', '1', '29', '2026-10-20 15:19:18', '2026-10-31 07:10:36')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('18', 'records', 'Record list', 'Data', 'records', NULL, 'list', 'Records from a grid, each drawn by lines you write with {field} placeholders.', '1', '23', '2026-10-20 15:56:12', '2026-10-31 07:10:36')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('20', 'photo', 'Wide photo', 'Content', 'photo', NULL, 'image', 'A photograph across the whole width, cropped to a wide frame.', '1', '8', '2026-10-28 15:21:02', '2026-10-28 15:21:02')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('21', 'table', 'Table', 'Content', 'table', NULL, 'table', 'Rows and columns you type in: prices, opening hours, sizes.', '1', '9', '2026-10-28 15:21:02', '2026-10-28 15:21:02')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('22', 'schedule', 'Schedule', 'Data', 'schedule', NULL, 'calendar', 'Times from a grid, each with what is on, the spaces left and a Book button.', '1', '24', '2026-10-28 15:21:02', '2026-10-31 07:10:36')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('23', 'carousel', 'Carousel', 'Content', 'carousel', NULL, 'slides', 'Pictures one at a time, with Previous, Next and a dot each. Nothing moves by itself.', '1', '10', '2026-10-28 16:17:14', '2026-10-28 16:17:14')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('24', 'gallery', 'Gallery', 'Content', 'gallery', NULL, 'gallery', 'Pictures on a grid; one opens large when clicked.', '1', '11', '2026-10-28 16:17:14', '2026-10-28 16:17:14')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('25', 'accordion', 'Accordion', 'Content', 'accordion', NULL, 'accordion', 'Questions or topics that open one at a time: an FAQ, opening terms.', '1', '12', '2026-10-28 16:17:14', '2026-10-28 16:17:14')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('26', 'collapse', 'Show more', 'Content', 'collapse', NULL, 'collapse', 'Text hidden under one line until it is opened: small print, the long version.', '1', '13', '2026-10-28 16:17:14', '2026-10-28 16:17:14')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('27', 'tabs', 'Tabs', 'Content', 'tabs', NULL, 'tabs', 'A row of tabs, each showing its own text: by season, by audience, by plan.', '1', '14', '2026-10-28 16:17:14', '2026-10-28 16:17:14')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('28', 'quote', 'Quote', 'Content', 'quote', NULL, 'quote', 'Words someone really said, with their name.', '1', '16', '2026-10-28 16:17:14', '2026-10-31 07:10:36')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('29', 'webform', 'Web form', 'Data', 'webform', NULL, 'send', 'A form drawn in the website’s own look, sent as a new record. Pages in the app show the usual form.', '1', '27', '2026-10-28 16:17:14', '2026-10-31 07:10:36')
-- @@
INSERT INTO `widgets` (`id`, `code`, `name`, `category`, `renderer`, `template_meta_id`, `icon`, `description`, `is_active`, `order_number`, `created_at`, `updated_at`) VALUES ('30', 'social', 'Social links', 'Content', 'social', NULL, 'share', 'The website\'s Instagram, Facebook and other pages, set under the site\'s Settings.', '1', '15', '2026-10-31 07:10:36', '2026-10-31 07:10:36')
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('0001_01_01_000000_create_users_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('0001_01_01_000001_create_cache_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('0001_01_01_000002_create_jobs_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_10_17_030025_create_personal_access_tokens_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_10_17_034136_create_metas_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_10_19_000000_add_parent_id_to_meta_params_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_10_20_000000_create_procurement_demo_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_10_21_000000_create_calendar_demo_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_10_22_000000_create_gantt_demo_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_10_23_000000_create_proc_purchase_order_lines_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_10_24_000000_create_lms_demo_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_10_25_000000_create_meta_actions_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_10_26_000000_create_workflow_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_10_26_132207_add_ui_size_to_users_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_10_27_000000_create_access_and_notification_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_10_28_000000_create_widgets_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_10_29_000000_add_template_meta_id_to_widgets_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_10_30_000000_add_notification_meta_id_to_user_notifications_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_10_30_002251_add_is_open_to_metas_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_10_31_000000_create_schedules_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_01_000000_create_autonumbers_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_01_141343_add_widget_position_to_meta_params_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_02_000000_create_process_workflow_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_02_103844_add_features_to_roles_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_03_000000_create_meta_versions_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_04_000000_create_proc_order_line_deliveries_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_05_000000_create_tender_demo_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_06_000000_create_meta_map_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_07_000000_add_expressions_to_metas_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_08_000000_create_session_values_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_09_000000_add_service_to_metas_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_10_000000_add_service_list_body_to_metas_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_11_000000_create_tags_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_12_000000_create_eam_demo_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_13_000000_create_eam_finance_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_14_000000_add_sales_and_disposals_to_eam_finance', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_15_000000_add_is_auto_to_meta_versions_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_16_000000_create_proc_supplier_terms_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_17_000000_add_supplier_types_to_proc_suppliers', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_18_000000_add_theme_to_users_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_19_000000_create_languages_and_translations', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_20_000000_create_record_log_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_21_000000_create_contents_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_22_000000_add_show_in_toolbar_to_meta_actions', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_23_000000_create_patches_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_24_000000_add_is_public_to_metas', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_25_000000_create_role_log_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_26_000000_add_is_parent_to_meta_params', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_26_000001_add_parent_to_eam_locations', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_27_000000_add_lookup_indexes_to_metas', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_28_000000_add_email_to_user_notifications', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_28_000001_create_social_accounts_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_29_000000_create_site_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_29_000001_create_web_contact_messages_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_29_000002_create_climbing_demo_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_30_000000_create_market_account_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_01_000000_create_market_contract_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_02_000000_create_market_tender_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000000_create_crm_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000001_create_crm_metas', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000002_create_crm_lead_conversion_flow', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000003_create_crm_task_reminders_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000004_create_crm_reports_and_reminders', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000005_fix_crm_task_reminder_link', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000006_merge_crm_services_into_items_with_categories', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000007_create_crm_item_category_metas', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000008_create_cm_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000009_create_cm_metas', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000010_create_crm_customer_types_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000011_create_crm_customer_type_metas', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000012_create_wh_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000013_create_wh_metas', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000014_fix_wh_stock_trigger_and_pick_locations', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000015_create_wand_demo_requests_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000016_create_wand_website_metas', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000017_create_school_site_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000018_create_school_website_metas', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000019_tidy_school_website_events_and_share_images', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000020_add_preferences_to_users_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000021_create_chats_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000022_create_pos_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000023_create_pos_triggers', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000023a_prepare_pos_tag', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000024_create_pos_metas', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000025_create_pos_demo_data', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000026_refine_pos_receipt_and_payments', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000027_create_pay_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000028_create_pay_triggers', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000029_create_pay_metas', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000030_refine_pay_run_register', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000031_create_pay_demo_data', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000032_create_pos_catalogue_grid', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000033_add_data_tables_to_patches_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000034_create_eam_asset_audits', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_03_000035_add_eam_attachments', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000002_drop_foreign_keys_to_users', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000003_add_data_to_chat_messages_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000004_add_position_to_meta_process_workflow_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000005_create_structure_meta_type', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000006_change_expression_string_to_text_on_meta_params_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000007_add_group_type_to_meta_params_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000008_create_consolidate_example', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000009_create_menu_style_meta_type', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000010_add_image_path_to_metas_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000011_create_builder_and_user_apps', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000012_add_cover_path_to_metas_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000013_drop_where_used_screen', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000014_drop_query_builder_screen', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000015_add_deleted_metas_screen', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000016_create_meta_library_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000017_add_meta_library_screens', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000018_create_platform_management_app', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000019_create_website_management_app', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000020_split_user_management_pages', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000021_add_access_list_pages', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000022_add_workflows_page', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000023_create_salon_site_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000024_create_salon_website_metas', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000025_create_salon_crm_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000026_create_salon_crm_metas', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000027_create_salon_crm_demo_data', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000028_create_salon_setup_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000029_create_salon_setup_metas', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000030_add_staff_bookings_to_salon', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000031_create_salon_booking_lookups', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000032_add_client_merge_to_salon', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000033_create_salon_client_merge_metas', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000034_normalize_salon_phones', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000035_move_salon_booking_logic_to_process_flows', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000036_create_sms_messages_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000037_add_salon_sms_reminders', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000038_add_salon_confirmation_texts', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000039_add_salon_client_lookup_to_new_booking', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000040_add_salon_start_limits', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000041_add_salon_booking_services_and_stylist_check', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000042_add_salon_booking_duplicate_services', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000043_salon_crm_sidebar_filters', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000044_add_salon_crm_appointments_tabs', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000045_add_salon_crm_setup_and_clients_tabs', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000046_move_salon_website_lists_into_tabs', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000047_create_config_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000048_move_salon_settings_to_config', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000049_add_salon_booking_category_fill', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000050_add_salon_client_appointments_by_status', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000051_add_salon_calendar_duration_field', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000052_add_salon_calendar_stylist_rows', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000053_add_salon_calendar_sql_colors', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_04_000054_create_meta_calendars_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_05_000001_add_background_path_to_metas_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_07_000001_add_subgrids_to_eam_asset_register', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_08_000000_create_wfm_transition_roles_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_09_000000_add_project_meta_type', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_10_000000_allow_global_wfm_statuses', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_12_000000_move_meta_settings_to_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_12_000001_move_chart_settings_to_params', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_12_000002_chart_kinds_and_settings_in_params', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_12_000003_add_position_to_meta_params', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_12_000004_move_calendar_fields_to_param_positions', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_12_000005_remove_gantt_colour_lists', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_12_000006_remove_calendar_colour_lists', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_12_000007_add_filter_layout_to_metas', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_12_000008_gantt_and_calendar_forms_to_buttons', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_12_000009_remove_grid_card_views', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_12_000010_move_matrix_settings_to_params', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_12_000011_excel_import_modes_and_keys', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_14_000001_widget_settings_as_meta_params', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_15_000001_add_remove_duplicates_to_meta_forms', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_16_000001_create_integrations_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_16_000002_add_integrations_page', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_16_000003_create_chat_posts_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_16_000004_create_sheet_syncs_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_16_000005_create_bank_tables', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_16_000006_add_bank_page', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_16_000007_add_statement_files_to_bank_accounts', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_16_000008_create_payment_requests_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_16_000009_create_exchange_rates_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_16_000010_add_exchange_rates_page', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_16_000011_create_ebarimt_receipts_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_16_000012_create_social_contacts_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_17_000000_create_integrations_app', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_17_000001_create_design_imports_table', 1)
-- @@
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_17_000002_create_map_meta_type', 1)
-- @@
SET FOREIGN_KEY_CHECKS = 1
