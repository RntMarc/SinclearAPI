# Notification-Typen – Übersicht

Diese Datei listet ausschließlich die existierenden Benachrichtigungstypen, ihre Trigger und die übermittelten Eigenschaften. Technische Details zur API stehen in [readme.md](./readme.md). Sie muss bei jeder Änderung an Notification-Typen aktualisiert werden.

> **Präferenzen:** Die vom Preferences-Endpoint angebotenen Typen können vom Nutzer über `PUT /notifications/preferences` aktiviert (`enabled`) oder deaktiviert (`disabled`) werden (Standard: `enabled`). Interne Event-Typen werden dabei zu gemeinsamen Preference-Schlüsseln zusammengefasst. Folgende Typen unterstützen zusätzlich `custom` (Denylist: IDs im `customData` werden vom Versand ausgeschlossen): `forum_comment`, `forum_reply`, `forum_post` (Denylist `forumIds`), `story_post`, `story_mention` (Denylist `userIds`), `direct_message` (Denylist `userIds`) sowie `poll_invite`, `poll_counter_proposal`, `poll_finalized` und `poll_deadline_reminder` (Denylist `pollIds`). Details und Format-Regeln siehe [readme.md](./readme.md).
>
> **Vereinheitlichte Event-Typen:** Interne Notification-Typen (z.B. `standalone_event_user_added`, `trip_event_user_added`) werden bei den Präferenzen auf vereinheitlichte Typen gemappt. Der Nutzer sieht nur: `event_user_added` / `event_user_added_others`, `event_ticket_added` und `event_info_changed`. Diese gelten sowohl für Reise-Events als auch für eigenständige Events.

## Administration

| Type | Trigger | Empfänger | Relations (`data`) | Titel (API-generiert) | Text (API-generiert) |
|------|---------|-----------|--------------------|-----------------------|----------------------|
| `announcement` | Eine aktive Ankündigung wird fällig (Cron `announcement_notifications`, sofort bzw. bei `validFrom`) | Alle Nutzer inkl. Admins | `announcement` (Announcement), `created_by` (User, optional) | Titel der Ankündigung | Text der Ankündigung |

**Hinweis:** `announcement` ist bewusst **nicht** in `NotificationPreferenceService::KNOWN_TYPES` enthalten. Die Benachrichtigung wird immer zugestellt (`respectPreferences = false`) und kann nicht deaktiviert werden. Inaktive Ankündigungen werden beim Anlegen als zugestellt markiert und lösen keine Notification aus.

## Kennzeichensammler (Arcade)

| Type | Trigger | Empfänger | Relations (`data`) | Titel (API-generiert) | Text (API-generiert) |
|------|---------|-----------|--------------------|-----------------------|----------------------|
| `license_plate_found` | Ein Nutzer erfasst ein neues Kennzeichen (`POST /arcade/license-plates/catches`) | Alle anderen Nutzer mit `LicensePlateUserSetting.notificationMode = 'instant'` (kein Self-Trigger) | `plate` (LicensePlate), `finder` (User), `catch` (LicensePlateCatch) | Dynamisch: `{finder.displayName} hat {code} gesichtet` | Dynamisch: `{code} – {originName (regionName)}` bzw. `{code} – {regionName}` |
| `license_plate_daily_digest` | Cron `license_plate_daily_digest` ab 21:00 `Europe/Berlin`, sofern am selben Tag Funde anderer Spieler vorliegen | Alle Nutzer mit `LicensePlateUserSetting.notificationMode = 'daily_digest'` (max. 1x pro Tag via `dedupeKey = license_plate_digest:YYYY-MM-DD`) | `digest_date` (LicensePlateDigest, `YYYY-MM-DD`) | Dynamisch: `Heute 1 neues Kennzeichen gesichtet` bzw. `Heute {n} neue Kennzeichen gesichtet` | Dynamisch: `{m} Spieler: {code1, code2, ...}` (max. 8 Codes + `und {k} weitere`) |

**Hinweis:** Beide Typen sind bewusst **nicht** in `NotificationPreferenceService::KNOWN_TYPES` enthalten, da sie über eine eigene 3-Zustands-Präferenz in `LicensePlateUserSetting.notificationMode` gesteuert werden (`disabled` als Standard, `instant`, `daily_digest`). Der reguläre `NotificationPreference`-Default `enabled` würde hier nicht passen.

