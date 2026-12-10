<?php
// ============================================================
//  dois_cogs_monitoring.php — Dois Daily COGS Monitoring
//  Layout and formulas follow the "COGS 2026 MONITORING — DOIS" Excel:
//    D  = B − C                      (Kitchen copy − Rhea copy)
//    N  TOTAL COGS = B + E + F + G + H   (B = DOIS KITCHEN COPY; the month's source can be switched to C = RHEA COPY)
//    O  COGS %     = N / S           (S = GROSS LESS: MKTG. PULLOUT + VAT EXEMPT)
//    P  MKTG. PULLOUT AT COST = Q × 45%
//    T  AUTO WARNED = O > 45.5% → "COGS OVER COST" else "COGS PASSED"
//    X  MP %       = W / S
//    Summary under the table: total COGS less mktg pull-out, purchases table, target sales.
// ============================================================
require_once '../config.php';
require_once '../auth.php';
requireLogin();
enforceCashierAccess();

if (isBranch() && currentBranch() !== 'Dois') {
    header('Location: ../dashboard.php'); exit;
}

$pdo  = getPDO();
$user = currentUser();

// ── Create table ─────────────────────────────────────────
$pdo->exec("CREATE TABLE IF NOT EXISTS `dois_cogs_monitoring` (
    `id`                  int(11) NOT NULL AUTO_INCREMENT,
    `entry_date`          date NOT NULL,
    `store_name`          varchar(50) NOT NULL DEFAULT 'Dois',
    `sm_kitchen_copy`     decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Dois kitchen copy — billing to Commi (COGS)',
    `rhea_copy`           decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Rhea copy — billing to Commi (COGS)',
    `rhea_copy_parcel`    decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Gulay billing',
    `gulay`               decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Gulay (store expenses)',
    `other_expenses`      decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT '(COGS) tube ice, drinks, etc.',
    `bottled_water_sodas` decimal(12,2) NOT NULL DEFAULT 0.00,
    `transpo_df_expenses` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT '(NON COGS)',
    `staff_meal_expenses` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT '(NON COGS)',
    `office_supplies`     decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Frontline Expenses (NON COGS)',
    `dining_supplies`     decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Frontline Expenses (NON COGS)',
    `refund_misc`         decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Miscellaneous (NON COGS)',
    `total_sales_per_day` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Total sales from POS',
    `total_mp`            decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Manpower',
    `cogs_threshold_pct`  decimal(5,2)  NOT NULL DEFAULT 45.50,
    `mp_threshold_pct`    decimal(5,2)  NOT NULL DEFAULT 7.00,
    `sort_order`          int(4) NOT NULL DEFAULT 0,
    `saved_by`            varchar(100) DEFAULT NULL,
    `updated_at`          timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

// columns added for the Excel layout (guarded, run once)
try {
    $have = $pdo->query("SHOW COLUMNS FROM `dois_cogs_monitoring`")->fetchAll(PDO::FETCH_COLUMN);
    $add = [
        'gulay_store_copy' => "Gulay store copy (Commi bill)",
        'mikmik'           => "Seafood — Mik Mik",
        'direct_purchases' => "Seafood — direct purchases (asstd)",
        'daily_sales'      => "Total sales per day",
        'extra_fees'       => "Extra fees / voucher sold",
        'mkt_pullout'      => "Marketing pull-out",
        'gross_sales'      => "Gross sales (POS reading less marketing pull-out)",
        'gas_kg'           => "Gas consumption — KG",
        'gas_amount'       => "Gas consumption — amount",
    ];
    foreach ($add as $col => $cm) if (!in_array($col, $have, true))
        $pdo->exec("ALTER TABLE `dois_cogs_monitoring` ADD COLUMN `$col` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT '" . addslashes($cm) . "'");
    // bottled water / sodas now belong to "Others expenses (tube ice, drinks, etc.)"
    $pdo->exec("UPDATE `dois_cogs_monitoring` SET other_expenses = other_expenses + bottled_water_sodas, bottled_water_sodas = 0 WHERE bottled_water_sodas <> 0");
} catch (Throwable $e) {}

// Which "BILLING TO COMMI (COGS)" column is counted in TOTAL COGS (per month). Default: RHEA COPY.
$pdo->exec("CREATE TABLE IF NOT EXISTS `dois_cogs_monitoring_set` (
    `ym`           char(7) NOT NULL,
    `commi_source` varchar(10) NOT NULL DEFAULT 'kitchen',
    `target_sales` decimal(14,2) NOT NULL DEFAULT 2250000.00,
    PRIMARY KEY (`ym`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

// older installs created the settings table without the target-sales column
try {
    $hc = $pdo->query("SHOW COLUMNS FROM `dois_cogs_monitoring_set` LIKE 'target_sales'")->fetch();
    if (!$hc) $pdo->exec("ALTER TABLE `dois_cogs_monitoring_set` ADD COLUMN `target_sales` decimal(14,2) NOT NULL DEFAULT 2250000.00");
} catch (Throwable $e) {}

const COGS_LIMIT = 45.5;   // % — "COGS PASSED" below this, "COGS OVER COST" otherwise (same as the Excel)

// DB column ⇄ field order used by the table (index = position in the row)
$FIELDS = ['sm_kitchen_copy','rhea_copy','gulay_store_copy','gulay','direct_purchases','other_expenses',
           'transpo_df_expenses','staff_meal_expenses','office_supplies','dining_supplies','refund_misc',
           'mkt_pullout','gross_sales','total_sales_per_day','gas_kg','gas_amount','total_mp'];

// ── AJAX: Save row ───────────────────────────────────────
// The DOIS KITCHEN COPY column feeds the permanent "DOIS" line of COGS → Purchases by Commi,
// so after any change here refresh the COGS PURC./COS (runs after the JSON reply is sent).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['ajax_action'] ?? '', ['save_row','import_rows','delete_row','clear_month','save_commi_source'], true)) {
    register_shutdown_function(function () use ($pdo) {
        $f = __DIR__ . '/../lib/expense_sync.php';
        if (!is_file($f)) return;
        require_once $f;
        try { expSyncCogsPurchases($pdo, 'dois_cogs', 'dois_expenses', 'Dois', null, false); } catch (Throwable $e) {}
    });
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax_action'] ?? '') === 'save_target') {
    header('Content-Type: application/json');
    $ym  = trim($_POST['ym'] ?? '');
    $tg  = round((float)str_replace(',', '', (string)($_POST['target'] ?? 0)), 2);
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) { echo json_encode(['ok'=>false,'msg'=>'Bad month.']); exit; }
    try {
        $src = 'kitchen';
        $q = $pdo->prepare("SELECT commi_source FROM dois_cogs_monitoring_set WHERE ym=?"); $q->execute([$ym]);
        $cur = $q->fetchColumn(); if ($cur === 'rhea') $src = 'rhea';
        $pdo->prepare("INSERT INTO dois_cogs_monitoring_set (ym,commi_source,target_sales) VALUES (?,?,?) ON DUPLICATE KEY UPDATE target_sales=VALUES(target_sales)")->execute([$ym, $src, $tg]);
        echo json_encode(['ok'=>true]);
    } catch (Throwable $e) { echo json_encode(['ok'=>false,'msg'=>$e->getMessage()]); }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax_action'] ?? '') === 'save_commi_source') {
    header('Content-Type: application/json');
    $ym  = trim($_POST['ym'] ?? '');
    $src = (($_POST['source'] ?? '') === 'kitchen') ? 'kitchen' : 'rhea';
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) { echo json_encode(['ok'=>false,'msg'=>'Bad month.']); exit; }
    try {
        $pdo->prepare("INSERT INTO dois_cogs_monitoring_set (ym,commi_source) VALUES (?,?) ON DUPLICATE KEY UPDATE commi_source=VALUES(commi_source)")->execute([$ym, $src]);
        echo json_encode(['ok'=>true,'source'=>$src]);
    } catch (Throwable $e) { echo json_encode(['ok'=>false,'msg'=>$e->getMessage()]); }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax_action'] ?? '') === 'save_row') {
    header('Content-Type: application/json');
    try {
        $id         = (int)($_POST['id'] ?? 0);
        $store_name = isBranch() ? currentBranch() : 'Dois';
        $entryDate  = $_POST['entry_date'] ?? '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $entryDate)) { echo json_encode(['ok'=>false,'msg'=>'Pick a date first']); exit; }
        $vals = [];
        foreach ($FIELDS as $f) $vals[$f] = (float)str_replace(',', '', (string)($_POST[$f] ?? 0));
        $so = (int)($_POST['sort_order'] ?? 0);
        if ($id > 0) {
            $sets = implode(',', array_map(fn($f) => "`$f`=?", $FIELDS));
            $pdo->prepare("UPDATE dois_cogs_monitoring SET entry_date=?,store_name=?,$sets,cogs_threshold_pct=?,sort_order=?,saved_by=? WHERE id=?")
                ->execute(array_merge([$entryDate,$store_name], array_values($vals), [COGS_LIMIT,$so,$user['name'],$id]));
        } else {
            $cols = implode(',', array_map(fn($f) => "`$f`", $FIELDS));
            $qs   = implode(',', array_fill(0, count($FIELDS), '?'));
            $pdo->prepare("INSERT INTO dois_cogs_monitoring (entry_date,store_name,$cols,cogs_threshold_pct,sort_order,saved_by) VALUES (?,?,$qs,?,?,?)")
                ->execute(array_merge([$entryDate,$store_name], array_values($vals), [COGS_LIMIT,$so,$user['name']]));
            $id = (int)$pdo->lastInsertId();
        }
        echo json_encode(['ok'=>true,'id'=>$id]);
    } catch (Throwable $e) { echo json_encode(['ok'=>false,'msg'=>$e->getMessage()]); }
    exit;
}

