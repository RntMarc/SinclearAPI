-- Seed: Pfadfinder als drittes Arcade-Spiel (Daily Challenge)
--
-- Rerun-sicher: Existiert bereits ein Spiel mit dem Slug "pathfinder",
-- bleibt der Datensatz unverändert. So überschreibt ein erneutes Anwenden
-- keine manuellen Anpassungen.
--
-- Die Spiel-Dateien liegen unter public/arcade/pathfinder/; die WASM-
-- Artefakte werden beim Deploy hochgeladen und sind nicht im Repository.

INSERT INTO `ArcadeGame`
  (`id`, `slug`, `title`, `description`, `thumbnailUrl`, `scoreDirection`, `scoringMode`, `isActive`, `sortOrder`, `createdAt`, `updatedAt`)
VALUES
  (
    '019b5f12-4c3e-7d8a-9b01-2a4c6e8f1d30',
    'pathfinder',
    'Pfadfinder',
    'Verbinde alle Farbpaare zu durchgehenden Linien, bis jeder Stein belegt ist. Löse täglich eine neue Challenge und halte deine Serie.',
    '/arcade/pathfinder/thumbnail.png',
    'asc',
    'daily',
    1,
    2,
    UTC_TIMESTAMP(3),
    UTC_TIMESTAMP(3)
  )
ON DUPLICATE KEY UPDATE `slug` = `slug`;
