-- Markiert, ob eine Ankuendigung bereits per Notification zugestellt wurde.
--
-- notifiedAt = NULL bedeutet: aktiv und noch nicht zugestellt. Der Cron-Task
-- announcement_notifications stellt faellige Ankuendigungen zu und setzt
-- anschliessend notifiedAt. Inaktive Ankuendigungen werden beim Anlegen
-- direkt als zugestellt markiert, damit eine spaetere Aktivierung keine
-- unerwartete Notification ausloest.
ALTER TABLE `Announcement`
  ADD COLUMN `notifiedAt` datetime(3) DEFAULT NULL AFTER `updatedAt`,
  ADD KEY `Announcement_notification_idx` (`isActive`, `notifiedAt`, `validFrom`);
