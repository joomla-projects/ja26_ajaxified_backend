DROP TABLE IF EXISTS `#__autosave_drafts`;
CREATE TABLE IF NOT EXISTS `#__autosave_drafts` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `draft_id` char(32) NOT NULL,
  `owner_id` int unsigned NOT NULL,
  `context` varchar(255) NOT NULL,
  `target_id` varchar(255) DEFAULT NULL,
  `scope` text NOT NULL,
  `excluded_fields` text NOT NULL,
  `baseline_revision` varchar(64) DEFAULT NULL,
  `client_revision` bigint unsigned NOT NULL DEFAULT 0,
  `saved` tinyint NOT NULL DEFAULT 0,
  `payload` mediumtext DEFAULT NULL,
  `payload_digest` char(64) DEFAULT NULL,
  `created` datetime NOT NULL,
  `modified` datetime NOT NULL,
  `expires` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_autosave_draft_public` (`draft_id`),
  KEY `idx_autosave_draft_owner` (`owner_id`,`context`,`target_id`),
  KEY `idx_autosave_draft_expiry` (`expires`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;
