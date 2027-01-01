# Doomlings – Kartenpaket-Spezifikation (ZIP, JSON & Namensregeln)

Dieses Dokument beschreibt das verbindliche Format für **Doomlings-Kartenpakete** (ZIP-Export, ZIP-Import durch Admins, Backups, alternative Kartendesigns und `update.sh`-Sync).

> **Urheberrecht / Repository-Trennung:**
> Kartenbilder und vollständige Original-Texte sind **nicht** Bestandteil des Git-Repositories (`/var/doomlings/` steht in `.gitignore`). Die Dateien liegen ausschließlich zur Laufzeit unter `var/doomlings/pack/` (in `.htaccess` per `^var/` vollständig gegen direkten Webzugriff gesperrt) und werden nur authentifiziert über die API an eingeloggte Beyond-Nutzer ausgeliefert.

---

## 1. Verzeichnisstruktur innerhalb der ZIP-Datei

Jede gültige Export-/Import-ZIP-Datei (und das Server-Verzeichnis `var/doomlings/pack/`) besitzt exakt folgende Struktur:

```text
doomlings-pack-first_edition-YYYYMMDD.zip
├── manifest.json                     # Paket-Metadaten, Schema-Version, Pack-Hash
├── cards.json                        # Kanonische Definition aller Karten (EN + DE + Metadaten)
├── cards/                            # Kartenbilder – exakt benannt nach <cardKey>.<ext>
│   ├── age-age-of-dracula.png
│   ├── age-the-birth-of-life.png
│   ├── catastrophe-ai-takeover.png
│   ├── catastrophe-super-volcano.png
│   ├── trait-adorable.png
│   ├── trait-echolocation.png
│   ├── trait-kidney-1.png
│   ├── trait-swarm-1.png
│   └── ...
└── assets/                           # Optional: austauschbare Deck-Rückseiten
    ├── back-trait.png                # Optional (Fallback in App vorhanden)
    └── back-age.png                  # Optional (Fallback in App vorhanden)
```

Ein einzelner umschließender Wurzelordner im ZIP (z. B. `mein-pack/cards.json`) wird beim Import automatisch erkannt und entfernt. Dateien außerhalb der erlaubten Pfade (`manifest.json`, `cards.json`, `cards/*`, `assets/*`) sowie unsichere Pfade (`..`, Backslashes, Symlinks) werden abgelehnt (`422`).

---

## 2. Verbindliche Namensregeln (Konsistenz über Versionen & Designs)

Damit Backups, laufende Partien, Karriere-Statistiken und alternative Kartendesigns dauerhaft konsistent bleiben, gelten folgende Regeln ohne Ausnahme:

### 2.1 `cardKey` (unveränderlicher Primärschlüssel)
* **Regex:** `^(trait|age|catastrophe)-[a-z0-9]+(?:-[a-z0-9]+)*$`
* Ausschließlich **Kleinbuchstaben (`a–z`)**, **Ziffern (`0–9`)** und **Bindestriche (`-`)** (ASCII-kebab-case). Keine Leerzeichen, Umlaute, Großbuchstaben oder Sonderzeichen.
* **Pflicht-Präfix nach Kartentyp (`cardType`):**
  * `trait-<slug>` für `cardType: "trait"` (z. B. `trait-echolocation`, `trait-costly-signaling`)
  * `age-<slug>` für `cardType: "age"` (z. B. `age-the-birth-of-life`, `age-reforestation`)
  * `catastrophe-<slug>` für `cardType: "catastrophe"` (z. B. `catastrophe-super-volcano`)
* **Mehrfachkarten mit eigenem Artwork:** Erhalten fortlaufende Bindestrich-Nummern ab `1`:
  * `trait-swarm-1` … `trait-swarm-6`
  * `trait-kidney-1` … `trait-kidney-5`

### 2.2 Bilddateien unter `cards/`
* **Dateiname:** Exakt `cards/<cardKey>.<ext>` mit `<ext>` ∈ `{png, webp, jpg}`.
* Der Pfad im Feld `image` von `cards.json` **muss** exakt mit `cards/<cardKey>.<ext>` übereinstimmen.
* Pro `cardKey` darf nur genau eine Bilddatei vorliegen.
* **MIME-Prüfung:** Der Server prüft echte Datei-Header (Magic Bytes): zulässig sind `image/png`, `image/webp` und `image/jpeg`.
* **Empfohlene Abmessungen für eigene/alternative Kartendesigns:** Seitenverhältnis `5:7` (z. B. `750 × 1050 px`), max. **5 MB** pro Einzelbild (max. **180 MB** entpackte ZIP-Gesamtgröße, max. **600 Dateien**).

### 2.3 Optionale Assets unter `assets/`
* `assets/back-trait.(png|webp|jpg)` – Rückseite für Trait-Karten / Nachziehstapel
* `assets/back-age.(png|webp|jpg)` – Rückseite für Age-/Katastrophen-Deck
* Fehlen diese Dateien, rendert die App automatisch Beyond-Standard-Kartenrücken.

---

## 3. JSON-Schemas

### 3.1 `manifest.json`