// ── AJAX: Import rows (from an Excel month sheet, parsed in the browser) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax_action'] ?? '') === 'import_rows') {
    header('Content-Type: application/json');
    try {
        $in = json_decode($_POST['rows'] ?? '[]', true);
        if (!is_array($in) || !$in) { echo json_encode(['ok'=>false,'msg'=>'Nothing to import.']); exit; }
        if (count($in) > 400) { echo json_encode(['ok'=>false,'msg'=>'Too many rows.']); exit; }
        $overwrite  = ($_POST['overwrite'] ?? '1') === '1';
        $store_name = isBranch() ? currentBranch() : 'Dois';
        $sel = $pdo->prepare("SELECT id FROM dois_cogs_monitoring WHERE store_name=? AND entry_date=? ORDER BY id LIMIT 1");
        $sets = implode(',', array_map(fn($f) => "`$f`=?", $FIELDS));
        $upd = $pdo->prepare("UPDATE dois_cogs_monitoring SET $sets,cogs_threshold_pct=?,sort_order=?,saved_by=? WHERE id=?");
        $cols = implode(',', array_map(fn($f) => "`$f`", $FIELDS));
        $qs   = implode(',', array_fill(0, count($FIELDS), '?'));
        $ins = $pdo->prepare("INSERT INTO dois_cogs_monitoring (entry_date,store_name,$cols,cogs_threshold_pct,sort_order,saved_by) VALUES (?,?,$qs,?,?,?)");
        $nIns = $nUpd = $nSkip = 0;
        $pdo->beginTransaction();
        foreach ($in as $r) {
            $d = (string)($r['entry_date'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) continue;
            $vals = [];
            foreach ($FIELDS as $f) $vals[] = round((float)($r[$f] ?? 0), 2);
            $so = (int)substr($d, 8, 2);
            $sel->execute([$store_name, $d]);
            $eid = (int)$sel->fetchColumn();
            if ($eid > 0) {
                if (!$overwrite) { $nSkip++; continue; }
                $upd->execute(array_merge($vals, [COGS_LIMIT, $so, $user['name'], $eid]));
                $nUpd++;
            } else {
                $ins->execute(array_merge([$d, $store_name], $vals, [COGS_LIMIT, $so, $user['name']]));
                $nIns++;
            }
        }
        $pdo->commit();
        echo json_encode(['ok'=>true,'inserted'=>$nIns,'updated'=>$nUpd,'skipped'=>$nSkip]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['ok'=>false,'msg'=>$e->getMessage()]);
    }
    exit;
}

// ── AJAX: Delete row ──────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax_action'] ?? '') === 'delete_row') {
    header('Content-Type: application/json');
    try {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare("DELETE FROM dois_cogs_monitoring WHERE id=?")->execute([$id]);
        echo json_encode(['ok'=>true]);
    } catch (Throwable $e) { echo json_encode(['ok'=>false,'msg'=>$e->getMessage()]); }
    exit;
}

// ── AJAX: Clear every row of one month (asked for in the page, after a confirmation) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax_action'] ?? '') === 'clear_month') {
    header('Content-Type: application/json');
    try {
        $cy = (int)($_POST['year'] ?? 0); $cm = (int)($_POST['month'] ?? 0);
        if ($cy < 2000 || $cm < 1 || $cm > 12) { echo json_encode(['ok'=>false,'msg'=>'Invalid month']); exit; }
        $cs = sprintf('%04d-%02d-01', $cy, $cm); $ce = date('Y-m-t', strtotime($cs));
        [$cb, $cbp] = branchFilter('store_name');
        $del = $pdo->prepare("DELETE FROM dois_cogs_monitoring WHERE entry_date BETWEEN ? AND ? AND $cb");
        $del->execute(array_merge([$cs, $ce], $cbp));
        echo json_encode(['ok'=>true,'deleted'=>$del->rowCount()]);
    } catch (Throwable $e) { echo json_encode(['ok'=>false,'msg'=>$e->getMessage()]); }
    exit;
}

// ── Filters ───────────────────────────────────────────────
$months = ['January','February','March','April','May','June','July','August','September','October','November','December'];
$fYear  = (int)($_GET['year']  ?? date('Y'));
$fMonth = (int)($_GET['month'] ?? date('n'));
$fMonth = max(1, min(12, $fMonth));
$mStart = sprintf('%04d-%02d-01', $fYear, $fMonth);
$mEnd   = date('Y-m-t', strtotime($mStart));

// which BILLING TO COMMI (COGS) column counts as COGS this month: 'kitchen' (default — B of the Excel) or 'rhea' (C)
$commiSrc = 'kitchen'; $targetSales = 2250000.0;
try {
    $q = $pdo->prepare("SELECT commi_source, target_sales FROM dois_cogs_monitoring_set WHERE ym=?"); $q->execute([sprintf('%04d-%02d', $fYear, $fMonth)]);
    if ($sr = $q->fetch(PDO::FETCH_ASSOC)) { if ($sr['commi_source'] === 'rhea') $commiSrc = 'rhea'; $targetSales = (float)$sr['target_sales']; }
} catch (Throwable $e) {}

[$bClause, $bParams] = branchFilter('store_name');
$stmt = $pdo->prepare("SELECT * FROM dois_cogs_monitoring WHERE entry_date BETWEEN ? AND ? AND $bClause ORDER BY entry_date,sort_order,id");
$stmt->execute(array_merge([$mStart, $mEnd], $bParams));
$rows = $stmt->fetchAll();

// the Excel formulas
function calcRow(array $r): array {
    global $commiSrc;
    $b = (float)$r['sm_kitchen_copy']; $c = (float)$r['rhea_copy'];
    $base = ($commiSrc === 'rhea') ? $c : $b;          // N = B + SUM(E:H)  (B = DOIS KITCHEN COPY, unless the month is switched to RHEA COPY)
    $n = $base + (float)$r['gulay_store_copy'] + (float)$r['gulay'] + (float)$r['direct_purchases'] + (float)$r['other_expenses'];
    $sv = (float)$r['total_sales_per_day'];             // S = GROSS LESS: MKTG. PULLOUT + VAT EXEMPT
    return [
        'diff'    => $b - $c,                                           // D = B − C
        'cogs'    => $n,                                                // N
        'pct'     => $sv > 0 ? $n / $sv * 100 : null,                   // O = N / S
        'mktCost' => (float)$r['mkt_pullout'] * 0.45,                   // P = Q × 45%
        'status'  => $sv > 0 ? (($n / $sv * 100) > COGS_LIMIT ? 'COGS OVER COST' : 'COGS PASSED') : '',   // T
        'mpPct'   => $sv > 0 ? (float)$r['total_mp'] / $sv * 100 : null, // X = W / S
    ];
}
$nf = fn($v) => number_format((float)$v, 2);

