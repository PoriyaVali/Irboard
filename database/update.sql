SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS=0;

CREATE TABLE IF NOT EXISTS `failed_jobs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `connection` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `queue` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `payload` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `exception` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `failed_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `migrations` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `migration` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `batch` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `payment_tracks` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `trade_no` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `track_id` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `order_id` bigint(20) unsigned DEFAULT NULL COMMENT 'شناسه سفارش',
  `user_id` bigint(20) unsigned DEFAULT NULL COMMENT 'شناسه کاربر',
  `amount` int(11) NOT NULL DEFAULT '0' COMMENT 'مبلغ',
  `payment_method` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_used` tinyint(1) NOT NULL DEFAULT '0',
  `used_at` timestamp NULL DEFAULT NULL COMMENT 'زمان استفاده',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `payment_tracks_trade_no_track_id_unique` (`trade_no`,`track_id`),
  KEY `payment_tracks_trade_no_index` (`trade_no`),
  KEY `payment_tracks_track_id_index` (`track_id`),
  KEY `payment_tracks_order_id_index` (`order_id`),
  KEY `payment_tracks_user_id_index` (`user_id`),
  KEY `payment_tracks_is_used_index` (`is_used`),
  KEY `payment_tracks_created_at_index` (`created_at`),
  KEY `payment_tracks_is_used_created_at_index` (`is_used`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `settings` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `key` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `value` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `settings_key_unique` (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sms_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_bot_channels` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `channel_id` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'آیدی یا یوزرنیم کانال',
  `title` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `invite_link` varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_bot_panels` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'نام پنل',
  `type` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'marzban' COMMENT 'نوع: marzban, x-ui, s-ui, marzneshin, mikrotik, wg',
  `url` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'آدرس پنل',
  `username` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `password` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `token` text COLLATE utf8mb4_unicode_ci COMMENT 'توکن دسترسی',
  `token_expires_at` timestamp NULL DEFAULT NULL,
  `sub_link` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'لینک اشتراک',
  `inbounds` text COLLATE utf8mb4_unicode_ci COMMENT 'اینباندها JSON',
  `proxies` text COLLATE utf8mb4_unicode_ci COMMENT 'پراکسی‌ها JSON',
  `status` tinyint(1) NOT NULL DEFAULT '1' COMMENT 'فعال/غیرفعال',
  `test_enabled` tinyint(1) NOT NULL DEFAULT '1' COMMENT 'اکانت تست فعال',
  `on_hold_enabled` tinyint(1) NOT NULL DEFAULT '0',
  `username_method` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'random' COMMENT 'روش ساخت یوزرنیم',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_bot_settings` (
  `key` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `value` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_bot_texts` (
  `key` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `value` text COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'متن',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_card_payment_config` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `card_number` varchar(20) NOT NULL COMMENT 'شماره کارت',
  `card_holder` varchar(100) NOT NULL COMMENT 'نام صاحب کارت',
  `bank_name` varchar(50) NOT NULL COMMENT 'نام بانک',
  `is_active` tinyint(1) DEFAULT '1',
  `min_amount` int(11) DEFAULT '50000' COMMENT 'حداقل مبلغ (تومان)',
  `max_amount` int(11) DEFAULT '50000000' COMMENT 'حداکثر مبلغ (تومان)',
  `expire_minutes` int(11) DEFAULT '30' COMMENT 'مهلت پرداخت (دقیقه)',
  `created_at` int(10) unsigned NOT NULL,
  `updated_at` int(10) unsigned NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='تنظیمات کارت به کارت';

CREATE TABLE IF NOT EXISTS `v2_card_payments` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` int(10) unsigned NOT NULL COMMENT 'ID سفارش',
  `trade_no` varchar(36) NOT NULL COMMENT 'شماره سفارش',
  `user_id` int(10) unsigned NOT NULL COMMENT 'ID کاربر',
  `expected_amount` int(11) NOT NULL COMMENT 'مبلغ مورد انتظار',
  `actual_amount` int(11) DEFAULT NULL COMMENT 'مبلغ واقعی واریز شده',
  `card_number` varchar(20) NOT NULL COMMENT 'شماره کارت مقصد',
  `card_holder` varchar(100) NOT NULL COMMENT 'نام صاحب کارت',
  `tracking_number` varchar(50) DEFAULT NULL COMMENT 'شماره پیگیری بانکی',
  `receipt_file_id` varchar(255) DEFAULT NULL,
  `status` enum('pending','claimed','verified_full','verified_partial','verified_excess','rejected','expired','cancelled') DEFAULT 'pending',
  `claimed_at` int(10) unsigned DEFAULT NULL COMMENT 'زمان ادعای واریز',
  `claim_ip` varchar(45) DEFAULT NULL,
  `claim_user_agent` text,
  `amount_fingerprint` varchar(64) NOT NULL COMMENT 'fingerprint مبلغ+زمان',
  `tracking_fingerprint` varchar(64) DEFAULT NULL COMMENT 'fingerprint شماره پیگیری',
  `duplicate_warning` tinyint(1) DEFAULT '0' COMMENT 'هشدار تکراری',
  `wallet_transaction_id` int(10) unsigned DEFAULT NULL,
  `wallet_amount` int(11) DEFAULT NULL COMMENT 'مبلغ اضافه شده به کیف پول',
  `verified_at` int(10) unsigned DEFAULT NULL,
  `verified_by` int(10) unsigned DEFAULT NULL COMMENT 'admin_id',
  `admin_note` text,
  `reject_reason` varchar(255) DEFAULT NULL,
  `telegram_message_id` bigint(20) DEFAULT NULL,
  `telegram_chat_id` bigint(20) DEFAULT NULL,
  `created_at` int(10) unsigned NOT NULL,
  `expires_at` int(10) unsigned NOT NULL COMMENT 'زمان انقضا',
  `updated_at` int(10) unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_order` (`order_id`),
  UNIQUE KEY `uk_trade` (`trade_no`),
  KEY `idx_status` (`status`),
  KEY `idx_user` (`user_id`),
  KEY `idx_fingerprint` (`amount_fingerprint`,`status`),
  KEY `idx_tracking` (`tracking_fingerprint`,`status`),
  KEY `idx_expires` (`expires_at`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='پرداخت‌های کارت به کارت';

CREATE TABLE IF NOT EXISTS `v2_commission_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `invite_user_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `trade_no` char(36) NOT NULL,
  `order_amount` int(11) NOT NULL,
  `get_amount` int(11) NOT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `v2_coupon` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `code` varchar(255) NOT NULL,
  `name` varchar(255) CHARACTER SET utf8mb4 NOT NULL,
  `type` tinyint(1) NOT NULL,
  `value` int(11) NOT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `limit_use` int(11) DEFAULT NULL,
  `limit_use_with_user` int(11) DEFAULT NULL,
  `limit_plan_ids` varchar(255) DEFAULT NULL,
  `limit_period` varchar(255) DEFAULT NULL,
  `started_at` int(11) NOT NULL,
  `ended_at` int(11) NOT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `v2_giftcard` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `code` varchar(255) NOT NULL,
  `name` varchar(255) CHARACTER SET utf8mb4 NOT NULL,
  `type` tinyint(1) NOT NULL,
  `value` int(11) DEFAULT NULL,
  `plan_id` int(11) DEFAULT NULL,
  `limit_use` int(11) DEFAULT NULL,
  `used_user_ids` varchar(255) DEFAULT NULL,
  `started_at` int(11) NOT NULL,
  `ended_at` int(11) NOT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `v2_invite_code` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `code` char(32) NOT NULL,
  `status` tinyint(1) NOT NULL DEFAULT '0',
  `pv` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `v2_knowledge` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `language` char(5) NOT NULL COMMENT '語言',
  `category` varchar(255) NOT NULL COMMENT '分類名',
  `title` varchar(255) NOT NULL COMMENT '標題',
  `body` text NOT NULL COMMENT '內容',
  `sort` int(11) DEFAULT NULL COMMENT '排序',
  `show` tinyint(1) NOT NULL DEFAULT '0' COMMENT '顯示',
  `created_at` int(11) NOT NULL COMMENT '創建時間',
  `updated_at` int(11) NOT NULL COMMENT '更新時間',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='知識庫';

CREATE TABLE IF NOT EXISTS `v2_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` text NOT NULL,
  `level` varchar(11) DEFAULT NULL,
  `host` varchar(255) DEFAULT NULL,
  `uri` varchar(500) DEFAULT NULL,
  `method` varchar(11) NOT NULL,
  `data` text,
  `ip` varchar(128) DEFAULT NULL,
  `context` text,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `v2_mail_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `email` varchar(64) NOT NULL,
  `subject` varchar(255) NOT NULL,
  `template_name` varchar(255) NOT NULL,
  `error` text,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `v2_notice` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `content` mediumtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `img_url` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tags` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `target_email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_order` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `invite_user_id` int(11) DEFAULT NULL,
  `user_id` int(11) NOT NULL,
  `plan_id` int(11) NOT NULL,
  `coupon_id` int(11) DEFAULT NULL,
  `payment_id` int(11) DEFAULT NULL,
  `type` int(11) NOT NULL COMMENT '1新购2续费3升级',
  `period` varchar(255) NOT NULL,
  `trade_no` varchar(36) NOT NULL,
  `callback_no` varchar(255) DEFAULT NULL,
  `total_amount` int(11) NOT NULL,
  `handling_amount` int(11) DEFAULT NULL,
  `discount_amount` int(11) DEFAULT NULL,
  `surplus_amount` int(11) DEFAULT NULL COMMENT '剩余价值',
  `refund_amount` int(11) DEFAULT NULL COMMENT '退款金额',
  `balance_amount` int(11) DEFAULT NULL COMMENT '使用余额',
  `exchange_rate` int(11) DEFAULT NULL,
  `surplus_order_ids` text COMMENT '折抵订单',
  `status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '0待支付1开通中2已取消3已完成4已折抵',
  `source` varchar(20) NOT NULL DEFAULT 'web' COMMENT 'منبع سفارش: web, telegram',
  `commission_status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '0待确认1发放中2有效3无效',
  `commission_balance` int(11) NOT NULL DEFAULT '0',
  `actual_commission_balance` int(11) DEFAULT NULL COMMENT '实际支付佣金',
  `paid_at` int(11) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_no` (`trade_no`),
  KEY `idx_user` (`user_id`),
  KEY `idx_user_status` (`user_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `v2_payment` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `uuid` char(32) NOT NULL,
  `payment` varchar(16) NOT NULL,
  `name` varchar(255) NOT NULL,
  `icon` varchar(255) DEFAULT NULL,
  `config` text NOT NULL,
  `notify_domain` varchar(128) DEFAULT NULL,
  `handling_fee_fixed` int(11) DEFAULT NULL,
  `handling_fee_percent` decimal(5,2) DEFAULT NULL,
  `enable` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `v2_plan` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `group_id` int(11) NOT NULL,
  `transfer_enable` int(11) NOT NULL,
  `name` varchar(255) NOT NULL,
  `device_limit` int(11) DEFAULT NULL,
  `speed_limit` int(11) DEFAULT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) DEFAULT NULL,
  `renew` tinyint(1) NOT NULL DEFAULT '1',
  `carry_over_days` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'انتقال روزهای باقیمانده در تمدید',
  `content` text,
  `month_price` int(11) DEFAULT NULL,
  `quarter_price` int(11) DEFAULT NULL,
  `half_year_price` int(11) DEFAULT NULL,
  `year_price` int(11) DEFAULT NULL,
  `month_price_usd` decimal(10,2) DEFAULT NULL COMMENT 'قیمت ماهانه به دلار',
  `quarter_price_usd` decimal(10,2) DEFAULT NULL COMMENT 'قیمت سه‌ماهه به دلار',
  `half_year_price_usd` decimal(10,2) DEFAULT NULL COMMENT 'قیمت شش‌ماهه به دلار',
  `year_price_usd` decimal(10,2) DEFAULT NULL COMMENT 'قیمت سالانه به دلار',
  `two_year_price` int(11) DEFAULT NULL,
  `two_year_price_usd` decimal(10,2) DEFAULT NULL COMMENT 'قیمت دو‌ساله به دلار',
  `three_year_price` int(11) DEFAULT NULL,
  `three_year_price_usd` decimal(10,2) DEFAULT NULL COMMENT 'قیمت سه‌ساله به دلار',
  `onetime_price` int(11) DEFAULT NULL,
  `onetime_price_usd` decimal(10,2) DEFAULT NULL COMMENT 'قیمت یکباره به دلار',
  `reset_price` int(11) DEFAULT NULL,
  `reset_price_usd` decimal(10,2) DEFAULT NULL COMMENT 'قیمت ریست به دلار',
  `reset_traffic_method` tinyint(1) DEFAULT NULL,
  `capacity_limit` int(11) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  `price_updated_at` timestamp NULL DEFAULT NULL COMMENT 'آخرین زمان بروزرسانی قیمت‌ها',
  `last_exchange_rate` int(11) DEFAULT NULL COMMENT 'آخرین نرخ ارز استفاده شده',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `v2_plan_prices` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `plan_id` int(10) unsigned NOT NULL,
  `month_price_usd` decimal(10,2) DEFAULT NULL,
  `quarter_price_usd` decimal(10,2) DEFAULT NULL,
  `half_year_price_usd` decimal(10,2) DEFAULT NULL,
  `year_price_usd` decimal(10,2) DEFAULT NULL,
  `two_year_price_usd` decimal(10,2) DEFAULT NULL,
  `three_year_price_usd` decimal(10,2) DEFAULT NULL,
  `onetime_price_usd` decimal(10,2) DEFAULT NULL,
  `reset_price_usd` decimal(10,2) DEFAULT NULL,
  `last_exchange_rate` int(10) unsigned DEFAULT NULL,
  `price_updated_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_reseller_log` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `staff_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `plan_id` int(11) NOT NULL,
  `period` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `original_price` int(11) NOT NULL,
  `discount` int(11) NOT NULL,
  `final_price` int(11) NOT NULL,
  `staff_balance_after` int(11) NOT NULL,
  `created_at` int(11) NOT NULL,
  `description` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `v2_reseller_log_staff_id_index` (`staff_id`),
  KEY `v2_reseller_log_user_id_index` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_reserved_plans` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `order_id` int(11) NOT NULL,
  `plan_id` int(11) NOT NULL,
  `period` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` tinyint(4) NOT NULL DEFAULT '0' COMMENT '0=رزرو، 1=فعال شده، 2=لغو شده',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  `activated_at` int(11) DEFAULT NULL COMMENT 'زمان فعال‌سازی',
  PRIMARY KEY (`id`),
  KEY `v2_reserved_plans_user_id_index` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_server_anytls` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `group_id` varchar(255) NOT NULL,
  `route_id` varchar(255) DEFAULT NULL,
  `name` varchar(255) NOT NULL,
  `parent_id` int(11) DEFAULT NULL,
  `host` varchar(255) NOT NULL,
  `tunnel_host` varchar(255) DEFAULT NULL,
  `port` varchar(11) NOT NULL,
  `server_port` int(11) NOT NULL,
  `tags` varchar(255) DEFAULT NULL,
  `rate` varchar(11) NOT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) DEFAULT NULL,
  `server_name` varchar(64) DEFAULT NULL,
  `insecure` tinyint(1) NOT NULL DEFAULT '0',
  `padding_scheme` text,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `v2_server_group` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `v2_server_hysteria` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `version` int(11) NOT NULL,
  `group_id` varchar(255) NOT NULL,
  `route_id` varchar(255) DEFAULT NULL,
  `name` varchar(255) NOT NULL,
  `parent_id` int(11) DEFAULT NULL,
  `host` varchar(255) NOT NULL,
  `tunnel_host` varchar(255) DEFAULT NULL,
  `port` varchar(255) NOT NULL,
  `server_port` int(11) NOT NULL,
  `tags` varchar(255) DEFAULT NULL,
  `rate` varchar(11) NOT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) DEFAULT NULL,
  `up_mbps` int(11) NOT NULL,
  `down_mbps` int(11) NOT NULL,
  `obfs` varchar(64) DEFAULT NULL,
  `obfs_password` varchar(255) DEFAULT NULL,
  `server_name` varchar(64) DEFAULT NULL,
  `insecure` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `v2_server_trusttunnel` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `group_id` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `route_id` text COLLATE utf8mb4_unicode_ci,
  `parent_id` int(11) DEFAULT NULL,
  `tags` text COLLATE utf8mb4_unicode_ci,
  `host` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `port` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `server_port` int(11) NOT NULL,
  `hostname` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'certificate hostname, falls back to host',
  `cert_type` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'self-signed' COMMENT 'self-signed | letsencrypt | provided',
  `acme_email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'required when cert_type=letsencrypt',
  `cert_chain_path` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'required when cert_type=provided',
  `cert_key_path` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'required when cert_type=provided',
  `custom_sni` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `anti_dpi` tinyint(1) NOT NULL DEFAULT '0',
  `client_random_prefix` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'connection filter, NOT authentication',
  `upstream_protocol` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT 'http2 | http3, empty lets the client choose',
  `has_ipv6` tinyint(1) NOT NULL DEFAULT '0',
  `dns_upstreams` text COLLATE utf8mb4_unicode_ci COMMENT 'one per line, encrypted DNS through the tunnel',
  `rate` decimal(10,2) NOT NULL DEFAULT '1.00',
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_server_mdns` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `group_id` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `route_id` text COLLATE utf8mb4_unicode_ci,
  `parent_id` int(11) DEFAULT NULL,
  `tags` text COLLATE utf8mb4_unicode_ci,
  `host` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `port` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `server_port` int(11) NOT NULL,
  `domain` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `encryption_method` int(11) NOT NULL DEFAULT '2',
  `encryption_key` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `rate` decimal(10,2) NOT NULL DEFAULT '1.00',
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_server_route` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `remarks` varchar(255) NOT NULL,
  `match` text NOT NULL,
  `action` varchar(11) NOT NULL,
  `action_value` text,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `v2_server_shadowsocks` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `group_id` varchar(255) NOT NULL,
  `route_id` varchar(255) DEFAULT NULL,
  `parent_id` int(11) DEFAULT NULL,
  `tags` varchar(255) DEFAULT NULL,
  `name` varchar(255) NOT NULL,
  `rate` varchar(11) NOT NULL,
  `host` varchar(255) NOT NULL,
  `port` varchar(11) NOT NULL,
  `server_port` int(11) NOT NULL,
  `cipher` varchar(255) NOT NULL,
  `obfs` char(11) DEFAULT NULL,
  `obfs_settings` varchar(255) DEFAULT NULL,
  `show` tinyint(4) NOT NULL DEFAULT '0',
  `sort` int(11) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `v2_server_trojan` (
  `id` int(11) NOT NULL AUTO_INCREMENT COMMENT '节点ID',
  `group_id` varchar(255) NOT NULL COMMENT '节点组',
  `route_id` varchar(255) DEFAULT NULL,
  `parent_id` int(11) DEFAULT NULL COMMENT '父节点',
  `tags` varchar(255) DEFAULT NULL COMMENT '节点标签',
  `name` varchar(255) NOT NULL COMMENT '节点名称',
  `rate` varchar(11) NOT NULL COMMENT '倍率',
  `host` varchar(255) NOT NULL COMMENT '主机名',
  `port` varchar(11) NOT NULL COMMENT '连接端口',
  `server_port` int(11) NOT NULL COMMENT '服务端口',
  `network` varchar(11) DEFAULT NULL,
  `network_settings` text,
  `allow_insecure` tinyint(1) NOT NULL DEFAULT '0' COMMENT '是否允许不安全',
  `server_name` varchar(255) DEFAULT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0' COMMENT '是否显示',
  `sort` int(11) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='trojan伺服器表';

CREATE TABLE IF NOT EXISTS `v2_server_tuic` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `group_id` varchar(255) NOT NULL,
  `route_id` varchar(255) DEFAULT NULL,
  `name` varchar(255) NOT NULL,
  `parent_id` int(11) DEFAULT NULL,
  `host` varchar(255) NOT NULL,
  `tunnel_host` varchar(255) DEFAULT NULL,
  `port` varchar(11) NOT NULL,
  `server_port` int(11) NOT NULL,
  `tags` varchar(255) DEFAULT NULL,
  `rate` varchar(11) NOT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) DEFAULT NULL,
  `server_name` varchar(64) DEFAULT NULL,
  `insecure` tinyint(1) NOT NULL DEFAULT '0',
  `disable_sni` tinyint(1) NOT NULL DEFAULT '0',
  `udp_relay_mode` varchar(64) DEFAULT NULL,
  `zero_rtt_handshake` tinyint(1) NOT NULL DEFAULT '0',
  `congestion_control` varchar(64) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `v2_server_v2node` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `group_id` varchar(255) NOT NULL,
  `route_id` varchar(255) DEFAULT NULL,
  `name` varchar(255) NOT NULL,
  `parent_id` int(11) DEFAULT NULL,
  `host` varchar(255) NOT NULL,
  `listen_ip` varchar(255) NOT NULL DEFAULT '0.0.0.0',
  `port` varchar(11) NOT NULL,
  `server_port` int(11) NOT NULL,
  `tags` varchar(255) DEFAULT NULL,
  `rate` varchar(11) NOT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) DEFAULT NULL,
  `protocol` varchar(24) NOT NULL COMMENT '协议类型',
  `tls` tinyint(1) NOT NULL COMMENT 'tls类型',
  `tls_settings` text COMMENT 'tls配置',
  `flow` varchar(64) DEFAULT NULL COMMENT 'vless流控',
  `network` varchar(11) NOT NULL COMMENT '传输类型',
  `network_settings` text COMMENT '传输配置',
  `encryption` varchar(64) DEFAULT NULL COMMENT 'vless加密',
  `encryption_settings` text COMMENT 'vless加密配置',
  `disable_sni` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'tuic禁用sni',
  `udp_relay_mode` varchar(64) DEFAULT NULL COMMENT 'tuic udp中继模式',
  `zero_rtt_handshake` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'tuic 0rtt握手',
  `congestion_control` varchar(64) DEFAULT NULL COMMENT 'tuic拥塞控制',
  `cipher` varchar(64) DEFAULT NULL COMMENT 'shadowsocks加密方式',
  `up_mbps` int(11) NOT NULL COMMENT 'hysteria上行带宽',
  `down_mbps` int(11) NOT NULL COMMENT 'hysteria下行带宽',
  `obfs` varchar(64) DEFAULT NULL COMMENT 'hysteria1混淆密码/hysteria2混淆类型',
  `obfs_password` varchar(255) DEFAULT NULL COMMENT 'hysteria2混淆密码',
  `padding_scheme` text COMMENT 'anytls填充配置',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `v2_server_v2ray` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `group_id` varchar(255) NOT NULL,
  `route_id` varchar(255) DEFAULT NULL,
  `name` varchar(255) NOT NULL,
  `parent_id` int(11) DEFAULT NULL,
  `host` varchar(255) NOT NULL,
  `port` varchar(11) NOT NULL,
  `server_port` int(11) NOT NULL,
  `tls` tinyint(4) NOT NULL DEFAULT '0',
  `tags` varchar(255) DEFAULT NULL,
  `rate` varchar(11) NOT NULL,
  `network` text NOT NULL,
  `rules` text,
  `networkSettings` text,
  `tlsSettings` text,
  `ruleSettings` text,
  `dnsSettings` text,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `v2_server_vless` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `group_id` text NOT NULL,
  `route_id` text,
  `name` varchar(255) NOT NULL,
  `parent_id` int(11) DEFAULT NULL,
  `host` varchar(255) NOT NULL,
  `port` int(11) NOT NULL,
  `server_port` int(11) NOT NULL,
  `tls` tinyint(1) NOT NULL,
  `tls_settings` text,
  `flow` varchar(64) DEFAULT NULL,
  `network` varchar(11) NOT NULL,
  `network_settings` text,
  `encryption` varchar(64) DEFAULT NULL,
  `encryption_settings` text,
  `tags` text,
  `rate` varchar(11) NOT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `v2_server_vmess` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `group_id` varchar(255) NOT NULL,
  `route_id` varchar(255) DEFAULT NULL,
  `name` varchar(255) NOT NULL,
  `parent_id` int(11) DEFAULT NULL,
  `host` varchar(255) NOT NULL,
  `port` varchar(11) NOT NULL,
  `server_port` int(11) NOT NULL,
  `tls` tinyint(4) NOT NULL DEFAULT '0',
  `tags` varchar(255) DEFAULT NULL,
  `rate` varchar(11) NOT NULL,
  `network` varchar(11) NOT NULL,
  `rules` text,
  `networkSettings` text,
  `tlsSettings` text,
  `ruleSettings` text,
  `dnsSettings` text,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `v2_sms_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `phone` varchar(15) NOT NULL,
  `message` text NOT NULL,
  `provider` varchar(50) DEFAULT NULL,
  `type` varchar(50) DEFAULT NULL,
  `user_id` int(11) DEFAULT NULL,
  `error` text,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `message_id` varchar(100) DEFAULT NULL,
  `meta` json DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `delivered_at` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_phone` (`phone`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `v2_stat` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `record_at` int(11) NOT NULL,
  `record_type` char(1) NOT NULL,
  `order_count` int(11) NOT NULL,
  `order_total` int(11) NOT NULL,
  `register_count` int(11) NOT NULL,
  `invite_count` int(11) NOT NULL,
  `transfer_used_total` varchar(32) NOT NULL,
  `paid_count` int(11) NOT NULL COMMENT '订单数量',
  `paid_total` int(11) NOT NULL COMMENT '订单合计',
  `commission_count` int(11) NOT NULL,
  `commission_total` int(11) NOT NULL COMMENT '佣金合计',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `record_at` (`record_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COMMENT='订单统计';

