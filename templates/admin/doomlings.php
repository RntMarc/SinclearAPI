<div class="page-header">
    <div>
        <h1>🃏 Doomlings – Kartenpaket &amp; Cache</h1>
        <p class="subtitle">Verwaltung der lokal gespeicherten Kartenbilder (außerhalb von Git), ZIP-Backup/-Import und Remote-Cache-Invalidierung.</p>
    </div>
    <div class="header-actions">
        <a href="/api/v2/admin/doomlings/pack/export" class="btn btn-primary">⬇ Alle Karten als ZIP laden</a>
        <button class="btn btn-danger" onclick="invalidateCache()">👑 Client-Caches leeren</button>
    </div>
</div>

<div class="card-grid mb-2">
    <div class="card stat-card">
        <div class="number">{{cardCount}}</div>
        <div class="label">Karten gesamt ({{traitCount}} Traits · {{ageCount}} Ages · {{catastropheCount}} Katastrophen)</div>
    </div>
    <div class="card stat-card">
        <div class="number">v{{cacheGeneration}}</div>
        <div class="label">Cache-Generation (Remote-Invalidierung)</div>
    </div>
    <div class="card stat-card">
        <div class="number">{{packSizeMb}} MB</div>
        <div class="label">Bildgröße auf Server ({{missingCount}} fehlend)</div>
    </div>
</div>

<div class="card mb-2">
    <h2 style="font-size:1.1rem;margin-bottom:0.75rem;">Paket-Details</h2>
    <table>
        <tr><th style="width:220px;">Pack-ID / Edition</th><td><code>{{packId}}</code> · <strong>{{edition}}</strong> ({{label}})</td></tr>
        <tr><th>Pack-Hash (SHA-256)</th><td><code>{{packHash}}</code></td></tr>
        <tr><th>Letzte Cache-Invalidierung</th><td>{{cacheInvalidatedAt}}</td></tr>
        <tr><th>Letztes Update</th><td>{{updatedAt}}</td></tr>
        <tr><th>Optionale Rückseiten</th><td>{{availableAssets}}</td></tr>
    </table>
</div>

<div class="card mb-2">
    <h2 style="font-size:1.1rem;margin-bottom:0.75rem;">👑 Kartenpaket per ZIP hochladen (Backup / alternatives Design)</h2>
    <p style="color:#aaa;font-size:0.85rem;margin-bottom:1rem;">
        Die ZIP-Datei muss <code>cards.json</code> (optional <code>manifest.json</code>) sowie unter <code>cards/</code> alle referenzierten Bilder im Namensschema
        <code>(trait|age|catastrophe)-&lt;kebab-slug&gt;.(png|webp|jpg)</code> enthalten. Optionale Rückseiten liegen unter <code>assets/back-trait.png</code> und <code>assets/back-age.png</code>.
        Nach erfolgreichem Import wird automatisch die <strong>Cache-Generation erhöht</strong>, sodass alle Beyond-Apps ihren lokalen Karten-Cache verwerfen und neu laden.
    </p>
    <form id="zipUploadForm" onsubmit="uploadZip(event)">
        <div class="form-group">
            <label for="zipFile">ZIP-Datei auswählen (.zip, max. 180 MB entpackt)</label>
            <input type="file" id="zipFile" name="file" accept=".zip,application/zip" required />
        </div>
        <button type="submit" id="uploadBtn" class="btn btn-success">⬆ ZIP validieren &amp; importieren</button>
    </form>
</div>

<script>
async function uploadZip(event) {
    event.preventDefault();
    const input = document.getElementById('zipFile');
    if (!input.files || !input.files.length) return;
    const btn = document.getElementById('uploadBtn');
    btn.disabled = true;
    btn.textContent = 'Importiere…';
    try {
        const fd = new FormData();
        fd.append('file', input.files[0]);
        const res = await fetch('/api/v2/admin/doomlings/pack/import', { method: 'POST', body: fd });
        const json = await res.json();
        if (!res.ok) {
            showToast('Import fehlgeschlagen: ' + (json.error || res.status), 'error');
        } else {
            showToast('Kartenpaket importiert (' + json.data.importedCards + ' Karten, Cache v' + json.data.meta.cacheGeneration + ')');
            setTimeout(() => window.location.reload(), 900);
        }
    } catch (e) {
        showToast('Fehler beim Hochladen: ' + e.message, 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = '⬆ ZIP validieren & importieren';
    }
}

async function invalidateCache() {
    if (!confirm('Alle Beyond-Apps anweisen, ihren lokalen Doomlings-Karten-Cache beim nächsten Öffnen zu leeren?')) return;
    try {
        const res = await fetch('/api/v2/admin/doomlings/pack/invalidate-cache', { method: 'POST' });
        const json = await res.json();
        if (!res.ok) {
            showToast('Fehler: ' + (json.error || res.status), 'error');
        } else {
            showToast('Remote-Cache-Invalidierung ausgelöst (neue Generation: v' + json.data.cacheGeneration + ')');
            setTimeout(() => window.location.reload(), 800);
        }
    } catch (e) {
        showToast('Fehler: ' + e.message, 'error');
    }
}
</script>
