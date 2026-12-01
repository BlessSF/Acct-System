<?php
// ============================================================
//  h_cogs_monitoring.php — H COGS Monitoring
//  Follows HERO_COGS_MONITORING_2026.xlsx (one tab per month):
//    TOTAL COGS = RHEA/COMMI COPY (Billing to Commi COGS) + SUM(Gulay Store Copy .. Tube Ice)
//               = F + H + I + K + L + M          (gas & manpower not included)
//    COGS %     = TOTAL COGS / GROSS SALES       status: COGS PASSED if COGS % < 30.5%
//    MP COST AVERAGE % = MANPOWER / GROSS SALES
//    Summary: TOTAL COGS = BEG COGS + ACCU COGS − END COGS ; COGS% = TOTAL COGS / ACCU SALES
//  Every change saves by itself. Amount cells accept Excel-style
//  formulas, e.g.  =4510+650+290
// ============================================================
require_once '../config.php';
require_once '../auth.php';
requireLogin();
enforceCashierAccess();

if (isBranch() && currentBranch() !== 'H') {
    header('Location: ../dashboard.php'); exit;
}

$pdo  = getPDO();
$user = currentUser();

// ── Tables ───────────────────────────────────────────────
const HC_KEYS = ['kitchen_cogs','kitchen_noncogs','commi_cogs','gulay_billing','gulay_store','gulay_exp',
                 'direct','carwash','tube_ice','transpo','staff_meal','office','dining','misc',
                 'gross','gas_kg','gas_amt','manpower'];
