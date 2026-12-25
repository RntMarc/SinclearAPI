<div class="page-header">
    <div>
        <h1>Forenverwaltung</h1>
        <div class="subtitle">Foren anlegen, bearbeiten, Mitglieder verwalten und löschen</div>
    </div>
    <button class="btn btn-primary" onclick="showCreateForm()">+ Neues Forum</button>
</div>

<div class="card">
    <table>
        <thead>
            <tr>
                <th>Name</th>
                <th>Beschreibung</th>
                <th>Mitglieder</th>
                <th>Erstellt am</th>
                <th>Aktionen</th>
            </tr>
        </thead>
        <tbody>
            {{rows}}
        </tbody>
    </table>
</div>

<!-- Erstellformular -->
<div id="createForm" class="card mt-2" style="display:none;">
    <h2 style="font-size:1.1rem;margin-bottom:1rem;color:#aaa;">Neues Forum erstellen</h2>
    <form id="newForumForm" onsubmit="submitCreate(event)">
        <div class="form-group">
            <label for="newName">Name *</label>
            <input type="text" id="newName" name="name" placeholder="z. B. Musik-Tausch" required maxlength="255">
        </div>
        <div class="form-group">
            <label for="newDescription">Beschreibung</label>
            <textarea id="newDescription" name="description" placeholder="Worum geht es in diesem Forum?"></textarea>
        </div>
        <div class="form-group">
            <label for="newImageFile">Bild (optional, max. 1000×1000 px, 200 KB)</label>
            <input type="file" id="newImageFile" accept="image/jpeg,image/png,image/webp" onchange="handleNewForumImage(this)" style="padding:0.4rem 0;">
            <input type="hidden" id="newImageBase64">
            <div id="newImagePreviewWrap" style="display:none;margin-top:0.5rem;align-items:center;gap:0.75rem;">
                <img id="newImagePreview" alt="Vorschau" style="width:64px;height:64px;border-radius:8px;object-fit:cover;">
                <button type="button" class="btn btn-sm btn-danger" onclick="clearNewForumImage()">Bild entfernen</button>
            </div>
        </div>
        <div class="flex" style="gap:0.5rem;">
            <button type="submit" class="btn btn-success">Erstellen</button>
            <button type="button" class="btn" onclick="hideCreateForm()">Abbrechen</button>
        </div>
    </form>
</div>

<script>
    function showCreateForm() {
        document.getElementById('createForm').style.display = 'block';
        document.getElementById('newName').focus();
    }

    function hideCreateForm() {
        document.getElementById('createForm').style.display = 'none';
        document.getElementById('newForumForm').reset();
        clearNewForumImage();
    }

    function clearNewForumImage() {
        document.getElementById('newImageBase64').value = '';
        document.getElementById('newImageFile').value = '';
        document.getElementById('newImagePreviewWrap').style.display = 'none';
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

    async function handleNewForumImage(input) {
        const file = input.files && input.files[0];
        if (!file) return;
        try {
            const base64 = await compressForumImage(file);
            document.getElementById('newImageBase64').value = base64;
            document.getElementById('newImagePreview').src = 'data:image/jpeg;base64,' + base64;
            document.getElementById('newImagePreviewWrap').style.display = 'flex';
        } catch (err) {
            clearNewForumImage();
            showToast(err.message || 'Bild konnte nicht verarbeitet werden.', 'error');
        }
    }

    async function submitCreate(event) {
        event.preventDefault();
        const form = document.getElementById('newForumForm');
        const image = document.getElementById('newImageBase64').value;
        const data = {
            name: form.name.value.trim(),
            description: form.description.value.trim() || null,
        };
        if (image) {
            data.image = image;
        }

        if (!data.name) { showToast('Name ist erforderlich.', 'error'); return; }

        try {
            const res = await fetch('/api/v2/admin/forums', {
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
                showToast('Forum erstellt');
                const createdId = payload.data && payload.data.id;
                setTimeout(() => {
                    if (createdId) {
                        window.location.href = '/api/v2/admin/forums/' + encodeURIComponent(createdId);
                    } else {
                        window.location.reload();
                    }
                }, 400);
            } else {
                const err = await res.json();
                showToast('Fehler: ' + (err.error || 'unbekannt'), 'error');
            }
        } catch (e) {
            showToast('Fehler beim Erstellen', 'error');
        }
    }

    async function deleteForum(button) {
        const id = button.dataset.id;
        const name = button.dataset.name;
        if (!confirm('Forum "' + name + '" wirklich löschen?\n\nAlle zugehörigen Posts, Kommentare und Mitgliedschaften werden ebenfalls gelöscht.')) {
            return;
        }

        try {
            const res = await fetch('/api/v2/admin/forums/' + encodeURIComponent(id), {
                method: 'DELETE',
                credentials: 'same-origin',
            });
            if (res.status === 401 || res.status === 403) {
                window.location.href = '/api/v2/admin/login';
                return;
            }
            if (res.ok) {
                showToast('Forum gelöscht');
                setTimeout(() => window.location.reload(), 400);
            } else {
                const err = await res.json();
                showToast('Fehler: ' + (err.error || 'unbekannt'), 'error');
            }
        } catch (e) {
            showToast('Fehler beim Löschen', 'error');
        }
    }
</script>
