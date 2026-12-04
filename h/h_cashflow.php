<?php
// ============================================================
//  h_cashflow.php — H Branch Cashflow Statement
//  Mirrors the "CASHFLOW STATEMENT" Excel sheet:
//  Operations section (Customers Collections − Inventory
//  Purchases − General Op/Admin Expenses = PROFIT), then a
//  Financing section (Add Back Depreciation − itemized
//  Management Withdrawals), rolled up into Net Increase in
//  Cash and Cash at End of Month, cross-checked live against
//  the Bank Statement page's Closing Balance for the same
//  month-end date.
//
//  Customers Collections / Inventory Purchases / General
//  Op&Admin Expenses / Add Back Depreciation are manual,
//  editable fields (pre-filled with a live suggestion pulled
//  from Summary Report / Expenses the first time a month is
//  opened, but the saved value always wins after that).
//  Management Withdrawals is a free-form add/remove row list
//  ("Cash paid for") with its own total.
// ============================================================
require_once '../config.php';
require_once '../auth.php';
requireLogin();

if (isBranch() && currentBranch() !== 'H') {
    header('Location: ../dashboard.php');
    exit;
}

$pdo  = getPDO();
$user = currentUser();

// Business name shown under the statement title (row 2 of the Excel).
$BUSINESS_NAME = 'HERO BREAKFAST TO BAR';

// ── Create table if not exists ────────────────────────────
$pdo->exec("CREATE TABLE IF NOT EXISTS `h_cashflow` (
    `id`              int(11) NOT NULL AUTO_INCREMENT,
    `cf_date`         date NOT NULL,
    `cf_year`         int(4) NOT NULL,
    `cf_month`        tinyint(2) NOT NULL,
    `store_name`      varchar(50) NOT NULL DEFAULT 'H',
    `cash_beg`        decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Cash at Beginning of Month',
    `sales`           decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Customers Collections (manual)',
    `inv_purchases`   decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Inventory Purchases (manual)',
    `expenses`        decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT 'General operating and administrative expenses (manual)',
    `pdc_loan`        decimal(12,2) NOT NULL DEFAULT 0.00,
    `withdrawals`     decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Management Withdrawals total (sum of row list)',
    `net_cash_flow`   decimal(12,2) NOT NULL DEFAULT 0.00,
    `cash_end`        decimal(12,2) NOT NULL DEFAULT 0.00,
    `saved_by`        varchar(100) DEFAULT NULL,
    `created_at`      timestamp NOT NULL DEFAULT current_timestamp(),
    `updated_at`      timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

// ── New columns needed for the Excel-matching layout ───────
try { $pdo->exec("ALTER TABLE `h_cashflow` ADD COLUMN `pull_out_roi` decimal(12,2) NOT NULL DEFAULT 0.00"); } catch (Throwable $ignored) {}
try { $pdo->exec("ALTER TABLE `h_cashflow` ADD COLUMN `depreciation` decimal(12,2) NOT NULL DEFAULT 0.00"); } catch (Throwable $ignored) {}
try { $pdo->exec("ALTER TABLE `h_cashflow` ADD COLUMN `net_cf_operations` decimal(12,2) NOT NULL DEFAULT 0.00"); } catch (Throwable $ignored) {}
try { $pdo->exec("ALTER TABLE `h_cashflow` ADD COLUMN `net_cf_financing` decimal(12,2) NOT NULL DEFAULT 0.00"); } catch (Throwable $ignored) {}
try { $pdo->exec("ALTER TABLE `h_cashflow` ADD COLUMN `net_increase_cash` decimal(12,2) NOT NULL DEFAULT 0.00"); } catch (Throwable $ignored) {}
// ── Columns for the full Excel layout (Other Operation Sales, Investing
//    Activities, other Financing receipts, (Short) Over) ───────────────
foreach ([
    'other_op_sales','inv_sales_ppe','fees_income','ppe_purchase','other_inv_paid',
    'other_fin_receipts','net_cf_investing','short_over',
] as $__col) {
    try { $pdo->exec("ALTER TABLE `h_cashflow` ADD COLUMN `$__col` decimal(12,2) NOT NULL DEFAULT 0.00"); } catch (Throwable $ignored) {}
}

// ── Excel formulas in one place (CASHFLOW sheet) ──────────────────────
//   Net Cash Flow from Operations  = Collections + Other Op Sales − Inventory − Admin Expenses
//   Net Cash Flow from Investing   = Sales of P&E + Fees Income − Purchase of P&E − Other paid
//   Net Cash Flow from Financing   = Add Back Depreciation + Other receipts − Management Withdrawals
//   Cash at End of Month           = Cash at Beginning + Ops + Investing + Financing − Pull Out ROI
//   Net Increase in Cash           = Cash at End − Cash at Beginning
//   (Short) Over                   = Closing Balance (Bank Statement) − Cash at End
// "Cash paid for" lines are outflows: they are always subtracted, whether
// typed as 1,000 or -1,000 (same as the Excel, where they show in red).
function cfCompute(float $beg, array $v, float $wdTotal, ?float $closing): array {
    $ops = $v['sales'] + $v['other_op_sales'] - abs($v['inv_purchases']) - abs($v['expenses']);
    $inv = $v['inv_sales_ppe'] + $v['fees_income'] - abs($v['ppe_purchase']) - abs($v['other_inv_paid']);
    $fin = $v['depreciation'] + $v['other_fin_receipts'] - abs($wdTotal);
    $end = $beg + $ops + $inv + $fin - $v['pull_out_roi'];
    return [
        'ops' => $ops, 'inv' => $inv, 'fin' => $fin,
        'net' => $end - $beg, 'end' => $end,
        'short_over' => $closing !== null ? $closing - $end : null,
    ];
}


// ── Management Withdrawals — itemized "Cash paid for" rows ─
$pdo->exec("CREATE TABLE IF NOT EXISTS `h_cashflow_withdrawal_rows` (
    `id`            int(11) NOT NULL AUTO_INCREMENT,
    `store_name`    varchar(50) NOT NULL DEFAULT 'H',
    `cf_year`       int(4) NOT NULL,
    `cf_month`      tinyint(2) NOT NULL,
    `item_name`     varchar(150) DEFAULT NULL,
    `amount`        decimal(12,2) NOT NULL DEFAULT 0.00,
    `sort_order`    int(4) DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

$months = ['January','February','March','April','May','June',
           'July','August','September','October','November','December'];

// ── Filters ───────────────────────────────────────────────
$fYear  = (int)($_GET['year']  ?? date('Y'));
$fMonth = (int)($_GET['month'] ?? date('n'));
if ($fMonth < 1)  $fMonth = 1;
if ($fMonth > 12) $fMonth = 12;

$firstDay    = date('Y-m-01', mktime(0,0,0,$fMonth,1,$fYear));
$lastDay     = date('Y-m-d', mktime(0,0,0,$fMonth+1,0,$fYear));
$displayDate = date('n/j/Y', strtotime($lastDay));

// ── Helper: live-suggest SUM(<column>) from h_expenses for a month
//    (used only to pre-fill Add Back Depreciation on a brand-new,
//    never-saved month — the saved value always wins after that) ──
function pullExpenseColumnTotal(PDO $pdo, int $year, int $month, string $column): array {
    $debug = ['step' => 'start', 'table_exists' => null, 'column_exists' => null, 'raw_value' => null, 'error' => null];
    try {
        $chk = $pdo->query("SHOW TABLES LIKE 'h_expenses'");
        $debug['table_exists'] = $chk && $chk->rowCount() > 0;
        if (!$debug['table_exists']) {
            $debug['error'] = "Table 'h_expenses' does not exist on this database.";
            return [0.0, $debug];
        }
        $colChk = $pdo->query("SHOW COLUMNS FROM h_expenses LIKE " . $pdo->quote($column));
        $debug['column_exists'] = $colChk && $colChk->rowCount() > 0;
        if (!$debug['column_exists']) {
            $debug['error'] = "Column '$column' does not exist in h_expenses.";
            return [0.0, $debug];
        }
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(`$column`),0) AS total FROM h_expenses WHERE YEAR(expense_date)=? AND MONTH(expense_date)=?");
        $stmt->execute([$year, $month]);
        $row = $stmt->fetch();
        $debug['raw_value'] = $row['total'] ?? null;
        $debug['step'] = 'done';
        $value = isset($row['total']) && is_numeric($row['total']) ? (float)$row['total'] : 0.0;
        return [$value, $debug];
    } catch (Throwable $e) {
        $debug['error'] = $e->getMessage();
        return [0.0, $debug];
    }
}

// ── Helper: pull the Bank Statement's Closing Balance for the
//    month-end (used to cross-check "Closing Balance" row).
//    Tries, in order: (1) an entry dated exactly the last day of the
//    month, (2) the latest Bank Statement entry found anywhere inside
//    the month (covers months where the statement was saved under a
//    different date, e.g. the 30th or an interim date), so July's
//    Closing Balance shows up even if no row is dated exactly 7/31. ──
function pullBankStatementClosingBalance(PDO $pdo, string $store, string $monthLastDay, ?string $monthFirstDay = null): array {
    // Returns ['value' => float|null, 'date' => 'Y-m-d'|null]
    try {
        $chk = $pdo->query("SHOW TABLES LIKE 'h_bank_statement'");
        if (!$chk || $chk->rowCount() === 0) return ['value' => null, 'date' => null];

        $stmt = $pdo->prepare("SELECT closing_balance FROM h_bank_statement WHERE store_name=? AND report_date=? LIMIT 1");
        $stmt->execute([$store, $monthLastDay]);
        $v = $stmt->fetchColumn();
        if ($v !== false) return ['value' => (float)$v, 'date' => $monthLastDay];

        $firstDay = $monthFirstDay ?? date('Y-m-01', strtotime($monthLastDay));
        $stmt = $pdo->prepare("SELECT report_date, closing_balance FROM h_bank_statement WHERE store_name=? AND report_date BETWEEN ? AND ? ORDER BY report_date DESC LIMIT 1");
        $stmt->execute([$store, $firstDay, $monthLastDay]);
        $row = $stmt->fetch();
        if ($row) return ['value' => (float)$row['closing_balance'], 'date' => $row['report_date']];

        return ['value' => null, 'date' => null];
    } catch (Throwable $e) {
        return ['value' => null, 'date' => null];
    }
}

// ── Helper: pull the Bank Statement's Opening Balance for the start
//    of a given month — used to auto-fill "Cash at Beginning of
//    Month". Tries, in order: (1) a Bank Statement entry dated the
//    1st of the month, (2) the prior day's Closing Balance (i.e. the
//    last day of the previous month), (3) the earliest Bank
//    Statement entry found anywhere inside the month. ──────────────
function pullBankStatementOpeningBalance(PDO $pdo, string $store, string $monthFirstDay): ?float {
    try {
        $chk = $pdo->query("SHOW TABLES LIKE 'h_bank_statement'");
        if (!$chk || $chk->rowCount() === 0) return null;

        $stmt = $pdo->prepare("SELECT opening_balance FROM h_bank_statement WHERE store_name=? AND report_date=? LIMIT 1");
        $stmt->execute([$store, $monthFirstDay]);
        $v = $stmt->fetchColumn();
        if ($v !== false) return (float)$v;

        $prevDay = date('Y-m-d', strtotime($monthFirstDay . ' -1 day'));
        $stmt = $pdo->prepare("SELECT closing_balance FROM h_bank_statement WHERE store_name=? AND report_date=? LIMIT 1");
        $stmt->execute([$store, $prevDay]);
        $v = $stmt->fetchColumn();
        if ($v !== false) return (float)$v;

        $monthLastDay = date('Y-m-t', strtotime($monthFirstDay));
        $stmt = $pdo->prepare("SELECT opening_balance FROM h_bank_statement WHERE store_name=? AND report_date BETWEEN ? AND ? ORDER BY report_date ASC LIMIT 1");
        $stmt->execute([$store, $monthFirstDay, $monthLastDay]);
        $v = $stmt->fetchColumn();
        return $v !== false ? (float)$v : null;
    } catch (Throwable $e) {
        return null;
    }
}

// ── Helper: live-suggest Customers Collections from Summary Report ──
function suggestCollections(PDO $pdo, int $year, int $month): float {
    try {
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(store_gross),0) FROM summary_report_entries WHERE store_name='H' AND YEAR(report_date)=? AND MONTH(report_date)=?");
        $stmt->execute([$year, $month]);
        return (float)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0.0;
    }
}

