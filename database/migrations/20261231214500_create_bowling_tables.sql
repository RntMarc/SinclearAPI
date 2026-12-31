-- Bowling (Karriere): Manuell eingereichte Bowling-Matches (Abende), Runden und Spielerzeilen.
-- Externe Accounts sind nicht erforderlich; Gäste werden über guestName ohne userId geführt.

CREATE TABLE IF NOT EXISTS `BowlingMatch` (
  `id` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `createdByUserId` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `playedDate` date NOT NULL,
  `startTime` time DEFAULT NULL,
  `endTime` time DEFAULT NULL,
  `timezone` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Europe/Berlin',
  `placeId` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `locationName` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `mode` enum('standard','disco','handicap','team') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'standard',
  `photoBase64` mediumtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `photoMime` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `createdAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updatedAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `BowlingMatch_date_idx` (`playedDate`, `startTime`),
  KEY `BowlingMatch_mode_idx` (`mode`),
  KEY `BowlingMatch_place_idx` (`placeId`),
  KEY `BowlingMatch_creator_idx` (`createdByUserId`),
  CONSTRAINT `BowlingMatch_creator_fk`
    FOREIGN KEY (`createdByUserId`) REFERENCES `User` (`id`) ON DELETE SET NULL,
  CONSTRAINT `BowlingMatch_place_fk`
    FOREIGN KEY (`placeId`) REFERENCES `DiscoverPlace` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `BowlingRound` (
  `id` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `matchId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `roundNumber` smallint unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `BowlingRound_match_round_uq` (`matchId`, `roundNumber`),
  CONSTRAINT `BowlingRound_match_fk`
    FOREIGN KEY (`matchId`) REFERENCES `BowlingMatch` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `BowlingPlayerEntry` (
  `id` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `roundId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `position` tinyint unsigned NOT NULL,
  `userId` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `guestName` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `entryMode` enum('frames','quick') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'frames',
  `framesJson` json DEFAULT NULL,
  `totalScore` smallint unsigned NOT NULL,
  `handicap` smallint unsigned NOT NULL DEFAULT 0,
  `strikes` tinyint unsigned DEFAULT NULL,
  `spares` tinyint unsigned DEFAULT NULL,
  `fouls` tinyint unsigned DEFAULT NULL,
  `gutters` tinyint unsigned DEFAULT NULL,
  `splits` tinyint unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `BowlingPlayerEntry_round_pos_uq` (`roundId`, `position`),
  KEY `BowlingPlayerEntry_user_idx` (`userId`, `roundId`),
  CONSTRAINT `BowlingPlayerEntry_round_fk`
    FOREIGN KEY (`roundId`) REFERENCES `BowlingRound` (`id`) ON DELETE CASCADE,
  CONSTRAINT `BowlingPlayerEntry_user_fk`
    FOREIGN KEY (`userId`) REFERENCES `User` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
