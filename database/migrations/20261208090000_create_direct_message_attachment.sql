-- Anhaenge zu Chat-Nachrichten.
--
-- Eine Nachricht kann optional mehrere Anhaenge enthalten. `kind` beschreibt
-- die Art des Anhangs (aktuell nur `image`), `content` enthaelt den Inhalt als
-- rohes Base64 (ohne `data:`-Praefix, analog zu `Story.image`).
--
-- `contentHash` ist der SHA-256-Hash der dekodierten Bildbytes und dient der
-- Retry-Dedupe: Ein identisches Anhang-Set desselben Senders im selben Chat
-- innerhalb von 10 Minuten wird als Duplikat behandelt.
-- `position` haelt die Reihenfolge der Anhaenge innerhalb einer Nachricht.
--
-- Hart-Loeschungen der Nachricht (Admin, 90-Tage-Cron, User-Cascade) entfernen
-- die Anhaenge automatisch per FK-Cascade.
CREATE TABLE `DirectMessageAttachment` (
  `id` varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `messageId` varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `kind` enum('image') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'image',
  `content` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `contentHash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `mimeType` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `width` int unsigned NOT NULL,
  `height` int unsigned NOT NULL,
  `sizeBytes` int unsigned NOT NULL,
  `position` tinyint unsigned NOT NULL DEFAULT 0,
  `createdAt` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `idx_dma_message_position` (`messageId`,`position`),
  KEY `idx_dma_hash` (`contentHash`),
  CONSTRAINT `fk_dma_message` FOREIGN KEY (`messageId`) REFERENCES `DirectMessage` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dedupe-Kandidaten werden per Chat + Sender + Zeitfenster gesucht.
ALTER TABLE `DirectMessage`
  ADD KEY `idx_dm_conv_sender_created` (`conversationId`,`senderId`,`createdAt`);
