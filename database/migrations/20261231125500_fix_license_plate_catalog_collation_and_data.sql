-- Kennzeichensammler: Collation-Fix (utf8mb4_bin für code), Sonder-/Behördenkennzeichen,
-- fehlende Gebietskörperschaften (BÖ, MÜ, BL, MTL), Bereinigung fehlerhafter Einträge
-- und namensgebende Ortsnamen (originName) für reguläre Kennzeichen.
-- Alle bestehenden IDs in LicensePlateCatalog bleiben unverändert.

-- 1) Exakte Unterscheidung von Umlauten (BO != BÖ, MU != MÜ) im UNIQUE KEY
ALTER TABLE `LicensePlateCatalog`
  MODIFY COLUMN `code` varchar(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  MODIFY COLUMN `category` enum('regular','altkennzeichen','special') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'regular';

-- 2) Korrektur bestehender Datensätze (nach Collation-Umstellung; bestehende IDs bleiben erhalten)
UPDATE `LicensePlateCatalog` SET `originName` = NULL, `category` = 'regular', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'BO';
UPDATE `LicensePlateCatalog` SET `originName` = 'Bad Reichenhall', `category` = 'altkennzeichen', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'REI';
UPDATE `LicensePlateCatalog` SET `originName` = 'Sinsheim', `category` = 'altkennzeichen', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'SNH';
UPDATE `LicensePlateCatalog` SET `originName` = 'Worbis', `category` = 'altkennzeichen', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'WBS';
UPDATE `LicensePlateCatalog` SET `regionName` = 'Zollernalbkreis / Landkreis Freudenstadt', `originName` = 'Hechingen', `category` = 'altkennzeichen', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'HCH';
UPDATE `LicensePlateCatalog` SET `regionName` = 'Stadt Fürth / Landkreis Fürth', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'FÜ';
UPDATE `LicensePlateCatalog` SET `regionName` = 'Region Hannover', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'H';
UPDATE `LicensePlateCatalog` SET `regionName` = 'Landkreis Göttingen / Stadt Göttingen', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'GÖ';
UPDATE `LicensePlateCatalog` SET `regionName` = 'Stadt Coburg / Landkreis Coburg', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'CO';
UPDATE `LicensePlateCatalog` SET `regionName` = 'Stadt Coburg / Landkreis Coburg', `originName` = 'Neustadt bei Coburg', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'NEC';
UPDATE `LicensePlateCatalog` SET `regionName` = 'Stadt Bonn', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'BN';
UPDATE `LicensePlateCatalog` SET `originName` = 'Waldmünchen', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'WÜM';
UPDATE `LicensePlateCatalog` SET `originName` = 'Wolfstein', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'WOS';
UPDATE `LicensePlateCatalog` SET `originName` = 'Wanzleben', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'WZL';
UPDATE `LicensePlateCatalog` SET `originName` = 'Anhalt-Zerbst', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'AZE';

