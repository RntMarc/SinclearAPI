-- Kennzeichensammler: mehrlaenderfaehige Tabellen fuer Laender, Katalog,
-- Funde, ausgelagerte Beweisfotos (Base64) und GPS-Datenschutzeinstellungen.
--
-- Alle Tabellen nutzen `utf8mb4_unicode_ci` analog zu `User.id`.
-- Abhaengige Zeilen werden per ON DELETE CASCADE entfernt.

-- 1) Aktive/konfigurierte Laender
CREATE TABLE IF NOT EXISTS `LicensePlateCountry` (
  `code` char(2) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `isActive` tinyint(1) NOT NULL DEFAULT '1',
  `sortOrder` int NOT NULL DEFAULT '0',
  `createdAt` datetime(3) NOT NULL,
  `updatedAt` datetime(3) NOT NULL,
  PRIMARY KEY (`code`),
  KEY `LicensePlateCountry_active_sort_idx` (`isActive`, `sortOrder`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2) Kennzeichen-Katalog (pro Land eindeutiges Kuerzel)
CREATE TABLE IF NOT EXISTS `LicensePlateCatalog` (
  `id` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `countryCode` char(2) COLLATE utf8mb4_unicode_ci NOT NULL,
  `code` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL,
  `regionName` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `subdivision` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `category` enum('regular','altkennzeichen') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'regular',
  `isActive` tinyint(1) NOT NULL DEFAULT '1',
  `createdAt` datetime(3) NOT NULL,
  `updatedAt` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `LicensePlateCatalog_country_code_key` (`countryCode`, `code`),
  KEY `LicensePlateCatalog_filter_idx` (`countryCode`, `isActive`, `subdivision`, `category`),
  CONSTRAINT `fk_license_plate_catalog_country`
    FOREIGN KEY (`countryCode`) REFERENCES `LicensePlateCountry` (`code`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3) Funde (genau 1 endgueltiger Fund pro Nutzer und Kennzeichen)
CREATE TABLE IF NOT EXISTS `LicensePlateCatch` (
  `id` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `userId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `plateId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `caughtAt` datetime(3) NOT NULL,
  `timezone` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `latitude` decimal(9,6) DEFAULT NULL,
  `longitude` decimal(9,6) DEFAULT NULL,
  `gpsPrecision` enum('none','approx','exact') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'none',
  `createdAt` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `LicensePlateCatch_user_plate_key` (`userId`, `plateId`),
  KEY `LicensePlateCatch_plate_caught_idx` (`plateId`, `caughtAt`),
  KEY `LicensePlateCatch_user_caught_idx` (`userId`, `caughtAt`),
  KEY `LicensePlateCatch_gps_user_idx` (`gpsPrecision`, `userId`),
  CONSTRAINT `fk_license_plate_catch_user`
    FOREIGN KEY (`userId`) REFERENCES `User` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_license_plate_catch_plate`
    FOREIGN KEY (`plateId`) REFERENCES `LicensePlateCatalog` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4) Ausgelagerte Beweisfotos (Base64-BLOB, nur on-demand gelesen)
CREATE TABLE IF NOT EXISTS `LicensePlateCatchPhoto` (
  `catchId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `content` mediumtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `mimeType` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `width` smallint unsigned NOT NULL,
  `height` smallint unsigned NOT NULL,
  `sizeBytes` int unsigned NOT NULL,
  `contentHash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `createdAt` datetime(3) NOT NULL,
  PRIMARY KEY (`catchId`),
  CONSTRAINT `fk_license_plate_catch_photo_catch`
    FOREIGN KEY (`catchId`) REFERENCES `LicensePlateCatch` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5) GPS-Datenschutzeinstellungen pro Nutzer
CREATE TABLE IF NOT EXISTS `LicensePlateUserSetting` (
  `userId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `gpsMode` enum('none','approx','exact') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'approx',
  `gpsVisibility` enum('private','close_friends','all') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'all',
  `onboardingCompleted` tinyint(1) NOT NULL DEFAULT '0',
  `updatedAt` datetime(3) NOT NULL,
  PRIMARY KEY (`userId`),
  CONSTRAINT `fk_license_plate_user_setting_user`
    FOREIGN KEY (`userId`) REFERENCES `User` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
