-- Doomlings (1st Edition Base Game): Flutter-natives Arcade-Spiel + Karriere-Statistiken.
-- Tabellen fuer Kartenpaket-Metadaten (inkl. remote Cache-Invalidierung), Kartenkatalog,
-- Online-Partien (Live & Async), Tischrunden-Score-Rechner sowie ArcadeGame- & OnFire-Seed.

CREATE TABLE IF NOT EXISTS `DoomlingsPackMeta` (
  `id` tinyint unsigned NOT NULL DEFAULT 1,
  `schemaVersion` int unsigned NOT NULL DEFAULT 1,
  `packId` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'doomlings-base-1st-ed',
  `edition` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'first_edition',
  `label` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Doomlings Base Game (1st Edition)',
  `cardCount` int unsigned NOT NULL DEFAULT 0,
  `packHash` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `cacheGeneration` bigint unsigned NOT NULL DEFAULT 1,
  `cacheInvalidatedAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `assetsJson` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `updatedByUserId` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `updatedAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  CONSTRAINT `DoomlingsPackMeta_updatedBy_fk`
    FOREIGN KEY (`updatedByUserId`) REFERENCES `User` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `DoomlingsCard` (
  `cardKey` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `edition` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'first_edition',
  `cardType` enum('trait','age','catastrophe') COLLATE utf8mb4_unicode_ci NOT NULL,
  `subtypesJson` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `colorsJson` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `points` smallint DEFAULT NULL,
  `pointsVariable` tinyint(1) NOT NULL DEFAULT 0,
  `copies` tinyint unsigned NOT NULL DEFAULT 1,
  `collectionNumber` int unsigned DEFAULT NULL,
  `nameEn` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nameDe` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `textEn` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `textDe` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `flavorEn` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `flavorDe` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `finalCatastropheEn` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `finalCatastropheDe` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `imageFile` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `imageHash` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `sortOrder` int unsigned NOT NULL DEFAULT 0,
  `updatedAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`cardKey`),
  KEY `DoomlingsCard_type_idx` (`cardType`, `sortOrder`),
  KEY `DoomlingsCard_edition_idx` (`edition`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `DoomlingsMatch` (
  `id` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `title` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `mode` enum('live','async') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'live',
  `status` enum('lobby','active','finished','cancelled') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'lobby',
  `createdByUserId` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `stateVersion` int unsigned NOT NULL DEFAULT 1,
  `currentEra` tinyint unsigned NOT NULL DEFAULT 0,
  `catastropheCount` tinyint unsigned NOT NULL DEFAULT 0,
  `phase` varchar(48) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'lobby',
  `activePlayerSeat` tinyint unsigned DEFAULT NULL,
  `firstPlayerSeat` tinyint unsigned NOT NULL DEFAULT 0,
  `winnerUserId` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `stateJson` longtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `turnStartedAt` datetime(3) DEFAULT NULL,
  `turnNotifiedAt` datetime(3) DEFAULT NULL,
  `startedAt` datetime(3) DEFAULT NULL,
  `finishedAt` datetime(3) DEFAULT NULL,
  `timezone` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'UTC',
  `createdAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updatedAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `DoomlingsMatch_status_idx` (`status`, `updatedAt`),
  KEY `DoomlingsMatch_mode_status_idx` (`mode`, `status`),
  KEY `DoomlingsMatch_creator_idx` (`createdByUserId`),
  CONSTRAINT `DoomlingsMatch_creator_fk`
    FOREIGN KEY (`createdByUserId`) REFERENCES `User` (`id`) ON DELETE SET NULL,
  CONSTRAINT `DoomlingsMatch_winner_fk`
    FOREIGN KEY (`winnerUserId`) REFERENCES `User` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `DoomlingsMatchPlayer` (
  `id` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `matchId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `userId` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `seatIndex` tinyint unsigned NOT NULL,
  `status` enum('invited','joined','declined','left') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'invited',
  `genePool` tinyint unsigned NOT NULL DEFAULT 5,
  `faceValueScore` int NOT NULL DEFAULT 0,
  `bonusScore` int NOT NULL DEFAULT 0,
  `catastropheScore` int NOT NULL DEFAULT 0,
  `finalScore` int NOT NULL DEFAULT 0,
  `placement` tinyint unsigned DEFAULT NULL,
  `isWinner` tinyint(1) NOT NULL DEFAULT 0,
  `traitCount` smallint unsigned NOT NULL DEFAULT 0,
  `dominantCount` tinyint unsigned NOT NULL DEFAULT 0,
  `dominantColor` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `joinedAt` datetime(3) DEFAULT NULL,
  `createdAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updatedAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `DoomlingsMatchPlayer_match_user_uq` (`matchId`, `userId`),
  KEY `DoomlingsMatchPlayer_user_status_idx` (`userId`, `status`),
  KEY `DoomlingsMatchPlayer_match_seat_idx` (`matchId`, `seatIndex`),
  CONSTRAINT `DoomlingsMatchPlayer_match_fk`
    FOREIGN KEY (`matchId`) REFERENCES `DoomlingsMatch` (`id`) ON DELETE CASCADE,
  CONSTRAINT `DoomlingsMatchPlayer_user_fk`
    FOREIGN KEY (`userId`) REFERENCES `User` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `DoomlingsMatchEvent` (
  `id` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `matchId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `seq` int unsigned NOT NULL,
  `actorUserId` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `eventType` varchar(48) COLLATE utf8mb4_unicode_ci NOT NULL,
  `payloadJson` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `createdAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `DoomlingsMatchEvent_match_seq_uq` (`matchId`, `seq`),
  KEY `DoomlingsMatchEvent_match_idx` (`matchId`, `seq`),
  CONSTRAINT `DoomlingsMatchEvent_match_fk`
    FOREIGN KEY (`matchId`) REFERENCES `DoomlingsMatch` (`id`) ON DELETE CASCADE,
  CONSTRAINT `DoomlingsMatchEvent_actor_fk`
    FOREIGN KEY (`actorUserId`) REFERENCES `User` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `DoomlingsTabletopMatch` (
  `id` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `createdByUserId` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `title` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Doomlings-Runde',
  `playedDate` date NOT NULL,
  `timezone` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'UTC',
  `placeId` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `locationName` varchar(160) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `finalCatastropheKey` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `notes` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `createdAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updatedAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `DoomlingsTabletopMatch_date_idx` (`playedDate`),
  KEY `DoomlingsTabletopMatch_creator_idx` (`createdByUserId`),
  CONSTRAINT `DoomlingsTabletopMatch_creator_fk`
    FOREIGN KEY (`createdByUserId`) REFERENCES `User` (`id`) ON DELETE SET NULL,
  CONSTRAINT `DoomlingsTabletopMatch_place_fk`
    FOREIGN KEY (`placeId`) REFERENCES `DiscoverPlace` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `DoomlingsTabletopPlayer` (
  `id` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `matchId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `userId` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `guestName` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `seatIndex` tinyint unsigned NOT NULL DEFAULT 0,
  `entryMode` enum('cards','quick') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'cards',
  `genePool` tinyint unsigned NOT NULL DEFAULT 5,
  `handCount` tinyint unsigned NOT NULL DEFAULT 0,
  `cardsJson` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `faceValueScore` int NOT NULL DEFAULT 0,
  `bonusScore` int NOT NULL DEFAULT 0,
  `catastropheScore` int NOT NULL DEFAULT 0,
  `totalScore` int NOT NULL DEFAULT 0,
  `placement` tinyint unsigned NOT NULL DEFAULT 1,
  `isWinner` tinyint(1) NOT NULL DEFAULT 0,
  `dominantColor` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `createdAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updatedAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `DoomlingsTabletopPlayer_match_idx` (`matchId`, `seatIndex`),
  KEY `DoomlingsTabletopPlayer_user_idx` (`userId`),
  CONSTRAINT `DoomlingsTabletopPlayer_match_fk`
    FOREIGN KEY (`matchId`) REFERENCES `DoomlingsTabletopMatch` (`id`) ON DELETE CASCADE,
  CONSTRAINT `DoomlingsTabletopPlayer_user_fk`
    FOREIGN KEY (`userId`) REFERENCES `User` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `DoomlingsPackMeta` (`id`, `schemaVersion`, `packId`, `edition`, `label`, `cardCount`, `packHash`, `cacheGeneration`, `cacheInvalidatedAt`, `updatedAt`)
VALUES (1, 1, 'doomlings-base-1st-ed', 'first_edition', 'Doomlings Base Game (1st Edition)', 0, '', 1, NOW(3), NOW(3));

INSERT IGNORE INTO `ArcadeGame`
  (`id`, `slug`, `title`, `description`, `thumbnailUrl`, `scoreDirection`, `scoringMode`, `launchMode`, `flutterRoute`, `isActive`, `sortOrder`, `createdAt`, `updatedAt`)
VALUES
  (
    '019b7a00-0000-7000-8000-000000000003',
    'doomlings',
    'Doomlings',
    'Sammle Eigenschaften, ueberlebe drei Katastrophen und erziele die meisten Punkte vor dem Weltende – Live, Asynchron oder am Spieltisch.',
    NULL,
    'desc',
    'all_time',
    'flutter',
    '/arcade/doomlings',
    1,
    60,
    NOW(3),
    NOW(3)
  );

INSERT IGNORE INTO `OnFireRule`
  (`actionKey`, `label`, `category`, `description`, `enabled`, `points`, `dailyMaxCount`, `scope`, `cooldownSeconds`, `sortOrder`, `updatedAt`)
VALUES
  (
    'doomlings_match_completed',
    'Doomlings-Partie abgeschlossen',
    'Arcade',
    'Eine Online- oder Tischrunde Doomlings abschliessen.',
    1,
    4,
    3,
    'per_target',
    0,
    118,
    NOW(3)
  );