## Karriere: Bowling

| Type | Trigger | Empfänger | Relations (`data`) | Titel (API-generiert) | Text (API-generiert) |
|------|---------|-----------|--------------------|-----------------------|----------------------|
| `bowling_match_added` | Nutzer wird in einem Bowling-Match eingetragen (`POST /games/bowling/matches` oder neu bei `PUT /games/bowling/matches/{matchId}`) | Alle eingetragenen bzw. neu hinzugefügten Beyond-Nutzer außer dem Akteur (kein Self-Trigger; dedupliziert via `dedupeKey = "bowling_match:<matchId>:user:<userId>"`) | `match` (BowlingMatch), `added_by` (User), `added_user` (User) | `Neues Bowling-Match` | Dynamisch: `{added_by.displayName} hat dich in einem Bowling-Match vom {dd.mm.YYYY} eingetragen.` Fallback: `Du wurdest in einem Bowling-Match eingetragen.` |

**Hinweis:** `bowling_match_added` ist in `NotificationPreferenceService::KNOWN_TYPES` enthalten (Standard `enabled`, kein `custom`-Filter).

## Forum & Stories

| Type | Trigger | Empfänger | Relations (`data`) | Titel (API-generiert) | Text (API-generiert) |
|------|---------|-----------|--------------------|-----------------------|----------------------|
| `forum_comment` | Neuer Top-Level-Kommentar (ohne `parentId`) auf einen Forum-Post | Autor des Posts, außer bei eigenem Kommentar (kein Self-Trigger) | `comment_author` (User, Autor des Kommentars), `post_author` (User), `parent_post` (ForumPost), `parent_forum` (Forum) | `Neuer Kommentar zu deinem Beitrag` | Dynamisch: `{comment_author.displayName} hat deinen Beitrag kommentiert.` Fallback: `Jemand hat deinen Beitrag kommentiert.` |
| `forum_reply` | Neue Antwort (mit `parentId`) auf einen bestehenden Forum-Kommentar | Autor des beantworteten Kommentars, außer bei eigener Antwort (kein Self-Trigger) | `reply_author` (User, Autor der Antwort), `comment_author` (User, Autor des beantworteten Kommentars), `post_author` (User), `parent_comment` (ForumPostComment), `parent_post` (ForumPost), `parent_forum` (Forum) | `Neue Antwort auf deinen Kommentar` | Dynamisch: `{reply_author.displayName} hat auf deinen Kommentar unter dem Post „{Vorschau}“ geantwortet.` Fallback: `Jemand hat auf deinen Kommentar geantwortet.` |
| `forum_post` | Neuer Post in einem Forum | Alle anderen Mitglieder desselben Forums (kein Self-Trigger). Dedupliziert pro Post und Empfänger (`dedupeKey = "post:<postId>:user:<userId>"`). | `post_author` (User, Autor des Posts), `parent_post` (ForumPost), `parent_forum` (Forum) | `Neuer Beitrag im Forum` | Dynamisch: `{post_author.displayName} hat einen neuen Beitrag im Forum veröffentlicht.` Fallback: `Jemand hat einen neuen Beitrag im Forum veröffentlicht.` |
| `forum_upvote` | Jemand gibt ein Upvote auf einen Forum-Post | Ersteller des Posts, außer bei eigenem Upvote (kein Self-Trigger) | `voter` (User, hat gevoted), `post_author` (User, Ersteller des Posts), `parent_post` (ForumPost), `parent_forum` (Forum) | `Neue Bewertung` | Dynamisch: `{voter.displayName} hat deinen Beitrag „{Vorschau}“ positiv bewertet.`. Fallback: `Jemand hat deinen Beitrag positiv bewertet.` |
| `story_post` | Neue Story wird veröffentlicht | Alle Nutzer außer dem Autor und den in derselben Story per `@Mention` erwähnten Nutzern (kein Self-Trigger, kein Doppel-Push) | `story_author` (User, Autor der Story), `story` (Story) | `Neue Story` | Dynamisch: `{story_author.displayName} hat eine neue Story veröffentlicht.` Fallback: `Jemand hat eine neue Story veröffentlicht.` |
| `story_mention` | Nutzer wird in einer neuen Story per `@Mention`-Overlay erwähnt | Jeder eindeutig erwähnte Nutzer außer dem Autor selbst (kein Self-Trigger, max. 1 pro Nutzer und Story) | `story_author` (User, Autor der Story), `story` (Story), `mentioned_user` (User, erwähnter Nutzer) | `Du wurdest in einer Story erwähnt` | Dynamisch: `{story_author.displayName} hat dich in einer Story erwähnt.` Fallback: `Jemand hat dich in einer Story erwähnt.` |

