<div class="page-header">
    <div>
        <h1>Nutzerverwaltung</h1>
        <div class="subtitle">{{total}} registrierte Benutzer · Nutzer anlegen und gespeicherte Details einsehen</div>
    </div>
    <button class="btn btn-primary" onclick="showCreateForm()">+ Neuer Nutzer</button>
</div>

<!-- Erstellformular -->
<div id="createForm" class="card" style="display:none;margin-bottom:1rem;">
    <h2 style="font-size:1.1rem;margin-bottom:1rem;color:#aaa;">Neuen Nutzer anlegen</h2>
    <form id="newUserForm" onsubmit="submitCreate(event)">
        <div class="form-row">
            <div class="form-group">
                <label for="newEmail">E-Mail *</label>
                <input type="email" id="newEmail" name="email" placeholder="z. B. max@example.com" required maxlength="191">
            </div>
            <div class="form-group">
                <label for="newDiscordId">Discord-ID (optional)</label>
                <input type="text" id="newDiscordId" name="discordId" placeholder="z. B. 123456789012345678" inputmode="numeric" pattern="\d{17,20}" maxlength="20">
            </div>
        </div>
        <div style="color:#888;font-size:0.85rem;margin-bottom:1rem;">
            Der Anzeigename wird zunächst aus der E-Mail-Adresse abgeleitet und kann beim ersten Login im Onboarding angepasst werden.
        </div>
        <div class="flex" style="gap:0.5rem;">
            <button type="submit" class="btn btn-success">Nutzer anlegen</button>
            <button type="button" class="btn" onclick="hideCreateForm()">Abbrechen</button>
        </div>
    </form>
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
    Bearbeiten und Sperren bestehender Nutzer folgen in einer späteren Ausbaustufe.
</div>

<script>
    const userErrorMessages = {
        email_required: 'Bitte eine E-Mail-Adresse angeben.',
        invalid_email: 'Bitte eine gültige E-Mail-Adresse angeben.',
        email_already_exists: 'Diese E-Mail-Adresse ist bereits vergeben.',
        invalid_discord_id: 'Die Discord-ID muss aus 17 bis 20 Ziffern bestehen.',
        discord_id_already_exists: 'Diese Discord-ID ist bereits verknüpft.',
    };

    function showCreateForm() {
        document.getElementById('createForm').style.display = 'block';
        document.getElementById('newEmail').focus();
    }

    function hideCreateForm() {
        document.getElementById('createForm').style.display = 'none';
        document.getElementById('newUserForm').reset();
    }

    async function submitCreate(event) {
        event.preventDefault();
        const form = document.getElementById('newUserForm');
        const email = form.email.value.trim();
        const discordId = form.discordId.value.trim();

        if (!email) {
            showToast(userErrorMessages.email_required, 'error');
            return;
        }
        if (discordId && !/^\d{17,20}$/.test(discordId)) {
            showToast(userErrorMessages.invalid_discord_id, 'error');
            return;
        }

        const data = { email };
        if (discordId) {
            data.discordId = discordId;
        }

        try {
            const res = await fetch('/api/v2/admin/users', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(data),
            });
            if (res.status === 401 || res.status === 403) {
                window.location.href = '/api/v2/admin/login';
                return;
            }
            if (res.ok) {
                const payload = await res.json();
                showToast('Nutzer angelegt');
                const createdId = payload.data && payload.data.id;
                setTimeout(() => {
                    if (createdId) {
                        window.location.href = '/api/v2/admin/users/' + encodeURIComponent(createdId);
                    } else {
                        window.location.reload();
                    }
                }, 400);
            } else {
                const err = await res.json();
                const msg = userErrorMessages[err.error] || ('Fehler: ' + (err.error || 'unbekannt'));
                showToast(msg, 'error');
            }
        } catch (e) {
            showToast('Fehler beim Anlegen', 'error');
        }
    }
</script>