// ── Excel export ──────────────────────────────────────────
if (isset($_GET['export_csv'])) {
    require_once __DIR__ . '/../lib/xlsx_writer.php';
    require_once __DIR__ . '/../lib/branch_colors.php';
    $x = new SimpleXlsxWriter(branchAccentColor('Dois'));
    $x->title('DOIS COGS MONITORING');
    $x->subtitle(strtoupper($months[$fMonth-1]) . ' ' . $fYear);
    $x->blank();
    $x->header(['DATE','DOIS KITCHEN COPY (COGS)','RHEA COPY (BILLING FROM COMMI)','DIFFERENCE (B − C)','GULAY STORE COPY (COMMI BILL)','GULAY (STORE EXPENSES)',
        'DIRECT PURCHASES (ASSTD)','COGS OTHERS EXPENSES (TUBE ICE, DRINKS, ETC.)','TRANSPO/DF EXPENSES (NON COGS)','STAFF MEAL EXPENSES (NON COGS)',
        'OFFICE SUPPLIES (NON COGS)','DINING SUPPLIES (NON COGS)','MISCELLANEOUS (NON COGS)','TOTAL COGS (NOT INCLUDED GAS & MP)','%',
        'MKTG. PULLOUT AT COST','MKTG. PULLOUT','GROSS SALES','GROSS LESS: MKTG. PULLOUT + VAT EXEMPT','AUTO WARNED','GAS KG','GAS AMOUNT','MANPOWER COST','MP %']);
    $T = array_fill_keys(['b','c','d','e','f','g','h','i','j','k','l','m','n','p','q','r','s','u','v','w'], 0.0);
    foreach ($rows as $r) {
        $c = calcRow($r);
        $T['b']+=$r['sm_kitchen_copy']; $T['c']+=$r['rhea_copy']; $T['d']+=$c['diff']; $T['e']+=$r['gulay_store_copy']; $T['f']+=$r['gulay'];
        $T['g']+=$r['direct_purchases']; $T['h']+=$r['other_expenses']; $T['i']+=$r['transpo_df_expenses']; $T['j']+=$r['staff_meal_expenses'];
        $T['k']+=$r['office_supplies']; $T['l']+=$r['dining_supplies']; $T['m']+=$r['refund_misc']; $T['n']+=$c['cogs']; $T['p']+=$c['mktCost'];
        $T['q']+=$r['mkt_pullout']; $T['r']+=$r['gross_sales']; $T['s']+=$r['total_sales_per_day']; $T['u']+=$r['gas_kg']; $T['v']+=$r['gas_amount']; $T['w']+=$r['total_mp'];
        $x->row([date('d-M-y', strtotime($r['entry_date'])), $r['sm_kitchen_copy'], $r['rhea_copy'], round($c['diff'],2), $r['gulay_store_copy'], $r['gulay'],
            $r['direct_purchases'], $r['other_expenses'], $r['transpo_df_expenses'], $r['staff_meal_expenses'], $r['office_supplies'], $r['dining_supplies'],
            $r['refund_misc'], round($c['cogs'],2), $c['pct'] === null ? '' : round($c['pct'],2) . '%', round($c['mktCost'],2), $r['mkt_pullout'], $r['gross_sales'],
            $r['total_sales_per_day'], $c['status'], $r['gas_kg'], $r['gas_amount'], $r['total_mp'], $c['mpPct'] === null ? '' : round($c['mpPct'],2) . '%']);
    }
    $tp = $T['s'] > 0 ? $T['n'] / $T['s'] * 100 : null;
    $x->totalRow(['TOTAL', round($T['b'],2), round($T['c'],2), round($T['d'],2), round($T['e'],2), round($T['f'],2), round($T['g'],2), round($T['h'],2), round($T['i'],2),
        round($T['j'],2), round($T['k'],2), round($T['l'],2), round($T['m'],2), round($T['n'],2), $tp === null ? '' : round($tp,2) . '%', round($T['p'],2),
        round($T['q'],2), round($T['r'],2), round($T['s'],2), $tp === null ? '' : ($tp > COGS_LIMIT ? 'COGS OVER COST' : 'COGS PASSED'),
        round($T['u'],2), round($T['v'],2), round($T['w'],2), $T['s'] > 0 ? round($T['w'] / $T['s'] * 100, 2) . '%' : '']);
    $x->blank();
    $x->row(['TOTAL COGS', round($T['n'],2)]);
    $x->row(['TOTAL MKTG PULL-OUT AT COST', round($T['p'],2)]);
    $x->row(['TOTAL COGS LESS MKTG. PULL-OUT', round($T['n'] - $T['p'],2), $T['s'] > 0 ? round(($T['n'] - $T['p']) / $T['s'] * 100, 2) . '%' : '']);
    $x->blank();
    $x->footer('NOTE: COST OF GOODS SHOULD NOT EXCEED ' . COGS_LIMIT . '% — Generated by SalesHub ' . date('Y-m-d H:i:s'));
    $x->columnWidths(array_merge([11], array_fill(0, 24, 14)));
    $x->output('Dois_COGS_Monitoring_' . $fYear . '_' . sprintf('%02d', $fMonth) . '.xlsx');
    exit;
}

$pageTitle  = 'Dois COGS Monitoring';
$activePage = 'dois_cogs_monitoring';
$bodyClass = 'sp-dois_cogs_monitoring';
include '../layout.php';

// one input cell
function cmi(string $f, $v, string $cls = ''): string {
    $show = ((float)$v) != 0 ? number_format((float)$v, 2) : '';
    return '<td><input class="ci num ' . $cls . '" data-f="' . $f . '" type="text" inputmode="decimal" autocomplete="off" value="' . $show . '" placeholder="0.00"></td>';
}
function cmc(string $k, string $txt, string $cls = ''): string {
    return '<td class="calc ' . $cls . '" data-c="' . $k . '">' . $txt . '</td>';
}
function rowHtml(array $r): string {
    $c = calcRow($r);
    $n = fn($v) => number_format((float)$v, 2);
    $h  = '<tr data-id="' . (int)$r['id'] . '">';
    $h .= '<td class="sticky-date"><input class="ci dt" data-f="entry_date" type="date" value="' . htmlspecialchars($r['entry_date']) . '"></td>';
    $h .= cmi('sm_kitchen_copy', $r['sm_kitchen_copy'], 'cg');                  // B
    $h .= cmi('rhea_copy', $r['rhea_copy'], 'cg');                              // C
    $h .= cmc('diff', $n($c['diff']), 'nc');                                    // D = B − C
    $h .= cmi('gulay_store_copy', $r['gulay_store_copy'], 'cg');                // E
    $h .= cmi('gulay', $r['gulay'], 'cg');                                      // F
    $h .= cmi('direct_purchases', $r['direct_purchases'], 'cg');                // G
    $h .= cmi('other_expenses', $r['other_expenses'], 'cg');                    // H
    $h .= cmi('transpo_df_expenses', $r['transpo_df_expenses'], 'nn');          // I
    $h .= cmi('staff_meal_expenses', $r['staff_meal_expenses'], 'nn');          // J
    $h .= cmi('office_supplies', $r['office_supplies'], 'nn');                  // K
    $h .= cmi('dining_supplies', $r['dining_supplies'], 'nn');                  // L
    $h .= cmi('refund_misc', $r['refund_misc'], 'nn');                          // M
    $h .= cmc('cogs', $n($c['cogs']), 'tot');                                   // N
    $h .= cmc('pct', $c['pct'] === null ? '' : number_format($c['pct'], 2) . '%', 'tot');   // O
    $h .= cmc('mktCost', $n($c['mktCost']));                                    // P
    $h .= cmi('mkt_pullout', $r['mkt_pullout']);                                // Q
    $h .= cmi('gross_sales', $r['gross_sales']);                                // R
    $h .= cmi('total_sales_per_day', $r['total_sales_per_day'], 'pos');         // S
    $h .= '<td class="calc" data-c="status">' . ($c['status'] === '' ? '' : '<span class="badge ' . ($c['status'] === 'COGS PASSED' ? 'badge-ok' : 'badge-bad') . '">' . $c['status'] . '</span>') . '</td>';   // T
    $h .= cmi('gas_kg', $r['gas_kg']);                                          // U
    $h .= cmi('gas_amount', $r['gas_amount']);                                  // V
    $h .= cmi('total_mp', $r['total_mp']);                                      // W
    $h .= cmc('mpPct', $c['mpPct'] === null ? '' : number_format($c['mpPct'], 2) . '%');    // X
    $h .= '<td class="act-td"><button class="btn-dl" onclick="deleteRow(this)" title="Delete">✕</button><div class="row-st"></div></td>';
    return $h . '</tr>';
}
$blank = array_fill_keys(array_merge($FIELDS, ['entry_date','id']), 0); $blank['entry_date'] = ''; $blank['id'] = 0;
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css?v=<?= @filemtime(__DIR__ . '/../assets/css/style.css') ?: time() ?>">
<script>
/* If style.css did not load completely (slow / dropped request), load it again instead of showing an unstyled page */
(function () {
  function ok() { return getComputedStyle(document.documentElement).getPropertyValue('--css-ok').trim() === '1'; }
  function fix() {
    if (ok()) return;
    var l = document.querySelector('link[href*="assets/css/style.css"]'); if (!l) return;
    var n = document.createElement('link'); n.rel = 'stylesheet'; n.href = l.href.replace(/[?&]r=\d+/, '') + (l.href.indexOf('?') < 0 ? '?' : '&') + 'r=' + Date.now();
    n.onload = function () { if (!ok()) again(); }; n.onerror = again; document.head.appendChild(n);
  }
  function again() { try { if (!sessionStorage.getItem('cssRetry')) { sessionStorage.setItem('cssRetry', '1'); location.reload(); } } catch (e) {} }
  window.addEventListener('load', function () { setTimeout(fix, 150); if (ok()) { try { sessionStorage.removeItem('cssRetry'); } catch (e) {} } });
})();
</script>

