-- Antworten auf Stories im Chat:
-- Verknüpft eine Direktnachricht optional mit einer Story.
-- `isStoryReply` bleibt nach Ablauf/Löschen der Story erhalten, damit der Chat
-- weiterhin „Story nicht mehr verfügbar“ anzeigen kann, obwohl der FK per
-- ON DELETE SET NULL `replyToStoryId` auf NULL setzt.

ALTER TABLE `DirectMessage`
  ADD COLUMN `replyToStoryId` varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `replyToMessageId`,
  ADD COLUMN `isStoryReply` tinyint(1) NOT NULL DEFAULT 0 AFTER `replyToStoryId`,
  ADD KEY `idx_dm_reply_to_story` (`replyToStoryId`),
  ADD CONSTRAINT `fk_dm_reply_to_story`
    FOREIGN KEY (`replyToStoryId`) REFERENCES `Story` (`id`) ON DELETE SET NULL;
