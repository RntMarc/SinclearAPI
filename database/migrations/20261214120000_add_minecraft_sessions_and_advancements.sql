-- Minecraft-Sessions und Advancements.
--
-- Sessions werden vom Plugin beim Verlassen/Stoppen gemeldet und enthalten
-- Delta-Zaehler der Session. Achievements bestehen aus einem Katalog je Quelle
-- (Server + Welt) und den erledigten Advancements je Spieler inklusive
-- Abschlusszeitpunkt.

CREATE TABLE IF NOT EXISTS `MinecraftSession` (
  `id` char(36) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
  `sourceId` int NOT NULL,
  `playerUuid` char(36) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
  `startedAt` datetime(3) NOT NULL,
  `endedAt` datetime(3) NOT NULL,
  `durationTicks` bigint NOT NULL,
  `receivedAt` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_minecraft_session_player_ended` (`sourceId`, `playerUuid`, `endedAt`),
  KEY `idx_minecraft_session_source_ended` (`sourceId`, `endedAt`),
  KEY `fk_minecraft_session_player` (`playerUuid`),
  CONSTRAINT `fk_minecraft_session_source` FOREIGN KEY (`sourceId`) REFERENCES `MinecraftSource` (`id`),
  CONSTRAINT `fk_minecraft_session_player` FOREIGN KEY (`playerUuid`) REFERENCES `MinecraftPlayer` (`uuid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `MinecraftSessionStat` (
  `sessionId` char(36) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
  `statKeyId` int NOT NULL,
  `value` bigint NOT NULL,
  PRIMARY KEY (`sessionId`, `statKeyId`),
  KEY `fk_minecraft_session_stat_key` (`statKeyId`),
  CONSTRAINT `fk_minecraft_session_stat_session` FOREIGN KEY (`sessionId`) REFERENCES `MinecraftSession` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_minecraft_session_stat_key` FOREIGN KEY (`statKeyId`) REFERENCES `MinecraftStatKey` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `MinecraftAdvancement` (
  `sourceId` int NOT NULL,
  `advancementKey` varchar(150) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
  `parentKey` varchar(150) CHARACTER SET ascii COLLATE ascii_general_ci DEFAULT NULL,
  `rootKey` varchar(150) CHARACTER SET ascii COLLATE ascii_general_ci DEFAULT NULL,
  `frame` varchar(16) NOT NULL DEFAULT 'task',
  `titleKey` varchar(255) DEFAULT NULL,
  `title` varchar(255) NOT NULL,
  `descriptionKey` varchar(255) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `icon` varchar(150) DEFAULT NULL,
  `hidden` tinyint(1) NOT NULL DEFAULT 0,
  `updatedAt` datetime(3) NOT NULL,
  PRIMARY KEY (`sourceId`, `advancementKey`),
  CONSTRAINT `fk_minecraft_advancement_source` FOREIGN KEY (`sourceId`) REFERENCES `MinecraftSource` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `MinecraftPlayerAdvancement` (
  `sourceId` int NOT NULL,
  `playerUuid` char(36) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
  `advancementKey` varchar(150) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
  `completedAt` datetime(3) NOT NULL,
  `receivedAt` datetime(3) NOT NULL,
  PRIMARY KEY (`sourceId`, `playerUuid`, `advancementKey`),
  KEY `idx_minecraft_player_advancement_player` (`playerUuid`, `sourceId`),
  KEY `idx_minecraft_player_advancement_key` (`sourceId`, `advancementKey`),
  CONSTRAINT `fk_minecraft_player_advancement_source` FOREIGN KEY (`sourceId`) REFERENCES `MinecraftSource` (`id`),
  CONSTRAINT `fk_minecraft_player_advancement_player` FOREIGN KEY (`playerUuid`) REFERENCES `MinecraftPlayer` (`uuid`),
  CONSTRAINT `fk_minecraft_player_advancement_catalog` FOREIGN KEY (`sourceId`, `advancementKey`) REFERENCES `MinecraftAdvancement` (`sourceId`, `advancementKey`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