<div class="section-header">
  <div>
    <div class="section-title">Dois COGS <span>Monitoring</span></div>
    <div class="section-subtitle">Daily COGS &amp; Manpower — <?=$months[$fMonth-1]?> <?=$fYear?> · same layout and formulas as the Excel</div>
  </div>
  <div class="sx-14 dm-1">
    <button type="button" class="btn btn-ghost" onclick="openImport()">⬆ Import Excel</button>
    <button type="button" class="sx-13 btn btn-ghost dm-2" onclick="openClear()">🗑 Clear <?=$months[$fMonth-1]?></button>
    <a class="btn btn-primary" href="?export_csv=1&month=<?=$fMonth?>&year=<?=$fYear?>">⬇ Download Excel</a>
  </div>
</div>

<!-- Clear-month confirmation -->
<div id="clrOverlay" class="imp-overlay" onclick="if(event.target===this)closeClear()">
  <div class="sx-12 imp-box" >
    <div class="imp-head"><b>Clear all <?=$months[$fMonth-1]?> <?=$fYear?> data?</b><button type="button" class="imp-x" onclick="closeClear()">✕</button></div>
    <div class="imp-body">
      <p class="sx-11">This permanently deletes <b id="clrCount">0</b> row(s) of <?=$months[$fMonth-1]?> <?=$fYear?> from COGS Monitoring. It cannot be undone.</p>
      <p class="sx-10 dm-3">Type <b>CLEAR</b> to confirm.</p>
      <input type="text" id="clrWord" autocomplete="off" placeholder="CLEAR" class="sx-9" oninput="document.getElementById('clrGo').disabled = this.value.trim().toUpperCase() !== 'CLEAR'">
      <div id="clrErr" class="imp-err"></div>
    </div>
    <div class="imp-foot">
      <button type="button" class="btn btn-ghost" onclick="closeClear()">Cancel</button>
      <button type="button" class="sx-8 btn btn-primary dm-4" id="clrGo" onclick="clearMonth()" disabled>Yes, clear all</button>
    </div>
  </div>
</div>

<!-- Import modal -->
<div id="impOverlay" class="imp-overlay" onclick="if(event.target===this)closeImport()">
  <div class="imp-box">
    <div class="imp-head"><b>Import COGS Monitoring from Excel</b><button type="button" class="imp-x" onclick="closeImport()">✕</button></div>
    <div class="imp-body">
      <label class="imp-lbl">1 · Excel file (.xlsx)</label>
      <input type="file" id="impFile" accept=".xlsx,.xlsm,.xls" onchange="impLoad(this.files[0])">
      <div class="dm-5" id="impStep2">
        <label class="imp-lbl">2 · Which sheet (month) in the Excel?</label>
        <select id="impSheet" onchange="impPick()"></select>
        <label class="imp-lbl">3 · Import into which month?</label>
        <div class="sx-7 dm-1">
          <select id="impMonth" onchange="impPreview()"><?php for($m=1;$m<=12;$m++): ?><option value="<?=$m?>"><?=$months[$m-1]?></option><?php endfor; ?></select>
          <select id="impYear" onchange="impPreview()"><?php for($y=2050;$y>=2020;$y--): ?><option value="<?=$y?>"><?=$y?></option><?php endfor; ?></select>
        </div>
        <label class="imp-chk"><input type="checkbox" id="impOver" checked> Replace days that already have data (untick to keep them and only add new days)</label>
        <div id="impInfo" class="imp-info"></div>
        <div id="impPrev" class="imp-prev"></div>
      </div>
      <div id="impErr" class="imp-err"></div>
    </div>
    <div class="imp-foot">
      <button type="button" class="btn btn-ghost" onclick="closeImport()">Cancel</button>
      <button type="button" class="btn btn-primary" id="impGo" onclick="impRun()" disabled>Import</button>
    </div>
  </div>
</div>

<?php if (isset($_GET['cleared'])): ?><div class="sx-6 card dm-2">🗑 Cleared <?= (int)$_GET['cleared'] ?> row(s) for <?= $months[$fMonth-1] ?> <?= $fYear ?>.</div><?php endif; ?>
<?php if (isset($_GET['imported'])): ?><div class="sx-6 card dm-6">✓ Imported <?= (int)$_GET['imported'] ?> day(s) from Excel.</div><?php endif; ?>

<!-- Month / Year tabs -->
<div class="sx-5 card" >
  <div class="sx-4 dm-1">
    <?php for($m=1;$m<=12;$m++): ?>
    <a href="?month=<?=$m?>&year=<?=$fYear?>"
       class="dm-tab<?= $fMonth===$m ? ' dm-tab-on' : '' ?>">
      <?=substr($months[$m-1],0,3)?>
    </a>
    <?php endfor; ?>
    <div class="sx-3">
      <select onchange="window.location='?month=<?=$fMonth?>&year='+this.value"
              class="sx-2 form-control dm-7">
        <?php for($y=2050;$y>=2020;$y--): ?>
        <option value="<?=$y?>" <?=$fYear===$y?'selected':''?>><?=$y?></option>
        <?php endfor; ?>
      </select>
    </div>
  </div>
</div>

