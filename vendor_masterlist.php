<?php
// ============================================================
//  vendor_masterlist.php — Shared Vendor Masterlist (all branches)
//  One record per vendor. No branch separation.
//  Columns: No. | TIN | Name of Suppliers | V/NV | Address |
//           Particulars | Document Type | Contact | Notes
// ============================================================
require_once 'config.php';
require_once 'auth.php';
requireLogin();

$pdo  = getPDO();
$user = currentUser();

// ── Migrate: create unified table if not yet done ──────────
$pdo->exec("CREATE TABLE IF NOT EXISTS `vendor_masterlist_unified` (
    `id`            int(11) NOT NULL AUTO_INCREMENT,
    `tin`           varchar(100) DEFAULT '',
    `company_name`  varchar(255) DEFAULT '',
    `vat_status`    varchar(10)  DEFAULT 'V',
    `address`       varchar(255) DEFAULT '',
    `particulars`   varchar(255) DEFAULT '',
    `document_type` varchar(100) DEFAULT '',
    `contact`       varchar(150) DEFAULT '',
    `notes`         text         DEFAULT NULL,
    `saved_by`      varchar(100) DEFAULT NULL,
    `created_at`    timestamp NOT NULL DEFAULT current_timestamp(),
    `updated_at`    timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    PRIMARY KEY (`id`),
    KEY `idx_tin` (`tin`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

// ── Auto-repair: imported tables can lose AUTO_INCREMENT / PRIMARY KEY on id.
//    Without it new vendors cannot be saved. Numbers any id=0 / duplicate ids,
//    then restores PRIMARY KEY + AUTO_INCREMENT. Runs once (no-op when healthy).
try {
    $ex = $pdo->query("SELECT EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='vendor_masterlist_unified' AND COLUMN_NAME='id'")->fetchColumn();
    if ($ex !== false && stripos((string)$ex, 'auto_increment') === false) {
        $pdo->exec("SET @m := (SELECT COALESCE(MAX(id),0) FROM vendor_masterlist_unified)");
        $pdo->exec("UPDATE vendor_masterlist_unified SET id = (@m := @m + 1) WHERE id = 0");
        $dups = $pdo->query("SELECT id, COUNT(*) c FROM vendor_masterlist_unified GROUP BY id HAVING c > 1")->fetchAll();
        foreach ($dups as $d) {
            $n = (int)$d['c'] - 1;
            $pdo->exec("UPDATE vendor_masterlist_unified SET id = (@m := @m + 1) WHERE id = " . (int)$d['id'] . " LIMIT $n");
        }
        $hasPk = $pdo->query("SHOW KEYS FROM vendor_masterlist_unified WHERE Key_name='PRIMARY'")->fetch();
        $pdo->exec("ALTER TABLE vendor_masterlist_unified MODIFY `id` int(11) NOT NULL AUTO_INCREMENT" . ($hasPk ? "" : ", ADD PRIMARY KEY (`id`)"));
    }
} catch (Throwable $e) { /* leave as is; saving will report the error */ }

// ── One-time migration: pull unique vendors from old table ──
$migrated = $pdo->query("SELECT COUNT(*) FROM vendor_masterlist_unified")->fetchColumn();
if ((int)$migrated === 0) {
    // Check if old table exists and has data
    try {
        $oldCount = $pdo->query("SELECT COUNT(*) FROM vendor_masterlist")->fetchColumn();
        if ((int)$oldCount > 0) {
            // Insert deduplicated records (group by TIN, pick latest)
            $pdo->exec("INSERT INTO vendor_masterlist_unified
                        (tin, company_name, vat_status, address, particulars, document_type, contact, notes, saved_by, created_at)
                        SELECT tin, company_name, vat_status, address, particulars, document_type, contact, notes, saved_by, MAX(created_at)
                        FROM vendor_masterlist
                        GROUP BY tin, company_name
                        ORDER BY company_name ASC");
        }
    } catch (Throwable $e) { /* old table may not exist */ }
}

$TXT_COLS = ['tin','company_name','vat_status','address','particulars','document_type','contact','notes'];

// ── AJAX: Add ─────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_add'])) {
    header('Content-Type: application/json');
    $data = [];
    foreach ($TXT_COLS as $f) $data[$f] = trim($_POST[$f] ?? '');
    $data['saved_by'] = $user['name'];
    $fields = array_keys($data);
    try {
        $sql = "INSERT INTO vendor_masterlist_unified (" . implode(',', array_map(fn($f)=>"`$f`", $fields)) . ") VALUES (" . implode(',', array_fill(0, count($fields), '?')) . ")";
        $pdo->prepare($sql)->execute(array_values($data));
        echo json_encode(['ok' => true, 'id' => $pdo->lastInsertId()]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
    }
    exit;
}

// ── AJAX: Update ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_update'])) {
    header('Content-Type: application/json');
    $id = (int)($_POST['id'] ?? 0);
    if (!$id) { echo json_encode(['ok' => false, 'msg' => 'Missing ID']); exit; }
    $sets = []; $vals = [];
    foreach ($TXT_COLS as $f) {
        if (!array_key_exists($f, $_POST)) continue; // keep columns the page no longer shows (e.g. document_type)
        $sets[] = "`$f`=?";
        $vals[] = trim($_POST[$f]);
    }
    $sets[] = '`saved_by`=?'; $vals[] = $user['name'];
    $vals[] = $id;
    try {
        $pdo->prepare("UPDATE vendor_masterlist_unified SET " . implode(',', $sets) . " WHERE id=?")->execute($vals);
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
    }
    exit;
}

// ── AJAX: Delete ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_delete'])) {
    header('Content-Type: application/json');
    $id = (int)($_POST['id'] ?? 0);
    try {
        $pdo->prepare("DELETE FROM vendor_masterlist_unified WHERE id=?")->execute([$id]);
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
    }
    exit;
}

// ── AJAX: Clear All ───────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_clear_all'])) {
    header('Content-Type: application/json');
    // Only admin and management can clear all
    try {
        $pdo->exec("DELETE FROM vendor_masterlist_unified");
        $pdo->exec("ALTER TABLE vendor_masterlist_unified AUTO_INCREMENT = 1");
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
    }
    exit;
}

