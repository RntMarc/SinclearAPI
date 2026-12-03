# iOS/iPadOS: Kurzbefehle & Scriptable-Widgets

Lese-Zugriff auf ausgewählte API-Funktionen über die Apple-App **Kurzbefehle**
(Shortcuts) sowie zwei Homescreen-Widgets über **Scriptable**. Der initiale
Usecase sind die Minecraft-Statistiken: Anmelden, Server auswählen, eigene
Statistiken und die aktuelle Spielerzahl als Widget anzeigen und per Tap im
Web-Client öffnen.

> **Nur lesend:** Alle Datenabrufe sind lesend (`GET`). Die `POST`-Aufrufe
> dienen ausschließlich Anmeldung, Token-Erneuerung und optional der Abmeldung.
> Es gibt keine Schreibzugriffe auf Fachdaten und keine Admin-Funktionen.

## Was geht – und was nicht

| Baustein | Umsetzung |
|----------|-----------|
| Anmeldung | Bestehender E-Mail-OTP- bzw. Discord-Login, danach Refresh-Token |
| Server-Auswahl | `GET /user/me`, `GET /user/me/games`, `GET /games/minecraft/stats/{userId}` |
| Statistiken anzeigen | Kurzbefehl (Siri/Benachrichtigung/Quick Look) oder Scriptable-Widget |
| Spieler online | `api.mcstatus.io` direkt mit der `address` aus der Statistik-Antwort |
| Tap → Web-Client | `https://<web-client>/karriere/minecraft/server/<serverId>` |
| Regelmäßige Aktualisierung | Scriptable-Widget, iOS entscheidet (realistisch 15–30 min) |

**Wichtig:** Das Widget der Kurzbefehle-App ist nur ein **Starter** (Icon, Titel,
Tap). Es kann keinen dynamischen Inhalt anzeigen. Dynamische Widgets brauchen
eine WidgetKit-Extension; da der Flutter-Client derzeit kein iOS-Target hat,
übernimmt das hier das Scriptable-Widget.

Weitere Grenzen:

- Kein Live-Echtzeit-Status: Widget-Refreshes unterliegen dem iOS-Budget.
- `api.mcstatus.io` ist eine Fremdquelle (Rate-Limits, Ausfälle möglich).
- Scriptable-**Datei-Bookmarks** funktionieren nicht in Widgets. Deshalb liegt
  der Token im Widget in der **Keychain** und wird nicht aus einer
  Kurzbefehl-Datei gelesen.

## Voraussetzungen