// ── Helper: live-suggest Inventory Purchases (SUM(purchases) + selected VAT) ──
function suggestInventoryPurchases(PDO $pdo, int $year, int $month): float {
    $vat = 0.0;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `h_cf_vat_selection` (
            `id`            int(11) NOT NULL AUTO_INCREMENT,
            `store_name`    varchar(50) NOT NULL DEFAULT 'H',
            `sel_year`      int(4) NOT NULL,
            `sel_month`     tinyint(2) NOT NULL,
            `vat_total`     decimal(12,2) NOT NULL DEFAULT 0.00,
            `row_count`     int(11) NOT NULL DEFAULT 0,
            `saved_by`      varchar(100) DEFAULT NULL,
            `updated_at`    timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_store_month` (`store_name`,`sel_year`,`sel_month`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        $stmt = $pdo->prepare("SELECT vat_total FROM h_cf_vat_selection WHERE store_name='H' AND sel_year=? AND sel_month=?");
        $stmt->execute([$year, $month]);
        $v = $stmt->fetchColumn();
        $vat = $v !== false ? (float)$v : 0.0;
    } catch (Throwable $e) { $vat = 0.0; }
    try {
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(purchases),0) FROM h_expenses WHERE YEAR(expense_date)=? AND MONTH(expense_date)=?");
        $stmt->execute([$year, $month]);
        return (float)$stmt->fetchColumn() + $vat;
    } catch (Throwable $e) {
        return $vat;
    }
}

// ── Helper: live-suggest General Op/Admin Expenses ──────────
function suggestAdminExpenses(PDO $pdo, int $year, int $month): float {
    try {
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(
            salaries + rent + medicine + lpg + repairs_maintenance + fuel_trans +
            communication + transportation + light + drinking_water + water +
            sss_phic_hdmf + taxes_licences + office_supplies + kitchen_supplies +
            bio_pest_control + representation + miscellaneous + sir_budoy_nikki +
            staff_meal + pest_control_bio_aug + commission_fees + exhaust_cleaning + bank_fees + admin_salary_shares + marketing
        ),0) FROM h_expenses WHERE YEAR(expense_date)=? AND MONTH(expense_date)=?");
        $stmt->execute([$year, $month]);
        return (float)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0.0;
    }
}

// ── Withdrawal rows (Management Withdrawals / "Cash paid for") ─
function getWithdrawalRows(PDO $pdo, int $year, int $month): array {
    $stmt = $pdo->prepare("SELECT * FROM h_cashflow_withdrawal_rows WHERE store_name='H' AND cf_year=? AND cf_month=? ORDER BY sort_order ASC");
    $stmt->execute([$year, $month]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// ── AJAX: Save Management Withdrawal rows ──────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_save_withdrawal_rows'])) {
    header('Content-Type: application/json');
    try {
        $rows = json_decode($_POST['rows'] ?? '[]', true);
        $pdo->prepare("DELETE FROM h_cashflow_withdrawal_rows WHERE store_name='H' AND cf_year=? AND cf_month=?")->execute([$fYear, $fMonth]);
        $ins = $pdo->prepare("INSERT INTO h_cashflow_withdrawal_rows (store_name,cf_year,cf_month,item_name,amount,sort_order) VALUES ('H',?,?,?,?,?)");
        foreach ($rows as $i => $r) {
            $ins->execute([$fYear, $fMonth, $r['name'] ?? null, (float)($r['amount'] ?? 0), $i]);
        }
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) { echo json_encode(['ok' => false, 'msg' => $e->getMessage()]); }
    exit;
}

// ── AJAX: Save everything in one request (auto-save) ────────
//    Main fields + (optionally) the Management Withdrawal rows.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_save'])) {
    header('Content-Type: application/json');
    try {
        $f = fn($k) => (float)($_POST[$k] ?? 0);
        $v = [
            'pull_out_roi'       => $f('pull_out_roi'),
            'sales'              => $f('sales'),
            'other_op_sales'     => $f('other_op_sales'),
            'inv_purchases'      => abs($f('inv_purchases')),
            'expenses'           => abs($f('expenses')),
            'inv_sales_ppe'      => $f('inv_sales_ppe'),
            'fees_income'        => $f('fees_income'),
            'ppe_purchase'       => abs($f('ppe_purchase')),
            'other_inv_paid'     => abs($f('other_inv_paid')),
            'depreciation'       => $f('depreciation'),
            'other_fin_receipts' => $f('other_fin_receipts'),
        ];

        // Withdrawal rows travel with the same request so the totals can
        // never be saved out of step with the rows.
        if (isset($_POST['wd_rows'])) {
            $rows = json_decode($_POST['wd_rows'], true) ?: [];
            $pdo->prepare("DELETE FROM h_cashflow_withdrawal_rows WHERE store_name='H' AND cf_year=? AND cf_month=?")->execute([$fYear, $fMonth]);
            $ins = $pdo->prepare("INSERT INTO h_cashflow_withdrawal_rows (store_name,cf_year,cf_month,item_name,amount,sort_order) VALUES ('H',?,?,?,?,?)");
            foreach ($rows as $i => $r) {
                $ins->execute([$fYear, $fMonth, $r['name'] ?? null, abs((float)($r['amount'] ?? 0)), $i]);
            }
        }

        // Cash at Beginning of Month — always re-pulled live from the
        // Bank Statement's Opening Balance for this month; falls back
        // to whatever was last saved if no Bank Statement entry exists.
        $cashBegRef = pullBankStatementOpeningBalance($pdo, 'H', $firstDay);
        $cashBeg    = $cashBegRef !== null ? $cashBegRef : $f('cash_beg');

        $withdrawalTotal = array_sum(array_map(fn($r) => abs((float)$r['amount']), getWithdrawalRows($pdo, $fYear, $fMonth)));
        $closingRef = pullBankStatementClosingBalance($pdo, 'H', $lastDay, $firstDay)['value'];
        $c = cfCompute($cashBeg, $v, $withdrawalTotal, $closingRef);

        $data = $v + [
            'cf_date'           => $lastDay,
            'cash_beg'          => $cashBeg,
            'withdrawals'       => $withdrawalTotal,
            'net_cf_operations' => $c['ops'],
            'net_cf_investing'  => $c['inv'],
            'net_cf_financing'  => $c['fin'],
            'net_increase_cash' => $c['net'],
            'cash_end'          => $c['end'],
            'short_over'        => $c['short_over'] ?? 0,
            'saved_by'          => $user['name'],
        ];

        $existing = $pdo->prepare("SELECT id FROM h_cashflow WHERE store_name='H' AND cf_year=? AND cf_month=? LIMIT 1");
        $existing->execute([$fYear, $fMonth]);
        $existingId = $existing->fetchColumn();

        if ($existingId) {
            $set = implode(',', array_map(fn($k) => "`$k`=?", array_keys($data)));
            $pdo->prepare("UPDATE h_cashflow SET $set WHERE id=?")->execute(array_merge(array_values($data), [$existingId]));
        } else {
            $data += ['cf_year' => $fYear, 'cf_month' => $fMonth, 'store_name' => 'H'];
            $cols = implode(',', array_map(fn($k) => "`$k`", array_keys($data)));
            $qs   = implode(',', array_fill(0, count($data), '?'));
            $pdo->prepare("INSERT INTO h_cashflow ($cols) VALUES ($qs)")->execute(array_values($data));
        }
        echo json_encode(['ok' => true, 'net_increase_cash' => $c['net'], 'cash_end' => $c['end'], 'saved_at' => date('g:i:s A')]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
    }
    exit;
}

// ── CSV Export (same order as the Excel CASHFLOW sheet) ───
if (isset($_GET['export_csv'])) {
    $s = $pdo->prepare("SELECT * FROM h_cashflow WHERE store_name='H' AND cf_year=? AND cf_month=? LIMIT 1");
    $s->execute([$fYear,$fMonth]);
    $row = $s->fetch() ?: null;
    $cv    = fn($k) => $row ? number_format((float)($row[$k] ?? 0),2,'.','') : '0.00';
    $cvNeg = fn($k) => $row ? '('.number_format(abs((float)($row[$k] ?? 0)),2,'.','').')' : '(0.00)';
    $closingRef = pullBankStatementClosingBalance($pdo, 'H', $lastDay, $firstDay)['value'];
    $withdrawalRows = getWithdrawalRows($pdo, $fYear, $fMonth);
    $cashEndCsv = $row ? (float)$row['cash_end'] : 0;

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="h_cashflow_'.date('Y_m',mktime(0,0,0,$fMonth,1,$fYear)).'.csv"');
    $out = fopen('php://output','w');
    fputcsv($out,['CASHFLOW STATEMENT']);
    fputcsv($out,[$BUSINESS_NAME]);
    fputcsv($out,['']);
    fputcsv($out,['For the month Ending','',$displayDate]);
    fputcsv($out,['Cash at Beginning of Month','',$cv('cash_beg')]);
    fputcsv($out,['PULL OUT ROI','',$cv('pull_out_roi')]);
    fputcsv($out,['']);
    fputcsv($out,['Operations']);
    fputcsv($out,['Customers Collections','',$cv('sales')]);
    fputcsv($out,['Other Operation Sales','',$cv('other_op_sales')]);
    fputcsv($out,['Cash paid for']);
    fputcsv($out,['','Inventory Purchases (Actual Expenses)',$cvNeg('inv_purchases')]);
    fputcsv($out,['','General operating and administrative expenses',$cvNeg('expenses')]);
    fputcsv($out,['Net Cash Flow from Operations(PROFIT)','',$cv('net_cf_operations')]);
    fputcsv($out,['']);
    fputcsv($out,['Investing Activities']);
    fputcsv($out,['Cash receipts from']);
    fputcsv($out,['','Sales of investing property & equipment',$cv('inv_sales_ppe')]);
    fputcsv($out,['','Fees Income',$cv('fees_income')]);
    fputcsv($out,['Cash paid for']);
    fputcsv($out,['','Purchase of property & equipment',$cvNeg('ppe_purchase')]);
    fputcsv($out,['','Other investing payments',$cvNeg('other_inv_paid')]);
    fputcsv($out,['Net Cash Flow from Investing Activities','',$cv('net_cf_investing')]);
    fputcsv($out,['']);
    fputcsv($out,['Financing Activities']);
    fputcsv($out,['Cash receipts from']);
    fputcsv($out,['','Add Back Depreciation',$cv('depreciation')]);
    fputcsv($out,['','Other financing receipts',$cv('other_fin_receipts')]);
    fputcsv($out,['Cash paid for']);
    foreach ($withdrawalRows as $wr) {
        fputcsv($out, ['', $wr['item_name'], '('.number_format(abs((float)$wr['amount']),2,'.','').')']);
    }
    fputcsv($out,['Net Cash Flow from Financing Activities','',$cv('net_cf_financing')]);
    fputcsv($out,['']);
    fputcsv($out,['Net Increase in Cash','',$cv('net_increase_cash')]);
    fputcsv($out,['']);
    fputcsv($out,['Cash at End of Month','',$cv('cash_end')]);
    fputcsv($out,['Closing Balance (Bank Statement)','', $closingRef !== null ? number_format($closingRef,2,'.','') : 'n/a']);
    fputcsv($out,['(Short) Over','', $closingRef !== null ? number_format($closingRef - $cashEndCsv,2,'.','') : 'n/a']);
    fclose($out);
    exit;
}

// ── Load saved data ───────────────────────────────────────
$s = $pdo->prepare("SELECT * FROM h_cashflow WHERE store_name='H' AND cf_year=? AND cf_month=? LIMIT 1");
$s->execute([$fYear,$fMonth]);
$saved = $s->fetch() ?: null;

// Cash at Beginning of Month — always re-pulled live from the Bank
// Statement's Opening Balance for this month (falls back to the last
// saved value if no Bank Statement entry exists for this period yet).
$cashBegRef = pullBankStatementOpeningBalance($pdo, 'H', $firstDay);
$cashBeg    = $cashBegRef !== null ? $cashBegRef : (float)($saved['cash_beg'] ?? 0);
$sv = fn($k) => (float)($saved[$k] ?? 0);

// Manual fields: use the saved value if this month was saved before;
// otherwise pre-fill with a live suggestion so the field isn't empty.
$pullOutRoi   = $sv('pull_out_roi');
$sales        = $saved ? $sv('sales')                : suggestCollections($pdo, $fYear, $fMonth);
$otherOpSales = $sv('other_op_sales');
$invPurc      = abs($saved ? $sv('inv_purchases')    : suggestInventoryPurchases($pdo, $fYear, $fMonth));
$expenses     = abs($saved ? $sv('expenses')         : suggestAdminExpenses($pdo, $fYear, $fMonth));
$invSalesPpe  = $sv('inv_sales_ppe');
$feesIncome   = $sv('fees_income');
$ppePurchase  = abs($sv('ppe_purchase'));
$otherInvPaid = abs($sv('other_inv_paid'));
[$depSuggest, $depDebug] = pullExpenseColumnTotal($pdo, $fYear, $fMonth, 'depreciation');
$depreciation = $saved ? $sv('depreciation') : $depSuggest;
$otherFinRcpt = $sv('other_fin_receipts');

$withdrawalRows  = getWithdrawalRows($pdo, $fYear, $fMonth);
$withdrawalTotal = array_sum(array_map(fn($r) => abs((float)$r['amount']), $withdrawalRows));
if (empty($withdrawalRows)) $withdrawalRows = [['item_name' => '', 'amount' => 0]];

// Closing Balance cross-check — pulled live from the Bank Statement
// page for this month. Falls back to the latest Bank Statement entry
// saved anywhere within the month if none is dated on the last day.
$closingBalanceLookup  = pullBankStatementClosingBalance($pdo, 'H', $lastDay, $firstDay);
$closingBalanceRef     = $closingBalanceLookup['value'];
$closingBalanceRefDate = $closingBalanceLookup['date'];

$calc = cfCompute($cashBeg, [
    'pull_out_roi' => $pullOutRoi, 'sales' => $sales, 'other_op_sales' => $otherOpSales,
    'inv_purchases' => $invPurc, 'expenses' => $expenses, 'inv_sales_ppe' => $invSalesPpe,
    'fees_income' => $feesIncome, 'ppe_purchase' => $ppePurchase, 'other_inv_paid' => $otherInvPaid,
    'depreciation' => $depreciation, 'other_fin_receipts' => $otherFinRcpt,
], $withdrawalTotal, $closingBalanceRef);

$fmt = fn($n) => number_format((float)$n, 2);

$pageTitle  = 'Cashflow';
$activePage = 'h_cashflow';
include '../layout.php';
?>
<?php
// Inline SVG icons
$ico = [
  'save'  => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><path d="M17 21v-8H7v8M7 3v5h8"/></svg>',
  'down'  => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3"/></svg>',
  'cal'   => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>',
  'plus'  => '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg>',
  'x'     => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>',
  'link'  => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M9 14 4 9l5-5"/><path d="M4 9h10a6 6 0 0 1 6 6v5"/></svg>',
];
// One statement line: label on the left, amount input on the right.
function cfLine(string $id, string $label, float $val, array $o = []): void {
    $cls = 'cf-input' . (!empty($o['deduct']) ? ' deduction' : '') . (!empty($o['readonly']) ? ' ref-field' : '');
    $shown = (!empty($o['readonly']) || abs($val) > 0.004) ? number_format($val, 2, '.', '') : '';
    echo '<div class="cf-row' . (!empty($o['indent']) ? ' indent' : '') . '">';
    echo '<label class="cf-label' . (!empty($o['bold']) ? ' bold' : '') . '" for="' . $id . '">' . $label . ($o['badge'] ?? '') . '</label>';
    echo '<div class="cf-amt">' . (!empty($o['deduct']) ? '<span class="cf-sign">−</span>' : '') .
         '<input type="number" step="0.01" class="' . $cls . '" id="' . $id . '" value="' . $shown . '" placeholder="0.00"' .
         (!empty($o['readonly']) ? ' readonly tabindex="-1"' : '') . '></div></div>';
}
function cfTotal(string $id, string $label, float $val, string $fmtd): void {
    echo '<div class="cf-total"><div class="cf-total-label">' . $label . '</div><div class="cf-total-val ' . ($val < -0.004 ? 'neg' : '') . '" id="' . $id . '">' . $fmtd . '</div></div>';
}
$suggest = !$saved ? '<span class="auto-badge suggest">Suggested — edit as needed</span>' : '';
?>
<style>
/* ═══ H Cashflow — redesigned (scoped to .cf-*) ═══ */
.cf-page { --navy:#1e3060; --navy2:#0f2045; --ops:#2f4fd8; --inv:#0e8a8a; --fin:#7c3aed; --neg:#c0392b; --pos:#0f7b5c; }

.cf-header-card { position:relative; overflow:hidden; background:linear-gradient(135deg,var(--navy),var(--navy2)); border-radius:14px; padding:22px 28px; margin-bottom:18px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:16px; box-shadow:0 6px 20px rgba(15,32,69,.18); }
.cf-header-card::after { content:''; position:absolute; right:-60px; top:-80px; width:260px; height:260px; border-radius:50%; background:radial-gradient(circle,rgba(255,255,255,.10),transparent 70%); pointer-events:none; }
.cf-header-card .eyebrow { font-family:var(--font-m); font-size:.6rem; text-transform:uppercase; letter-spacing:.16em; color:rgba(255,255,255,.5); margin-bottom:6px; }
.cf-header-card .title { font-size:1.45rem; font-weight:800; color:#fff; letter-spacing:-.025em; line-height:1.1; }
.cf-header-card .subtitle { font-family:var(--font-m); font-size:.68rem; color:rgba(255,255,255,.58); margin-top:8px; }
.cf-chip { display:inline-flex; align-items:center; gap:6px; padding:6px 12px; border-radius:999px; background:rgba(255,255,255,.12); border:1px solid rgba(255,255,255,.14); color:#fff; font-family:var(--font-m); font-size:.66rem; font-weight:600; position:relative; z-index:1; }
.cf-chip svg { width:12px; height:12px; }

.cf-controls { display:flex; gap:12px; align-items:center; justify-content:space-between; flex-wrap:wrap; background:var(--surface); border:1px solid var(--border); border-radius:12px; padding:12px 16px; margin-bottom:20px; box-shadow:0 1px 3px rgba(0,0,0,.04); }
.cf-controls form { display:flex; gap:10px; align-items:center; flex-wrap:wrap; }
.cf-select { padding:8px 12px; border:1px solid var(--border2); border-radius:8px; background:#fff; font-family:var(--font-m); font-size:.8rem; color:var(--text); outline:none; }
.cf-select:focus { border-color:var(--pos); box-shadow:0 0 0 3px rgba(15,123,92,.12); }
.cf-btn { display:inline-flex; align-items:center; gap:7px; padding:9px 16px; border-radius:8px; font-family:var(--font-m); font-size:.76rem; font-weight:700; cursor:pointer; text-decoration:none; border:1px solid var(--border2); background:#fff; color:var(--text); transition:all .15s; }
.cf-btn svg { width:14px; height:14px; }
.cf-btn:hover { background:var(--surf2); border-color:#aab1bb; }

/* Auto-save indicator */
.cf-autosave { display:inline-flex; align-items:center; gap:8px; font-family:var(--font-m); font-size:.72rem; font-weight:600; color:var(--subtext); padding:7px 12px; border-radius:999px; background:var(--surf2); border:1px solid var(--border); }
.cf-autosave .dot { width:8px; height:8px; border-radius:50%; background:#9ca3af; }
.cf-autosave.saved   { color:#047857; background:#ecfdf5; border-color:#a7f3d0; } .cf-autosave.saved .dot { background:#10b981; }
.cf-autosave.saving  { color:#1d4ed8; background:#eff6ff; border-color:#bfdbfe; } .cf-autosave.saving .dot { background:#3b82f6; animation:cfPulse 1s infinite; }
.cf-autosave.dirty   { color:#92660a; background:#fffbeb; border-color:#fde68a; } .cf-autosave.dirty .dot { background:#f59e0b; }
.cf-autosave.error   { color:#b91c1c; background:#fef2f2; border-color:#fecaca; } .cf-autosave.error .dot { background:#ef4444; }
@keyframes cfPulse { 50% { opacity:.3; } }

.cf-notice { display:flex; gap:10px; align-items:flex-start; background:#f0fdf4; border:1px solid #bbf7d0; color:#166534; padding:11px 16px; border-radius:10px; margin-bottom:18px; font-size:.78rem; line-height:1.5; }

/* Two columns: statement + sticky position panel */
.cf-layout { display:grid; grid-template-columns:minmax(0,1fr) 360px; gap:20px; align-items:start; }
.cf-aside { position:sticky; top:72px; display:flex; flex-direction:column; gap:18px; }

/* Statement card */
.cf-card { background:var(--surface); border:1px solid var(--border); border-radius:14px; box-shadow:0 1px 3px rgba(0,0,0,.04),0 6px 20px rgba(0,0,0,.05); overflow:hidden; }
.cf-title-row { background:linear-gradient(135deg,var(--navy),var(--navy2)); padding:16px 28px; text-align:center; }
.cf-main-title { font-size:1rem; font-weight:800; color:#fff; letter-spacing:.05em; text-transform:uppercase; font-family:var(--font-m); }
.cf-business-name { font-size:.74rem; font-weight:600; color:rgba(255,255,255,.7); margin-top:3px; letter-spacing:.04em; }

.cf-row { display:flex; align-items:center; gap:14px; padding:0 28px; border-bottom:1px solid var(--surf3); min-height:50px; transition:background .1s; }
.cf-row:hover { background:#fafbfc; }
.cf-row.indent { padding-left:52px; }
.cf-label { flex:1; font-size:.84rem; color:var(--text); font-weight:500; line-height:1.35; padding:8px 0; cursor:pointer; }
.cf-label.bold { font-weight:700; }
.cf-amt { display:flex; align-items:center; gap:6px; }
.cf-sign { font-family:var(--font-m); font-size:.9rem; font-weight:700; color:var(--neg); width:12px; text-align:center; }
.cf-input { width:170px; padding:8px 12px; text-align:right; font-family:var(--font-m); font-size:.86rem; font-weight:600; font-variant-numeric:tabular-nums; color:var(--text); background:#fff; border:1px solid var(--border2); border-radius:8px; outline:none; transition:border-color .15s, box-shadow .15s; }
.cf-input::placeholder { color:#b3b9c3; font-weight:400; }
.cf-input:focus { border-color:var(--c, var(--pos)); box-shadow:0 0 0 3px color-mix(in srgb,var(--c, var(--pos)) 16%,transparent); }
.cf-input.deduction { color:var(--neg); }
.cf-input.ref-field { background:#ecfeff; color:#0e7490; font-weight:700; cursor:default; border-color:rgba(14,116,144,.2); }
.cf-static { display:inline-block; min-width:170px; text-align:right; padding:8px 12px; font-family:var(--font-m); font-weight:700; font-size:.86rem; color:var(--subtext2); }
input[type=number] { appearance:textfield; -moz-appearance:textfield; }
input[type=number]::-webkit-outer-spin-button, input[type=number]::-webkit-inner-spin-button { -webkit-appearance:none; margin:0; }

.auto-badge { display:inline-flex; align-items:center; gap:4px; font-family:var(--font-m); font-size:.58rem; font-weight:600; margin-left:8px; padding:2px 8px; border-radius:999px; white-space:nowrap; vertical-align:middle; }
.auto-badge svg { width:9px; height:9px; }
.auto-badge.ref { color:#0e7490; background:rgba(14,116,144,.08); border:1px solid rgba(14,116,144,.15); }
.auto-badge.suggest { color:#92660a; background:rgba(217,119,6,.08); border:1px solid rgba(217,119,6,.2); }

/* Section bands (Operations / Investing / Financing) */
.cf-sec { --c:var(--ops); }
.cf-sec.inv { --c:var(--inv); } .cf-sec.fin { --c:var(--fin); }
.cf-section-header { display:flex; align-items:center; gap:10px; background:var(--c); color:#fff; padding:10px 28px; font-family:var(--font-m); font-size:.74rem; font-weight:800; text-transform:uppercase; letter-spacing:.1em; }
.cf-section-label { padding:12px 28px 4px 28px; font-family:var(--font-m); font-size:.62rem; font-weight:700; text-transform:uppercase; letter-spacing:.12em; color:var(--subtext); background:linear-gradient(#fff,#fff); }
.cf-section-label.paid::before, .cf-section-label.rcpt::before { display:inline-block; margin-right:6px; font-weight:800; }
.cf-section-label.rcpt::before { content:'+'; color:var(--pos); }
.cf-section-label.paid::before { content:'−'; color:var(--neg); }

.cf-total { display:flex; align-items:center; padding:13px 28px; border-top:2px solid color-mix(in srgb,var(--c, var(--navy)) 45%,#fff); background:color-mix(in srgb,var(--c, var(--navy)) 7%,#fff); }
.cf-total-label { flex:1; font-size:.86rem; font-weight:800; font-style:italic; color:var(--navy); }
.cf-total-val { font-family:var(--font-m); font-size:1.05rem; font-weight:800; min-width:170px; text-align:right; padding-right:18px; font-variant-numeric:tabular-nums; color:var(--text); }
.cf-total-val.neg, .cf-sum-val.neg { color:var(--neg); }

/* Withdrawals list */
.cf-wd-wrap { padding:6px 28px 16px 52px; }
.cf-wd-table { width:100%; border-collapse:collapse; table-layout:fixed; border:1px solid var(--border); border-radius:10px; overflow:hidden; }
.cf-wd-table th { padding:8px 12px; font-family:var(--font-m); font-size:.6rem; font-weight:700; text-transform:uppercase; letter-spacing:.1em; text-align:left; color:var(--subtext); background:var(--surf2); border-bottom:1px solid var(--border); }
.cf-wd-table th.c-amt, .cf-wd-table td.c-amt { width:190px; }
.cf-wd-table th.c-act, .cf-wd-table td.c-act { width:48px; text-align:center; }
.cf-wd-table td { padding:4px 8px; border-bottom:1px solid var(--surf3); vertical-align:middle; }
.cf-wd-inp { width:100%; border:1px solid transparent; background:transparent; border-radius:7px; font-family:var(--font-h); font-size:.84rem; color:var(--text); outline:none; padding:8px 8px; transition:all .12s; }
.cf-wd-inp.num { text-align:right; font-family:var(--font-m); font-weight:600; color:var(--neg); font-variant-numeric:tabular-nums; }
.cf-wd-inp::placeholder { color:#b3b9c3; font-weight:400; }
.cf-wd-table tbody tr:hover .cf-wd-inp { background:#f6f7f9; }
.cf-wd-inp:focus, .cf-wd-table tbody tr:hover .cf-wd-inp:focus { background:#fff; border-color:var(--fin); box-shadow:0 0 0 3px rgba(124,58,237,.14); }
.cf-wd-table tfoot td { padding:10px 12px; background:color-mix(in srgb,var(--fin) 7%,#fff); font-family:var(--font-m); font-weight:800; font-size:.86rem; color:var(--navy); border:none; }
.cf-wd-table tfoot td.total-label { text-align:right; font-size:.66rem; letter-spacing:.12em; text-transform:uppercase; color:var(--subtext2); }
.cf-wd-table tfoot td.total-val { text-align:right; padding-right:16px; color:var(--neg); }
.btn-add-row { display:inline-flex; align-items:center; gap:6px; margin-top:10px; padding:7px 13px; background:#fff; color:var(--fin); border:1px dashed color-mix(in srgb,var(--fin) 55%,#fff); border-radius:8px; font-family:var(--font-m); font-size:.7rem; font-weight:700; cursor:pointer; transition:all .15s; }
.btn-add-row:hover { background:color-mix(in srgb,var(--fin) 8%,#fff); border-style:solid; }
.btn-del-row { display:inline-grid; place-items:center; width:28px; height:28px; border-radius:7px; background:transparent; border:none; color:#b3b9c3; cursor:pointer; transition:all .12s; }
.btn-del-row svg { width:14px; height:14px; }
.btn-del-row:hover { background:#fee2e2; color:#b91c1c; }

/* Result block (bottom of the statement, as in the Excel) */
.cf-sum-row { display:flex; align-items:center; padding:12px 28px; border-bottom:1px solid var(--surf3); gap:12px; }
.cf-sum-row.highlight { background:#dbeafe; border-top:2px solid #93c5fd; }
.cf-sum-label { flex:1; font-size:.85rem; font-weight:700; color:var(--text); }
.cf-sum-val { font-family:var(--font-m); font-size:.98rem; font-weight:800; min-width:170px; text-align:right; padding-right:18px; font-variant-numeric:tabular-nums; }

/* Sticky position panel */
.cf-pos { background:var(--surface); border:1px solid var(--border); border-radius:14px; box-shadow:0 1px 3px rgba(0,0,0,.04),0 8px 24px rgba(0,0,0,.06); overflow:hidden; }
.cf-pos-title { padding:13px 20px; font-family:var(--font-m); font-size:.66rem; font-weight:800; letter-spacing:.12em; text-transform:uppercase; color:var(--subtext2); border-bottom:1px solid var(--border); background:var(--surf2); }
.cf-hero { margin:14px; padding:16px 18px; border-radius:12px; color:#fff; background:linear-gradient(135deg,var(--navy),var(--navy2)); box-shadow:0 6px 16px rgba(15,32,69,.22); }
.cf-hero .l { font-family:var(--font-m); font-size:.6rem; font-weight:700; letter-spacing:.14em; text-transform:uppercase; color:rgba(255,255,255,.6); }
.cf-hero .v { font-family:var(--font-m); font-size:1.7rem; font-weight:800; letter-spacing:-.02em; margin-top:4px; font-variant-numeric:tabular-nums; }
.cf-formula { padding:2px 20px 8px; }
.cf-f-row { display:flex; justify-content:space-between; align-items:center; padding:7px 0; font-size:.8rem; color:var(--subtext2); border-bottom:1px dashed var(--surf3); }
.cf-f-row:last-child { border-bottom:none; }
.cf-f-row .lbl { display:flex; align-items:center; gap:9px; }
.cf-f-row .dot { width:9px; height:9px; border-radius:3px; }
.cf-f-row .val { font-family:var(--font-m); font-weight:700; color:var(--text); font-variant-numeric:tabular-nums; }
.cf-f-row .val.neg { color:var(--neg); }
.cf-recon { margin:6px 14px 14px; padding:14px 16px; border-radius:12px; background:#f1f5f9; border:1px solid var(--border); transition:all .2s; }
.cf-recon .r { display:flex; justify-content:space-between; align-items:baseline; font-size:.78rem; color:var(--subtext2); padding:3px 0; }
.cf-recon .r b { font-family:var(--font-m); color:var(--text); font-variant-numeric:tabular-nums; }
.cf-recon .so { margin-top:8px; padding-top:10px; border-top:1px solid rgba(0,0,0,.08); display:flex; justify-content:space-between; align-items:center; }
.cf-recon .so .l { font-family:var(--font-m); font-size:.62rem; font-weight:700; letter-spacing:.12em; text-transform:uppercase; color:var(--subtext2); }
.cf-recon .so .v { font-family:var(--font-m); font-size:1.2rem; font-weight:800; font-variant-numeric:tabular-nums; }
.cf-badge { display:inline-block; margin-left:8px; padding:2px 9px; border-radius:999px; font-family:var(--font-m); font-size:.6rem; font-weight:800; letter-spacing:.06em; text-transform:uppercase; background:#e5e7eb; color:#4b5563; vertical-align:middle; }
.cf-recon.ok    { background:#ecfdf5; border-color:#a7f3d0; } .cf-recon.ok .v { color:#047857; } .cf-recon.ok .cf-badge { background:#a7f3d0; color:#065f46; }
.cf-recon.short { background:#fff1f2; border-color:#fecdd3; } .cf-recon.short .v { color:#be123c; } .cf-recon.short .cf-badge { background:#fecdd3; color:#9f1239; }
.cf-recon.over  { background:#fffbeb; border-color:#fde68a; } .cf-recon.over .v { color:#b45309; } .cf-recon.over .cf-badge { background:#fde68a; color:#92400e; }

.toast { position:fixed; top:68px; right:22px; z-index:9999; max-width:320px; animation:fadeSlideDown .3s ease; }

@media (max-width:1100px) { .cf-layout { grid-template-columns:1fr; } .cf-aside { position:static; } }
@media (max-width:640px) {
  .cf-header-card { padding:18px; }
  .cf-row, .cf-row.indent { padding:8px 16px; flex-wrap:wrap; }
  .cf-input { width:140px; } .cf-static { min-width:0; }
  .cf-section-header, .cf-section-label, .cf-total, .cf-sum-row { padding-left:16px; padding-right:16px; }
  .cf-wd-wrap { padding:6px 12px 14px; }
  .cf-wd-table th.c-amt, .cf-wd-table td.c-amt { width:120px; }
  .cf-total-val, .cf-sum-val { min-width:0; }
}
</style>

<div class="cf-page">

<!-- Header -->
<div class="cf-header-card">
  <div style="position:relative;z-index:1">
    <div class="eyebrow">H Branch · Finance</div>
    <div class="title">Cashflow Statement</div>
    <div class="subtitle">Follows the branch cashflow worksheet · totals calculate automatically · changes save by themselves</div>
  </div>
  <span class="cf-chip"><?= $ico['cal'] ?> <?= $months[$fMonth-1] ?> <?= $fYear ?></span>
</div>

<!-- Controls -->
<div class="cf-controls">
  <form method="GET" id="periodForm">
    <select name="month" class="cf-select" onchange="switchPeriod()">
      <?php for($m=1;$m<=12;$m++): ?>
      <option value="<?=$m?>" <?=$fMonth==$m?'selected':''?>><?= $months[$m-1] ?></option>
      <?php endfor; ?>
    </select>
    <select name="year" class="cf-select" onchange="switchPeriod()">
      <?php for($y=date('Y')-5;$y<=date('Y')+10;$y++): ?>
      <option value="<?=$y?>" <?=$fYear==$y?'selected':''?>><?=$y?></option>
      <?php endfor; ?>
    </select>
    <button type="button" class="cf-btn" onclick="saveNow()"><?= $ico['save'] ?> Save now</button>
    <a href="h_cashflow.php?export_csv=1&month=<?=$fMonth?>&year=<?=$fYear?>" class="cf-btn"><?= $ico['down'] ?> Download CSV</a>
  </form>
  <span id="saveStatus" class="cf-autosave <?= $saved ? 'saved' : '' ?>"><span class="dot"></span><span id="saveStatusText"><?= $saved ? 'All changes saved' : 'Auto-save on' ?></span></span>
</div>

<?php if (!$saved): ?>
<div class="cf-notice">
  <span>✓</span>
  <span>New month — Customers Collections, Inventory Purchases, General Admin Expenses and Add Back Depreciation are pre-filled with live suggestions from Summary Report / Expenses. Edit anything and it saves automatically.</span>
</div>
<?php endif; ?>

<div class="cf-layout">

<!-- ═════ Statement (same order as the Excel CASHFLOW sheet) ═════ -->
<div class="cf-main">
<div class="cf-card" id="cfCard">

  <div class="cf-title-row">
    <div class="cf-main-title">Cashflow Statement</div>
    <div class="cf-business-name"><?= htmlspecialchars($BUSINESS_NAME) ?></div>
  </div>

  <div class="cf-row">
    <div class="cf-label" style="cursor:default">For the month Ending</div>
    <div class="cf-amt"><span class="cf-static"><?= $displayDate ?></span></div>
  </div>

  <?php cfLine('cash_beg', 'Cash at Beginning of Month', (float)$cashBeg, ['readonly'=>1,
      'badge'=>'<span class="auto-badge ref">'.$ico['link'].' Bank Statement opening, '.date('M j, Y', strtotime($firstDay)).'</span>']); ?>
  <?php cfLine('pull_out_roi', 'Pull Out ROI', $pullOutRoi, ['deduct'=>1]); ?>

  <!-- OPERATIONS -->
  <div class="cf-sec ops">
    <div class="cf-section-header">Operations</div>
    <div class="cf-section-label rcpt">Cash receipts</div>
    <?php cfLine('sales', 'Customers Collections', $sales, ['bold'=>1, 'badge'=>$suggest]); ?>
    <?php cfLine('other_op_sales', 'Other Operation Sales', $otherOpSales, ['bold'=>1]); ?>
    <div class="cf-section-label paid">Cash paid for</div>
    <?php cfLine('inv_purchases', 'Inventory Purchases (Actual Expenses)', $invPurc, ['deduct'=>1,'indent'=>1,'badge'=>$suggest]); ?>
    <?php cfLine('expenses', 'General operating and administrative expenses', $expenses, ['deduct'=>1,'indent'=>1,'badge'=>$suggest]); ?>
    <?php cfTotal('tot_net_cf_operations', 'Net Cash Flow from Operations (PROFIT)', $calc['ops'], $fmt($calc['ops'])); ?>
  </div>

  <!-- INVESTING -->
  <div class="cf-sec inv">
    <div class="cf-section-header">Investing Activities</div>
    <div class="cf-section-label rcpt">Cash receipts from</div>
    <?php cfLine('inv_sales_ppe', 'Sales of investing property &amp; equipment', $invSalesPpe, ['indent'=>1]); ?>
    <?php cfLine('fees_income', 'Fees Income', $feesIncome, ['indent'=>1]); ?>
    <div class="cf-section-label paid">Cash paid for</div>
    <?php cfLine('ppe_purchase', 'Purchase of property &amp; equipment', $ppePurchase, ['deduct'=>1,'indent'=>1]); ?>
    <?php cfLine('other_inv_paid', 'Other investing payments', $otherInvPaid, ['deduct'=>1,'indent'=>1]); ?>
    <?php cfTotal('tot_net_cf_investing', 'Net Cash Flow from Investing Activities', $calc['inv'], $fmt($calc['inv'])); ?>
  </div>

  <!-- FINANCING -->
  <div class="cf-sec fin">
    <div class="cf-section-header">Financing Activities</div>
    <div class="cf-section-label rcpt">Cash receipts from</div>
    <?php cfLine('depreciation', 'Add Back Depreciation', $depreciation, ['indent'=>1,'badge'=>$suggest]); ?>
    <?php cfLine('other_fin_receipts', 'Other financing receipts', $otherFinRcpt, ['indent'=>1]); ?>
    <div class="cf-section-label paid">Cash paid for — Management Withdrawals</div>
    <div class="cf-wd-wrap">
      <table class="cf-wd-table" id="wd-table">
        <thead><tr><th>What is paid for</th><th class="c-amt" style="text-align:right">Amount</th><th class="c-act"></th></tr></thead>
        <tbody id="wd-body">
          <?php foreach ($withdrawalRows as $wr): ?>
          <tr class="wd-row-tr">
            <td><input class="cf-wd-inp txt" type="text" placeholder="e.g. Management Withdrawal" value="<?= htmlspecialchars($wr['item_name'] ?? '') ?>"></td>
            <td class="c-amt"><input class="cf-wd-inp num" type="number" step="0.01" placeholder="0.00" value="<?= abs((float)$wr['amount']) > 0.004 ? number_format(abs((float)$wr['amount']), 2, '.', '') : '' ?>"></td>
            <td class="c-act"><button class="btn-del-row" type="button" title="Remove row" onclick="delWdRow(this)"><?= $ico['x'] ?></button></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
        <tfoot><tr><td class="total-label">Total</td><td class="total-val c-amt" id="wd-total"><?= number_format($withdrawalTotal, 2) ?></td><td></td></tr></tfoot>
      </table>
      <button class="btn-add-row" type="button" onclick="addWdRow()"><?= $ico['plus'] ?> Add Row</button>
    </div>
    <?php cfTotal('tot_net_cf_financing', 'Net Cash Flow from Financing Activities', $calc['fin'], $fmt($calc['fin'])); ?>
  </div>

  <!-- RESULT -->
  <div class="cf-sum-row highlight">
    <div class="cf-sum-label">Net Increase in Cash</div>
    <div class="cf-sum-val <?= $calc['net'] < -0.004 ? 'neg' : '' ?>" id="sum_net_increase"><?= $fmt($calc['net']) ?></div>
  </div>
  <div class="cf-sum-row">
    <div class="cf-sum-label">Cash at End of Month</div>
    <div class="cf-sum-val <?= $calc['end'] < -0.004 ? 'neg' : '' ?>" id="sum_cash_end"><?= $fmt($calc['end']) ?></div>
  </div>
  <div class="cf-sum-row">
    <div class="cf-sum-label">Closing Balance
      <span class="auto-badge ref"><?= $ico['link'] ?>
        <?= $closingBalanceRefDate !== null
              ? 'Bank Statement, ' . date('M j, Y', strtotime($closingBalanceRefDate))
              : 'No Bank Statement saved for ' . date('F Y', strtotime($lastDay)) . ' yet' ?>
      </span>
    </div>
    <div class="cf-sum-val" id="sum_closing_ref"><?= $closingBalanceRef !== null ? $fmt($closingBalanceRef) : '—' ?></div>
  </div>
  <div class="cf-sum-row" style="border-bottom:none">
    <div class="cf-sum-label">(Short) Over</div>
    <div class="cf-sum-val <?= ($calc['short_over'] ?? 0) < -0.004 ? 'neg' : '' ?>" id="sum_short_over"><?= $calc['short_over'] !== null ? $fmt($calc['short_over']) : '—' ?></div>
  </div>

</div>
</div>

<!-- ═════ Sticky cash position ═════ -->
<aside class="cf-aside">
  <div class="cf-pos">
    <div class="cf-pos-title">Cash Position · <?= $months[$fMonth-1] ?></div>
    <div class="cf-hero"><div class="l">Cash at End of Month</div><div class="v" id="a_end"><?= $fmt($calc['end']) ?></div></div>
    <div class="cf-formula">
      <div class="cf-f-row"><span class="lbl"><span class="dot" style="background:#0e7490"></span>Cash at Beginning</span><span class="val" id="a_beg"><?= $fmt($cashBeg) ?></span></div>
      <div class="cf-f-row"><span class="lbl"><span class="dot" style="background:var(--ops)"></span>+ Operations</span><span class="val <?= $calc['ops']<0?'neg':'' ?>" id="a_ops"><?= $fmt($calc['ops']) ?></span></div>
      <div class="cf-f-row"><span class="lbl"><span class="dot" style="background:var(--inv)"></span>+ Investing</span><span class="val <?= $calc['inv']<0?'neg':'' ?>" id="a_inv"><?= $fmt($calc['inv']) ?></span></div>
      <div class="cf-f-row"><span class="lbl"><span class="dot" style="background:var(--fin)"></span>+ Financing</span><span class="val <?= $calc['fin']<0?'neg':'' ?>" id="a_fin"><?= $fmt($calc['fin']) ?></span></div>
      <div class="cf-f-row"><span class="lbl"><span class="dot" style="background:var(--neg)"></span>− Pull Out ROI</span><span class="val" id="a_roi"><?= $fmt($pullOutRoi) ?></span></div>
    </div>
    <?php
      $so = $calc['short_over']; $cls = $so === null ? '' : (abs($so) < 0.005 ? 'ok' : ($so < 0 ? 'short' : 'over'));
      $bt  = $so === null ? 'No bank data' : (abs($so) < 0.005 ? 'Balanced' : ($so < 0 ? 'Short' : 'Over'));
    ?>
    <div class="cf-recon <?= $cls ?>" id="a_recon">
      <div class="r"><span>Closing Balance (bank)</span><b id="a_closing"><?= $closingBalanceRef !== null ? $fmt($closingBalanceRef) : '—' ?></b></div>
      <div class="r"><span>Cash at End of Month</span><b id="a_end2"><?= $fmt($calc['end']) ?></b></div>
      <div class="so"><span class="l">(Short) Over<span class="cf-badge" id="a_badge"><?= $bt ?></span></span><span class="v" id="a_short"><?= $so !== null ? $fmt($so) : '—' ?></span></div>
    </div>
  </div>
</aside>

</div><!-- /.cf-layout -->
</div><!-- /.cf-page -->

<script>
const PERIOD_QS   = 'month=<?= $fMonth ?>&year=<?= $fYear ?>';
const CLOSING_REF = <?= $closingBalanceRef !== null ? json_encode((float)$closingBalanceRef) : 'null' ?>;
const DEL_ICON    = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>';
const FIELDS = ['cash_beg','pull_out_roi','sales','other_op_sales','inv_purchases','expenses',
                'inv_sales_ppe','fees_income','ppe_purchase','other_inv_paid','depreciation','other_fin_receipts'];

function gv(id) { return parseFloat(document.getElementById(id)?.value) || 0; }
function fmt(n) { return (Math.round((n + Number.EPSILON) * 100) / 100).toLocaleString('en-US', {minimumFractionDigits:2, maximumFractionDigits:2}); }
function setEl(id, val, signed) {
  const el = document.getElementById(id); if (!el) return;
  el.textContent = fmt(val);
  if (signed) el.classList.toggle('neg', val < -0.004);
}

// ── Management Withdrawals rows ────────────────────────────
function addWdRow() {
  const tr = document.createElement('tr');
  tr.className = 'wd-row-tr';
  tr.innerHTML = `
    <td><input class="cf-wd-inp txt" type="text" placeholder="e.g. Management Withdrawal"></td>
    <td class="c-amt"><input class="cf-wd-inp num" type="number" step="0.01" placeholder="0.00"></td>
    <td class="c-act"><button class="btn-del-row" type="button" title="Remove row" onclick="delWdRow(this)">${DEL_ICON}</button></td>`;
  document.getElementById('wd-body').appendChild(tr);
  tr.querySelector('input').focus();
  changed();
}
function delWdRow(btn) { btn.closest('tr').remove(); changed(); }
function wdRows() {
  return [...document.querySelectorAll('#wd-body tr.wd-row-tr')].map(tr => {
    const i = tr.querySelectorAll('input');
    return { name: i[0]?.value || '', amount: Math.abs(parseFloat(i[1]?.value) || 0) };
  });
}
function wdTotal() { return wdRows().reduce((a, r) => a + r.amount, 0); }

// ── Excel formulas (CASHFLOW sheet) ────────────────────────
function recalc() {
  const beg = gv('cash_beg'), roi = gv('pull_out_roi');
  const ops = gv('sales') + gv('other_op_sales') - Math.abs(gv('inv_purchases')) - Math.abs(gv('expenses'));
  const inv = gv('inv_sales_ppe') + gv('fees_income') - Math.abs(gv('ppe_purchase')) - Math.abs(gv('other_inv_paid'));
  const wd  = wdTotal();
  const fin = gv('depreciation') + gv('other_fin_receipts') - wd;
  const end = beg + ops + inv + fin - roi;
  const net = end - beg;

  document.getElementById('wd-total').textContent = fmt(wd);
  setEl('tot_net_cf_operations', ops, true);
  setEl('tot_net_cf_investing',  inv, true);
  setEl('tot_net_cf_financing',  fin, true);
  setEl('sum_net_increase', net, true);
  setEl('sum_cash_end', end, true);

  // Sticky panel
  setEl('a_end', end); setEl('a_end2', end); setEl('a_beg', beg);
  setEl('a_ops', ops, true); setEl('a_inv', inv, true); setEl('a_fin', fin, true); setEl('a_roi', roi);

  // (Short) Over = Closing Balance (Bank Statement) − Cash at End
  const recon = document.getElementById('a_recon');
  const badge = document.getElementById('a_badge');
  recon.classList.remove('ok', 'short', 'over');
  if (CLOSING_REF === null) {
    document.getElementById('sum_short_over').textContent = '—';
    document.getElementById('a_short').textContent = '—';
    badge.textContent = 'No bank data';
  } else {
    const so = CLOSING_REF - end;
    setEl('sum_short_over', so, true); setEl('a_short', so);
    if (Math.abs(so) < 0.005) { recon.classList.add('ok');    badge.textContent = 'Balanced'; }
    else if (so < 0)          { recon.classList.add('short'); badge.textContent = 'Short'; }
    else                      { recon.classList.add('over');  badge.textContent = 'Over'; }
  }
}

// ── Auto-save ───────────────────────────────────────────────
let dirty = false, saving = null, timer = null, again = false, retry = null;
const statusEl = document.getElementById('saveStatus');
const statusTx = document.getElementById('saveStatusText');
function setStatus(cls, text) { statusEl.className = 'cf-autosave ' + cls; statusTx.textContent = text; }

function changed() {
  recalc();
  dirty = true;
  setStatus('dirty', 'Unsaved changes…');
  clearTimeout(timer); clearTimeout(retry);
  timer = setTimeout(() => save(), 800);
}

function payload() {
  const fd = new FormData();
  fd.append('ajax_save', '1');
  FIELDS.forEach(f => fd.append(f, gv(f)));
  fd.append('wd_rows', JSON.stringify(wdRows()));
  return fd;
}

function save(opts = {}) {
  clearTimeout(timer);
  if (saving) { again = true; return saving; }
  dirty = false;
  setStatus('saving', 'Saving…');
  saving = (async () => {
    try {
      const res  = await fetch('h_cashflow.php?' + PERIOD_QS, { method: 'POST', body: payload(), keepalive: !!opts.keepalive });
      const data = await res.json();
      if (!data.ok) throw new Error(data.msg || 'Save failed');
      if (!dirty) setStatus('saved', 'Saved ' + (data.saved_at || ''));
      if (opts.toast) showToast('✓ Cashflow statement saved', 'success');
    } catch (e) {
      dirty = true;
      setStatus('error', 'Not saved — retrying…');
      if (opts.toast) showToast('❌ ' + e.message, 'error');
      retry = setTimeout(() => save(), 5000);
    } finally {
      saving = null;
      if (again) { again = false; save(); }
    }
  })();
  return saving;
}
function saveNow() { return save({ toast: true }); }

async function switchPeriod() {            // never lose edits when changing month/year
  clearTimeout(timer);
  if (dirty) await save(); else if (saving) await saving;
  document.getElementById('periodForm').submit();
}
window.addEventListener('beforeunload', () => { if (dirty) save({ keepalive: true }); });
document.addEventListener('visibilitychange', () => { if (document.hidden && dirty) save({ keepalive: true }); });

// Any edit inside the statement triggers recalculation + auto-save
document.getElementById('cfCard').addEventListener('input', e => {
  if (e.target.matches('input') && !e.target.readOnly) changed();
});
document.getElementById('cfCard').addEventListener('focusin', e => {
  if (e.target.matches('input[type=number]:not([readonly])')) e.target.select();
});

function showToast(msg, type) {
  const t = document.createElement('div');
  t.className = 'flash flash-' + (type || 'success') + ' toast';
  t.textContent = msg;
  document.body.appendChild(t);
  setTimeout(() => t.remove(), 4000);
}

document.addEventListener('DOMContentLoaded', recalc);
</script>
</body>
</html>