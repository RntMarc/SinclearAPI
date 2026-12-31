<div class="page-header">
    <div>
        <h1>Kennzeichensammler</h1>
        <div class="subtitle">Länder und Kennzeichen-Katalog verwalten</div>
    </div>
    <div class="flex" style="gap:0.5rem;">
        <button class="btn" onclick="showCountryForm()">+ Land</button>
        <button class="btn btn-primary" onclick="showPlateCreateForm()">+ Kennzeichen</button>
    </div>
</div>

<div class="card">
    <h2 style="font-size:1.1rem;margin-bottom:0.75rem;">Länder</h2>
    <table>
        <thead>
            <tr>
                <th>Code</th>
                <th>Name</th>
                <th>Kennzeichen</th>
                <th>Funde</th>
                <th>Sortierung</th>
                <th>Status</th>
                <th>Aktionen</th>
            </tr>
        </thead>
        <tbody>
            {{countryRows}}
        </tbody>
    </table>
</div>

<div id="countryFormCard" class="card mt-2" style="display:none;">
    <h2 style="font-size:1.1rem;margin-bottom:1rem;" id="countryFormTitle">Land anlegen</h2>
    <form id="countryForm" onsubmit="submitCountry(event)">
        <input type="hidden" id="countryEditMode" value="create">
        <div class="form-row">
            <div class="form-group">
                <label for="countryCode">ISO-Code (2 Zeichen) *</label>
                <input type="text" id="countryCode" maxlength="2" required placeholder="z. B. AT">
            </div>
            <div class="form-group">
                <label for="countryName">Name *</label>
                <input type="text" id="countryName" maxlength="100" required placeholder="Österreich">
            </div>
            <div class="form-group">
                <label for="countrySortOrder">Sortierung</label>
                <input type="number" id="countrySortOrder" value="20" step="1">
            </div>
        </div>
        <div class="form-group">
            <label><input type="checkbox" id="countryIsActive" checked style="width:auto;"> Aktiv</label>
        </div>
        <div class="flex" style="gap:0.5rem;">
            <button type="submit" class="btn btn-success">Speichern</button>
            <button type="button" class="btn" onclick="document.getElementById('countryFormCard').style.display='none'">Abbrechen</button>
        </div>
    </form>
</div>

<div id="plateFormCard" class="card mt-2" style="display:none;">
    <h2 style="font-size:1.1rem;margin-bottom:1rem;" id="plateFormTitle">Kennzeichen anlegen</h2>
    <form id="plateForm" onsubmit="submitPlate(event)">
        <input type="hidden" id="plateId" value="">
        <div class="form-row">
            <div class="form-group">
                <label for="plateCountryCode">Land *</label>
                <input type="text" id="plateCountryCode" maxlength="2" required value="DE">
            </div>
            <div class="form-group">
                <label for="plateCode">Kürzel *</label>
                <input type="text" id="plateCode" maxlength="16" required placeholder="z. B. B">
            </div>
            <div class="form-group">
                <label for="plateCategory">Kategorie *</label>
                <select id="plateCategory">
                    <option value="regular">regular</option>
                    <option value="altkennzeichen">altkennzeichen</option>
                    <option value="special">special</option>
                </select>
            </div>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label for="plateRegionName">Stadt / Landkreis *</label>
                <input type="text" id="plateRegionName" maxlength="191" required>
            </div>
            <div class="form-group">
                <label for="plateOriginName">Ehemaliger Kreis / Herkunft (Altkennzeichen)</label>
                <input type="text" id="plateOriginName" maxlength="191" placeholder="z. B. Monschau">
            </div>
            <div class="form-group">
                <label for="plateSubdivision">Bundesland / Region *</label>
                <input type="text" id="plateSubdivision" maxlength="100" required>
            </div>
        </div>
        <div class="form-group">
            <label><input type="checkbox" id="plateIsActive" checked style="width:auto;"> Aktiv</label>
        </div>
        <div class="flex" style="gap:0.5rem;">
            <button type="submit" class="btn btn-success">Speichern</button>
            <button type="button" class="btn" onclick="document.getElementById('plateFormCard').style.display='none'">Abbrechen</button>
        </div>
    </form>
