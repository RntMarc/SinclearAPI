-- --------------------------------------------------------
-- Host:                         mmrtk.lima-db.de
-- Server-Version:               8.4.10-10 - Percona Server (GPL), Release '10', Revision 'd76e81f4'
-- Server-Betriebssystem:        Linux
-- HeidiSQL Version:             12.23.1.1069
-- --------------------------------------------------------

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET NAMES utf8 */;
/*!50503 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;

-- Exportiere Struktur von Tabelle db_320383_55.PtLeg
CREATE TABLE IF NOT EXISTS `PtLeg` (
  `id` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `journeyId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `legIndex` tinyint NOT NULL,
  `mode` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `lineName` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `lineProduct` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fromStationId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fromStationName` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `toStationId` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `toStationName` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tripId` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `plannedDeparture` datetime NOT NULL,
  `plannedArrival` datetime NOT NULL,
  `actualDeparture` datetime DEFAULT NULL,
  `actualArrival` datetime DEFAULT NULL,
  `departureDelay` int DEFAULT NULL,
  `arrivalDelay` int DEFAULT NULL,
  `departurePlatform` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `arrivalPlatform` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cancelled` tinyint(1) DEFAULT '0',
  `realTimeState` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `rawResponse` json DEFAULT NULL,
  `lastCheckedAt` datetime(3) DEFAULT NULL,
  `createdAt` datetime(3) NOT NULL,
  `updatedAt` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_pt_leg_journey` (`journeyId`),
  KEY `idx_pt_leg_trip` (`tripId`),
  KEY `idx_pt_leg_lastChecked` (`lastCheckedAt`),
  KEY `idx_pt_leg_active_window` (`cancelled`,`plannedArrival`,`plannedDeparture`),
  CONSTRAINT `fk_pt_leg_journey` FOREIGN KEY (`journeyId`) REFERENCES `PtJourney` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Daten-Export vom Benutzer nicht ausgewählt

/*!40103 SET TIME_ZONE=IFNULL(@OLD_TIME_ZONE, 'system') */;
/*!40101 SET SQL_MODE=IFNULL(@OLD_SQL_MODE, '') */;
/*!40014 SET FOREIGN_KEY_CHECKS=IFNULL(@OLD_FOREIGN_KEY_CHECKS, 1) */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40111 SET SQL_NOTES=IFNULL(@OLD_SQL_NOTES, 1) */;