CREATE TABLE IF NOT EXISTS `v2_stat_server` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `server_id` int(11) NOT NULL COMMENT '节点id',
  `server_type` char(11) NOT NULL COMMENT '节点类型',
  `u` bigint(20) NOT NULL,
  `d` bigint(20) NOT NULL,
  `record_type` char(1) NOT NULL COMMENT 'd day m month',
  `record_at` int(11) NOT NULL COMMENT '记录时间',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `server_id_server_type_record_at` (`server_id`,`server_type`,`record_at`),
  KEY `record_at` (`record_at`),
  KEY `server_id` (`server_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COMMENT='节点数据统计';

CREATE TABLE IF NOT EXISTS `v2_stat_user` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `server_rate` decimal(10,2) NOT NULL,
  `u` bigint(20) NOT NULL,
  `d` bigint(20) NOT NULL,
  `record_type` char(2) NOT NULL,
  `record_at` int(11) NOT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `server_rate_user_id_record_at` (`server_rate`,`user_id`,`record_at`),
  KEY `user_id` (`user_id`),
  KEY `record_at` (`record_at`),
  KEY `server_rate` (`server_rate`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `v2_ticket` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `subject` varchar(255) NOT NULL,
  `level` tinyint(1) NOT NULL,
  `status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '0:已开启 1:已关闭',
  `reply_status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '0:待回复 1:已回复',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `v2_ticket_message` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `ticket_id` int(11) NOT NULL,
  `message` text CHARACTER SET utf8mb4 NOT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `v2_tunnel_map` (
  `server_id` int(11) NOT NULL,
  `direct_host` varchar(255) NOT NULL,
  `tunnel_ip` varchar(255) NOT NULL,
  PRIMARY KEY (`server_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `v2_tutorial` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `category_id` int(11) NOT NULL,
  `title` varchar(255) CHARACTER SET utf8mb4 NOT NULL,
  `steps` text,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `v2_user` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `invite_user_id` int(11) DEFAULT NULL,
  `telegram_id` bigint(20) DEFAULT NULL,
  `bot_step` varchar(100) DEFAULT NULL COMMENT 'مرحله فعلی در ربات',
  `bot_data` text COMMENT 'داده موقت ربات JSON',
  `bot_test_count` int(11) NOT NULL DEFAULT '0' COMMENT 'تعداد تست گرفته',
  `bot_ref_code` varchar(32) DEFAULT NULL COMMENT 'کد معرف',
  `bot_referrer_id` bigint(20) unsigned DEFAULT NULL COMMENT 'معرف کاربر',
  `email` varchar(64) NOT NULL,
  `google_id` varchar(255) DEFAULT NULL,
  `phone` varchar(15) DEFAULT NULL,
  `phone_verified` tinyint(1) NOT NULL DEFAULT '0',
  `phone_verified_at` int(11) DEFAULT NULL,
  `password` varchar(64) NOT NULL,
  `password_algo` char(10) DEFAULT NULL,
  `password_salt` char(10) DEFAULT NULL,
  `balance` int(11) NOT NULL DEFAULT '0',
  `discount` int(11) DEFAULT NULL,
  `commission_type` tinyint(4) NOT NULL DEFAULT '0' COMMENT '0: system 1: period 2: onetime',
  `commission_rate` int(11) DEFAULT NULL,
  `commission_balance` int(11) NOT NULL DEFAULT '0',
  `t` int(11) NOT NULL DEFAULT '0',
  `u` bigint(20) NOT NULL DEFAULT '0',
  `d` bigint(20) NOT NULL DEFAULT '0',
  `transfer_enable` bigint(20) NOT NULL DEFAULT '0',
  `device_limit` int(11) DEFAULT NULL,
  `banned` tinyint(1) NOT NULL DEFAULT '0',
  `is_admin` tinyint(1) NOT NULL DEFAULT '0',
  `last_login_at` int(11) DEFAULT NULL,
  `is_staff` tinyint(1) NOT NULL DEFAULT '0',
  `last_login_ip` int(11) DEFAULT NULL,
  `uuid` varchar(36) NOT NULL,
  `group_id` int(11) DEFAULT NULL,
  `plan_id` int(11) DEFAULT NULL,
  `speed_limit` int(11) DEFAULT NULL,
  `auto_renewal` tinyint(4) NOT NULL DEFAULT '0',
  `remind_expire` tinyint(4) DEFAULT '1',
  `remind_traffic` tinyint(4) DEFAULT '1',
  `token` char(32) NOT NULL,
  `expired_at` bigint(20) DEFAULT '0',
  `remarks` text,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`),
  UNIQUE KEY `token` (`token`),
  UNIQUE KEY `google_id` (`google_id`),
  UNIQUE KEY `v2_user_bot_ref_code_unique` (`bot_ref_code`),
  KEY `idx_phone` (`phone`),
  KEY `idx_sms_reminders` (`phone_verified`,`remind_traffic`,`remind_expire`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `v2_user_banned_backup` (
  `id` int(11) NOT NULL DEFAULT '0',
  `banned` tinyint(1) NOT NULL DEFAULT '0'
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

INSERT IGNORE INTO `migrations` (`id`,`migration`,`batch`) VALUES
(1,'2019_08_19_000000_create_failed_jobs_table',1),
(2,'2025_09_02_032551_create_sms_logs_table',2),
(3,'2025_09_02_033507_add_error_to_sms_logs_table',3),
(4,'2025_10_02_152631_add_google_id_to_users_table',4),
(5,'2025_10_20_150000_add_usd_prices_to_v2_plan_table',5),
(6,'2025_10_21_135725_create_settings_table',6),
(7,'2025_10_22_010145_add_usd_prices_to_v2_plan_table',1),
(8,'2025_10_22_010145_add_usd_prices_to_v2_plan_table',1),
(9,'2025_10_22_010236_create_settings_table',1),
(10,'2025_10_22_145625_create_payment_tracks_table',7),
(11,'2025_11_15_214639_increase_uri_length_in_v2_log_table',8),
(12,'2025_10_25_000001_create_payment_tracks_table',9),
(13,'2025_12_29_102129_create_plan_prices_table',9),
(14,'2026_01_01_172208_add_exchange_rate_to_orders_table',9),
(15,'2026_01_01_212259_create_bot_panels_table',10),
(16,'2026_01_02_030235_add_source_to_orders_table',11),
(17,'2026_01_03_000001_add_payment_transit_settings',12),
(18,'2026_01_29_000001_create_external_configs_table',13),
(19,'2026_02_14_003710_add_carry_over_days_to_v2_plan_table',14),
(20,'2026_02_14_011103_create_v2_reserved_plans_table',15),
(21,'2026_07_03_100000_create_v2_server_mdns_table',16),
(22,'2026_08_15_100000_create_v2_server_trusttunnel_table',17);

SET FOREIGN_KEY_CHECKS=1;

SET FOREIGN_KEY_CHECKS=0;
ALTER TABLE `v2_user` ADD COLUMN `google_id` varchar(255) DEFAULT NULL;
ALTER TABLE `v2_order` ADD COLUMN `source` varchar(20) NOT NULL DEFAULT 'web' COMMENT 'منبع سفارش: web, telegram';
ALTER TABLE `v2_order` ADD COLUMN `exchange_rate` int(11) DEFAULT NULL;
ALTER TABLE `v2_plan` ADD COLUMN `carry_over_days` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'انتقال روزهای باقیمانده در تمدید';
ALTER TABLE `v2_plan` ADD COLUMN `two_year_price` int(11) DEFAULT NULL;
ALTER TABLE `v2_plan` ADD COLUMN `three_year_price` int(11) DEFAULT NULL;
ALTER TABLE `v2_plan` ADD COLUMN `onetime_price` int(11) DEFAULT NULL;
ALTER TABLE `v2_plan` ADD COLUMN `reset_price` int(11) DEFAULT NULL;
ALTER TABLE `v2_server_trusttunnel` ADD COLUMN `upstream_protocol` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT 'http2 | http3, empty lets the client choose';
ALTER TABLE `v2_server_trusttunnel` ADD COLUMN `has_ipv6` tinyint(1) NOT NULL DEFAULT '0';
ALTER TABLE `v2_server_trusttunnel` ADD COLUMN `dns_upstreams` text COLLATE utf8mb4_unicode_ci COMMENT 'one per line, encrypted DNS through the tunnel';
ALTER TABLE `v2_plan` ADD COLUMN `reset_traffic_method` tinyint(1) DEFAULT NULL;
ALTER TABLE `v2_plan` ADD COLUMN `capacity_limit` int(11) DEFAULT NULL;
ALTER TABLE `v2_plan` ADD COLUMN `price_updated_at` timestamp NULL DEFAULT NULL COMMENT 'آخرین زمان بروزرسانی قیمت‌ها';
ALTER TABLE `v2_plan` ADD COLUMN `last_exchange_rate` int(11) DEFAULT NULL COMMENT 'آخرین نرخ ارز استفاده شده';
ALTER TABLE `v2_plan` ADD COLUMN `month_price_usd` decimal(10,2) DEFAULT NULL COMMENT 'قیمت ماهانه به دلار';
ALTER TABLE `v2_plan` ADD COLUMN `quarter_price_usd` decimal(10,2) DEFAULT NULL COMMENT 'قیمت سه‌ماهه به دلار';
ALTER TABLE `v2_plan` ADD COLUMN `half_year_price_usd` decimal(10,2) DEFAULT NULL COMMENT 'قیمت شش‌ماهه به دلار';
ALTER TABLE `v2_plan` ADD COLUMN `year_price_usd` decimal(10,2) DEFAULT NULL COMMENT 'قیمت سالانه به دلار';
ALTER TABLE `v2_plan` ADD COLUMN `two_year_price_usd` decimal(10,2) DEFAULT NULL COMMENT 'قیمت دو‌ساله به دلار';
ALTER TABLE `v2_plan` ADD COLUMN `three_year_price_usd` decimal(10,2) DEFAULT NULL COMMENT 'قیمت سه‌ساله به دلار';
ALTER TABLE `v2_plan` ADD COLUMN `onetime_price_usd` decimal(10,2) DEFAULT NULL COMMENT 'قیمت یکباره به دلار';
ALTER TABLE `v2_plan` ADD COLUMN `reset_price_usd` decimal(10,2) DEFAULT NULL COMMENT 'قیمت ریست به دلار';
ALTER TABLE `v2_notice` ADD COLUMN `tags` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL;
ALTER TABLE `v2_notice` ADD COLUMN `target_email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL;
ALTER TABLE `v2_notice` ADD COLUMN `img_url` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL;
SET FOREIGN_KEY_CHECKS=1;
ALTER TABLE `v2_server_anytls` ADD COLUMN `tunnel_host` varchar(255) DEFAULT NULL;
ALTER TABLE `v2_server_hysteria` ADD COLUMN `tunnel_host` varchar(255) DEFAULT NULL;
ALTER TABLE `v2_server_tuic` ADD COLUMN `tunnel_host` varchar(255) DEFAULT NULL;
ALTER TABLE `v2_user` ADD COLUMN `bot_step` varchar(100) DEFAULT NULL COMMENT 'مرحله فعلی در ربات';
ALTER TABLE `v2_user` ADD COLUMN `bot_data` text COMMENT 'داده موقت ربات JSON';
ALTER TABLE `v2_user` ADD COLUMN `bot_test_count` int(11) NOT NULL DEFAULT '0' COMMENT 'تعداد تست گرفته';
ALTER TABLE `v2_user` ADD COLUMN `bot_ref_code` varchar(32) DEFAULT NULL COMMENT 'کد معرف';
ALTER TABLE `v2_user` ADD COLUMN `bot_referrer_id` bigint(20) unsigned DEFAULT NULL COMMENT 'معرف کاربر';
ALTER TABLE `v2_user` ADD COLUMN `phone` varchar(15) DEFAULT NULL;
ALTER TABLE `v2_user` ADD COLUMN `phone_verified` tinyint(1) NOT NULL DEFAULT '0';
ALTER TABLE `v2_user` ADD COLUMN `phone_verified_at` int(11) DEFAULT NULL;
CREATE TABLE IF NOT EXISTS `v2_user_group` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `group_id` int(11) NOT NULL,
  `created_at` int(11) DEFAULT NULL,
  `updated_at` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_user_group` (`user_id`,`group_id`),
  KEY `idx_group` (`group_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='extra access groups an admin granted on top of v2_user.group_id';
ALTER TABLE `v2_server_group` ADD COLUMN `addon_enabled` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'sellable as a paid add-on on top of a plan';
ALTER TABLE `v2_server_group` ADD COLUMN `price_per_gb` int(11) NOT NULL DEFAULT '0' COMMENT 'wallet cost per GB, same unit as v2_user.balance';
ALTER TABLE `v2_user_group` ADD COLUMN `expired_at` int(11) DEFAULT NULL COMMENT 'NULL means a permanent admin grant, otherwise it ends with the base plan';
ALTER TABLE `v2_user_group` ADD COLUMN `is_paid` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'charge this grant to the wallet per GB';
ALTER TABLE `v2_user_group` ADD COLUMN `unbilled_bytes` bigint(20) NOT NULL DEFAULT '0' COMMENT 'traffic carried to the next charge so nothing is rounded up';
CREATE TABLE IF NOT EXISTS `v2_user_group_usage` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `group_id` int(11) NOT NULL,
  `u` bigint(20) NOT NULL DEFAULT '0',
  `d` bigint(20) NOT NULL DEFAULT '0',
  `amount` int(11) NOT NULL DEFAULT '0' COMMENT 'charged to the wallet, same unit as v2_user.balance',
  `record_at` int(11) NOT NULL,
  `created_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_user_group_day` (`user_id`,`group_id`,`record_at`),
  KEY `idx_group_day` (`group_id`,`record_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='per-day ledger of paid add-on traffic and what it cost';
-- anytls TLS layer. Until now the table could describe only plain TLS, which is
-- why neither REALITY nor ECH could be configured for an anytls node however
-- much the rest of the stack supported them. DEFAULT 1 is deliberate: every
-- existing row keeps behaving exactly as it does today (anytls is always TLS -
-- the v2node validator even forces tls=1 for it - so 0 is not a valid value).
-- tls_settings mirrors v2_server_v2node.tls_settings so the two node types stay
-- readable with one set of eyes, and so a later migration is a copy, not a
-- translation. `tunnel_host` is deliberately untouched: the Hedioum relay node
-- depends on it and v2node has no equivalent.
ALTER TABLE `v2_server_anytls` ADD COLUMN `tls` tinyint(1) NOT NULL DEFAULT '1' COMMENT '1=plain TLS, 2=REALITY';
ALTER TABLE `v2_server_anytls` ADD COLUMN `tls_settings` text COMMENT 'REALITY keys and/or ECH config, same shape as v2_server_v2node.tls_settings';


ALTER TABLE `v2_server_group`
ADD `addon_note` varchar(500) COLLATE 'utf8mb4_general_ci' NULL COMMENT 'what this add-on is, shown to the customer in the app' AFTER `price_per_gb`;

-- Device history per account, added for the app's "connected devices"
-- chart. IF NOT EXISTS because this file is run against installs that
-- may already have it, and re-running it must be a no-op.
-- Per-account device history.
--
-- The panel already counts a user's live devices - the nodes push their alive
-- IPs and UniProxyController folds them into ALIVE_IP_USER_<id> in the cache,
-- where device_limit_mode=1 makes that a count of DISTINCT IPs rather than of
-- connections. What it has never had is a memory of it: the number is live and
-- then it is gone.
--
-- One row per user per day. A five-minute sampler keeps the peak, and enough
-- to average, which is what makes "how many devices was I using" answerable
-- for yesterday as well as for now.
--
-- Shaped to match v2_stat_user next door: int timestamps, a unique key on the
-- pair that must not repeat, and an index on each column anything filters by.
CREATE TABLE IF NOT EXISTS `v2_stat_user_device` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  -- Midnight of the day this row covers, server time.
  `record_at` int(11) NOT NULL,
  -- The most devices seen at once that day: the number that answers "is
  -- someone else on my account".
  `peak` smallint(5) unsigned NOT NULL DEFAULT '0',
  -- Sum and count of the samples, so an average can be taken without storing
  -- every sample. A day of five-minute samples is 288 of them, and 288 rows
  -- per user per day is not worth what it would buy.
  `total` int(11) NOT NULL DEFAULT '0',
  `samples` smallint(5) unsigned NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_id_record_at` (`user_id`,`record_at`),
  KEY `record_at` (`record_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The snapshot the Iranian relay pulls, so it can still answer a paying
-- subscriber when the link out of Iran is down.
--
-- Why a table and not a live endpoint: the export has to render each user's
-- subscription, and the Clash-family renderers call the global header()
-- directly. Doing that inside an HTTP request would inject
-- subscription-userinfo and content-disposition into the export's own
-- response, and under webman - where a worker outlives the request - those
-- headers can reach the next request too. In CLI, header() is inert. So a
-- scheduled command renders into this table and the endpoint only reads it.
--
-- It also keeps the cost off the request path: a measured full build is 70
-- seconds for the 336 accounts that have a live plan (33 when most are
-- unchanged), which is fine once an hour in the background and not fine while
-- a worker is held open.
--
-- Nothing here identifies anyone to someone who steals the table. The
-- subjects are sha256 digests of the credentials, never the credentials.
CREATE TABLE IF NOT EXISTS `v2_mirror_export` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `payload_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `built_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_id` (`user_id`),
  KEY `built_at` (`built_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The devices each account has been used from, reported by the app in its
-- X-Device-Ids header: keyed hashes of device signals, never raw ids. On the
-- user row itself so the count sits beside the account it describes. See
-- app/Services/DeviceIdentityService.php for the format and the merge rule.
ALTER TABLE `v2_user` ADD COLUMN `device_ids` text COMMENT 'Devices this account was used from: JSON list of hashed signals, see DeviceIdentityService';
ALTER TABLE `v2_user` ADD COLUMN `device_count` int(11) NOT NULL DEFAULT '0' COMMENT 'Distinct devices in device_ids';

-- Purchased subscription gifts. Existing rows remain ordinary orders.
-- Tailored purchases keep their immutable quota/duration/price on the order.
-- A hidden access template is shared by all tailored quotas and durations.
ALTER TABLE `v2_order` ADD COLUMN `custom_snapshot` text DEFAULT NULL;
ALTER TABLE `v2_plan` ADD COLUMN `custom_key` varchar(64) DEFAULT NULL;
ALTER TABLE `v2_plan` ADD UNIQUE KEY `custom_key` (`custom_key`);

ALTER TABLE `v2_order` ADD COLUMN `is_gift` tinyint(1) NOT NULL DEFAULT '0';
ALTER TABLE `v2_order` ADD COLUMN `gift_coupon_id` int(11) DEFAULT NULL;
ALTER TABLE `v2_order` ADD COLUMN `gift_code_snapshot` varchar(64) DEFAULT NULL;
ALTER TABLE `v2_order` ADD UNIQUE KEY `gift_coupon_id` (`gift_coupon_id`);

-- Every account a device-ban touched, and what it was before.
--
-- 🔴 NOT v2_user_banned_backup. That table holds 1031 rows from a bulk ban
-- that was reverted - 120 of them still have live subscriptions and one is
-- staff - and nothing in this codebase writes it. Reusing it would destroy
-- the only surviving record of that event.
--
-- `was_banned` is the point: a ban is only reversible if the state it
-- replaced is written down first. `batch` groups the accounts banned by one
-- click so the whole action can be undone as one.
CREATE TABLE IF NOT EXISTS `v2_device_ban` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `batch` char(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'one admin action',
  `hash` varchar(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'the kind:hash the device was matched by',
  `user_id` int(11) NOT NULL,
  `was_banned` tinyint(1) NOT NULL COMMENT 'v2_user.banned BEFORE this action, so it can be put back',
  `admin_id` int(11) DEFAULT NULL COMMENT 'who did it',
  `reverted_at` int(11) DEFAULT NULL COMMENT 'null while the ban stands',
  `created_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_batch` (`batch`),
  KEY `idx_user` (`user_id`),
  KEY `idx_hash` (`hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='device bans and the state each one replaced';

-- Native client protocol nodes (Mihomo v1.19.33).
CREATE TABLE IF NOT EXISTS `v2_server_ssr` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `group_id` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `route_id` text COLLATE utf8mb4_unicode_ci,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `host` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `port` int(11) DEFAULT NULL,
  `server_port` int(11) DEFAULT NULL,
  `rate` decimal(10,2) NOT NULL DEFAULT '1.00',
  `tags` text COLLATE utf8mb4_unicode_ci,
  `password` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cipher` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `obfs` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `obfs_param` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ssr_protocol` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `protocol_param` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `udp` tinyint(1) DEFAULT NULL,
  `tfo` tinyint(1) DEFAULT NULL,
  `mptcp` tinyint(1) DEFAULT NULL,
  `interface_name` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `routing_mark` bigint(20) DEFAULT NULL,
  `ip_version` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dialer_proxy` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `parent_id` (`parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_server_socks5` (
  `managed` tinyint(1) NOT NULL DEFAULT '0',
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `group_id` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `route_id` text COLLATE utf8mb4_unicode_ci,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `host` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `port` int(11) DEFAULT NULL,
  `server_port` int(11) DEFAULT NULL,
  `rate` decimal(10,2) NOT NULL DEFAULT '1.00',
  `tags` text COLLATE utf8mb4_unicode_ci,
  `username` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `password` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tls` tinyint(1) DEFAULT NULL,
  `udp` tinyint(1) DEFAULT NULL,
  `skip_cert_verify` tinyint(1) DEFAULT NULL,
  `name_cert_verify` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fingerprint` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `certificate` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `private_key` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tfo` tinyint(1) DEFAULT NULL,
  `mptcp` tinyint(1) DEFAULT NULL,
  `interface_name` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `routing_mark` bigint(20) DEFAULT NULL,
  `ip_version` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dialer_proxy` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `parent_id` (`parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_server_http` (
  `managed` tinyint(1) NOT NULL DEFAULT '0',
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `group_id` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `route_id` text COLLATE utf8mb4_unicode_ci,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `host` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `port` int(11) DEFAULT NULL,
  `server_port` int(11) DEFAULT NULL,
  `rate` decimal(10,2) NOT NULL DEFAULT '1.00',
  `tags` text COLLATE utf8mb4_unicode_ci,
  `username` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `password` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tls` tinyint(1) DEFAULT NULL,
  `sni` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `skip_cert_verify` tinyint(1) DEFAULT NULL,
  `name_cert_verify` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fingerprint` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `certificate` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `private_key` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `headers` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tfo` tinyint(1) DEFAULT NULL,
  `mptcp` tinyint(1) DEFAULT NULL,
  `interface_name` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `routing_mark` bigint(20) DEFAULT NULL,
  `ip_version` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dialer_proxy` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `parent_id` (`parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_server_snell` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `group_id` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `route_id` text COLLATE utf8mb4_unicode_ci,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `host` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `port` int(11) DEFAULT NULL,
  `server_port` int(11) DEFAULT NULL,
  `managed` tinyint(1) NOT NULL DEFAULT '0',
  `rate` decimal(10,2) NOT NULL DEFAULT '1.00',
  `tags` text COLLATE utf8mb4_unicode_ci,
  `psk` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `udp` tinyint(1) DEFAULT NULL,
  `version` bigint(20) DEFAULT NULL,
  `reuse` tinyint(1) DEFAULT NULL,
  `obfs_opts` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `client_fingerprint` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tfo` tinyint(1) DEFAULT NULL,
  `mptcp` tinyint(1) DEFAULT NULL,
  `interface_name` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `routing_mark` bigint(20) DEFAULT NULL,
  `ip_version` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dialer_proxy` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `parent_id` (`parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_server_wireguard` (
  `gateway_host` varchar(253) DEFAULT NULL,
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `group_id` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `route_id` text COLLATE utf8mb4_unicode_ci,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `host` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `port` int(11) DEFAULT NULL,
  `server_port` int(11) DEFAULT NULL,
  `rate` decimal(10,2) NOT NULL DEFAULT '1.00',
  `tags` text COLLATE utf8mb4_unicode_ci,
  `public_key` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `pre_shared_key` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `reserved` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `allowed_ips` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ip` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ipv6` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `private_key` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `workers` bigint(20) DEFAULT NULL,
  `mtu` bigint(20) DEFAULT NULL,
  `udp` tinyint(1) DEFAULT NULL,
  `persistent_keepalive` bigint(20) DEFAULT NULL,
  `ip_stack` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `amnezia_wg_option` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `peers` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `remote_dns_resolve` tinyint(1) DEFAULT NULL,
  `dns` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `refresh_server_ip_interval` bigint(20) DEFAULT NULL,
  `tfo` tinyint(1) DEFAULT NULL,
  `mptcp` tinyint(1) DEFAULT NULL,
  `interface_name` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `routing_mark` bigint(20) DEFAULT NULL,
  `ip_version` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dialer_proxy` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `parent_id` (`parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_server_shadowquic` (
  `managed` tinyint(1) NOT NULL DEFAULT '0',
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `group_id` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `route_id` text COLLATE utf8mb4_unicode_ci,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `host` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `port` int(11) DEFAULT NULL,
  `server_port` int(11) DEFAULT NULL,
  `rate` decimal(10,2) NOT NULL DEFAULT '1.00',
  `tags` text COLLATE utf8mb4_unicode_ci,
  `username` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `password` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sni` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `alpn` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `quic_versions` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `udp_over_stream` tinyint(1) DEFAULT NULL,
  `zero_rtt` tinyint(1) DEFAULT NULL,
  `keep_alive_interval` bigint(20) DEFAULT NULL,
  `congestion_controller` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `up` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `down` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cwnd` bigint(20) DEFAULT NULL,
  `bbr_profile` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `recv_window_conn` bigint(20) DEFAULT NULL,
  `recv_window` bigint(20) DEFAULT NULL,
  `disable_mtu_discovery` tinyint(1) DEFAULT NULL,
  `max_datagram_frame_size` bigint(20) DEFAULT NULL,
  `max_open_streams` bigint(20) DEFAULT NULL,
  `tfo` tinyint(1) DEFAULT NULL,
  `mptcp` tinyint(1) DEFAULT NULL,
  `interface_name` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `routing_mark` bigint(20) DEFAULT NULL,
  `ip_version` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dialer_proxy` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `parent_id` (`parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_server_gostrelay` (
  `gateway_host` varchar(253) DEFAULT NULL,
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `group_id` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `route_id` text COLLATE utf8mb4_unicode_ci,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `host` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `port` int(11) DEFAULT NULL,
  `server_port` int(11) DEFAULT NULL,
  `rate` decimal(10,2) NOT NULL DEFAULT '1.00',
  `tags` text COLLATE utf8mb4_unicode_ci,
  `forward` tinyint(1) DEFAULT NULL,
  `udp` tinyint(1) DEFAULT NULL,
  `tls` tinyint(1) DEFAULT NULL,
  `mux` tinyint(1) DEFAULT NULL,
  `sni` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `username` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `password` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `skip_cert_verify` tinyint(1) DEFAULT NULL,
  `name_cert_verify` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fingerprint` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `certificate` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `private_key` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `client_fingerprint` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tfo` tinyint(1) DEFAULT NULL,
  `mptcp` tinyint(1) DEFAULT NULL,
  `interface_name` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `routing_mark` bigint(20) DEFAULT NULL,
  `ip_version` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dialer_proxy` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `parent_id` (`parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_server_ssh` (
  `gateway_host` varchar(253) DEFAULT NULL,
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `group_id` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `route_id` text COLLATE utf8mb4_unicode_ci,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `host` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `port` int(11) DEFAULT NULL,
  `server_port` int(11) DEFAULT NULL,
  `rate` decimal(10,2) NOT NULL DEFAULT '1.00',
  `tags` text COLLATE utf8mb4_unicode_ci,
  `username` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `password` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `private_key` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `private_key_passphrase` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `host_key` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `host_key_algorithms` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tfo` tinyint(1) DEFAULT NULL,
  `mptcp` tinyint(1) DEFAULT NULL,
  `interface_name` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `routing_mark` bigint(20) DEFAULT NULL,
  `ip_version` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dialer_proxy` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `parent_id` (`parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_server_mieru` (
  `managed` tinyint(1) NOT NULL DEFAULT '0',
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `group_id` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `route_id` text COLLATE utf8mb4_unicode_ci,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `host` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `port` int(11) DEFAULT NULL,
  `server_port` int(11) DEFAULT NULL,
  `rate` decimal(10,2) NOT NULL DEFAULT '1.00',
  `tags` text COLLATE utf8mb4_unicode_ci,
  `port_range` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `transport` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `udp` tinyint(1) DEFAULT NULL,
  `username` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `password` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `multiplexing` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `handshake_mode` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `traffic_pattern` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tfo` tinyint(1) DEFAULT NULL,
  `mptcp` tinyint(1) DEFAULT NULL,
  `interface_name` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `routing_mark` bigint(20) DEFAULT NULL,
  `ip_version` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dialer_proxy` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `parent_id` (`parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_server_sudoku` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `group_id` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `route_id` text COLLATE utf8mb4_unicode_ci,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `host` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `port` int(11) DEFAULT NULL,
  `server_port` int(11) DEFAULT NULL,
  `managed` tinyint(1) NOT NULL DEFAULT '0',
  `rate` decimal(10,2) NOT NULL DEFAULT '1.00',
  `tags` text COLLATE utf8mb4_unicode_ci,
  `key` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `aead_method` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `padding_min` bigint(20) DEFAULT NULL,
  `padding_max` bigint(20) DEFAULT NULL,
  `table_type` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `enable_pure_downlink` tinyint(1) DEFAULT NULL,
  `http_mask` tinyint(1) DEFAULT NULL,
  `http_mask_mode` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `http_mask_tls` tinyint(1) DEFAULT NULL,
  `http_mask_host` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `path_root` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `multiplex` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `http_mask_multiplex` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `httpmask` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `custom_table` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `custom_tables` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tfo` tinyint(1) DEFAULT NULL,
  `mptcp` tinyint(1) DEFAULT NULL,
  `interface_name` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `routing_mark` bigint(20) DEFAULT NULL,
  `ip_version` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dialer_proxy` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `parent_id` (`parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_server_masque` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `group_id` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `route_id` text COLLATE utf8mb4_unicode_ci,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `host` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `port` int(11) DEFAULT NULL,
  `server_port` int(11) DEFAULT NULL,
  `rate` decimal(10,2) NOT NULL DEFAULT '1.00',
  `tags` text COLLATE utf8mb4_unicode_ci,
  `private_key` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `public_key` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ip` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ipv6` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `uri` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sni` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `mtu` bigint(20) DEFAULT NULL,
  `udp` tinyint(1) DEFAULT NULL,
  `handshake_timeout` bigint(20) DEFAULT NULL,
  `skip_cert_verify` tinyint(1) DEFAULT NULL,
  `name_cert_verify` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `network` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `congestion_controller` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cwnd` bigint(20) DEFAULT NULL,
  `bbr_profile` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ip_stack` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `remote_dns_resolve` tinyint(1) DEFAULT NULL,
  `dns` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tfo` tinyint(1) DEFAULT NULL,
  `mptcp` tinyint(1) DEFAULT NULL,
  `interface_name` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `routing_mark` bigint(20) DEFAULT NULL,
  `ip_version` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dialer_proxy` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `parent_id` (`parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_server_openvpn` (
  `gateway_host` varchar(253) DEFAULT NULL,
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `group_id` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `route_id` text COLLATE utf8mb4_unicode_ci,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `host` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `port` int(11) DEFAULT NULL,
  `server_port` int(11) DEFAULT NULL,
  `rate` decimal(10,2) NOT NULL DEFAULT '1.00',
  `tags` text COLLATE utf8mb4_unicode_ci,
  `proto` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dev` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cipher` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `data_ciphers` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `data_ciphers_fallback` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `auth` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `comp_lzo` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ca` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cert` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `key` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tls_auth` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `key_direction` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tls_crypt` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tls_crypt_v2` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `username` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `password` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `peer_info` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ping` bigint(20) DEFAULT NULL,
  `ping_restart` bigint(20) DEFAULT NULL,
  `tran_window` bigint(20) DEFAULT NULL,
  `handshake_timeout` bigint(20) DEFAULT NULL,
  `mtu` bigint(20) DEFAULT NULL,
  `udp` tinyint(1) DEFAULT NULL,
  `ip_stack` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `remote_dns_resolve` tinyint(1) DEFAULT NULL,
  `dns` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tfo` tinyint(1) DEFAULT NULL,
  `mptcp` tinyint(1) DEFAULT NULL,
  `interface_name` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `routing_mark` bigint(20) DEFAULT NULL,
  `ip_version` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dialer_proxy` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `parent_id` (`parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_server_tailscale` (
  `gateway_host` varchar(253) DEFAULT NULL,
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `group_id` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `route_id` text COLLATE utf8mb4_unicode_ci,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `host` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `port` int(11) DEFAULT NULL,
  `server_port` int(11) DEFAULT NULL,
  `rate` decimal(10,2) NOT NULL DEFAULT '1.00',
  `tags` text COLLATE utf8mb4_unicode_ci,
  `hostname` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `auth_key` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `control_url` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `state_dir` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ephemeral` tinyint(1) DEFAULT NULL,
  `udp` tinyint(1) DEFAULT NULL,
  `accept_routes` tinyint(1) DEFAULT NULL,
  `exit_node` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `exit_node_allow_lan_access` tinyint(1) DEFAULT NULL,
  `tfo` tinyint(1) DEFAULT NULL,
  `mptcp` tinyint(1) DEFAULT NULL,
  `interface_name` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `routing_mark` bigint(20) DEFAULT NULL,
  `ip_version` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dialer_proxy` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `parent_id` (`parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_server_zerotier` (
  `gateway_host` varchar(253) DEFAULT NULL,
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `group_id` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `route_id` text COLLATE utf8mb4_unicode_ci,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `host` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `port` int(11) DEFAULT NULL,
  `server_port` int(11) DEFAULT NULL,
  `rate` decimal(10,2) NOT NULL DEFAULT '1.00',
  `tags` text COLLATE utf8mb4_unicode_ci,
  `network` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `state_dir` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `identity_secret` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `planet` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `mtu` bigint(20) DEFAULT NULL,
  `ip_stack` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `physical_mtu` bigint(20) DEFAULT NULL,
  `udp` tinyint(1) DEFAULT NULL,
  `remote_dns_resolve` tinyint(1) DEFAULT NULL,
  `dns` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `low_bandwidth` tinyint(1) DEFAULT NULL,
  `encrypted_hello` tinyint(1) DEFAULT NULL,
  `primary_port` bigint(20) DEFAULT NULL,
  `secondary_port` bigint(20) DEFAULT NULL,
  `tcp_fallback_mode` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tcp_fallback_relay` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `orbit` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `remote_trace_target` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `remote_trace_level` bigint(20) DEFAULT NULL,
  `tfo` tinyint(1) DEFAULT NULL,
  `mptcp` tinyint(1) DEFAULT NULL,
  `interface_name` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `routing_mark` bigint(20) DEFAULT NULL,
  `ip_version` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dialer_proxy` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `parent_id` (`parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `v2_server_easytier` (
  `gateway_host` varchar(253) DEFAULT NULL,
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `group_id` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `route_id` text COLLATE utf8mb4_unicode_ci,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `host` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `port` int(11) DEFAULT NULL,
  `server_port` int(11) DEFAULT NULL,
  `rate` decimal(10,2) NOT NULL DEFAULT '1.00',
  `tags` text COLLATE utf8mb4_unicode_ci,
  `network_name` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `network_secret` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `hostname` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ipv4` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dhcp` tinyint(1) DEFAULT NULL,
  `peers` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `listeners` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `no_listener` tinyint(1) DEFAULT NULL,
  `mapped_listeners` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `exit_nodes` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `proxy_networks` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `instance_name` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `state_dir` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `udp` tinyint(1) DEFAULT NULL,
  `accept_dns` tinyint(1) DEFAULT NULL,
  `enable_exit_node` tinyint(1) DEFAULT NULL,
  `enable_encryption` tinyint(1) DEFAULT NULL,
  `encryption_algorithm` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `private_mode` tinyint(1) DEFAULT NULL,
  `latency_first` tinyint(1) DEFAULT NULL,
  `disable_p2p` tinyint(1) DEFAULT NULL,
  `enable_kcp_proxy` tinyint(1) DEFAULT NULL,
  `disable_kcp_input` tinyint(1) DEFAULT NULL,
  `enable_quic_proxy` tinyint(1) DEFAULT NULL,
  `disable_quic_input` tinyint(1) DEFAULT NULL,
  `mtu` bigint(20) DEFAULT NULL,
  `tld_dns_zone` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `secure_mode` tinyint(1) DEFAULT NULL,
  `local_private_key` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `local_public_key` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tfo` tinyint(1) DEFAULT NULL,
  `mptcp` tinyint(1) DEFAULT NULL,
  `interface_name` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `routing_mark` bigint(20) DEFAULT NULL,
  `ip_version` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dialer_proxy` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `parent_id` (`parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Managed Mihomo listeners are opt-in; existing external profiles stay external.
ALTER TABLE `v2_server_http` ADD COLUMN `managed` tinyint(1) NOT NULL DEFAULT '0';
ALTER TABLE `v2_server_socks5` ADD COLUMN `managed` tinyint(1) NOT NULL DEFAULT '0';
ALTER TABLE `v2_server_mieru` ADD COLUMN `managed` tinyint(1) NOT NULL DEFAULT '0';
ALTER TABLE `v2_server_shadowquic` ADD COLUMN `managed` tinyint(1) NOT NULL DEFAULT '0';
ALTER TABLE `v2_server_sudoku` ADD COLUMN `managed` tinyint(1) NOT NULL DEFAULT '0';
ALTER TABLE `v2_server_snell` ADD COLUMN `managed` tinyint(1) NOT NULL DEFAULT '0';

-- The network each device of an account is on now: mobile data or Wi-Fi, and
-- whose network. Reported by the app in X-Network, recorded by
-- app/Services/UserNetworkService.php, shown on the admin's devices page and
-- in the user's details.
CREATE TABLE IF NOT EXISTS `v2_user_network` (
  `user_id` int(11) NOT NULL,
  `device` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'first 16 hex of the device hash it was reported with; empty without X-Device-Ids',
  `transport` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'cellular, wifi, ethernet or other',
  `operator` varchar(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL COMMENT 'mci, irancell, tci, ... or as<number>; null when unknown',
  `mccmnc` varchar(6) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL COMMENT 'the SIM on mobile data',
  `asn` int(11) unsigned DEFAULT NULL COMMENT 'the line, as the relay saw it',
  `name` varchar(64) DEFAULT NULL COMMENT 'the network registered name, for an operator without an id',
  `changed_at` int(11) NOT NULL COMMENT 'when the device moved to this network',
  `seen_at` int(11) NOT NULL COMMENT 'last report from this network',
  PRIMARY KEY (`user_id`,`device`),
  KEY `idx_seen` (`seen_at`),
  KEY `idx_operator` (`operator`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='the network each device of an account is on';

-- Digital goods in the store (Apple IDs, gift cards, servers, ...): products,
-- their stock and what each paid order delivered. app/Services/ProductOrderService.php.
ALTER TABLE `v2_order` ADD COLUMN `product_id` int(11) DEFAULT NULL;
ALTER TABLE `v2_order` ADD COLUMN `product_snapshot` text DEFAULT NULL;

CREATE TABLE IF NOT EXISTS `v2_product` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `category` varchar(64) DEFAULT NULL COMMENT 'free text the store groups by, e.g. apple-id, gift-card, vps',
  `description` text DEFAULT NULL,
  `image` varchar(512) DEFAULT NULL COMMENT 'https picture for the store card',
  `price` int(11) NOT NULL COMMENT 'toman, like plan prices',
  `delivery` varchar(16) NOT NULL DEFAULT 'stock' COMMENT 'stock: one unit per order from v2_product_item; manual: the admin fills it in; unlimited: the same content for every buyer',
  `fields` text NOT NULL COMMENT 'JSON list of {key,label,type,secret} the units of this product carry',
  `content` text DEFAULT NULL COMMENT 'unlimited delivery only: the encrypted JSON every buyer receives',
  `per_user_limit` int(11) DEFAULT NULL COMMENT 'how many one account may buy; null for no limit',
  `low_stock` int(11) NOT NULL DEFAULT '3' COMMENT 'admins are warned at or below this many units',
  `show` tinyint(1) NOT NULL DEFAULT '0',
  `sort` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_show_sort` (`show`,`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='digital goods sold in the store';

CREATE TABLE IF NOT EXISTS `v2_product_item` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `product_id` int(11) NOT NULL,
  `data` text NOT NULL COMMENT 'encrypted JSON of the product fields for this unit',
  `status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '0 available, 1 reserved by an unpaid order, 2 sold, 3 withdrawn',
  `order_id` int(11) DEFAULT NULL COMMENT 'the order holding or owning this unit',
  `reserved_at` int(11) DEFAULT NULL,
  `sold_at` int(11) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_product_status` (`product_id`,`status`),
  KEY `idx_order` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='sellable units of stock-delivered products';

CREATE TABLE IF NOT EXISTS `v2_product_delivery` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `order_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `product_id` int(11) NOT NULL,
  `item_id` int(11) DEFAULT NULL,
  `status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '0 waiting for the admin, 1 delivered',
  `data` text DEFAULT NULL COMMENT 'encrypted JSON the buyer sees',
  `note` text DEFAULT NULL COMMENT 'from the admin to the buyer',
  `delivered_at` int(11) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `order_id` (`order_id`),
  KEY `idx_user` (`user_id`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='what a paid product order delivered';

ALTER TABLE `v2_server_wireguard` ADD COLUMN `gateway_host` varchar(253) DEFAULT NULL;

ALTER TABLE `v2_server_gostrelay` ADD COLUMN `gateway_host` varchar(253) DEFAULT NULL;

ALTER TABLE `v2_server_ssh` ADD COLUMN `gateway_host` varchar(253) DEFAULT NULL;

ALTER TABLE `v2_server_openvpn` ADD COLUMN `gateway_host` varchar(253) DEFAULT NULL;

ALTER TABLE `v2_server_tailscale` ADD COLUMN `gateway_host` varchar(253) DEFAULT NULL;

ALTER TABLE `v2_server_zerotier` ADD COLUMN `gateway_host` varchar(253) DEFAULT NULL;

ALTER TABLE `v2_server_easytier` ADD COLUMN `gateway_host` varchar(253) DEFAULT NULL;

-- check:order every minute and check:commission every 15 minutes read the
-- order table by these columns. Without an index each run scanned (and the
-- commission UPDATE locked) every order ever made.
ALTER TABLE `v2_order` ADD KEY `idx_status_created` (`status`,`created_at`);

ALTER TABLE `v2_order` ADD KEY `idx_commission` (`commission_status`,`status`,`invite_user_id`);

-- The bot finds the account behind every update it receives by telegram_id,
-- and the invite counts (bot, reseller and staff pages) go by invite_user_id.
-- Both scanned the whole user table.
ALTER TABLE `v2_user` ADD KEY `idx_telegram_id` (`telegram_id`);

ALTER TABLE `v2_user` ADD KEY `idx_invite_user` (`invite_user_id`);

-- Loyalty points (LoyaltyService): the account's points, the personal reward
-- coupons and the record of every point earned or spent.
ALTER TABLE `v2_user` ADD COLUMN `loyalty_points` int(11) NOT NULL DEFAULT '0' COMMENT 'Loyalty points, see LoyaltyService' AFTER `commission_balance`;

ALTER TABLE `v2_coupon` ADD COLUMN `owner_user_id` int(11) DEFAULT NULL COMMENT 'Only this account may use it (a loyalty reward)' AFTER `limit_period`;

CREATE TABLE `v2_loyalty_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `points` int(11) NOT NULL COMMENT 'Earned (+) or spent (-)',
  `balance` int(11) NOT NULL COMMENT 'Points of the account after this row',
  `type` varchar(16) NOT NULL COMMENT 'order, history, streak, gb, day, coupon, pay, unpay, refund, admin',
  `order_id` int(11) DEFAULT NULL COMMENT 'The paid order behind an order row, one row per order',
  `detail` varchar(255) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_order` (`order_id`),
  KEY `idx_user` (`user_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Loyalty points earned and spent';

-- Loyalty points, second part: the run of back-to-back purchases on the
-- account, and the points an order was paid with.
ALTER TABLE `v2_user` ADD COLUMN `loyalty_streak` int(11) NOT NULL DEFAULT '0' COMMENT 'Back-to-back purchases in the current run (LoyaltyService)' AFTER `loyalty_points`;

ALTER TABLE `v2_user` ADD COLUMN `loyalty_streak_order` int(11) NOT NULL DEFAULT '0' COMMENT 'Last order counted in the run' AFTER `loyalty_streak`;

ALTER TABLE `v2_order` ADD COLUMN `loyalty_points` int(11) NOT NULL DEFAULT '0' COMMENT 'Loyalty points paid towards it' AFTER `balance_amount`;

ALTER TABLE `v2_order` ADD COLUMN `loyalty_amount` int(11) NOT NULL DEFAULT '0' COMMENT 'Tomans those points covered' AFTER `loyalty_points`;

-- Performance indexes for hot queries (UniProxy node polls, cron jobs, stats,
-- tickets, reserved plans, coupons, giftcards, invite codes, plan prices).
ALTER TABLE `v2_user` ADD KEY `idx_banned_group_expired` (`banned`,`group_id`,`expired_at`);
ALTER TABLE `v2_user` ADD KEY `idx_banned_device_expired` (`banned`,`device_limit`,`expired_at`);
ALTER TABLE `v2_user` ADD KEY `idx_auto_renewal_expired` (`auto_renewal`,`expired_at`);
ALTER TABLE `v2_user` ADD KEY `idx_plan_expired` (`plan_id`,`expired_at`);
ALTER TABLE `v2_user` ADD KEY `idx_t` (`t`);
ALTER TABLE `v2_user` ADD KEY `idx_created_at` (`created_at`);
ALTER TABLE `v2_user` ADD KEY `idx_uuid` (`uuid`);

ALTER TABLE `v2_order` ADD KEY `idx_created_at` (`created_at`);
ALTER TABLE `v2_order` ADD KEY `idx_paid_at` (`paid_at`);

ALTER TABLE `v2_ticket` ADD KEY `idx_user_status` (`user_id`,`status`);
ALTER TABLE `v2_ticket` ADD KEY `idx_status_reply_updated` (`status`,`reply_status`,`updated_at`);

ALTER TABLE `v2_ticket_message` ADD KEY `idx_ticket_id` (`ticket_id`);
ALTER TABLE `v2_ticket_message` ADD KEY `idx_user_id` (`user_id`);

ALTER TABLE `v2_reserved_plans` ADD KEY `idx_status_user_created` (`status`,`user_id`,`created_at`);

ALTER TABLE `v2_commission_log` ADD KEY `idx_invite_user` (`invite_user_id`);
ALTER TABLE `v2_commission_log` ADD KEY `idx_created_at` (`created_at`);

ALTER TABLE `v2_coupon` ADD KEY `idx_code` (`code`);
ALTER TABLE `v2_giftcard` ADD KEY `idx_code` (`code`);
ALTER TABLE `v2_invite_code` ADD KEY `idx_user_status` (`user_id`,`status`);
ALTER TABLE `v2_invite_code` ADD KEY `idx_code` (`code`);
ALTER TABLE `v2_plan_prices` ADD KEY `idx_plan_id` (`plan_id`);

-- Widen v2_stat monetary totals from int(11) to bigint(20) so high-volume Toman
-- totals never overflow signed 32-bit int under strict mode.
ALTER TABLE `v2_stat` MODIFY COLUMN `order_total` bigint(20) NOT NULL;
ALTER TABLE `v2_stat` MODIFY COLUMN `paid_total` bigint(20) NOT NULL COMMENT '订单合计';
ALTER TABLE `v2_stat` MODIFY COLUMN `commission_total` bigint(20) NOT NULL COMMENT '佣金合计';

-- Music in the app: sections, songs, the daily download limit, likes and statistics
-- (app/Services/MusicLibrary.php, docs/music.md).
CREATE TABLE IF NOT EXISTS `v2_music_section` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(80) NOT NULL,
  `icon` varchar(32) DEFAULT NULL COMMENT 'one of MusicLibrary::ICONS, shown when there is no picture',
  `image` varchar(80) DEFAULT NULL COMMENT 'picture under public/music, e.g. c/<name>.jpg',
  `color` char(7) DEFAULT NULL COMMENT 'main colour of the picture',
  `show` tinyint(1) NOT NULL DEFAULT '1',
  `sort` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sort` (`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='sections of the app music page';

CREATE TABLE IF NOT EXISTS `v2_music_track` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(160) NOT NULL,
  `artist` varchar(160) DEFAULT NULL,
  `album` varchar(160) DEFAULT NULL,
  `hash` char(64) NOT NULL COMMENT 'sha256 of the audio file, which is public/music/t/<hash>.<format>',
  `format` varchar(8) NOT NULL COMMENT 'mp3 or m4a',
  `size` int(11) NOT NULL COMMENT 'bytes',
  `duration` int(11) NOT NULL DEFAULT '0' COMMENT 'milliseconds',
  `bitrate` int(11) NOT NULL DEFAULT '0' COMMENT 'kbit/s, on average',
  `cover` varchar(80) DEFAULT NULL COMMENT 'picture under public/music, e.g. c/<name>.jpg',
  `color` char(7) DEFAULT NULL COMMENT 'main colour of the cover',
  `lyrics` mediumtext DEFAULT NULL COMMENT 'plain text, or LRC with a time on each line',
  `show` tinyint(1) NOT NULL DEFAULT '1',
  `plays` int(11) NOT NULL DEFAULT '0',
  `downloads` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `hash` (`hash`),
  KEY `idx_show` (`show`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='songs of the app music page';

CREATE TABLE IF NOT EXISTS `v2_music_section_track` (
  `section_id` int(11) NOT NULL,
  `track_id` int(11) NOT NULL,
  `sort` int(11) NOT NULL DEFAULT '0',
  PRIMARY KEY (`section_id`,`track_id`),
  KEY `idx_track` (`track_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='which songs a music section holds, and in what order';

CREATE TABLE IF NOT EXISTS `v2_music_download` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `track_id` int(11) NOT NULL,
  `day` int(11) NOT NULL COMMENT 'Tehran day, yyyymmdd',
  `created_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_day_track` (`user_id`,`day`,`track_id`),
  KEY `idx_day` (`day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='song downloads per account and day, for the daily limit';

CREATE TABLE IF NOT EXISTS `v2_music_like` (
  `user_id` int(11) NOT NULL,
  `track_id` int(11) NOT NULL,
  `created_at` int(11) NOT NULL,
  PRIMARY KEY (`user_id`,`track_id`),
  KEY `idx_track` (`track_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='songs an account likes';

CREATE TABLE IF NOT EXISTS `v2_music_day` (
  `track_id` int(11) NOT NULL,
  `day` int(11) NOT NULL COMMENT 'Tehran day, yyyymmdd',
  `plays` int(11) NOT NULL DEFAULT '0',
  `downloads` int(11) NOT NULL DEFAULT '0',
  PRIMARY KEY (`track_id`,`day`),
  KEY `idx_day` (`day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='plays and downloads of a song per day';

CREATE TABLE IF NOT EXISTS `v2_music_setting` (
  `name` varchar(32) NOT NULL,
  `value` text DEFAULT NULL,
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='settings of the music page (MusicLibrary::DEFAULTS)';

CREATE TABLE IF NOT EXISTS `v2_agent_source` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `kind` varchar(8) NOT NULL COMMENT 'music or app',
  `name` varchar(120) NOT NULL,
  `address` varchar(1000) DEFAULT NULL COMMENT 'page, feed, file or GitHub project the agent looks at',
  `wanted` mediumtext DEFAULT NULL COMMENT 'names and addresses to get, one per line',
  `enabled` tinyint(1) NOT NULL DEFAULT '1',
  `auto` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1: published without waiting for an admin',
  `every` int(11) NOT NULL DEFAULT '360' COMMENT 'minutes between two looks',
  `per_day` int(11) NOT NULL DEFAULT '10' COMMENT 'at most this many new ones a day; 0 no limit',
  `options` text DEFAULT NULL COMMENT 'json, see Agent::options',
  `state` text DEFAULT NULL COMMENT 'json: how the agent reads this site, and what the last look gave',
  `next_at` int(11) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_next` (`enabled`,`next_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='sites and lists the agents fetch songs and apps from';

CREATE TABLE IF NOT EXISTS `v2_agent_item` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `source_id` int(11) NOT NULL,
  `kind` varchar(8) NOT NULL COMMENT 'music or app',
  `mark` char(40) NOT NULL COMMENT 'sha1 of the address or the wanted name: one row for each, ever',
  `url` varchar(1000) DEFAULT NULL,
  `name` varchar(255) DEFAULT NULL,
  `state` varchar(12) NOT NULL DEFAULT 'new' COMMENT 'one of Agent::STATES',
  `note` varchar(255) DEFAULT NULL COMMENT 'why, for the admin',
  `tries` int(11) NOT NULL DEFAULT '0',
  `next_at` int(11) NOT NULL DEFAULT '0',
  `done_at` int(11) DEFAULT NULL,
  `track_id` int(11) DEFAULT NULL COMMENT 'the song it became',
  `app_id` varchar(80) DEFAULT NULL COMMENT 'the app it became in the store, as category/id',
  `data` text DEFAULT NULL COMMENT 'json: what the agent knows about it',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `source_mark` (`source_id`,`mark`),
  KEY `idx_state` (`kind`,`state`,`next_at`),
  KEY `idx_track` (`track_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='what the agents found, and what became of it';

CREATE TABLE IF NOT EXISTS `v2_agent_setting` (
  `name` varchar(32) NOT NULL,
  `value` text DEFAULT NULL,
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='settings of the agents (Agent::DEFAULTS)';
