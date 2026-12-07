<div class="page-header">
    <div>
        <h1>Nutzerverwaltung</h1>
        <div class="subtitle">{{total}} registrierte Benutzer · Nur-Lese-Zugriff inkl. aller gespeicherten Details</div>
    </div>
</div>

<div class="card">
    <form method="get" action="/api/v2/admin/users" class="flex" style="gap:0.5rem;align-items:flex-end;flex-wrap:wrap;">
        <div class="form-group" style="margin:0;flex:1;min-width:220px;">
            <label for="userSearch">Suche (Name oder E-Mail)</label>
            <input type="text" id="userSearch" name="q" value="{{searchQuery}}" placeholder="z. B. max oder max@example.com">
        </div>
        <button type="submit" class="btn btn-primary">Suchen</button>
        <a href="/api/v2/admin/users" class="btn">Zurücksetzen</a>
    </form>
</div>

<div class="card mt-2">
    <table>
        <thead>
            <tr>
                <th>ID</th>
                <th>E-Mail</th>
                <th>Anzeigename</th>
                <th>Rolle</th>
                <th>Erstellt am</th>
                <th>Zuletzt aktiv</th>
                <th>Aktionen</th>
            </tr>
        </thead>
        <tbody>
            {{rows}}
        </tbody>
    </table>
    {{pagination}}
</div>

<div class="card mt-2" style="padding:1rem;text-align:center;color:#888;font-size:0.85rem;">
    Bearbeiten, Sperren und Einladungen folgen in einer späteren Ausbaustufe. Aktuell ist die Nutzerverwaltung bewusst nur lesend.
</div>