<div class="sx-1 card" >
  <div class="legend">
    <span><i class="lg cg"></i> COGS (counted in TOTAL COGS)</span>
    <span><i class="lg nn"></i> NON COGS</span>
    <span>TOTAL COGS = <b id="srcName"><?= $commiSrc === 'rhea' ? 'Rhea copy' : 'Dois kitchen copy' ?></b> + Gulay store copy + Gulay + Direct purchases + Others (gas &amp; MP not included) · COGS % = TOTAL COGS ÷ GROSS LESS MKTG. PULLOUT + VAT EXEMPT · must stay under <?= COGS_LIMIT ?>%</span>
  </div>
  <div class="srcbar">
    <b>COMMI BILL counted as COGS:</b>
    <span class="srcpill" id="srcPill"><?= $commiSrc === 'rhea' ? 'RHEA COPY' : 'DOIS KITCHEN COPY' ?></span>
    <span class="srcnote">for <?= $months[$fMonth-1] ?> <?= $fYear ?> · change it in <a href="dois_cogs.php?month=<?= $fMonth ?>&year=<?= $fYear ?>">COGS → Purchases by Commi</a></span>
  </div>
  <div class="tblwrap">
  <table class="cogs-tbl" id="cogsTbl">
    <thead>
      <tr>
        <th rowspan="2" class="sticky-date">DATE</th>
        <th colspan="3" class="g-commi">COMMI BILL (POS)</th>
        <th colspan="2" class="g-cogs">GULAY EXPENSES</th>
        <th rowspan="2" class="g-cogs">SEAFOODS<br><span class="sub">DIRECT PURCHASES (ASSTD)</span></th>
        <th rowspan="2" class="g-cogs">COGS OTHERS EXPENSES<br><span class="sub">TUBE ICE, DRINKS, ETC.</span></th>
        <th rowspan="2" class="g-non">TRANSPO/DF EXPENSES<br><span class="sub">(NON COGS)</span></th>
        <th rowspan="2" class="g-non">STAFF MEAL EXPENSES<br><span class="sub">(NON COGS)</span></th>
        <th colspan="2" class="g-non">FRONTLINE EXPENSES</th>
        <th rowspan="2" class="g-non">MISCELLANEOUS<br><span class="sub">(NON COGS)</span></th>
        <th colspan="2" class="g-tot">TOTAL (COGS)</th>
        <th rowspan="2">MKTG. PULLOUT AT COST</th>
        <th rowspan="2">MKTG. PULLOUT</th>
        <th rowspan="2">GROSS SALES</th>
        <th rowspan="2">GROSS LESS: MKTG. PULLOUT<br>+ VAT EXEMPT</th>
        <th rowspan="2" class="g-tot">AUTO WARNED<br><span class="sub">(IF COGS EXCEED)</span></th>
        <th colspan="2">GAS CONSUMPTIONS</th>
        <th colspan="2">MANPOWER COST</th>
        <th rowspan="2"></th>
      </tr>
      <tr>
        <th class="g-commi" data-srcth="kitchen">DOIS KITCHEN COPY<br><span class="sub">COGS</span></th>
        <th class="g-commi" data-srcth="rhea">RHEA COPY<br><span class="sub">BILLING FROM COMMI</span></th>
        <th class="g-commi">DIFFERENCE<br><span class="sub">(B − C)</span></th>
        <th class="g-cogs">GULAY STORE COPY<br><span class="sub">(COMMI BILL)</span></th>
        <th class="g-cogs">GULAY<br><span class="sub">(STORE EXPENSES)</span></th>
        <th class="g-non">OFFICE SUPPLIES<br><span class="sub">(NON COGS)</span></th>
        <th class="g-non">DINING SUPPLIES<br><span class="sub">(TISSUE, CLEANING MATERIALS) (NON COGS)</span></th>
        <th class="g-tot">TOTAL COGS<br><span class="sub">(NOT INCLUDED GAS &amp; MP)</span></th>
        <th class="g-tot">%</th>
        <th>KG</th>
        <th>AMOUNT</th>
        <th>MANPOWER</th>
        <th>MP %</th>
      </tr>
    </thead>
    <tbody id="cogsTbody"><?php foreach ($rows as $r) echo rowHtml($r); ?></tbody>
    <tfoot>
      <tr id="totRow">
        <td class="sticky-date">TOTAL</td>
        <?php
        $totCols = ['sm_kitchen_copy','rhea_copy','diff','gulay_store_copy','gulay','direct_purchases','other_expenses',
                    'transpo_df_expenses','staff_meal_expenses','office_supplies','dining_supplies','refund_misc','cogs','pct','mktCost',
                    'mkt_pullout','gross_sales','total_sales_per_day','status','gas_kg','gas_amount','total_mp','mpPct'];
        foreach ($totCols as $tc) echo '<td data-t="' . $tc . '"></td>';
        ?>
        <td></td>
      </tr>
    </tfoot>
  </table>
  </div>
  <div class="btn-row">
    <button class="btn-add" onclick="addRow()">+ Add Row</button>
    <button class="btn-add alt" onclick="addMonthDays()">+ Add all days of <?=$months[$fMonth-1]?></button>
  </div>
  <div class="note">NOTE: COST OF GOODS SHOULD NOT EXCEED <?= COGS_LIMIT ?>% · changes save automatically</div>

  <div class="dsm">
    <section class="dsm-card">
      <h3 class="dsm-title">Total COGS less mktg. pull-out</h3>
      <div class="dsm-row"><span class="dsm-k">Total COGS</span><span class="dsm-v" id="smCogs">0.00</span></div>
      <div class="dsm-row"><span class="dsm-k">Total mktg pull-out at cost</span><span class="dsm-v" id="smMkt">0.00</span></div>
      <div class="dsm-row dsm-sum"><span class="dsm-k">COGS less pull-out</span><span class="dsm-v"><span id="smLess">0.00</span> <small id="smLessPct"></small></span></div>
    </section>
    <section class="dsm-card">
      <h3 class="dsm-title">Purchases</h3>
      <div class="dsm-tiles">
        <div class="dsm-tile"><span class="dsm-k">Commi</span><span class="dsm-v" id="pCommi">0.00</span></div>
        <div class="dsm-tile"><span class="dsm-k">Direct purchases</span><span class="dsm-v" id="pDirect">0.00</span></div>
        <div class="dsm-tile dsm-sum"><span class="dsm-k">Total purchases</span><span class="dsm-v" id="pTotal">0.00</span></div>
        <div class="dsm-tile"><span class="dsm-k">Total sales</span><span class="dsm-v" id="pSales">0.00</span></div>
        <div class="dsm-tile dsm-sum"><span class="dsm-k">COGS %</span><span class="dsm-v" id="pPct">&ndash;</span></div>
      </div>
    </section>
    <section class="dsm-card">
      <h3 class="dsm-title">Target sales &amp; expenses to reach 45%</h3>
      <label class="dsm-field" for="tgSales"><span class="dsm-k">Target sales</span>
        <input class="dsm-in" id="tgSales" type="text" inputmode="decimal" autocomplete="off" value="<?= number_format($targetSales, 2) ?>"></label>
      <div class="dsm-row"><span class="dsm-k">Expenses allowed at 45%</span><span class="dsm-v" id="tgExp">0.00</span></div>
      <div class="dsm-row"><span class="dsm-k">Remaining expenses <small>(pra nd mglapaw COGS)</small></span><span class="dsm-v" id="tgRemExp">0.00</span></div>
      <div class="dsm-row"><span class="dsm-k">Remaining sales to target <small>(minus = still short)</small></span><span class="dsm-v" id="tgRemSales">0.00</span></div>
      <div class="dsm-row dsm-sum"><span class="dsm-k">Per day, <b id="tgDays">0</b> day(s) left</span><span class="dsm-v" id="tgPerDay">&ndash;</span></div>
    </section>
  </div>
</div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js"></script>
<script>
// Keep the 2nd header row exactly under the 1st (no gap / overlap, whatever the font or zoom).
(function () {
  function fit() {
    var t = document.getElementById('cogsTbl'); if (!t) return;
    var ref = t.querySelector('thead tr:first-child th[colspan]'); if (!ref) return;
    var h = ref.getBoundingClientRect().height;
    t.querySelectorAll('thead tr:nth-child(2) th').forEach(function (th) { th.style.top = h + 'px'; });
  }
  window.addEventListener('load', fit); window.addEventListener('resize', fit);
  if (document.fonts && document.fonts.ready) document.fonts.ready.then(fit);
  setTimeout(fit, 300);
})();
</script>

<script>
const LIMIT = <?= COGS_LIMIT ?>;
const FIELDS = <?= json_encode($FIELDS) ?>;
const YM = '<?= sprintf('%04d-%02d', $fYear, $fMonth) ?>';
const LAST_DAY = <?= (int)date('t', strtotime($mStart)) ?>;
const ROW_TPL = <?= json_encode(rowHtml($blank)) ?>;

const numOf = v => { const x = parseFloat(String(v == null ? '' : v).replace(/,/g, '')); return isFinite(x) ? x : 0; };
const fmt   = n => (+n || 0).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
const pctS  = n => (+n).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + '%';
const val   = (tr, f) => numOf(tr.querySelector('[data-f="' + f + '"]')?.value);

