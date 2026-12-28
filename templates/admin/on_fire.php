<div class="page-header">
    <div>
        <h1>On Fire</h1>
        <div class="subtitle">Interaktions-Regeln, Stufenschwellen (1–10) und Aktivitätsfenster verwalten</div>
    </div>
</div>

<div class="card">
    <h2 style="font-size:1.1rem;margin-bottom:1rem;color:#aaa;">Globale Einstellungen</h2>
    <form id="onFireConfigForm" onsubmit="saveOnFireConfig(event)">
        <div class="form-group">
            <label>
                <input type="checkbox" id="cfgEnabled" style="width:auto;" {{cfgEnabledChecked}}>
                On-Fire-Feature global aktiv
            </label>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label for="cfgMode">Aktivitätsfenster</label>
                <select id="cfgMode">
                    <option value="end_of_next_day" {{modeEndSelected}}>Bis Ende des Folgetags (mind. 24 h)</option>
                    <option value="rolling_24h" {{modeRollingSelected}}>Rollierende 24 Stunden</option>
                </select>
            </div>
            <div class="form-group">
                <label for="cfgTimezone">Fallback-Zeitzone (IANA)</label>
                <input type="text" id="cfgTimezone" value="{{cfgTimezone}}" required>
            </div>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label for="cfgRetention">Event-Aufbewahrung (Tage)</label>
                <input type="number" id="cfgRetention" min="1" max="365" value="{{cfgRetention}}" required>
            </div>
        </div>
        <div class="form-group">
            <label>Stufenschwellen (Punkte für Stufe 1 bis 10, streng aufsteigend)</label>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(88px,1fr));gap:0.5rem;">
                {{thresholdInputs}}
            </div>
        </div>
        <button type="submit" class="btn btn-primary">Einstellungen speichern</button>
    </form>
</div>

<div class="card mt-2" style="margin-top:1.5rem;">
    <h2 style="font-size:1.1rem;margin-bottom:1rem;color:#aaa;">Interaktions-Regeln</h2>
    <div style="overflow-x:auto;">
        <table>
            <thead>
                <tr>
                    <th>Aktion</th>
                    <th>Kategorie</th>
                    <th>Aktiv</th>
                    <th>Punkte</th>
                    <th>Tageslimit (0 = ∞)</th>
                    <th>Scope</th>
                    <th>Cooldown (Sek.)</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                {{ruleRows}}
            </tbody>
        </table>
    </div>
</div>

<div class="card mt-2" style="margin-top:1.5rem;">
    <h2 style="font-size:1.1rem;margin-bottom:1rem;color:#aaa;">Gerade On Fire (Top 20)</h2>
    <div style="overflow-x:auto;">
        <table>
            <thead>
                <tr>
                    <th>Nutzer</th>
                    <th>Stufe</th>
                    <th>Punkte (Aktiv-Tag)</th>
                    <th>Aktiv bis (UTC)</th>
                </tr>
            </thead>
            <tbody>
                {{activeUserRows}}
            </tbody>
        </table>
    </div>
</div>

<script>
    async function saveOnFireConfig(e) {
        e.preventDefault();
        const thresholds = [];
        for (let i = 1; i <= 10; i++) {
            thresholds.push(Number(document.getElementById('cfgThreshold' + i).value));
        }

        const payload = {
            enabled: document.getElementById('cfgEnabled').checked,
            minActiveMode: document.getElementById('cfgMode').value,
            defaultTimezone: document.getElementById('cfgTimezone').value.trim(),
            eventRetentionDays: Number(document.getElementById('cfgRetention').value),
            levelThresholds: thresholds,
        };

        try {
            const res = await fetch('/api/v2/admin/on-fire/config', {
                method: 'PUT',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload),
            });
            const data = await res.json();
            if (!res.ok) {
                showToast(data.error || 'Fehler beim Speichern', 'error');
                return;
            }
            showToast('Einstellungen gespeichert', 'success');
        } catch (err) {
            showToast('Netzwerkfehler', 'error');
        }
    }

    async function saveOnFireRule(actionKey) {
        const row = document.querySelector('tr[data-action="' + CSS.escape(actionKey) + '"]');
        if (!row) return;

        const payload = {
            enabled: row.querySelector('.rule-enabled').checked,
            points: Number(row.querySelector('.rule-points').value),
            dailyMaxCount: Number(row.querySelector('.rule-max').value),
            scope: row.querySelector('.rule-scope').value,
            cooldownSeconds: Number(row.querySelector('.rule-cooldown').value),
        };

        try {
            const res = await fetch('/api/v2/admin/on-fire/rules/' + encodeURIComponent(actionKey), {
                method: 'PUT',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload),
            });
            const data = await res.json();
            if (!res.ok) {
                showToast(data.error || 'Fehler beim Speichern', 'error');
                return;
            }
            showToast('Regel gespeichert: ' + actionKey, 'success');
        } catch (err) {
            showToast('Netzwerkfehler', 'error');
        }
    }
</script>
