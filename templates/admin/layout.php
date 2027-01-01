<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{title}} – Sinclear Admin</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            display: flex; min-height: 100vh; background: #1a1a2e; color: #eee;
        }
        .sidebar {
            width: 260px; background: #16213e; padding: 1.5rem;
            display: flex; flex-direction: column; flex-shrink: 0;
            border-right: 1px solid #0f3460;
        }
        .sidebar-overlay { display: none; }
        .topbar { display: none; align-items: center; gap: 0.75rem; margin-bottom: 1.5rem; }
        .topbar .logo { margin: 0; padding: 0; border-bottom: none; font-size: 1.15rem; }
        .sidebar-toggle {
            display: none; background: #0f3460; border: none; color: #eee;
            font-size: 1.3rem; line-height: 1; padding: 0.5rem 0.8rem;
            border-radius: 8px; cursor: pointer;
        }
        .sidebar-toggle:hover { background: #1a4a8a; }
        .logo {
            font-size: 1.25rem; font-weight: 700; color: #5865F2;
            margin-bottom: 2rem; padding-bottom: 1rem;
            border-bottom: 1px solid #0f3460;
        }
        .sidebar nav { display: flex; flex-direction: column; gap: 0.25rem; }
        .sidebar nav a {
            color: #aaa; text-decoration: none; padding: 0.6rem 0.8rem;
            border-radius: 8px; transition: all 0.15s;
            font-size: 0.9rem;
        }
        .sidebar nav a:hover { background: #1a1a2e; color: #fff; }
        .sidebar nav a.active { background: #0f3460; color: #fff; font-weight: 600; }
        .sidebar .user-info {
            margin-top: auto; padding-top: 1rem; border-top: 1px solid #0f3460;
            font-size: 0.8rem; color: #888;
        }
        .main { flex: 1; padding: 2rem; overflow-y: auto; min-width: 0; }
        body { overflow-x: hidden; }
        .page-header {
            display: flex; justify-content: space-between; align-items: center;
            margin-bottom: 2rem;
        }
        .page-header h1 { font-size: 1.5rem; font-weight: 600; }
        .page-header .subtitle { color: #888; font-size: 0.85rem; margin-top: 0.25rem; }
        .card {
            background: #16213e; border-radius: 12px; padding: 1.5rem;
            box-shadow: 0 4px 16px rgba(0,0,0,0.2);
        }
        .card-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem; }
        .stat-card { text-align: center; padding: 2rem 1.5rem; }
        .stat-card .number { font-size: 2.5rem; font-weight: 700; color: #5865F2; }
        .stat-card .label { color: #888; margin-top: 0.5rem; font-size: 0.9rem; }
        table { width: 100%; border-collapse: collapse; }
        table th, table td { text-align: left; padding: 0.6rem 0.8rem; font-size: 0.85rem; }
        table th { color: #888; font-weight: 600; border-bottom: 1px solid #0f3460; }
        table td { border-bottom: 1px solid #1a1a2e; }
        .badge { display: inline-block; padding: 0.2rem 0.5rem; border-radius: 4px; font-size: 0.75rem; font-weight: 600; }
        .badge-admin { background: #5865F2; color: #fff; }
        .badge-danger { background: #ef4444; color: #fff; }
        .badge-warning { background: #f59e0b; color: #111; }
        .badge-success { background: #22c55e; color: #111; }
        .btn {
            display: inline-flex; align-items: center; gap: 0.4rem;
            padding: 0.5rem 1rem; border-radius: 8px; font-size: 0.85rem;
            border: none; cursor: pointer; transition: all 0.15s;
            background: #0f3460; color: #fff; text-decoration: none;
        }
        .btn:hover { background: #1a4a8a; }
        .btn:disabled { opacity: 0.4; cursor: not-allowed; }
        .btn-sm { padding: 0.3rem 0.6rem; font-size: 0.8rem; }
        .btn-primary { background: #5865F2; }
        .btn-primary:hover { background: #4751c4; }
        .btn-success { background: #22c55e; }
        .btn-success:hover { background: #16a34a; }
        .btn-danger { background: #ef4444; }
        .btn-danger:hover { background: #dc2626; }
        .form-group { margin-bottom: 1rem; }
        .form-group label { display: block; margin-bottom: 0.4rem; color: #aaa; font-size: 0.85rem; }
        .form-group input, .form-group select, .form-group textarea {
            width: 100%; padding: 0.6rem 0.8rem; border-radius: 8px;
            background: #1a1a2e; border: 1px solid #0f3460; color: #fff;
            font-size: 0.9rem; font-family: inherit;
        }
        .form-group textarea { min-height: 100px; resize: vertical; }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus {
            outline: none; border-color: #5865F2;
        }
        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; }
        .toast {
            position: fixed; bottom: 1.5rem; right: 1.5rem;
            padding: 0.8rem 1.5rem; border-radius: 8px;
            font-size: 0.9rem; z-index: 1000;
            animation: slideIn 0.3s ease;
        }
        .toast-success { background: #22c55e; color: #fff; }
        .toast-error { background: #ef4444; color: #fff; }
        @keyframes slideIn {
            from { transform: translateY(20px); opacity: 0; }
            to { transform: translateY(0); opacity: 1; }
        }
        .preset-btns { display: flex; flex-wrap: wrap; gap: 0.5rem; margin-bottom: 1.5rem; }
        .preset-btn {
            padding: 0.4rem 0.8rem; border-radius: 6px; border: 1px solid #0f3460;
            background: transparent; color: #ccc; cursor: pointer; font-size: 0.8rem;
            transition: all 0.15s;
        }
        .preset-btn:hover { background: #0f3460; color: #fff; border-color: #5865F2; }
        .placeholder-overlay {
            position: relative;
        }
        .placeholder-overlay::after {
            content: 'Coming soon';
            position: absolute; inset: 0;
            display: flex; align-items: center; justify-content: center;
            background: rgba(26,26,46,0.8); color: #888;
            font-size: 1.1rem; font-weight: 600; border-radius: 12px;
            backdrop-filter: blur(2px);
        }
        .mt-2 { margin-top: 1rem; }
        .mb-2 { margin-bottom: 1rem; }
        .flex { display: flex; }
        .flex-between { display: flex; justify-content: space-between; align-items: center; }
        .header-actions { display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap; }
        .detail-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; }

        .modal {
            position: fixed; inset: 0; z-index: 1000;
            display: none; align-items: center; justify-content: center;
            background: rgba(0,0,0,0.7); padding: 1rem; overflow-y: auto;
        }
        .modal .card { width: 100%; max-width: 500px; }
        img { max-width: 100%; height: auto; }

        @media (max-width: 991px) {
            .topbar { display: flex; }
            .sidebar-toggle { display: inline-block; }
            .sidebar {
                position: fixed; top: 0; left: 0; bottom: 0;
                width: min(85vw, 300px);
                transform: translateX(-100%);
                transition: transform 0.25s ease;
                overflow-y: auto; z-index: 1100;
                border-right: none;
                box-shadow: 4px 0 24px rgba(0,0,0,0.4);
            }
            body.sidebar-open .sidebar { transform: translateX(0); }
            body.sidebar-open .sidebar-overlay {
                display: block; position: fixed; inset: 0;
                background: rgba(0,0,0,0.55); z-index: 1050;
            }
            .sidebar nav a { font-size: 0.95rem; padding: 0.65rem 0.8rem; }
            .main { padding: 1rem; }
            .card { padding: 1rem; }
            .page-header { flex-direction: column; align-items: stretch; gap: 0.75rem; }
            .page-header h1 { font-size: 1.25rem; }
            .form-row { grid-template-columns: 1fr; gap: 1rem; }
            .detail-grid { grid-template-columns: 1fr; }
            .flex { flex-wrap: wrap; gap: 0.5rem; }
            .flex-between { flex-wrap: wrap; gap: 0.5rem; }
            .card-grid { grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); }
            .stat-card { padding: 1.5rem 1rem; }
            table { display: block; width: 100%; overflow-x: auto; white-space: nowrap; }
            .toast { left: 1.25rem; right: 1.25rem; bottom: 1.25rem; text-align: center; }
        }
    </style>
</head>
<body>
    <div class="sidebar-overlay" id="sidebarOverlay"></div>
    <aside class="sidebar" id="sidebar">
        <div class="logo">⚙ Sinclear Admin</div>
        <nav>
            <a href="/api/v2/admin/" class="nav-link" data-path="/api/v2/admin/">Dashboard</a>
            <a href="/api/v2/admin/users" class="nav-link" data-path="/api/v2/admin/users">Nutzer</a>
            <a href="/api/v2/admin/forums" class="nav-link" data-path="/api/v2/admin/forums">Foren</a>
            <a href="/api/v2/admin/arcade" class="nav-link" data-path="/api/v2/admin/arcade">Arcade-Spiele</a>
            <a href="/api/v2/admin/doomlings" class="nav-link" data-path="/api/v2/admin/doomlings">Doomlings-Karten</a>
            <a href="/api/v2/admin/license-plates" class="nav-link" data-path="/api/v2/admin/license-plates">Kennzeichensammler</a>
            <a href="/api/v2/admin/announcements" class="nav-link" data-path="/api/v2/admin/announcements">Ankündigungen</a>
            <a href="/api/v2/admin/recipes" class="nav-link" data-path="/api/v2/admin/recipes">Rezepte</a>
            <a href="/api/v2/admin/polls" class="nav-link" data-path="/api/v2/admin/polls">Umfragen</a>
            <a href="/api/v2/admin/travel" class="nav-link" data-path="/api/v2/admin/travel">Reisen & Events</a>
            <a href="/api/v2/admin/subscriptions" class="nav-link" data-path="/api/v2/admin/subscriptions">Abonnements</a>
            <a href="/api/v2/admin/explore/submissions" class="nav-link" data-path="/api/v2/admin/explore/submissions">Orte-Einreichungen</a>
            <a href="/api/v2/admin/moderation-requests" class="nav-link" data-path="/api/v2/admin/moderation-requests">Moderations-Anfragen</a>
            <a href="/api/v2/admin/notifications" class="nav-link" data-path="/api/v2/admin/notifications">Benachrichtigungen</a>
            <a href="/api/v2/admin/on-fire" class="nav-link" data-path="/api/v2/admin/on-fire">On Fire</a>
            <a href="/api/v2/admin/external-data-cache" class="nav-link" data-path="/api/v2/admin/external-data-cache">Externe Daten</a>
        </nav>
        <div class="user-info">
            <div>{{userEmail}}</div>
            <a href="#" onclick="logout()" style="color:#ef4444;text-decoration:none;font-size:0.8rem;">Abmelden</a>
        </div>
    </aside>
    <main class="main">
        <div class="topbar">
            <button class="sidebar-toggle" id="sidebarToggle" onclick="toggleSidebar()" aria-label="Menü öffnen">☰</button>
            <div class="logo">⚙ Sinclear Admin</div>
        </div>
        {{content}}
    </main>
    <script>
        function logout() {
            window.location.href = '/api/v2/admin/logout';
        }

        function toggleSidebar() {
            document.body.classList.toggle('sidebar-open');
        }

        function closeSidebar() {
            document.body.classList.remove('sidebar-open');
        }

        // Close drawer on nav click, overlay click or Escape
        document.getElementById('sidebarOverlay').addEventListener('click', closeSidebar);
        document.querySelectorAll('.sidebar nav a').forEach(function(link) {
            link.addEventListener('click', closeSidebar);
        });
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') closeSidebar();
        });

        function showToast(message, type = 'success') {
            const el = document.createElement('div');
            el.className = 'toast toast-' + type;
            el.textContent = message;
            document.body.appendChild(el);
            setTimeout(() => el.remove(), 3000);
        }

        // Zeitzonen-Helfer (IANA): Wandzeit <-> RFC-3339-Instant.
        // offsetMs liefert die Zonen-Differenz zu UTC zum Zeitpunkt epochMs.
        function zoneOffsetMs(epochMs, timezone) {
            const dtf = new Intl.DateTimeFormat('en-US', {
                timeZone: timezone, hour12: false,
                year: 'numeric', month: '2-digit', day: '2-digit',
                hour: '2-digit', minute: '2-digit', second: '2-digit',
            });
            const parts = {};
            for (const p of dtf.formatToParts(new Date(epochMs))) parts[p.type] = p.value;
            const asUtc = Date.UTC(
                +parts.year, +parts.month - 1, +parts.day,
                (+parts.hour) % 24, +parts.minute, +parts.second
            );
            return asUtc - epochMs;
        }

        // Wandelt einen datetime-local-Wert (Wandzeit in `timezone`) in einen
        // RFC-3339-UTC-String um. Beruecksichtigt Sommer-/Winterzeit.
        function zonedInputToRfc3339(localValue, timezone) {
            if (!localValue) return null;
            const [datePart, timePart] = localValue.split('T');
            if (!datePart || !timePart) return null;
            const [y, mo, d] = datePart.split('-').map(Number);
            const [h, mi] = timePart.split(':').map(Number);
            const utcGuess = Date.UTC(y, mo - 1, d, h, mi);
            const offset = zoneOffsetMs(utcGuess, timezone);
            let instant = utcGuess - offset;
            const offsetAtInstant = zoneOffsetMs(instant, timezone);
            if (offsetAtInstant !== offset) instant = utcGuess - offsetAtInstant;
            return new Date(instant).toISOString().replace('.000Z', 'Z');
        }

        // Baut die Timing-Felder (allDay/Zeitzone/Datum bzw. RFC-3339-Instant)
        // aus einem Admin-Formular mit den IDs <prefix>StartDate/EndDate und
        // <prefix>StartAt/EndAt. Liefert {data} oder {error}.
        function buildTimingPayload(allDay, timezone, idPrefix) {
            if (allDay) {
                const startDate = document.getElementById(idPrefix + 'StartDate').value.trim();
                const endDate = document.getElementById(idPrefix + 'EndDate').value.trim();
                if (!startDate || !endDate) {
                    return { error: 'Start-Datum und End-Datum sind erforderlich.' };
                }
                return { data: { allDay: true, timezone: timezone, startDate: startDate, endDate: endDate } };
            }
            const startLocal = document.getElementById(idPrefix + 'StartAt').value.trim();
            const endLocal = document.getElementById(idPrefix + 'EndAt').value.trim();
            if (!startLocal || !endLocal) {
                return { error: 'Bei getakteten Einträgen sind Beginn und Ende erforderlich.' };
            }
            return { data: {
                allDay: false,
                timezone: timezone,
                startAt: zonedInputToRfc3339(startLocal, timezone),
                endAt: zonedInputToRfc3339(endLocal, timezone),
            } };
        }

        // Active nav highlighting
        document.querySelectorAll('.nav-link').forEach(function(link) {
            if (window.location.pathname === link.getAttribute('data-path')) {
                link.classList.add('active');
            }
        });
    </script>
</body>
</html>
