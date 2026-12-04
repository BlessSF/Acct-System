<?php
// ============================================================
//  h_bank_statement.php — H Branch Bank Statement
//  Cash in Bank / Accounts Receivable / Outstanding Checks
//  detail rows — auto-calculated Closing Balance & Net
//  Increase/Decrease in Cash (mirrors the Excel "Bank Statement"
//  sheet). Built following the same patterns as h_sales_report.php.
// ============================================================
require_once '../config.php';
require_once '../auth.php';
requireLogin();

if (isBranch() && currentBranch() !== 'H') {
    header('Location: ../dashboard.php'); exit;
}

$pdo  = getPDO();
$user = currentUser();

// Only management (non-branch users) may lock/unlock a date's statement.
$canLock = !isBranch();

// ── Main summary table ─────────────────────────────────────
$pdo->exec("CREATE TABLE IF NOT EXISTS `h_bank_statement` (
    `id`               int(11) NOT NULL AUTO_INCREMENT,
    `store_name`       varchar(50) NOT NULL DEFAULT 'H',
    `report_date`      date NOT NULL,
    `opening_balance`  decimal(12,2) NOT NULL DEFAULT 0.00,
    `roi_pull_out`     decimal(12,2) NOT NULL DEFAULT 0.00,
    `closing_balance`  decimal(12,2) NOT NULL DEFAULT 0.00,
    `net_change`       decimal(12,2) NOT NULL DEFAULT 0.00,
    `remarks`          text DEFAULT NULL,
    `saved_by`         varchar(100) DEFAULT NULL,
    `created_at`       timestamp NOT NULL DEFAULT current_timestamp(),
    `updated_at`       timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_store_date` (`store_name`,`report_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

// ── Detail rows table (Cash in Bank / Accounts Receivable /
//    Outstanding Checks — each a free-form Name + Amount list) ──
$pdo->exec("CREATE TABLE IF NOT EXISTS `h_bank_statement_rows` (
    `id`            int(11) NOT NULL AUTO_INCREMENT,
    `store_name`    varchar(50) NOT NULL DEFAULT 'H',
    `report_date`   date NOT NULL,
    `section`       varchar(40) NOT NULL,
    `item_name`     varchar(150) DEFAULT NULL,
    `amount`        decimal(12,2) NOT NULL DEFAULT 0.00,
    `sort_order`    int(4) DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

// ── Own lock table (kept separate from report_locks so locking a
//    Bank Statement date never affects Sales/Summary Report locks) ──
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `h_bank_statement_locks` (
        `id`          int(11) NOT NULL AUTO_INCREMENT,
        `store_name`  varchar(50) NOT NULL,
        `report_date` date NOT NULL,
        `locked_by`   varchar(100) DEFAULT NULL,
        `locked_at`   timestamp NOT NULL DEFAULT current_timestamp(),
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_store_date` (`store_name`,`report_date`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
} catch (Throwable $ignored) {}

function isBsDateLocked(PDO $pdo, string $store, string $date): bool {
    try {
        $stmt = $pdo->prepare("SELECT 1 FROM h_bank_statement_locks WHERE store_name=? AND report_date=? LIMIT 1");
        $stmt->execute([$store, $date]);
        return (bool) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

// Sections => label + default seed rows (only used to pre-populate a
// brand-new date so the recurring Cash in Bank lines don't need to be
// retyped every day).
$SECTIONS = [
    'cash_in_bank'        => ['label' => 'CASH IN BANK',        'seed' => ['Ending Balance', 'Deposit in Transit', 'Pettycash Store', 'Pettycash Carwash']],
    'accounts_receivable' => ['label' => 'ACCOUNTS RECEIVABLE', 'seed' => []],
    'outstanding_checks'  => ['label' => 'OUTSTANDING CHECKS',  'seed' => []],
];

// ── AJAX: Lock / unlock a date ─────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_toggle_lock'])) {
    header('Content-Type: application/json');
    if (!$canLock) {
        echo json_encode(['ok' => false, 'msg' => 'Only management can lock or unlock reports.']);
        exit;
    }
    $reportDate = $_POST['report_date'] ?? '';
    $lock       = ($_POST['lock'] ?? '') === '1';
    if (!$reportDate) {
        echo json_encode(['ok' => false, 'msg' => 'Missing date.']);
        exit;
    }
    try {
        if ($lock) {
            $pdo->prepare("INSERT INTO h_bank_statement_locks (store_name, report_date, locked_by)
                VALUES ('H', ?, ?)
                ON DUPLICATE KEY UPDATE locked_by = VALUES(locked_by), locked_at = CURRENT_TIMESTAMP")
                ->execute([$reportDate, $user['name']]);
        } else {
            $pdo->prepare("DELETE FROM h_bank_statement_locks WHERE store_name='H' AND report_date=?")
                ->execute([$reportDate]);
        }
        echo json_encode(['ok' => true, 'locked' => $lock]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
    }
    exit;
}

// ── AJAX: Save a section's rows (Cash in Bank / Accounts
//          Receivable / Outstanding Checks) ────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_save_rows'])) {
    header('Content-Type: application/json');
    try {
        $reportDate = $_POST['report_date'];
        $section    = $_POST['section'];
        if (!isset($SECTIONS[$section])) throw new Exception('Unknown section.');
        if (isBsDateLocked($pdo, 'H', $reportDate)) {
            echo json_encode(['ok' => false, 'msg' => 'This date is locked. Ask management to unlock it before editing.']);
            exit;
        }
        $rows = json_decode($_POST['rows'] ?? '[]', true);
        $pdo->prepare("DELETE FROM h_bank_statement_rows WHERE store_name='H' AND report_date=? AND section=?")->execute([$reportDate, $section]);
        $ins = $pdo->prepare("INSERT INTO h_bank_statement_rows (store_name,report_date,section,item_name,amount,sort_order) VALUES ('H',?,?,?,?,?)");
        foreach ($rows as $i => $r) {
            $ins->execute([$reportDate, $section, $r['name'] ?? null, (float)($r['amount'] ?? 0), $i]);
        }
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) { echo json_encode(['ok' => false, 'msg' => $e->getMessage()]); }
    exit;
}

// ── AJAX: Save main fields (Opening Balance / ROI Pull Out /
//          Remarks) — Closing Balance & Net Change are derived
//          from the section totals and stored alongside. ────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_save'])) {
    header('Content-Type: application/json');
    try {
        $reportDate = $_POST['report_date'] ?? date('Y-m-d');
        if (isBsDateLocked($pdo, 'H', $reportDate)) {
            echo json_encode(['ok' => false, 'msg' => 'This date is locked. Ask management to unlock it before editing.']);
            exit;
        }
        // Auto-save sends every section's rows together with the main
        // fields in ONE request, so rows and totals can't drift apart.
        if (isset($_POST['sections'])) {
            $all = json_decode($_POST['sections'], true) ?: [];
            $del = $pdo->prepare("DELETE FROM h_bank_statement_rows WHERE store_name='H' AND report_date=? AND section=?");
            $ins = $pdo->prepare("INSERT INTO h_bank_statement_rows (store_name,report_date,section,item_name,amount,sort_order) VALUES ('H',?,?,?,?,?)");
            foreach ($all as $secKey => $secRows) {
                if (!isset($SECTIONS[$secKey]) || !is_array($secRows)) continue;
                $del->execute([$reportDate, $secKey]);
                foreach ($secRows as $i => $r) {
                    $ins->execute([$reportDate, $secKey, $r['name'] ?? null, (float)($r['amount'] ?? 0), $i]);
                }
            }
        }
        $openingBalance = (float)($_POST['opening_balance'] ?? 0);
        $roiPullOut     = (float)($_POST['roi_pull_out'] ?? 0);
        $remarks        = trim((string)($_POST['remarks'] ?? ''));

        $sumStmt = $pdo->prepare("SELECT section, COALESCE(SUM(amount),0) AS total
            FROM h_bank_statement_rows WHERE store_name='H' AND report_date=? GROUP BY section");
        $sumStmt->execute([$reportDate]);
        $sums = [];
        foreach ($sumStmt->fetchAll(PDO::FETCH_ASSOC) as $r) $sums[$r['section']] = (float)$r['total'];

        // CLOSING BALANCE (mirrors the Excel): Cash in Bank + Accounts
        // Receivable − Outstanding Checks.
        $closingBalance = ($sums['cash_in_bank'] ?? 0) + ($sums['accounts_receivable'] ?? 0) - ($sums['outstanding_checks'] ?? 0);
        // NET INCREASE/DECREASE IN CASH: Closing Balance − Opening
        // Balance. ROI Pull Out is a memo line only — the Excel does
        // not subtract it from this figure.
        $netChange = $closingBalance - $openingBalance;

        $pdo->prepare("INSERT INTO h_bank_statement (store_name, report_date, opening_balance, roi_pull_out, closing_balance, net_change, remarks, saved_by)
            VALUES ('H', ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE opening_balance=VALUES(opening_balance), roi_pull_out=VALUES(roi_pull_out),
            closing_balance=VALUES(closing_balance), net_change=VALUES(net_change), remarks=VALUES(remarks), saved_by=VALUES(saved_by)")
            ->execute([$reportDate, $openingBalance, $roiPullOut, $closingBalance, $netChange, $remarks, $user['name']]);

        echo json_encode(['ok' => true, 'closing_balance' => $closingBalance, 'net_change' => $netChange, 'saved_at' => date('g:i:s A')]);
    } catch (Throwable $e) { echo json_encode(['ok' => false, 'msg' => $e->getMessage()]); }
    exit;
}

// ── CSV Export ─────────────────────────────────────────────
if (isset($_GET['export_csv'])) {
    $reportDate = $_GET['date'] ?? date('Y-m-d');
    $stmt = $pdo->prepare("SELECT * FROM h_bank_statement WHERE store_name='H' AND report_date=?");
    $stmt->execute([$reportDate]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $g = fn($k) => number_format((float)($r[$k] ?? 0), 2, '.', '');

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="H_BankStatement_'.$reportDate.'.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['BANK STATEMENT — H Branch', 'Date Ends: '.date('F j, Y', strtotime($reportDate))]);
    fputcsv($out, []);

    foreach ($SECTIONS as $sec => $info) {
        fputcsv($out, [$info['label']]);
        $rowStmt = $pdo->prepare("SELECT item_name, amount FROM h_bank_statement_rows WHERE store_name='H' AND report_date=? AND section=? ORDER BY sort_order ASC");
        $rowStmt->execute([$reportDate, $sec]);
        $secRows = $rowStmt->fetchAll(PDO::FETCH_ASSOC);
        $secTotal = 0;
        foreach ($secRows as $sr) {
            fputcsv($out, ['', $sr['item_name'], number_format((float)$sr['amount'], 2, '.', '')]);
            $secTotal += (float)$sr['amount'];
        }
        fputcsv($out, ['', 'TOTAL', number_format($secTotal, 2, '.', '')]);
        fputcsv($out, []);
    }

    fputcsv($out, ['OPENING BALANCE', $g('opening_balance')]);
    fputcsv($out, ['ROI PULL OUT', $g('roi_pull_out')]);
    fputcsv($out, ['CLOSING BALANCE', $g('closing_balance')]);
    fputcsv($out, ['NET INCREASE/DECREASE IN CASH', $g('net_change')]);
    fputcsv($out, []);
    fputcsv($out, ['REMARKS', (string)($r['remarks'] ?? '')]);
    fclose($out); exit;
}

// ── Fetch data for display ─────────────────────────────────
$fDate  = $_GET['date'] ?? date('Y-m-d');
$locked = isBsDateLocked($pdo, 'H', $fDate);

$stmt = $pdo->prepare("SELECT * FROM h_bank_statement WHERE store_name='H' AND report_date=?");
$stmt->execute([$fDate]);
$row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
$v   = fn($k) => (float)($row[$k] ?? 0);
$vs  = fn($k) => (string)($row[$k] ?? '');

$rowStmt = $pdo->prepare("SELECT * FROM h_bank_statement_rows WHERE store_name='H' AND report_date=? ORDER BY section, sort_order ASC");
$rowStmt->execute([$fDate]);
$allRows = $rowStmt->fetchAll(PDO::FETCH_ASSOC);
$sectionRows = [];
foreach ($allRows as $r) $sectionRows[$r['section']][] = $r;

// Seed brand-new dates with the recurring Cash in Bank line items so
// the layout matches the Excel sheet without retyping every day.
foreach ($SECTIONS as $sec => $info) {
    if (empty($sectionRows[$sec]) && !empty($info['seed'])) {
        $sectionRows[$sec] = array_map(fn($name) => ['item_name' => $name, 'amount' => 0], $info['seed']);
    }
}
$secTotal = fn($sec) => array_sum(array_column($sectionRows[$sec] ?? [], 'amount'));

$cashInBankCalc         = $secTotal('cash_in_bank');
$accountsReceivableCalc = $secTotal('accounts_receivable');
$outstandingChecksCalc  = $secTotal('outstanding_checks');
$closingBalanceCalc     = $cashInBankCalc + $accountsReceivableCalc - $outstandingChecksCalc;
$netChangeCalc          = $closingBalanceCalc - $v('opening_balance');

$pageTitle  = 'H Bank Statement';
$activePage = 'h_bank_statement';
include '../layout.php';
?>

<style>
/* ═══ H Bank Statement — redesigned (scoped to .bs-*) ═══ */
.bs-page { --bs-navy:#1e3060; --bs-navy2:#0f2045; --bs-green:#0f7b5c; --bs-blue:#2563eb; --bs-amber:#d97706; --bs-red:#be123c; }

/* Header */
.bs-header-card {
  position:relative; overflow:hidden;
  background:linear-gradient(135deg,var(--bs-navy) 0%,var(--bs-navy2) 100%);
  border-radius:14px; padding:22px 28px; margin-bottom:18px;
  display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:16px;
  box-shadow:0 6px 20px rgba(15,32,69,.18);
}
.bs-header-card::after {
  content:''; position:absolute; right:-60px; top:-80px; width:260px; height:260px; border-radius:50%;
  background:radial-gradient(circle,rgba(255,255,255,.10),transparent 70%); pointer-events:none;
}
.bs-header-card .eyebrow { font-family:var(--font-m); font-size:.6rem; text-transform:uppercase; letter-spacing:.16em; color:rgba(255,255,255,.5); margin-bottom:6px; }
.bs-header-card .title   { font-size:1.45rem; font-weight:800; color:#fff; letter-spacing:-.025em; line-height:1.1; }
.bs-header-card .subtitle{ font-family:var(--font-m); font-size:.68rem; color:rgba(255,255,255,.58); margin-top:8px; }
.bs-header-meta { display:flex; gap:8px; align-items:center; position:relative; z-index:1; }
.bs-chip {
  display:inline-flex; align-items:center; gap:6px; padding:6px 12px; border-radius:999px;
  background:rgba(255,255,255,.12); border:1px solid rgba(255,255,255,.14); color:#fff;
  font-family:var(--font-m); font-size:.66rem; font-weight:600; white-space:nowrap;
}
.bs-chip svg { width:12px; height:12px; }
.bs-chip.locked { background:rgba(244,63,94,.22); border-color:rgba(244,63,94,.4); }

/* Controls toolbar */
.bs-controls {
  display:flex; gap:12px; align-items:center; justify-content:space-between; flex-wrap:wrap;
  background:var(--surface); border:1px solid var(--border); border-radius:12px;
  padding:12px 16px; margin-bottom:20px; box-shadow:0 1px 3px rgba(0,0,0,.04);
}
.bs-controls form { display:flex; gap:10px; align-items:center; flex-wrap:wrap; }
.bs-date-label { font-family:var(--font-m); font-size:.66rem; font-weight:700; text-transform:uppercase; letter-spacing:.08em; color:var(--subtext); }
.bs-date-input {
  padding:8px 12px; border:1px solid var(--border2); border-radius:8px; background:#fff;
  font-family:var(--font-m); font-size:.8rem; color:var(--text); outline:none;
}
.bs-date-input:focus { border-color:var(--bs-green); box-shadow:0 0 0 3px rgba(15,123,92,.12); }
.bs-btn {
  display:inline-flex; align-items:center; gap:7px; padding:9px 16px; border-radius:8px;
  font-family:var(--font-m); font-size:.76rem; font-weight:700; cursor:pointer; text-decoration:none;
  border:1px solid var(--border2); background:#fff; color:var(--text); transition:all .15s;
}
.bs-btn svg { width:14px; height:14px; flex-shrink:0; }
.bs-btn:hover { background:var(--surf2); border-color:#aab1bb; }
.bs-btn.primary { background:var(--bs-green); border-color:var(--bs-green); color:#fff; box-shadow:0 2px 6px rgba(15,123,92,.25); }
.bs-btn.primary:hover { background:#0b6249; border-color:#0b6249; }
.bs-autosave { display:inline-flex; align-items:center; gap:8px; font-family:var(--font-m); font-size:.72rem; font-weight:600; color:var(--subtext); padding:7px 12px; border-radius:999px; background:var(--surf2); border:1px solid var(--border); }
.bs-autosave .dot { width:8px; height:8px; border-radius:50%; background:#9ca3af; }
.bs-autosave.saved  { color:#047857; background:#ecfdf5; border-color:#a7f3d0; } .bs-autosave.saved .dot { background:#10b981; }
.bs-autosave.saving { color:#1d4ed8; background:#eff6ff; border-color:#bfdbfe; } .bs-autosave.saving .dot { background:#3b82f6; animation:bsPulse 1s infinite; }
.bs-autosave.dirty  { color:#92660a; background:#fffbeb; border-color:#fde68a; } .bs-autosave.dirty .dot { background:#f59e0b; }
.bs-autosave.error  { color:#b91c1c; background:#fef2f2; border-color:#fecaca; } .bs-autosave.error .dot { background:#ef4444; }
.bs-autosave.locked { color:#9f1239; background:#fff1f2; border-color:#fecdd3; } .bs-autosave.locked .dot { background:#f43f5e; }
@keyframes bsPulse { 50% { opacity:.3; } }

.locked-banner {
  display:flex; align-items:center; gap:10px;
  background:#fff1f2; border:1px solid #fecdd3; color:#9f1239;
  padding:11px 16px; border-radius:10px; margin-bottom:16px;
  font-family:var(--font-m); font-size:.76rem; font-weight:600;
}
.locked-banner svg { width:16px; height:16px; flex-shrink:0; }
input[disabled], textarea[disabled] { opacity:.65; cursor:not-allowed !important; }

/* Two-column layout: sections left, sticky summary right */
.bs-layout { display:grid; grid-template-columns:minmax(0,1fr) 380px; gap:20px; align-items:start; }
.bs-aside { position:sticky; top:72px; display:flex; flex-direction:column; gap:18px; }

/* Section cards */
.bs-section {
  --c:var(--bs-green);
  background:var(--surface); border:1px solid var(--border); border-radius:12px;
  box-shadow:0 1px 3px rgba(0,0,0,.04),0 4px 14px rgba(0,0,0,.04);
  overflow:hidden; margin-bottom:18px;
}
.bs-section[data-section="accounts_receivable"] { --c:var(--bs-blue); }
.bs-section[data-section="outstanding_checks"]  { --c:var(--bs-amber); }
.bs-section-head {
  display:flex; align-items:center; justify-content:space-between; gap:12px;
  padding:13px 18px; border-bottom:1px solid var(--border); border-left:4px solid var(--c);
  background:linear-gradient(90deg,color-mix(in srgb,var(--c) 7%,#fff),#fff 60%);
}
.bs-section-title { display:flex; align-items:center; gap:10px; font-family:var(--font-m); font-size:.76rem; font-weight:800; letter-spacing:.09em; text-transform:uppercase; color:var(--bs-navy); }
.bs-section-title .op { display:inline-grid; place-items:center; width:20px; height:20px; border-radius:6px; background:var(--c); color:#fff; font-size:.8rem; line-height:1; }
.bs-section-count { font-family:var(--font-m); font-size:.66rem; color:var(--subtext); }
.bs-section-count b { color:var(--c); font-weight:800; font-size:.8rem; }

.bs-table { width:100%; border-collapse:collapse; table-layout:fixed; }
.bs-table th {
  padding:9px 18px; font-family:var(--font-m); font-size:.6rem; font-weight:700;
  text-transform:uppercase; letter-spacing:.1em; text-align:left; color:var(--subtext);
  background:var(--surf2); border-bottom:1px solid var(--border);
}
.bs-table th.col-amt, .bs-table td.col-amt { width:230px; }
.bs-table th.col-act, .bs-table td.col-act { width:56px; text-align:center; }
.bs-table td { padding:5px 10px; border-bottom:1px solid var(--surf3); vertical-align:middle; }
.bs-table td:first-child { padding-left:14px; }
.bs-table tbody tr:hover td { background:#fbfcfd; }
.bs-inp {
  width:100%; border:1px solid transparent; background:transparent; border-radius:7px;
  font-family:var(--font-h); font-size:.86rem; color:var(--text); outline:none; padding:9px 10px; transition:all .12s;
}
.bs-inp.num { text-align:right; font-family:var(--font-m); font-variant-numeric:tabular-nums; font-weight:600; }
.bs-inp::placeholder { color:#b3b9c3; font-weight:400; }
.bs-table tbody tr:hover .bs-inp { background:#f6f7f9; }
.bs-inp:focus, .bs-table tbody tr:hover .bs-inp:focus { background:#fff; border-color:var(--c); box-shadow:0 0 0 3px color-mix(in srgb,var(--c) 16%,transparent); }
.bs-table tfoot td {
  padding:12px 18px; background:color-mix(in srgb,var(--c) 7%,#fff);
  border-top:2px solid color-mix(in srgb,var(--c) 40%,#fff); border-bottom:none;
  font-family:var(--font-m); font-weight:800; color:var(--bs-navy);
}
.bs-table tfoot td.total-label { text-align:right; font-size:.68rem; letter-spacing:.12em; text-transform:uppercase; color:var(--subtext2); }
.bs-table tfoot td.total-value { text-align:right; font-size:1rem; padding-right:20px; font-variant-numeric:tabular-nums; }
.bs-section-foot { padding:10px 14px; border-top:1px solid var(--border); background:#fff; }
.btn-add-row {
  display:inline-flex; align-items:center; gap:6px; padding:7px 13px; background:#fff; color:var(--c);
  border:1px dashed color-mix(in srgb,var(--c) 55%,#fff); border-radius:8px;
  font-family:var(--font-m); font-size:.7rem; font-weight:700; cursor:pointer; transition:all .15s;
}
.btn-add-row:hover { background:color-mix(in srgb,var(--c) 8%,#fff); border-style:solid; }
.btn-del-row {
  display:inline-grid; place-items:center; width:28px; height:28px; border-radius:7px;
  background:transparent; border:none; color:#b3b9c3; cursor:pointer; transition:all .12s;
}
.btn-del-row svg { width:14px; height:14px; }
.btn-del-row:hover { background:#fee2e2; color:#b91c1c; }

/* Summary card */
.bs-summary { background:var(--surface); border:1px solid var(--border); border-radius:14px; box-shadow:0 1px 3px rgba(0,0,0,.04),0 8px 24px rgba(0,0,0,.06); overflow:hidden; }
.bs-summary-title { padding:14px 20px; font-family:var(--font-m); font-size:.68rem; font-weight:800; letter-spacing:.12em; text-transform:uppercase; color:var(--subtext2); border-bottom:1px solid var(--border); background:var(--surf2); }
.bs-calc { padding:14px 20px 6px; }
.bs-calc-row { display:flex; align-items:center; justify-content:space-between; padding:7px 0; font-size:.82rem; color:var(--subtext2); }
.bs-calc-row .lbl { display:flex; align-items:center; gap:9px; }
.bs-calc-row .dot { width:9px; height:9px; border-radius:3px; }
.bs-calc-row .val { font-family:var(--font-m); font-weight:700; color:var(--text); font-variant-numeric:tabular-nums; }
.bs-calc-row.minus .val { color:var(--bs-amber); }
.bs-hero {
  margin:10px 14px 14px; padding:16px 18px; border-radius:12px; color:#fff;
  background:linear-gradient(135deg,var(--bs-navy),var(--bs-navy2));
  box-shadow:0 6px 16px rgba(15,32,69,.22);
}
.bs-hero .bs-label { font-family:var(--font-m); font-size:.62rem; font-weight:700; letter-spacing:.14em; text-transform:uppercase; color:rgba(255,255,255,.6); margin-bottom:4px; }
.bs-hero .bs-input.readout { color:#fff; font-size:1.7rem; font-weight:800; letter-spacing:-.02em; }
.bs-fields { padding:4px 20px 8px; border-top:1px solid var(--border); }
.bs-row { padding:12px 0; border-bottom:1px solid var(--surf3); }
.bs-row:last-child { border-bottom:none; }
.bs-row .bs-label { font-size:.8rem; font-weight:600; color:var(--text); margin-bottom:6px; display:flex; align-items:center; justify-content:space-between; gap:8px; }
.bs-row .bs-label small { font-family:var(--font-m); font-size:.62rem; font-weight:500; color:var(--subtext); }
.bs-input {
  width:100%; padding:10px 12px; text-align:right; font-family:var(--font-m); font-size:.92rem; font-weight:700;
  font-variant-numeric:tabular-nums; color:var(--text); background:#fff;
  border:1px solid var(--border2); border-radius:8px; outline:none; transition:border-color .15s, box-shadow .15s;
}
.bs-input:focus { border-color:var(--bs-green); box-shadow:0 0 0 3px rgba(15,123,92,.12); }
.bs-input.readout { background:transparent; border:none; padding:0; text-align:left; cursor:default; box-shadow:none; }
.bs-net { margin:0 14px 14px; padding:14px 18px; border-radius:12px; background:#f1f5f9; border:1px solid var(--border); transition:background .2s,border-color .2s; }
.bs-net .bs-label { font-family:var(--font-m); font-size:.62rem; font-weight:700; letter-spacing:.12em; text-transform:uppercase; color:var(--subtext2); margin-bottom:2px; }
.bs-net .bs-input.readout { font-size:1.25rem; font-weight:800; color:var(--text); }
.bs-net.pos { background:#ecfdf5; border-color:#a7f3d0; } .bs-net.pos .bs-input.readout { color:#047857; }
.bs-net.neg { background:#fff1f2; border-color:#fecdd3; } .bs-net.neg .bs-input.readout { color:#be123c; }
input[type=number] { appearance:textfield; -moz-appearance:textfield; }
input[type=number]::-webkit-outer-spin-button,
input[type=number]::-webkit-inner-spin-button { -webkit-appearance:none; margin:0; }

/* Remarks */
.bs-remarks { background:var(--surface); border:1px solid var(--border); border-radius:14px; box-shadow:0 1px 3px rgba(0,0,0,.04); overflow:hidden; }
.bs-remarks-title { padding:12px 20px; font-family:var(--font-m); font-size:.68rem; font-weight:800; letter-spacing:.12em; color:var(--subtext2); text-transform:uppercase; background:var(--surf2); border-bottom:1px solid var(--border); }
.bs-remarks textarea {
  display:block; width:calc(100% - 28px); margin:14px; min-height:90px; resize:vertical;
  padding:11px 13px; font-family:var(--font-h); font-size:.84rem; color:var(--text);
  background:#fff; border:1px solid var(--border2); border-radius:9px; outline:none;
}
.bs-remarks textarea:focus { border-color:var(--bs-green); box-shadow:0 0 0 3px rgba(15,123,92,.12); }

/* Lock button + popover */
.lock-wrap { position:relative; display:inline-block; }
.btn-lock {
  display:inline-flex; align-items:center; gap:7px;
  padding:9px 16px; border-radius:8px; cursor:pointer;
  font-family:var(--font-m); font-size:.76rem; font-weight:700;
  border:1px solid var(--border2); background:#fff; color:var(--text); transition:all .15s;
}
.btn-lock svg { width:14px; height:14px; }
.btn-lock:hover { background:var(--surf2); }
.btn-lock.is-locked { background:#fff1f2; color:#be123c; border-color:#fecdd3; }
.btn-lock.is-locked:hover { background:#ffe4e6; }
.lock-badge-static {
  display:inline-flex; align-items:center; gap:7px; padding:9px 16px; border-radius:8px;
  font-family:var(--font-m); font-size:.76rem; font-weight:700;
  border:1px solid var(--border); background:var(--surf2); color:var(--subtext);
}
.lock-badge-static svg { width:14px; height:14px; }
.lock-popover {
  display:none; position:absolute; top:calc(100% + 8px); right:0; z-index:200;
  width:290px; background:#fff; border:1px solid var(--border); border-radius:12px;
  box-shadow:0 12px 32px rgba(0,0,0,.16); padding:16px; text-align:left;
}
.lock-popover-title { font-family:var(--font-m); font-size:.85rem; font-weight:800; color:var(--text); margin-bottom:6px; }
.lock-popover-date  { font-family:var(--font-m); font-size:.8rem; font-weight:700; color:var(--accent); margin-bottom:8px; }
.lock-popover-desc  { font-family:var(--font-h); font-size:.75rem; color:var(--subtext); line-height:1.45; margin-bottom:14px; }
.lock-popover-actions { display:flex; justify-content:flex-end; gap:8px; }
.lock-popover-actions button { padding:7px 14px; border-radius:7px; font-family:var(--font-m); font-size:.72rem; font-weight:700; cursor:pointer; border:1px solid var(--border2); background:#fff; color:var(--text); }
.lock-popover-actions .btn-confirm { background:#be123c; border-color:#be123c; color:#fff; }
.lock-popover-actions .btn-confirm:hover { background:#9f1239; }
.lock-popover-actions .btn-confirm.unlock { background:#0f7b5c; border-color:#0f7b5c; }
.lock-popover-actions .btn-confirm.unlock:hover { background:#0b5f47; }
.lock-popover-actions .btn-cancel:hover { background:var(--surf2); }
.toast { position:fixed; top:68px; right:22px; z-index:9999; max-width:320px; animation:fadeSlideDown .3s ease; }

/* Responsive */
@media (max-width:1100px) {
  .bs-layout { grid-template-columns:1fr; }
  .bs-aside { position:static; }
}
@media (max-width:640px) {
  .bs-header-card { padding:18px; }
  .bs-table th.col-amt, .bs-table td.col-amt { width:130px; }
  .bs-controls { padding:12px; }
}
</style>

<?php
// Inline SVG icons (no emoji / external deps)
$ico = [
  'save'  => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><path d="M17 21v-8H7v8M7 3v5h8"/></svg>',
  'down'  => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3"/></svg>',
  'lock'  => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>',
  'unlock'=> '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 9.9-1"/></svg>',
  'cal'   => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>',
  'plus'  => '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg>',
  'x'     => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>',
];
$secOp = ['cash_in_bank' => '＝', 'accounts_receivable' => '+', 'outstanding_checks' => '−'];
$secDot = ['cash_in_bank' => 'var(--bs-green)', 'accounts_receivable' => 'var(--bs-blue)', 'outstanding_checks' => 'var(--bs-amber)'];
?>

<div class="bs-page">

<!-- Header -->
<div class="bs-header-card">
  <div style="position:relative;z-index:1">
    <div class="eyebrow">H Branch · Bank</div>
    <div class="title">Bank Statement</div>
    <div class="subtitle">Cash in Bank + Accounts Receivable − Outstanding Checks · Closing Balance auto-calculated</div>
  </div>
  <div class="bs-header-meta">
    <span class="bs-chip"><?= $ico['cal'] ?> <?= date('M j, Y', strtotime($fDate)) ?></span>
    <?php if ($locked): ?><span class="bs-chip locked"><?= $ico['lock'] ?> Locked</span><?php endif; ?>
    <span class="bs-chip">H</span>
  </div>
</div>

<?php if ($locked): ?>
<div class="locked-banner">
  <?= $ico['lock'] ?>
  <span><?= date('M j, Y', strtotime($fDate)) ?> is locked by management. All fields on this page are read-only.</span>
</div>
<?php endif; ?>

<!-- Controls -->
<div class="bs-controls">
  <form method="GET">
    <label class="bs-date-label" for="bsDate">Date Ends</label>
    <input type="date" id="bsDate" name="date" class="bs-date-input" value="<?= htmlspecialchars($fDate) ?>" onchange="switchDate(this.form)">
    <a href="h_bank_statement.php?export_csv=1&date=<?= htmlspecialchars($fDate) ?>" class="bs-btn"><?= $ico['down'] ?> Download CSV</a>
    <span id="saveStatus" class="bs-autosave <?= $locked ? 'locked' : 'saved' ?>"><span class="dot"></span><span id="saveStatusText"><?= $locked ? 'Locked — read-only' : 'Auto-save on' ?></span></span>
  </form>

  <?php if ($canLock): ?>
  <div class="lock-wrap">
    <button type="button" class="btn-lock <?= $locked ? 'is-locked' : '' ?>" id="lockBtn" onclick="toggleLockPopover(event)"
      title="<?= $locked ? 'Unlock '.date('M j, Y', strtotime($fDate)) : 'Lock '.date('M j, Y', strtotime($fDate)) ?>">
      <?= $locked ? $ico['lock'].' Locked' : $ico['unlock'].' Lock' ?>
    </button>
    <div class="lock-popover" id="lockPopover">
      <div class="lock-popover-title"><?= $locked ? 'Unlock this date?' : 'Lock this date?' ?></div>
      <div class="lock-popover-date"><?= date('l, M j, Y', strtotime($fDate)) ?></div>
      <div class="lock-popover-desc">
        <?= $locked
            ? 'This will make the Bank Statement editable again for this date.'
            : 'This will make the Bank Statement read-only for this date. No one will be able to edit or save changes until it’s unlocked.' ?>
      </div>
      <div class="lock-popover-actions">
        <button type="button" class="btn-cancel" onclick="hideLockPopover()">Cancel</button>
        <button type="button" class="btn-confirm <?= $locked ? 'unlock' : '' ?>" onclick="confirmToggleLock()"><?= $locked ? 'Unlock' : 'Lock' ?></button>
      </div>
    </div>
  </div>
  <?php elseif ($locked): ?>
  <span class="lock-badge-static" title="Locked by management"><?= $ico['lock'] ?> Locked</span>
  <?php endif; ?>
</div>

<div class="bs-layout">

<!-- ═════ LEFT: detail sections ═════ -->
<div class="bs-main">
<?php foreach ($SECTIONS as $sec => $info):
    $rows = $sectionRows[$sec] ?? [];
?>
<!-- <?= $info['label'] ?> SECTION -->
<div class="bs-section" data-section="<?= $sec ?>">
  <div class="bs-section-head">
    <div class="bs-section-title"><span class="op"><?= $secOp[$sec] ?></span><?= $info['label'] ?></div>
    <div class="bs-section-count"><b class="bs-count"><?= max(1, count($rows)) ?></b> <span class="bs-count-lbl"><?= max(1, count($rows)) === 1 ? 'row' : 'rows' ?></span></div>
  </div>
  <div style="overflow-x:auto">
  <table class="bs-table">
    <thead>
      <tr><th>Item</th><th class="col-amt" style="text-align:right">Amount</th><th class="col-act"></th></tr>
    </thead>
    <tbody class="bs-body">
      <?php if (empty($rows)): $rows = [['item_name'=>'','amount'=>0]]; endif; ?>
      <?php foreach ($rows as $r): ?>
      <tr class="bs-row-tr">
        <td><input class="bs-inp txt" type="text" placeholder="Enter name…" value="<?= htmlspecialchars($r['item_name'] ?? '') ?>" oninput="recalc()"></td>
        <td class="col-amt"><input class="bs-inp num" type="number" step="0.01" placeholder="0.00" value="<?= (float)$r['amount'] ?: '' ?>" oninput="recalc()"></td>
        <td class="col-act"><button class="btn-del-row" type="button" title="Remove row" onclick="delRow(this,'<?= $sec ?>')"><?= $ico['x'] ?></button></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
    <tfoot>
      <tr>
        <td class="total-label">Total</td>
        <td class="total-value col-amt" id="tot-<?= $sec ?>"><?= number_format($secTotal($sec), 2) ?></td>
        <td class="col-act"></td>
      </tr>
    </tfoot>
  </table>
  </div>
  <div class="bs-section-foot">
    <button class="btn-add-row" type="button" onclick="addRow('<?= $sec ?>')"><?= $ico['plus'] ?> Add Row</button>
  </div>
</div>
<?php endforeach; ?>
</div>

<!-- ═════ RIGHT: sticky balance summary + remarks ═════ -->
<aside class="bs-aside">
  <div class="bs-summary">
    <div class="bs-summary-title">Balance Summary</div>

    <div class="bs-calc">
      <?php foreach ($SECTIONS as $sec => $info): ?>
      <div class="bs-calc-row <?= $sec === 'outstanding_checks' ? 'minus' : '' ?>">
        <span class="lbl"><span class="dot" style="background:<?= $secDot[$sec] ?>"></span><?= $secOp[$sec] === '＝' ? '' : $secOp[$sec].' ' ?><?= str_replace(' In ', ' in ', ucwords(strtolower($info['label']))) ?></span>
        <span class="val" id="sum-<?= $sec ?>"><?= number_format($secTotal($sec), 2) ?></span>
      </div>
      <?php endforeach; ?>
    </div>

    <div class="bs-hero">
      <div class="bs-label">Closing Balance</div>
      <input class="bs-input readout" id="closing_balance" type="text" readonly value="<?= number_format($closingBalanceCalc, 2) ?>">
    </div>

    <div class="bs-fields">
      <div class="bs-row">
        <div class="bs-label">Opening Balance</div>
        <input class="bs-input" id="opening_balance" type="number" step="0.01" placeholder="0.00" value="<?= $v('opening_balance') ?: '' ?>" oninput="recalc()">
      </div>
      <div class="bs-row">
        <div class="bs-label">ROI Pull Out <small>memo only</small></div>
        <input class="bs-input" id="roi_pull_out" type="number" step="0.01" placeholder="0.00" value="<?= $v('roi_pull_out') ?: '' ?>" oninput="recalc()">
      </div>
    </div>

    <div class="bs-net" id="netBox">
      <div class="bs-label">Net Increase / Decrease in Cash</div>
      <input class="bs-input readout" id="net_change" type="text" readonly value="<?= number_format($netChangeCalc, 2) ?>">
    </div>
  </div>

  <div class="bs-remarks">
    <div class="bs-remarks-title">Remarks</div>
    <textarea id="remarks" placeholder="Optional notes…"><?= htmlspecialchars($vs('remarks')) ?></textarea>
  </div>
</aside>

</div><!-- /.bs-layout -->
</div><!-- /.bs-page -->

<script>
const FDATE = "<?= htmlspecialchars($fDate) ?>";
const REPORT_LOCKED = <?= $locked ? 'true' : 'false' ?>;
const SECTIONS = <?= json_encode(array_keys($SECTIONS)) ?>;

const DEL_ICON = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>';
function fmt(n) { return (Math.round((n + Number.EPSILON) * 100) / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }

// ── Row add/remove ──────────────────────────────────────────
function addRow(section) {
  if (REPORT_LOCKED) return;
  const section_el = document.querySelector(`.bs-section[data-section="${section}"] tbody.bs-body`);
  const tr = document.createElement('tr');
  tr.className = 'bs-row-tr';
  tr.innerHTML = `
    <td><input class="bs-inp txt" type="text" placeholder="Enter name…" oninput="recalc()"></td>
    <td class="col-amt"><input class="bs-inp num" type="number" step="0.01" placeholder="0.00" oninput="recalc()"></td>
    <td class="col-act"><button class="btn-del-row" type="button" title="Remove row" onclick="delRow(this,'${section}')">${DEL_ICON}</button></td>`;
  section_el.appendChild(tr);
  tr.querySelector('input').focus();
  changed();
}
function delRow(btn, section) {
  if (REPORT_LOCKED) return;
  btn.closest('tr').remove();
  changed();
}

// ── Recalculate section totals + balances ───────────────────
function recalc() {
  let cashInBank = 0, accountsReceivable = 0, outstandingChecks = 0;
  SECTIONS.forEach(sec => {
    const section_el = document.querySelector(`.bs-section[data-section="${sec}"]`);
    if (!section_el) return;
    let total = 0;
    section_el.querySelectorAll('tbody.bs-body tr.bs-row-tr').forEach(tr => {
      const amt = parseFloat(tr.querySelector('.bs-inp.num').value) || 0;
      total += amt;
    });
    const totEl = document.getElementById('tot-' + sec);
    if (totEl) totEl.textContent = fmt(total);
    const sumEl = document.getElementById('sum-' + sec);
    if (sumEl) sumEl.textContent = fmt(total);
    const cnt = section_el.querySelector('.bs-count');
    if (cnt) {
      const n = section_el.querySelectorAll('tbody.bs-body tr.bs-row-tr').length;
      cnt.textContent = n;
      section_el.querySelector('.bs-count-lbl').textContent = n === 1 ? 'row' : 'rows';
    }
    if (sec === 'cash_in_bank') cashInBank = total;
    if (sec === 'accounts_receivable') accountsReceivable = total;
    if (sec === 'outstanding_checks') outstandingChecks = total;
  });

  const opening = parseFloat(document.getElementById('opening_balance').value) || 0;
  const closing = cashInBank + accountsReceivable - outstandingChecks;
  const netChange = closing - opening;

  document.getElementById('closing_balance').value = fmt(closing);
  document.getElementById('net_change').value = fmt(netChange);
  const nb = document.getElementById('netBox');
  if (nb) {
    nb.classList.toggle('pos', netChange > 0.004);
    nb.classList.toggle('neg', netChange < -0.004);
  }
}

// ── Auto-save ────────────────────────────────────────────────
// Every edit (typing, add/remove row, opening balance, ROI, remarks)
// saves by itself ~0.8s after you stop. One request carries everything.
let dirty = false, saving = null, timer = null, again = false, retry = null;
const statusEl = document.getElementById('saveStatus');
const statusTx = document.getElementById('saveStatusText');
function setStatus(cls, text) { if (!statusEl) return; statusEl.className = 'bs-autosave ' + cls; statusTx.textContent = text; }

function changed() {
  recalc();
  if (REPORT_LOCKED) return;
  dirty = true;
  setStatus('dirty', 'Unsaved changes…');
  clearTimeout(timer); clearTimeout(retry);
  timer = setTimeout(() => save(), 800);
}

function collectSections() {
  const out = {};
  SECTIONS.forEach(sec => {
    out[sec] = [...document.querySelectorAll(`.bs-section[data-section="${sec}"] tbody.bs-body tr.bs-row-tr`)].map(tr => {
      const i = tr.querySelectorAll('input');
      return { name: i[0]?.value || '', amount: parseFloat(i[1]?.value) || 0 };
    });
  });
  return out;
}

function save(opts = {}) {
  clearTimeout(timer);
  if (REPORT_LOCKED) return Promise.resolve();
  if (saving) { again = true; return saving; }
  dirty = false;
  setStatus('saving', 'Saving…');
  const fd = new FormData();
  fd.append('ajax_save', '1');
  fd.append('report_date', FDATE);
  fd.append('opening_balance', parseFloat(document.getElementById('opening_balance').value) || 0);
  fd.append('roi_pull_out', parseFloat(document.getElementById('roi_pull_out').value) || 0);
  fd.append('remarks', document.getElementById('remarks').value || '');
  fd.append('sections', JSON.stringify(collectSections()));
  saving = (async () => {
    try {
      const res  = await fetch('h_bank_statement.php', { method: 'POST', body: fd, keepalive: !!opts.keepalive });
      const data = await res.json();
      if (!data.ok) throw new Error(data.msg || 'Save failed');
      if (!dirty) setStatus('saved', 'Saved ' + (data.saved_at || ''));
    } catch (e) {
      dirty = true;
      setStatus('error', 'Not saved — retrying…');
      showToast('❌ ' + e.message, 'error');
      retry = setTimeout(() => save(), 5000);
    } finally {
      saving = null;
      if (again) { again = false; save(); }
    }
  })();
  return saving;
}

async function switchDate(form) {            // never lose edits when changing date
  clearTimeout(timer);
  if (dirty) await save(); else if (saving) await saving;
  form.submit();
}
window.addEventListener('beforeunload', () => { if (dirty) save({ keepalive: true }); });
document.addEventListener('visibilitychange', () => { if (document.hidden && dirty) save({ keepalive: true }); });

// Any typing inside the page triggers recalculation + auto-save
document.querySelector('.bs-layout').addEventListener('input', e => {
  if (e.target.matches('input, textarea') && !e.target.readOnly) changed();
});

function showToast(msg, type) {
  const t = document.createElement('div');
  t.className = 'flash flash-' + (type || 'success') + ' toast';
  t.textContent = msg;
  document.body.appendChild(t);
  setTimeout(() => t.remove(), 4000);
}

// ── Lock popover ─────────────────────────────────────────────
function toggleLockPopover(e) {
  e.stopPropagation();
  const pop = document.getElementById('lockPopover');
  if (!pop) return;
  pop.style.display = (pop.style.display === 'block') ? 'none' : 'block';
}
function hideLockPopover() {
  const pop = document.getElementById('lockPopover');
  if (pop) pop.style.display = 'none';
}
document.addEventListener('click', function(e) {
  const pop = document.getElementById('lockPopover');
  const btn = document.getElementById('lockBtn');
  if (!pop || pop.style.display !== 'block') return;
  if (!pop.contains(e.target) && e.target !== btn) hideLockPopover();
});

async function confirmToggleLock() {
  const willLock = !REPORT_LOCKED;
  hideLockPopover();

  const fd = new FormData();
  fd.append('ajax_toggle_lock', '1');
  fd.append('report_date', FDATE);
  fd.append('lock', willLock ? '1' : '0');

  try {
    const res = await fetch('h_bank_statement.php', { method: 'POST', body: fd });
    const data = await res.json();
    if (data.ok) {
      showToast(willLock ? ('🔒 Locked ' + FDATE) : ('🔓 Unlocked ' + FDATE), 'success');
      setTimeout(function () { location.reload(); }, 700);
    } else {
      showToast('❌ ' + (data.msg || 'Could not update lock.'), 'error');
    }
  } catch (e) {
    showToast('❌ Network error', 'error');
  }
}

// ── Lock the whole page (all fields read-only) ────────────────
function lockPage() {
  document.querySelectorAll('input, select, textarea').forEach(function (el) {
    if (el.name === 'date') return;
    if (el.id === 'closing_balance' || el.id === 'net_change') return; // already readonly
    el.disabled = true;
  });
  document.querySelectorAll('.btn-add-row, .btn-del-row').forEach(function (el) {
    el.style.display = 'none';
  });
  document.querySelectorAll('.bs-controls button').forEach(function (btn) {
    if (btn.textContent.includes('Save')) {
      btn.disabled = true;
      btn.style.opacity = '.5';
      btn.style.cursor = 'not-allowed';
    }
  });
}

document.addEventListener('DOMContentLoaded', () => {
  recalc();
  if (REPORT_LOCKED) lockPage();
});
</script>