-- Reise-Erinnerungen: optionale 1:n-Zuordnung einer Story zu einer Reise.
--
-- Gespeicherte Erinnerungen (tripId IS NOT NULL) werden vom Cleanup-Cron nicht
-- gelöscht (Views/Reaktionen werden nach der 30-Tage-Kulanzfrist dennoch
-- bereinigt). Beim Löschen der Reise werden zugeordnete Stories über
-- ON DELETE CASCADE sofort mitgelöscht.

ALTER TABLE `Story`
  ADD COLUMN `tripId` varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `userId`,
  ADD KEY `idx_story_trip_created` (`tripId`, `createdAt`),
  ADD CONSTRAINT `fk_story_trip` FOREIGN KEY (`tripId`) REFERENCES `TravelTrip` (`id`) ON DELETE CASCADE;