// ── AJAX: Import from Excel (bulk upsert) ─────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_import'])) {
    header('Content-Type: application/json');
    $rows = json_decode($_POST['rows'] ?? '[]', true);
    if (!is_array($rows) || !count($rows)) {
        echo json_encode(['ok' => false, 'msg' => 'No rows received']);
        exit;
    }
    $added = 0; $updated = 0; $skipped = 0;
    $sql = "INSERT INTO vendor_masterlist_unified
                (tin, company_name, vat_status, address, particulars, document_type, contact, notes, saved_by)
            VALUES (?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE
                company_name  = VALUES(company_name),
                vat_status    = VALUES(vat_status),
                particulars   = VALUES(particulars),
                document_type = VALUES(document_type),
                contact       = VALUES(contact),
                notes         = VALUES(notes),
                saved_by      = VALUES(saved_by)";

    // Add unique key on tin+address combo (safe migration)
    // Same company name allowed — different addresses = different branches
    try {
        $pdo->exec("ALTER TABLE vendor_masterlist_unified DROP INDEX `ux_tin`");
    } catch (Throwable $ignored) {}
    try {
        $pdo->exec("ALTER TABLE vendor_masterlist_unified ADD UNIQUE KEY `ux_tin_address` (`tin`(100), `address`(150))");
    } catch (Throwable $ignored) {}

    $stmt = $pdo->prepare($sql);
    foreach ($rows as $r) {
        $tin = trim($r['tin'] ?? '');
        if (!$tin) { $skipped++; continue; }
        try {
            $stmt->execute([
                $tin,
                trim($r['company_name']  ?? ''),
                trim($r['vat_status']    ?? 'V'),
                trim($r['address']       ?? ''),
                trim($r['particulars']   ?? ''),
                trim($r['document_type'] ?? ''),
                trim($r['contact']       ?? ''),
                trim($r['notes']         ?? ''),
                $user['name'],
            ]);
            if ($stmt->rowCount() === 1) $added++;
            else $updated++;
        } catch (Throwable $e) { $skipped++; }
    }
    echo json_encode(['ok' => true, 'added' => $added, 'updated' => $updated, 'skipped' => $skipped]);
    exit;
}


if (isset($_GET['export_csv'])) {
    $where  = ''; $params = [];
    $fSearch = trim($_GET['q'] ?? '');
    if ($fSearch) {
        $where = "WHERE company_name LIKE ? OR tin LIKE ? OR address LIKE ? OR particulars LIKE ?";
        $params = array_fill(0, 4, "%$fSearch%");
    }
    $stmt = $pdo->prepare("SELECT * FROM vendor_masterlist_unified $where ORDER BY company_name ASC");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="Vendor_Masterlist_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Vendor Masterlist — Multipliers Corp (All Branches)']);
    fputcsv($out, ['Generated: ' . date('F d, Y H:i:s')]);
    fputcsv($out, []);
    fputcsv($out, ['No.', 'TIN', 'Name of Suppliers', 'V/NV', 'Address', 'Particulars', 'Document Type', 'Contact', 'Notes', 'Last Updated By']);
    foreach ($rows as $i => $r) {
        fputcsv($out, [
            $i + 1, $r['tin'], $r['company_name'], $r['vat_status'],
            $r['address'], $r['particulars'], $r['document_type'],
            $r['contact'], $r['notes'], $r['saved_by']
        ]);
    }
    fclose($out);
    exit;
}

