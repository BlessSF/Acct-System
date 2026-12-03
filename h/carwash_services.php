<?php
// ============================================================
//  carwash_services.php — Hero Carwash Services Catalog (CRUD)
//  Lets management / the H branch maintain the list of carwash
//  services (name, category, price) that populates the searchable
//  "Services" field on the Carwash Sales Report. Add a service
//  here and it shows up there immediately — no code changes needed.
//
//  Edits auto-save: change a name / category / price and it is
//  written to the DB a moment later — there is no Save button.
// ============================================================
require_once '../config.php';
require_once '../auth.php';
requireLogin();
// Only the H branch (and management) maintain the Hero Carwash service list.
if (isBranch() && currentBranch() !== 'H') { header('Location: ../dashboard.php'); exit; }
require_once __DIR__ . '/carwash_services_lib.php';

$pdo  = getPDO();
$user = currentUser();

const CW_STORE = 'HEROCARWASH';

ensureCarwashServicesTable($pdo);
seedCarwashServicesIfEmpty($pdo, CW_STORE);

// ── AJAX: Add a new service ─────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_add'])) {
    header('Content-Type: application/json');
    try {
        $category = trim((string)($_POST['category'] ?? '')) ?: 'ADD-ONS / OTHERS';
        $name     = trim((string)($_POST['name'] ?? ''));
        $price    = max(0, (float)($_POST['price'] ?? 0));
        if ($name === '') {
            echo json_encode(['ok' => false, 'msg' => 'Service name is required.']);
            exit;
        }
        $ordStmt = $pdo->prepare("SELECT COALESCE(MAX(sort_order),0) FROM h_carwash_services WHERE store_name=?");
        $ordStmt->execute([CW_STORE]);
        $nextOrder = (int)$ordStmt->fetchColumn() + 1;

        $ins = $pdo->prepare("INSERT INTO h_carwash_services
            (store_name,category,name,price,sort_order,is_active) VALUES (?,?,?,?,?,1)
            ON DUPLICATE KEY UPDATE category=VALUES(category), price=VALUES(price), is_active=1");
        $ins->execute([CW_STORE, $category, $name, $price, $nextOrder]);

        // Hand the saved row back so the page can show it without a reload.
        $sel = $pdo->prepare("SELECT id, category, name, price, is_active FROM h_carwash_services WHERE store_name=? AND name=?");
        $sel->execute([CW_STORE, $name]);
        $row = $sel->fetch(PDO::FETCH_ASSOC);
        echo json_encode(['ok' => true, 'row' => [
            'id'        => (int)$row['id'],
            'category'  => $row['category'],
            'name'      => $row['name'],
            'price'     => (float)$row['price'],
            'is_active' => (int)$row['is_active'],
        ]]);
    } catch (Throwable $e) { echo json_encode(['ok' => false, 'msg' => $e->getMessage()]); }
    exit;
}

// ── AJAX: Update an existing service (called by auto-save) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_update'])) {
    header('Content-Type: application/json');
    try {
        $id       = (int)($_POST['id'] ?? 0);
        $category = trim((string)($_POST['category'] ?? '')) ?: 'ADD-ONS / OTHERS';
        $name     = trim((string)($_POST['name'] ?? ''));
        $price    = max(0, (float)($_POST['price'] ?? 0));
        if (!$id || $name === '') {
            echo json_encode(['ok' => false, 'msg' => 'Service name is required.']);
            exit;
        }
        $pdo->prepare("UPDATE h_carwash_services SET category=?, name=?, price=? WHERE id=? AND store_name=?")
            ->execute([$category, $name, $price, $id, CW_STORE]);
        echo json_encode(['ok' => true]);
    } catch (PDOException $e) {
        // 23000 = unique key (store_name, name) — another service already has this name.
        $msg = $e->getCode() === '23000' ? 'Another service already uses that name.' : $e->getMessage();
        echo json_encode(['ok' => false, 'msg' => $msg]);
    } catch (Throwable $e) { echo json_encode(['ok' => false, 'msg' => $e->getMessage()]); }
    exit;
}

// ── AJAX: Toggle active / inactive (hide from dropdown without deleting) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_toggle'])) {
    header('Content-Type: application/json');
    try {
        $id     = (int)($_POST['id'] ?? 0);
        $active = ($_POST['active'] ?? '') === '1' ? 1 : 0;
        $pdo->prepare("UPDATE h_carwash_services SET is_active=? WHERE id=? AND store_name=?")
            ->execute([$active, $id, CW_STORE]);
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) { echo json_encode(['ok' => false, 'msg' => $e->getMessage()]); }
    exit;
}

