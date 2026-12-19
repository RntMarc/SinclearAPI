# Benutzerprofil (User)

Die User-Module-API ermöglicht den Zugriff auf Benutzerprofildaten,
aufgeschlüsselt nach Basis-Profil, Social-Media-Handles und Kontaktinformationen,
sowie die Bearbeitung des eigenen Profils und der zentralen Benutzereinstellungen.

## Authentifizierung

Alle Endpunkte erfordern einen gültigen **Access-Token (JWT)** im `Authorization`-Header:

```
Authorization: Bearer <access_token>
```

## Endpunkte – Lesen

### Alle Benutzer auflisten

| Methode | Pfad | Beschreibung |
|---------|------|-------------|
| `GET` | `/user` | Liste aller Benutzer (gefiltert nach Sichtbarkeit) |
| `GET` | `/users/activity` | Nutzer-Aktivität abfragen (Bulk: `?ids[]=...`) |

Gibt ein Array aller Benutzer zurück. Jeder Eintrag enthält die Basis-Profildaten,
gefiltert nach den Sichtbarkeitseinstellungen des jeweiligen Benutzers
(siehe [Sichtbarkeitssystem](#sichtbarkeitssystem)), sowie das Feld `isCloseFriend`
(ausgehende Richtung, siehe [Enge-Freunde-Beziehung](#enge-freunde-beziehung-closefriend)).

### Eigene Profildaten (`/me`)

| Methode | Pfad | Beschreibung |
|---------|------|-------------|
| `GET` | `/user/me` | Vollständiges Profil (Basis + Social + Kontakt) mit Sichtbarkeitseinstellungen |
| `GET` | `/user/me/base` | Nur Basis-Profil (User-Tabelle) |
| `GET` | `/user/me/social` | Nur Social-Media-Handles (SocialInfo-Tabelle) |
| `GET` | `/user/me/contact` | Nur Kontaktinformationen (ContactInfo-Tabelle) |

Diese Endpunkte geben **alle Felder** inklusive der Visibility-Werte zurück.
Der angemeldete Nutzer sieht seine eigenen Einstellungen.

### Eigene Einstellungen (`/me/preferences`)

| Methode | Pfad | Beschreibung |
|---------|------|-------------|
| `GET` | `/user/me/preferences` | Alle Benutzereinstellungen aus der `UserPreferences`-Tabelle |

### Eigene Wetter-Orte (`/me/weather-locations`)

| Methode | Pfad | Beschreibung |
|---------|------|-------------|
| `GET` | `/user/me/weather-locations` | Alle gespeicherten Wetter-Orte |
| `POST` | `/user/me/weather-locations` | Neuen Wetter-Ort hinzufügen (max. 5) |
| `PUT` | `/user/me/weather-locations` | Alle Orte ersetzen (Full Sync) |
| `PATCH` | `/user/me/weather-locations/{id}` | Einzelnen Ort aktualisieren |
| `DELETE` | `/user/me/weather-locations/{id}` | Ort entfernen |

Details siehe [Wetter-Orte](weather-locations.md).

Gibt ein flaches Objekt mit allen Preferences zurück:

```json
{
  "data": {
    "id": "…",
    "userId": "…",
    "language": "de",
    "theme": "light",
    "primaryColor": "#6366f1",
    "timezone": "Europe/Berlin",
    "emailVisibility": 1,
    "birthdayVisibility": 1,
    "syncAvatarFromDiscord": true,
    "onboardingCompleted": false,
    "minecraftChatEnabled": true,
    "discordVisibility": 1,
    "fluxerVisibility": 1,
    "matrixVisibility": 1,
    "signalVisibility": 1,
    "whatsappVisibility": 1,
    "unsplashVisibility": 1,
    "instagramVisibility": 1,
    "mastodonVisibility": 1,
    "pixelfedVisibility": 1,
    "blueskyVisibility": 1,
    "youtubeVisibility": 1,
    "twitchVisibility": 1,
    "createdAt": "2026-07-19 12:00:00",
    "updatedAt": "2026-07-19 12:00:00"
  }
}
```

### Verknüpfte Spiele-Accounts (`/me/games`)

| Methode | Pfad | Beschreibung |
|---------|------|--------------|
| `GET` | `/user/me/games` | Eigene verknüpfte Spiele-Accounts auflisten |
| `PUT` | `/user/me/games/{game}` | Account verknüpfen/ersetzen (`{ "accountId": "179673173" }`) |
| `DELETE` | `/user/me/games/{game}` | Verknüpfung lösen |
| `GET` | `/user/{userId}/games` | Verknüpfte Accounts eines anderen Nutzers (öffentlich) |

Details, Statistiken und Cache-Verhalten siehe [Spiele-Statistiken](../games/readme.md).

### Fremde Profildaten (`/{userId}`)

| Methode | Pfad | Beschreibung |
|---------|------|-------------|
| `GET` | `/user/{userId}` | Vollständiges Profil eines anderen Nutzers (gefiltert) |
| `GET` | `/user/{userId}/base` | Basis-Profil eines anderen Nutzers (gefiltert) |
| `GET` | `/user/{userId}/social` | Social-Handles eines anderen Nutzers (gefiltert) |
| `GET` | `/user/{userId}/contact` | Kontaktdaten eines anderen Nutzers (gefiltert) |

Diese Endpunkte beachten die **Sichtbarkeitseinstellungen** des angefragten Nutzers.
Nicht sichtbare Felder werden komplett weggelassen (nicht als `null` gesendet).

### Enge Freunde verwalten (`/me/close-friends`)

| Methode | Pfad | Beschreibung |
|---------|------|-------------|
| `GET` | `/user/me/close-friends` | Liste der von mir markierten Nutzer (ausgehend) |
| `PUT` | `/user/me/close-friends/{userId}` | Nutzer als engen Freund markieren (idempotent) |
| `DELETE` | `/user/me/close-friends/{userId}` | Markierung entfernen (idempotent) |

Alle drei Endpunkte arbeiten in **ausgehender** Richtung:
`PUT /user/me/close-friends/{userId}` legt `CloseFriend { userId: ich, friendId: userId }` an,
d. h. **ich** markiere den Zielnutzer. Dadurch erhält der Zielnutzer erweiterten
Zugriff auf meine Level-2-Daten (siehe [Enge-Freunde-Beziehung](#enge-freunde-beziehung-closefriend)).

**Antwortformate:**
- `GET` → `200` mit `{ "data": [ ...gefiltertes Basis-Profil..., ... ] }`, jeder Eintrag mit `isCloseFriend: true`.
- `PUT` → `200` mit `{ "data": { "userId": "…", "isCloseFriend": true } }`.
- `DELETE` → `204 No Content`.

**Fehlercodes:**

| Code | Status | Beschreibung |
|------|--------|-------------|
| `user_not_found` | 404 | Zielnutzer existiert nicht |
| `cannot_add_self` | 400 | Sich selbst als engen Freund markieren ist nicht erlaubt (nur `PUT`) |

## Endpunkte – DAV-Tokens (CalDAV/CardDAV)

Für den Zugriff auf die CalDAV-/CardDAV-Schnittstelle (`/api/dav/`) werden
App-spezifische Tokens verwendet (Basic-Auth: E-Mail + Token). Details
siehe `docs/caldav-carddav.md`.

| Methode | Pfad | Beschreibung |
|---------|------|-------------|
| `POST` | `/user/me/dav-tokens` | Neues DAV-Token erstellen (`{ "label": "…" }`); Token wird **einmalig** im Klartext zurückgegeben |
| `GET` | `/user/me/dav-tokens` | DAV-Tokens auflisten (paginiert, ohne Klartext) |
| `DELETE` | `/user/me/dav-tokens/{id}` | DAV-Token widerrufen |

**Eigenschaften:** Gültigkeit 365 Tage, maximal 5 aktive Tokens pro Nutzer.
Gespeichert wird nur der SHA-256-Hash (Tabelle `DavToken`).

## Endpunkte – Schreiben (Profil bearbeiten)

### Profil-Update (Mehrere Felder gleichzeitig)

| Methode | Pfad | Beschreibung |
|---------|------|-------------|
| `PUT` | `/user/me/profile` | Beliebig viele Profilfelder aktualisieren |

Der Request Body kann eine beliebige Kombination der folgenden Felder enthalten.
Nur die gesendeten Felder werden aktualisiert.

**User-Felder:** `displayName`, `birthday`, `image`

**ContactInfo-Felder:** `discordHandle`, `fluxerHandle`, `signalNumber`, `whatsappNumber`, `matrixUser`, `matrixHomeserver`

**SocialInfo-Felder:** `unsplashHandle`, `instagramHandle`, `blueskyHandle`, `youtubeHandle`, `twitchHandle`, `mastodonUser` + `mastodonServer`, `pixelfedUser` + `pixelfedServer`

**Validierungsregeln:**

| Feld | Regel |
|------|-------|
| `displayName` | Darf nicht leer sein |
| `birthday` | `YYYY-MM-DD` oder `null` |
| `image` | Base64-codiertes Bild, `null` zum Entfernen (siehe [Profilbild](#profilbild)) |
| `signalNumber` | Format `username.00` (Punkt + 2 Ziffern am Ende) |
| `whatsappNumber` | Beginnt mit `+`, gefolgt von Ziffern |
| `matrixUser` | Kein `@`, kein `:` |
| `matrixHomeserver` | Domain-Format (`server.de`) |
| `unsplashHandle` | Kein `@` |
| `instagramHandle` | Kein `@` |
| `mastodonUser` | Kein `@`, kein `:` |
| `mastodonServer` | Domain-Format (`server.de`) |
| `pixelfedUser` | Kein `@`, kein `:` |
| `pixelfedServer` | Domain-Format (`server.de`) |
| `blueskyHandle` | Kein `@`, Domain-Format (`domain.de`) |
| `youtubeHandle` | Kein `@` |
| `twitchHandle` | Kein `@` |

**Response:** Die vollständigen aktualisierten Profildaten (gleiches Format wie `GET /user/me`).

### Benutzereinstellungen aktualisieren

| Methode | Pfad | Beschreibung |
|---------|------|-------------|
| `PUT` | `/user/me/preferences` | Teilmenge der Preferences aktualisieren |

Der Request Body kann eine beliebige Kombination der folgenden Felder enthalten:

**UI-Preferences:** `language`, `theme`, `primaryColor`, `timezone`

**Visibility-Felder (0/1/2):** `emailVisibility`, `birthdayVisibility`, `discordVisibility`, `fluxerVisibility`, `matrixVisibility`, `signalVisibility`, `whatsappVisibility`, `unsplashVisibility`, `instagramVisibility`, `mastodonVisibility`, `pixelfedVisibility`, `blueskyVisibility`, `youtubeVisibility`, `twitchVisibility`

**Toggle-Felder:** `syncAvatarFromDiscord` (bool), `onboardingCompleted` (bool), `minecraftChatEnabled` (bool, Default `true`; Opt-out für DMs aus dem Minecraft-Server-Plugin im Spiel, wirksam nur mit verknüpftem Minecraft-Account)

**Beispiel:**
```json
{
  "emailVisibility": 2,
  "syncAvatarFromDiscord": false
}
```

**Response:** Das vollständige aktualisierte Preferences-Objekt (gleiches Format wie `GET /user/me/preferences`).

**Validierungsregeln:**

| Feld | Erlaubte Werte |
|------|---------------|
| `*Visibility` | `0` (nur ich), `1` (alle, Standard), `2` (nur enge Freunde) |
| `syncAvatarFromDiscord` | `true` / `false` |
| `onboardingCompleted` | `true` / `false` |
| `minecraftChatEnabled` | `true` / `false` (Default `true`; deaktiviert die Minecraft-DM-Bridge für den Nutzer) |
| `language` | String (z.B. `"de"`, `"en"`) |
| `theme` | String (z.B. `"light"`, `"dark"`) |
| `primaryColor` | Hex-String (z.B. `"#6366f1"`) |
| `timezone` | IANA-Timezone (z.B. `"Europe/Berlin"`). Bestimmt die Standard-Zeitzone für neue Kalender-/Reise-Einträge und die Tagesgrenzen von Zeitraum-Abfragen. `null` bedeutet Gerätezeitzone. |

### E-Mail-Änderung (mit OTP-Bestätigung)

| Methode | Pfad | Beschreibung |
|---------|------|-------------|
| `POST` | `/user/me/email/request` | OTP an neue Adresse senden |
| `POST` | `/user/me/email/verify` | OTP bestätigen & E-Mail-Update ausführen |

**Ablauf:**
1. `POST /user/me/email/request` mit `{ "newEmail": "neu@example.com" }`
   - Prüfung: Format, bereits vergeben, Rate-Limit
   - 6-stelliger Code wird an die **neue** Adresse gesendet
2. `POST /user/me/email/verify` mit `{ "code": "123456", "newEmail": "neu@example.com" }`
   - Code verifizieren
   - E-Mail in DB aktualisieren
   - **Alle Refresh-Tokens werden gelöscht** (Neu-Login erforderlich)
   - Benachrichtigung an alte E-Mail-Adresse
   - Admin-Benachrichtigung

### Discord-Verknüpfung ändern (mit OAuth2)

| Methode | Pfad | Beschreibung |
|---------|------|-------------|
| `POST` | `/user/me/discord/start` | Discord-OAuth-URL anfordern |
| `GET` | `/user/me/discord/callback` | Discord-Redirect (Browser) – zeigt Pairing-Code |
| `POST` | `/user/me/discord/verify` | Pairing-Code bestätigen & Discord-ID aktualisieren |

**Ablauf:**
1. `POST /user/me/discord/start` → erhält Discord-OAuth-URL
2. Nutzer im Browser zu Discord weiterleiten, autorisieren
3. Discord redirectet zu `/user/me/discord/callback` → 6-stelligen Code merken
4. `POST /user/me/discord/verify` mit `{ "code": "123456" }` → Discord-ID wird in DB aktualisiert
5. Benachrichtigung an hinterlegte E-Mail + Admin-Benachrichtigung

**Hinweis:** Die Redirect-URI `/api/v2/user/me/discord/callback` muss im Discord Developer Portal
als zusätzliche Redirect-URI eingetragen werden (neben der Login-URI).

### Deprecated Endpunkte

> **Deprecated since 2026-07-19. Entfernen bis 2026-09-19.**

Die folgenden Endpunkte werden durch `PUT /user/me/preferences` ersetzt und entfernt:

| Methode | Pfad | Ersetzt durch |
|---------|------|---------------|
| `PUT` | `/user/me/discord/sync-avatar` | `PUT /user/me/preferences` mit `{ "syncAvatarFromDiscord": … }` |
| `PUT` | `/user/me/visibility` | `PUT /user/me/preferences` mit beliebigen `*Visibility`-Keys |
| `PUT` | `/user/me/onboarding/complete` | `PUT /user/me/preferences` mit `{ "onboardingCompleted": true }` |

### Profilbild

Das Profilbild wird als Base64-codierter String über das `image` Feld im `PUT /user/me/profile` übermittelt.

**Anforderungen:**

| Eigenschaft | Limit |
|-------------|-------|
| Dateigröße (Base64-decodiert) | Max. 200 KB |
| Erlaubte Formate | JPEG, PNG, WebP |
| Max. Breite | 1000 Pixel |
| Max. Höhe | 1000 Pixel |

**Beispiel-Request:**
```json
{
  "image": "/9j/4AAQSkZJRgABAQEASABIAAD..."
}
```

**Profilbild entfernen:**
```json
{
  "image": null
}
```

**Fehlercodes:**

| Code | Beschreibung |
|------|-------------|
| `invalid_image` | Ungültiges Bild oder leerer String |
| `invalid_image_encoding` | Base64-Dekodierung fehlgeschlagen |
| `image_too_large` | Dateigröße überschreitet 200 KB |
| `invalid_image_format` | Datei ist kein gültiges Bild |
| `unsupported_image_format` | Format nicht erlaubt (nur JPEG, PNG, WebP) |
| `image_dimensions_too_large` | Abmessungen überschreiten 1000x1000 Pixel |

## Sichtbarkeitssystem

Jedes Informationselement hat einen Sichtbarkeitswert (`Visibility`).
Alle Visibility-Werte werden zentral in der `UserPreferences`-Tabelle gespeichert.

| Wert | Bedeutung |
|------|-----------|
| `0` | Niemand außer dem Eigentümer selbst darf diese Information sehen |
| `1` | Jeder eingeloggte Nutzer darf diese Information sehen (Standard) |
| `2` | Nur enge Freunde des Eigentümers dürfen diese Information sehen |

### Felder mit Sichtbarkeitssteuerung

**User-Profil:**
- `email` – gesteuert durch `emailVisibility`
- `birthday` – gesteuert durch `birthdayVisibility`

**SocialInfo:** Jeder Handle hat eine eigene `*Visibility`-Einstellung in `UserPreferences`.

**ContactInfo:** Jeder Kontaktwert hat eine eigene `*Visibility`-Einstellung in `UserPreferences`.
Die Matrix-Felder (`matrixUser`, `matrixHomeserver`) werden gemeinsam durch `matrixVisibility` gesteuert.

**Hinweis:** Bei Mastodon und Pixelfed wird der Handle im Format `user@server.de` in der Datenbank
gespeichert, aber in der API als zwei separate Felder (`mastodonUser` + `mastodonServer`,
`pixelfedUser` + `pixelfedServer`) ausgeliefert und entgegengenommen.

## Enge-Freunde-Beziehung (CloseFriend)

Die Tabelle `CloseFriend` speichert einseitige Beziehungen:
`CloseFriend { userId: A, friendId: B }` bedeutet, dass **A den B als engen Freund hinzugefügt hat**.
Dadurch darf **B** die auf Sichtbarkeit `2` gestellten Informationen von **A** sehen.

Die Beziehung ist **nicht gegenseitig**: Nur weil A den B hinzugefügt hat, hat A keine
erweiterten Rechte an Bs Informationen. B muss A ebenfalls hinzufügen, damit A Bs
level-2-Daten sehen kann.

### Feld `isCloseFriend` (ausgehende Richtung)

`GET /user` und `GET /user/{userId}` (bzw. `/user/{userId}/base`) liefern pro Eintrag das
Feld `isCloseFriend` (bool). Es beschreibt die **ausgehende** Richtung:

> `isCloseFriend: true` ⇔ der **anfragende Nutzer** hat den Zielnutzer markiert
> (`CloseFriend { userId: Anfragender, friendId: Zielnutzer }`).

Das Feld sagt also: „habe **ich** diesen Nutzer als engen Freund markiert?".

**Nicht verwechseln:** Die Sichtbarkeitsprüfung (Level 2) und die interne
Geburtstagslogik (`UserRepository::findBirthdayCandidates()`) nutzen die
**eingehende** Richtung (`CloseFriend { userId: Zielnutzer, friendId: Anfragender }`,
d. h. „hat der Zielnutzer mich markiert?"). Das öffentliche `isCloseFriend`-Feld
ist bewusst die Gegenrichtung und bleibt von dieser internen Logik unabhängig.

## Admin-Nutzerdetails (nur lesen)

Administratoren können über die Admin-JSON-API alle Nutzer und ihre
gespeicherten Details abrufen. Anders als bei den öffentlichen
Nutzer-Endpunkten werden **keine Sichtbarkeitsfilter** angewendet.

| Methode | Pfad | Beschreibung |
|---------|------|-------------|
| `GET` | `/admin-api/users?page=&limit=&q=&isAdmin=` | Paginierte Summary-Liste |
| `GET` | `/admin-api/users/{id}` | Vollständige Details eines Nutzers |

Das Detail enthält Stammdaten, alle `UserPreferences` inklusive aller
`*Visibility`-Werte, `SocialInfo`, `ContactInfo`, `UserActivity`,
`GameAccount`-Einträge sowie Metadaten zu Refresh-, DAV-, LaMetric- und
MCP-Tokens und Push-Subscriptions (max. 50 pro Typ plus Gesamtzahl).

**Nie ausgeliefert:** `passwordHash`, Token-Hashes/-Werte, Push-Endpunkte und
Push-Schlüssel. Bearbeitung, Sperren oder Löschen von Konten ist über diese
Endpunkte nicht vorgesehen.

Details siehe [Admin-JSON-API](../admin/api.md).

## Datenbanktabellen

- **`User`** – Basis-Profil (E-Mail, Anzeigename, Geburtstag, Bild, Discord-ID, Discord-Avatar-Hash, …)
- **`UserPreferences`** – Zentrale Benutzereinstellungen: Sichtbarkeit (14 Felder), Sprache, Theme, Akzentfarbe, Zeitzone, Discord-Sync, Onboarding-Status, Minecraft-Chat-Opt-out (`minecraftChatEnabled`, Default aktiv)
- **`UserWeatherLocation`** – Gespeicherte Wetter-Orte pro Benutzer (max. 5, synchronisiert zwischen Geräten)
- **`SocialInfo`** – Social-Media-Handles (7 Plattformen)
- **`ContactInfo`** – Kontaktmöglichkeiten (Discord, Fluxer, Signal, WhatsApp, Matrix)
- **`CloseFriend`** – Enge-Freunde-Beziehungen für Sichtbarkeit Level 2
- **`OtpToken`** – 6-stellige Codes für Login und E-Mail-Änderung
- **`WebauthnChallenge`** – OAuth2-State-Speicher für Discord-Login und Discord-Relink
- **`RefreshToken` / `RefreshTokenFamily`** – Sitzungsverwaltung (werden bei E-Mail-Änderung gelöscht)

## Moderation

Nutzerprofile können über das Melde- und Anfragensystem gemeldet werden.
Der Eigentümer ist der referenzierte Nutzer selbst.

| objectType | Beschreibung | Eigentümer |
|------------|-------------|------------|
| `user` | Nutzerprofil | Referenz-User selbst |

Details siehe `docs/moderation-requests/readme.md`.
