-- Admin-Ankuendigungen fuer das Dashboard.
--
-- Nur Admins schreiben; alle eingeloggten Nutzer lesen die aktuell gueltigen
-- Meldungen ueber GET /announcements. Die Sichtbarkeit ergibt sich aus
-- isActive plus Zeitfenster (validFrom/validUntil, UTC); abgelaufene
-- Meldungen verschwinden dadurch von selbst aus dem Widget.
CREATE TABLE IF NOT EXISTS `Announcement` (
  `id` varchar(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `title` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `text` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `severity` enum('info','warning','critical') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'info',
  `linkUrl` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `linkLabel` varchar(60) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `isActive` tinyint(1) NOT NULL DEFAULT '1',
  `validFrom` datetime(3) DEFAULT NULL,
  `validUntil` datetime(3) DEFAULT NULL,
  `createdBy` varchar(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `createdAt` datetime(3) NOT NULL,
  `updatedAt` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `Announcement_window_idx` (`isActive`,`validFrom`,`validUntil`),
  KEY `Announcement_created_idx` (`createdAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