// ── AJAX: Delete a service permanently ──────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_delete'])) {
    header('Content-Type: application/json');
    try {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare("DELETE FROM h_carwash_services WHERE id=? AND store_name=?")->execute([$id, CW_STORE]);
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) { echo json_encode(['ok' => false, 'msg' => $e->getMessage()]); }
    exit;
}

// ── Display data ─────────────────────────────────────────────
$services = array_map(function ($s) {
    return [
        'id'        => (int)$s['id'],
        'category'  => $s['category'],
        'name'      => $s['name'],
        'price'     => (float)$s['price'],
        'is_active' => (int)$s['is_active'],
    ];
}, getCarwashServicesAll($pdo, CW_STORE));

$servicesJson = json_encode($services, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);

$pageTitle  = 'Hero Carwash — Manage Services';
$activePage = 'h_carwash_services';
include '../layout.php';
?>

<style>
/* Centered, compact container */
.cws { max-width: 880px; margin: 0 auto; }

.cws-head { display:flex; align-items:flex-start; justify-content:space-between; gap:16px; flex-wrap:wrap; margin-bottom:18px; }
.cws-head > div:first-child { flex:1 1 320px; min-width:0; }
.cws-head h1 { font-size:1.25rem; font-weight:600; letter-spacing:-.03em; line-height:1.2; }
.cws-head p  { font-family:var(--font-m); font-size:.7rem; color:var(--subtext); margin-top:4px; }
.cws-head-right { display:flex; align-items:center; gap:12px; }