## Direktnachrichten

| Type | Trigger | Empfänger | Relations (`data`) | Titel (API-generiert) | Text (API-generiert) |
|------|---------|-----------|--------------------|-----------------------|----------------------|
| `direct_message` | Neue Nachricht in einer Konversation (1:1 oder Gruppe) | Alle anderen Teilnehmer (nicht der Sender). Der In-App-Listeneintrag wird immer erstellt; der **Push** wird nur gesendet, wenn der Empfänger den Chat **nicht geöffnet** hat (Centrifugo Presence: `presence(chat:<convId>)`). Bündelung: Eine Notification pro Konversation (`dedupeKey = "chat:<conversationId>"`), nicht pro Nachricht. | `sender` (User, Absender), `conversation` (ChatConversation), `message` (DirectMessage) | `Neue Nachricht` | Dynamisch: `{Absender}: {Vorschau der Nachricht}` (Vorschau auf 160 Zeichen gekürzt). Bei Story-Antworten: `{Absender} hat auf deine Story geantwortet: {Vorschau}` (bzw. ohne Text `{Absender} hat auf deine Story geantwortet.`). Ohne Text mit Anhängen: `{Absender} hat dir ein Bild geschickt.` bzw. `{Absender} hat dir {n} Bilder geschickt.` |

## Reise: Nutzer hinzugefügt

| Type | Trigger | Empfänger | Relations (`data`) | Titel (API-generiert) | Text (API-generiert) |
|------|---------|-----------|--------------------|-----------------------|----------------------|
| `trip_user_added` | Nutzer wird zu einer Reise hinzugefügt | Der hinzugefügte Nutzer | `added_user` (User), `trip` (Trip), `added_by` (User, optional – wer hat hinzugefügt) | `Du wurdest zu einer Reise hinzugefügt` | Dynamisch: `Du wurdest zu der Reise "{trip.name}" hinzugefügt.` |
| `trip_user_added_others` | Nutzer wird zu einer Reise hinzugefügt | Alle anderen Reise-Teilnehmer | `added_user` (User), `trip` (Trip), `added_by` (User, optional) | `Neuer Teilnehmer auf der Reise` | Dynamisch: `{user.displayName} wurde zu eurer Reise "{trip.name}" hinzugefügt.` |

## Event: Nutzer hinzugefügt

| Type | Trigger | Empfänger | Relations (`data`) | Titel (API-generiert) | Text (API-generiert) |
|------|---------|-----------|--------------------|-----------------------|----------------------|
| `standalone_event_user_added` | Nutzer wird zu einem Standalone-Event hinzugefügt | Der hinzugefügte Nutzer | `added_user` (User), `event` (Event), `added_by` (User, optional) | `Du wurdest zu einem Event hinzugefügt` | Dynamisch: `Du wurdest zu dem Event "{event.name}" hinzugefügt.` |
| `standalone_event_user_added_others` | Nutzer wird zu einem Standalone-Event hinzugefügt | Alle anderen Event-Teilnehmer | `added_user` (User), `event` (Event), `added_by` (User, optional) | `Neuer Teilnehmer beim Event` | Dynamisch: `{user.displayName} wurde zu eurem Event "{event.name}" hinzugefügt.` |
| `trip_event_user_added` | Nutzer wird zu einem Event in einer Reise hinzugefügt | Der hinzugefügte Nutzer | `added_user` (User), `event` (Event), `trip` (Trip), `added_by` (User, optional) | `Du wurdest zu einem Event hinzugefügt` | Dynamisch: `Du wurdest zu dem Event "{event.name}" in der Reise "{trip.name}" hinzugefügt.` |
| `trip_event_user_added_others` | Nutzer wird zu einem Event in einer Reise hinzugefügt | Alle anderen Event-Teilnehmer | `added_user` (User), `event` (Event), `trip` (Trip), `added_by` (User, optional) | `Neuer Teilnehmer beim Event` | Dynamisch: `{user.displayName} wurde zu dem Event "{event.name}" hinzugefügt.` |

## Reise: Event hinzugefügt