</div>

<div class="card mt-2">
    <div class="flex-between" style="margin-bottom:0.75rem;">
        <h2 style="font-size:1.1rem;">Katalog ({{totalPlates}} Einträge)</h2>
        <form method="get" action="/api/v2/admin/license-plates" class="flex" style="gap:0.5rem;">
            <input type="text" name="country" value="{{filterCountry}}" placeholder="Land (DE)" style="width:90px;">
            <select name="category" style="width:160px;">
                <option value="">Alle Kategorien</option>
                <option value="regular" {{selRegular}}>regular</option>
                <option value="altkennzeichen" {{selAlt}}>altkennzeichen</option>
                <option value="special" {{selSpecial}}>special</option>
            </select>
            <input type="text" name="search" value="{{filterSearch}}" placeholder="Suche (Kürzel, Ort, BL)…" style="width:200px;">
            <button type="submit" class="btn btn-sm">Filtern</button>
        </form>
    </div>
    <table>
        <thead>
            <tr>
                <th>Land</th>
                <th>Kürzel</th>
                <th>Stadt / Landkreis</th>
                <th>Bundesland</th>
                <th>Kategorie</th>
                <th>Funde</th>
                <th>Status</th>
                <th>Aktionen</th>
            </tr>
        </thead>
        <tbody>
            {{plateRows}}
        </tbody>
    </table>
    <div class="flex-between mt-2">
        <span style="color:#888;font-size:0.85rem;">Seite {{page}} / {{totalPages}}</span>
        <div class="flex" style="gap:0.5rem;">
            {{paginationLinks}}
        </div>
    </div>
</div>

<script>
const lpCountries = {{countriesJson}};
const lpPlates = {{platesJson}};

function showCountryForm(code) {
    const card = document.getElementById('countryFormCard');
    card.style.display = 'block';
    document.getElementById('plateFormCard').style.display = 'none';
    if (!code) {
        document.getElementById('countryFormTitle').textContent = 'Land anlegen';
        document.getElementById('countryEditMode').value = 'create';
        document.getElementById('countryCode').value = '';
        document.getElementById('countryCode').readOnly = false;
        document.getElementById('countryName').value = '';
        document.getElementById('countrySortOrder').value = 20;
        document.getElementById('countryIsActive').checked = true;
        return;
    }
    const c = lpCountries.find(x => x.code === code);
    if (!c) return;
    document.getElementById('countryFormTitle').textContent = 'Land bearbeiten: ' + c.code;
    document.getElementById('countryEditMode').value = 'edit';
    document.getElementById('countryCode').value = c.code;
    document.getElementById('countryCode').readOnly = true;
    document.getElementById('countryName').value = c.name;
    document.getElementById('countrySortOrder').value = c.sortOrder;
    document.getElementById('countryIsActive').checked = !!c.isActive;
}

async function submitCountry(e) {
    e.preventDefault();
    const mode = document.getElementById('countryEditMode').value;
    const code = document.getElementById('countryCode').value.trim().toUpperCase();
    const payload = {
        code,
        name: document.getElementById('countryName').value.trim(),
        sortOrder: Number(document.getElementById('countrySortOrder').value || 0),
        isActive: document.getElementById('countryIsActive').checked,
    };
    const url = mode === 'edit'
        ? '/api/v2/admin/license-plates/countries/' + encodeURIComponent(code)
        : '/api/v2/admin/license-plates/countries';
    const res = await fetch(url, {
        method: mode === 'edit' ? 'PUT' : 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
    });
    if (res.ok) {
        showToast('Land gespeichert');
        setTimeout(() => location.reload(), 400);
    } else {
        const err = await res.json().catch(() => ({}));
        showToast('Fehler: ' + (err.error || res.status), 'error');
    }
}