/* Auto-save indicator */
.cws-status { display:inline-flex; align-items:center; gap:7px; font-family:var(--font-m); font-size:.68rem; color:var(--subtext); min-height:20px; }
.cws-status i { width:7px; height:7px; border-radius:50%; background:var(--muted); display:inline-block; transition:background .2s; }
.cws-status[data-state="saving"] i { background:var(--accent3); }
.cws-status[data-state="saved"]  i { background:#22c55e; }
.cws-status[data-state="error"]  { color:#be123c; }
.cws-status[data-state="error"] i { background:#be123c; }

/* Card */
.cws-card { background:var(--surface); border:1px solid var(--border); border-radius:var(--radius); box-shadow:var(--shadow); overflow:hidden; }

/* One grid shared by the add row, header and every service row so columns line up */
.cws-grid { display:grid; grid-template-columns: 170px minmax(0,1fr) 116px 88px; gap:8px; align-items:center; padding:0 14px; }

.cws-add { background:var(--surf2); border-bottom:1px solid var(--border); padding-top:12px; padding-bottom:12px; }
.cws-field {
  width:100%; padding:8px 10px; border:1px solid var(--border); border-radius:var(--radius-sm);
  background:#fff; color:var(--text); font-family:var(--font-m); font-size:.78rem; outline:none;
  transition:border-color .15s, box-shadow .15s;
}
.cws-catwrap .cws-field { padding-right:28px; }
.cws-field:focus { border-color:var(--accent); box-shadow:0 0 0 3px rgba(15,123,92,.1); }
.cws-field::placeholder { color:var(--subtext); opacity:.65; }

/* Toolbar / filter */
.cws-toolbar { display:flex; align-items:center; gap:14px; padding:12px 14px; border-bottom:1px solid var(--border); flex-wrap:wrap; }
.cws-filterbar { display:flex; align-items:center; gap:10px; flex:1; min-width:0; flex-wrap:wrap; }
.cws-filter-label { display:inline-flex; align-items:center; gap:6px; font-family:var(--font-m); font-size:.62rem; text-transform:uppercase; letter-spacing:.09em; color:var(--subtext); }
.cws-chips { display:flex; gap:8px; flex-wrap:wrap; min-width:0; }
.cws-chip {
  display:inline-flex; align-items:center; gap:8px; padding:6px 8px 6px 12px;
  border:1px solid var(--border2); background:#fff; color:var(--text); border-radius:8px;
  font-family:var(--font-h); font-size:.74rem; font-weight:600; letter-spacing:-.01em;
  cursor:pointer; user-select:none; box-shadow:0 1px 2px rgba(0,0,0,.07); transition:all .15s;
}
.cws-chip .n { font-family:var(--font-m); font-size:.64rem; font-weight:500; min-width:20px; text-align:center; padding:1px 6px; border-radius:5px; background:var(--surf3); color:var(--subtext2); transition:all .15s; }
.cws-chip:hover { border-color:var(--accent); color:var(--accent); background:rgba(15,123,92,.05); transform:translateY(-1px); box-shadow:0 3px 8px rgba(15,123,92,.16); }
.cws-chip:active { transform:translateY(0); box-shadow:0 1px 2px rgba(0,0,0,.07); }
.cws-chip:focus-visible { outline:none; box-shadow:0 0 0 3px rgba(15,123,92,.28); }
.cws-chip.on { background:var(--accent); border-color:var(--accent); color:#fff; box-shadow:0 2px 6px rgba(15,123,92,.32); }
.cws-chip.on .n { background:rgba(255,255,255,.22); color:#fff; }
.cws-chip.on:hover { background:#0a6649; border-color:#0a6649; color:#fff; transform:none; }
.cws-search { position:relative; width:210px; }
.cws-search svg { position:absolute; left:10px; top:50%; transform:translateY(-50%); color:var(--subtext); pointer-events:none; }
.cws-search input { padding-left:30px; }

/* Category dropdown (replaces the browser's native datalist popup) */
.cws-catwrap { position:relative; }
.cws-catwrap .caret { position:absolute; right:9px; top:50%; transform:translateY(-50%); color:var(--subtext); pointer-events:none; transition:transform .15s, color .15s; }
.cws-catwrap.open .caret { transform:translateY(-50%) rotate(180deg); color:var(--accent); }
.cws-pop { position:fixed; z-index:10000; display:block; background:#fff; border:1px solid var(--border); border-radius:10px; box-shadow:0 10px 28px rgba(0,0,0,.14), 0 2px 6px rgba(0,0,0,.06); padding:5px; max-height:264px; overflow-y:auto; }
.cws-pop[hidden] { display:none; }
.cws-pop-label { padding:6px 10px 4px; font-family:var(--font-m); font-size:.58rem; text-transform:uppercase; letter-spacing:.1em; color:var(--subtext); }
.cws-opt { display:flex; align-items:center; gap:8px; padding:8px 10px; border-radius:7px; cursor:pointer; font-family:var(--font-m); font-size:.72rem; text-transform:uppercase; letter-spacing:.03em; color:var(--text); }
.cws-opt .chk { width:14px; flex:none; display:inline-flex; color:var(--accent); }
.cws-opt .t { flex:1; min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.cws-opt .c { color:var(--subtext); font-size:.64rem; }
.cws-opt:hover, .cws-opt.act { background:var(--surf3); }
.cws-opt.cur { font-weight:600; }
.cws-opt.new { text-transform:none; color:var(--accent); background:rgba(15,123,92,.06); margin-top:3px; }
.cws-opt.new:hover, .cws-opt.new.act { background:rgba(15,123,92,.13); }

/* Column headers */
.cws-cols { padding-top:8px; padding-bottom:8px; border-bottom:1px solid var(--border); font-family:var(--font-m); font-size:.6rem; text-transform:uppercase; letter-spacing:.08em; color:var(--subtext); }
.cws-cols .r { text-align:right; padding-right:12px; }

/* Rows: inputs look like plain text until hovered / focused */
.cws-row { padding-top:3px; padding-bottom:3px; border-bottom:1px solid var(--surf3); transition:background .15s; position:relative; }
.cws-row:last-child { border-bottom:none; }
.cws-row:hover { background:var(--surf2); }
.cws-inp {
  width:100%; padding:7px 10px; border:1px solid transparent; border-radius:6px; background:transparent;
  color:var(--text); font-family:var(--font-h); font-size:.84rem; outline:none; transition:border-color .15s, background .15s, box-shadow .15s;
}
.cws-row:hover .cws-inp { border-color:var(--border); }
.cws-inp:focus { border-color:var(--accent) !important; background:#fff; box-shadow:0 0 0 3px rgba(15,123,92,.1); }
.cws-inp.cat   { padding-right:28px; font-family:var(--font-m); font-size:.68rem; color:var(--subtext2); text-transform:uppercase; letter-spacing:.04em; }
.cws-inp.price { font-family:var(--font-m); font-size:.8rem; text-align:right; padding-left:22px; -moz-appearance:textfield; }
.cws-inp.price::-webkit-outer-spin-button, .cws-inp.price::-webkit-inner-spin-button { -webkit-appearance:none; margin:0; }
.cws-price-wrap { position:relative; }
.cws-price-wrap::before { content:'₱'; position:absolute; left:10px; top:50%; transform:translateY(-50%); font-family:var(--font-m); font-size:.72rem; color:var(--subtext); pointer-events:none; }

.cws-row.hidden-svc .cws-inp { color:var(--subtext); }
.cws-row.hidden-svc .cws-inp.name { text-decoration:line-through; text-decoration-color:var(--border2); }
.cws-row.err .cws-inp { border-color:#fda4af; background:#fff7f8; }
.cws-row.just-added { animation:cwsFlash 1.6s ease; }
@keyframes cwsFlash { 0%,40%{ background:rgba(15,123,92,.12) } 100%{ background:transparent } }

/* Icon-only actions */
.cws-acts { display:flex; justify-content:flex-end; gap:2px; }
.cws-ico {
  width:30px; height:30px; display:inline-flex; align-items:center; justify-content:center;
  border:none; background:transparent; color:var(--subtext); border-radius:7px; cursor:pointer; transition:background .15s, color .15s;
}
.cws-ico:hover { background:var(--surf3); color:var(--text); }
.cws-ico.del:hover { background:#fff1f2; color:#be123c; }
.cws-ico.add { background:var(--accent); color:#fff; box-shadow:0 1px 3px rgba(15,123,92,.25); width:34px; height:34px; border-radius:var(--radius-sm); }
.cws-ico.add:hover { background:#0a6649; color:#fff; }
.cws-ico.is-off { color:var(--accent3); }

.cws-empty { padding:34px 16px; text-align:center; color:var(--subtext); font-family:var(--font-m); font-size:.75rem; }
.cws-foot { padding:9px 14px; border-top:1px solid var(--border); background:var(--surf2); font-family:var(--font-m); font-size:.66rem; color:var(--subtext); }
.cws-toast { position:fixed; top:68px; right:22px; z-index:9999; max-width:340px; }
.sr-only { position:absolute; width:1px; height:1px; overflow:hidden; clip:rect(0,0,0,0); white-space:nowrap; }

@media (max-width: 720px) {
  .cws-grid { grid-template-columns: minmax(0,1fr) 88px; row-gap:4px; }
  .cws-grid > .c-cat, .cws-grid > .c-name { grid-column: 1 / -1; }
  .cws-row { padding-top:8px; padding-bottom:8px; }
  .cws-cols { display:none; }
  .cws-search { width:100%; }
}
</style>

<div class="cws">

  <div class="cws-head">
    <div>
      <h1>Manage Services</h1>
      <p>Hero Carwash — edits save automatically and show up in the Sales Report's Services search.</p>
    </div>
    <div class="cws-head-right">
      <span class="cws-status" id="cws-status" data-state="idle" role="status" aria-live="polite"><i></i><span>Changes save automatically</span></span>
      <a href="h_carwash_sales_report.php" class="btn btn-ghost btn-sm">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
        Sales Report
      </a>
    </div>
  </div>

  <div class="cws-card">

    <!-- Add new service (same column grid as the list) -->
    <div class="cws-grid cws-add">
      <div class="c-cat cws-catwrap">
        <input type="text" id="add-category" class="cws-field" placeholder="Category" aria-label="Category" autocomplete="off">
        <svg class="caret" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>
      </div>
      <input type="text" id="add-name" class="cws-field c-name" placeholder="New service name" aria-label="Service name" autocomplete="off">
      <input type="number" id="add-price" class="cws-field" step="0.01" min="0" inputmode="decimal" placeholder="Price" aria-label="Price" style="text-align:right">
      <div class="cws-acts">
        <button type="button" class="cws-ico add" id="add-btn" title="Add service" aria-label="Add service">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg>
        </button>
      </div>
    </div>

    <!-- Filter chips + search -->
    <div class="cws-toolbar">
      <div class="cws-filterbar">
        <span class="cws-filter-label"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 3H2l8 9.5V19l4 2v-8.5L22 3z"/></svg>Filter</span>
        <div class="cws-chips" id="cws-chips" role="group" aria-label="Filter by category"></div>
      </div>
      <div class="cws-search">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
        <input type="text" id="cws-search-input" class="cws-field" placeholder="Search services" aria-label="Search services" autocomplete="off">
      </div>
    </div>

    <div class="cws-grid cws-cols">
      <div>Category</div><div>Service</div><div class="r">Price</div><div class="sr-only">Actions</div>
    </div>

    <div id="cws-body"></div>
    <div class="cws-foot" id="cws-count"></div>
  </div>
</div>

<script>
(function () {
  const ENDPOINT = 'carwash_services.php';
  const SAVE_DELAY = 700; // ms of typing-pause before a row auto-saves

  const state = { services: <?= $servicesJson ?>, filter: 'All', q: '' };

  const ICON_EYE = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>';
  const ICON_EYE_OFF = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.9 17.9A10.1 10.1 0 0 1 12 19c-6.4 0-10-7-10-7a18 18 0 0 1 5.1-5.9M9.9 4.2A9.7 9.7 0 0 1 12 4c6.4 0 10 7 10 7a18 18 0 0 1-2.2 3.2M1 1l22 22M14.1 14.1a3 3 0 1 1-4.2-4.2"/></svg>';
  const ICON_CARET = '<svg class="caret" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>';
  const ICON_CHECK = '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>';
  const ICON_TRASH = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18M8 6V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v2M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6M10 11v6M14 11v6"/></svg>';

  const $body  = document.getElementById('cws-body');
  const $chips = document.getElementById('cws-chips');
  const $count = document.getElementById('cws-count');
  const $status = document.getElementById('cws-status');

  const find = id => state.services.find(s => s.id === id);

  /* ── Toast (errors / confirmations that need attention) ── */
  function toast(msg, type) {
    const t = document.createElement('div');
    t.className = 'flash flash-' + (type || 'error') + ' cws-toast';
    t.textContent = msg;
    document.body.appendChild(t);
    setTimeout(() => t.remove(), 4000);
  }

  async function post(fields, opts) {
    const fd = new FormData();
    Object.keys(fields).forEach(k => fd.append(k, fields[k]));
    const res = await fetch(ENDPOINT, Object.assign({ method: 'POST', body: fd }, opts || {}));
    return res.json();
  }

  /* ── Auto-save machinery ─────────────────────────────── */
  const queue  = new Map();   // id -> { timer, inflight, dirty }
  const errors = new Map();   // id -> message

  function setStatus(stateName, text) {
    $status.dataset.state = stateName;
    $status.lastElementChild.textContent = text;
  }
  function refreshStatus() {
    if (errors.size) { setStatus('error', 'Not saved — ' + errors.values().next().value); return; }
    const busy = [...queue.values()].some(q => q.timer || q.inflight || q.dirty);
    if (busy) setStatus('saving', 'Saving…');
    else setStatus('saved', 'All changes saved');
  }
  function markRow(id) {
    const tr = $body.querySelector('[data-id="' + id + '"]');
    if (!tr) return;
    tr.classList.toggle('err', errors.has(id));
    tr.title = errors.get(id) || '';
  }

  function scheduleSave(id, immediate) {
    const q = queue.get(id) || {};
    queue.set(id, q);
    clearTimeout(q.timer);
    q.timer = setTimeout(() => runSave(id), immediate ? 0 : SAVE_DELAY);
    refreshStatus();
  }

  async function runSave(id) {
    const q = queue.get(id);
    if (!q) return;
    q.timer = null;
    const s = find(id);
    if (!s) { queue.delete(id); refreshStatus(); return; }

    if (!s.name.trim()) {            // never write a blank name
      errors.set(id, 'service name is required');
      markRow(id); refreshStatus(); return;
    }
    if (q.inflight) { q.dirty = true; return; }   // re-run once the current request lands

    q.inflight = true; q.dirty = false;
    refreshStatus();
    try {
      const data = await post({
        ajax_update: 1, id: s.id, category: s.category.trim(), name: s.name.trim(), price: s.price
      }, { keepalive: true });
      if (data.ok) errors.delete(id);
      else errors.set(id, data.msg || 'could not save');
    } catch (e) {
      errors.set(id, 'connection problem');
    }
    q.inflight = false;
    markRow(id);
    if (q.dirty) { q.dirty = false; runSave(id); return; }
    if (!q.timer) queue.delete(id);
    refreshStatus();
  }

  // Don't lose a half-finished edit if the tab is closed / navigated away.
  function flushAll() {
    queue.forEach((q, id) => { if (q.timer) { clearTimeout(q.timer); runSave(id); } });
  }
  window.addEventListener('pagehide', flushAll);
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') flushAll(); });

  /* ── Rendering ───────────────────────────────────────── */
  function categories() {
    const out = [];
    state.services.forEach(s => { const c = s.category.trim(); if (c && !out.includes(c)) out.push(c); });
    return out;
  }

  function catCounts() {
    const m = new Map();
    state.services.forEach(s => { const c = s.category.trim(); if (c) m.set(c, (m.get(c) || 0) + 1); });
    return m;
  }

  function renderChips() {
    const counts = catCounts();
    const cats = [...counts.keys()];
    if (state.filter !== 'All' && !cats.includes(state.filter)) state.filter = 'All';
    $chips.innerHTML = '';
    ['All'].concat(cats).forEach(c => {
      const b = document.createElement('button');
      b.type = 'button';
      b.className = 'cws-chip' + (c === state.filter ? ' on' : '');
      b.setAttribute('aria-pressed', c === state.filter ? 'true' : 'false');
      b.title = c === 'All' ? 'Show all services' : 'Show only ' + c;
      const t = document.createElement('span'); t.textContent = c;
      const n = document.createElement('span'); n.className = 'n'; n.textContent = c === 'All' ? state.services.length : counts.get(c);
      b.append(t, n);
      b.onclick = () => { state.filter = c; renderChips(); renderRows(); };
      $chips.appendChild(b);
    });
  }

  /* ── Category dropdown ─────────────────────────────────
     Lists every category (not just ones matching the text),
     pick with mouse or arrow keys, or type a brand-new one. */
  const $pop = document.createElement('div');
  $pop.className = 'cws-pop'; $pop.hidden = true; $pop.setAttribute('role', 'listbox');
  document.body.appendChild($pop);
  let pk = null;   // { input, wrap, items, idx }

  function openPicker(input) {
    pk = { input: input, wrap: input.parentElement, items: [], idx: -1 };
    pk.wrap.classList.add('open');
    renderPicker(true);
    $pop.hidden = false;
    positionPicker();
  }
  function closePicker() {
    if (!pk) return;
    pk.wrap.classList.remove('open');
    pk = null; $pop.hidden = true;
  }
  function renderPicker(initial) {
    const val = pk.input.value.trim(), low = val.toLowerCase();
    const counts = catCounts(), all = [...counts.keys()];
    const exact = all.find(c => c.toLowerCase() === low);
    // holding a real category (or empty) → show all of them; typing something else → narrow the list
    const list = (!val || exact) ? all : all.filter(c => c.toLowerCase().includes(low));
    pk.items = list.map(c => ({ value: c, count: counts.get(c), cur: c === exact }));
    if (val && !exact) pk.items.push({ value: val, isNew: true });
    pk.idx = initial ? pk.items.findIndex(i => i.cur) : -1;

    $pop.innerHTML = '';
    if (list.length) $pop.appendChild(el('div', { className: 'cws-pop-label', textContent: 'Categories' }));
    pk.items.forEach((it, i) => {
      const d = el('div', { className: 'cws-opt' + (it.cur ? ' cur' : '') + (it.isNew ? ' new' : '') });
      d.setAttribute('role', 'option');
      if (it.isNew) d.innerHTML = '<span class="chk">+</span><span class="t"></span>';
      else d.innerHTML = '<span class="chk">' + (it.cur ? ICON_CHECK : '') + '</span><span class="t"></span><span class="c"></span>';
      d.querySelector('.t').textContent = it.isNew ? 'Use “' + it.value + '” as a new category' : it.value;
      if (!it.isNew) d.querySelector('.c').textContent = it.count;
      d.addEventListener('mousedown', e => { e.preventDefault(); pickItem(it); });   // mousedown keeps the input focused
      $pop.appendChild(d);
    });
    paintActive();
  }
  function paintActive() {
    [...$pop.querySelectorAll('.cws-opt')].forEach((d, i) => d.classList.toggle('act', i === pk.idx));
    const a = $pop.querySelector('.cws-opt.act'); if (a) a.scrollIntoView({ block: 'nearest' });
  }
  function positionPicker() {
    if (!pk) return;
    const r = pk.input.getBoundingClientRect();
    const w = Math.max(r.width, 240);
    $pop.style.width = w + 'px';
    $pop.style.left = Math.max(8, Math.min(r.left, window.innerWidth - w - 8)) + 'px';
    const h = $pop.offsetHeight;
    const below = r.bottom + 6, fits = below + h <= window.innerHeight - 8;
    $pop.style.top = (fits || r.top - h - 6 < 8 ? below : r.top - h - 6) + 'px';
  }
  function pickItem(it) {
    const input = pk.input, isAdd = input.id === 'add-category';
    input.value = it.value;
    closePicker();
    input.dispatchEvent(new Event('input',  { bubbles: true }));   // existing handlers update state + auto-save
    input.dispatchEvent(new Event('change', { bubbles: true }));
    if (isAdd) document.getElementById('add-name').focus();
  }
  function attachPicker(input) {
    input.addEventListener('focus', () => { if (!pk || pk.input !== input) { closePicker(); openPicker(input); } });
    input.addEventListener('click', () => { if (!pk) openPicker(input); });          // re-open after Esc
    input.addEventListener('input', () => {
      if (!pk || pk.input !== input) openPicker(input);
      renderPicker(false); positionPicker();
    });
    input.addEventListener('blur', () => { if (pk && pk.input === input) closePicker(); });
    input.addEventListener('keydown', e => {
      if (!pk || pk.input !== input) {
        if (e.key === 'ArrowDown') { e.preventDefault(); e.stopImmediatePropagation(); openPicker(input); }
        return;
      }
      const n = pk.items.length;
      if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && n) {
        e.preventDefault(); e.stopImmediatePropagation();
        pk.idx = e.key === 'ArrowDown' ? (pk.idx + 1) % n : (pk.idx - 1 + n) % n;
        paintActive();
      } else if (e.key === 'Enter' && pk.idx >= 0) {
        e.preventDefault(); e.stopImmediatePropagation(); pickItem(pk.items[pk.idx]);
      } else if (e.key === 'Escape') {
        e.stopImmediatePropagation(); closePicker();
      } else if (e.key === 'Tab') { closePicker(); }
    });
  }
  window.addEventListener('resize', closePicker);
  window.addEventListener('scroll', e => { if (pk && !$pop.contains(e.target)) closePicker(); }, true);

  function el(tag, props, html) {
    const e = document.createElement(tag);
    if (props) Object.assign(e, props);
    if (html) e.innerHTML = html;
    return e;
  }

  function buildRow(s) {
    const tr = el('div', { className: 'cws-grid cws-row' + (s.is_active ? '' : ' hidden-svc') });
    tr.dataset.id = s.id;

    const cat = el('input', { className: 'cws-inp cat', type: 'text', value: s.category });
    cat.setAttribute('aria-label', 'Category'); cat.autocomplete = 'off';
    const catCell = el('div', { className: 'c-cat cws-catwrap' });
    catCell.appendChild(cat); catCell.insertAdjacentHTML('beforeend', ICON_CARET);
    attachPicker(cat);   // registered first so its Enter/arrow handling wins

    const name = el('input', { className: 'cws-inp name c-name', type: 'text', value: s.name });
    name.setAttribute('aria-label', 'Service name');

    const priceWrap = el('div', { className: 'cws-price-wrap' });
    const price = el('input', { className: 'cws-inp price', type: 'number', value: Number(s.price).toFixed(2) });
    price.step = '0.01'; price.min = '0'; price.setAttribute('inputmode', 'decimal'); price.setAttribute('aria-label', 'Price');
    priceWrap.appendChild(price);

    // typing → update state now, save after a short pause; leaving the field saves immediately
    [[cat, 'category'], [name, 'name'], [price, 'price']].forEach(([inp, key]) => {
      inp.addEventListener('input', () => {
        const row = find(s.id); if (!row) return;
        row[key] = key === 'price' ? (parseFloat(inp.value) || 0) : inp.value;
        if (key === 'name' && inp.value.trim()) { errors.delete(s.id); markRow(s.id); }
        scheduleSave(s.id, false);
      });
      inp.addEventListener('blur', () => {
        if (key === 'price') inp.value = (parseFloat(inp.value) || 0).toFixed(2);
        const q = queue.get(s.id);
        if (q && q.timer) scheduleSave(s.id, true);
      });
      inp.addEventListener('keydown', e => { if (e.key === 'Enter') inp.blur(); });
    });

    // category edits can move the row to another filter bucket — refresh once the field is committed
    cat.addEventListener('change', () => { if (queue.get(s.id)) scheduleSave(s.id, true); renderChips(); renderRows(); });

    const acts = el('div', { className: 'cws-acts' });
    const tog = el('button', {
      type: 'button', className: 'cws-ico' + (s.is_active ? '' : ' is-off'),
      title: s.is_active ? 'Hide from Sales Report' : 'Show in Sales Report'
    }, s.is_active ? ICON_EYE : ICON_EYE_OFF);
    tog.setAttribute('aria-label', tog.title);
    tog.onclick = () => toggleService(s.id);

    const del = el('button', { type: 'button', className: 'cws-ico del', title: 'Delete service' }, ICON_TRASH);
    del.setAttribute('aria-label', 'Delete service');
    del.onclick = () => deleteService(s.id);
    acts.append(tog, del);

    tr.append(catCell, name, priceWrap, acts);
    if (errors.has(s.id)) { tr.classList.add('err'); tr.title = errors.get(s.id); }
    return tr;
  }

  function renderRows() {
    const q = state.q.trim().toLowerCase();
    const list = state.services.filter(s =>
      (state.filter === 'All' || s.category.trim() === state.filter) &&
      (!q || (s.category + ' ' + s.name).toLowerCase().includes(q))
    );
    $body.innerHTML = '';
    if (!list.length) {
      $body.appendChild(el('div', { className: 'cws-empty', textContent:
        state.services.length ? 'No services match.' : 'No services yet — add your first one above.' }));
    } else {
      const frag = document.createDocumentFragment();
      list.forEach(s => frag.appendChild(buildRow(s)));
      $body.appendChild(frag);
    }
    const hidden = state.services.filter(s => !s.is_active).length;
    $count.textContent = list.length + ' of ' + state.services.length + ' shown' + (hidden ? ' · ' + hidden + ' hidden' : '');
  }

  /* ── Actions ─────────────────────────────────────────── */
  async function toggleService(id) {
    const s = find(id); if (!s) return;
    const next = s.is_active ? 0 : 1;
    s.is_active = next; renderRows();                // optimistic
    try {
      const data = await post({ ajax_toggle: 1, id: id, active: next });
      if (!data.ok) throw new Error(data.msg || 'Could not update.');
    } catch (e) {
      s.is_active = next ? 0 : 1; renderRows();
      toast(e.message || 'Could not update.');
    }
  }

  async function deleteService(id) {
    const s = find(id); if (!s) return;
    if (!confirm('Delete "' + s.name + '" permanently? This cannot be undone.')) return;
    try {
      const data = await post({ ajax_delete: 1, id: id });
      if (!data.ok) throw new Error(data.msg || 'Could not delete.');
      const q = queue.get(id); if (q) { clearTimeout(q.timer); queue.delete(id); }
      errors.delete(id);
      state.services = state.services.filter(x => x.id !== id);
      renderChips(); renderRows(); refreshStatus();
    } catch (e) { toast(e.message || 'Could not delete.'); }
  }

  const $addCat = document.getElementById('add-category');
  const $addName = document.getElementById('add-name');
  const $addPrice = document.getElementById('add-price');
  let adding = false;

  async function addService() {
    if (adding) return;
    const name = $addName.value.trim();
    if (!name) { $addName.focus(); toast('Enter a service name first.'); return; }
    adding = true;
    try {
      const data = await post({
        ajax_add: 1, category: $addCat.value.trim() || 'ADD-ONS / OTHERS',
        name: name, price: parseFloat($addPrice.value) || 0
      });
      if (!data.ok) throw new Error(data.msg || 'Could not add service.');
      const row = data.row;
      const i = state.services.findIndex(s => s.id === row.id);   // name already existed → server updated it
      if (i >= 0) state.services[i] = row; else state.services.push(row);

      state.filter = 'All'; state.q = '';
      document.getElementById('cws-search-input').value = '';
      $addName.value = ''; $addPrice.value = '';                  // keep the category for quick back-to-back entry
      renderChips(); renderRows();
      const tr = $body.querySelector('[data-id="' + row.id + '"]');
      if (tr) { tr.classList.add('just-added'); tr.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); }
      $addName.focus();
    } catch (e) { toast(e.message || 'Could not add service.'); }
    adding = false;
  }

  attachPicker($addCat);
  document.getElementById('add-btn').onclick = addService;
  [$addCat, $addName, $addPrice].forEach(i => i.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); addService(); } }));
  document.getElementById('cws-search-input').addEventListener('input', e => { state.q = e.target.value; renderRows(); });

  renderChips();
  renderRows();
})();
</script>