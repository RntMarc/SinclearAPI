<div class="page-header">
    <div>
        <h1>{{forumName}}</h1>
        <div class="subtitle">Forum bearbeiten &amp; Mitglieder verwalten{{linkedTripHtml}}</div>
    </div>
    <a href="/api/v2/admin/forums" class="btn">← Zurück</a>
</div>

<div class="card-grid mb-2">
    <div class="card stat-card">
        <div class="number">{{memberCount}}</div>
        <div class="label">Mitglieder</div>
    </div>
    <div class="card stat-card">
        <div class="number" style="font-size:1.5rem;">{{forumTypeLabel}}</div>
        <div class="label">Typ</div>
    </div>
    <div class="card stat-card">
        <div class="number" style="font-size:1.5rem;">{{createdAt}}</div>
        <div class="label">Erstellt am</div>
    </div>
</div>

<!-- Forum bearbeiten -->
<div class="card mb-2">
    <h2 style="font-size:1.1rem;margin-bottom:1rem;color:#aaa;">Forum-Details bearbeiten</h2>
    <form id="editForumForm" onsubmit="submitForumUpdate(event)">
        <div class="form-group">
            <label for="editName">Name *</label>
            <input type="text" id="editName" name="name" value="{{forumName}}" required maxlength="255">
        </div>
        <div class="form-group">
            <label for="editDescription">Beschreibung</label>
            <textarea id="editDescription" name="description">{{forumDescription}}</textarea>
        </div>
        <div class="form-group">
            <label for="editImageFile">Bild (optional, max. 1000×1000 px, 200 KB)</label>
            <div style="display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap;margin-bottom:0.5rem;">
                <img id="editImagePreview" src="{{imagePreviewSrc}}" alt="Forum-Bild" style="width:72px;height:72px;border-radius:10px;object-fit:cover;{{imagePreviewStyle}}">
                <button type="button" id="removeImageBtn" class="btn btn-sm btn-danger" style="{{removeImageStyle}}" onclick="markImageRemoved()">Bild entfernen</button>
            </div>
            <input type="file" id="editImageFile" accept="image/jpeg,image/png,image/webp" onchange="handleEditImage(this)" style="padding:0.4rem 0;">
        </div>
        <div class="flex-between" style="margin-top:1.25rem;">
            <button type="submit" class="btn btn-primary">Änderungen speichern</button>
            <button type="button" class="btn btn-danger" onclick="deleteCurrentForum()">Forum löschen</button>
        </div>
    </form>
</div>

<!-- Mitglieder -->
<div class="card">
    <div class="flex-between mb-2">
        <h2>Mitglieder ({{memberCount}})</h2>
        <button class="btn btn-primary" onclick="showAddMemberModal()">+ Mitglied hinzufügen</button>
    </div>
    <table>
        <thead>
            <tr>
                <th>Nutzer</th>
                <th>E-Mail</th>
                <th>Beigetreten am</th>
                <th>Aktionen</th>
            </tr>
        </thead>
        <tbody>
            {{memberRows}}
        </tbody>
    </table>
</div>

<!-- Beiträge & Aufbewahrung -->
<div class="card" style="margin-top:1.5rem;">
    <div class="flex-between mb-2">
        <h2>Beiträge &amp; Aufbewahrung (neueste 50, geschützte zuerst)</h2>
    </div>
    <p style="color:#aaa;font-size:0.9rem;margin-bottom:1rem;">
        Beiträge werden standardmäßig nach 3 Jahren automatisch gelöscht. Mit „Dauerhaft behalten“ geschützte Beiträge sind davon ausgenommen.
    </p>
    <table>
        <thead>
            <tr>
                <th>Vorschau</th>
                <th>Autor</th>
                <th>Erstellt am</th>
                <th>Aufbewahrung</th>
                <th>Aktion</th>
            </tr>
        </thead>
        <tbody>
            {{postRows}}
        </tbody>
    </table>