- iOS/iPadOS 17 oder neuer mit Kurzbefehle-App
- [Scriptable](https://scriptable.app) (kostenlos, App Store)
- Beyond-Konto mit **verknüpftem Minecraft-Account**
  (`PUT /user/me/games/minecraft`, siehe [games/readme.md](../games/readme.md))
- API-Basis-URL inkl. `/api/v2`, z. B. `https://api.example.com/api/v2`
- Für das Spieler-Widget: `MINECRAFT_SERVER_ADDRESSES` muss für den Server
  gesetzt sein (siehe [minecraft/readme.md](../minecraft/readme.md) →
  Konfiguration)

## Architektur

```
Kurzbefehl „Beyond anmelden"            Scriptable „Beyond MC"
  POST /auth/login/otp/request   →        Keychain (Token, User-ID, Server)
  POST /auth/login/otp/verify             │
  Refresh-Token einmalig kopieren ──────→ ├─ Widget „stats"   ──┐
                                          ├─ Widget „players"   ├─ Tap → Web-Client
                                          └─ mcstatus.io       ──┘
```

Der Anmelde-Kurzbefehl läuft nur selten (Erst-Einrichtung bzw. nach Ablauf der
90 Tage). Die Rotation des Refresh-Tokens übernimmt danach das Widget.

## Token-Modell

| Token | Gültigkeit | Verwendung |
|-------|-----------|------------|
| Access-Token (JWT) | 15 Minuten (`JWT_ACCESS_TTL`) | `Authorization: Bearer …` |
| Refresh-Token | 90 Tage (`JWT_REFRESH_TTL`) | erneuert das Access-Token |

Jeder Refresh rotiert den Refresh-Token. Ein bereits rotierter Token wird
innerhalb der Grace-Periode (`JWT_REFRESH_REUSE_GRACE`, Default 60 s) noch
akzeptiert; danach greift die Reuse-Detection und die gesamte Token-Familie
wird widerrufen. Das Widget speichert deshalb immer sofort den neuen Token und
erneuert nur, wenn das Access-Token abgelaufen ist.

## 1. Kurzbefehl „Beyond anmelden" (E-Mail-OTP)

Ablauf im Kurzbefehl:

1. **Text** `E-Mail` (oder „Nach Eingabe fragen")
2. **Inhalte von URL abrufen**
   - URL: `<API-BASIS>/auth/login/otp/request`
   - Methode: `POST`
   - Anforderungstext: `JSON`
   - JSON-Feld: `email` = E-Mail-Variable
   - Ergebnis: `200 { "message": "otp_sent" }`
3. **Nach Eingabe fragen** → „6-stelliger Code aus der E-Mail"
4. **Inhalte von URL abrufen**
   - URL: `<API-BASIS>/auth/login/otp/verify`
   - Methode: `POST`
   - Anforderungstext: `JSON`
   - JSON-Felder: `email` = E-Mail-Variable, `code` = Code-Variable
   - Ergebnis: `200 { "refresh_token": "…", "expires_at": 1747353600 }`
5. **Wörterbuchwert abrufen** → `refresh_token` aus dem Ergebnis
6. **In die Zwischenablage kopieren** (für die einmalige Übergabe an Scriptable)

Der Code ist 10 Minuten gültig. Fehler:

| Status | `error` | Bedeutung |
|--------|---------|-----------|
| `400` | `invalid_email` | E-Mail-Adresse ungültig |
| `404` | `user_not_found` | Kein Beyond-Konto mit dieser E-Mail |
| `400` | `invalid_or_expired_code` | Code falsch oder abgelaufen |
| `429` | `too_many_requests` | Rate-Limit (10 Anfragen/60 s) |

> Wer den Token lieber in einer Datei ablegt, kann ihn mit „Datei sichern" in
> iCloud Drive schreiben. Das ist **Klartext** und wird vom Scriptable-Widget
> nicht gelesen (siehe Grenzen oben).

### Alternative: Discord-Login

1. `POST <API-BASIS>/auth/login/discord/start` → `{ "url": "…", "session_id": "…" }`
2. **URLs öffnen** mit `url`, Discord-Login abschließen
3. Browser zeigt einen 6-stelligen Pairing-Code
4. **Nach Eingabe fragen** → Code
5. **Inhalte von URL abrufen**
   - URL: `<API-BASIS>/auth/login/otp/verify`
   - Methode: `POST`
   - Anforderungstext: `JSON`
   - JSON-Felder: `code` = Code-Variable, `session_id` = `session_id` aus Schritt 1

Der `session_id` ist zwingend: Discord-Pairing-Codes sind an die Session
gebunden, die `/auth/login/discord/start` erzeugt hat.

## 2. Kurzbefehl „Beyond – meine Server"

1. Access-Token holen: `POST <API-BASIS>/auth/refresh`
   - Anforderungstext `JSON`, Feld `refresh_token`
   - Antwort: `access_token`, `expires_in` (Sekunden), rotierter `refresh_token`
2. `GET <API-BASIS>/user/me` mit Header `Authorization: Bearer <access_token>`
   → `data.id` (Beyond-User-ID)
3. `GET <API-BASIS>/user/me/games` (gleicher Header) → Eintrag mit
   `game == "minecraft"`
   - `accountId` = Minecraft-UUID, `displayName` = Mojang-Name
   - kein Eintrag → Account im Web-Client unter „Einstellungen → Spiele" verknüpfen
4. `GET <API-BASIS>/games/minecraft/stats/<userId>` (gleicher Header)
   → `data.stats.sources[]` mit `serverId`, `world`, `address`, `collectedAt`,
   `stats`
5. Eindeutige `serverId`s als „Aus Liste wählen" anbieten und die Auswahl
   merken (z. B. in einer Datei oder direkt als Widget-Parameter)

Antwortform (gekürzt):

```json
{
  "data": {
    "game": "minecraft",
    "userId": "usr_123",
    "accountId": "ca48cfb5-bfcb-4f25-bbbf-966cb5892c80",
    "stats": {
      "accountId": "ca48cfb5-bfcb-4f25-bbbf-966cb5892c80",
      "player": { "uuid": "ca48cfb5-…", "name": "Notch" },
      "sources": [
        {
          "serverId": "MedionSMP",
          "world": "world",
          "address": "play.medionsmp.de:25565",
          "collectedAt": "2026-11-28T11:55:00Z",
          "stats": {
            "minecraft:custom": {
              "minecraft:play_time": 14288,
              "minecraft:deaths": 2,
              "minecraft:walk_one_cm": 7845
            }
          }
        }
      ],
      "syncedAt": "2026-11-28T11:55:00Z"
    },
    "lastRefreshedAt": "2026-11-28T11:55:00Z",
    "nextRefreshAt": null
  }
}
```

- `stats` ist `null`, solange der Spieler in keinem Snapshot vorkam.
- Statistiken gelten **pro Welt**; das Widget summiert die Welten eines Servers.
- `address` ist `null`, wenn für den Server keine Adresse konfiguriert ist.

## 3. Scriptable-Widgets

Ein Skript, zwei Modi. Der Modus wird über den **Widget-Parameter** gewählt:

| Parameter | Widget |
|-----------|--------|
| `stats` | Spielzeit, Tode, Distanz des eigenen Spielers |
| `stats:<serverId>` | wie oben, aber Server fest vorgeben |
| `players` | Spieler online/offline, Anzahl, bis zu drei Namen |
| `players:<serverId>` | wie oben, aber Server fest vorgeben |

Der Server aus der Einrichtung gilt, solange kein `:<serverId>` gesetzt ist.

### Einrichtung

1. Scriptable öffnen → neues Skript anlegen → Code unten einfügen → Name
   z. B. `Beyond MC`
2. Kurzbefehl „Beyond anmelden" ausführen und den Refresh-Token kopieren
3. Skript in Scriptable **einmal ausführen** (nicht als Widget). Beim ersten Mal
   öffnet sich die Einrichtung, später das Menü „Einrichtung ändern":
   - API-Basis-URL (endet auf `/api/v2`)
   - Web-Client-URL (für den Tap)
   - Refresh-Token einfügen
   - Server aus der Liste wählen
4. Homescreen → „+" → Scriptable → Größe wählen → Widget antippen →
   „Widget bearbeiten" → Skript `Beyond MC`, Parameter `stats` bzw. `players`

Die Einrichtung validiert den Token sofort (`/auth/refresh`, `/user/me`,
`/user/me/games`) und meldet fehlende Minecraft-Verknüpfungen.

Optional kann der Kurzbefehl den Token direkt übergeben: letzte Aktion
„URL öffnen" mit
`scriptable:///run/Beyond%20MC?token=<refresh-token>` (Skriptname muss exakt
passen). Der Token steht dabei in der URL, wird aber sofort in der Keychain
gespeichert; das Eingabefeld ist dann vorausgefüllt.

### Verhalten

- **Token:** Keychain (`beyond.*`). Access-Token wird nur bei Ablauf erneuert,
  der rotierte Refresh-Token sofort gespeichert.
- **Parallelität:** Zwei Widgets können gleichzeitig erneuern. Das Skript
  erkennt einen bereits rotierten Token (Re-Read nach `401`) und nutzt ihn,
  statt erneut zu rotieren.
- **Offline:** Das Widget zeigt die letzte erfolgreiche Antwort mit
  „Offline · Stand …". Ein Netzwerkfehler löscht keine Daten.
- **Tap:** öffnet `<web-client>/karriere/minecraft/server/<serverId>`.
- **Kein Secret im Widget-Parameter:** Dort steht nur der Modus bzw. die
  `serverId` (öffentlich).

### Widget-Code

```js
// Variables used by Scriptable.
// These must be at the very top of the file. Do not edit.
// icon-color: green; icon-glyph: cube;

const KEYCHAIN = {
  apiBaseUrl: "beyond.apiBaseUrl",
  webBaseUrl: "beyond.webBaseUrl",
  refreshToken: "beyond.refreshToken",
  accessToken: "beyond.accessToken",
  accessTokenExp: "beyond.accessTokenExp",
  userId: "beyond.userId",
  minecraftUuid: "beyond.minecraftUuid",
  serverId: "beyond.serverId",
  cacheStats: "beyond.cache.stats",
  cachePlayers: "beyond.cache.players",
};

const DEFAULT_API_BASE = "https://api.example.com/api/v2";
const DEFAULT_WEB_BASE = "https://sinclear.de";
const USER_AGENT = "SinclearBeyond/1.0 (+https://sinclear.de)";

class AuthError extends Error {}

class ApiError extends Error {
  constructor(message, status) {
    super(message);
    this.status = status;
  }
}

function stored(key) {
  return Keychain.contains(key) ? Keychain.get(key) : null;
}

function state() {
  return {
    apiBaseUrl: stored(KEYCHAIN.apiBaseUrl),
    webBaseUrl: stored(KEYCHAIN.webBaseUrl),
    refreshToken: stored(KEYCHAIN.refreshToken),
    accessToken: stored(KEYCHAIN.accessToken),
    accessTokenExp: Number(stored(KEYCHAIN.accessTokenExp) || 0),
    userId: stored(KEYCHAIN.userId),
    minecraftUuid: stored(KEYCHAIN.minecraftUuid),
    serverId: stored(KEYCHAIN.serverId),
  };
}

function hasSession() {
  const s = state();
  return Boolean(s.apiBaseUrl && s.webBaseUrl && s.refreshToken && s.userId);
}

function apiUrl(path) {
  return (state().apiBaseUrl || DEFAULT_API_BASE).replace(/\/+$/, "") + path;
}

function webUrl(serverId) {
  const base = (state().webBaseUrl || DEFAULT_WEB_BASE).replace(/\/+$/, "");
  return serverId
    ? base + "/karriere/minecraft/server/" + encodeURIComponent(serverId)
    : base + "/karriere/minecraft";
}

async function httpJson(url, options) {
  const opts = options || {};
  const req = new Request(url);
  req.method = opts.method || "GET";
  req.headers = Object.assign(
    { Accept: "application/json", "User-Agent": USER_AGENT },
    opts.headers || {},
  );
  if (opts.body !== undefined) {
    req.headers["Content-Type"] = "application/json";
    req.body = JSON.stringify(opts.body);
  }
  req.timeoutInterval = opts.timeout || 10;

  let raw = "";
  try {
    raw = await req.loadString();
  } catch (error) {
    throw new ApiError("Netzwerkfehler", 0);
  }

  const status = req.response ? req.response.statusCode : 0;
  let json = null;
  if (raw) {
    try {
      json = JSON.parse(raw);
    } catch (error) {
      json = null;
    }
  }
  if (status >= 400) {
    const code = json && json.error ? json.error : "http_" + status;
    throw new ApiError(code, status);
  }
  return json;
}

async function refreshAccessToken(force) {
  const s = state();
  if (!s.refreshToken) {
    throw new AuthError("Nicht angemeldet");
  }
  const now = Math.floor(Date.now() / 1000);
  if (!force && s.accessToken && s.accessTokenExp > now + 30) {
    return s.accessToken;
  }

  let data;
  try {
    data = await httpJson(apiUrl("/auth/refresh"), {
      method: "POST",
      body: { refresh_token: s.refreshToken },
    });
  } catch (error) {
    if (error instanceof ApiError && error.status === 401) {
      Keychain.remove(KEYCHAIN.accessToken);
      Keychain.remove(KEYCHAIN.accessTokenExp);
      throw new AuthError("Sitzung abgelaufen");
    }
    throw error;
  }

  Keychain.set(KEYCHAIN.accessToken, data.access_token);
  Keychain.set(KEYCHAIN.accessTokenExp, String(now + Number(data.expires_in || 900)));
  Keychain.set(KEYCHAIN.refreshToken, data.refresh_token);
  return data.access_token;
}

async function apiGet(path) {
  const before = state();
  const token = await refreshAccessToken(false);

  try {
    return await httpJson(apiUrl(path), {
      headers: { Authorization: "Bearer " + token },
    });
  } catch (error) {
    if (!(error instanceof ApiError) || error.status !== 401) {
      throw error;
    }
    // Ein paralleler Lauf (z. B. das zweite Widget) hat bereits rotiert.
    const after = state();
    if (after.refreshToken && after.refreshToken !== before.refreshToken && after.accessToken) {
      return await httpJson(apiUrl(path), {
        headers: { Authorization: "Bearer " + after.accessToken },
      });
    }
    const fresh = await refreshAccessToken(true);
    return await httpJson(apiUrl(path), {
      headers: { Authorization: "Bearer " + fresh },
    });
  }
}

function aggregate(stats, serverId) {
  const sources = (stats && stats.sources) || [];
  const relevant = serverId
    ? sources.filter((source) => source.serverId === serverId)
    : sources;
  const totals = {};
  const worlds = [];
  let address = null;
  let collectedAt = null;

  for (const source of relevant) {
    if (worlds.indexOf(source.world) === -1) {
      worlds.push(source.world);
    }
    if (!address && source.address) {
      address = source.address;
    }
    if (source.collectedAt && (!collectedAt || source.collectedAt > collectedAt)) {
      collectedAt = source.collectedAt;
    }
    const categories = source.stats || {};
    for (const category of Object.keys(categories)) {
      if (!totals[category]) {
        totals[category] = {};
      }
      for (const stat of Object.keys(categories[category])) {
        const value = Number(categories[category][stat] || 0);
        totals[category][stat] = (totals[category][stat] || 0) + value;
      }
    }
  }

  return { totals: totals, worlds: worlds, address: address, collectedAt: collectedAt };
}

function customStat(totals, name) {
  const custom = totals["minecraft:custom"] || {};
  return Number(custom[name] || 0);
}

function distanceCm(totals) {
  const custom = totals["minecraft:custom"] || {};
  let sum = 0;
  for (const key of Object.keys(custom)) {
    if (key.endsWith("_one_cm")) {
      sum += Number(custom[key] || 0);
    }
  }
  return sum;
}

function groupThousands(value) {
  return String(value).replace(/\B(?=(\d{3})+(?!\d))/g, ".");
}

function formatHours(ticks) {
  const hours = ticks / 20 / 3600;
  if (hours >= 100) {
    return groupThousands(Math.round(hours)) + " h";
  }
  return hours.toFixed(1).replace(".", ",") + " h";
}

function formatKm(cm) {
  const km = cm / 100 / 1000;
  if (km >= 100) {
    return groupThousands(Math.round(km)) + " km";
  }
  return km.toFixed(1).replace(".", ",") + " km";
}

function relativeTime(iso) {
  if (!iso) {
    return "unbekannt";
  }
  const then = Date.parse(iso);
  if (isNaN(then)) {
    return "unbekannt";
  }
  const minutes = Math.max(0, Math.round((Date.now() - then) / 60000));
  if (minutes < 1) {
    return "gerade eben";
  }
  if (minutes < 60) {
    return "vor " + minutes + " Min.";
  }
  const hours = Math.round(minutes / 60);
  if (hours < 48) {
    return "vor " + hours + " Std.";
  }
  return "vor " + Math.round(hours / 24) + " Tagen";
}

function paintError(widget, message) {
  widget.setPadding(14, 14, 14, 14);
  const title = widget.addText("Beyond Minecraft");
  title.font = Font.boldSystemFont(13);
  widget.addSpacer(6);
  const text = widget.addText(message);
  text.font = Font.systemFont(11);
  text.textColor = Color.gray();
}

function paintRow(widget, label, value) {
  const row = widget.addStack();
  const left = row.addText(label);
  left.font = Font.systemFont(11);
  left.textColor = Color.gray();
  row.addSpacer();
  const right = row.addText(value);
  right.font = Font.boldSystemFont(11);
}

function paintStats(widget, data, stale) {
  widget.setPadding(14, 14, 14, 14);

  const header = widget.addText((data.serverId || "Minecraft").toUpperCase());
  header.font = Font.systemFont(9);
  header.textColor = Color.gray();

  const title = widget.addText(data.player || "Meine Stats");
  title.font = Font.boldSystemFont(16);

  widget.addSpacer(8);
  paintRow(widget, "Spielzeit", formatHours(data.playTimeTicks || 0));
  paintRow(widget, "Tode", groupThousands(data.deaths || 0));
  paintRow(widget, "Distanz", formatKm(data.distanceCm || 0));

  widget.addSpacer();
  const footer = widget.addText(
    (stale ? "Offline · " : "") + "Stand " + relativeTime(data.collectedAt),
  );
  footer.font = Font.systemFont(9);
  footer.textColor = Color.gray();
}

function paintPlayers(widget, data, stale) {
  widget.setPadding(14, 14, 14, 14);

  const header = widget.addText((data.serverId || "Minecraft").toUpperCase());
  header.font = Font.systemFont(9);
  header.textColor = Color.gray();

  const title = widget.addText(
    data.online ? data.count + " / " + data.max + " online" : "Offline",
  );
  title.font = Font.boldSystemFont(16);

  widget.addSpacer(4);
  const address = widget.addText(data.address || "");
  address.font = Font.systemFont(9);
  address.textColor = Color.gray();

  if (data.names && data.names.length > 0) {
    widget.addSpacer(6);
    for (const name of data.names) {
      const line = widget.addText("• " + name);
      line.font = Font.systemFont(11);
    }
  }

  widget.addSpacer();
  const footer = widget.addText(
    (stale ? "Offline · " : "") + "Stand " + relativeTime(data.savedAt),
  );
  footer.font = Font.systemFont(9);
  footer.textColor = Color.gray();
}

function readCache(key) {
  const raw = stored(key);
  if (!raw) {
    return null;
  }
  try {
    return JSON.parse(raw);
  } catch (error) {
    return null;
  }
}

function humanError(error) {
  if (error instanceof AuthError) {
    return "Nicht angemeldet – Skript in Scriptable öffnen";
  }
  const code = error && error.message ? String(error.message) : "Unbekannter Fehler";
  if (code === "game_account_not_found") {
    return "Minecraft-Account nicht verknüpft";
  }
  if (code === "user_not_found") {
    return "Nutzer nicht gefunden – Einrichtung wiederholen";
  }
  return code;
}

async function renderStats(widget, serverId) {
  const s = state();
  try {
    const entry = await apiGet("/games/minecraft/stats/" + encodeURIComponent(s.userId));
    const stats = entry && entry.data ? entry.data.stats : null;
    if (!stats) {
      paintError(widget, "Noch keine Statistiken vorhanden");
      return;
    }

    const agg = aggregate(stats, serverId);
    if (agg.worlds.length === 0) {
      paintError(widget, "Keine Daten für diesen Server");
      return;
    }

    const cache = {
      serverId: serverId,
      player: stats.player ? stats.player.name : null,
      playTimeTicks: customStat(agg.totals, "minecraft:play_time"),
      deaths: customStat(agg.totals, "minecraft:deaths"),
      distanceCm: distanceCm(agg.totals),
      address: agg.address,
      collectedAt: agg.collectedAt,
      savedAt: new Date().toISOString(),
    };
    Keychain.set(KEYCHAIN.cacheStats, JSON.stringify(cache));
    paintStats(widget, cache, false);
  } catch (error) {
    const cached = readCache(KEYCHAIN.cacheStats);
    if (cached && (!serverId || cached.serverId === serverId)) {
      paintStats(widget, cached, true);
      return;
    }
    paintError(widget, humanError(error));
  }
}

async function resolveAddress(serverId) {
  const cached = readCache(KEYCHAIN.cacheStats);
  if (cached && cached.address && (!serverId || cached.serverId === serverId)) {
    return cached.address;
  }
  const s = state();
  const entry = await apiGet("/games/minecraft/stats/" + encodeURIComponent(s.userId));
  const stats = entry && entry.data ? entry.data.stats : null;
  return aggregate(stats, serverId).address;
}

async function renderPlayers(widget, serverId) {
  try {
    const address = await resolveAddress(serverId);
    if (!address) {
      paintError(widget, "Keine Serveradresse konfiguriert");
      return;
    }

    let status = null;
    try {
      status = await httpJson(
        "https://api.mcstatus.io/v2/status/java/" + encodeURIComponent(address),
        { timeout: 6 },
      );
    } catch (error) {
      const cached = readCache(KEYCHAIN.cachePlayers);
      if (cached && cached.serverId === serverId) {
        paintPlayers(widget, cached, true);
        return;
      }
      throw error;
    }

    const players = status && status.players ? status.players : null;
    const rawList = players && Array.isArray(players.list) ? players.list : [];
    const names = rawList
      .map((player) => player.name_clean || player.name_raw)
      .filter(Boolean);

    const cache = {
      serverId: serverId,
      address: address,
      online: Boolean(status && status.online),
      count: players && typeof players.online === "number" ? players.online : 0,
      max: players && typeof players.max === "number" ? players.max : 0,
      names: names.slice(0, 3),
      savedAt: new Date().toISOString(),
    };
    Keychain.set(KEYCHAIN.cachePlayers, JSON.stringify(cache));
    paintPlayers(widget, cache, false);
  } catch (error) {
    paintError(widget, humanError(error));
  }
}

async function message(text) {
  const alert = new Alert();
  alert.title = "Beyond Minecraft";
  alert.message = text;
  alert.addAction("OK");
  await alert.presentAlert();
}

async function identify() {
  const me = await apiGet("/user/me");
  const userId = me && me.data ? me.data.id : null;
  if (!userId) {
    throw new Error("Nutzer konnte nicht geladen werden");
  }

  const games = await apiGet("/user/me/games");
  const accounts = games && Array.isArray(games.data) ? games.data : [];
  const minecraft = accounts.find((account) => account.game === "minecraft");
  if (!minecraft) {
    throw new Error("Kein Minecraft-Account verknüpft (Web-Client → Einstellungen → Spiele).");
  }

  Keychain.set(KEYCHAIN.userId, userId);
  Keychain.set(KEYCHAIN.minecraftUuid, minecraft.accountId);
  return { userId: userId, minecraft: minecraft };
}

async function chooseServer(userId) {
  const entry = await apiGet("/games/minecraft/stats/" + encodeURIComponent(userId));
  const stats = entry && entry.data ? entry.data.stats : null;
  const sources = stats && Array.isArray(stats.sources) ? stats.sources : [];
  const serverIds = [];
  for (const source of sources) {
    if (serverIds.indexOf(source.serverId) === -1) {
      serverIds.push(source.serverId);
    }
  }

  if (serverIds.length === 0) {
    await message(
      "Noch keine Minecraft-Statistiken vorhanden. Sobald das Server-Plugin Daten gesendet hat, die Einrichtung erneut starten.",
    );
    return null;
  }

  const alert = new Alert();
  alert.title = "Server wählen";
  alert.message = "Auf welchem Server sollen die Widgets Daten anzeigen?";
  for (const serverId of serverIds) {
    alert.addAction(serverId);
  }
  alert.addCancelAction("Abbrechen");
  const index = await alert.presentAlert();
  if (index === -1) {
    return null;
  }
  return serverIds[index];
}

async function setup(prefilledToken) {
  const current = state();
  const alert = new Alert();
  alert.title = "Beyond Minecraft einrichten";
  alert.message =
    'API-Basis-URL, Web-Client-Adresse und der Refresh-Token aus dem Kurzbefehl "Beyond anmelden".';
  alert.addTextField("API-Basis-URL (…/api/v2)", current.apiBaseUrl || DEFAULT_API_BASE);
  alert.addTextField("Web-Client-URL", current.webBaseUrl || DEFAULT_WEB_BASE);
  alert.addSecureTextField("Refresh-Token", prefilledToken || "");
  alert.addAction("Speichern");
  alert.addCancelAction("Abbrechen");

  const index = await alert.presentAlert();
  if (index === -1) {
    return false;
  }

  const apiBase = alert.textFieldValue(0).trim().replace(/\/+$/, "");
  const webBase = alert.textFieldValue(1).trim().replace(/\/+$/, "");
  let token = alert.textFieldValue(2).trim();
  if (!token && current.refreshToken) {
    token = current.refreshToken;
  }

  if (!apiBase || !webBase || !token) {
    await message("Bitte alle Felder ausfüllen.");
    return false;
  }

  Keychain.set(KEYCHAIN.apiBaseUrl, apiBase);
  Keychain.set(KEYCHAIN.webBaseUrl, webBase);
  Keychain.set(KEYCHAIN.refreshToken, token);
  Keychain.remove(KEYCHAIN.accessToken);
  Keychain.remove(KEYCHAIN.accessTokenExp);

  try {
    const identity = await identify();
    const serverId = await chooseServer(identity.userId);
    if (!serverId) {
      return false;
    }
    Keychain.set(KEYCHAIN.serverId, serverId);
  } catch (error) {
    await message(
      error instanceof AuthError
        ? 'Anmeldung fehlgeschlagen. Bitte den Kurzbefehl "Beyond anmelden" erneut ausführen.'
        : String(error.message || error),
    );
    return false;
  }

  await message(
    'Einrichtung abgeschlossen. Widget hinzufügen: Homescreen → + → Scriptable → Skript "Beyond MC" wählen, Parameter "stats" oder "players".',
  );
  return true;
}

async function logout() {
  const alert = new Alert();
  alert.title = "Abmelden";
  alert.message = "Keychain-Einträge und Caches dieses Skripts entfernen?";
  alert.addAction("Abmelden");
  alert.addCancelAction("Abbrechen");
  const index = await alert.presentAlert();
  if (index === -1) {
    return;
  }
  for (const key of Object.keys(KEYCHAIN)) {
    Keychain.remove(KEYCHAIN[key]);
  }
  await message("Abgemeldet. Einrichtung erneut starten, um die Widgets weiter zu nutzen.");
}

async function preview(mode) {
  const s = state();
  const widget = new ListWidget();
  widget.url = webUrl(s.serverId);
  if (mode === "players") {
    await renderPlayers(widget, s.serverId);
  } else {
    await renderStats(widget, s.serverId);
  }
  await widget.presentMedium();
}

async function runInApp() {
  if (!hasSession()) {
    const params = args.queryParameters || {};
    await setup(params.token || null);
    return;
  }

  const alert = new Alert();
  alert.title = "Beyond Minecraft";
  alert.message = "Widget-Vorschau oder Einrichtung.";
  alert.addAction("Vorschau: Meine Stats");
  alert.addAction("Vorschau: Spieler online");
  alert.addAction("Einrichtung ändern");
  alert.addAction("Abmelden");
  alert.addCancelAction("Schließen");

  const index = await alert.presentAlert();
  if (index === -1) {
    return;
  }
  if (index === 0) {
    await preview("stats");
  } else if (index === 1) {
    await preview("players");
  } else if (index === 2) {
    await setup(null);
  } else if (index === 3) {
    await logout();
  }
}

function widgetConfig() {
  const raw = String(args.widgetParameter || "stats").trim();
  const parts = raw.split(":");
  const mode = parts[0] === "players" ? "players" : "stats";
  return { mode: mode, serverId: parts[1] || state().serverId };
}

async function main() {
  if (config.runsInWidget) {
    const cfg = widgetConfig();
    const widget = new ListWidget();
    widget.url = webUrl(cfg.serverId);
    widget.refreshAfterDate = new Date(
      Date.now() + (cfg.mode === "players" ? 10 : 15) * 60 * 1000,
    );

    if (!hasSession()) {
      paintError(widget, "Nicht eingerichtet – Skript in Scriptable öffnen");
    } else if (cfg.mode === "players") {
      await renderPlayers(widget, cfg.serverId);
    } else {
      await renderStats(widget, cfg.serverId);
    }
    Script.setWidget(widget);
  } else {
    await runInApp();
  }
  Script.complete();
}

await main();
```

## 4. Fehlerbehebung

| Symptom | Ursache / Lösung |
|---------|------------------|
| Widget „Nicht eingerichtet" | Skript in Scriptable öffnen und Einrichtung abschließen |
| Widget „Nicht angemeldet" | Refresh-Token abgelaufen/widerrufen → Anmelde-Kurzbefehl erneut ausführen |
| `Kein Minecraft-Account verknüpft` | Im Web-Client unter „Einstellungen → Spiele" Minecraft verknüpfen |
| `Noch keine Statistiken vorhanden` | Das Server-Plugin hat noch keinen Snapshot gesendet |
| `Keine Daten für diesen Server` | Gewählte `serverId` existiert nicht (mehr) → Einrichtung wiederholen |
| `Keine Serveradresse konfiguriert` | `MINECRAFT_SERVER_ADDRESSES` in der API-`.env` setzen (Format `ServerId=host:port`) |
| Spieler-Widget „Offline" trotz laufendem Server | `address` prüfen; mcstatus.io ggf. rate-limited |
| `invalid_refresh_token` | Token-Familie widerrufen (z. B. Reuse nach Grace-Periode) → neu anmelden |
| Widget aktualisiert langsam | Normal: iOS vergibt Refresh-Budget, meist 15–30 min |

Hinweis zur Token-Rotation: Wenn nach einem Refresh das Speichern in der
Keychain fehlschlägt und der alte Token erneut verwendet wird, greift nach
60 Sekunden die Reuse-Detection. Das ist beabsichtigt; die Lösung ist ein neuer
Login über den Kurzbefehl.

## 5. Sicherheit

| Aspekt | Umsetzung |
|--------|-----------|
| Transport | Ausschließlich HTTPS |
| Token im Widget | iOS-Keychain über Scriptable (`Keychain`), nie im Widget-Parameter |
| Token im Kurzbefehl | Nur während der Einrichtung; optional Klartext-Datei (dann nur für die Shortcuts-Variante) |
| Berechtigungen | Lesende `GET`-Endpoints; Rechteprüfung serverseitig über Policies |
| Serveradresse | Kommt aus der API-Konfiguration, ist öffentlich und enthält keine Secrets |
| Fremdquelle | `api.mcstatus.io` sieht nur die öffentliche Serveradresse |
| Abmelden | Scriptable-Menü „Abmelden" entfernt Token und Caches lokal; serverseitig optional `POST /auth/logout` |

## 6. Verwendete Endpunkte

| Methode | Pfad | Auth | Zweck |
|---------|------|------|-------|
| `POST` | `/auth/login/otp/request` | – | OTP anfordern |
| `POST` | `/auth/login/otp/verify` | – | OTP/Discord-Code einlösen → Refresh-Token |
| `POST` | `/auth/login/discord/start` | – | Discord-OAuth-URL + `session_id` |
| `POST` | `/auth/refresh` | Refresh-Token | Access-Token + Rotation |
| `POST` | `/auth/logout` | optional | Sitzung widerrufen |
| `GET` | `/user/me` | JWT | eigene User-ID |
| `GET` | `/user/me/games` | JWT | verknüpfte Accounts (Minecraft-UUID) |
| `GET` | `/games/minecraft/stats/{userId}` | JWT | Statistiken je Server/Welt |
| `GET` | `/minecraft/sources` | JWT | alternative Quellen-/Ranglisten-Übersicht (nicht vom Widget genutzt) |

Alle Pfade relativ zur API-Basis (`…/api/v2`). Details zu Auth:
[auth/login.md](../auth/login.md); Minecraft:
[minecraft/readme.md](../minecraft/readme.md); Spiele:
[games/readme.md](../games/readme.md).

## Nicht-Ziele

- Schreibende Aktionen aus Widgets oder Kurzbefehlen.
- Echtzeit-Aktualisierung (Minutentakt) und Push-Benachrichtigungen.
- Ein eigener, langlebiger Widget-Token (aktuell wird der bestehende
  Refresh-Token-Flow verwendet).
- Native WidgetKit-Widgets im Flutter-Client.