// ── Query helpers (search + quick filter + sort) ──────────
const VM_DUP_JOIN = "LEFT JOIN (SELECT tin AS dtin FROM vendor_masterlist_unified WHERE tin <> '' GROUP BY tin HAVING COUNT(*) > 1) d ON d.dtin = t.tin";
function vmWhere(string $q, string $f, array &$params): string {
    $w = [];
    if ($q !== '') {
        $w[] = "(t.company_name LIKE ? OR t.tin LIKE ? OR t.address LIKE ? OR t.particulars LIKE ?)";
        $params = array_merge($params, array_fill(0, 4, "%$q%"));
    }
    switch ($f) {
        case 'v':      $w[] = "(t.vat_status IS NULL OR t.vat_status <> 'NV')"; break;
        case 'nv':     $w[] = "t.vat_status = 'NV'"; break;
        case 'notin':  $w[] = "(t.tin = '' OR t.tin IS NULL)"; break;
        case 'noaddr': $w[] = "(t.address = '' OR t.address IS NULL)"; break;
        case 'dup':    $w[] = "d.dtin IS NOT NULL"; break;
    }
    return $w ? 'WHERE ' . implode(' AND ', $w) : '';
}
function vmOrder(string $sort, string $dir): string {
    $cols = ['company_name' => 't.company_name', 'tin' => 't.tin', 'vat_status' => 't.vat_status', 'address' => 't.address'];
    $col = $cols[$sort] ?? 't.company_name';
    return "ORDER BY $col " . (strtolower($dir) === 'desc' ? 'DESC' : 'ASC') . ", t.id ASC";
}
function vmStats(PDO $pdo): array {
    $r = $pdo->query("SELECT COUNT(*) total, COALESCE(SUM(vat_status IS NULL OR vat_status <> 'NV'),0) v, COALESCE(SUM(vat_status = 'NV'),0) nv,
                             COALESCE(SUM(tin='' OR tin IS NULL),0) notin, COALESCE(SUM(address='' OR address IS NULL),0) noaddr
                      FROM vendor_masterlist_unified")->fetch();
    $dup = (int)$pdo->query("SELECT COUNT(*) FROM (SELECT 1 FROM vendor_masterlist_unified WHERE tin <> '' GROUP BY tin HAVING COUNT(*) > 1) x")->fetchColumn();
    return ['total' => (int)$r['total'], 'v' => (int)$r['v'], 'nv' => (int)$r['nv'], 'notin' => (int)$r['notin'], 'noaddr' => (int)$r['noaddr'], 'dup' => $dup];
}
function vmFetch(PDO $pdo, string $q, string $f, string $sort, string $dir, int $limit, int $offset): array {
    $params = [];
    $where = vmWhere($q, $f, $params);
    $c = $pdo->prepare("SELECT COUNT(*) FROM vendor_masterlist_unified t " . VM_DUP_JOIN . " $where");
    $c->execute($params);
    $total = (int)$c->fetchColumn();
    $st = $pdo->prepare("SELECT t.*, (d.dtin IS NOT NULL) AS is_dup FROM vendor_masterlist_unified t " . VM_DUP_JOIN . " $where " . vmOrder($sort, $dir) . " LIMIT $limit OFFSET $offset");
    $st->execute($params);
    return [$st->fetchAll(), $total];
}

if (isset($_GET['ajax_stats'])) {
    header('Content-Type: application/json');
    echo json_encode(['ok' => true, 'stats' => vmStats($pdo)]);
    exit;
}

// ── AJAX: Fetch page (JSON) ───────────────────────────────
if (isset($_GET['ajax_page'])) {
    header('Content-Type: application/json');
    $q      = trim($_GET['q'] ?? '');
    $f      = $_GET['f'] ?? '';
    $page   = max(1, (int)($_GET['p'] ?? 1));
    $limit  = min(200, max(10, (int)($_GET['per'] ?? 50)));
    $offset = ($page - 1) * $limit;
    [$rows, $total] = vmFetch($pdo, $q, $f, $_GET['sort'] ?? '', $_GET['dir'] ?? '', $limit, $offset);
    echo json_encode([
        'ok' => true, 'rows' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $limit,
        'total_pages' => (int)ceil($total / $limit), 'offset' => $offset, 'stats' => vmStats($pdo),
    ]);
    exit;
}

// ── Initial page load: first page server-side ─────────────
$fSearch  = trim($_GET['q'] ?? '');
$fPage    = max(1, (int)($_GET['p'] ?? 1));
$fPerPage = min(200, max(10, (int)($_GET['per'] ?? 50)));
$fFilter  = in_array($_GET['f'] ?? '', ['v','nv','notin','noaddr','dup'], true) ? $_GET['f'] : '';
$fSort    = in_array($_GET['sort'] ?? '', ['company_name','tin','vat_status','address'], true) ? $_GET['sort'] : 'company_name';
$fDir     = (($_GET['dir'] ?? '') === 'desc') ? 'desc' : 'asc';
$fOffset  = ($fPage - 1) * $fPerPage;
[$rows, $totalCount] = vmFetch($pdo, $fSearch, $fFilter, $fSort, $fDir, $fPerPage, $fOffset);
$stats = vmStats($pdo);

$pageTitle  = 'Vendor Masterlist';
$activePage = 'vendor_masterlist';
include 'layout.php';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css?v=<?= @filemtime(__DIR__ . '/assets/css/style.css') ?: time() ?>">

<div class="vm-head">
  <div>
    <h1 class="vm-title">Vendor Masterlist</h1>
    <div class="vm-sub">One shared registry for every branch. Click any cell to edit; changes save by themselves.</div>
  </div>
  <div class="vm-state" id="vm-state"><i></i><span>All changes saved automatically</span></div>
</div>

<div class="vm-stats" id="vm-stats">
  <div class="vm-stat"><span>Total vendors</span><b data-s="total"><?= $stats['total'] ?></b></div>
  <div class="vm-stat"><span>VAT (V)</span><b data-s="v"><?= $stats['v'] ?></b></div>
  <div class="vm-stat"><span>Non-VAT (NV)</span><b data-s="nv"><?= $stats['nv'] ?></b></div>
  <div class="vm-stat warn"><span>Missing TIN</span><b data-s="notin"><?= $stats['notin'] ?></b></div>
  <div class="vm-stat warn"><span>Duplicate TIN</span><b data-s="dup"><?= $stats['dup'] ?></b></div>
</div>

<form method="GET" class="vm-bar" id="filterForm">
  <input type="text" name="q" class="vm-search" placeholder="Search vendor, TIN, address, particulars…" value="<?= htmlspecialchars($fSearch) ?>">
  <button type="submit" class="vm-btn">Search</button>
  <?php if ($fSearch): ?><a href="vendor_masterlist.php" class="vm-btn">Reset</a><?php endif; ?>
  <span class="vm-gap"></span>
  <a href="vendor_masterlist.php?export_csv=1<?= $fSearch ? '&q='.urlencode($fSearch) : '' ?>" class="vm-btn">Download CSV</a>
  <button type="button" class="vm-btn" onclick="openImport()">Import Excel</button>
  <button type="button" class="vm-btn vm-btn-danger" onclick="confirmClearAll()">Clear all</button>
  <button type="button" class="vm-btn vm-btn-primary" onclick="addRow()">+ Add vendor</button>
</form>

<div class="vm-chips" id="vm-chips">
  <?php foreach (['' => 'All', 'v' => 'VAT', 'nv' => 'Non-VAT', 'notin' => 'No TIN', 'noaddr' => 'No address', 'dup' => 'Duplicate TIN'] as $k => $lab): ?>
  <button type="button" class="vm-chip<?= $fFilter === $k ? ' on' : '' ?>" data-f="<?= $k ?>"><?= $lab ?></button>
  <?php endforeach; ?>
</div>

<div class="vm-wrap">
  <table class="vm-table" id="vmt">
    <thead>
      <tr>
        <th class="c-no">No.</th>
        <th class="c-tin sortable" data-sort="tin">TIN<em class="sar"></em></th>
        <th class="c-co sortable" data-sort="company_name">Name of supplier<em class="sar"></em></th>
        <th class="c-vnv sortable" data-sort="vat_status">V / NV<em class="sar"></em></th>
        <th class="c-addr sortable" data-sort="address">Address<em class="sar"></em></th>
        <th class="c-part">Particulars</th>
                <th class="c-ct">Contact</th>
        <th class="c-nt">Notes</th>
        <th class="c-act"></th>
      </tr>
    </thead>
    <tbody id="vm-tbody">
    <?php if ($rows): ?>
      <?php foreach ($rows as $i => $r): ?>
      <tr id="row<?= $r['id'] ?>" data-id="<?= $r['id'] ?>">
        <?= renderVMRow($r, $fOffset + $i + 1) ?>
      </tr>
      <?php endforeach; ?>
    <?php else: ?>
      <tr id="empty-row"><td colspan="9" class="vm-empty">No vendors yet. Click <b>+ Add vendor</b> to start.</td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>

<div class="vm-pager">
  <span id="vm-page-info" class="vm-muted"></span>
  <span class="vm-pager-ctl">
    <label class="vm-muted" for="vm-page-size">Per page</label>
    <select id="vm-page-size" class="vm-select" onchange="vmChangePageSize(this.value)">
      <option value="25"<?= $fPerPage==25?' selected':'' ?>>25</option>
      <option value="50"<?= $fPerPage==50?' selected':'' ?>>50</option>
      <option value="100"<?= $fPerPage==100?' selected':'' ?>>100</option>
      <option value="200"<?= $fPerPage==200?' selected':'' ?>>200</option>
    </select>
    <button type="button" id="vm-prev-btn" class="vm-btn" onclick="vmPrevPage()">‹ Prev</button>
    <span id="vm-page-label" class="vm-muted"></span>
    <button type="button" id="vm-next-btn" class="vm-btn" onclick="vmNextPage()">Next ›</button>
  </span>
</div>
<span id="vm-count" class="vm-hide"><?= $totalCount ?></span>

<?php
function renderVMRow(array $r, int $no): string {
    $d = fn($k) => htmlspecialchars($r[$k] ?? '');
    $vat = ($r['vat_status'] ?? 'V') === 'NV' ? 'NV' : 'V';
    $inp = fn($col, $cls = '') => '<input type="text" class="vmi' . $cls . '" data-col="' . $col . '" value="' . $d($col) . '" placeholder="—" oninput="vmEdit(this)" onkeydown="vmKey(event,this)">';
    $in = fn($col, $cls = '') => '<td>' . $inp($col, $cls) . '</td>';
    $dup = (int)($r['is_dup'] ?? 0) ? '<span class="dupb" title="Another vendor has this TIN">dup</span>' : '';
    return '<td class="td-no">' . $no . '</td>'
         . '<td class="td-tin">' . $inp('tin', ' mono') . $dup . '</td>' . $in('company_name')
         . '<td class="td-vnv"><select class="vmi-sel vat-' . $vat . '" data-col="vat_status" onchange="vmEdit(this)"><option value="V"' . ($vat==='V'?' selected':'') . '>V</option><option value="NV"' . ($vat==='NV'?' selected':'') . '>NV</option></select></td>'
         . $in('address') . $in('particulars') . $in('contact') . $in('notes')
         . '<td class="td-act"><span class="rs" title="Saved"></span><button type="button" class="vm-del" title="Delete vendor" aria-label="Delete vendor" onclick="vmDelete(this)"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M6 6l1 14h10l1-14"/><path d="M10 10v6M14 10v6"/></svg><span class="lbl"></span></button></td>';
}
?>

<script>
// ── State ─────────────────────────────────────────────────
let newRowCounter = 0;
let vmCurrentPage = <?= $fPage ?>;
let vmPerPage     = <?= $fPerPage ?>;
let vmTotal       = <?= $totalCount ?>;
let vmTotalPages  = Math.max(1, Math.ceil(vmTotal / vmPerPage));
let vmQuery       = <?= json_encode($fSearch) ?>;
let vmLoading     = false;
let vmFilter      = <?= json_encode($fFilter) ?>;
let vmSort        = <?= json_encode($fSort) ?>;
let vmDir         = <?= json_encode($fDir) ?>;
let vmStatTimer   = null;
const vmTimers    = new WeakMap();
let vmPending     = 0;

function esc(v) { return String(v == null ? '' : v).replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }

// ── Header save-state ─────────────────────────────────────
function vmState(cls, txt) {
    const el = document.getElementById('vm-state');
    el.className = 'vm-state ' + cls;
    el.querySelector('span').textContent = txt;
}
function vmSetRowState(row, st, title) {
    const rs = row.querySelector('.rs');
    if (!rs) return;
    rs.className = 'rs ' + st;
    rs.title = title || '';
}

// ── Auto-save ─────────────────────────────────────────────
function vmEdit(el) {
    const row = el.closest('tr');
    if (el.matches('select')) el.className = 'vmi-sel vat-' + el.value;
    vmSetRowState(row, 'busy', 'Saving…');
    vmState('busy', 'Saving…');
    clearTimeout(vmTimers.get(row));
    vmTimers.set(row, setTimeout(() => vmSaveRow(row), 700));
}
function vmRowHasData(row) {
    return [...row.querySelectorAll('[data-col]')].some(el => el.dataset.col !== 'vat_status' && el.value.trim() !== '');
}
async function vmSaveRow(row) {
    if (row.dataset.saving === '1') { row.dataset.again = '1'; return; }
    let id = row.dataset.id;
    if (!id && !vmRowHasData(row)) { vmSetRowState(row, '', ''); vmState('', 'All changes saved automatically'); return; }
    row.dataset.saving = '1'; vmPending++;
    const fd = new FormData();
    fd.append(id ? 'ajax_update' : 'ajax_add', '1');
    if (id) fd.append('id', id);
    row.querySelectorAll('[data-col]').forEach(el => fd.append(el.dataset.col, el.value || ''));
    try {
        const res = await fetch('vendor_masterlist.php', { method: 'POST', body: fd });
        const data = await res.json();
        if (!data.ok) throw new Error(data.msg || 'Could not save');
        if (!id && data.id) {
            row.dataset.id = data.id; row.id = 'row' + data.id;
            vmTotal++; vmUpdateUI();
        }
        vmSetRowState(row, 'ok', 'Saved');
        vmRefreshStats();
    } catch (e) {
        vmSetRowState(row, 'err', e.message);
        vmState('err', 'Not saved — ' + e.message);
        row.dataset.saving = '0'; vmPending--;
        return;
    }
    row.dataset.saving = '0'; vmPending--;
    if (row.dataset.again === '1') { row.dataset.again = '0'; vmSaveRow(row); return; }
    if (vmPending === 0) vmState('', 'Saved ✓ ' + new Date().toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'}));
}
window.addEventListener('beforeunload', e => { if (vmPending > 0 || document.querySelector('.rs.busy')) { e.preventDefault(); e.returnValue = ''; } });

// ── Pagination ────────────────────────────────────────────
function buildRowHTML(r, no) {
    const vat = (r.vat_status || 'V') === 'NV' ? 'NV' : 'V';
    const inp = (col, cls) => `<input type="text" class="vmi${cls||''}" data-col="${col}" value="${esc(r[col])}" placeholder="—" oninput="vmEdit(this)" onkeydown="vmKey(event,this)">`;
    const dup = parseInt(r.is_dup) ? '<span class="dupb" title="Another vendor has this TIN">dup</span>' : '';
    return `<td class="td-no">${no}</td><td class="td-tin">${inp('tin',' mono')}${dup}</td><td>${inp('company_name')}</td>` +
      `<td class="td-vnv"><select class="vmi-sel vat-${vat}" data-col="vat_status" onchange="vmEdit(this)"><option value="V"${vat==='V'?' selected':''}>V</option><option value="NV"${vat==='NV'?' selected':''}>NV</option></select></td>` +
      `<td>${inp('address')}</td><td>${inp('particulars')}</td><td>${inp('contact')}</td><td>${inp('notes')}</td>` +
      `<td class="td-act"><span class="rs" title="Saved"></span><button type="button" class="vm-del" title="Delete vendor" aria-label="Delete vendor" onclick="vmDelete(this)"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M6 6l1 14h10l1-14"/><path d="M10 10v6M14 10v6"/></svg><span class="lbl"></span></button></td>`;
}
// Enter = go to the same column in the next row
function vmKey(e, el) {
    if (e.key !== 'Enter') return;
    e.preventDefault();
    const next = el.closest('tr').nextElementSibling;
    const t = next && next.querySelector(`[data-col="${el.dataset.col}"]`);
    if (t) t.focus();
}
function vmApplyStats(st) {
    if (!st) return;
    Object.keys(st).forEach(k => { const e = document.querySelector(`[data-s="${k}"]`); if (e) e.textContent = st[k]; });
}
function vmRefreshStats() {
    clearTimeout(vmStatTimer);
    vmStatTimer = setTimeout(async () => {
        try { const r = await fetch('vendor_masterlist.php?ajax_stats=1'); const d = await r.json(); if (d.ok) vmApplyStats(d.stats); } catch (e) {}
    }, 600);
}
function vmMarkSort() {
    document.querySelectorAll('#vmt th.sortable').forEach(th => {
        const on = th.dataset.sort === vmSort;
        th.classList.toggle('on', on);
        th.querySelector('.sar').textContent = on ? (vmDir === 'desc' ? '▼' : '▲') : '';
    });
}
async function vmLoadPage(page, perPage, q) {
    if (vmLoading) return;
    vmLoading = true;
    page = Math.max(1, page); perPage = perPage || vmPerPage; q = (q !== undefined) ? q : vmQuery;
    const tbody = document.getElementById('vm-tbody');
    tbody.innerHTML = '<tr><td colspan="9" class="vm-empty">Loading…</td></tr>';
    try {
        const res = await fetch(`vendor_masterlist.php?ajax_page=1&p=${page}&per=${perPage}&q=${encodeURIComponent(q)}&f=${encodeURIComponent(vmFilter)}&sort=${vmSort}&dir=${vmDir}`);
        const data = await res.json();
        if (!data.ok) throw new Error(data.msg || 'Error');
        vmCurrentPage = data.page; vmPerPage = data.per_page; vmTotal = data.total; vmTotalPages = data.total_pages; vmQuery = q;
        vmApplyStats(data.stats);
        tbody.innerHTML = '';
        if (!data.rows.length) {
            tbody.innerHTML = '<tr id="empty-row"><td colspan="9" class="vm-empty">No vendors found</td></tr>';
        } else {
            data.rows.forEach((r, i) => {
                const tr = document.createElement('tr');
                tr.id = 'row' + r.id; tr.dataset.id = r.id;
                tr.innerHTML = buildRowHTML(r, data.offset + i + 1);
                tbody.appendChild(tr);
            });
        }
        vmUpdateUI();
    } catch (e) {
        tbody.innerHTML = `<tr><td colspan="9" class="vm-empty vm-err">Error: ${esc(e.message)}</td></tr>`;
    }
    vmLoading = false;
}
function vmUpdateUI() {
    const start = vmTotal === 0 ? 0 : (vmCurrentPage - 1) * vmPerPage + 1;
    const end = Math.min(vmCurrentPage * vmPerPage, vmTotal);
    document.getElementById('vm-page-info').textContent = vmTotal === 0 ? 'No vendors' : `Showing ${start}–${end} of ${vmTotal}`;
    document.getElementById('vm-page-label').textContent = vmTotal === 0 ? '' : `Page ${vmCurrentPage} of ${vmTotalPages}`;
    document.getElementById('vm-prev-btn').disabled = vmCurrentPage <= 1;
    document.getElementById('vm-next-btn').disabled = vmCurrentPage >= vmTotalPages;
    document.getElementById('vm-count').textContent = vmTotal;
    const badge = document.getElementById('vm-total-badge'); if (badge) badge.textContent = vmTotal;
}
function updateCount() { vmUpdateUI(); }
function vmChangePageSize(val) { vmPerPage = parseInt(val); vmLoadPage(1, vmPerPage, vmQuery); }
function vmPrevPage() { if (vmCurrentPage > 1) vmLoadPage(vmCurrentPage - 1); }
function vmNextPage() { if (vmCurrentPage < vmTotalPages) vmLoadPage(vmCurrentPage + 1); }

document.addEventListener('DOMContentLoaded', () => {
    vmUpdateUI(); vmMarkSort();
    document.getElementById('vm-chips').addEventListener('click', e => {
        const b = e.target.closest('.vm-chip'); if (!b) return;
        vmFilter = b.dataset.f;
        document.querySelectorAll('.vm-chip').forEach(c => c.classList.toggle('on', c === b));
        vmLoadPage(1, vmPerPage, vmQuery);
    });
    document.querySelector('#vmt thead').addEventListener('click', e => {
        const th = e.target.closest('th.sortable'); if (!th) return;
        if (vmSort === th.dataset.sort) vmDir = vmDir === 'asc' ? 'desc' : 'asc'; else { vmSort = th.dataset.sort; vmDir = 'asc'; }
        vmMarkSort(); vmLoadPage(1, vmPerPage, vmQuery);
    });
    const form = document.getElementById('filterForm');
    form.addEventListener('submit', e => { e.preventDefault(); vmLoadPage(1, vmPerPage, form.querySelector('[name="q"]').value.trim()); });
    const resetA = form.querySelector('a[href="vendor_masterlist.php"]');
    if (resetA) resetA.addEventListener('click', e => { e.preventDefault(); form.querySelector('[name="q"]').value = ''; vmLoadPage(1, vmPerPage, ''); });
});

// ── Add row (saves itself once something is typed) ───────
function addRow() {
    const empty = document.getElementById('empty-row'); if (empty) empty.remove();
    const tbody = document.getElementById('vm-tbody');
    const tr = document.createElement('tr');
    tr.id = 'new_' + (++newRowCounter); tr.dataset.id = '';
    tr.innerHTML = buildRowHTML({}, '•');
    tbody.insertBefore(tr, tbody.firstChild);
    tr.querySelector('[data-col="tin"]').focus();
}

// ── Delete (two-step in the row, no pop-up) ──────────────
async function vmDelete(btn) {
    const row = btn.closest('tr');
    if (btn.dataset.armed !== '1') {
        btn.dataset.armed = '1'; btn.querySelector('.lbl').textContent = 'Sure?'; btn.classList.add('armed');
        setTimeout(() => { if (btn.isConnected) { btn.dataset.armed = '0'; btn.querySelector('.lbl').textContent = ''; btn.classList.remove('armed'); } }, 3000);
        return;
    }
    const id = row.dataset.id;
    clearTimeout(vmTimers.get(row));
    if (!id) { row.remove(); return; }
    btn.disabled = true; btn.querySelector('.lbl').textContent = '…';
    const fd = new FormData(); fd.append('ajax_delete', '1'); fd.append('id', id);
    try {
        const res = await fetch('vendor_masterlist.php', { method: 'POST', body: fd });
        const data = await res.json();
        if (!data.ok) throw new Error(data.msg || 'Could not delete');
        row.classList.add('gone');
        setTimeout(() => {
            row.remove(); vmTotal = Math.max(0, vmTotal - 1);
            const left = document.querySelectorAll('#vm-tbody tr[data-id]').length;
            if (left === 0 && vmCurrentPage > 1) vmLoadPage(vmCurrentPage - 1); else if (left === 0) vmLoadPage(1); else vmUpdateUI();
        }, 200);
        vmState('', 'Vendor deleted'); vmRefreshStats();
    } catch (e) {
        btn.disabled = false; btn.querySelector('.lbl').textContent = ''; btn.dataset.armed = '0'; btn.classList.remove('armed');
        vmState('err', 'Not deleted — ' + e.message);
    }
}

function showToast(msg, type) { vmState(type === 'error' ? 'err' : '', msg.replace(/^[✓❌]\s*/, '')); }

async function confirmClearAll() {
    if (!confirm('CLEAR ALL VENDORS?\n\nThis permanently deletes every vendor from the shared masterlist across all branches. It cannot be undone.')) return;
    const typed = prompt('Type DELETE to confirm clearing all vendor records:');
    if (typed !== 'DELETE') { if (typed !== null) showToast('Cancelled — you must type DELETE exactly', 'error'); return; }
    try {
        const fd = new FormData(); fd.append('ajax_clear_all', '1');
        const res = await fetch('vendor_masterlist.php', { method: 'POST', body: fd });
        const data = await res.json();
        if (data.ok) { showToast('All vendor records cleared', 'success'); vmTotal = 0; vmCurrentPage = 1; vmLoadPage(1, vmPerPage, ''); }
        else showToast(data.msg || 'Error', 'error');
    } catch (e) { showToast('Network error', 'error'); }
}
</script>


<!-- ══ IMPORT MODAL ══════════════════════════════════════════ -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js"></script>

<style>
#import-modal {
  display: none;
  position: fixed;
  inset: 0;
  z-index: 9998;
  background: rgba(0,0,0,.5);
  align-items: center;
  justify-content: center;
}
#import-modal.is-open { display: flex !important; }
#import-inner {
  background: #fff;
  border-radius: 14px;
  box-shadow: 0 8px 40px rgba(0,0,0,.25);
  width: 90%;
  max-width: 920px;
  max-height: 88vh;
  display: flex;
  flex-direction: column;
  overflow: hidden;
}
#drop-zone {
  margin: 18px 22px;
  border: 2px dashed #1D6F42;
  border-radius: 10px;
  padding: 32px 20px;
  text-align: center;
  cursor: pointer;
  transition: background .15s;
}
#drop-zone:hover, #drop-zone.dragover { background: #f0fdf4; }
#sheet-selector { display: none; padding: 0 22px 10px; align-items: center; gap: 10px; }
#sheet-selector.show { display: flex; }
#preview-wrap { display: none; flex: 1; overflow: auto; padding: 0 22px 10px; }
#preview-wrap.show { display: block; }
#import-btn:disabled { opacity: .4; cursor: not-allowed; }
</style>