// live thousands separators while typing (cursor stays put)
function commaLive(el) {
  const v = el.value, pos = el.selectionStart == null ? v.length : el.selectionStart;
  const before = v.slice(0, pos).replace(/[^0-9.\-]/g, '').length;
  let c = v.replace(/[^0-9.\-]/g, ''); const neg = c.charAt(0) === '-'; c = c.replace(/-/g, '');
  const parts = c.split('.'); let ip = parts[0].replace(/^0+(?=\d)/, '');
  const dec = parts.length > 1 ? '.' + parts.slice(1).join('').slice(0, 2) : '';
  ip = ip.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  const out = (neg ? '-' : '') + ip + dec;
  if (out !== v) { el.value = out; let n = 0, i = 0; for (; i < out.length && n < before; i++) if (/[0-9.\-]/.test(out[i])) n++; try { el.setSelectionRange(i, i); } catch (e) {} }
}

// the Excel formulas, per row
let COMMI_SRC = <?= json_encode($commiSrc) ?>;      // 'kitchen' (default, Excel column B) | 'rhea' (column C) — which Commi bill counts as COGS
const TARGET_PCT = 45;
function calc(tr) {
  const b = val(tr,'sm_kitchen_copy'), c = val(tr,'rhea_copy');
  const base = COMMI_SRC === 'rhea' ? c : b;
  const n = base + val(tr,'gulay_store_copy') + val(tr,'gulay') + val(tr,'direct_purchases') + val(tr,'other_expenses');   // N = B + SUM(E:H)
  const sv = val(tr,'total_sales_per_day');                                                                                   // S
  const set = (k, t, html) => { const e = tr.querySelector('[data-c="' + k + '"]'); if (e) { if (html) e.innerHTML = t; else e.textContent = t; } };
  set('diff', fmt(b - c));                                              // D = B − C
  set('cogs', fmt(n));                                                  // N
  set('pct', sv > 0 ? pctS(n / sv * 100) : '');                         // O = N / S
  set('mktCost', fmt(val(tr,'mkt_pullout') * 0.45));                    // P = Q × 45%
  const bad = sv > 0 && (n / sv * 100) > LIMIT;                         // T
  set('status', sv > 0 ? '<span class="badge ' + (bad ? 'badge-bad' : 'badge-ok') + '">' + (bad ? 'COGS OVER COST' : 'COGS PASSED') + '</span>' : '', true);
  set('mpPct', sv > 0 ? pctS(val(tr,'total_mp') / sv * 100) : '');     // X = W / S
}
// ── which Commi bill column counts as COGS (saved per month) ──
function paintCommiSource() {
  document.querySelectorAll('th[data-srcth]').forEach(th => { const on = th.dataset.srcth === COMMI_SRC; th.classList.toggle('src-used', on); th.classList.toggle('src-off', !on); });
  const n = document.getElementById('srcName'); if (n) n.textContent = COMMI_SRC === 'rhea' ? 'Rhea copy' : 'Dois kitchen copy';
}
document.addEventListener('DOMContentLoaded', paintCommiSource);

function totals() {
  const T = {}; const add = (k, v) => T[k] = (T[k] || 0) + v;
  let lastDay = 0;
  document.querySelectorAll('#cogsTbody tr').forEach(tr => {
    FIELDS.forEach(f => add(f, val(tr, f)));
    const num = k => numOf(tr.querySelector('[data-c="' + k + '"]')?.textContent);
    add('diff', num('diff')); add('cogs', num('cogs')); add('mktCost', num('mktCost'));
    const dv = tr.querySelector('[data-f="entry_date"]')?.value; if (dv && dv.slice(0, 7) === YM) lastDay = Math.max(lastDay, parseInt(dv.slice(8), 10));
  });
  const S = T.total_sales_per_day || 0;
  document.querySelectorAll('#totRow [data-t]').forEach(td => {
    const k = td.dataset.t;
    if (k === 'pct')    td.textContent = S > 0 ? pctS(T.cogs / S * 100) : '';          // O41 = N41 / S41
    else if (k === 'mpPct') td.textContent = S > 0 ? pctS(T.total_mp / S * 100) : ''; // X41 = W41 / S41
    else if (k === 'status') {
      if (S > 0) { const bad = (T.cogs / S * 100) > LIMIT; td.innerHTML = '<span class="badge ' + (bad ? 'badge-bad' : 'badge-ok') + '">' + (bad ? 'COGS OVER COST' : 'COGS PASSED') + '</span>'; }
      else td.innerHTML = '';
    } else td.textContent = fmt(T[k] || 0);
  });
  // summary under the table (same cells as the Excel)
  const el = id => document.getElementById(id), put = (id, t) => { const e = el(id); if (e) e.textContent = t; };
  const less = (T.cogs || 0) - (T.mktCost || 0);
  put('smCogs', fmt(T.cogs || 0)); put('smMkt', fmt(T.mktCost || 0)); put('smLess', fmt(less)); put('smLessPct', S > 0 ? pctS(less / S * 100) : '');
  const commi = COMMI_SRC === 'rhea' ? (T.rhea_copy || 0) : (T.sm_kitchen_copy || 0);
  const direct = (T.gulay || 0) + (T.direct_purchases || 0) + (T.other_expenses || 0);      // =F41+G41+H41
  put('pCommi', fmt(commi)); put('pDirect', fmt(direct)); put('pTotal', fmt(commi + direct)); put('pSales', fmt(S));
  put('pPct', S > 0 ? pctS((commi + direct) / S * 100) : '–');
  const tg = numOf(el('tgSales') ? el('tgSales').value : 0), exp45 = tg * TARGET_PCT / 100;
  put('tgExp', fmt(exp45)); put('tgRemExp', fmt(exp45 - (T.cogs || 0)));
  const remS = S - tg; put('tgRemSales', fmt(remS));
  const left = LAST_DAY - lastDay; put('tgDays', String(Math.max(left, 0)));
  put('tgPerDay', left > 0 ? fmt(remS / left) : '–');
  const rs = el('tgRemSales'); if (rs) { rs.classList.toggle('neg', remS < 0); rs.classList.toggle('pos', remS >= 0 && tg > 0); }
}
document.addEventListener('DOMContentLoaded', () => {
  const t = document.getElementById('tgSales'); if (!t) return;
  t.addEventListener('input', () => { commaLive(t); totals(); clearTimeout(t._t); t._t = setTimeout(async () => {
    const fd = new FormData(); fd.append('ajax_action', 'save_target'); fd.append('ym', YM); fd.append('target', numOf(t.value));
    try { await fetch('dois_cogs_monitoring.php', {method: 'POST', body: fd}); } catch (e) {}
  }, 700); });
  t.addEventListener('focus', () => t.select());
  t.addEventListener('blur', () => { t.value = fmt(numOf(t.value)); });
});

function status(tr, t, color) { const s = tr.querySelector('.row-st'); if (s) { s.textContent = t; s.style.color = color || ''; } }
function changed(el) {
  const tr = el.closest('tr');
  if (el.classList.contains('num')) commaLive(el);
  calc(tr); totals();
  status(tr, 'typing…', 'var(--subtext)');
  clearTimeout(tr._t); tr._t = setTimeout(() => saveRow(tr), 700);
}
async function saveRow(tr) {
  if (tr._deleted) return;
  if (tr._saving) { tr._again = true; return; }
  const date = tr.querySelector('[data-f="entry_date"]').value;
  if (!date) { status(tr, 'pick a date', 'var(--accent2)'); return; }
  tr._saving = true;
  const fd = new FormData();
  fd.append('ajax_action', 'save_row'); fd.append('id', tr.dataset.id || 0); fd.append('entry_date', date);
  FIELDS.forEach(f => fd.append(f, val(tr, f)));
  fd.append('sort_order', Array.from(tr.parentElement.children).indexOf(tr));
  try {
    const d = await (await fetch('dois_cogs_monitoring.php', {method:'POST', body:fd})).json();
    if (d.ok) {
      tr.dataset.id = d.id;
      if (tr._deleted) { const f = new FormData(); f.append('ajax_action','delete_row'); f.append('id', d.id); fetch('dois_cogs_monitoring.php', {method:'POST', body:f}); }
      else status(tr, '✓ saved', 'var(--accent)');
    } else status(tr, '❌ ' + d.msg, 'var(--accent2)');
  } catch (e) { status(tr, '❌ network', 'var(--accent2)'); }
  tr._saving = false;
  if (tr._again) { tr._again = false; saveRow(tr); }
}

