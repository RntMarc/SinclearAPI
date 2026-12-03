<div class="page-header">
    <div>
        <h1>Ankündigungen</h1>
        <div class="subtitle">Meldungen für das Dashboard aller Nutzer (nicht löschbar, immer oben)</div>
    </div>
    <button class="btn btn-primary" onclick="showAnnouncementCreateForm()">+ Neue Ankündigung</button>
</div>

<div class="card">
    <table>
        <thead>
            <tr>
                <th>Titel</th>
                <th>Text</th>
                <th>Schweregrad</th>
                <th>Gültigkeit</th>
                <th>Link</th>
                <th>Status</th>
                <th>Geändert</th>
                <th>Aktionen</th>
            </tr>
        </thead>
        <tbody>
            {{rows}}
        </tbody>
    </table>
</div>

<!-- Erstellformular -->
<div id="announcementCreateForm" class="card mt-2" style="display:none;">
    <h2 style="font-size:1.1rem;margin-bottom:1rem;color:#aaa;">Neue Ankündigung anlegen</h2>
    <form id="newAnnouncementForm" onsubmit="submitAnnouncementCreate(event)">
        <div class="form-group">
            <label for="newAnnouncementTitle">Titel *</label>
            <input type="text" id="newAnnouncementTitle" name="title" required maxlength="120">
        </div>
        <div class="form-group">
            <label for="newAnnouncementText">Text *</label>
            <textarea id="newAnnouncementText" name="text" required maxlength="2000" rows="4"
                      placeholder="Kurze Meldung für das Dashboard (max. 2000 Zeichen)"></textarea>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label for="newAnnouncementSeverity">Schweregrad *</label>
                <select id="newAnnouncementSeverity" name="severity" required>
                    <option value="info">Info</option>
                    <option value="warning">Hinweis</option>
                    <option value="critical">Kritisch</option>
                </select>
            </div>
            <div class="form-group">
                <label for="newAnnouncementLinkLabel">Link-Beschriftung</label>
                <input type="text" id="newAnnouncementLinkLabel" name="linkLabel" maxlength="60"
                       placeholder="z. B. Mehr erfahren">
            </div>
        </div>
        <div class="form-group">
            <label for="newAnnouncementLinkUrl">Link (App-Route oder https://…)</label>
            <input type="text" id="newAnnouncementLinkUrl" name="linkUrl" maxlength="500"
                   placeholder="/forum oder https://sinclear.de/…">
        </div>
        <div class="form-row">
            <div class="form-group">
                <label for="newAnnouncementValidFrom">Gültig ab (leer = sofort)</label>
                <input type="datetime-local" id="newAnnouncementValidFrom" name="validFrom">
            </div>
            <div class="form-group">
                <label for="newAnnouncementValidUntil">Gültig bis (leer = unbegrenzt)</label>
                <input type="datetime-local" id="newAnnouncementValidUntil" name="validUntil">
            </div>
        </div>
        <div class="form-group">
            <label>
                <input type="checkbox" id="newAnnouncementIsActive" name="isActive" checked style="width:auto;">
                Aktiv
            </label>
        </div>
        <div class="flex" style="gap:0.5rem;">
            <button type="submit" class="btn btn-success">Erstellen</button>
            <button type="button" class="btn" onclick="hideAnnouncementCreateForm()">Abbrechen</button>
        </div>
    </form>
</div>

<!-- Bearbeitungsformular -->
<div id="announcementEditForm" class="card mt-2" style="display:none;">
    <h2 style="font-size:1.1rem;margin-bottom:1rem;color:#aaa;">Ankündigung bearbeiten</h2>
    <form id="editAnnouncementForm" onsubmit="submitAnnouncementEdit(event)">
        <input type="hidden" id="editAnnouncementId" name="id">
        <div class="form-group">
            <label for="editAnnouncementTitle">Titel *</label>
            <input type="text" id="editAnnouncementTitle" name="title" required maxlength="120">
        </div>
        <div class="form-group">
            <label for="editAnnouncementText">Text *</label>
            <textarea id="editAnnouncementText" name="text" required maxlength="2000" rows="4"></textarea>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label for="editAnnouncementSeverity">Schweregrad *</label>
                <select id="editAnnouncementSeverity" name="severity" required>
                    <option value="info">Info</option>
                    <option value="warning">Hinweis</option>
                    <option value="critical">Kritisch</option>
                </select>
            </div>
            <div class="form-group">
                <label for="editAnnouncementLinkLabel">Link-Beschriftung</label>
                <input type="text" id="editAnnouncementLinkLabel" name="linkLabel" maxlength="60">
            </div>
        </div>
        <div class="form-group">
            <label for="editAnnouncementLinkUrl">Link (App-Route oder https://…)</label>
            <input type="text" id="editAnnouncementLinkUrl" name="linkUrl" maxlength="500">
        </div>
        <div class="form-row">
            <div class="form-group">
                <label for="editAnnouncementValidFrom">Gültig ab</label>
                <input type="datetime-local" id="editAnnouncementValidFrom" name="validFrom">
            </div>
            <div class="form-group">
                <label for="editAnnouncementValidUntil">Gültig bis</label>
                <input type="datetime-local" id="editAnnouncementValidUntil" name="validUntil">
            </div>
        </div>
        <div class="form-group">
            <label>
                <input type="checkbox" id="editAnnouncementIsActive" name="isActive" style="width:auto;">
                Aktiv
            </label>
        </div>
        <div class="flex" style="gap:0.5rem;">
            <button type="submit" class="btn btn-primary">Speichern</button>
            <button type="button" class="btn" onclick="hideAnnouncementEditForm()">Abbrechen</button>
        </div>
    </form>
</div>

<script>
    const announcements = {{announcementsJson}};

    function findAnnouncement(id) {
        return announcements.find(function (item) { return item.id === id; }) || null;
    }

    // RFC 3339 (UTC) -> Wert für <input type="datetime-local"> in der Browser-Zeitzone.
    function toLocalInput(iso) {
        if (!iso) return '';
        const date = new Date(iso);
        if (isNaN(date.getTime())) return '';
        const pad = function (value) { return String(value).padStart(2, '0'); };
        return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate())
            + 'T' + pad(date.getHours()) + ':' + pad(date.getMinutes());
    }

    function showAnnouncementCreateForm() {
        document.getElementById('announcementCreateForm').style.display = 'block';
        document.getElementById('announcementEditForm').style.display = 'none';
        document.getElementById('newAnnouncementTitle').focus();
    }

    function hideAnnouncementCreateForm() {
        document.getElementById('announcementCreateForm').style.display = 'none';
        document.getElementById('newAnnouncementForm').reset();
    }

    function hideAnnouncementEditForm() {
        document.getElementById('announcementEditForm').style.display = 'none';
        document.getElementById('editAnnouncementForm').reset();
    }

    function editAnnouncement(id) {
        const announcement = findAnnouncement(id);
        if (!announcement) { showToast('Ankündigung nicht gefunden.', 'error'); return; }

        document.getElementById('announcementCreateForm').style.display = 'none';
        document.getElementById('announcementEditForm').style.display = 'block';
        document.getElementById('editAnnouncementId').value = announcement.id;
        document.getElementById('editAnnouncementTitle').value = announcement.title;
        document.getElementById('editAnnouncementText').value = announcement.text;
        document.getElementById('editAnnouncementSeverity').value = announcement.severity;
        document.getElementById('editAnnouncementLinkUrl').value = announcement.linkUrl || '';
        document.getElementById('editAnnouncementLinkLabel').value = announcement.linkLabel || '';
        document.getElementById('editAnnouncementValidFrom').value = toLocalInput(announcement.validFrom);
        document.getElementById('editAnnouncementValidUntil').value = toLocalInput(announcement.validUntil);
        document.getElementById('editAnnouncementIsActive').checked = !!announcement.isActive;
        document.getElementById('editAnnouncementTitle').focus();
    }

    function readAnnouncementForm(form) {
        const field = function (name) { return form.elements.namedItem(name); };
        const toIso = function (value) {
            if (!value) return null;
            const date = new Date(value);
            return isNaN(date.getTime()) ? null : date.toISOString();
        };
        return {
            title: field('title').value.trim(),
            text: field('text').value.trim(),
            severity: field('severity').value,
            linkUrl: field('linkUrl').value.trim() || null,
            linkLabel: field('linkLabel').value.trim() || null,
            isActive: field('isActive').checked,
            validFrom: toIso(field('validFrom').value),
            validUntil: toIso(field('validUntil').value),
        };
    }

    async function submitAnnouncementCreate(event) {
        event.preventDefault();
        const data = readAnnouncementForm(document.getElementById('newAnnouncementForm'));

        if (!data.title) { showToast('Titel ist erforderlich.', 'error'); return; }
        if (!data.text) { showToast('Text ist erforderlich.', 'error'); return; }

        try {
            const res = await fetch('/api/v2/admin/announcements', {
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
                showToast('Ankündigung erstellt');
                setTimeout(() => window.location.reload(), 500);
            } else {
                const err = await res.json();
                showToast('Fehler: ' + (err.error || 'unbekannt'), 'error');
            }
        } catch (e) {
            showToast('Fehler beim Erstellen', 'error');
        }
    }

    async function submitAnnouncementEdit(event) {
        event.preventDefault();
        const form = document.getElementById('editAnnouncementForm');
        const id = form.elements.namedItem('id').value;
        const data = readAnnouncementForm(form);

        if (!data.title) { showToast('Titel ist erforderlich.', 'error'); return; }
        if (!data.text) { showToast('Text ist erforderlich.', 'error'); return; }

        try {
            const res = await fetch('/api/v2/admin/announcements/' + encodeURIComponent(id), {
                method: 'PUT',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(data),
            });
            if (res.status === 401 || res.status === 403) {
                window.location.href = '/api/v2/admin/login';
                return;
            }
            if (res.ok) {
                showToast('Ankündigung aktualisiert');
                setTimeout(() => window.location.reload(), 500);
            } else {
                const err = await res.json();
                showToast('Fehler: ' + (err.error || 'unbekannt'), 'error');
            }
        } catch (e) {
            showToast('Fehler beim Speichern', 'error');
        }
    }

    async function deleteAnnouncement(id) {
        const announcement = findAnnouncement(id);
        if (!announcement) { showToast('Ankündigung nicht gefunden.', 'error'); return; }

        if (!confirm('Ankündigung "' + announcement.title + '" wirklich löschen?')) {
            return;
        }

        try {
            const res = await fetch('/api/v2/admin/announcements/' + encodeURIComponent(id), {
                method: 'DELETE',
                credentials: 'same-origin',
            });
            if (res.status === 401 || res.status === 403) {
                window.location.href = '/api/v2/admin/login';
                return;
            }
            if (res.ok) {
                showToast('Ankündigung gelöscht');
                setTimeout(() => window.location.reload(), 500);
            } else {
                const err = await res.json();
                showToast('Fehler: ' + (err.error || 'unbekannt'), 'error');
            }
        } catch (e) {
            showToast('Fehler beim Löschen', 'error');
        }
    }
</script>