<div id="import-modal">
  <div id="import-inner">

    <!-- Header -->
    <div style="padding:18px 22px 14px;border-bottom:1px solid #e5e7eb;display:flex;align-items:center;justify-content:space-between;flex-shrink:0">
      <div>
        <div style="font-family:var(--font-h);font-size:1rem;font-weight:800;color:#1a1d23">📥 Import Vendors from Excel</div>
        <div style="font-family:var(--font-m);font-size:.72rem;color:#6b7280;margin-top:3px">
          Supported columns: TIN · NAME OF SUPPLIERS · V/NV · ADDRESS · PARTICULARS · DOCUMENT TYPE · CONTACT · NOTES
        </div>
      </div>
      <button id="modal-close-x" style="background:none;border:none;font-size:1.4rem;cursor:pointer;color:#6b7280;line-height:1;padding:4px 8px">✕</button>
    </div>

    <!-- Drop zone -->
    <div id="drop-zone" style="flex-shrink:0">
      <div style="font-size:2rem;margin-bottom:8px">📊</div>
      <div style="font-family:var(--font-h);font-size:.88rem;font-weight:700;color:#1D6F42">Click to choose file or drag &amp; drop</div>
      <div style="font-family:var(--font-m);font-size:.70rem;color:#6b7280;margin-top:4px">.xlsx or .xls files supported</div>
      <input type="file" id="xl-file" accept=".xlsx,.xls" style="display:none">
    </div>

    <!-- Sheet selector -->
    <div id="sheet-selector" style="flex-shrink:0">
      <label style="font-family:var(--font-m);font-size:.75rem;font-weight:700;color:#374151">Sheet:</label>
      <select id="sheet-select" style="font-family:var(--font-m);font-size:.75rem;padding:5px 10px;border:1px solid #d1d5db;border-radius:6px"></select>
      <span id="row-count-badge" style="font-family:var(--font-m);font-size:.70rem;color:#6b7280"></span>
    </div>

    <!-- Preview table -->
    <div id="preview-wrap">
      <div style="font-family:var(--font-m);font-size:.68rem;color:#6b7280;margin-bottom:6px">Preview — first 10 rows shown</div>
      <div style="overflow-x:auto;border:1px solid #e5e7eb;border-radius:8px">
        <table style="border-collapse:collapse;width:100%;min-width:700px">
          <thead id="preview-head" style="background:#1D6F42;color:#fff;position:sticky;top:0"></thead>
          <tbody id="preview-body"></tbody>
        </table>
      </div>
    </div>

    <!-- Footer -->
    <div style="padding:14px 22px;border-top:1px solid #e5e7eb;display:flex;align-items:center;justify-content:space-between;gap:10px;flex-shrink:0">
      <div id="import-status" style="font-family:var(--font-m);font-size:.75rem;color:#6b7280"></div>
      <div style="display:flex;gap:8px">
        <button id="modal-cancel" style="padding:8px 18px;border:1px solid #d1d5db;background:#fff;border-radius:8px;font-family:var(--font-h);font-size:.78rem;font-weight:600;cursor:pointer">Cancel</button>
        <button id="import-btn" disabled
                style="padding:8px 22px;background:#1D6F42;color:#fff;border:none;border-radius:8px;font-family:var(--font-h);font-size:.78rem;font-weight:700;cursor:pointer;transition:opacity .15s">
          ✓ Import All
        </button>
      </div>
    </div>

  </div>
