#!/bin/bash

# ⚙️  KONFIGURATION (hier anpassen)
SERVER="mmrtk@mmrtk.lima-ssh.de"
SSH_KEY="$HOME/.ssh/id_ed25519"    # Pfad zu deinem privaten SSH-Key
TARGET_DIR="sinclear.de/api"   # Zielverzeichnis auf dem Server

# Arcade-Spiele werden lokal gebaut (der Server hat kein Go) und nach dem
# git pull per scp in das jeweilige Spielverzeichnis hochgeladen.
# Format je Eintrag: "<slug>:<wasm-datei>"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ARCADE_GAMES=(
    "rocket-boost:rocket.wasm"
    "gridflow:gridflow.wasm"
    "pathfinder:pathfinder.wasm"
)

# 🎨 Farben
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
BOLD='\033[1m'
NC='\033[0m' # No Color

# 📋 Hilfsfunktionen für die Ausgabe
print_header() {
    echo -e "${BOLD}${BLUE}========================================${NC}"
    echo -e "${BOLD}${BLUE}     🚀 Server Deployment Skript         ${NC}"
    echo -e "${BOLD}${BLUE}========================================${NC}"
    echo ""
}

print_step() {
    echo -e "${BLUE}${BOLD}→${NC} ${BLUE}$1${NC}"
}

print_info() {
    echo -e "${BOLD}ℹ️${NC} $1"
}

print_success() {
    echo -e "${GREEN}✓${NC} $1"
}

print_warning() {
    echo -e "${YELLOW}⚠${NC} $1"
}

print_error() {
    echo -e "${RED}✗${NC} $1"
}

handle_error() {
    print_error "$1"
    exit 1
}

# 🔐 SSH-Multiplexing (ControlMaster): Eine einzige authentifizierte Verbindung
# für alle ssh-/scp-Aufrufe dieses Laufs. Das Passwort für den lokalen SSH-Key
# wird ohne laufenden ssh-agent höchstens einmal abgefragt; es werden keine
# Secrets gespeichert (nur ein Unix-Socket im 0700-Temp-Verzeichnis).
CONTROL_DIR=""
CONTROL_PATH=""
DEPLOY_LOG=""

