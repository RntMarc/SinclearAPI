-- Seed: Gridflow als zweites Arcade-Spiel
--
-- Rerun-sicher: Existiert bereits ein Spiel mit dem Slug "gridflow"
-- (z. B. im Admin-Dashboard angelegt), bleibt der Datensatz unverändert.
-- So überschreibt ein erneutes Anwenden keine manuellen Anpassungen.
--
-- Die Spiel-Dateien liegen unter public/arcade/gridflow/; die WASM-
-- Artefakte werden beim Deploy hochgeladen und sind nicht im Repository.

INSERT INTO `ArcadeGame`
  (`id`, `slug`, `title`, `description`, `thumbnailUrl`, `scoreDirection`, `isActive`, `sortOrder`, `createdAt`, `updatedAt`)
VALUES
  (
    '019b4c2d-8a1e-7d4f-9b32-6c7e1a8f3d20',
    'gridflow',
    'Gridflow',
    'Baue Straßen, Ampeln, Kreisverkehre & Überführungen und halte den Durchgangsverkehr auf einem wachsenden Netz am Laufen.',
    '/arcade/gridflow/thumbnail.png',
    'desc',
    1,
    1,
    UTC_TIMESTAMP(3),
    UTC_TIMESTAMP(3)
  )
ON DUPLICATE KEY UPDATE `slug` = `slug`;