-- 3) Namensgebende Ortsnamen für reguläre Kennzeichen mit abweichendem Kreisnamen
UPDATE `LicensePlateCatalog` SET `originName` = 'Aalen', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'AA';
UPDATE `LicensePlateCatalog` SET `originName` = 'Apolda', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'AP';
UPDATE `LicensePlateCatalog` SET `originName` = 'Backnang / Bördekreis', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'BK';
UPDATE `LicensePlateCatalog` SET `originName` = 'Bergheim', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'BM';
UPDATE `LicensePlateCatalog` SET `originName` = 'Brake (Unterweser)', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'BRA';
UPDATE `LicensePlateCatalog` SET `originName` = 'Daun', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'DAU';
UPDATE `LicensePlateCatalog` SET `originName` = 'Donauwörth', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'DON';
UPDATE `LicensePlateCatalog` SET `originName` = 'Bad Ems', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'EMS';
UPDATE `LicensePlateCatalog` SET `originName` = 'Erbach', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'ERB';
UPDATE `LicensePlateCatalog` SET `originName` = 'Eschwege', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'ESW';
UPDATE `LicensePlateCatalog` SET `originName` = 'Friedberg (Hessen)', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'FB';
UPDATE `LicensePlateCatalog` SET `originName` = 'Freiberg', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'FG';
UPDATE `LicensePlateCatalog` SET `originName` = 'Friedrichshafen', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'FN';
UPDATE `LicensePlateCatalog` SET `originName` = 'Bergisch Gladbach', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'GL';
UPDATE `LicensePlateCatalog` SET `originName` = 'Gummersbach', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'GM';
UPDATE `LicensePlateCatalog` SET `originName` = 'Haßfurt', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'HAS';
UPDATE `LicensePlateCatalog` SET `originName` = 'Bad Hersfeld', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'HEF';
UPDATE `LicensePlateCatalog` SET `originName` = 'Heide', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'HEI';
UPDATE `LicensePlateCatalog` SET `originName` = 'Bad Homburg vor der Höhe', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'HG';
UPDATE `LicensePlateCatalog` SET `originName` = 'Homburg', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'HOM';
UPDATE `LicensePlateCatalog` SET `originName` = 'Heppenheim', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'HP';
UPDATE `LicensePlateCatalog` SET `originName` = 'Homberg (Efze)', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'HR';
UPDATE `LicensePlateCatalog` SET `originName` = 'Itzehoe', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'IZ';
UPDATE `LicensePlateCatalog` SET `originName` = 'Korbach', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'KB';
UPDATE `LicensePlateCatalog` SET `originName` = 'Kirchheimbolanden', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'KIB';
UPDATE `LicensePlateCatalog` SET `originName` = 'Künzelsau', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'KÜN';
UPDATE `LicensePlateCatalog` SET `originName` = 'Lauf an der Pegnitz', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'LAU';
UPDATE `LicensePlateCatalog` SET `originName` = 'Mindelheim', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'MN';
UPDATE `LicensePlateCatalog` SET `originName` = 'Mosbach', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'MOS';
UPDATE `LicensePlateCatalog` SET `originName` = 'Münchner Umland', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'MU';
UPDATE `LicensePlateCatalog` SET `originName` = 'München', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'MUC';
UPDATE `LicensePlateCatalog` SET `originName` = 'Bad Neustadt an der Saale', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'NES';
UPDATE `LicensePlateCatalog` SET `originName` = 'Nordhorn', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'NOH';
UPDATE `LicensePlateCatalog` SET `originName` = 'Bad Oldesloe', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'OD';
UPDATE `LicensePlateCatalog` SET `originName` = 'Offenburg', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'OG';
UPDATE `LicensePlateCatalog` SET `originName` = 'Pfarrkirchen', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'PAN';
UPDATE `LicensePlateCatalog` SET `originName` = 'Pirna', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'PIR';
UPDATE `LicensePlateCatalog` SET `originName` = 'Ratzeburg', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'RZ';
UPDATE `LicensePlateCatalog` SET `originName` = 'Rüdesheim am Rhein', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'RÜD';
UPDATE `LicensePlateCatalog` SET `originName` = 'Stadthagen', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'SHG';
UPDATE `LicensePlateCatalog` SET `originName` = 'Simmern/Hunsrück', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'SIM';
UPDATE `LicensePlateCatalog` SET `originName` = 'Siegburg', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'SU';
UPDATE `LicensePlateCatalog` SET `originName` = 'Tauberbischofsheim', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'TBB';
UPDATE `LicensePlateCatalog` SET `originName` = 'Torgau, Delitzsch, Oschatz', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'TDO';
UPDATE `LicensePlateCatalog` SET `originName` = 'Villingen-Schwenningen', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'VS';
UPDATE `LicensePlateCatalog` SET `originName` = 'Winsen (Luhe)', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'WL';
UPDATE `LicensePlateCatalog` SET `originName` = 'Waiblingen', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'WN';
UPDATE `LicensePlateCatalog` SET `originName` = 'Westerstede', `updatedAt` = NOW(3) WHERE `countryCode` = 'DE' AND `code` = 'WST';

