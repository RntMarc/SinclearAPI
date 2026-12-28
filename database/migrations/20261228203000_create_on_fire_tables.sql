-- On Fire: konfigurierbares Interaktions- & Flammen-Stufensystem (1–10)
--
-- Alle Tabellen nutzen `utf8mb4_unicode_ci` analog zu `User.id`.
-- Abhängige Nutzerdaten werden per ON DELETE CASCADE entfernt.

-- 1) Globale Konfiguration (Singleton-Zeile id = 'default')
CREATE TABLE IF NOT EXISTS `OnFireConfig` (
  `id` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT '1',
  `minActiveMode` enum('end_of_next_day','rolling_24h') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'end_of_next_day',
  `defaultTimezone` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Europe/Berlin',
  `eventRetentionDays` int unsigned NOT NULL DEFAULT '30',
  `levelThresholds` json NOT NULL,
  `updatedAt` datetime(3) NOT NULL,
  `updatedBy` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `fk_on_fire_config_updated_by` FOREIGN KEY (`updatedBy`) REFERENCES `User` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2) Regelkatalog (eine Zeile pro Interaktions-Typ)
CREATE TABLE IF NOT EXISTS `OnFireRule` (
  `actionKey` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `label` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `category` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `enabled` tinyint(1) NOT NULL DEFAULT '1',
  `points` int unsigned NOT NULL DEFAULT '1',
  `dailyMaxCount` int unsigned NOT NULL DEFAULT '1',
  `scope` enum('global','per_contact','per_target') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'global',
  `cooldownSeconds` int unsigned NOT NULL DEFAULT '0',
  `sortOrder` int unsigned NOT NULL DEFAULT '0',
  `updatedAt` datetime(3) NOT NULL,
  PRIMARY KEY (`actionKey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3) Append-only Event-Log für Deduplizierung, Scope, Cooldown & Audit
CREATE TABLE IF NOT EXISTS `OnFireEvent` (
  `id` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `userId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `actionKey` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `scopeKey` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `points` int unsigned NOT NULL,
  `dayDate` date NOT NULL,
  `createdAt` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `OnFireEvent_user_action_day_scope_idx` (`userId`, `actionKey`, `dayDate`, `scopeKey`),
  KEY `OnFireEvent_user_action_created_idx` (`userId`, `actionKey`, `createdAt`),
  KEY `OnFireEvent_day_idx` (`dayDate`),
  CONSTRAINT `fk_on_fire_event_user` FOREIGN KEY (`userId`) REFERENCES `User` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_on_fire_event_rule` FOREIGN KEY (`actionKey`) REFERENCES `OnFireRule` (`actionKey`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4) Tageszähler pro Nutzer (schnelle Abfrage für /on-fire/me & Neuberechnung)
CREATE TABLE IF NOT EXISTS `OnFireDailySummary` (
  `userId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `dayDate` date NOT NULL,
  `points` int unsigned NOT NULL DEFAULT '0',
  `level` tinyint unsigned NOT NULL DEFAULT '0',
  `updatedAt` datetime(3) NOT NULL,
  PRIMARY KEY (`userId`, `dayDate`),
  KEY `OnFireDailySummary_day_idx` (`dayDate`),
  CONSTRAINT `fk_on_fire_summary_user` FOREIGN KEY (`userId`) REFERENCES `User` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5) Materialisierter Aktiv-Status pro Nutzer (O(1) für Bulk-Abfragen)
CREATE TABLE IF NOT EXISTS `OnFireStatus` (
  `userId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `activeLevel` tinyint unsigned NOT NULL,
  `activeFromDay` date NOT NULL,
  `expiresAt` datetime(3) NOT NULL,
  `levelReachedAt` datetime(3) NOT NULL,
  `updatedAt` datetime(3) NOT NULL,
  PRIMARY KEY (`userId`),
  KEY `OnFireStatus_expires_idx` (`expiresAt`),
  KEY `OnFireStatus_level_idx` (`activeLevel`),
  CONSTRAINT `fk_on_fire_status_user` FOREIGN KEY (`userId`) REFERENCES `User` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed: Default-Konfiguration (idempotent)
INSERT IGNORE INTO `OnFireConfig`
  (`id`, `enabled`, `minActiveMode`, `defaultTimezone`, `eventRetentionDays`, `levelThresholds`, `updatedAt`, `updatedBy`)
VALUES
  ('default', 1, 'end_of_next_day', 'Europe/Berlin', 30, '[10,14,18,23,29,36,44,53,64,76]', NOW(3), NULL);

-- Seed: Vollständiger Regelkatalog (23 Aktionen, idempotent via INSERT IGNORE)
INSERT IGNORE INTO `OnFireRule`
  (`actionKey`, `label`, `category`, `description`, `enabled`, `points`, `dailyMaxCount`, `scope`, `cooldownSeconds`, `sortOrder`, `updatedAt`)
VALUES
  ('chat_message', 'Chat-Nachricht senden', 'Chat', 'Nachrichten & Antworten im Chat (1:1 pro Kontakt, Gruppe pro Chat).', 1, 1, 1, 'per_contact', 0, 10, NOW(3)),
  ('chat_reaction', 'Chat-Reaktion', 'Chat', 'Reaktion auf eine fremde Chat-Nachricht (1:1 pro Kontakt, Gruppe pro Chat).', 1, 1, 1, 'per_contact', 0, 20, NOW(3)),
  ('story_post', 'Story posten', 'Stories', 'Eine neue Story veröffentlichen.', 1, 1, 5, 'global', 0, 30, NOW(3)),
  ('story_reaction', 'Story-Reaktion', 'Stories', 'Reaktion auf eine fremde Story.', 1, 1, 1, 'per_contact', 0, 40, NOW(3)),
  ('story_view', 'Story ansehen', 'Stories', 'Erstmaliges Ansehen einer fremden Story.', 1, 1, 1, 'per_contact', 0, 50, NOW(3)),
  ('forum_post', 'Forum-Beitrag', 'Forum', 'Einen neuen Forum-Beitrag veröffentlichen (ohne Entwürfe).', 1, 1, 3, 'global', 0, 60, NOW(3)),
  ('forum_comment', 'Forum-Kommentar', 'Forum', 'Einen Kommentar unter einem Forum-Beitrag schreiben.', 1, 1, 1, 'per_target', 0, 70, NOW(3)),
  ('forum_vote', 'Forum-Vote', 'Forum', 'Einen Vote auf einen Forum-Beitrag abgeben.', 1, 1, 3, 'per_target', 0, 80, NOW(3)),
  ('game_stats_view', 'Spiele-Statistik ansehen', 'Games', 'Eigene oder fremde Spiele-Statistiken aufrufen.', 1, 1, 1, 'global', 0, 90, NOW(3)),
  ('arcade_score', 'Arcade-Score', 'Arcade', 'Einen neuen Arcade-Score einreichen.', 1, 1, 3, 'global', 0, 100, NOW(3)),
  ('arcade_daily_complete', 'Arcade Daily Challenge', 'Arcade', 'Die tägliche Arcade-Challenge abschließen.', 1, 2, 1, 'global', 0, 110, NOW(3)),
  ('poll_interact', 'Umfrage beantworten', 'Community', 'Bei einer Umfrage abstimmen, antworten oder Verfügbarkeit setzen.', 1, 1, 3, 'per_target', 0, 120, NOW(3)),
  ('travel_planning_respond', 'Reiseplanung beantworten', 'Community', 'Auf Terminoptionen oder Programmvorschläge in einer Reiseplanung reagieren.', 1, 1, 3, 'per_target', 0, 130, NOW(3)),
  ('recipe_create', 'Rezept veröffentlichen', 'Explore', 'Ein neues Rezept erstellen und veröffentlichen.', 1, 2, 2, 'global', 0, 140, NOW(3)),
  ('recipe_review', 'Rezept bewerten', 'Explore', 'Eine Bewertung zu einem Rezept schreiben.', 1, 1, 3, 'per_target', 0, 150, NOW(3)),
  ('place_submit', 'Ort einreichen', 'Explore', 'Einen neuen Ort für Entdecken einreichen.', 1, 2, 2, 'global', 0, 160, NOW(3)),
  ('place_review', 'Ort bewerten', 'Explore', 'Eine Bewertung zu einem Ort schreiben.', 1, 1, 3, 'per_target', 0, 170, NOW(3)),
  ('feedback_suggestion', 'Vorschlag einreichen', 'Feedback', 'Einen neuen Feature-Vorschlag erstellen.', 1, 1, 2, 'global', 0, 180, NOW(3)),
  ('feedback_comment', 'Feedback-Kommentar', 'Feedback', 'Einen Vorschlag kommentieren.', 1, 1, 3, 'per_target', 0, 190, NOW(3)),
  ('feedback_vote', 'Feedback-Vote', 'Feedback', 'Für einen Vorschlag abstimmen.', 1, 1, 3, 'per_target', 0, 200, NOW(3)),
  ('minecraft_session', 'Minecraft-Session', 'Minecraft', 'Eine Spielsession über BeyondMC (mit Mindestabstand).', 1, 1, 2, 'global', 7200, 210, NOW(3)),
  ('minecraft_advancement', 'Minecraft-Advancement', 'Minecraft', 'Ein neues Advancement über BeyondMC erreichen.', 1, 1, 3, 'global', 0, 220, NOW(3)),
  ('app_visit', 'App-Besuch', 'App', 'Aktiver Besuch der App (Standard: max. 4x/Tag, 2 h Abstand).', 1, 1, 4, 'global', 7200, 230, NOW(3));