</div>

<!-- Modal: Mitglied hinzufügen -->
<div id="addMemberModal" class="modal" onclick="if (event.target === this) hideAddMemberModal()">
    <div class="card">
        <div class="flex-between mb-2">
            <h2>Mitglied hinzufügen</h2>
            <button type="button" class="btn btn-sm" onclick="hideAddMemberModal()">✕</button>
        </div>
        <div class="form-group">
            <label for="memberUserSearch">Nutzer suchen</label>
            <input type="text" id="memberUserSearch" placeholder="Name oder E-Mail eingeben …" autocomplete="off">
        </div>
        <div id="memberUserResults" style="max-height:320px;overflow-y:auto;border:1px solid #0f3460;border-radius:8px;background:#1a1a2e;">
            <div style="padding:0.75rem;color:#888;">Lade Nutzer …</div>
        </div>
        <div style="display:flex;justify-content:flex-end;margin-top:1rem;">
            <button type="button" class="btn" onclick="hideAddMemberModal()">Schließen</button>
        </div>
    </div>
</div>

<script>
    const forumId = '{{forumId}}';
    const forumName = {{forumNameJson}};
    const existingMemberIds = new Set({{memberUserIdsJson}});

    let imageDirty = false;
    let pendingImageBase64 = null;
    let searchTimeout = null;
    let membersChanged = false;

    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function compressForumImage(file) {
        return new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onerror = () => reject(new Error('Datei konnte nicht gelesen werden.'));
            reader.onload = () => {
                const img = new Image();
                img.onerror = () => reject(new Error('Ungültiges Bildformat.'));
                img.onload = () => {
                    const maxDim = 1000;
                    const maxBytes = 200 * 1024;
                    let w = img.width;
                    let h = img.height;
                    if (w > maxDim || h > maxDim) {
                        if (w >= h) {
                            h = Math.max(1, Math.round(h * (maxDim / w)));
                            w = maxDim;
                        } else {
                            w = Math.max(1, Math.round(w * (maxDim / h)));
                            h = maxDim;
                        }
                    }
                    const canvas = document.createElement('canvas');
                    canvas.width = w;
                    canvas.height = h;
                    const ctx = canvas.getContext('2d');
                    ctx.drawImage(img, 0, 0, w, h);

                    let quality = 0.85;
                    let base64 = '';
                    while (quality >= 0.25) {
                        const dataUrl = canvas.toDataURL('image/jpeg', quality);
                        base64 = dataUrl.split(',')[1] || '';
                        const approxBytes = Math.floor(base64.length * 0.75);
                        if (approxBytes <= maxBytes) {
                            resolve(base64);
                            return;
                        }
                        quality -= 0.1;
                    }
                    reject(new Error('Bild ist auch komprimiert größer als 200 KB.'));
                };
                img.src = reader.result;
            };
            reader.readAsDataURL(file);
        });
    }

    async function handleEditImage(input) {
        const file = input.files && input.files[0];
        if (!file) return;
        try {
            const base64 = await compressForumImage(file);
            imageDirty = true;
            pendingImageBase64 = base64;
            const preview = document.getElementById('editImagePreview');
            preview.src = 'data:image/jpeg;base64,' + base64;
            preview.style.display = 'block';
            document.getElementById('removeImageBtn').style.display = 'inline-flex';
        } catch (err) {
            input.value = '';
            showToast(err.message || 'Bild konnte nicht verarbeitet werden.', 'error');
        }
    }

    function markImageRemoved() {
        imageDirty = true;
        pendingImageBase64 = null;
        document.getElementById('editImageFile').value = '';
        const preview = document.getElementById('editImagePreview');
        preview.src = '';
        preview.style.display = 'none';
        document.getElementById('removeImageBtn').style.display = 'none';
    }

    async function submitForumUpdate(event) {
        event.preventDefault();
        const name = document.getElementById('editName').value.trim();
        const description = document.getElementById('editDescription').value.trim();

        if (!name) {
            showToast('Name ist erforderlich.', 'error');
            return;
        }

        const payload = {
            name: name,
            description: description === '' ? null : description,
        };
        if (imageDirty) {
            payload.image = pendingImageBase64;
        }

        try {
            const res = await fetch('/api/v2/admin/forums/' + encodeURIComponent(forumId), {
                method: 'PUT',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload),
            });
            if (res.status === 401 || res.status === 403) {
                window.location.href = '/api/v2/admin/login';
                return;
            }
            if (res.ok) {
                showToast('Forum aktualisiert');
                setTimeout(() => window.location.reload(), 400);
            } else {
                const err = await res.json();
                showToast('Fehler: ' + (err.error || 'unbekannt'), 'error');
            }
        } catch (e) {
            showToast('Fehler beim Speichern', 'error');
        }
    }

    async function deleteCurrentForum() {
        if (!confirm('Forum "' + forumName + '" wirklich löschen?\n\nAlle zugehörigen Posts, Kommentare und Mitgliedschaften werden ebenfalls gelöscht.')) {
            return;
        }

        try {
            const res = await fetch('/api/v2/admin/forums/' + encodeURIComponent(forumId), {
                method: 'DELETE',
                credentials: 'same-origin',
            });
            if (res.status === 401 || res.status === 403) {
                window.location.href = '/api/v2/admin/login';
                return;
            }
            if (res.ok) {
                showToast('Forum gelöscht');
                setTimeout(() => { window.location.href = '/api/v2/admin/forums'; }, 400);
            } else {
                const err = await res.json();
                showToast('Fehler: ' + (err.error || 'unbekannt'), 'error');
            }
        } catch (e) {
            showToast('Fehler beim Löschen', 'error');
        }
    }

    function showAddMemberModal() {
        membersChanged = false;
        document.getElementById('addMemberModal').style.display = 'flex';
        const input = document.getElementById('memberUserSearch');
        input.value = '';
        input.focus();
        searchUsers('');
    }

    function hideAddMemberModal() {
        document.getElementById('addMemberModal').style.display = 'none';
        if (membersChanged) {
            window.location.reload();
        }
    }

    document.getElementById('memberUserSearch').addEventListener('input', function () {
        clearTimeout(searchTimeout);
        const q = this.value.trim();
        searchTimeout = setTimeout(() => searchUsers(q), 250);
    });

    async function searchUsers(q) {
        const container = document.getElementById('memberUserResults');
        try {
            const url = '/api/v2/admin/users/json' + (q ? '?q=' + encodeURIComponent(q) : '');
            const res = await fetch(url, { credentials: 'same-origin' });
            if (res.status === 401 || res.status === 403) {
                window.location.href = '/api/v2/admin/login';
                return;
            }
            const data = await res.json();
            const users = data.data || [];

            if (users.length === 0) {
                container.innerHTML = '<div style="padding:0.75rem;color:#888;">Keine Nutzer gefunden.</div>';
                return;
            }

            container.innerHTML = users.map(u => {
                const isMember = existingMemberIds.has(u.id);
                const safeId = escapeHtml(u.id);
                const safeName = escapeHtml(u.displayName || 'Unbekannt');
                const safeEmail = escapeHtml(u.email || '');
                const initial = escapeHtml((u.displayName || '?').charAt(0).toUpperCase());
                let avatar = '<span style="display:inline-block;width:28px;height:28px;border-radius:50%;background:#5865F2;text-align:center;line-height:28px;font-size:0.8rem;margin-right:0.6rem;flex-shrink:0;">' + initial + '</span>';
                if (u.image) {
                    const src = (u.image.startsWith('http://') || u.image.startsWith('https://') || u.image.startsWith('data:'))
                        ? u.image
                        : 'data:image/jpeg;base64,' + u.image;
                    avatar = '<img src="' + escapeHtml(src) + '" alt="" style="width:28px;height:28px;border-radius:50%;object-fit:cover;margin-right:0.6rem;flex-shrink:0;">';
                }
                const action = isMember
                    ? '<span class="badge badge-success">Mitglied</span>'
                    : '<button type="button" class="btn btn-sm btn-primary" data-user-id="' + safeId + '" onclick="addMember(this)">Hinzufügen</button>';

                return '<div style="padding:0.6rem 0.75rem;display:flex;align-items:center;justify-content:space-between;gap:0.5rem;border-bottom:1px solid #0f3460;">' +
                    '<div style="display:flex;align-items:center;min-width:0;">' +
                    avatar +
                    '<div style="min-width:0;overflow:hidden;text-overflow:ellipsis;"><strong>' + safeName + '</strong><br><span style="color:#888;font-size:0.82rem;">' + safeEmail + '</span></div>' +
                    '</div>' +
                    action +
                    '</div>';
            }).join('');
        } catch (e) {
            container.innerHTML = '<div style="padding:0.75rem;color:#ef4444;">Fehler beim Laden der Nutzer.</div>';
        }
    }

    async function addMember(button) {
        const userId = button.dataset.userId;
        button.disabled = true;
        button.textContent = '…';

        try {
            const res = await fetch('/api/v2/admin/forums/' + encodeURIComponent(forumId) + '/members', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ userId: userId }),
            });
            if (res.status === 401 || res.status === 403) {
                window.location.href = '/api/v2/admin/login';
                return;
            }
            if (res.ok) {
                existingMemberIds.add(userId);
                membersChanged = true;
                button.outerHTML = '<span class="badge badge-success">Mitglied</span>';
                showToast('Mitglied hinzugefügt');
            } else {
                const err = await res.json();
                button.disabled = false;
                button.textContent = 'Hinzufügen';
                showToast('Fehler: ' + (err.error || 'unbekannt'), 'error');
            }
        } catch (e) {
            button.disabled = false;
            button.textContent = 'Hinzufügen';
            showToast('Netzwerkfehler', 'error');
        }
    }

    async function removeMember(button) {
        const userId = button.dataset.userId;
        const name = button.dataset.name;
        if (!confirm('Mitglied "' + name + '" wirklich aus diesem Forum entfernen?')) {
            return;
        }

        try {
            const res = await fetch('/api/v2/admin/forums/' + encodeURIComponent(forumId) + '/members/' + encodeURIComponent(userId), {
                method: 'DELETE',
                credentials: 'same-origin',
            });
            if (res.status === 401 || res.status === 403) {
                window.location.href = '/api/v2/admin/login';
                return;
            }
            if (res.ok) {
                showToast('Mitglied entfernt');
                setTimeout(() => window.location.reload(), 400);
            } else {
                const err = await res.json();
                showToast('Fehler: ' + (err.error || 'unbekannt'), 'error');
            }
        } catch (e) {
            showToast('Netzwerkfehler', 'error');
        }
    }

    async function togglePostRetention(button) {
        const postId = button.dataset.postId;
        const keepForever = button.dataset.keep === '1';
        button.disabled = true;

        try {
            const res = await fetch('/api/v2/admin/forums/' + encodeURIComponent(forumId) + '/posts/' + encodeURIComponent(postId) + '/retention', {
                method: 'PUT',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ keepForever }),
            });
            if (res.status === 401 || res.status === 403) {
                window.location.href = '/api/v2/admin/login';
                return;
            }
            if (res.ok) {
                showToast(keepForever ? 'Beitrag dauerhaft geschützt' : 'Löschschutz aufgehoben');
                setTimeout(() => window.location.reload(), 400);
            } else {
                const err = await res.json();
                button.disabled = false;
                showToast('Fehler: ' + (err.error || 'unbekannt'), 'error');
            }
        } catch (e) {
            button.disabled = false;
            showToast('Netzwerkfehler', 'error');
        }
    }
</script>