-- 4) Fehlende Gebietskörperschaften (BÖ, MÜ, BL, MTL) sowie Behörden- & Sonderkennzeichen
INSERT IGNORE INTO `LicensePlateCatalog` (`id`, `countryCode`, `code`, `regionName`, `originName`, `subdivision`, `category`, `isActive`, `createdAt`, `updatedAt`) VALUES
  ('01a2cbf4-27f9-7001-b9b1-f372fe94f82a', 'DE', 'BÖ', 'Landkreis Börde', NULL, 'Sachsen-Anhalt', 'regular', 1, NOW(3), NOW(3)),
  ('01a2cbf4-27fa-7002-b362-6d2c7ddf743f', 'DE', 'MÜ', 'Landkreis Mühldorf am Inn', NULL, 'Bayern', 'regular', 1, NOW(3), NOW(3)),
  ('01a2cbf4-27fb-7003-ad13-e6e5fd29f054', 'DE', 'BL', 'Zollernalbkreis', 'Balingen', 'Baden-Württemberg', 'regular', 1, NOW(3), NOW(3)),
  ('01a2cbf4-27fc-7004-a6c4-609f7c746c69', 'DE', 'MTL', 'Landkreis Leipzig', 'Muldentalkreis', 'Sachsen', 'altkennzeichen', 1, NOW(3), NOW(3)),
  ('01a2cbf4-27fd-7005-a075-da58fbbee87e', 'DE', '0', 'Diplomatisches Korps / Bundespräsident / Bundeskanzler', NULL, 'Bundesweit', 'special', 1, NOW(3), NOW(3)),
  ('01a2cbf4-27fe-7006-9a26-54127b096493', 'DE', '1', 'Bundestagspräsident', NULL, 'Bundesweit', 'special', 1, NOW(3), NOW(3)),
  ('01a2cbf4-27ff-7007-93d7-cdcbfa53e0a8', 'DE', 'BD', 'Bundestag, Bundesrat, Bundesregierung, Bundesverfassungsgericht', 'Bundesdienst', 'Bundesweit', 'special', 1, NOW(3), NOW(3)),
  ('01a2cbf4-2800-7008-8d88-4785799e5cbd', 'DE', 'BP', 'Bundespolizei', NULL, 'Bundesweit', 'special', 1, NOW(3), NOW(3)),
  ('01a2cbf4-2801-7009-8739-c13ef8e8d8d2', 'DE', 'BW', 'Wasserstraßen- und Schifffahrtsverwaltung des Bundes', NULL, 'Bundesweit', 'special', 1, NOW(3), NOW(3)),
  ('01a2cbf4-2802-700a-80ea-3af8783354e7', 'DE', 'THW', 'Bundesanstalt Technisches Hilfswerk', NULL, 'Bundesweit', 'special', 1, NOW(3), NOW(3)),
  ('01a2cbf4-2803-700b-ba9b-b4b1f77dd0fc', 'DE', 'X', 'Internationale Hauptquartiere (NATO)', NULL, 'Bundesweit', 'special', 1, NOW(3), NOW(3)),
  ('01a2cbf4-2804-700c-b44c-2e6b76c84d11', 'DE', 'Y', 'Bundeswehr', NULL, 'Bundesweit', 'special', 1, NOW(3), NOW(3)),
  ('01a2cbf4-2805-700d-adfd-a824f612c926', 'DE', 'BBL', 'Brandenburgische Landesregierung, Landtag und Polizei', NULL, 'Brandenburg', 'special', 1, NOW(3), NOW(3)),
  ('01a2cbf4-2806-700e-a7ae-21de755d453b', 'DE', 'BWL', 'Baden-Württembergischer Landtag, Landesregierung und Polizei', NULL, 'Baden-Württemberg', 'special', 1, NOW(3), NOW(3)),
  ('01a2cbf4-2807-700f-a15f-9b97f4a7c150', 'DE', 'BYL', 'Bayerischer Landtag und Landesregierung', NULL, 'Bayern', 'special', 1, NOW(3), NOW(3)),
  ('01a2cbf4-2808-7010-9b10-155173f23d65', 'DE', 'HEL', 'Hessischer Landtag und Landesregierung', NULL, 'Hessen', 'special', 1, NOW(3), NOW(3)),
  ('01a2cbf4-2809-7011-94c1-8f0af33cb97a', 'DE', 'LSA', 'Land Sachsen-Anhalt (Landesregierung, Landtag und Polizei)', NULL, 'Sachsen-Anhalt', 'special', 1, NOW(3), NOW(3)),
  ('01a2cbf4-280a-7012-8e72-08c47287358f', 'DE', 'LSN', 'Landtag Sachsen und Landesregierung', NULL, 'Sachsen', 'special', 1, NOW(3), NOW(3)),
  ('01a2cbf4-280b-7013-8823-827df1d1b1a4', 'DE', 'MVL', 'Mecklenburg-Vorpommerscher Landtag, Landesregierung und Polizei', NULL, 'Mecklenburg-Vorpommern', 'special', 1, NOW(3), NOW(3)),
  ('01a2cbf4-280c-7014-81d4-fc37711c2db9', 'DE', 'NL', 'Niedersächsischer Landtag und Landesregierung', NULL, 'Niedersachsen', 'special', 1, NOW(3), NOW(3)),
  ('01a2cbf4-280d-7015-bb85-75f0f066a9ce', 'DE', 'NRW', 'Nordrhein-Westfalen (Landesregierung, Landtag und Polizei)', NULL, 'Nordrhein-Westfalen', 'special', 1, NOW(3), NOW(3)),
  ('01a2cbf4-280e-7016-b536-efaa6fb125e3', 'DE', 'RPL', 'Rheinland-Pfälzischer Landtag, Landesregierung und Polizei', NULL, 'Rheinland-Pfalz', 'special', 1, NOW(3), NOW(3)),
  ('01a2cbf4-280f-7017-aee7-6963eefba1f8', 'DE', 'SAL', 'Saarländischer Landtag, Landesregierung und Polizei', NULL, 'Saarland', 'special', 1, NOW(3), NOW(3)),
  ('01a2cbf4-2810-7018-a898-e31d6e461e0d', 'DE', 'SH', 'Schleswig-Holstein (Landesregierung, Landtag und Polizei)', NULL, 'Schleswig-Holstein', 'special', 1, NOW(3), NOW(3)),
  ('01a2cbf4-2811-7019-a249-5cd6ed909a22', 'DE', 'THL', 'Thüringer Landtag, Landesregierung und Polizei', NULL, 'Thüringen', 'special', 1, NOW(3), NOW(3));
