# Kennzeichensammler

**Kennzeichensammler** ist ein **Flutter-natives Arcade-Spiel** (`launchMode: flutter`,
`flutterRoute: /arcade/kennzeichensammler`). Nutzer fotografieren jedes deutsche
Unterscheidungszeichen (inkl. wiedereingeführter Altkennzeichen) live per Kamera,
schneiden es auf das Ortskennzeichen zu und laden es stark komprimiert hoch.

Die Architektur ist mehrländerfähig: Länder und Kennzeichen liegen in eigenen
Katalogtabellen (`LicensePlateCountry`, `LicensePlateCatalog`).

## Regeln & Rahmenbedingungen

- **Nur Kamera:** Galerie-Upload ist auf allen Plattformen deaktiviert. Geräte
  ohne Kamera können nicht teilnehmen.
- **Optionale OCR-Erkennung (on-demand):** Über `POST /arcade/license-plates/recognize` kann ein Nutzer auf Knopfdruck das fotografierte Ortskürzel über die **Plate Recognizer Snapshot API** vorschlagen lassen (`PLATE_RECOGNIZER_API_KEY` in `.env`). Ohne Key ist die Funktion deaktiviert (`ocrAvailable: false`). Das Spiel bleibt ansonsten vertrauensbasiert; jedes Foto kann gemeldet werden (`objectType = license_plate_entry`).
- **Pflicht-Zuschnitt & starke Kompression:** Clientseitig JPEG, max. **480 px**
  Kantenlänge, Ziel **≤ 20 KB**; serverseitiges hartes Limit **480 px**,
  **30 KB** (JPEG/WebP).
- **Kategorien, Herkunft & Seltenheit:** `category` unterscheidet `regular`, `altkennzeichen` und `special` (Behörden- & Sonderkennzeichen wie `0`, `1`, `BD`, `BP`, `BW`, `THW`, `X`, `Y` unter `Bundesweit` sowie die 13 Landesbehörden wie `NRW`, `BYL` im jeweiligen Bundesland). `originName` speichert bei Altkennzeichen den eigentlichen Ortsnamen (z. B. `CAS` → `Castrop-Rauxel`) und bei regulären Kennzeichen mit abweichendem Kreisnamen den namensgebenden Ort (z. B. `AA` → `Aalen`). Die Spalte `code` nutzt `utf8mb4_bin`, damit Umlaute (`BO` ≠ `BÖ`, `MU` ≠ `MÜ`) eindeutig bleiben. `registeredVehicles` / `registeredVehiclesYear` speichern den verifizierten Kfz-Bestand nach **KBA FZ 1.1 (01.01.2024)** je Zulassungsbezirk (nicht je einzelnem Altkennzeichen; geteilte Bezirke als Summe; `BÜS` und `special` bleiben `NULL`). Daraus wird `rarity` abgeleitet: `very_rare` (< 60.000), `rare` (60.000–119.999), `uncommon` (120.000–199.999), `common` (200.000–349.999), `very_common` (≥ 350.000), `unknown` (`NULL`).
- **Einmaliger Fund:** Pro Nutzer und Kennzeichen existiert genau ein Fund
  (nicht ersetzbar; nur löschen und neu erfassen).
- **Score & Bestenliste:** 1 Punkt pro gefundenem Kennzeichen, Gleichstand nach
  früherem Erreichen (`reachedAt ASC`). Bei jedem Fund/Löschen wird der
  Gesamt-Score als Snapshot-Zeile in `ArcadeScore` synchronisiert.
- **Community-Sammlung:** Zeigt pro Kennzeichen den Status und die Finder-Liste;
  Fotos werden niemals in Listen eingebettet, sondern ausschließlich on-demand
  über `GET /arcade/license-plates/catches/{catchId}/photo` geladen.

## Einstellungen, GPS & Benachrichtigungen

- Standardeinstellung für neue Nutzer (ohne Eintrag in `LicensePlateUserSetting`):
  - `gpsMode = approx` (~1 km, auf 2 Nachkommastellen gerundet)
  - `gpsVisibility = all`
  - `displayMode = district_first` (`district_first`: Kreis groß, Ort klein darunter; `origin_first`: Ort groß, Kreis klein darunter)
  - `notificationMode = disabled` (`disabled` | `instant` | `daily_digest`)
  - `defaultTab = overview` (`overview` | `collection` | `map` | `leaderboard`)
  - `defaultCollectionView = all` (`all` | `subdivisions` | `community`)
  - `onboardingCompleted = false`, `notificationOnboardingCompleted = false`
- Beim ersten Fund zeigt der Client einen kurzen Einrichtungs-Dialog (GPS & Benachrichtigungen); bestehende Nutzer ohne `notificationOnboardingCompleted` werden einmalig nach ihrem Benachrichtigungswunsch gefragt.
- Die API setzt `gpsMode` serverseitig durch: `none` entfernt Koordinaten,
  `approx` rundet auf 2 Dezimalstellen, `exact` speichert auf 6 Dezimalstellen.
- `gpsVisibility` (`private` | `close_friends` | `all`) filtert fremde Pins
  und Finder-Koordinaten serverseitig über `LicensePlatePolicy`.
