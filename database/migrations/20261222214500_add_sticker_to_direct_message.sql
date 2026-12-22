-- Chat-Sticker-Unterstützung:
-- Erweitert DirectMessage.type und DirectMessageAttachment.kind um 'sticker'.
-- Es gibt keine separate Sticker-Bibliothekstabelle; gesendete Sticker werden
-- wie reguläre Chat-Nachrichten inklusive Anhängen nach der eingestellten
-- Aufbewahrungsfrist automatisch über FK ON DELETE CASCADE gelöscht.

ALTER TABLE `DirectMessage`
  MODIFY COLUMN `type` enum('text','image','location','sticker') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'text';

ALTER TABLE `DirectMessageAttachment`
  MODIFY COLUMN `kind` enum('image','sticker') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'image';