cleanup() {
    if [ -n "$CONTROL_PATH" ]; then
        ssh -O exit -o "ControlPath=$CONTROL_PATH" -o LogLevel=QUIET "$SERVER" >/dev/null 2>&1 || true
    fi
    if [ -n "$CONTROL_DIR" ] && [ -d "$CONTROL_DIR" ]; then
        rm -rf "$CONTROL_DIR"
    fi
    if [ -n "$DEPLOY_LOG" ] && [ -f "$DEPLOY_LOG" ]; then
        rm -f "$DEPLOY_LOG"
    fi
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# 🖥️  Header anzeigen
print_header

CONTROL_DIR=$(mktemp -d) || handle_error "Konnte kein temporäres Verzeichnis für den SSH-Socket anlegen."
chmod 700 "$CONTROL_DIR"
# %C hasht Zielhost/-port/-user, damit der Socket-Pfad unter dem OS-Limit bleibt.
CONTROL_PATH="$CONTROL_DIR/ssh-%C"
SSH_OPTS=(
    -i "$SSH_KEY"
    -o StrictHostKeyChecking=no
    -o LogLevel=QUIET
    -o ControlMaster=auto
    -o "ControlPath=$CONTROL_PATH"
    -o ControlPersist=10m
)

# 1️⃣  Schritt 1: SSH-Verbindung testen (mit LogLevel=QUIET, um Willkommensnachricht zu unterdrücken)
print_step "1/8: Verbinde mit Server ($SERVER)..."
# Kein BatchMode: Ein passwortgeschützter Key soll nach der Passphrase fragen dürfen.
if ! ssh "${SSH_OPTS[@]}" -o ConnectTimeout=15 "$SERVER" "echo SSH_OK" >/dev/null; then
    handle_error "SSH-Verbindung fehlgeschlagen! Überprüfe Server, Benutzer und SSH-Key."
fi
print_success "SSH-Verbindung erfolgreich"

# 2️⃣  Arcade-WASM lokal bauen (Go wird nur auf dem Entwicklungsrechner benötigt)
print_step "2/8: Baue Arcade-WASM lokal..."
for ENTRY in "${ARCADE_GAMES[@]}"; do
    GAME_SLUG="${ENTRY%%:*}"
    BUILD_SCRIPT="$SCRIPT_DIR/arcade-src/$GAME_SLUG/build.sh"
    if [ ! -x "$BUILD_SCRIPT" ]; then
        handle_error "Arcade-Build-Skript nicht gefunden: $BUILD_SCRIPT"
    fi
    print_info "Baue Arcade-Spiel: $GAME_SLUG"
    if ! "$BUILD_SCRIPT"; then
        handle_error "Arcade-Build fehlgeschlagen für $GAME_SLUG (Go >= 1.24 installiert?)"
    fi
done
print_success "Alle Arcade-WASM-Builds erfolgreich"

# Der Server zieht main; lokale, uncommittete Arcade-Quellen würden ein WASM
# erzeugen, das nicht zum deployten Commit passt.
if command -v git >/dev/null 2>&1 && git -C "$SCRIPT_DIR" rev-parse --git-dir >/dev/null 2>&1; then
    if [ -n "$(git -C "$SCRIPT_DIR" status --porcelain -- arcade-src)" ]; then
        print_warning "Arcade-Quellen haben uncommittete Änderungen – WASM passt evtl. nicht zum deployten Commit."
    fi
fi

# 3️⃣  Alle Befehle in EINER SSH-Sitzung ausführen (vermeidet wiederholte Willkommensnachrichten)
print_step "3/8: Prüfe Branch (main) und starte git pull..."
print_step "4/8: Führe composer install (mit Dev-Dependencies) aus..."
print_step "5/8: Führe PHPUnit-Tests aus..."
print_step "6/8: Führe composer install --no-dev aus (Bereinigung)..."
print_step "7/8: Lade Arcade-Build auf den Server..."
print_step "8/8: Synchronisiere optionales Doomlings-Kartenpaket..."
print_info "Hinweis: Ist der SSH-Key auf dem Server passwortgeschützt, wirst du hier nach der Passphrase gefragt."

# TTY erzwingen (-t), damit Passphrase-Abfragen (z. B. beim 'git pull' auf dem Server)
# im Terminal sichtbar sind und das Skript auf die Eingabe wartet. Die Ausgabe wird
# gleichzeitig live angezeigt und in eine Logdatei geschrieben, um sie danach auszuwerten.
DEPLOY_LOG=$(mktemp)
ssh -t "${SSH_OPTS[@]}" "$SERVER" "
    # Wechsle in das Verzeichnis
    cd $TARGET_DIR || { echo 'ERROR: Verzeichniswechsel fehlgeschlagen'; exit 1; }

    # Sicherstellen, dass main-Branch verwendet wird
    echo '---BRANCH_CHECK---'
    CURRENT_BRANCH=\$(git rev-parse --abbrev-ref HEAD 2>/dev/null)
    if [ \"\$CURRENT_BRANCH\" != \"main\" ]; then
        echo \"WARN: Aktueller Branch ist '\$CURRENT_BRANCH' – Wechsle zu main...\"
        git -c color.ui=never checkout main 2>&1
        if [ \$? -ne 0 ]; then
            echo 'ERROR: Branch-Wechsel zu main fehlgeschlagen'
            exit 1
        fi
    fi
    echo '---BRANCH_OK---'

    # git pull (GIT_TERMINAL_PROMPT=1 stellt sicher, dass nach der Passphrase gefragt werden darf)
    echo '---GIT_START---'
    GIT_TERMINAL_PROMPT=1 git -c color.ui=never pull home main 2>&1
    GIT_EXIT=\$?
    echo '---GIT_END---'
    if [ \$GIT_EXIT -ne 0 ]; then
        echo 'ERROR: git pull fehlgeschlagen'
        exit 1
    fi

    # Veraltete Runtime-Caches verwerfen. Der PHP-DI-Container wird nach
    # var/cache kompiliert und kann nach Code-Änderungen veralten; der
    # FCM-OAuth-Token-Dateicache könnte aus der Zeit vor einer Key-Rotation
    # stammen (er ist zusätzlich an einen Zugangsdaten-Fingerprint gebunden).
    rm -f var/cache/CompiledContainer.php var/cache/fcm-token.json
    echo '---CACHE_CLEARED---'

    # Deployten Commit auslesen (ID + Commit-Message)
    echo '---COMMIT_START---'
    git log -1 --format='%h|%s'
    echo '---COMMIT_END---'

    # composer install mit Dev-Dependencies (für Tests)
    echo '---COMPOSER_START---'
    composer dump-autoload --no-ansi
    composer install --no-interaction --no-ansi --prefer-dist --optimize-autoloader 2>&1
    COMPOSER_EXIT=\$?
    echo '---COMPOSER_END---'
    if [ \$COMPOSER_EXIT -ne 0 ]; then
        echo 'ERROR: composer install fehlgeschlagen'
        exit 1
    fi

    # PHPUnit-Tests ausführen
    echo '---TEST_START---'
    php bin/reset-test-db.php 2>&1
    vendor/bin/phpunit --colors=never 2>&1
    TEST_EXIT=\$?
    echo \"---TEST_EXIT:\$TEST_EXIT---\"
    echo '---TEST_END---'

    # Bereinigung: ohne Dev-Dependencies installieren
    echo '---CLEAN_START---'
    composer install --no-dev --no-interaction --no-ansi --prefer-dist --optimize-autoloader 2>&1
    CLEAN_EXIT=\$?
    echo '---CLEAN_END---'
    if [ \$CLEAN_EXIT -ne 0 ]; then
        echo 'ERROR: composer install --no-dev fehlgeschlagen'
        exit 1
    fi

    exit \$TEST_EXIT
" 2>&1 | tee "$DEPLOY_LOG"

# Exit-Code des SSH-Prozesses (nicht der von tee) übernehmen
SSH_EXIT=${PIPESTATUS[0]}
SSH_OUTPUT=$(cat "$DEPLOY_LOG")
rm -f "$DEPLOY_LOG"
DEPLOY_LOG=""

# 🔍 Verarbeite den Output
IN_GIT=0
IN_COMMIT=0
IN_COMPOSER=0
IN_TEST=0
IN_CLEAN=0
IN_BRANCH=0
HAS_ERRORS=0
TEST_EXIT_CODE=""

while IFS= read -r line; do
    # Durch das erzwungene TTY (-t) enden Zeilen auf \r\n – Windows-Zeilenende entfernen
    line="${line%$'\r'}"

    # Schritt-Trenner
    if [[ "$line" == "---BRANCH_CHECK---" ]]; then
        IN_BRANCH=1
        IN_GIT=0
        IN_COMMIT=0
        IN_COMPOSER=0
        IN_TEST=0
        IN_CLEAN=0
        continue
    elif [[ "$line" == "---BRANCH_OK---" ]]; then
        IN_BRANCH=0
        continue
    elif [[ "$line" == "---GIT_START---" ]]; then
        IN_GIT=1
        IN_COMMIT=0
        IN_COMPOSER=0
        IN_TEST=0
        IN_CLEAN=0
        continue
    elif [[ "$line" == "---GIT_END---" ]]; then
        IN_GIT=0
        continue
    elif [[ "$line" == "---COMMIT_START---" ]]; then
        IN_COMMIT=1
        IN_GIT=0
        IN_COMPOSER=0
        IN_TEST=0
        IN_CLEAN=0
        continue
    elif [[ "$line" == "---COMMIT_END---" ]]; then
        IN_COMMIT=0
        continue
    elif [[ "$line" == "---COMPOSER_START---" ]]; then
        IN_COMPOSER=1
        IN_GIT=0
        IN_COMMIT=0
        IN_TEST=0
        IN_CLEAN=0
        continue
    elif [[ "$line" == "---COMPOSER_END---" ]]; then
        IN_COMPOSER=0
        continue
    elif [[ "$line" == "---TEST_START---" ]]; then
        IN_TEST=1
        IN_GIT=0
        IN_COMMIT=0
        IN_COMPOSER=0
        IN_CLEAN=0
        continue
    elif [[ "$line" == "---TEST_EXIT:"* ]]; then
        TEST_EXIT_CODE="${line#---TEST_EXIT:}"
        TEST_EXIT_CODE="${TEST_EXIT_CODE%---}"
        continue
    elif [[ "$line" == "---TEST_END---" ]]; then
        IN_TEST=0
        continue
    elif [[ "$line" == "---CLEAN_START---" ]]; then
        IN_CLEAN=1
        IN_GIT=0
        IN_COMMIT=0
        IN_COMPOSER=0
        IN_TEST=0
        continue
    elif [[ "$line" == "---CLEAN_END---" ]]; then
        IN_CLEAN=0
        continue
    fi

    # Branch-Check-Ausgabe
    if [ $IN_BRANCH -eq 1 ]; then
        if [[ "$line" == *"WARN:"* ]]; then
            print_warning "${line#WARN: }"
        fi
        continue
    fi

    # Testausgabe: immer vollständig anzeigen
    if [ $IN_TEST -eq 1 ]; then
        echo "$line"
        continue
    fi

    # Commit-Info als Info-Text ausgeben
    if [ $IN_COMMIT -eq 1 ]; then
        COMMIT_ID="${line%%|*}"
        COMMIT_MSG="${line#*|}"
        print_info "Deployter Commit: ${BOLD}${COMMIT_ID}${NC} – ${COMMIT_MSG}"
        continue
    fi

    # Fehlerbehandlung (bewusst enge Muster, damit Dateinamen wie
    # "TravelError.php" oder git-Stat-Zeilen nicht als Fehler gelten)
    if [[ "$line" == "ERROR: "* ]]; then
        print_error "${line#"ERROR: "}"
        HAS_ERRORS=1
    elif [[ "$line" =~ ([Ee]rror:|[Ff]atal:|[Ff]atal[[:space:]]error|[Pp]arse[[:space:]]error|[Uu]ncaught|[Ss]tack[[:space:]]trace) ]]; then
        if [ $IN_GIT -eq 1 ]; then
            print_error "[git pull] $line"
        elif [ $IN_COMPOSER -eq 1 ]; then
            print_error "[composer] $line"
        elif [ $IN_CLEAN -eq 1 ]; then
            print_error "[composer --no-dev] $line"
        else
            print_error "$line"
        fi
        HAS_ERRORS=1
    elif [[ "$line" == *"warning:"* ]] || [[ "$line" == *"Warning"* ]] || [[ "$line" == *"WARN"* ]]; then
        if [ $IN_GIT -eq 1 ]; then
            print_warning "[git pull] $line"
        elif [ $IN_COMPOSER -eq 1 ]; then
            print_warning "[composer] $line"
        elif [ $IN_CLEAN -eq 1 ]; then
            print_warning "[composer --no-dev] $line"
        else
            print_warning "$line"
        fi
    fi
done <<< "$SSH_OUTPUT"

# 🧪 Testergebnis auswerten (immer anzeigen)
if [ -n "$TEST_EXIT_CODE" ]; then
    if [ "$TEST_EXIT_CODE" -eq 0 ]; then
        print_success "PHPUnit-Tests erfolgreich (Exit-Code 0)"
    else
        print_error "PHPUnit-Tests fehlgeschlagen (Exit-Code: $TEST_EXIT_CODE)"
        HAS_ERRORS=1
    fi
else
    print_warning "Kein Testergebnis vom Server empfangen"
fi

# 🎮 Arcade-Builds auf den Server übertragen (nur wenn der Deploy sauber war).
# Die WASM-Artefakte sind bewusst nicht im Repo, weil der Server kein Go hat.
if [ $SSH_EXIT -eq 0 ] && [ $HAS_ERRORS -eq 0 ]; then
    UPLOAD_OK=1
    for ENTRY in "${ARCADE_GAMES[@]}"; do
        GAME_SLUG="${ENTRY%%:*}"
        WASM_FILE="${ENTRY#*:}"
        OUT_DIR="$SCRIPT_DIR/public/arcade/$GAME_SLUG"
        FILES=("$WASM_FILE" "wasm_exec.js")
        UPLOAD_PATHS=()

        for FILE in "${FILES[@]}"; do
            if [ ! -f "$OUT_DIR/$FILE" ]; then
                print_error "Arcade-Datei fehlt: $OUT_DIR/$FILE"
                UPLOAD_OK=0
                break
            fi
            UPLOAD_PATHS+=("$OUT_DIR/$FILE")
        done
        if [ $UPLOAD_OK -ne 1 ]; then
            break
        fi

        # Beide Dateien je Spiel in einem Aufruf: wasm_exec.js und Binary gehören zusammen.
        if ! scp "${SSH_OPTS[@]}" \
            "${UPLOAD_PATHS[@]}" "$SERVER:$TARGET_DIR/public/arcade/$GAME_SLUG/"; then
            print_error "Upload des Arcade-Builds fehlgeschlagen ($GAME_SLUG)"
            UPLOAD_OK=0
            break
        fi
        print_success "Arcade-Build hochgeladen: $GAME_SLUG (${FILES[*]})"
    done

    if [ $UPLOAD_OK -ne 1 ]; then
        HAS_ERRORS=1
    fi
fi

# 🃏 Optionales Doomlings-Kartenpaket übertragen (liegt bewusst außerhalb von Git wegen Copyright).
# Fehlt das lokale Paket (z. B. bei Dritten), wird dieser Schritt übersprungen.
if [ $SSH_EXIT -eq 0 ] && [ $HAS_ERRORS -eq 0 ]; then
    DOOMLINGS_LOCAL_DIR="$SCRIPT_DIR/var/doomlings/pack"
    if [ -f "$DOOMLINGS_LOCAL_DIR/cards.json" ] && [ -f "$DOOMLINGS_LOCAL_DIR/manifest.json" ]; then
        LOCAL_PACK_HASH=$(grep -o '"packHash"[[:space:]]*:[[:space:]]*"[^"]*"' "$DOOMLINGS_LOCAL_DIR/manifest.json" | head -n1 | sed 's/.*"\([^"]*\)"$/\1/')
        REMOTE_PACK_HASH=$(ssh "${SSH_OPTS[@]}" "$SERVER" "grep -o '\"packHash\"[[:space:]]*:[[:space:]]*\"[^\"]*\"' $TARGET_DIR/var/doomlings/pack/manifest.json 2>/dev/null | head -n1 | sed 's/.*\"\([^\"]*\)\"\$/\1/'" 2>/dev/null || true)

        if [ -n "$LOCAL_PACK_HASH" ] && [ "$LOCAL_PACK_HASH" = "$REMOTE_PACK_HASH" ]; then
            print_info "Doomlings-Kartenpaket unverändert (${LOCAL_PACK_HASH:0:12}) – kein Upload nötig"
        else
            print_info "Übertrage Doomlings-Kartenpaket auf den Server..."
            DOOMLINGS_TAR=$(mktemp /tmp/doomlings-pack-XXXXXX.tar.gz)
            if tar -czf "$DOOMLINGS_TAR" -C "$DOOMLINGS_LOCAL_DIR" . \
                && ssh "${SSH_OPTS[@]}" "$SERVER" "mkdir -p $TARGET_DIR/var/doomlings" \
                && scp "${SSH_OPTS[@]}" "$DOOMLINGS_TAR" "$SERVER:$TARGET_DIR/var/doomlings/pack-upload.tar.gz" \
                && ssh "${SSH_OPTS[@]}" "$SERVER" "
                    cd $TARGET_DIR && \
                    rm -rf var/doomlings/pack-staging && \
                    mkdir -p var/doomlings/pack-staging && \
                    tar -xzf var/doomlings/pack-upload.tar.gz -C var/doomlings/pack-staging && \
                    rm -f var/doomlings/pack-upload.tar.gz && \
                    rm -rf var/doomlings/pack-old && \
                    if [ -d var/doomlings/pack ]; then mv var/doomlings/pack var/doomlings/pack-old; fi && \
                    mv var/doomlings/pack-staging var/doomlings/pack && \
                    rm -rf var/doomlings/pack-old && \
                    php bin/sync-doomlings-pack.php
                "; then
                print_success "Doomlings-Kartenpaket übertragen & synchronisiert"
            else
                print_error "Upload/Sync des Doomlings-Kartenpakets fehlgeschlagen"
                HAS_ERRORS=1
            fi
            rm -f "$DOOMLINGS_TAR"
        fi
    else
        print_info "Kein lokales Doomlings-Kartenpaket unter var/doomlings/pack/ – übersprungen"
    fi
fi

# ✅ Erfolgsmeldungen (nur wenn keine Fehler aufgetreten sind)
if [ $HAS_ERRORS -eq 0 ]; then
    print_success "Branch-Check (main) erfolgreich"
    print_success "'git pull home main' erfolgreich"
    print_success "'composer install' (mit Dev-Dependencies) erfolgreich"
    print_success "'composer install --no-dev' erfolgreich"
fi

# ❌ Fehlerbehandlung
if [ $SSH_EXIT -ne 0 ] || [ $HAS_ERRORS -ne 0 ]; then
    handle_error "Ein oder mehrere Befehle sind fehlgeschlagen"
fi

# 🎉 Abschluss
echo ""
echo -e "${BOLD}${BLUE}========================================${NC}"
echo -e "${BOLD}${GREEN}   ✓ Alle Schritte erfolgreich!        ${NC}"
echo -e "${BOLD}${BLUE}========================================${NC}"
