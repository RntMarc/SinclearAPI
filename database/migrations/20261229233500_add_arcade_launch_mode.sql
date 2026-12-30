-- ArcadeGame: Unterstuetzung fuer Flutter-native Spiele neben Web-Spielen.
--
-- `launchMode` steuert, ob der Client das Spiel im Browser (`web`) oder als
-- interne Flutter-Route (`flutter`, Pfad in `flutterRoute`) oeffnet.
-- Idempotent: bestehende Zeilen behalten den Default `web`.

ALTER TABLE `ArcadeGame`
  ADD COLUMN `launchMode` enum('web','flutter') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'web' AFTER `scoringMode`,
  ADD COLUMN `flutterRoute` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `launchMode`;

INSERT IGNORE INTO `ArcadeGame`
  (`id`, `slug`, `title`, `description`, `thumbnailUrl`, `scoreDirection`, `scoringMode`, `launchMode`, `flutterRoute`, `isActive`, `sortOrder`, `createdAt`, `updatedAt`)
VALUES
  (
    '019b7a00-0000-7000-8000-000000000001',
    'kennzeichensammler',
    'Kennzeichensammler',
    'Finde jedes deutsche Ortskennzeichen per Kamera und baue deine Sammlung auf.',
    NULL,
    'desc',
    'all_time',
    'flutter',
    '/arcade/kennzeichensammler',
    1,
    40,
    NOW(3),
    NOW(3)
  );