- Über `applyToExisting` (`keep` | `approx` | `none`) können bestehende
  Koordinaten nachträglich vergröbert oder gelöscht werden.
- **Benachrichtigungen:** Bewusst über `LicensePlateUserSetting.notificationMode` (Default `disabled`) gesteuert statt über `NotificationPreference` (Default `enabled`):
  - `instant`: Sofort-Push (`license_plate_found`) bei jedem Fund eines anderen Spielers.
  - `daily_digest`: Tägliche Zusammenfassung (`license_plate_daily_digest`) via Cron-Task `license_plate_daily_digest` ab 21:00 `Europe/Berlin` (max. 1× pro Tag).

## Datenmodell

Migrationen:
- `database/migrations/20261229233500_add_arcade_launch_mode.sql`
- `database/migrations/20261229233600_create_license_plate_tables.sql`
- `database/migrations/20261229233700_seed_license_plates_de.sql` (712 Kennzeichen: 379 regulär, 333 Altkennzeichen)
- `database/migrations/20261229233800_add_license_plate_on_fire_rule.sql`
- `database/migrations/20261229233900_add_moderation_license_plate_entry.sql`
- `database/migrations/20261230225500_add_license_plate_origin_name.sql` (`originName` für alle 333 Altkennzeichen)
- `database/migrations/20261231125500_fix_license_plate_catalog_collation_and_data.sql` (`utf8mb4_bin` für `code`, Kategorie `special`, fehlende Codes `BÖ`/`MÜ`/`BL`/`MTL` + 21 Behördenkennzeichen, Datenbereinigung)
- `database/migrations/20261231150000_add_license_plate_settings_and_vehicle_counts.sql` (`registeredVehicles` / `registeredVehiclesYear` nach KBA FZ 1.1 2024 sowie erweiterte `LicensePlateUserSetting`-Felder und `LicensePlateCatch_created_idx`)

Tabellen:
- `LicensePlateCountry`
- `LicensePlateCatalog`
- `LicensePlateCatch`
- `LicensePlateCatchPhoto` (ausgelagerte Base64-BLOBs, 1:1 mit `ON DELETE CASCADE`)
- `LicensePlateUserSetting`

## Endpunkte (JWT, Basis `/api/v2/arcade/license-plates`)

| Methode | Pfad | Beschreibung |
|---------|------|--------------|
| `GET` | `/countries` | Aktive Länder inkl. `totalPlates`, `myCaughtCount`, `communityCaughtCount` |
| `GET` | `/catalog?country=DE&subdivision=&category=&rarity=&search=` | Katalog ohne Fotos inkl. eigenem Status, Finder-Anzahl, `registeredVehicles` & `rarity` (Suche priorisiert exakte Kürzel vor Ortsnamen) |
| `GET` | `/plates/{plateId}` | Kennzeichen-Detail inkl. Finder-Liste (ohne Fotos) |
| `GET` | `/catches/me?country=DE` | Eigene Funde (ohne Fotos) |
| `POST` | `/catches` | Neuen Fund mit Foto anlegen (`caughtAt` RFC 3339 + Offset, `timezone` IANA) |
| `DELETE` | `/catches/{catchId}` | Eigenen Fund (oder als Admin) löschen |
| `GET` | `/catches/{catchId}/photo` | On-Demand-Abruf des Originalfotos (ausgenommen von `MediaQualityMiddleware`) |
| `GET` | `/map?country=DE&scope=me\|community\|user&userId=` | Karten-Pins (eigene, Community oder einzelner Spieler; serverseitig nach `gpsVisibility` gefiltert) |
| `GET` | `/users/{userId}?country=DE\|all` | Spielerprofil inkl. Rang, Länderfortschritt und kompletter Sammlung (ohne Fotos, ohne verdeckte GPS-Koordinaten) für Profil- und Vergleichsansicht |
| `POST` | `/recognize` | On-Demand-OCR-Vorschlag per Plate Recognizer Snapshot API (`ocr_disabled` / 503 ohne Key) |
| `GET` | `/leaderboard?country=DE\|all&page=1&limit=20` | Paginierte Rangliste (pro Land oder global) |
| `GET` | `/settings` | Eigene Kennzeichensammler-Einstellungen (GPS, Anzeigemodus, Benachrichtigungen, Standardansichten, OCR-Verfügbarkeit) |
| `PUT` | `/settings` | Einstellungen speichern (inkl. optionalem `applyToExisting` für GPS) |

## Admin-Verwaltung

- HTML-Dashboard: `GET /admin/license-plates` (+ CRUD für Länder & Kennzeichen, sowie Foto-Abruf `GET /admin/license-plates/catches/{catchId}/photo`)
- Admin-JSON-API (`admin.api.read` / `admin.api.write` + Step-up-OTP):
  - `GET|POST /admin-api/license-plates/countries`, `PUT|DELETE /admin-api/license-plates/countries/{code}`
  - `GET|POST /admin-api/license-plates/catalog`, `PUT|DELETE /admin-api/license-plates/catalog/{id}`
  - `DELETE /admin-api/license-plates/catches/{catchId}`

## On Fire

Neue Regel `license_plate_found` (Default: `1` Punkt, Scope `per_target`,
Tageslimit `5`, Cooldown `0 s`).
