# Sinclear Beyond API

Backend-API (v2) für Sinclear Beyond auf Basis von PHP 8.4, Slim 4 und PHP-DI.

## Überblick

- **OpenAPI-Spezifikation:** [`openapi.yaml`](openapi.yaml)
- **Entwicklerdokumentation:** [`docs/`](docs/) (auch dynamisch über den MCP-Server abrufbar, siehe [`MCP.md`](MCP.md))
- **Cron-Jobs:** [`docs/CRON.md`](docs/CRON.md)
- **Agent-Konventionen:** [`AGENTS.md`](AGENTS.md)

## Voraussetzungen

- **Lokal (Entwicklung):** PHP `^8.4.1`, Composer, Go `>= 1.24` (für die lokalen Arcade-WASM-Builds in `arcade-src/`).
- **Lokal ohne Datenbank:** Datenbankabhängige Integrationstests laufen erst auf dem Server über `update.sh`. Lokal sind statische Prüfungen (`php -l`, `vendor/bin/phpstan`) sowie DB-freie Unit-Tests vorgesehen.

## Deployment / Remote-Updates

Updates auf dem Remote-Server werden über [`update.sh`](update.sh) ausgeführt:

```bash
./update.sh
```

*(Falls das Skript nicht ausführbar ist: `bash update.sh`.)*

Das Skript führt in einem Ablauf folgende Schritte aus:
1. Prüft die SSH-Verbindung zum konfigurierten Server (`SERVER`, `SSH_KEY`, `TARGET_DIR` am Anfang von `update.sh`).
2. Baut alle konfigurierten Arcade-Spiele lokal zu WASM (`arcade-src/<slug>/build.sh`).
3. Prüft auf dem Server den `main`-Branch und führt `git pull home main` aus.
4. Löscht veraltete Runtime-Caches (`var/cache/CompiledContainer.php`, `var/cache/fcm-token.json`).
5. Führt `composer install` (mit Dev-Dependencies) und anschließend die PHPUnit-Tests (`bin/reset-test-db.php`, `vendor/bin/phpunit`) aus.
6. Bereinigt die Dependencies mit `composer install --no-dev`.
7. Lädt die lokal gebauten Arcade-WASM-Artefakte per `scp` auf den Server hoch.
8. Synchronisiert optional ein lokal vorhandenes Doomlings-Kartenpaket (`var/doomlings/pack/`, nicht Teil des Git-Repos) per `tar`+`scp` und führt `php bin/sync-doomlings-pack.php` auf dem Server aus (wird übersprungen, falls kein Paket vorhanden ist; Details in [`docs/arcade/games/doomlings-card-pack.md`](docs/arcade/games/doomlings-card-pack.md)).

### SSH-Passphrase nur einmal eingeben

- **Automatisch pro Lauf (`ControlMaster`):** `update.sh` nutzt OpenSSH-Multiplexing (`ControlMaster=auto`, `ControlPersist=10m`) mit einem temporären Unix-Socket (`mktemp -d`, Rechte `0700`, automatisches Cleanup per `trap`). Alle `ssh`- und `scp`-Aufrufe eines Laufs teilen sich dieselbe Verbindung – dein lokaler SSH-Key wird daher selbst ohne `ssh-agent` höchstens **einmal pro Lauf** abgefragt. Es werden keine Passwörter oder entschlüsselten Keys auf der Festplatte gespeichert.
- **Optional über mehrere Läufe hinweg (`ssh-agent` + `AddKeysToAgent` auf dem Dev-PC):** Wenn du die Passphrase auch zwischen mehreren Aufrufen von `update.sh` (oder anderen `ssh`/`scp`/`git`-Befehlen) nicht erneut eingeben möchtest, kannst du auf deinem Entwicklungsrechner den Standard-`ssh-agent` nutzen. Der entschlüsselte Key liegt dabei ausschließlich im RAM und wird nach dem Timeout automatisch wieder entfernt.

  Ergänze dazu in `~/.ssh/config` auf deinem Dev-PC:

  ```sshconfig
  Host mmrtk.lima-ssh.de
      User mmrtk
      IdentityFile ~/.ssh/id_ed25519
      AddKeysToAgent 8h
  ```

  *(Die Dauer ist frei wählbar, z. B. `1h`, `8h` oder `yes` bis zum Logout.)*

  Läuft in deiner Shell noch kein `ssh-agent` (z. B. ohne Desktop-Keyring), kannst du ihn für die Sitzung starten mit:

  ```bash
  eval "$(ssh-agent -s)"
  ```

  Alternativ lässt sich der Key auch manuell zeitbegrenzt laden:

  ```bash
  ssh-add -t 8h ~/.ssh/id_ed25519
  ```

## Weiterführende Dokumentation

- [`docs/CRON.md`](docs/CRON.md) – Geplante Aufgaben (`bin/cron.php`)
- [`docs/database/readme.md`](docs/database/readme.md) – Datenbank-Kaskaden und Löschregeln
- [`docs/arcade/readme.md`](docs/arcade/readme.md) – Arcade-Spiele und WASM-Builds
- [`MCP.md`](MCP.md) – Regeln und Wartung des Dokumentations-MCP-Servers