async function deleteCountry(code) {
    if (!confirm('Land "' + code + '" inkl. aller zugehörigen Kennzeichen und Funde löschen?')) return;
    const res = await fetch('/api/v2/admin/license-plates/countries/' + encodeURIComponent(code), {
        method: 'DELETE',
        credentials: 'same-origin',
    });
    if (res.ok) {
        showToast('Land gelöscht');
        setTimeout(() => location.reload(), 400);
    } else {
        const err = await res.json().catch(() => ({}));
        showToast('Fehler: ' + (err.error || res.status), 'error');
    }
}

function showPlateCreateForm() {
    document.getElementById('plateFormCard').style.display = 'block';
    document.getElementById('countryFormCard').style.display = 'none';
    document.getElementById('plateFormTitle').textContent = 'Kennzeichen anlegen';
    document.getElementById('plateId').value = '';
    document.getElementById('plateCountryCode').value = '{{filterCountry}}' || 'DE';
    document.getElementById('plateCode').value = '';
    document.getElementById('plateRegionName').value = '';
    document.getElementById('plateOriginName').value = '';
    document.getElementById('plateSubdivision').value = '';
    document.getElementById('plateCategory').value = 'regular';
    document.getElementById('plateIsActive').checked = true;
}

function editPlate(id) {
    const p = lpPlates.find(x => x.id === id);
    if (!p) return;
    document.getElementById('plateFormCard').style.display = 'block';
    document.getElementById('countryFormCard').style.display = 'none';
    document.getElementById('plateFormTitle').textContent = 'Kennzeichen bearbeiten: ' + p.code;
    document.getElementById('plateId').value = p.id;
    document.getElementById('plateCountryCode').value = p.countryCode;
    document.getElementById('plateCode').value = p.code;
    document.getElementById('plateRegionName').value = p.regionName;
    document.getElementById('plateOriginName').value = p.originName || '';
    document.getElementById('plateSubdivision').value = p.subdivision;
    document.getElementById('plateCategory').value = p.category;
    document.getElementById('plateIsActive').checked = !!p.isActive;
}

async function submitPlate(e) {
    e.preventDefault();
    const id = document.getElementById('plateId').value;
    const payload = {
        countryCode: document.getElementById('plateCountryCode').value.trim().toUpperCase(),
        code: document.getElementById('plateCode').value.trim().toUpperCase(),
        regionName: document.getElementById('plateRegionName').value.trim(),
        originName: document.getElementById('plateOriginName').value.trim() || null,
        subdivision: document.getElementById('plateSubdivision').value.trim(),
        category: document.getElementById('plateCategory').value,
        isActive: document.getElementById('plateIsActive').checked,
    };
    const url = id
        ? '/api/v2/admin/license-plates/catalog/' + encodeURIComponent(id)
        : '/api/v2/admin/license-plates/catalog';
    const res = await fetch(url, {
        method: id ? 'PUT' : 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
    });
    if (res.ok) {
        showToast('Kennzeichen gespeichert');
        setTimeout(() => location.reload(), 400);
    } else {
        const err = await res.json().catch(() => ({}));
        showToast('Fehler: ' + (err.error || res.status), 'error');
    }
}

async function deletePlate(id, code) {
    if (!confirm('Kennzeichen "' + code + '" inkl. aller zugehörigen Funde löschen?')) return;
    const res = await fetch('/api/v2/admin/license-plates/catalog/' + encodeURIComponent(id), {
        method: 'DELETE',
        credentials: 'same-origin',
    });
    if (res.ok) {
        showToast('Kennzeichen gelöscht');
        setTimeout(() => location.reload(), 400);
    } else {
        const err = await res.json().catch(() => ({}));
        showToast('Fehler: ' + (err.error || res.status), 'error');
    }
}
</script>