function wire(tr) {
  tr.querySelectorAll('[data-f]').forEach(el => {
    el.addEventListener('input', () => changed(el));
    el.addEventListener('change', () => changed(el));
    if (el.classList.contains('num')) {
      el.addEventListener('focus', () => el.select());
      el.addEventListener('blur', () => { el.value = el.value.trim() === '' ? '' : fmt(numOf(el.value)); });
    }
  });
}
function newRow(date) {
  const tr = document.createElement('tr'); tr.dataset.id = '0';
  const tmp = document.createElement('tbody'); tmp.innerHTML = ROW_TPL;
  tr.innerHTML = tmp.firstElementChild.innerHTML;
  if (date) tr.querySelector('[data-f="entry_date"]').value = date;
  wire(tr); return tr;
}
function addRow() {
  const body = document.getElementById('cogsTbody');
  // next day after the last row of the month
  const dates = Array.from(body.querySelectorAll('[data-f="entry_date"]')).map(i => i.value).filter(Boolean).sort();
  let d = YM + '-01';
  if (dates.length) { const n = parseInt(dates[dates.length - 1].slice(8), 10) + 1; d = YM + '-' + String(Math.min(n, LAST_DAY)).padStart(2, '0'); }
  const tr = newRow(d); body.appendChild(tr); calc(tr); totals();
  tr.querySelector('[data-f="sm_kitchen_copy"]').focus();
}
function addMonthDays() {
  const body = document.getElementById('cogsTbody');
  const have = new Set(Array.from(body.querySelectorAll('[data-f="entry_date"]')).map(i => i.value));
  const fresh = [];
  for (let d = 1; d <= LAST_DAY; d++) { const ds = YM + '-' + String(d).padStart(2, '0'); if (!have.has(ds)) fresh.push(newRow(ds)); }
  // keep date order
  const all = Array.from(body.children).concat(fresh);
  all.sort((a, b) => a.querySelector('[data-f="entry_date"]').value.localeCompare(b.querySelector('[data-f="entry_date"]').value));
  all.forEach(tr => body.appendChild(tr));
  all.forEach(calc); totals();
}
async function deleteRow(btn) {
  const tr = btn.closest('tr'), id = parseInt(tr.dataset.id) || 0;
  if (id > 0 && btn.dataset.sure !== '1') {   // two clicks, no browser pop-up
    btn.dataset.sure = '1'; btn.textContent = 'Delete?'; btn.style.background = '#dc3545'; btn.style.color = '#fff';
    setTimeout(() => { if (btn.dataset.sure === '1') { btn.dataset.sure = ''; btn.textContent = '✕'; btn.style.background = ''; btn.style.color = ''; } }, 3500);
    return;
  }
  clearTimeout(tr._t); tr._again = false; tr._deleted = true;
  if (id > 0) {
    const fd = new FormData(); fd.append('ajax_action','delete_row'); fd.append('id', id);
    try {
      const j = await (await fetch('dois_cogs_monitoring.php', {method:'POST', body:fd})).json();
      if (!j.ok) { tr._deleted = false; status(tr, '❌ not deleted', 'var(--accent2)'); return; }
    } catch (e) { tr._deleted = false; status(tr, '❌ not deleted', 'var(--accent2)'); return; }
  }
  tr.remove(); totals();
}

document.querySelectorAll('#cogsTbody tr').forEach(tr => { wire(tr); calc(tr); });
// Refresh-proof: the browser must not refill the boxes with old values on reload, the notice must not repeat, and every row/total is recalculated
(function () {
  document.querySelectorAll('input').forEach(i => { if (i.type !== 'file' && i.type !== 'checkbox') i.setAttribute('autocomplete', 'off'); });
  try { const u = new URL(location.href); if (u.searchParams.has('imported') || u.searchParams.has('cleared')) { u.searchParams.delete('imported'); u.searchParams.delete('cleared'); history.replaceState(null, '', u.pathname + u.search); } } catch (e) {}
  const redo = () => { try { document.querySelectorAll('#cogsTbody tr').forEach(calc); totals(); } catch (e) {} };
  window.addEventListener('pageshow', redo);
  window.addEventListener('load', redo);
})();
// Every day of the month is always listed (blank days are not saved until you type in them), so a reload looks the same as before
addMonthDays();
totals();

/* ============ Clear the whole month (with confirmation) ============ */
function openClear() {
  document.getElementById('clrCount').textContent = document.querySelectorAll('#cogsTbody tr').length;
  document.getElementById('clrWord').value = ''; document.getElementById('clrGo').disabled = true;
  document.getElementById('clrErr').textContent = '';
  document.getElementById('clrOverlay').classList.add('open');
  setTimeout(() => document.getElementById('clrWord').focus(), 50);
}
function closeClear() { document.getElementById('clrOverlay').classList.remove('open'); }
async function clearMonth() {
  const btn = document.getElementById('clrGo'); btn.disabled = true;
  // stop pending auto-saves so a row cannot come back after it is cleared
  document.querySelectorAll('#cogsTbody tr').forEach(tr => { clearTimeout(tr._t); tr._again = false; tr._deleted = true; });
  const fd = new FormData(); fd.append('ajax_action','clear_month'); fd.append('year', <?= $fYear ?>); fd.append('month', <?= $fMonth ?>);
  try {
    const j = await (await fetch('dois_cogs_monitoring.php', {method:'POST', body:fd})).json();
    if (j.ok) { location.href = 'dois_cogs_monitoring.php?month=<?= $fMonth ?>&year=<?= $fYear ?>&cleared=' + j.deleted; return; }
    document.getElementById('clrErr').textContent = '❌ ' + (j.msg || 'not cleared');
  } catch (e) { document.getElementById('clrErr').textContent = '❌ network error'; }
  document.querySelectorAll('#cogsTbody tr').forEach(tr => { tr._deleted = false; });
  btn.disabled = false;
}
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeClear(); });

/* ============ Import from Excel ============ */
let IMP = { sheets: {}, order: [] };
function openImport() {
  document.getElementById('impOverlay').classList.add('open');
  document.getElementById('impMonth').value = <?= $fMonth ?>;
  document.getElementById('impYear').value = <?= $fYear ?>;
}
function closeImport() { document.getElementById('impOverlay').classList.remove('open'); }
function impErr(t) { document.getElementById('impErr').textContent = t || ''; }