| Type | Trigger | Empfänger | Relations (`data`) | Titel (API-generiert) | Text (API-generiert) |
|------|---------|-----------|--------------------|-----------------------|----------------------|
| `trip_event_added` | Neues Event wird zu einer Reise hinzugefügt | Alle Reise-Teilnehmer | `event` (Event), `trip` (Trip) | `Neues Event auf der Reise` | Dynamisch: `Ein neues Event "{event.name}" wurde zur Reise "{trip.name}" hinzugefügt.` |

## Tickets

| Type | Trigger | Empfänger | Relations (`data`) | Titel (API-generiert) | Text (API-generiert) |
|------|---------|-----------|--------------------|-----------------------|----------------------|
| `trip_ticket_added` | Neues Ticket (type=trip) wird zu einer Reise hinzugefügt | Alle Reise-Teilnehmer (außer Hochlader) | `ticket` (Ticket), `trip` (Trip), `uploaded_by` (User) | `Neues Ticket für die Reise` | Dynamisch: `Ein Ticket "{ticket.title}" wurde für die Reise "{trip.name}" hinzugefügt.` |
| `standalone_event_ticket_added` | Neues Ticket (type=event) wird zu einem Standalone-Event hinzugefügt | Alle Event-Teilnehmer (außer Hochlader) | `ticket` (Ticket), `event` (Event), `uploaded_by` (User) | `Neues Ticket für das Event` | Dynamisch: `Ein Ticket "{ticket.title}" wurde für das Event "{event.name}" hinzugefügt.` |
| `trip_event_ticket_added` | Neues Ticket (type=event) wird zu einem Event in einer Reise hinzugefügt | Alle Event-Teilnehmer (außer Hochlader) | `ticket` (Ticket), `event` (Event), `uploaded_by` (User) | `Neues Ticket für das Event` | Dynamisch: `Ein Ticket "{ticket.title}" wurde für das Event "{event.name}" hinzugefügt.` |

**Hinweis:** Tickets mit `type=user` (persönliche Tickets) lösen keine Benachrichtigung aus.

## Hotel / Unterkunft

| Type | Trigger | Empfänger | Relations (`data`) | Titel (API-generiert) | Text (API-generiert) |
|------|---------|-----------|--------------------|-----------------------|----------------------|
| `trip_accommodation_added` | Hotel-Informationen werden für einen Nutzer zugewiesen | Nur der betreffende Nutzer | `accommodation` (Accommodation), `trip` (Trip), `user` (User) | `Hotel-Zuweisung` | Dynamisch: `Dir wurde das Hotel "{accommodation.name}" für die Reise "{trip.name}" zugewiesen.` |

## Informationen geändert

| Type | Trigger | Empfänger | Relations (`data`) | Titel (API-generiert) | Text (API-generiert) |
|------|---------|-----------|--------------------|-----------------------|----------------------|
| `trip_info_changed` | Informationen einer Reise werden geändert | Alle Reise-Teilnehmer | `trip` (Trip), `changed_by` (User), `changed_fields` (FieldList, kommagetrennte Feldnamen) | `Reise-Informationen geändert` | Dynamisch basierend auf geänderten Feldern (siehe unten) |
| `standalone_event_info_changed` | Informationen eines Standalone-Events werden geändert | Alle Event-Teilnehmer | `event` (Event), `changed_by` (User), `changed_fields` (FieldList) | `Event-Informationen geändert` | Dynamisch basierend auf geänderten Feldern |
| `trip_event_info_changed` | Informationen eines Events in einer Reise werden geändert | Alle Event-Teilnehmer | `event` (Event), `trip` (Trip), `changed_by` (User), `changed_fields` (FieldList) | `Event-Informationen geändert` | Dynamisch basierend auf geänderten Feldern |

### Text-Logik für Änderungs-Benachrichtigungen

| Geändertes Feld | Text |
|-----------------|------|
| `Name` | "Der Name wurde geändert." |
| `Beschreibung` | "Die Beschreibung wurde geändert." |
| `Startdatum`, `Enddatum` | "Der Zeitraum wurde geändert." |
| `Ticket-Informationen`, `Ticket-URL` | "Die Ticket-Informationen wurden geändert." |
| Kombination | "Die Felder {fields} wurden geändert." |

## Abonnements / Zahlungen

