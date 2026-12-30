# App-Version & Updates

Die API bietet einen öffentlichen Endpoint, um die aktuelle App-Version abzurufen.
Die Android-App nutzt diesen Endpoint, um bei jedem Start zu prüfen, ob ein Update verfügbar ist.

## Update-Flow

```mermaid
sequenceDiagram
    participant App
    participant API
    participant Server

    Note over App: App startet

    App->>API: GET /app/version
    API->>Server: app_version.json lesen
    Server-->>API: { version, versionCode, downloadUrl, changelog }
    API-->>App: 200 { version, versionCode, downloadUrl, changelog }

    App->>App: package_info_plus: lokale Version auslesen

    alt versionCode > lokale VersionCode
        App->>App: Update-Dialog anzeigen
        Note over App: Nutzer klickt "Herunterladen"

        App->>Server: APK herunterladen (downloadUrl)
        Server-->>App: APK-Datei

        App->>App: open_file: APK öffnen
        Note over App: Android-Installer startet<br/>Nutzer bestätigt Installation
    else Kein Update verfügbar
        App->>App: Normal fortfahren
    end
```

## Endpoints

| Methode | Pfad | Auth | Beschreibung |
|---------|------|------|-------------|
| `GET` | `/api/v2/app/version` | Keine | Aktuelle Version abfragen |
| `GET` | `/api/v2/app/changelogs` | Keine | Changelog-Historie (optional gefiltert ab `sinceVersionCode`) abfragen |

### GET /api/v2/app/version

Gibt die aktuell auf dem Server verfügbare App-Version zurück.
Dieser Endpoint ist öffentlich zugänglich und erfordert keine Authentifizierung.

**Response (200):**
```json
{
    "version": "0.5.0",
    "versionCode": 5,
    "downloadUrl": "https://sinclear.de/downloads/sinclear-v0.5.0.apk",
    "changelog": [
        "Erste öffentliche Version"
    ]
}
```

**Fehler:** `503 version_info_unavailable`, `503 version_info_invalid`

### GET /api/v2/app/changelogs

Gibt die Changelog-Historie absteigend nach `versionCode` zurück. Dieser
Endpoint ist öffentlich zugänglich und wird auf **allen** Plattformen genutzt:

- nach einem Update für den einmaligen „Was ist neu“-Dialog (`?sinceVersionCode=...`)
- in den Einstellungen für die Changelog-Historie (Tippen auf die Versionsnummer)

Existiert `changelog_history.json` noch nicht, fällt die API auf
`app_version.json` als einzelnen Eintrag zurück. Ist keine gültige Datei
vorhanden, antwortet der Endpoint mit `{ "entries": [] }`.

**Query-Parameter:**

| Parameter | Typ | Default | Beschreibung |
|-----------|-----|---------|--------------|
| `sinceVersionCode` | `integer` | – | Liefert nur Einträge mit `versionCode > sinceVersionCode` |
| `limit` | `integer` | `20` | Maximale Anzahl Einträge (`1`–`100`) |

**Response (200):**
```json
{
    "entries": [
        {
            "version": "0.15.5",
            "versionCode": 100049,
            "releasedAt": "2026-12-30T22:15:00Z",
            "changelog": [
                "Changelogs nach Updates auf allen Plattformen"
            ]
        }
    ]
}
```

## Versionsverwaltung

### Datei: `app_version.json`

Die Versionsinformationen werden in `app_version.json` im API-Root gespeichert:

```json
{
    "version": "0.5.0",
    "versionCode": 5,
    "apkFile": "sinclear-v0.5.0.apk",
    "changelog": [
        "Erste öffentliche Version"
    ]
}
```

### Datei: `changelog_history.json`

`SinclearApp/deploy.py` pflegt beim Deployment zusätzlich
`api/changelog_history.json` im API-Root (maximal die letzten 50 Releases,
absteigend nach `versionCode`, Idempotenz durch Ersetzen gleicher
`versionCode`-Einträge):

```json
{
    "entries": [
        {
            "version": "0.15.5",
            "versionCode": 100049,
            "releasedAt": "2026-12-30T22:15:00Z",
            "changelog": [
                "Changelogs nach Updates auf allen Plattformen"
            ]
        }
    ]
}
```

### Deployment-Checkliste

Für jedes Release (automatisiert über `SinclearApp/deploy.py`):

1. **`pubspec.yaml` aktualisieren:**
   ```yaml
   version: 0.6.0+6  # versionName+versionCode
   ```
2. **`deploy.py` ausführen:**
   - Web- und APK-Build erstellen und hochladen
   - `api/app_version.json` aktualisieren
   - `api/changelog_history.json` mit dem neuen Eintrag fortschreiben (sofern Changelog-Punkte eingegeben wurden)

### Datei: `downloads/` Verzeichnis

APK-Dateien werden im `downloads/`-Verzeichnis auf dem Webserver gespeichert:

```
/public_html/downloads/
  sinclear-v0.5.0.apk
  sinclear-v0.6.0.apk
```

Die `downloadUrl` in `app_version.json` zeigt auf die neueste APK.

## Sicherheit

- Die Endpoints `/app/version` und `/app/changelogs` sind **öffentlich** zugänglich (keine Authentifizierung erforderlich)
- `changelog_history.json` ist über `<FilesMatch "\.json$">` in `.htaccess` für direkte externe Zugriffe blockiert und wird ausschließlich über PHP ausgeliefert
- `app_version.json` ist in `.htaccess` explizit freigegeben
- APK-Dateien im `downloads/`-Verzeichnis sind öffentlich downloadbar

## Client-Implementierung

Die Flutter-App nutzt `APP_VERSION` / `APP_BUILD_NUMBER` (zur Build-Zeit über
`--dart-define` gesetzt) bzw. als Fallback `package_info_plus`:

```dart
final packageInfo = await PackageInfo.fromPlatform();
final currentVersionCode = int.parse(packageInfo.buildNumber);
```

- **Vor dem Update (Android):** `GET /app/version` → `UpdateDialog`
- **Nach dem Update (alle Plattformen):** Der Client speichert lokal in `SharedPreferences` die zuletzt gesehene Build-Nummer (`last_seen_version_code`). Bei einer Neuinstallation (noch kein Wert gespeichert) wird still auf die aktuelle Version initialisiert. Steigt `currentVersionCode > last_seen_version_code`, ruft der Client `GET /app/changelogs?sinceVersionCode={lastSeen}` auf und zeigt alle verpassten Releases im „Was ist neu“-Sheet.
