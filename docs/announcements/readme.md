# Ankündigungen

Ankündigungen sind kurze Meldungen der Administration an alle Nutzer. Die
Flutter-App zeigt sie als **gepinntes Widget** ganz oben im Dashboard: Es lässt
sich nicht entfernen oder verschieben, hat keine Dismiss-Funktion und ist ohne
aktuell gültige Meldungen vollständig ausgeblendet.

## Überblick

| Aspekt | Verhalten |
|--------|-----------|
| Schreiben | Nur Admins (HTML-Dashboard `/admin/announcements` oder `/admin-api/announcements` mit Step-up-Token) |
| Lesen | Alle eingeloggten Nutzer (`GET /announcements`, JWT) |
| Sichtbarkeit | `isActive = 1` **und** innerhalb von `validFrom`/`validUntil` |
| Sortierung | `critical` → `warning` → `info`, innerhalb einer Stufe neueste zuerst |
| Limit | maximal 20 Meldungen pro Antwort |
| Zeitzone | Zeitfenster werden als UTC gespeichert und als RFC 3339 mit `Z` ausgegeben |
| Benachrichtigung | Aktive Meldungen werden per Cron an alle Nutzer (inkl. Admins) als Notification zugestellt |

## Endpoint

| Methode | Pfad | Auth | Beschreibung |
|---------|------|------|--------------|
| `GET` | `/announcements` | JWT | Aktuell gültige Ankündigungen |

### Antwort

```json
{
  "data": [
    {
      "id": "0197a3c2-6f1e-7c3a-9c1e-2f4a5b6c7d8e",
      "title": "Wartung heute Abend",
      "text": "Der Server ist ab 22 Uhr für etwa 30 Minuten offline.",
      "severity": "warning",
      "linkUrl": "/forum",
      "linkLabel": "Zum Forum",
      "isActive": true,
      "validFrom": "2026-12-03T17:00:00Z",
      "validUntil": "2026-12-04T05:00:00Z",
      "state": "active",
      "createdAt": "2026-12-03T09:00:00Z",
      "updatedAt": "2026-12-03T09:00:00Z",
      "notifiedAt": "2026-12-03T09:10:00Z"
    }
  ]
}
```

`state` ist eine reine Anzeige-Hilfe für den Admin-Bereich
(`active`, `scheduled`, `expired`, `inactive`). Der Lese-Endpoint liefert nur
`active`-Meldungen.

## Felder

| Feld | Typ | Pflicht | Regel |
|------|-----|---------|-------|
| `title` | string | ja | 1–120 Zeichen |
| `text` | string | ja | 1–2000 Zeichen |
| `severity` | enum | nein | `info` (Default), `warning`, `critical` |
| `linkUrl` | string | nein | interne App-Route (`/…`, nicht `//…`) oder `https://…`, max. 500 Zeichen |
| `linkLabel` | string | nein | max. 60 Zeichen; ohne `linkUrl` wird das Label verworfen |
| `isActive` | boolean | nein | Default `true`; `false` blendet die Meldung sofort aus |
| `validFrom` | string | nein | RFC 3339 mit Offset **oder** naive Wandzeit (wird als `Europe/Berlin` interpretiert) |
| `validUntil` | string | nein | wie `validFrom`; muss nach `validFrom` liegen (exklusive Obergrenze) |
| `notifiedAt` | string | nein (nur Ausgabe) | Zeitpunkt der Notification-Zustellung (RFC 3339 UTC) oder `null`, wenn noch ausstehend bzw. dauerhaft unterdrückt |

## Admin-Verwaltung

- **HTML:** `/admin/announcements` – Liste mit Status-Badges, Formular-Modal
  für Anlegen/Bearbeiten, Löschen mit Bestätigung. Das Formular nutzt
  `datetime-local` und sendet die Werte als UTC-ISO-Strings.
- **JSON-API:** `GET/POST/PUT/DELETE /admin-api/announcements[/{id}]`
  (Lesen mit Admin-JWT, Schreiben mit Step-up-Token). Jede mutierende Aktion
  landet im `AdminAuditLog` mit `entityType = 'announcement'`.

## Benachrichtigungen

- Beim Anlegen einer **aktiven** Ankündigung erzeugt der Cron-Task
  `announcement_notifications` für **alle Nutzer inkl. Admins** eine
  Benachrichtigung vom Typ `announcement`.
- Die Zustellung erfolgt, sobald `validFrom` erreicht ist. Geplante
  Ankündigungen werden damit erst zu ihrem Gültigkeitsbeginn zugestellt.
- Inaktive Ankündigungen werden beim Anlegen direkt als zugestellt markiert
  (`notifiedAt` gesetzt). Eine spätere Aktivierung löst bewusst keine
  Notification aus.
- Wird eine noch nicht zugestellte Ankündigung deaktiviert oder gelöscht,
  entfällt die Notification.
- Die Notification ist nicht abschaltbar und erscheint daher nicht in den
  Notification-Präferenzen. Details siehe
  [Notification-Typen](../notifications/types.md).

## Fehlercodes (400)

`title_required`, `title_too_long`, `text_required`, `text_too_long`,
`invalid_severity`, `invalid_link_url`, `link_url_too_long`,
`link_label_too_long`, `invalid_is_active`, `invalid_valid_from`,
`invalid_valid_until`, `invalid_validity_window`, `no_fields_to_update`.
Unbekannte IDs liefern `404 announcement_not_found`.

## Datenmodell

Tabelle `Announcement` (Migration `20261203090000_announcement.sql`):

| Spalte | Typ | Bedeutung |
|--------|-----|-----------|
| `id` | varchar(36) | UUID v7 |
| `title` | varchar(120) | Überschrift |
| `text` | text | Meldungstext |
| `severity` | enum | `info`/`warning`/`critical` |
| `linkUrl` | varchar(500) NULL | optionales Ziel |
| `linkLabel` | varchar(60) NULL | optionale Beschriftung |
| `isActive` | tinyint(1) | Sofort-Schalter |
| `validFrom` | datetime(3) NULL | Beginn (UTC, inklusiv) |
| `validUntil` | datetime(3) NULL | Ende (UTC, exklusiv) |
| `createdBy` | varchar(36) NULL | Admin-Nutzer-ID |
| `createdAt`/`updatedAt` | datetime(3) | Zeitstempel (UTC) |
| `notifiedAt` | datetime(3) NULL | Zeitpunkt der Notification-Zustellung (UTC) |

## Client-Integration

Die Flutter-App ruft `GET /announcements` über den `AnnouncementService` auf.
Das Dashboard-Widget ist an Position 0 gepinnt, nicht konfigurierbar und wird
bei leerer Antwort ausgeblendet. Ein Tap öffnet den vollständigen Text; der
optionale Link führt zu einer internen Route oder wird extern geöffnet. Fehlt
der Endpoint (ältere API), behandelt der Client die Antwort wie „keine
Ankündigungen“.