| Type | Trigger | Empfänger | Relations (`data`) | Titel (API-generiert) | Text (API-generiert) |
|------|---------|-----------|--------------------|-----------------------|----------------------|
| `trip_subscription_added` | Abo wird mit einer Reise verknüpft | Alle Reise-Teilnehmer | `subscription` (Subscription), `trip` (Trip) | `Neues Abo verknüpft` | Dynamisch: `Das Abo "{subscription.name}" wurde mit der Reise "{trip.name}" verknüpft.` |

## Reise-Rollen (Reiseleiter)

| Type | Trigger | Empfänger | Relations (`data`) | Titel (API-generiert) | Text (API-generiert) |
|------|---------|-----------|--------------------|-----------------------|----------------------|
| `trip_leader_appointed` | Ein Reise-Teilnehmer wird zum Reiseleiter ernannt | Der ernannte Nutzer | `trip` (Trip), `changed_user` (User), `changed_by` (User) | `Du bist jetzt Reiseleiter` | `Du bist jetzt Reiseleiter der Reise.` |
| `trip_leader_appointed_others` | Ein Reise-Teilnehmer wird zum Reiseleiter ernannt | Alle anderen Reise-Teilnehmer | `trip` (Trip), `changed_user` (User), `changed_by` (User) | `Neuer Reiseleiter auf der Reise` | Dynamisch: `{changed_user.displayName} wurde zum Reiseleiter ernannt.` |
| `trip_leader_removed` | Die Reiseleiter-Rolle eines Teilnehmers wird entzogen | Der betroffene Nutzer | `trip` (Trip), `changed_user` (User), `changed_by` (User) | `Du bist nicht mehr Reiseleiter` | `Du bist nicht mehr Reiseleiter der Reise.` |
| `trip_leader_removed_others` | Die Reiseleiter-Rolle eines Teilnehmers wird entzogen | Alle anderen Reise-Teilnehmer | `trip` (Trip), `changed_user` (User), `changed_by` (User) | `Reiseleiter geändert` | Dynamisch: `{changed_user.displayName} ist nicht mehr Reiseleiter.` |

## Event-Rollen (Veranstalter, nur Standalone-Events)

| Type | Trigger | Empfänger | Relations (`data`) | Titel (API-generiert) | Text (API-generiert) |
|------|---------|-----------|--------------------|-----------------------|----------------------|
| `standalone_event_leader_appointed` | Ein Event-Teilnehmer wird zum Veranstalter ernannt | Der ernannte Nutzer | `event` (Event), `changed_user` (User), `changed_by` (User) | `Du bist jetzt Veranstalter` | `Du bist jetzt Veranstalter des Events.` |
| `standalone_event_leader_appointed_others` | Ein Event-Teilnehmer wird zum Veranstalter ernannt | Alle anderen Event-Teilnehmer | `event` (Event), `changed_user` (User), `changed_by` (User) | `Neuer Veranstalter beim Event` | Dynamisch: `{changed_user.displayName} wurde zum Veranstalter ernannt.` |
| `standalone_event_leader_removed` | Die Veranstalter-Rolle eines Teilnehmers wird entzogen | Der betroffene Nutzer | `event` (Event), `changed_user` (User), `changed_by` (User) | `Du bist nicht mehr Veranstalter` | `Du bist nicht mehr Veranstalter des Events.` |
| `standalone_event_leader_removed_others` | Die Veranstalter-Rolle eines Teilnehmers wird entzogen | Alle anderen Event-Teilnehmer | `event` (Event), `changed_user` (User), `changed_by` (User) | `Veranstalter geändert` | Dynamisch: `{changed_user.displayName} ist nicht mehr Veranstalter.` |

## Event-Konversion (Reise ⇄ Standalone)

| Type | Trigger | Empfänger | Relations (`data`) | Titel (API-generiert) | Text (API-generiert) |
|------|---------|-----------|--------------------|-----------------------|----------------------|
| `standalone_event_converted_to_trip` | Ein Standalone-Event wird an eine Reise angehängt | Event-Teilnehmer und Teilnehmer der Ziel-Reise (außer Auslöser) | `event` (Event), `trip` (Trip), `converted_by` (User) | `Event wurde zu einer Reise hinzugefügt` | Dynamisch: `{converted_by.displayName} hat ein Event zu einer Reise hinzugefügt.` |
| `trip_event_converted_to_standalone` | Ein Reise-Event wird zu einem Standalone-Event gelöst | Event-Teilnehmer und Teilnehmer der bisherigen Reise (außer Auslöser) | `event` (Event), `converted_by` (User) | `Event wurde von der Reise gelöst` | Dynamisch: `{converted_by.displayName} hat ein Event von der Reise gelöst.` |

