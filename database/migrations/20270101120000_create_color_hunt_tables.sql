-- Color Hunt (Farbenjagd): Flutter-natives Arcade-Spiel.
-- Tabellen fuer Runden, Teilnehmer, Slot-Eintraege und ausgelagerte Foto-BLOBs (60-Tage-Retention),
-- plus ArcadeGame-Seed, On-Fire-Regel und ModerationRequest objectType.

CREATE TABLE IF NOT EXISTS `ColorHuntRound` (
  `id` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `title` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `creatorId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `mode` enum('solo','private','open') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'private',
  `colorMode` enum('individual','shared') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'individual',
  `sharedColorKey` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `gridSize` tinyint unsigned NOT NULL DEFAULT 4,
  `status` enum('active','ended') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'active',
  `startsAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `endsAt` datetime(3) DEFAULT NULL,
  `endedAt` datetime(3) DEFAULT NULL,
  `timezone` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'UTC',
  `photosPurgedAt` datetime(3) DEFAULT NULL,
  `createdAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updatedAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `ColorHuntRound_status_ends_idx` (`status`, `endsAt`),
  KEY `ColorHuntRound_mode_status_idx` (`mode`, `status`),
  KEY `ColorHuntRound_purge_idx` (`status`, `photosPurgedAt`, `endedAt`),
  KEY `ColorHuntRound_creator_idx` (`creatorId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ColorHuntParticipant` (
  `id` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `roundId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `userId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` enum('invited','joined','declined') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'invited',
  `colorKey` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `rerollUsed` tinyint(1) NOT NULL DEFAULT 0,
  `totalPoints` int unsigned NOT NULL DEFAULT 0,
  `filledCount` tinyint unsigned NOT NULL DEFAULT 0,
  `completedAt` datetime(3) DEFAULT NULL,
  `joinedAt` datetime(3) DEFAULT NULL,
  `createdAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updatedAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `ColorHuntParticipant_round_user_uq` (`roundId`, `userId`),
  KEY `ColorHuntParticipant_user_status_idx` (`userId`, `status`),
  KEY `ColorHuntParticipant_round_score_idx` (`roundId`, `status`, `totalPoints`),
  CONSTRAINT `ColorHuntParticipant_round_fk`
    FOREIGN KEY (`roundId`) REFERENCES `ColorHuntRound` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ColorHuntEntry` (
  `id` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `roundId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `participantId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `userId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `slotIndex` tinyint unsigned NOT NULL,
  `colorMatchPercent` tinyint unsigned NOT NULL DEFAULT 0,
  `points` tinyint unsigned NOT NULL DEFAULT 1,
  `capturedAt` datetime(3) NOT NULL,
  `timezone` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'UTC',
  `createdAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updatedAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `ColorHuntEntry_participant_slot_uq` (`participantId`, `slotIndex`),
  KEY `ColorHuntEntry_round_idx` (`roundId`),
  KEY `ColorHuntEntry_user_idx` (`userId`),
  CONSTRAINT `ColorHuntEntry_round_fk`
    FOREIGN KEY (`roundId`) REFERENCES `ColorHuntRound` (`id`) ON DELETE CASCADE,
  CONSTRAINT `ColorHuntEntry_participant_fk`
    FOREIGN KEY (`participantId`) REFERENCES `ColorHuntParticipant` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ColorHuntEntryPhoto` (
  `entryId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `mimeType` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `thumbMime` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'image/webp',
  `width` smallint unsigned NOT NULL,
  `height` smallint unsigned NOT NULL,
  `sizeBytes` int unsigned NOT NULL,
  `photoData` mediumblob NOT NULL,
  `thumbData` blob NOT NULL,
  `createdAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`entryId`),
  CONSTRAINT `ColorHuntEntryPhoto_entry_fk`
    FOREIGN KEY (`entryId`) REFERENCES `ColorHuntEntry` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `ArcadeGame`
  (`id`, `slug`, `title`, `description`, `thumbnailUrl`, `scoreDirection`, `scoringMode`, `launchMode`, `flutterRoute`, `isActive`, `sortOrder`, `createdAt`, `updatedAt`)
VALUES
  (
    '019b7a00-0000-7000-8000-000000000002',
    'color-hunt',
    'Color Hunt',
    'Fotografiere Alltagsgegenstaende in deiner Zielfarbe, fuelle dein Raster und tritt allein oder mit Freunden an.',
    NULL,
    'desc',
    'all_time',
    'flutter',
    '/arcade/color-hunt',
    1,
    50,
    NOW(3),
    NOW(3)
  );

INSERT IGNORE INTO `OnFireRule`
  (`actionKey`, `label`, `category`, `description`, `enabled`, `points`, `dailyMaxCount`, `scope`, `cooldownSeconds`, `sortOrder`, `updatedAt`)
VALUES
  (
    'color_hunt_round_completed',
    'Color-Hunt-Runde abgeschlossen',
    'Arcade',
    'Eine Color-Hunt-Runde mit mindestens 3 Fotos abschliessen.',
    1,
    3,
    3,
    'per_target',
    0,
    116,
    NOW(3)
  );

ALTER TABLE `ModerationRequest`
  MODIFY COLUMN `objectType` enum(
    'user',
    'forum_post',
    'recipe',
    'explore_place',
    'recipe_review',
    'forum_comment',
    'explore_comment',
    'feedback_suggestion',
    'feedback_comment',
    'travel_trip',
    'travel_event',
    'travel_accommodation',
    'travel_ticket',
    'subscription',
    'calendar_event',
    'story',
    'chat_message',
    'license_plate_entry',
    'color_hunt_entry'
  ) COLLATE utf8mb4_unicode_ci NOT NULL;
