<div class="page-header">
    <div>
        <h1>{{displayName}}</h1>
        <div class="subtitle">{{email}} · Alle gespeicherten Details (ohne Secrets/Hashes)</div>
    </div>
    <a href="/api/v2/admin/users" class="btn">← Zurück</a>
</div>

<div class="detail-grid">
    <div class="card">
        <h2 style="font-size:1.1rem;margin-bottom:1rem;">Profil</h2>
        <table>{{profileRows}}</table>
    </div>
    <div class="card">
        <h2 style="font-size:1.1rem;margin-bottom:1rem;">Aktivität</h2>
        <table>{{activityRows}}</table>
    </div>
</div>

<div class="detail-grid" style="margin-top:1.5rem;">
    <div class="card">
        <h2 style="font-size:1.1rem;margin-bottom:1rem;">Einstellungen &amp; Sichtbarkeit</h2>
        <table>{{preferenceRows}}</table>
    </div>
    <div class="card">
        <h2 style="font-size:1.1rem;margin-bottom:1rem;">Social-Media-Handles</h2>
        <table>{{socialRows}}</table>
        <h2 style="font-size:1.1rem;margin:1.25rem 0 1rem;">Kontaktinformationen</h2>
        <table>{{contactRows}}</table>
    </div>
</div>

<div class="card mt-2">
    <h2 style="font-size:1.1rem;margin-bottom:1rem;">Verknüpfte Spiele-Accounts</h2>
    <table>
        <thead>
            <tr>
                <th>Spiel</th>
                <th>Account-ID</th>
                <th>Anzeigename</th>
                <th>Zuletzt synchronisiert</th>
                <th>Erstellt am</th>
            </tr>
        </thead>
        <tbody>
            {{gameRows}}
        </tbody>
    </table>
</div>

<div class="card mt-2">
    <h2 style="font-size:1.1rem;">Tokens &amp; Push-Subscriptions</h2>
    <p style="color:#888;font-size:0.85rem;">
        Es werden ausschließlich Metadaten angezeigt. Tokenwerte, Hashes, Push-Endpunkte und Push-Schlüssel werden nie ausgeliefert.
        Pro Typ sind maximal 50 Einträge sichtbar.
    </p>
</div>

{{tokenSections}}