**Präferenzen:** Diese Typen werden auf die vereinheitlichten Schlüssel
`trip_leader_changed`, `trip_leader_changed_others`, `event_leader_changed`,
`event_leader_changed_others` und `event_converted` gemappt. Sie unterstützen
kein `custom` (keine Denylist).

## Umfragen (Polls)

Ausgelöst vom `PollService` bzw. `PollNotificationService`. Der Aufbau der
Umfrage (Formular, Terminfindung, Abstimmung) ergibt sich aus `poll.type`;
der nächstgelegene Client-Deeplink lässt sich lokal aus der `poll`-Relation
ableiten. Die Empfängerlogik liegt zentral in `PollNotificationService`.

| Type | Trigger | Empfänger | Relations (`data`) | Titel (API-generiert) | Text (API-generiert) |
|------|---------|-----------|--------------------|-----------------------|----------------------|
| `poll_invite` | Nutzer wird zu einer Umfrage eingeladen | Der eingeladene Nutzer (kein Self-Trigger) | `poll` (Poll), `inviter` (User) | `Neue Umfrage-Einladung` | Dynamisch: `{inviter.displayName} hat dich zur Umfrage „{poll.title}“ eingeladen.` |
| `poll_counter_proposal` | Bei einer Terminfindung wird ein Gegenvorschlag angelegt | Ersteller plus übrige Teilnehmer (außer dem Vorschlagenden) | `poll` (Poll), `proposer` (User), `option` (PollOption) | `Neuer Gegenvorschlag` | Dynamisch: `{proposer.displayName} hat einen Gegenvorschlag zur Umfrage „{poll.title}“ gemacht.` |
| `poll_finalized` | Termin wird festgelegt **oder** Umfrage manuell/automatisch geschlossen | Alle Teilnehmer (Einladungen, Formular-Antworten, Verfügbarkeitsstimmen; außer dem Auslöser) | `poll` (Poll), `finalized_option` (PollOption, optional) | `Umfrage aktualisiert` | Dynamisch: `Der Termin für „{poll.title}“ steht fest: {option.label}` bzw. `Die Umfrage „{poll.title}“ wurde abgeschlossen.` |
| `poll_deadline_reminder` | Cron `polls_deadline`: offene Umfrage kurz vor `closesAt` | Teilnehmer ohne Antwort/Verfügbarkeit/Stimme (`vote` via HMAC-Hash) | `poll` (Poll) | `Erinnerung: Umfrage endet bald` | Dynamisch: `Die Umfrage „{poll.title}“ endet bald.` |

**Hinweis:** `poll_deadline_reminder` wird pro Umfrage und Empfänger
dedupliziert (`dedupeKey = "poll:<pollId>:deadline"`). Bei anonymen
Abstimmungen bleibt die Anonymität gewahrt: Die bereits erfolgte Teilnahme
wird serverseitig über den HMAC-Hash `participantHash` geprüft, ohne
`userId` in der Stimmtabelle zu speichern.

## Reiseplanung (Trip Planning)

Ausgelöst vom `TravelPlanningNotificationService`. Betrifft Planungsreisen
(`TravelTrip.state = 'planning'`, siehe [../travel/readme.md](../travel/readme.md)).
Die Empfängerlogik liegt zentral in `TravelPlanningNotificationService`.
Die Typen werden für die Präferenzen 1:1 angeboten (kein Type-Mapping) und
unterstützen kein `custom` (keine Denylist).

