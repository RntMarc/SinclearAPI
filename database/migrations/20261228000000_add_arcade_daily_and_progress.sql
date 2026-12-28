-- Pfadfinder: Daily Challenge + Free-Play-Fortschritt für Arcade
--
-- Rerun-sicher, wo möglich: neue Tabellen über CREATE TABLE IF NOT EXISTS,
-- der Seed-Eintrag (eigene Migration) über ON DUPLICATE KEY UPDATE. Die
-- ALTER-Anweisungen laufen genau einmal (Migrations werden nach dem Anwenden
-- entfernt); für MariaDB/MySQL 8 ohne "ADD COLUMN IF NOT EXISTS" bleiben sie
-- bewusst schlicht.

-- 1) ArcadeScore: optionale Daily-Zuordnung (DATE + Index)
ALTER TABLE `ArcadeScore`
    ADD COLUMN `challengeDate` DATE NULL AFTER `score`;

ALTER TABLE `ArcadeScore`
    ADD KEY `ArcadeScore_game_date_score_idx` (`gameId`, `challengeDate`, `score`),
    ADD KEY `ArcadeScore_game_date_user_idx` (`gameId`, `challengeDate`, `userId`);

-- 2) ArcadeGame: Wwertungsmodus (all_time | daily)
ALTER TABLE `ArcadeGame`
    ADD COLUMN `scoringMode` enum('all_time','daily') NOT NULL DEFAULT 'all_time' AFTER `scoreDirection`;

-- 3) Free-Play-Fortschritt (gelöste Level + Bestwerte)
CREATE TABLE IF NOT EXISTS `ArcadeLevelProgress` (
  `id` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `userId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `gameId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `boardSize` tinyint unsigned NOT NULL,
  `levelNumber` int unsigned NOT NULL,
  `bestTimeMs` int unsigned NOT NULL,
  `bestMoves` int unsigned DEFAULT NULL,
  `hintsUsed` tinyint unsigned NOT NULL DEFAULT '0',
  `createdAt` datetime(3) NOT NULL,
  `updatedAt` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ArcadeLevelProgress_user_game_size_level_key` (`userId`, `gameId`, `boardSize`, `levelNumber`),
  KEY `ArcadeLevelProgress_game_user_idx` (`gameId`, `userId`),
  CONSTRAINT `fk_arcade_progress_game` FOREIGN KEY (`gameId`) REFERENCES `ArcadeGame` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4) Daily Challenge (ein geheimer Seed je Spiel + UTC-Tag)
CREATE TABLE IF NOT EXISTS `ArcadeDailyChallenge` (
  `id` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `gameId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `challengeDate` date NOT NULL,
  `seed` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `generatorVersion` int unsigned NOT NULL DEFAULT '1',
  `createdAt` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ArcadeDailyChallenge_game_date_key` (`gameId`, `challengeDate`),
  CONSTRAINT `fk_arcade_daily_challenge_game` FOREIGN KEY (`gameId`) REFERENCES `ArcadeGame` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5) Daily-Versuch (genau ein Versuch je Nutzer + Spiel + Tag)
CREATE TABLE IF NOT EXISTS `ArcadeDailyAttempt` (
  `id` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `challengeId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `userId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `gameId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `challengeDate` date NOT NULL,
  `status` enum('in_progress','completed','failed') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'in_progress',
  `startedAt` datetime(3) NOT NULL,
  `completedAt` datetime(3) DEFAULT NULL,
  `durationMs` bigint unsigned DEFAULT NULL,
  `state` json DEFAULT NULL,
  `stateUpdatedAt` datetime(3) DEFAULT NULL,
  `createdAt` datetime(3) NOT NULL,
  `updatedAt` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ArcadeDailyAttempt_user_challenge_key` (`userId`, `challengeId`),
  KEY `ArcadeDailyAttempt_game_date_status_idx` (`gameId`, `challengeDate`, `status`),
  KEY `ArcadeDailyAttempt_game_user_date_idx` (`gameId`, `userId`, `challengeDate`),
  CONSTRAINT `fk_arcade_daily_attempt_challenge` FOREIGN KEY (`challengeId`) REFERENCES `ArcadeDailyChallenge` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_arcade_daily_attempt_game` FOREIGN KEY (`gameId`) REFERENCES `ArcadeGame` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