$pdo->exec("CREATE TABLE IF NOT EXISTS `h_cogs_mon` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `entry_date` date NOT NULL,
    " . implode(",\n    ", array_map(fn($k) => "`$k` decimal(14,2) NOT NULL DEFAULT 0.00", HC_KEYS)) . ",
    `formulas` text DEFAULT NULL,
    `saved_by` varchar(100) DEFAULT NULL,
    `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_date` (`entry_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS `h_cogs_mon_set` (
    `ym` char(7) NOT NULL,
    `cogs_max_pct` decimal(5,2) NOT NULL DEFAULT 30.50,
    `beg_cogs` decimal(14,2) NOT NULL DEFAULT 0.00,
    `end_cogs` decimal(14,2) NOT NULL DEFAULT 0.00,
    `sales_adj` decimal(14,2) NOT NULL DEFAULT 0.00,
    PRIMARY KEY (`ym`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
try { if (!$pdo->query("SHOW COLUMNS FROM h_cogs_mon_set LIKE 'sales_adj'")->fetch()) $pdo->exec("ALTER TABLE h_cogs_mon_set ADD COLUMN `sales_adj` decimal(14,2) NOT NULL DEFAULT 0.00"); } catch (Throwable $e) {}

// COGS columns of the sheet: F + H + I + K + L + M
const HC_COGS = ['commi_cogs','gulay_store','gulay_exp','direct','carwash','tube_ice'];

function hcCalc(array $r, float $max = 30.5): array {
    $g = fn($k) => (float)($r[$k] ?? 0);
    $cogs = 0; foreach (HC_COGS as $k) $cogs += $g($k);
    $gross = $g('gross');
    $pct   = $gross > 0 ? $cogs / $gross * 100 : 0;
    return [
        'cogs' => round($cogs, 2), 'gross' => $gross,
        'cogsPct' => $pct, 'mpPct' => $gross > 0 ? $g('manpower') / $gross * 100 : 0,
        'status' => $gross > 0 ? ($pct < $max ? 'COGS PASSED' : 'COGS OVER COST') : '',
    ];
}

// ── AJAX: save one day (empty row = delete) ──────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax_action'] ?? '') === 'save_row') {
    header('Content-Type: application/json');
    try {
        $date = $_POST['entry_date'] ?? '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) { echo json_encode(['ok'=>false,'msg'=>'Bad date']); exit; }
        $vals = []; $any = false;
        foreach (HC_KEYS as $k) { $vals[$k] = round((float)str_replace(',', '', $_POST[$k] ?? 0), 2); if ($vals[$k] != 0) $any = true; }
        $fm = [];
        $in = json_decode($_POST['formulas'] ?? '{}', true) ?: [];
        foreach ($in as $k => $f) {
            if (in_array($k, HC_KEYS, true) && is_string($f) && preg_match('/^=[0-9+\-*\/(). ]{1,200}$/', $f)) $fm[$k] = $f;
        }
        if (!$any) {
            $pdo->prepare("DELETE FROM h_cogs_mon WHERE entry_date=?")->execute([$date]);
            echo json_encode(['ok'=>true,'deleted'=>true]); exit;
        }
        $cols = array_merge(['entry_date'], HC_KEYS, ['formulas','saved_by']);
        $params = array_merge([$date], array_values($vals), [$fm ? json_encode($fm) : null, $user['name']]);
        $upd = implode(',', array_map(fn($k)=>"`$k`=VALUES(`$k`)", array_merge(HC_KEYS, ['formulas','saved_by'])));
        $pdo->prepare("INSERT INTO h_cogs_mon (`".implode('`,`',$cols)."`) VALUES (".implode(',',array_fill(0,count($cols),'?')).") ON DUPLICATE KEY UPDATE $upd")->execute($params);
        echo json_encode(['ok'=>true]);
    } catch (Throwable $e) { echo json_encode(['ok'=>false,'msg'=>$e->getMessage()]); }
    exit;
}

// ── AJAX: save the month settings (COGS limit, BEG / END COGS) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax_action'] ?? '') === 'save_settings') {
    header('Content-Type: application/json');
    try {
        $ym = $_POST['ym'] ?? '';
        if (!preg_match('/^\d{4}-\d{2}$/', $ym)) { echo json_encode(['ok'=>false,'msg'=>'Bad month']); exit; }
        $n = fn($k) => round((float)str_replace(',', '', $_POST[$k] ?? 0), 2);
        $pdo->prepare("INSERT INTO h_cogs_mon_set (ym,cogs_max_pct,beg_cogs,end_cogs,sales_adj) VALUES (?,?,?,?,?)
            ON DUPLICATE KEY UPDATE cogs_max_pct=VALUES(cogs_max_pct),beg_cogs=VALUES(beg_cogs),end_cogs=VALUES(end_cogs),sales_adj=VALUES(sales_adj)")
            ->execute([$ym,$n('cogs_max_pct'),$n('beg_cogs'),$n('end_cogs'),$n('sales_adj')]);
        echo json_encode(['ok'=>true]);
    } catch (Throwable $e) { echo json_encode(['ok'=>false,'msg'=>$e->getMessage()]); }
    exit;
}

// ── Excel import (HERO_COGS_MONITORING_2026.xlsx — one tab per month) ──
// The tabs do not all have the same columns (a column was added in May, another in June…),
// so every tab is mapped by its HEADER TEXT, not by fixed column letters.
require_once __DIR__ . '/../lib/xlsx_reader.php';

function hcCellNum($cell): ?float {
    if (!$cell || $cell['v'] === null) return null;
    $v = $cell['v'];
    if (is_float($v)) return $v;
    if (is_string($v) && is_numeric(trim(str_replace(',', '', $v)))) return (float)str_replace(',', '', $v);
    return null;
}
function hcCellDate($cell): ?string {
    if (!$cell || $cell['v'] === null) return null;
    $v = $cell['v'];
    if (is_float($v)) return ($v < 36526 || $v > 73050) ? null : gmdate('Y-m-d', (int)round(($v - 25569) * 86400));
    if (is_string($v) && preg_match('/^\s*(\d{4}-\d{2}-\d{2}|\d{1,2}\/\d{1,2}\/\d{2,4})\s*$/', $v)) { $t = strtotime($v); return $t ? date('Y-m-d', $t) : null; }
    return null;
}
/** Header row = the row that has DATE in column A (rows 1-10). The sheet then has 3 header rows. */
function hcHeaderRow(array $rows): ?int {
    for ($r = 1; $r <= 10; $r++) {
        $v = $rows[$r][1]['v'] ?? null;
        if (is_string($v) && strtoupper(trim($v)) === 'DATE') return $r;
    }
    return null;
}
/** key => column number, read from the header text. Also returns columns that hold data but match nothing. */
function hcMapColumns(array $rows, int $hr): array {
    $txt = function ($r, $c) use ($rows) { $v = $rows[$r][$c]['v'] ?? null; return is_string($v) ? strtoupper(trim(preg_replace('/\s+/', ' ', $v))) : ''; };
    $maxC = 0;
    foreach ([$hr, $hr + 1, $hr + 2] as $r) if (!empty($rows[$r])) $maxC = max($maxC, max(array_keys($rows[$r])));
    $others = [   // checked against the 2nd header row, then the 1st (CARWASH before DIRECT on purpose)
        'gulay_store' => '/GULAY STORE COPY/', 'gulay_exp' => '/GULAY \(STORE EXP/', 'carwash' => '/CARWASH/', 'direct' => '/DIRECT PURCHASES/',
        'tube_ice' => '/TUBE ICE/', 'transpo' => '/TRANSPO/', 'staff_meal' => '/STAFF MEAL/', 'office' => '/OFFICE SUPPL/',
        'dining' => '/DINING SUPPL/', 'misc' => '/MISC/', 'gross' => '/^GROSS SALES/', 'gas_kg' => '/^KG$/', 'gas_amt' => '/^AMOUNT$/', 'manpower' => '/^MANPOWER/',
    ];
    $map = []; $last5 = '';
    for ($c = 2; $c <= $maxC; $c++) {
        $t4 = $txt($hr, $c); $t5 = $txt($hr + 1, $c); $t6 = $txt($hr + 2, $c);
        if ($t5 !== '') $last5 = $t5;
        $g5 = $t5 !== '' ? $t5 : ($t6 !== '' ? $last5 : '');      // merged group title (HERO KITCHEN COPY / RHEA / COMMI COPY)
        $key = null;
        if ($t6 !== '' && strpos($g5, 'HERO KITCHEN') !== false) {
            $key = preg_match('/NON\s*COGS/', $t6) ? 'kitchen_noncogs' : (strpos($t6, 'COGS') !== false ? 'kitchen_cogs' : null);
        } elseif ($t6 !== '' && preg_match('/RHEA|COMMI COPY/', $g5)) {
            if (strpos($t6, 'GULAY BILLING') !== false) $key = 'gulay_billing';
            elseif (!preg_match('/NON\s*COGS/', $t6) && strpos($t6, 'COGS') !== false) $key = 'commi_cogs';
        } else {
            foreach ($others as $k => $re) { if (preg_match($re, $t5) || preg_match($re, $t4)) { $key = $k; break; } }
        }
        if ($key && !isset($map[$key])) $map[$key] = $c;
    }
    return [$map, $maxC, $txt];
}
/** One sheet → ['days'=>[date=>[key=>val]], 'forms'=>[date=>[key=>'=..']], 'limit','beg','end','unmapped'] or null when it is not a COGS monitoring tab. */
function hcParseSheet(array $rows): ?array {
    $hr = hcHeaderRow($rows); if (!$hr) return null;
    [$map, $maxC, $txt] = hcMapColumns($rows, $hr);
    if (!isset($map['gross']) || count($map) < 4) return null;
    $days = []; $forms = []; $limit = null; $beg = null; $end = null; $adj = null; $nums = [];
    $maxRow = $rows ? max(array_keys($rows)) : 0;
    for ($r = $hr + 3; $r <= $maxRow; $r++) {
        if (empty($rows[$r])) continue;
        $a = $rows[$r][1] ?? null;
        if ($a && is_string($a['v'])) {                       // TOTAL / BEG COGS / END COGS … labels
            $s = strtoupper(trim($a['v']));
            $row = $rows[$r]; ksort($row);
            $first = function () use ($row) { foreach ($row as $c => $cell) if ($c >= 2 && $c <= 3 && ($n = hcCellNum($cell)) !== null) return $n; return null; };   // value sits right next to the label (B/C) — stray numbers further right are not the summary
            if ($s === 'TOTAL' && isset($map['gross']) && isset($row[$map['gross']]['f'])
                && preg_match('/^\s*SUM\([^)]*\)\s*\+\s*([0-9]+(?:\.[0-9]+)?)\s*$/i', $row[$map['gross']]['f'], $mm)) $adj = (float)$mm[1];   // =SUM(X7:X38)+132960
            if (preg_match('/^BEG\s*COGS/', $s)) $beg = $first();
            elseif (preg_match('/^END\s*COGS/', $s)) $end = $first();
            continue;
        }
        $date = hcCellDate($a); if (!$date) continue;
        $vals = []; $fm = []; $any = false;
        foreach ($map as $k => $c) {
            $cell = $rows[$r][$c] ?? null;
            $n = hcCellNum($cell) ?? 0.0;
            $vals[$k] = round($n, 2);
            if ($vals[$k] != 0) {
                $any = true;
                if (isset($cell['f']) && preg_match('/^[0-9+\-*\/(). ]{1,200}$/', $cell['f']) && preg_match('/[+\-*\/]/', ltrim($cell['f'], '+-'))) $fm[$k] = '=' . trim($cell['f']);
            }
        }
        foreach ($rows[$r] as $c => $cell) {
            if ($limit === null && isset($cell['f']) && preg_match('/<\s*([0-9]+(?:\.[0-9]+)?)\s*%/', $cell['f'], $m)) $limit = (float)$m[1];
            if ($c > 1 && !in_array($c, $map, true) && ($n = hcCellNum($cell)) !== null && $n != 0 && !(isset($cell['f']) && preg_match('/[A-Z]/i', $cell['f']))) $nums[$c] = true;
        }
        if ($any) { $days[$date] = $vals; if ($fm) $forms[$date] = $fm; }
    }
    $unmapped = [];
    foreach (array_keys($nums) as $c) {
        $lab = $txt($hr + 2, $c) ?: ($txt($hr + 1, $c) ?: $txt($hr, $c));
        if ($lab !== '' && !preg_match('/TOTAL|^%|AUTO WARNED|MP COST|ACCTG|EXTRA FEES|OTHERS EXPENSES|GULAY EXPENSES|FRONTLINE|COPY/', $lab)) $unmapped[] = $lab;
    }
    return ['days' => $days, 'forms' => $forms, 'limit' => $limit, 'beg' => $beg, 'end' => $end, 'adj' => $adj, 'unmapped' => array_values(array_unique($unmapped))];
}
function hcDominantYm(array $days): ?string {
    $c = []; foreach (array_keys($days) as $d) { $m = substr($d, 0, 7); $c[$m] = ($c[$m] ?? 0) + 1; }
    if (!$c) return null; arsort($c); return (string)array_key_first($c);
}
function hcUpsertDay(PDO $pdo, string $date, array $vals, array $fm, string $by): void {
    $cols = array_merge(['entry_date'], HC_KEYS, ['formulas', 'saved_by']);
    $v = []; foreach (HC_KEYS as $k) $v[] = round((float)($vals[$k] ?? 0), 2);
    $params = array_merge([$date], $v, [$fm ? json_encode($fm) : null, $by]);
    $upd = implode(',', array_map(fn($k) => "`$k`=VALUES(`$k`)", array_merge(HC_KEYS, ['formulas', 'saved_by'])));
    $pdo->prepare("INSERT INTO h_cogs_mon (`" . implode('`,`', $cols) . "`) VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ") ON DUPLICATE KEY UPDATE $upd")->execute($params);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['ajax_action'] ?? '', ['import_scan', 'import_run'], true)) {
    header('Content-Type: application/json');
    try {
        @set_time_limit(120);
        $f = $_FILES['xlsx'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK) throw new RuntimeException('Please choose an .xlsx file to import.');
        if (strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)) !== 'xlsx') throw new RuntimeException('Only .xlsx workbooks can be imported.');
        if ($f['size'] > 25 * 1024 * 1024) throw new RuntimeException('That file is too large (25 MB max).');
        $zip = xlsxOpen($f['tmp_name']);
        $sheets = xlsxSheets($zip);

        if ($_POST['ajax_action'] === 'import_scan') {
            $out = [];
            foreach ($sheets as $sh) {
                $p = hcParseSheet(xlsxReadSheet($zip, $sh['file'], 40, 120));
                if (!$p) continue;
                $ym = hcDominantYm($p['days']);
                $gross = 0; $cogs = 0;
                foreach ($p['days'] as $d => $v) { if (substr($d, 0, 7) !== $ym) continue; $gross += $v['gross'] ?? 0; foreach (HC_COGS as $k) $cogs += $v[$k] ?? 0; }
                $out[] = ['name' => $sh['name'], 'ym' => $ym, 'days' => count(array_filter(array_keys($p['days']), fn($d) => substr($d, 0, 7) === $ym)),
                          'gross' => round($gross, 2), 'cogs' => round($cogs, 2), 'copy' => (bool)preg_match('/^\s*copy of/i', $sh['name']), 'unmapped' => $p['unmapped']];
            }
            if (!$out) throw new RuntimeException('No COGS monitoring tabs were found in this workbook (a tab needs a DATE column and GROSS SALES heading).');
            echo json_encode(['ok' => true, 'sheets' => $out]); exit;
        }

        // import_run
        $want = $_POST['sheet'] ?? ''; $file = null;
        foreach ($sheets as $sh) if ($sh['name'] === $want) $file = $sh['file'];
        if (!$file) throw new RuntimeException('That tab was not found in the workbook.');
        $p = hcParseSheet(xlsxReadSheet($zip, $file, 40, 120));
        if (!$p || !$p['days']) throw new RuntimeException('That tab has no daily data to import.');
        $srcYm = hcDominantYm($p['days']);
        $tYm = $_POST['target_ym'] ?? $srcYm;
        if (!preg_match('/^(\d{4})-(\d{2})$/', $tYm, $m) || (int)$m[2] < 1 || (int)$m[2] > 12) throw new RuntimeException('Bad target month.');
        $tDim = (int)date('t', strtotime("$tYm-01"));
        $overwrite = ($_POST['overwrite'] ?? '1') === '1';
        $applySet  = ($_POST['apply_settings'] ?? '1') === '1';

        $ex = $pdo->prepare("SELECT entry_date FROM h_cogs_mon WHERE entry_date BETWEEN ? AND ?");
        $ex->execute(["$tYm-01", sprintf('%s-%02d', $tYm, $tDim)]);
        $existing = array_flip($ex->fetchAll(PDO::FETCH_COLUMN));

        $imported = 0; $kept = 0; $outside = 0;
        $pdo->beginTransaction();
        foreach ($p['days'] as $date => $vals) {
            $d = (int)substr($date, 8, 2);
            if (substr($date, 0, 7) !== $srcYm || $d > $tDim) { $outside++; continue; }   // a stray date from another month
            $nd = sprintf('%s-%02d', $tYm, $d);
            if (!$overwrite && isset($existing[$nd])) { $kept++; continue; }
            hcUpsertDay($pdo, $nd, $vals, $p['forms'][$date] ?? [], $user['name']);
            $imported++;
        }
        $setOut = null;
        if ($applySet) {
            $cur = $pdo->prepare("SELECT * FROM h_cogs_mon_set WHERE ym=?"); $cur->execute([$tYm]);
            $cur = $cur->fetch(PDO::FETCH_ASSOC) ?: ['cogs_max_pct' => 30.5, 'beg_cogs' => 0, 'end_cogs' => 0, 'sales_adj' => 0];
            $setOut = ['cogs_max_pct' => $p['limit'] ?? (float)$cur['cogs_max_pct'], 'beg_cogs' => (float)$cur['beg_cogs'],  /* BEG COGS is typed in by hand — the import never changes it */ 'end_cogs' => $p['end'] ?? (float)$cur['end_cogs'], 'sales_adj' => $p['adj'] ?? (float)$cur['sales_adj']];
            $pdo->prepare("INSERT INTO h_cogs_mon_set (ym,cogs_max_pct,beg_cogs,end_cogs,sales_adj) VALUES (?,?,?,?,?)
                ON DUPLICATE KEY UPDATE cogs_max_pct=VALUES(cogs_max_pct),beg_cogs=VALUES(beg_cogs),end_cogs=VALUES(end_cogs),sales_adj=VALUES(sales_adj)")
                ->execute([$tYm, round($setOut['cogs_max_pct'], 2), round($setOut['beg_cogs'], 2), round($setOut['end_cogs'], 2), round($setOut['sales_adj'], 2)]);
        }
        $pdo->commit();
        echo json_encode(['ok' => true, 'imported' => $imported, 'kept' => $kept, 'outside' => $outside, 'settings' => $setOut, 'unmapped' => $p['unmapped'], 'ym' => $tYm]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
    }
    exit;
}

// ── Filters / data ───────────────────────────────────────
$months = ['January','February','March','April','May','June','July','August','September','October','November','December'];
$fYear  = (int)($_GET['year']  ?? date('Y'));
$fMonth = max(1, min(12, (int)($_GET['month'] ?? date('n'))));
$ym     = sprintf('%04d-%02d', $fYear, $fMonth);
$days   = (int)date('t', strtotime("$ym-01"));

$st = $pdo->prepare("SELECT * FROM h_cogs_mon WHERE entry_date BETWEEN ? AND ? ORDER BY entry_date");
$st->execute(["$ym-01", "$ym-".sprintf('%02d',$days)]);
$byDate = [];
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $byDate[$r['entry_date']] = $r;

$ss = $pdo->prepare("SELECT * FROM h_cogs_mon_set WHERE ym=?");
$ss->execute([$ym]);
$set = $ss->fetch(PDO::FETCH_ASSOC) ?: ['cogs_max_pct'=>30.5,'beg_cogs'=>0,'end_cogs'=>0,'sales_adj'=>0];
$maxPct = (float)$set['cogs_max_pct'];

$tot = array_fill_keys(HC_KEYS, 0.0);
foreach ($byDate as $r) foreach (HC_KEYS as $k) $tot[$k] += (float)$r[$k];
$salesAdj = (float)($set['sales_adj'] ?? 0);
$tot['gross'] += $salesAdj;          // TOTAL row gross sales = SUM(days) + add'l sales
$tc = hcCalc($tot, $maxPct);

// ── CSV export (same column order as the Excel) ──────────
$CSV_HEAD = ['DATE','HERO KITCHEN COPY - BILLING TO COMMI (COGS)','HERO KITCHEN COPY - BILLING TO COMMI (NON COGS)',
    'RHEA/COMMI COPY - BILLING TO COMMI (COGS)','RHEA/COMMI COPY - GULAY BILLING','GULAY STORE COPY (COMMI BILL)','GULAY (STORE EXPENSES)',
    'DIRECT PURCHASES (ASSTD)','CARWASH DIRECT PURCHASES','TUBE ICE, DRINKS, ETC.','TRANSPO/DF (NON COGS)','STAFF MEAL (NON COGS)',
    'OFFICE SUPPLIES (NON COGS)','DINING SUPPLIES (NON COGS)','MISCELLANEOUS (NON COGS)','TOTAL COGS','COGS %','GROSS SALES','AUTO WARNED',
    'GAS KG','GAS AMOUNT','MANPOWER','MP COST AVERAGE %'];
if (isset($_GET['export_csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="h_cogs_monitoring_'.$ym.'.csv"');
    $out = fopen('php://output','w');
    fputcsv($out, ['H COGS Monitoring — '.$months[$fMonth-1].' '.$fYear]);
    fputcsv($out, $CSV_HEAD);
    $line = function($label, $r, $c) {
        return [$label,$r['kitchen_cogs'],$r['kitchen_noncogs'],$r['commi_cogs'],$r['gulay_billing'],$r['gulay_store'],$r['gulay_exp'],
            $r['direct'],$r['carwash'],$r['tube_ice'],$r['transpo'],$r['staff_meal'],$r['office'],$r['dining'],$r['misc'],
            $c['cogs'], $c['gross'] > 0 ? round($c['cogsPct'],2).'%' : '', $r['gross'], $c['status'],
            $r['gas_kg'],$r['gas_amt'],$r['manpower'], $c['gross'] > 0 ? round($c['mpPct'],2).'%' : ''];
    };
    for ($d = 1; $d <= $days; $d++) {
        $date = sprintf('%s-%02d', $ym, $d); $r = $byDate[$date] ?? null;
        if (!$r) { fputcsv($out, [$date]); continue; }
        fputcsv($out, $line($date, $r, hcCalc($r, $maxPct)));
    }
    fputcsv($out, $line('TOTAL', $tot, $tc));
    fclose($out);
    exit;
}

$pageTitle  = 'H COGS Monitoring';
$activePage = 'h_cogs_monitoring';
include '../layout.php';

$n2  = fn($v) => ((float)$v == 0) ? '' : number_format((float)$v, 2, '.', ',');   // 44,403.50 (commas shown; they are stripped again when saving)
$fmt = fn($v) => number_format((float)$v, 2);
$pct = fn($v) => number_format((float)$v, 2) . '%';
$accuCogs = $tc['cogs'];
$accuSales    = $tc['gross'];                                                   // ACCU SALES  = gross sales TOTAL (already includes add'l sales)
$totalCogsSum = (float)$set['beg_cogs'] + $accuCogs - (float)$set['end_cogs'];  // TOTAL COGS  = BEG + ACCU − END
$totalPct     = $accuSales > 0 ? $totalCogsSum / $accuSales * 100 : 0;          // COGS%       = TOTAL COGS / ACCU SALES

// column groups in sheet order (key => label)
$G_KITCHEN = ['kitchen_cogs'=>'BILLING TO COMMI<br>(COGS)','kitchen_noncogs'=>'BILLING TO COMMI<br>(NON COGS)'];
$G_COMMI   = ['commi_cogs'=>'BILLING TO COMMI<br>(COGS)','gulay_billing'=>'GULAY<br>BILLING'];
$G_GULAY   = ['gulay_store'=>'GULAY STORE COPY<br>(COMMI BILL)','gulay_exp'=>'GULAY<br>(STORE EXPENSES)'];
$G_OTHERS  = ['direct'=>'DIRECT PURCHASES<br>(ASSTD)','carwash'=>'CARWASH DIRECT<br>PURCHASES','tube_ice'=>'TUBE ICE,<br>DRINKS, ETC.'];
$G_NONCOGS = ['transpo'=>1,'staff_meal'=>1,'office'=>1,'dining'=>1,'misc'=>1];
?>

<div class="section-header">
  <div>
    <div class="section-title">H COGS <span>Monitoring</span></div>
    <div class="section-subtitle">Daily COGS, gross sales &amp; manpower — <?=$months[$fMonth-1]?> <?=$fYear?> · saves automatically · amount cells accept formulas like <b>=4510+650+290</b></div>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <button type="button" class="btn btn-primary" id="imOpen">⬆ Import Excel</button>
    <a class="btn btn-primary" href="?export_csv=1&month=<?=$fMonth?>&year=<?=$fYear?>">⬇ Download CSV</a>
  </div>
</div>

<!-- Import Excel modal -->
<div class="im-bg" id="imBg" hidden>
  <div class="im-box">
    <div class="im-h"><b>Import from Excel</b><button type="button" id="imX" aria-label="Close">✕</button></div>
    <p class="im-sub">Choose the <b>HERO COGS MONITORING</b> workbook (.xlsx). Each tab is one month — pick the tab to import and the month it goes into.</p>
    <input type="file" id="imFile" accept=".xlsx" class="form-control">
    <div id="imMsg"></div>
    <div id="imSheets" hidden></div>
    <div id="imOpts" hidden>
      <div class="im-row">
        <label>Import into
          <span style="display:flex;gap:6px">
            <select id="imMonth" class="form-control"><?php foreach ($months as $i => $mn): ?><option value="<?=$i+1?>"><?=$mn?></option><?php endforeach; ?></select>
            <select id="imYear" class="form-control"><?php for ($y = 2050; $y >= 2020; $y--): ?><option value="<?=$y?>"><?=$y?></option><?php endfor; ?></select>
          </span>
        </label>
      </div>
      <label class="im-chk"><input type="checkbox" id="imOver" checked> Overwrite days that already have data</label>
      <label class="im-chk"><input type="checkbox" id="imSet" checked> Also import COGS limit %, END COGS &amp; add'l sales from the tab (BEG COGS is always typed in by you)</label>
    </div>
    <div class="im-f">
      <button type="button" class="btn" id="imCancel">Cancel</button>
      <button type="button" class="btn btn-primary" id="imGo" disabled>Import all data</button>
    </div>
  </div>
</div>

<div class="card" style="padding:12px 18px;margin-bottom:14px">
  <div style="display:flex;gap:7px;align-items:center;flex-wrap:wrap">
    <?php for($m=1;$m<=12;$m++): ?>
    <a href="?month=<?=$m?>&year=<?=$fYear?>"
       style="padding:5px 13px;border-radius:6px;font-size:.74rem;font-weight:600;text-decoration:none;
              <?=$fMonth===$m?'background:var(--accent);color:#031a12;':'color:var(--subtext2);'?>"><?=substr($months[$m-1],0,3)?></a>
    <?php endfor; ?>
    <div style="margin-left:auto">
      <select onchange="window.location='?month=<?=$fMonth?>&year='+this.value" class="form-control"
              style="padding:5px 10px;font-size:.74rem;font-weight:600;max-width:90px">
        <?php for($y=2050;$y>=2020;$y--): ?><option value="<?=$y?>" <?=$fYear===$y?'selected':''?>><?=$y?></option><?php endfor; ?>
      </select>
    </div>
  </div>
</div>

<!-- Summary cards -->
<div class="cm-cards">
  <div class="cm-card"><div class="l">GROSS SALES</div><div class="v" id="c_gross"><?=$fmt($tc['gross'])?></div></div>
  <div class="cm-card"><div class="l">TOTAL COGS</div><div class="v" id="c_cogs"><?=$fmt($tc['cogs'])?></div></div>
  <div class="cm-card" id="c_cogs_box"><div class="l">COGS %</div><div class="v"><span id="c_cogsPct"><?=number_format($tc['cogsPct'],2)?></span>%</div><div class="s" id="c_cogsSt"></div></div>
  <div class="cm-card"><div class="l">MANPOWER</div><div class="v" id="c_mp"><?=$fmt($tot['manpower'])?></div></div>
  <div class="cm-card"><div class="l">MP COST AVERAGE %</div><div class="v"><span id="c_mpPct"><?=number_format($tc['mpPct'],2)?></span>%</div></div>
  <div class="cm-card"><div class="l">KITCHEN COPY − COMMI COPY</div><div class="v" id="c_diff"><?=$fmt($tot['kitchen_cogs'] - $tot['commi_cogs'])?></div><div class="s">Billing to Commi (COGS)</div></div>
</div>

<!-- Table -->
<div class="card" style="padding:0">
  <div style="overflow-x:auto">
  <table class="cm-tbl" id="cmTbl">
    <thead>
      <tr>
        <th rowspan="2" style="min-width:104px">DATE</th>
        <th colspan="2">HERO KITCHEN COPY</th>
        <th colspan="2">RHEA / COMMI COPY</th>
        <th colspan="2">GULAY EXPENSES</th>
        <th colspan="3">OTHERS EXPENSES (COGS)</th>
        <th>TRANSPO/DF<br>(NON COGS)</th><th>STAFF MEAL<br>(NON COGS)</th><th colspan="2">FRONTLINE EXPENSES<br>(NON COGS)</th><th>MISCELLANEOUS<br>(NON COGS)</th>
        <th colspan="2" class="calc-h">TOTAL COGS<br><small>(not incl. gas &amp; MP)</small></th>
        <th rowspan="2">GROSS<br>SALES</th>
        <th rowspan="2" class="calc-h">AUTO WARNED<br>(IF COGS EXCEED)</th>
        <th colspan="2">GAS CONSUMPTIONS</th>
        <th rowspan="2">MANPOWER</th><th rowspan="2" class="calc-h">MP COST<br>AVERAGE (%)</th>
        <th rowspan="2" style="min-width:34px"></th>
      </tr>
      <tr>
        <?php foreach ($G_KITCHEN + $G_COMMI + $G_GULAY + $G_OTHERS as $k => $l): ?><th><?=$l?></th><?php endforeach; ?>
        <th>&nbsp;</th><th>&nbsp;</th><th>OFFICE<br>SUPPLIES</th><th>DINING SUPPLIES<br>(CLEANING MATERIALS)</th><th>&nbsp;</th>
        <th class="calc-h">TOTAL COGS</th><th class="calc-h">%</th>
        <th>KG</th><th>AMOUNT</th>
      </tr>
    </thead>
    <tbody id="cmBody">
    <?php for ($d = 1; $d <= $days; $d++):
        $date = sprintf('%s-%02d', $ym, $d); $r = $byDate[$date] ?? [];
        $c = hcCalc($r, $maxPct); $fmap = json_decode($r['formulas'] ?? '', true) ?: [];
        $dow = date('D', strtotime($date));
        $inp = function($k) use ($r,$n2,$fmap) {
            $f = $fmap[$k] ?? '';
            return '<td><input class="ci" data-k="'.$k.'" inputmode="decimal" autocomplete="off" value="'.$n2($r[$k] ?? 0).'"'
                 .($f ? ' data-f="'.htmlspecialchars($f,ENT_QUOTES).'" title="'.htmlspecialchars($f,ENT_QUOTES).'"' : '').'></td>';
        };
    ?>
      <tr data-date="<?=$date?>" class="<?= in_array($dow,['Sat','Sun'],true)?'wk':'' ?>">
        <td class="dcell"><b><?=$d?></b> <span><?=$dow?></span></td>
        <?php foreach (array_merge(array_keys($G_KITCHEN), array_keys($G_COMMI), array_keys($G_GULAY), array_keys($G_OTHERS), array_keys($G_NONCOGS)) as $k) echo $inp($k); ?>
        <td class="calc" data-c="cogs"><?= $c['cogs'] ? $fmt($c['cogs']) : '' ?></td>
        <td class="calc" data-c="cogsPct"><?= $c['gross'] > 0 ? $pct($c['cogsPct']) : '' ?></td>
        <?= $inp('gross') ?>
        <td class="calc st" data-c="status"><?= $c['status'] ?></td>
        <?= $inp('gas_kg') ?><?= $inp('gas_amt') ?>
        <?= $inp('manpower') ?>
        <td class="calc" data-c="mpPct"><?= $c['gross'] > 0 ? $pct($c['mpPct']) : '' ?></td>
        <td class="stc"><span class="dot" title=""></span></td>
      </tr>
    <?php endfor; ?>
    </tbody>
    <tfoot>
      <tr class="tot">
        <td>TOTAL</td>
        <?php foreach (array_merge(array_keys($G_KITCHEN), array_keys($G_COMMI), array_keys($G_GULAY), array_keys($G_OTHERS), array_keys($G_NONCOGS)) as $k): ?><td data-t="<?=$k?>"><?=$fmt($tot[$k])?></td><?php endforeach; ?>
        <td data-t="cogs"><?=$fmt($tc['cogs'])?></td>
        <td data-t="cogsPct"><?=$pct($tc['cogsPct'])?></td>
        <td class="gt"><div data-t="gross"><?=$fmt($tot['gross'])?></div><input class="ci adj" id="t_adj" inputmode="decimal" autocomplete="off" placeholder="+ add'l sales" title="Add to the gross sales total, e.g. 132,960 (same as =SUM(X7:X38)+132960)" value="<?=$n2($set['sales_adj'] ?? 0)?>"></td>
        <td data-t="status"><?=$tc['status']?></td>
        <td data-t="gas_kg"><?=$fmt($tot['gas_kg'])?></td><td data-t="gas_amt"><?=$fmt($tot['gas_amt'])?></td>
        <td data-t="manpower"><?=$fmt($tot['manpower'])?></td>
        <td data-t="mpPct"><?=$pct($tc['mpPct'])?></td>
        <td></td>
      </tr>
    </tfoot>
  </table>
  </div>
</div>

<!-- Total COGS % Average Summary (same layout & formulas as the sheet) -->
<div class="card cm-set cm-sum" style="margin-top:14px">
  <div class="sm-title">Total COGS % Average Summary — <?=$months[$fMonth-1]?> <?=$fYear?></div>
  <table class="sm-tbl">
    <tr><td class="l">ACCU SALES</td><td class="v"><input class="ci" id="a_sales" readonly value="<?=$fmt($accuSales)?>"></td><td class="n">(gross sales TOTAL, incl. add'l sales)</td></tr>
    <tr><td class="l sub">ADD'L SALES</td><td class="v"><input class="ci" id="s_adj" inputmode="decimal" value="<?=$n2($set['sales_adj'] ?? 0)?>"></td><td class="n">(optional — extra sales not in the daily rows)</td></tr>
    <tr><td class="l">BEG COGS</td><td class="v"><input class="ci" id="s_beg" inputmode="decimal" placeholder="0.00" value="<?=$n2($set['beg_cogs'])?>"></td><td class="n red">(Input this — type the beginning COGS)</td></tr>
    <tr><td class="l">ACCU COGS</td><td class="v"><input class="ci" id="a_cogs" readonly value="<?=$fmt($accuCogs)?>"></td><td class="n">(total COGS of the month)</td></tr>
    <tr><td class="l">END COGS</td><td class="v"><input class="ci" id="s_end" inputmode="decimal" value="<?=$n2($set['end_cogs'])?>"></td><td class="n red">(Month end amount)</td></tr>
    <tr class="gry"><td class="l">TOTAL COGS</td><td class="v"><span id="t_total"><?=$fmt($totalCogsSum)?></span></td><td class="n red">(Don't input this cell)</td></tr>
    <tr class="big"><td class="l">COGS%</td><td class="v" colspan="2"><div class="pctbox <?= $accuSales > 0 ? ($totalPct < $maxPct ? 'ok' : 'bad') : '' ?>" id="t_box"><span id="t_pct"><?=$pct($totalPct)?></span></div></td></tr>
    <tr><td class="l sub">COGS LIMIT %</td><td class="v"><input class="ci" id="s_max" inputmode="decimal" value="<?=rtrim(rtrim(number_format($maxPct,2,'.',''),'0'),'.')?>"></td><td class="n">(COGS PASSED if below)</td></tr>
  </table>
  <div class="sm-f">TOTAL COGS = BEG COGS + ACCU COGS − END COGS &nbsp;·&nbsp; COGS% = TOTAL COGS ÷ ACCU SALES</div>
</div>

<style>
.im-bg { position:fixed; inset:0; background:rgba(0,0,0,.45); z-index:1000; display:flex; align-items:center; justify-content:center; padding:16px; }
.im-bg[hidden] { display:none; }
.im-box { background:var(--surface); border:1px solid var(--border); border-radius:12px; width:100%; max-width:640px; max-height:90vh; overflow:auto; padding:18px 20px; }
.im-h { display:flex; justify-content:space-between; align-items:center; font-size:1rem; margin-bottom:6px; }
.im-h button { background:none; border:0; font-size:1rem; cursor:pointer; color:var(--subtext2); }
.im-sub { font-size:.78rem; color:var(--subtext2); margin:0 0 12px; }
#imMsg { font-size:.78rem; margin-top:10px; }
#imMsg.err { color:#c0182b; } #imMsg.ok { color:#15803d; }
.im-tbl { width:100%; border-collapse:collapse; font-size:.75rem; margin-top:12px; }
.im-tbl th { text-align:left; font-size:.6rem; letter-spacing:.05em; color:var(--subtext2); padding:5px 6px; border-bottom:1px solid var(--border); }
.im-tbl td { padding:6px; border-bottom:1px solid var(--border); }
.im-tbl td.r, .im-tbl th.r { text-align:right; font-family:var(--font-m); }
.im-tbl tr.sel td { background:rgba(47,133,90,.1); }
.im-tbl tr { cursor:pointer; }
.im-row { margin-top:12px; } .im-row label { display:flex; flex-direction:column; gap:4px; font-size:.7rem; font-weight:600; color:var(--subtext2); }
.im-chk { display:flex; gap:7px; align-items:center; font-size:.76rem; margin-top:9px; }
.im-f { display:flex; justify-content:flex-end; gap:8px; margin-top:16px; }
.im-warn { font-size:.68rem; color:#b45309; margin-top:6px; }
.cm-cards { display:grid; grid-template-columns:repeat(auto-fit,minmax(150px,1fr)); gap:10px; margin-bottom:14px; }
.cm-card { background:var(--surface); border:1px solid var(--border); border-radius:10px; padding:10px 14px; }
.cm-card .l { font-family:var(--font-m); font-size:.58rem; letter-spacing:.06em; color:var(--subtext2); }
.cm-card .v { font-family:var(--font-m); font-size:1.05rem; font-weight:800; margin-top:3px; }
.cm-card .s { font-family:var(--font-m); font-size:.62rem; font-weight:700; margin-top:2px; color:var(--subtext2); }
.cm-card.bad .v, .cm-card.bad .s { color:#c0182b; }
.cm-card.ok .s { color:#15803d; }
.cm-tbl { width:100%; border-collapse:collapse; font-family:var(--font-m); font-size:.72rem; }
.cm-tbl thead th { background:#2f855a; color:#fff; font-size:.56rem; letter-spacing:.03em; padding:6px 5px; border:1px solid #256b49; text-align:center; line-height:1.3; white-space:nowrap; }
.cm-tbl thead th small { font-weight:500; opacity:.85; font-size:.5rem; }
.cm-tbl thead th.calc-h { background:#1f6b3f; }
.cm-tbl tbody td { padding:2px 3px; border:1px solid var(--border); text-align:right; }
.cm-tbl tbody tr.wk td { background:rgba(47,133,90,.05); }
.cm-tbl tbody tr.wk td.dcell { background:#eef5f1; }
.cm-tbl td.dcell { text-align:left; padding:3px 8px; white-space:nowrap; position:sticky; left:0; background:var(--surface); z-index:1; }
.cm-tbl td.dcell span { color:var(--subtext2); font-size:.6rem; margin-left:4px; }
.cm-tbl td.calc { background:#f0fdf4; font-weight:700; padding:4px 8px; white-space:nowrap; color:#14532d; }
.cm-tbl td.calc.over { color:#c0182b; background:#fef2f2; }
.cm-tbl td.calc.st { font-size:.6rem; text-align:center; }
.cm-tbl .ci, .cm-set .ci { width:100%; min-width:84px; padding:4px 6px; border:1px solid transparent; border-radius:5px; background:transparent; color:var(--text); font-family:var(--font-m); font-size:.72rem; text-align:right; }
.cm-tbl .ci:hover { border-color:var(--border); }
.cm-tbl .ci:focus, .cm-set .ci:focus { outline:none; border-color:#2f855a; background:#fff; box-shadow:0 0 0 2px rgba(47,133,90,.15); }
.cm-tbl tfoot td { background:#bbf7d0; color:#14532d; font-weight:800; padding:6px 8px; border:1px solid #86d9a5; text-align:right; white-space:nowrap; }
.cm-tbl tfoot td.gt .ci.adj { display:block; margin-top:3px; background:#fff; border:1px dashed #16a34a; color:#14532d; font-size:.66rem; font-weight:700; min-width:110px; }
.cm-tbl tfoot td:first-child { text-align:left; }
.cm-tbl tfoot td[data-t="status"] { font-size:.6rem; text-align:center; }
.stc { width:34px; text-align:center; }
.dot { display:inline-block; width:8px; height:8px; border-radius:50%; background:transparent; }
.dot.saving { background:#d69e2e; } .dot.ok { background:#2f855a; } .dot.err { background:#c0182b; }
.cm-sum { padding:0; overflow:hidden; max-width:760px; }
.sm-title { background:#22d3ee; color:#0a2a33; font-weight:800; font-size:1rem; padding:8px 14px; }
.sm-tbl { width:100%; border-collapse:collapse; }
.sm-tbl td { border:1px solid var(--border); padding:3px 8px; }
.sm-tbl td.l { font-weight:800; font-size:.82rem; width:170px; white-space:nowrap; }
.sm-tbl td.l.sub { font-weight:600; color:var(--subtext2); font-size:.74rem; }
.sm-tbl td.v { text-align:right; font-family:var(--font-m); font-size:.85rem; width:220px; }
.sm-tbl td.n { font-size:.68rem; color:var(--subtext2); border-left:0; }
.sm-tbl td.n.red { color:#e11d2e; }
.sm-tbl .ci { border:0 !important; background:transparent !important; box-shadow:none !important; padding:5px 4px !important; font-weight:700; }
.sm-tbl .ci:not([readonly]):hover, .sm-tbl .ci:not([readonly]):focus { background:#f0fdf4 !important; }
.sm-tbl tr.gry td { background:#d9d9d9; }
.sm-tbl tr.gry td.v span { font-weight:800; }
.sm-tbl tr.big td.l { font-size:2rem; font-weight:900; padding:8px; }
.sm-tbl tr.big td.v { padding:0; }
.pctbox { background:#9ca3af; color:#fff; font-size:2rem; font-weight:800; text-align:center; padding:10px; min-height:56px; }
.pctbox.bad { background:#ff0000; } .pctbox.ok { background:#16a34a; }
.sm-f { font-family:var(--font-m); font-size:.62rem; color:var(--subtext2); padding:8px 14px; }
.cm-set { padding:14px 18px; }
.cm-set-t { font-family:var(--font-m); font-size:.7rem; font-weight:800; text-transform:uppercase; letter-spacing:.06em; color:#2f855a; margin-bottom:10px; }
.cm-set-g { display:grid; grid-template-columns:repeat(auto-fit,minmax(190px,1fr)); gap:10px; }
.cm-set-g label { font-family:var(--font-m); font-size:.6rem; color:var(--subtext2); text-transform:uppercase; letter-spacing:.04em; display:flex; flex-direction:column; gap:4px; }
.cm-set .ci { border:1px solid var(--border); background:var(--surface); text-align:right; padding:7px 9px; }
.cm-set .ci[readonly] { background:#f0fdf4; font-weight:700; color:#14532d; }
.cm-tg { display:flex; gap:22px; flex-wrap:wrap; margin-top:14px; padding-top:12px; border-top:1px dashed var(--border); }
.cm-tg div { display:flex; flex-direction:column; gap:2px; }
.cm-tg span { font-family:var(--font-m); font-size:.58rem; letter-spacing:.05em; color:var(--subtext2); }
.cm-tg b { font-family:var(--font-m); font-size:.95rem; color:#14532d; }
</style>

<script>
const YM = '<?=$ym?>';
const KEYS = <?=json_encode(HC_KEYS)?>;
const COGS = <?=json_encode(HC_COGS)?>;
const money = n => Number(n).toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2});

// 1,000 / 44,403.50 — commas are added while typing (plain numbers only; "=4510+650" formulas are left alone)
function liveComma(el) {
  const v = el.value;
  if (v.trim().startsWith('=') || !/^[\d,]*\.?\d*$/.test(v)) return;
  const before = v.slice(0, el.selectionStart ?? v.length).replace(/,/g, '').length;
  const raw = v.replace(/,/g, ''), dot = raw.indexOf('.');
  const ip = (dot < 0 ? raw : raw.slice(0, dot)).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  const nv = dot < 0 ? ip : ip + raw.slice(dot);
  if (nv === v) return;
  el.value = nv;
  let pos = 0, cnt = 0;
  while (pos < nv.length && cnt < before) { if (nv[pos] !== ',') cnt++; pos++; }
  try { el.setSelectionRange(pos, pos); } catch (e) {}
}

// Excel-style input:  "=4510+650+290"  or a plain number
function parseCell(el) {
  const s = (el.value || '').trim();
  if (s.startsWith('=')) {
    const ex = s.slice(1);
    if (/^[0-9+\-*\/(). ]+$/.test(ex)) { try { const v = Function('"use strict";return (' + ex + ')')(); if (isFinite(v)) return {v:Math.round(v*100)/100, f:'='+ex.trim()}; } catch(e) {} }
    return {v:0, f:null};
  }
  return {v: parseFloat(s.replace(/,/g,'')) || 0, f:null};
}
function rowVals(tr) {
  const o = {}; KEYS.forEach(k => { const el = tr.querySelector(`[data-k="${k}"]`); o[k] = el ? (el._v !== undefined ? el._v : parseCell(el).v) : 0; });
  return o;
}
function setting(id) { return parseFloat((document.getElementById(id).value||'').replace(/,/g,'')) || 0; }
function calc(o) {
  let cogs = 0; COGS.forEach(k => cogs += o[k]);
  const g = o.gross, pct = g > 0 ? cogs / g * 100 : 0;
  return {cogs, gross:g, cogsPct:pct, mpPct: g>0 ? o.manpower/g*100 : 0,
          status: g > 0 ? (pct < setting('s_max') ? 'COGS PASSED' : 'COGS OVER COST') : ''};
}

function refreshRow(tr) {
  const o = rowVals(tr), c = calc(o);
  const put = (n, t, over) => { const td = tr.querySelector(`[data-c="${n}"]`); td.textContent = t; td.classList.toggle('over', !!over); };
  put('cogs',   c.cogs ? money(c.cogs) : '');
  put('cogsPct',c.gross > 0 ? c.cogsPct.toFixed(2)+'%' : '', c.status === 'COGS OVER COST');
  put('status', c.status, c.status === 'COGS OVER COST');
  put('mpPct',  c.gross > 0 ? c.mpPct.toFixed(2)+'%' : '');
}
function refreshTotals() {
  const T = {}; KEYS.forEach(k => T[k] = 0);
  document.querySelectorAll('#cmBody tr').forEach(tr => { const o = rowVals(tr); KEYS.forEach(k => T[k] += o[k]); });
  T.gross += setting('s_adj');                 // TOTAL gross sales = SUM(days) + add'l sales
  const c = calc(T);
  const set = (k, t) => { const td = document.querySelector(`[data-t="${k}"]`); if (td) td.textContent = t; };
  KEYS.forEach(k => set(k, money(T[k])));
  set('cogs', money(c.cogs)); set('cogsPct', c.cogsPct.toFixed(2)+'%'); set('status', c.status); set('mpPct', c.mpPct.toFixed(2)+'%');
  const txt = (id, t) => document.getElementById(id).textContent = t;
  txt('c_gross', money(c.gross)); txt('c_cogs', money(c.cogs)); txt('c_cogsPct', c.cogsPct.toFixed(2));
  txt('c_mp', money(T.manpower)); txt('c_mpPct', c.mpPct.toFixed(2)); txt('c_diff', money(T.kitchen_cogs - T.commi_cogs));
  const over = c.status === 'COGS OVER COST';
  document.getElementById('c_cogs_box').className = 'cm-card ' + (c.gross ? (over ? 'bad' : 'ok') : '');
  txt('c_cogsSt', c.status);
  // Total COGS % Average Summary:  TOTAL COGS = BEG + ACCU − END ;  COGS% = TOTAL COGS / ACCU SALES
  const accuSales = c.gross;
  document.getElementById('a_sales').value = money(accuSales);
  document.getElementById('a_cogs').value  = money(c.cogs);
  const total = setting('s_beg') + c.cogs - setting('s_end');
  const tp = accuSales > 0 ? total / accuSales * 100 : 0;
  txt('t_total', money(total)); txt('t_pct', tp.toFixed(2) + '%');
  document.getElementById('t_box').className = 'pctbox ' + (accuSales > 0 ? (tp < setting('s_max') ? 'ok' : 'bad') : '');
}

// ── autosave (per row, debounced) ──
const timers = new WeakMap();
function queueSave(tr) { clearTimeout(timers.get(tr)); setDot(tr, 'saving'); timers.set(tr, setTimeout(() => saveRow(tr), 600)); }
function setDot(tr, s) { const d = tr.querySelector('.dot'); if (d) d.className = 'dot ' + s; }
async function saveRow(tr) {
  const fd = new FormData(); fd.append('ajax_action','save_row'); fd.append('entry_date', tr.dataset.date);
  const fm = {};
  KEYS.forEach(k => { const el = tr.querySelector(`[data-k="${k}"]`); const o = el._v !== undefined ? el._v : parseCell(el).v; fd.append(k, o); if (el.dataset.f) fm[k] = el.dataset.f; });
  fd.append('formulas', JSON.stringify(fm));
  try {
    const r = await fetch('h_cogs_monitoring.php', {method:'POST', body:fd}); const d = await r.json();
    setDot(tr, d.ok ? 'ok' : 'err'); if (!d.ok) alert('Save failed: ' + d.msg);
    else setTimeout(() => { const x = tr.querySelector('.dot'); if (x && x.classList.contains('ok')) x.className = 'dot'; }, 1800);
  } catch (e) { setDot(tr, 'err'); }
}

document.querySelectorAll('#cmBody .ci').forEach(el => {
  const p = parseCell(el); el._v = p.v;
  el.addEventListener('focus', () => { if (el.dataset.f) el.value = el.dataset.f; el.select(); });
  el.addEventListener('input', () => { liveComma(el); const p = parseCell(el); el._v = p.v; refreshRow(el.closest('tr')); refreshTotals(); queueSave(el.closest('tr')); });
  el.addEventListener('blur', () => {
    const p = parseCell(el); el._v = p.v;
    if (p.f) { el.dataset.f = p.f; el.title = p.f; } else { delete el.dataset.f; el.title = ''; }
    el.value = p.v ? money(p.v) : '';
    refreshRow(el.closest('tr')); refreshTotals(); queueSave(el.closest('tr'));
  });
  el.addEventListener('keydown', e => {            // Enter / ↓ move down, ↑ moves up (like the sheet)
    if (e.key !== 'Enter' && e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
    e.preventDefault();
    const tr = el.closest('tr'), idx = [...tr.children].indexOf(el.closest('td'));
    const nx = (e.key === 'ArrowUp') ? tr.previousElementSibling : tr.nextElementSibling;
    nx?.children[idx]?.querySelector('.ci')?.focus();
  });
});
document.querySelectorAll('#cmBody tr').forEach(refreshRow);

// ── month settings (autosave) ──
let setTimer = null;
document.querySelectorAll('.cm-set .ci:not([readonly])').forEach(el => {
  el.addEventListener('focus', () => el.select());
  if (el.id === 's_adj') el.addEventListener('input', () => { const t = document.getElementById('t_adj'); if (t) t.value = el.value; });
  if (el.id !== 's_max') el.addEventListener('blur', () => { const n = setting(el.id); el.value = n ? money(n) : ''; });
  el.addEventListener('input', () => { if (el.id !== 's_max') liveComma(el); refreshTotals(); document.querySelectorAll('#cmBody tr').forEach(refreshRow);
    clearTimeout(setTimer); setTimer = setTimeout(saveSettings, 700); });
});
async function saveSettings() {
  const fd = new FormData(); fd.append('ajax_action','save_settings'); fd.append('ym', YM);
  fd.append('cogs_max_pct', setting('s_max')); fd.append('beg_cogs', setting('s_beg')); fd.append('end_cogs', setting('s_end')); fd.append('sales_adj', setting('s_adj'));
  try { await fetch('h_cogs_monitoring.php', {method:'POST', body:fd}); } catch (e) {}
}
refreshTotals();

// Add'l sales typed under the GROSS SALES total (number or =formula) → same value as the summary's ADD'L SALES
(function () {
  const t = document.getElementById('t_adj'), s = document.getElementById('s_adj'); if (!t || !s) return;
  const push = () => { s.dispatchEvent(new Event('input')); };   // refreshes totals + autosaves the month settings
  t.addEventListener('focus', () => t.select());
  t.addEventListener('input', () => { liveComma(t); if (t.value.trim().startsWith('=')) return; s.value = t.value; push(); });
  t.addEventListener('blur', () => { const p = parseCell(t); t.value = p.v ? money(p.v) : ''; s.value = t.value; push(); });
  t.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); t.blur(); } });
})();

// ── Import from Excel ──
(function () {
  const $ = id => document.getElementById(id);
  const MONTHS = <?=json_encode($months)?>;
  const bg = $('imBg'), file = $('imFile'), msg = $('imMsg'), go = $('imGo');
  let sheets = [], chosen = null;
  const say = (t, c) => { msg.textContent = t || ''; msg.className = c || ''; };
  const esc = t => String(t).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
  const ymLabel = ym => ym ? MONTHS[parseInt(ym.slice(5), 10) - 1] + ' ' + ym.slice(0, 4) : '—';
  function close() { bg.hidden = true; }
  function reset() { file.value = ''; sheets = []; chosen = null; $('imSheets').hidden = true; $('imOpts').hidden = true; go.disabled = true; say(''); }
  $('imOpen').onclick = () => { reset(); bg.hidden = false; };
  $('imX').onclick = $('imCancel').onclick = close;
  bg.addEventListener('mousedown', e => { if (e.target === bg) close(); });

  function pick(i) {
    chosen = sheets[i];
    document.querySelectorAll('.im-tbl tbody tr').forEach((tr, n) => { tr.classList.toggle('sel', n === i); tr.querySelector('input').checked = n === i; });
    if (chosen.ym) { $('imMonth').value = parseInt(chosen.ym.slice(5), 10); $('imYear').value = chosen.ym.slice(0, 4); }
    go.disabled = false;
    go.textContent = 'Import all data from "' + chosen.name + '"';
  }
  file.addEventListener('change', async () => {
    if (!file.files[0]) return;
    say('Reading workbook…'); go.disabled = true; $('imSheets').hidden = true; $('imOpts').hidden = true;
    const fd = new FormData(); fd.append('ajax_action', 'import_scan'); fd.append('xlsx', file.files[0]);
    try {
      const d = await (await fetch('h_cogs_monitoring.php', {method:'POST', body:fd})).json();
      if (!d.ok) { say(d.msg, 'err'); return; }
      sheets = d.sheets; say('');
      let h = '<table class="im-tbl"><thead><tr><th></th><th>TAB</th><th>MONTH</th><th class="r">DAYS</th><th class="r">GROSS SALES</th><th class="r">TOTAL COGS</th></tr></thead><tbody>';
      sheets.forEach((s, i) => {
        h += '<tr data-i="' + i + '"><td><input type="radio" name="imSheet"></td><td>' + esc(s.name) + (s.copy ? ' <small style="color:#b45309">(copy)</small>' : '') + '</td><td>' + ymLabel(s.ym) + '</td><td class="r">' + s.days + '</td><td class="r">' + money(s.gross) + '</td><td class="r">' + money(s.cogs) + '</td></tr>';
      });
      $('imSheets').innerHTML = h + '</tbody></table>'; $('imSheets').hidden = false; $('imOpts').hidden = false;
      $('imSheets').querySelectorAll('tbody tr').forEach(tr => tr.onclick = () => pick(+tr.dataset.i));
      let idx = sheets.findIndex(s => s.ym === YM && !s.copy); if (idx < 0) idx = sheets.findIndex(s => !s.copy); if (idx < 0) idx = 0;
      pick(idx);
    } catch (e) { say('Could not read that file: ' + e.message, 'err'); }
  });
  go.addEventListener('click', async () => {
    if (!chosen) return;
    const tm = $('imMonth').value, ty = $('imYear').value, ym = ty + '-' + String(tm).padStart(2, '0');
    const over = $('imOver').checked;
    if (!confirm('Import ' + chosen.days + ' day(s) from tab "' + chosen.name + '" into ' + ymLabel(ym) + '?' + (over ? '\nDays that already have data will be overwritten.' : '\nDays that already have data will be kept.'))) return;
    go.disabled = true; say('Importing…');
    const fd = new FormData(); fd.append('ajax_action', 'import_run'); fd.append('xlsx', file.files[0]);
    fd.append('sheet', chosen.name); fd.append('target_ym', ym);
    fd.append('overwrite', over ? '1' : '0'); fd.append('apply_settings', $('imSet').checked ? '1' : '0');
    try {
      const d = await (await fetch('h_cogs_monitoring.php', {method:'POST', body:fd})).json();
      if (!d.ok) { say(d.msg, 'err'); go.disabled = false; return; }
      say('Imported ' + d.imported + ' day(s)' + (d.kept ? ', kept ' + d.kept + ' existing' : '') + (d.outside ? ', skipped ' + d.outside + ' outside the month' : '') + '. Reloading…', 'ok');
      if (d.unmapped && d.unmapped.length) alert('Imported, but these columns have no matching field and were not imported:\n• ' + d.unmapped.join('\n• '));
      window.location = '?month=' + parseInt(d.ym.slice(5), 10) + '&year=' + d.ym.slice(0, 4);
    } catch (e) { say('Import failed: ' + e.message, 'err'); go.disabled = false; }
  });
})();
</script>

  </div></div>
</body>