| Type | Trigger | Empfänger | Relations (`data`) | Titel (API-generiert) | Text (API-generiert) |
|------|---------|-----------|--------------------|-----------------------|----------------------|
| `trip_planning_invite` | Ein Nutzer wird zu einer Planungsreise eingeladen | Der eingeladene Nutzer | `trip` (Trip), `inviter` (User) | `Einladung zur Reiseplanung` | Dynamisch: `{inviter.displayName} hat dich zur Reiseplanung „{trip.name}“ eingeladen.` |
| `trip_planning_response` | Ein Planungsmitglied meldet sich zurück (`accepted`/`declined`) | Die Leitung der Planung (außer der antwortenden Person) | `trip` (Trip), `responder` (User) | `Rückmeldung zur Reiseplanung` | Dynamisch: `{responder.displayName} hat sich zur Reiseplanung „{trip.name}“ zurückgemeldet.` |
| `trip_planning_finalized` | Die Leitung legt einen Termin, eine Unterkunft oder ein Event verbindlich fest | Alle aktiven Planungsmitglieder (außer Auslöser) | `trip` (Trip), optional `date_option` (TravelPlanDateOption) **oder** `accommodation_option` (TravelPlanAccommodationOption) **oder** `event` (TravelPlanEvent) | `Festlegung in der Reiseplanung` | Dynamisch: `Der Zeitraum / Die Unterkunft / Ein Programmpunkt für die Reiseplanung „{trip.name}“ wurde festgelegt.` |
| `trip_planning_activated` | Die Planung wird abgeschlossen und die Reise aktiviert | Alle aktiven Planungsmitglieder (außer Auslöser) | `trip` (Trip) | `Reiseplanung abgeschlossen` | Dynamisch: `Die Planung für „{trip.name}“ wurde abgeschlossen und die Reise aktiviert.` |

**Data-Format (Beispiel `trip_planning_finalized`):**
```json
[
  { "relation": "trip", "object": "Trip", "identifier": "trip-uuid" },
  { "relation": "date_option", "object": "TravelPlanDateOption", "identifier": "option-uuid" }
]
```

## Arcade: Color Hunt

| Type | Trigger | Empfänger | Relations (`data`) | Titel (API-generiert) | Text (API-generiert) |
|------|---------|-----------|--------------------|-----------------------|----------------------|
| `color_hunt_invite` | Ein Nutzer wird zu einer privaten/offenen Color-Hunt-Runde eingeladen | Der eingeladene Nutzer | `actor` (User), `color_hunt_round` (ColorHuntRound) | `Einladung zu Color Hunt` | Dynamisch: `{actor.displayName} hat dich zu „{round.title}“ eingeladen.` |
| `color_hunt_ended` | Eine Color-Hunt-Gruppenrunde endet (Timer abgelaufen oder manuell beendet) | Alle beigetretenen Teilnehmer der Runde | `color_hunt_round` (ColorHuntRound) | `Color Hunt beendet` | Dynamisch: `„{round.title}“ ist beendet — alle Boards sind jetzt freigeschaltet!` |

## Arcade & Karriere: Doomlings

| Type | Trigger | Empfänger | Relations (`data`) | Titel (API-generiert) | Text (API-generiert) |
|------|---------|-----------|--------------------|-----------------------|----------------------|
| `doomlings_invite` | Ein Nutzer wird zu einer Doomlings-Lobby eingeladen (`POST /arcade/doomlings/matches` oder `/invite`) | Eingeladene Nutzer | `doomlings_match` (DoomlingsMatch) | `Einladung zu Doomlings` | Dynamisch: `{title}: Du wurdest zu einer Doomlings-Partie eingeladen.` |
| `doomlings_your_turn` | Spieler ist in einer Partie am Zug / Reaktionsfenster offen, oder 24h-Async-Erinnerung (`doomlings_async_reminder`) | Wartender Spieler | `doomlings_match` (DoomlingsMatch) | `Du bist dran in Doomlings!` | Dynamisch: `{title}: Du bist am Zug!` bzw. Reaktions-/Erinnerungstext |
| `doomlings_match_ended` | Online-Partie erreicht die 3. Katastrophe (Weltende) | Alle Teilnehmer der Partie | `doomlings_match` (DoomlingsMatch) | `Doomlings-Partie beendet` | Dynamisch: Endstand inkl. erreichter Punktzahl / Sieghinweis |
| `doomlings_tabletop_added` | Nutzer wird im Tischrunden-Score-Rechner eingetragen (`POST`/`PUT /games/doomlings/tabletop-matches`) | Neu eingetragene Beyond-Mitspieler (kein Self-Trigger) | `doomlings_tabletop` (DoomlingsTabletopMatch) | `Neue Doomlings-Tischrunde` | Dynamisch: `{title}: Du wurdest mit {totalScore} Punkten eingetragen.` |

**Hinweis:** Alle vier Doomlings-Typen sind in `NotificationPreferenceService::KNOWN_TYPES` enthalten (Standard `enabled`, kein `custom`-Filter).