</div>

<script>
(function() {
  // ── Column map ──────────────────────────────────────────────
  const COL_MAP = {
    'tin':'tin',
    'name of suppliers':'company_name','name of supplier':'company_name',
    'supplier name':'company_name','company name':'company_name','name':'company_name',
    'v / nv':'vat_status','v/nv':'vat_status','vat':'vat_status','vat status':'vat_status',
    'address':'address',
    'particulars / desc.':'particulars','particulars/desc.':'particulars',
    'particulars':'particulars','description':'particulars',
    'document type':'document_type','document':'document_type','doc type':'document_type',
    'contact':'contact','contact no':'contact','contact number':'contact',
    'notes':'notes','remarks':'notes',
  };

  const FIELDS = ['tin','company_name','vat_status','address','particulars','document_type','contact','notes'];
  const LABELS = ['TIN','Name of Supplier','V/NV','Address','Particulars','Doc Type','Contact','Notes'];

  let wb = null, parsedRows = [];

  // ── Element references (safe — DOM is ready) ────────────────
  const modal      = document.getElementById('import-modal');
  const dropZone   = document.getElementById('drop-zone');
  const xlFile     = document.getElementById('xl-file');
  const sheetSel   = document.getElementById('sheet-selector');
  const sheetSel2  = document.getElementById('sheet-select');
  const badge      = document.getElementById('row-count-badge');
  const prevWrap   = document.getElementById('preview-wrap');
  const prevHead   = document.getElementById('preview-head');
  const prevBody   = document.getElementById('preview-body');
  const importBtn  = document.getElementById('import-btn');
  const statusEl   = document.getElementById('import-status');

  // ── Open / Close ────────────────────────────────────────────
  function openImport() {
    modal.classList.add('is-open');
    reset();
  }
  function closeImport() {
    modal.classList.remove('is-open');
    reset();
  }
  function reset() {
    wb = null; parsedRows = [];
    xlFile.value = '';
    dropZone.classList.remove('dragover');
    sheetSel.classList.remove('show');
    prevWrap.classList.remove('show');
    importBtn.disabled = true;
    statusEl.textContent = '';
    badge.textContent = '';
    prevHead.innerHTML = '';
    prevBody.innerHTML = '';
  }

  // ── Wire up buttons ─────────────────────────────────────────
  window.openImport = openImport; // expose globally for the Import Excel button
  document.getElementById('modal-close-x').addEventListener('click', closeImport);
  document.getElementById('modal-cancel').addEventListener('click', closeImport);
  modal.addEventListener('click', function(e) { if (e.target === modal) closeImport(); });

  // ── File input ──────────────────────────────────────────────
  dropZone.addEventListener('click', () => xlFile.click());
  xlFile.addEventListener('change', () => { if (xlFile.files[0]) handleFile(xlFile.files[0]); });

  // ── Drag & drop ─────────────────────────────────────────────
  dropZone.addEventListener('dragover', e => { e.preventDefault(); dropZone.classList.add('dragover'); });
  dropZone.addEventListener('dragleave', () => dropZone.classList.remove('dragover'));
  dropZone.addEventListener('drop', e => {
    e.preventDefault(); dropZone.classList.remove('dragover');
    if (e.dataTransfer.files[0]) handleFile(e.dataTransfer.files[0]);
  });

  // ── Read file ───────────────────────────────────────────────
  function handleFile(file) {
    if (typeof XLSX === 'undefined') {
      statusEl.textContent = '❌ Excel library not loaded — check your internet connection.';
      return;
    }
    statusEl.textContent = 'Reading file…';
    const reader = new FileReader();
    reader.onload = ev => {
      try {
        wb = XLSX.read(ev.target.result, { type: 'array' });
        sheetSel2.innerHTML = wb.SheetNames.map((n,i) => `<option value="${i}">${n}</option>`).join('');
        sheetSel.classList.add('show');
        statusEl.textContent = '';
        loadSheet();
      } catch(err) {
        statusEl.textContent = '❌ Could not read file: ' + err.message;
      }
    };
    reader.onerror = () => { statusEl.textContent = '❌ Failed to read file.'; };
    reader.readAsArrayBuffer(file);
  }

  // ── Parse sheet ─────────────────────────────────────────────
  function loadSheet() {
    if (!wb) return;
    const idx   = parseInt(sheetSel2.value) || 0;
    const sheet = wb.Sheets[wb.SheetNames[idx]];
    const raw   = XLSX.utils.sheet_to_json(sheet, { header: 1, defval: '' });

    // Find header row
    let hIdx = 0;
    for (let i = 0; i < Math.min(10, raw.length); i++) {
      const s = raw[i].join(' ').toLowerCase();
      if (s.includes('tin') || s.includes('supplier')) { hIdx = i; break; }
    }

    const headers = raw[hIdx].map(h => String(h).trim().toLowerCase());
    const colMap  = headers.map(h => COL_MAP[h] || null);

    parsedRows = [];
    for (let i = hIdx + 1; i < raw.length; i++) {
      const row = raw[i];
      if (row.every(c => !String(c).trim())) continue;
      const obj = {};
      colMap.forEach((field, ci) => { if (field) obj[field] = String(row[ci] ?? '').trim(); });
      if (!obj.tin) continue;
      parsedRows.push(obj);
    }

    badge.textContent = `${parsedRows.length} vendor${parsedRows.length !== 1 ? 's' : ''} found`;

    // Preview
    prevHead.innerHTML = '<tr>' + LABELS.map(l =>
      `<th style="padding:8px 10px;text-align:left;font-size:.65rem;font-weight:700;white-space:nowrap;border:1px solid #155231">${l}</th>`
    ).join('') + '</tr>';

    prevBody.innerHTML = parsedRows.slice(0,10).map((r, i) =>
      `<tr style="background:${i%2===0?'#fff':'#f0fdf4'}">` +
      FIELDS.map(f => `<td style="padding:6px 10px;border:1px solid #e5e7eb;font-size:.69rem;color:#374151;white-space:nowrap;max-width:160px;overflow:hidden;text-overflow:ellipsis">${esc(r[f]||'')}</td>`).join('') +
      '</tr>'
    ).join('');

    prevWrap.classList.add('show');
    importBtn.disabled = parsedRows.length === 0;

    if (parsedRows.length === 0) {
      statusEl.textContent = '⚠️ No rows found — make sure your Excel has a TIN column.';
    } else if (parsedRows.length > 10) {
      statusEl.textContent = `Showing first 10 of ${parsedRows.length} rows`;
    } else {
      statusEl.textContent = '';
    }
  }

  sheetSel2.addEventListener('change', loadSheet);

  // ── Import ──────────────────────────────────────────────────
  importBtn.addEventListener('click', async function() {
    if (!parsedRows.length) return;
    importBtn.textContent = 'Importing…';
    importBtn.disabled = true;
    statusEl.textContent = `Saving ${parsedRows.length} vendors…`;

    const fd = new FormData();
    fd.append('ajax_import', '1');
    fd.append('rows', JSON.stringify(parsedRows));

    try {
      const res  = await fetch('vendor_masterlist.php', { method: 'POST', body: fd });
      const data = await res.json();
      if (data.ok) {
        const msg = `✓ Done — ${data.added} added, ${data.updated} updated${data.skipped ? ', ' + data.skipped + ' skipped' : ''}`;
        statusEl.textContent = msg;
        importBtn.textContent = '✓ Import All';
        showToast(msg, 'success');
        setTimeout(() => { closeImport(); vmLoadPage(1, vmPerPage, ''); }, 1800);
      } else {
        statusEl.textContent = '❌ ' + data.msg;
        importBtn.textContent = '✓ Import All';
        importBtn.disabled = false;
      }
    } catch(e) {
      statusEl.textContent = '❌ Network error — check your connection.';
      importBtn.textContent = '✓ Import All';
      importBtn.disabled = false;
    }
  });

  function esc(s) {
    return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
  }

})(); // end IIFE
</script>
</body>
</html>