```json
{
  "schemaVersion": 1,
  "packId": "doomlings-base-1st-ed",
  "edition": "first_edition",
  "label": "Doomlings Base Game (1st Edition)",
  "exportedAt": "2027-01-01T22:30:00Z",
  "cardCount": 162,
  "packHash": "1448d6e7752b...",
  "assets": {
    "backTrait": "assets/back-trait.png",
    "backAge": "assets/back-age.png"
  }
}
```

### 3.2 `cards.json`

```json
{
  "schemaVersion": 1,
  "cards": [
    {
      "cardKey": "trait-echolocation",
      "edition": "first_edition",
      "cardType": "trait",
      "subtypes": ["dominant", "persistent"],
      "colors": ["blue"],
      "points": 4,
      "copies": 1,
      "collectionNumber": 1,
      "image": "cards/trait-echolocation.png",
      "imageHash": "<sha256-hex>",
      "en": {
        "name": "Echolocation",
        "text": "Until World's End: Draw 1 card at the start of each of your turns.",
        "flavor": "The all-seeing ear."
      },
      "de": {
        "name": "Echoortung",
        "text": "Bis zum Weltende: Ziehe zu Beginn jedes deiner Züge 1 Karte.",
        "flavor": ""
      },
      "finalCatastrophe": null
    },
    {
      "cardKey": "catastrophe-super-volcano",
      "edition": "first_edition",
      "cardType": "catastrophe",
      "subtypes": ["catastrophe"],
      "colors": ["red"],
      "points": null,
      "copies": 1,
      "collectionNumber": null,
      "image": "cards/catastrophe-super-volcano.png",
      "imageHash": "<sha256-hex>",
      "en": {
        "name": "Super Volcano",
        "text": "-1 Gene Pool. Discard 1 card from your hand for every blue trait in your trait pile.",
        "flavor": ""
      },
      "de": {
        "name": "Supervulkan",
        "text": "-1 Genpool. Wirf 1 Handkarte für jede blaue Eigenschaft in deinem Stapel ab.",
        "flavor": ""
      },
      "finalCatastrophe": {
        "en": "-1 for every blue trait in your trait pile.",
        "de": "-1 Punkt für jede blaue Eigenschaft in deinem Eigenschaftsstapel."
      }
    }
  ]
}
```

#### Erlaubte Feldwerte
* `cardType`: `"trait"`, `"age"`, `"catastrophe"`
* `colors`: nicht-leeres Array aus `"blue"`, `"green"`, `"red"`, `"purple"`, `"colorless"`
* `subtypes`: Array aus `"dominant"`, `"action"`, `"play_when"`, `"drop_of_life"`, `"persistent"`, `"gene_pool"`, `"catastrophe"`, `"worlds_end"`, `"effectless"`, `"requirement"`
* `points`: Ganzzahl (auch negativ, z. B. `-2`), `"variable"` (z. B. *Swarm*, *Kidney*, *Altruistic*) oder `null` (bei Ages/Katastrophen)
* `copies`: Ganzzahl `>= 1` (Standard `1`)

---

## 4. Anleitung: Alternative Kartendesigns oder Backups einspielen

1. **Aktuellen Stand sichern:** Im Web-Admin-Dashboard unter `/api/v2/admin/doomlings` (oder App-Admin `/admin/doomlings` bzw. `GET /api/v2/admin-api/doomlings/pack/export`) die aktuelle ZIP-Datei herunterladen.
2. **Entpacken & anpassen:**
   * Für alternative Designs einfach die jeweiligen Bilddateien unter `cards/<cardKey>.<ext>` ersetzen (Dateiname exakt beibehalten; bei Formatwechsel z. B. `.png` → `.webp` das `image`-Feld in `cards.json` entsprechend anpassen).
   * Für Übersetzungs-Korrekturen die Felder `de.name` / `de.text` / `finalCatastrophe.de` in `cards.json` bearbeiten. `cardKey` darf **nicht** umbenannt werden, da die Regel-Engine und bestehende Partien auf diesen Schlüsseln basieren.
3. **Neu packen & hochladen:** Inhalt wieder als `.zip` packen und über `/api/v2/admin/doomlings` (oder `POST /api/v2/admin-api/doomlings/pack/import`) hochladen.
4. **Atomarer Tausch & Remote-Cache-Invalidierung:**
   * Der Server validiert alle Dateien in einem temporären Staging-Ordner. Bei Fehlern bleibt der aktive Bestand unverändert.
   * Nach erfolgreichem Import werden die Dateien atomar ausgetauscht, der Thumbnail-Cache geleert und **`DoomlingsPackMeta.cacheGeneration` automatisch erhöht**.
   * Jede Beyond-App erkennt beim nächsten Öffnen von Doomlings die höhere `cacheGeneration`, löscht ihren gesamten lokalen Karten- & Bild-Cache und lädt die neuen Designs frisch nach.
   * Unabhängig vom Upload können Admins den Client-Cache jederzeit manuell über **„👑 Client-Caches leeren“** (`POST /api/v2/admin-api/doomlings/pack/invalidate-cache`) zum Löschen markieren.