// header text of a column (rows 3-5 of the sheet, merged cells only carry text in their first cell) → DB field
const IMP_RULES = [
  [/AUTO WARNED|TOTAL\s*\(?COGS|ACCTG TOTAL/, null],
  [/AT\s*COST|ATCOST/, null],
  [/GROSS LESS|VAT EXEMPT/, 'total_sales_per_day'],
  [/(DOIS|SM)\s*KITCHEN COPY/, 'sm_kitchen_copy'],
  [/RHEA COPY/, 'rhea_copy'],
  [/GULAY STORE COPY/, 'gulay_store_copy'],
  [/GULAY\s*\(STORE/, 'gulay'],
  [/DIRECT PURCHASES/, 'direct_purchases'],
  [/OTHERS?\s+EXPENSES|TUBE ICE/, 'other_expenses'],
  [/TRANSPO/, 'transpo_df_expenses'],
  [/STAFF MEAL/, 'staff_meal_expenses'],
  [/OFFICE SUPPLIES/, 'office_supplies'],
  [/DINING SUPPLIES/, 'dining_supplies'],
  [/MISCELL/, 'refund_misc'],
  [/MKTG\.?\s*PULL-?\s*OUT\s*$|MARKETING PULL-?\s*OUT\s*$/, 'mkt_pullout'],
  [/^GROSS SALES/, 'gross_sales'],
  [/(^|\s)KG(\s|$)/, 'gas_kg'],
  [/(^|\s)AMOUNT(\s|$)/, 'gas_amount'],
  [/MANPOWER/, 'total_mp']
];
function impNum(v) {
  if (typeof v === 'number') return isFinite(v) ? v : 0;
  if (typeof v === 'string') { const x = parseFloat(v.replace(/[₱,\s]/g, '')); return isFinite(x) ? x : 0; }
  return 0;
}
function impDate(v) {
  if (typeof v === 'number' && v > 36000 && v < 80000) { const d = XLSX.SSF.parse_date_code(v); if (d) return d.y + '-' + String(d.m).padStart(2,'0') + '-' + String(d.d).padStart(2,'0'); }
  if (v instanceof Date && !isNaN(v)) return v.getFullYear() + '-' + String(v.getMonth()+1).padStart(2,'0') + '-' + String(v.getDate()).padStart(2,'0');
  if (typeof v === 'string') {
    const t = v.trim(); let m;
    if ((m = t.match(/^(\d{4})-(\d{1,2})-(\d{1,2})/))) return m[1] + '-' + m[2].padStart(2,'0') + '-' + m[3].padStart(2,'0');
    if ((m = t.match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})/))) return m[3] + '-' + m[1].padStart(2,'0') + '-' + m[2].padStart(2,'0');
  }
  return null;
}
function impParseSheet(ws) {
  const a = XLSX.utils.sheet_to_json(ws, {header: 1, raw: true, defval: null});
  let h = -1;
  for (let i = 0; i < Math.min(a.length, 25); i++) if (String(a[i][0] == null ? '' : a[i][0]).trim().toUpperCase() === 'DATE') { h = i; break; }
  if (h < 0) return null;
  const width = Math.max.apply(null, a.slice(h, h + 3).map(r => r.length));
  const map = {};   // col index -> field
  const used = {};
  for (let c = 1; c < width; c++) {
    const txt = [h, h+1, h+2].map(r => a[r] && a[r][c] != null ? String(a[r][c]) : '').join(' ').replace(/\s+/g, ' ').toUpperCase().trim();
    if (!txt) continue;
    for (const [re, f] of IMP_RULES) {
      if (re.test(txt)) { if (f && !used[f]) { map[c] = f; used[f] = 1; } break; }
    }
  }
  if (!used.sm_kitchen_copy && !used.gulay && !used.total_sales_per_day && !used.gross_sales) return null;
  const rows = [];
  for (let i = h + 1; i < a.length; i++) {
    const d = impDate(a[i][0]); if (!d) continue;
    const o = {entry_date: d}; let any = false;
    FIELDS.forEach(f => o[f] = 0);
    Object.keys(map).forEach(c => { const v = Math.round(impNum(a[i][c]) * 100) / 100; o[map[c]] = v; if (v !== 0) any = true; });
    // older sheets have no "gross less mktg. pullout" column — they used GROSS SALES as the COGS % base
    if (!used.total_sales_per_day && used.gross_sales) o.total_sales_per_day = o.gross_sales;
    if (any) rows.push(o);
  }
  return rows;
}
function impMonthOf(rows) {   // most common YYYY-MM in the sheet
  const n = {}; rows.forEach(r => { const k = r.entry_date.slice(0, 7); n[k] = (n[k] || 0) + 1; });
  let best = null; Object.keys(n).forEach(k => { if (!best || n[k] > n[best]) best = k; }); return best;
}
function impLoad(file) {
  impErr(''); document.getElementById('impStep2').style.display = 'none'; document.getElementById('impGo').disabled = true;
  if (!file) return;
  if (typeof XLSX === 'undefined') { impErr('The Excel reader could not load (check your internet connection) and try again.'); return; }
  const rd = new FileReader();
  rd.onerror = () => impErr('Could not read that file.');
  rd.onload = e => {
    try {
      const wb = XLSX.read(new Uint8Array(e.target.result), {type: 'array'});
      IMP = {sheets: {}, order: []};
      wb.SheetNames.forEach(n => { const r = impParseSheet(wb.Sheets[n]); if (r && r.length) { IMP.sheets[n] = r; IMP.order.push(n); } });
      if (!IMP.order.length) { impErr('No COGS Monitoring data found in this file (no sheet with dates + amounts).'); return; }
      const sel = document.getElementById('impSheet'); sel.innerHTML = '';
      const mn = <?= json_encode($months) ?>;
      IMP.order.forEach(n => {
        const r = IMP.sheets[n], ym = impMonthOf(r), o = document.createElement('option'); o.value = n;
        o.textContent = n.trim() + '  —  ' + r.length + ' day(s) with data' + (ym ? ' · ' + mn[parseInt(ym.slice(5), 10) - 1] + ' ' + ym.slice(0, 4) : '');
        sel.appendChild(o);
      });
      // preselect the sheet that matches the month currently open on the page
      const cur = YM; let pick = IMP.order.find(n => impMonthOf(IMP.sheets[n]) === cur) || IMP.order[0];
      sel.value = pick; document.getElementById('impStep2').style.display = 'flex'; impPick();
    } catch (err) { impErr('Could not open that file: ' + err.message); }
  };
  rd.readAsArrayBuffer(file);
}
function impPick() {   // choosing a sheet auto-sets the target month to the month of its dates
  const rows = IMP.sheets[document.getElementById('impSheet').value] || [];
  const ym = impMonthOf(rows);
  if (ym) { document.getElementById('impYear').value = ym.slice(0, 4); document.getElementById('impMonth').value = parseInt(ym.slice(5), 10); }
  impPreview();
}
function impTarget() {
  const m = document.getElementById('impMonth').value, y = document.getElementById('impYear').value;
  return y + '-' + String(m).padStart(2, '0');
}
function impRows() {
  const t = impTarget();
  return (IMP.sheets[document.getElementById('impSheet').value] || []).filter(r => r.entry_date.slice(0, 7) === t);
}
function impPreview() {
  const rows = impRows(), info = document.getElementById('impInfo'), prev = document.getElementById('impPrev'), go = document.getElementById('impGo');
  impErr('');
  const mn = <?= json_encode($months) ?>, t = impTarget();
  const label = mn[parseInt(t.slice(5), 10) - 1] + ' ' + t.slice(0, 4);
  if (!rows.length) {
    info.textContent = 'This sheet has no days with data for ' + label + '. Pick another sheet or month.';
    prev.style.display = 'none'; go.disabled = true; return;
  }
  let sales = 0, cogs = 0;
  rows.forEach(r => { sales += r.total_sales_per_day; cogs += (COMMI_SRC === 'rhea' ? r.rhea_copy : r.sm_kitchen_copy) + r.gulay_store_copy + r.gulay + r.direct_purchases + r.other_expenses; });
  info.textContent = rows.length + ' day(s) will be imported into ' + label + '  ·  Total sales ₱' + fmt(sales) + '  ·  Total COGS ₱' + fmt(cogs) + (sales > 0 ? ' (' + pctS(cogs / sales * 100) + ')' : '');
  prev.innerHTML = '<table><tr><th>Date</th><th>Kitchen copy</th><th>Gross less mktg. + VAT exempt</th><th>Manpower</th></tr>' +
    rows.map(r => '<tr><td>' + r.entry_date + '</td><td>' + fmt(r.sm_kitchen_copy) + '</td><td>' + fmt(r.total_sales_per_day) + '</td><td>' + fmt(r.total_mp) + '</td></tr>').join('') + '</table>';
  prev.style.display = 'block'; go.disabled = false;
}
async function impRun() {
  const rows = impRows(); if (!rows.length) return;
  const go = document.getElementById('impGo'); go.disabled = true; go.textContent = 'Importing…'; impErr('');
  const fd = new FormData();
  fd.append('ajax_action', 'import_rows'); fd.append('rows', JSON.stringify(rows));
  fd.append('overwrite', document.getElementById('impOver').checked ? '1' : '0');
  try {
    const d = await (await fetch('dois_cogs_monitoring.php', {method: 'POST', body: fd})).json();
    if (d.ok) {
      const t = impTarget();
      window.location = 'dois_cogs_monitoring.php?month=' + parseInt(t.slice(5), 10) + '&year=' + t.slice(0, 4) + '&imported=' + (d.inserted + d.updated);
      return;
    }
    impErr('❌ ' + d.msg);
  } catch (e) { impErr('❌ Network error — nothing was imported.'); }
  go.disabled = false; go.textContent = 'Import';
}
</script>

  </div></div>
</body>