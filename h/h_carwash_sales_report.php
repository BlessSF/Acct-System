<?php
// ============================================================
//  h_carwash_sales_report.php — Hero Carwash Daily Sales Report
//  Cash Breakdown + Transactions (service price lookup, auto
//  commission/net sales) + Expenses / Unpaids / Marketing
//  sub-sections — mirrors the "JUNE.xlsx" workbook exactly.
// ============================================================
require_once '../config.php';
require_once '../auth.php';
require_once '../lib/audit_log.php';
requireLogin();
enforceCashierAccess();

$pdo  = getPDO();
$user = currentUser();

// Only management (non-branch users) may lock/unlock a date's report.
$canLock = !isBranch();

const CW_STORE = 'HEROCARWASH';

// ── Main summary table ──────────────────────────────────────
$pdo->exec("CREATE TABLE IF NOT EXISTS `h_carwash_report` (
    `id`                 int(11) NOT NULL AUTO_INCREMENT,
    `store_name`         varchar(50) NOT NULL DEFAULT 'HEROCARWASH',
    `report_date`        date NOT NULL,
    `opening_cashier`    varchar(150) DEFAULT NULL,
    `closing_cashier`    varchar(150) DEFAULT NULL,
    `sold_gc`            decimal(12,2) NOT NULL DEFAULT 0.00,
    `qr_palawan_pay`     decimal(12,2) NOT NULL DEFAULT 0.00,
    `card_payments`      decimal(12,2) NOT NULL DEFAULT 0.00,
    `gross_sales`        decimal(12,2) NOT NULL DEFAULT 0.00,
    `staff_cf`           decimal(12,2) NOT NULL DEFAULT 0.00,
    `pos_reading`        decimal(12,2) NOT NULL DEFAULT 0.00,
    `expenses`           decimal(12,2) NOT NULL DEFAULT 0.00,
    `unpaids`            decimal(12,2) NOT NULL DEFAULT 0.00,
    `discounts`          decimal(12,2) NOT NULL DEFAULT 0.00,
    `marketing_expense`  decimal(12,2) NOT NULL DEFAULT 0.00,
    `net_cash`           decimal(12,2) NOT NULL DEFAULT 0.00,
    `coh`                decimal(12,2) NOT NULL DEFAULT 0.00,
    `short_over`         decimal(12,2) NOT NULL DEFAULT 0.00,
    `total_commission`   decimal(12,2) NOT NULL DEFAULT 0.00,
    `remarks`            text DEFAULT NULL,
    `saved_by`           varchar(100) DEFAULT NULL,
    `created_at`         timestamp NOT NULL DEFAULT current_timestamp(),
    `updated_at`         timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_store_date` (`store_name`,`report_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

// ── Cash Breakdown rows (QTY × Denomination) ───────────────
$pdo->exec("CREATE TABLE IF NOT EXISTS `h_carwash_cash_rows` (
    `id`            int(11) NOT NULL AUTO_INCREMENT,
    `store_name`    varchar(50) NOT NULL DEFAULT 'HEROCARWASH',
    `report_date`   date NOT NULL,
    `qty`           decimal(12,2) DEFAULT 0.00,
    `denomination`  decimal(12,2) DEFAULT 0.00,
    `sort_order`    int(4) DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

// ── Transactions (plate, service, staff, price, discount…) ─
$pdo->exec("CREATE TABLE IF NOT EXISTS `h_carwash_transactions` (
    `id`            int(11) NOT NULL AUTO_INCREMENT,
    `store_name`    varchar(50) NOT NULL DEFAULT 'HEROCARWASH',
    `report_date`   date NOT NULL,
    `plate_no`      varchar(30) DEFAULT NULL,
    `service`       varchar(100) DEFAULT NULL,
    `staff`         varchar(100) DEFAULT NULL,
    `price`         decimal(12,2) NOT NULL DEFAULT 0.00,
    `discount`      decimal(12,2) NOT NULL DEFAULT 0.00,
    `commission`    decimal(12,2) NOT NULL DEFAULT 0.00,
    `net_sales`     decimal(12,2) NOT NULL DEFAULT 0.00,
    `mop`           varchar(30) DEFAULT NULL,
    `remarks`       varchar(200) DEFAULT NULL,
    `sort_order`    int(4) DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

// ── Expenses / Unpaids detail rows ─────────────────────────
$pdo->exec("CREATE TABLE IF NOT EXISTS `h_carwash_detail_rows` (
    `id`            int(11) NOT NULL AUTO_INCREMENT,
    `store_name`    varchar(50) NOT NULL DEFAULT 'HEROCARWASH',
    `report_date`   date NOT NULL,
    `section`       varchar(20) NOT NULL,
    `particular`    varchar(150) DEFAULT NULL,
    `amount`        decimal(12,2) NOT NULL DEFAULT 0.00,
    `sort_order`    int(4) DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

// ── Marketing rows (particular, amount, staff, commission) ─
$pdo->exec("CREATE TABLE IF NOT EXISTS `h_carwash_marketing_rows` (
    `id`            int(11) NOT NULL AUTO_INCREMENT,
    `store_name`    varchar(50) NOT NULL DEFAULT 'HEROCARWASH',
    `report_date`   date NOT NULL,
    `particular`    varchar(150) DEFAULT NULL,
    `amount`        decimal(12,2) NOT NULL DEFAULT 0.00,
    `staff`         varchar(100) DEFAULT NULL,
    `commission`    decimal(12,2) NOT NULL DEFAULT 0.00,
    `sort_order`    int(4) DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

// ── Services price list — now a live DB catalog instead of a static
// array, so services added via carwash_services.php show up here
// immediately (mirrors the workbook's "X" sheet VLOOKUP table). ──
require_once __DIR__ . '/carwash_services_lib.php';
ensureCarwashServicesTable($pdo);
seedCarwashServicesIfEmpty($pdo, CW_STORE);
$SERVICES = getCarwashServicesGrouped($pdo, CW_STORE);
$SERVICE_PRICE_MAP = [];
$SERVICE_LIST = [];
foreach ($SERVICES as $grp => $items) {
    foreach ($items as $name => $price) {
        $SERVICE_PRICE_MAP[$name] = $price;
        $SERVICE_LIST[] = ['name' => $name, 'price' => $price, 'category' => $grp];
    }
}

$MOP_OPTIONS = ['', 'CASH', 'CARD', 'QR', 'GCash', 'Bank Transfer'];   // '' = blank (no mode of payment chosen)
// Which swipe bucket a mode of payment belongs to (CASH = in the drawer, CARD = card, everything else = QR/Palawan Pay).
// Old rows saved as "Card - Cafe" are treated as CARD.
function cwMopBucket($mop) {
    $m = strtoupper(trim((string)$mop));
    if ($m === '' || $m === 'CASH') return 'cash';
    if ($m === 'CARD' || $m === 'CARD - CAFE') return 'card';
    return 'qr';
}

// Default cash-breakdown denominations (mirrors the workbook's pre-filled rows)
$DEFAULT_DENOMS = [1000, 500, 200, 100, 50, 20, 10, 5, 0.5, 0.1, 0.05, null, null, null, null];

// ── Auto-create shared report_locks table (safe to run repeatedly) ─
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `report_locks` (
        `id`          int(11) NOT NULL AUTO_INCREMENT,
        `store_name`  varchar(50) NOT NULL,
        `report_date` date NOT NULL,
        `locked_by`   varchar(100) DEFAULT NULL,
        `locked_at`   timestamp NOT NULL DEFAULT current_timestamp(),
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_store_date` (`store_name`,`report_date`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
} catch (Throwable $ignored) {}

function isDateLocked(PDO $pdo, string $store, string $date): bool {
    try {
        $stmt = $pdo->prepare("SELECT 1 FROM report_locks WHERE store_name=? AND report_date=? LIMIT 1");
        $stmt->execute([$store, $date]);
        return (bool) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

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
            $pdo->prepare("INSERT INTO report_locks (store_name, report_date, locked_by)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE locked_by = VALUES(locked_by), locked_at = CURRENT_TIMESTAMP")
                ->execute([CW_STORE, $reportDate, $user['name']]);
        } else {
            $pdo->prepare("DELETE FROM report_locks WHERE store_name=? AND report_date=?")
                ->execute([CW_STORE, $reportDate]);
        }
        logAudit($pdo, 'H', 'Carwash Sales Report', $lock ? 'locked' : 'unlocked', $reportDate,
            $lock ? 'Locked the carwash report for editing' : 'Unlocked the carwash report for editing');
        echo json_encode(['ok' => true, 'locked' => $lock]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
    }
    exit;
}

// ── AJAX: Save Cash Breakdown rows ─────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_save_cash'])) {
    header('Content-Type: application/json');
    try {
        $reportDate = $_POST['report_date'];
        if (isDateLocked($pdo, CW_STORE, $reportDate)) {
            echo json_encode(['ok' => false, 'msg' => 'This date is locked. Ask management to unlock it before editing.']);
            exit;
        }
        $rows = json_decode($_POST['rows'] ?? '[]', true);
        $pdo->prepare("DELETE FROM h_carwash_cash_rows WHERE store_name=? AND report_date=?")->execute([CW_STORE, $reportDate]);
        $ins = $pdo->prepare("INSERT INTO h_carwash_cash_rows (store_name,report_date,qty,denomination,sort_order) VALUES (?,?,?,?,?)");
        foreach ($rows as $i => $r) {
            $ins->execute([CW_STORE, $reportDate, (float)($r['qty']??0), (float)($r['denomination']??0), $i]);
        }
        logAudit($pdo, 'H', 'Carwash Sales Report', 'updated', $reportDate,
            'Updated Cash Breakdown rows (' . count($rows) . ' row' . (count($rows) === 1 ? '' : 's') . ')');
        echo json_encode(['ok'=>true]);
    } catch (Throwable $e) { echo json_encode(['ok'=>false,'msg'=>$e->getMessage()]); }
    exit;
}

// ── AJAX: Save Transactions rows ───────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_save_transactions'])) {
    header('Content-Type: application/json');
    try {
        $reportDate = $_POST['report_date'];
        if (isDateLocked($pdo, CW_STORE, $reportDate)) {
            echo json_encode(['ok' => false, 'msg' => 'This date is locked. Ask management to unlock it before editing.']);
            exit;
        }
        $rows = json_decode($_POST['rows'] ?? '[]', true);
        $pdo->prepare("DELETE FROM h_carwash_transactions WHERE store_name=? AND report_date=?")->execute([CW_STORE, $reportDate]);
        $ins = $pdo->prepare("INSERT INTO h_carwash_transactions
            (store_name,report_date,plate_no,service,staff,price,discount,commission,net_sales,mop,remarks,sort_order)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?)");
        foreach ($rows as $i => $r) {
            $price      = (float)($r['price'] ?? 0);
            $discount   = (float)($r['discount'] ?? 0);
            $commission = ($price - $discount) * 0.25;
            $netSales   = $price - $commission;
            $ins->execute([CW_STORE, $reportDate, $r['plate_no']??null, $r['service']??null, $r['staff']??null,
                $price, $discount, $commission, $netSales, trim((string)($r['mop']??'')), $r['remarks']??null, $i]);
        }
        logAudit($pdo, 'H', 'Carwash Sales Report', 'updated', $reportDate,
            'Updated Transactions rows (' . count($rows) . ' row' . (count($rows) === 1 ? '' : 's') . ')');
        echo json_encode(['ok'=>true]);
    } catch (Throwable $e) { echo json_encode(['ok'=>false,'msg'=>$e->getMessage()]); }
    exit;
}

// ── AJAX: Save Expenses / Unpaids detail rows ──────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_save_detail'])) {
    header('Content-Type: application/json');
    try {
        $reportDate = $_POST['report_date'];
        $section    = $_POST['section'];
        if (isDateLocked($pdo, CW_STORE, $reportDate)) {
            echo json_encode(['ok' => false, 'msg' => 'This date is locked. Ask management to unlock it before editing.']);
            exit;
        }
        $rows = json_decode($_POST['rows'] ?? '[]', true);
        $pdo->prepare("DELETE FROM h_carwash_detail_rows WHERE store_name=? AND report_date=? AND section=?")->execute([CW_STORE, $reportDate, $section]);
        $ins = $pdo->prepare("INSERT INTO h_carwash_detail_rows (store_name,report_date,section,particular,amount,sort_order) VALUES (?,?,?,?,?,?)");
        foreach ($rows as $i => $r) {
            $ins->execute([CW_STORE, $reportDate, $section, $r['particular']??null, (float)($r['amount']??0), $i]);
        }
        logAudit($pdo, 'H', 'Carwash Sales Report', 'updated', $reportDate,
            'Updated "' . $section . '" rows (' . count($rows) . ' row' . (count($rows) === 1 ? '' : 's') . ')');
        echo json_encode(['ok'=>true]);
    } catch (Throwable $e) { echo json_encode(['ok'=>false,'msg'=>$e->getMessage()]); }
    exit;
}

// ── AJAX: Save Marketing rows ──────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_save_marketing'])) {
    header('Content-Type: application/json');
    try {
        $reportDate = $_POST['report_date'];
        if (isDateLocked($pdo, CW_STORE, $reportDate)) {
            echo json_encode(['ok' => false, 'msg' => 'This date is locked. Ask management to unlock it before editing.']);
            exit;
        }
        $rows = json_decode($_POST['rows'] ?? '[]', true);
        $pdo->prepare("DELETE FROM h_carwash_marketing_rows WHERE store_name=? AND report_date=?")->execute([CW_STORE, $reportDate]);
        $ins = $pdo->prepare("INSERT INTO h_carwash_marketing_rows (store_name,report_date,particular,amount,staff,commission,sort_order) VALUES (?,?,?,?,?,?,?)");
        foreach ($rows as $i => $r) {
            $ins->execute([CW_STORE, $reportDate, $r['particular']??null, (float)($r['amount']??0), $r['staff']??null, (float)($r['commission']??0), $i]);
        }
        logAudit($pdo, 'H', 'Carwash Sales Report', 'updated', $reportDate,
            'Updated Marketing rows (' . count($rows) . ' row' . (count($rows) === 1 ? '' : 's') . ')');
        echo json_encode(['ok'=>true]);
    } catch (Throwable $e) { echo json_encode(['ok'=>false,'msg'=>$e->getMessage()]); }
    exit;
}

// ── AJAX: Save main summary ────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_save'])) {
    header('Content-Type: application/json');
    try {
        $reportDate = $_POST['report_date'] ?? date('Y-m-d');
        if (isDateLocked($pdo, CW_STORE, $reportDate)) {
            echo json_encode(['ok' => false, 'msg' => 'This date is locked. Ask management to unlock it before editing.']);
            exit;
        }

        $openingCashier = trim((string)($_POST['opening_cashier'] ?? ''));
        $closingCashier = trim((string)($_POST['closing_cashier'] ?? ''));
        $soldGc         = (float)($_POST['sold_gc'] ?? 0);
        // QR/Palawan Pay and Card Payments are calculated from the MOP column of the transactions
        $qrPalawanPay = 0.0; $cardPayments = 0.0;
        $mopStmt = $pdo->prepare("SELECT mop, COALESCE(SUM(price - discount),0) AS amt
            FROM h_carwash_transactions WHERE store_name=? AND report_date=? GROUP BY mop");
        $mopStmt->execute([CW_STORE, $reportDate]);
        foreach ($mopStmt->fetchAll(PDO::FETCH_ASSOC) as $mr) {
            $b = cwMopBucket($mr['mop']);
            if ($b === 'qr') $qrPalawanPay += (float)$mr['amt'];
            elseif ($b === 'card') $cardPayments += (float)$mr['amt'];
        }
        // QR/Palawan Pay and Card Payments can be typed in by hand; a typed amount wins over the MOP total
        if (($_POST['qr_manual'] ?? '') === '1' && trim((string)($_POST['qr_palawan_pay'] ?? '')) !== '') {
            $qrPalawanPay = (float)$_POST['qr_palawan_pay'];
        }
        if (($_POST['card_manual'] ?? '') === '1' && trim((string)($_POST['card_payments'] ?? '')) !== '') {
            $cardPayments = (float)$_POST['card_payments'];
        }
        $remarks        = trim((string)($_POST['remarks'] ?? ''));

        // Transactions totals — PRICE / (PRICE-DISCOUNT)*25% / PRICE-COMMISSION
        $txStmt = $pdo->prepare("SELECT COALESCE(SUM(price),0) AS price, COALESCE(SUM(discount),0) AS discount
            FROM h_carwash_transactions WHERE store_name=? AND report_date=?");
        $txStmt->execute([CW_STORE, $reportDate]);
        $tx = $txStmt->fetch(PDO::FETCH_ASSOC) ?: ['price'=>0,'discount'=>0];
        $totalPrice    = (float)$tx['price'];
        $totalDiscount = (float)$tx['discount'];
        $staffCf       = ($totalPrice - $totalDiscount) * 0.25; // STAFF CF (25% commission fee)

        // Expenses / Unpaids totals
        $detStmt = $pdo->prepare("SELECT section, COALESCE(SUM(amount),0) AS total
            FROM h_carwash_detail_rows WHERE store_name=? AND report_date=? GROUP BY section");
        $detStmt->execute([CW_STORE, $reportDate]);
        $detTotals = [];
        foreach ($detStmt->fetchAll(PDO::FETCH_ASSOC) as $r) $detTotals[$r['section']] = (float)$r['total'];
        $expenses = $detTotals['expenses'] ?? 0;
        $unpaids  = $detTotals['unpaids'] ?? 0;

        // Marketing totals (amount + commission)
        $mktStmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) AS amount, COALESCE(SUM(commission),0) AS commission
            FROM h_carwash_marketing_rows WHERE store_name=? AND report_date=?");
        $mktStmt->execute([CW_STORE, $reportDate]);
        $mkt = $mktStmt->fetch(PDO::FETCH_ASSOC) ?: ['amount'=>0,'commission'=>0];
        $marketingExpense    = (float)$mkt['amount'];
        $marketingCommission = (float)$mkt['commission'];

        // Cash Breakdown total = COH (Cash on Hand)
        $cashStmt = $pdo->prepare("SELECT COALESCE(SUM(qty*denomination),0) AS total
            FROM h_carwash_cash_rows WHERE store_name=? AND report_date=?");
        $cashStmt->execute([CW_STORE, $reportDate]);
        $coh = (float)$cashStmt->fetchColumn();

        // POS READING (mirrors Excel B33 = I34 + P55): total service price + marketing amount
        $posReading = $totalPrice + $marketingExpense;
        // GROSS SALES (mirrors Excel B30 = B33 - B31): POS Reading - Staff CF
        $grossSales = $posReading - $staffCf;
        // Net Cash (mirrors Excel B40)
        $netCash = $posReading - $expenses - $unpaids - $totalDiscount - $marketingExpense - $qrPalawanPay - $cardPayments;
        // (Short)Over (mirrors Excel B44 = B41 - B40)
        $shortOver = $coh - $netCash;
        // Total Commission (shown next to the transactions table: STAFF CF + Marketing commission)
        $totalCommission = $staffCf + $marketingCommission;

        $fields = ['store_name','report_date','opening_cashier','closing_cashier','sold_gc',
            'qr_palawan_pay','card_payments','gross_sales','staff_cf','pos_reading','expenses',
            'unpaids','discounts','marketing_expense','net_cash','coh','short_over',
            'total_commission','remarks','saved_by'];
        $data = [CW_STORE, $reportDate, $openingCashier, $closingCashier, $soldGc,
            $qrPalawanPay, $cardPayments, $grossSales, $staffCf, $posReading, $expenses,
            $unpaids, $totalDiscount, $marketingExpense, $netCash, $coh, $shortOver,
            $totalCommission, $remarks, $user['name']];
        $dupFields = array_diff($fields, ['store_name','report_date']);
        $dupUpdate = implode(',', array_map(fn($f) => "`$f`=VALUES(`$f`)", $dupFields));
        $sql = "INSERT INTO h_carwash_report (" . implode(',', array_map(fn($f)=>"`$f`",$fields)) . ")
                VALUES (" . implode(',', array_fill(0,count($fields),'?')) . ")
                ON DUPLICATE KEY UPDATE $dupUpdate";
        $pdo->prepare($sql)->execute($data);

        // ── Push mapped totals into the Carwash Summary Report ──────
        // Every time this day's Sales Report is saved, mirror the relevant
        // totals into h_carwash_summary_entries so the Summary page's
        // "AUTO-CALCULATED" / "SALES-INCOME" columns fill in automatically.
        // Only the columns below have a real 1:1 source in this report —
        // Deposit Swipe, Late Payment, Cancelled Transaction, and Paid have
        // no equivalent here and stay manually-entered on the Summary page.
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `h_carwash_summary_entries` (
                `id`                     int(11) NOT NULL AUTO_INCREMENT,
                `report_date`            date NOT NULL,
                `store_name`             varchar(100) NOT NULL DEFAULT 'HEROCARWASH',
                `gross_sales_excl_mktg`  decimal(12,2) DEFAULT 0.00,
                `store_gross_excl_mktg`  decimal(12,2) DEFAULT 0.00,
                `z_reading_gross`        decimal(12,2) DEFAULT 0.00,
                `cash_for_depo`          decimal(12,2) DEFAULT 0.00,
                `sales_of_day_swipe`     decimal(12,2) DEFAULT 0.00,
                `deposit_swipe`          decimal(12,2) DEFAULT 0.00,
                `late_payment`           decimal(12,2) DEFAULT 0.00,
                `cancelled_transaction`  decimal(12,2) DEFAULT 0.00,
                `unpaid`                 decimal(12,2) DEFAULT 0.00,
                `paid`                   decimal(12,2) DEFAULT 0.00,
                `advance_payment`        decimal(12,2) DEFAULT 0.00,
                `grab`                   decimal(12,2) DEFAULT 0.00,
                `bank_trans`             decimal(12,2) DEFAULT 0.00,
                `gc_sponsor_marketing`   decimal(12,2) DEFAULT 0.00,
                `gc_sold`                decimal(12,2) DEFAULT 0.00,
                `discount`               decimal(12,2) DEFAULT 0.00,
                `marketing_pull_out`     decimal(12,2) DEFAULT 0.00,
                `personal`               decimal(12,2) DEFAULT 0.00,
                `expenses`               decimal(12,2) DEFAULT 0.00,
                `other_expenses`         decimal(12,2) DEFAULT 0.00,
                `sc_for_depo`            decimal(12,2) DEFAULT 0.00,
                `total_deductions`       decimal(12,2) DEFAULT 0.00,
                `short_over`             decimal(12,2) DEFAULT 0.00,
                `total_swipe`            decimal(12,2) DEFAULT 0.00,
                `cash_deposit`           decimal(12,2) DEFAULT 0.00,
                `other_sales`            decimal(12,2) DEFAULT 0.00,
                `remarks`                text DEFAULT NULL,
                `remarks2`               text DEFAULT NULL,
                `saved_by`               varchar(100) DEFAULT NULL,
                `created_at`             timestamp NOT NULL DEFAULT current_timestamp(),
                `updated_at`             timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
                PRIMARY KEY (`id`),
                UNIQUE KEY `unique_date_store` (`report_date`, `store_name`),
                KEY `idx_date` (`report_date`),
                KEY `idx_store` (`store_name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

            // Table may already exist from before this change — add any
            // missing columns instead of dropping/losing saved data.
            foreach ([
                'grab'                 => "decimal(12,2) DEFAULT 0.00",
                'bank_trans'           => "decimal(12,2) DEFAULT 0.00",
                'gc_sponsor_marketing' => "decimal(12,2) DEFAULT 0.00",
                'gc_sold'              => "decimal(12,2) DEFAULT 0.00",
                'discount'             => "decimal(12,2) DEFAULT 0.00",
                'marketing_pull_out'   => "decimal(12,2) DEFAULT 0.00",
                'personal'             => "decimal(12,2) DEFAULT 0.00",
                'expenses'             => "decimal(12,2) DEFAULT 0.00",
                'other_expenses'       => "decimal(12,2) DEFAULT 0.00",
                'sc_for_depo'          => "decimal(12,2) DEFAULT 0.00",
                'total_deductions'     => "decimal(12,2) DEFAULT 0.00",
                'short_over'           => "decimal(12,2) DEFAULT 0.00",
                'total_swipe'          => "decimal(12,2) DEFAULT 0.00",
                'cash_deposit'         => "decimal(12,2) DEFAULT 0.00",
                'other_sales'          => "decimal(12,2) DEFAULT 0.00",
                'remarks2'             => "text DEFAULT NULL",
            ] as $col => $def) {
                try { $pdo->exec("ALTER TABLE h_carwash_summary_entries ADD COLUMN IF NOT EXISTS `$col` $def"); } catch (Throwable $ignored) {}
            }

            $summaryMapped = [
                // Z Reading Gross (Incl SC/Mktg) — this IS the POS/Z reading.
                'z_reading_gross'       => $posReading,
                // Gross Sales Excl Mktg — this report's own Gross Sales
                // figure (POS Reading − Staff CF), mirrored as-is.
                'gross_sales_excl_mktg' => $grossSales,
                // Store Gross (Excl SC/Mktg) — same, further excluding discounts.
                'store_gross_excl_mktg' => $grossSales - $marketingExpense - $totalDiscount,
                // Cash for Depo — the computed cash that should be deposited.
                'cash_for_depo'         => $netCash,
                // Sales of the Day (Swipe) — today's card-swipe sales.
                'sales_of_day_swipe'    => $cardPayments,
                // Unpaid — today's unpaid total from the Expenses/Unpaids section.
                'unpaid'                => $unpaids,
                // Advance Payment — Sold GC is money collected in advance
                // for services not yet rendered.
                'advance_payment'       => $soldGc,
                // Discount, Marketing Pull Out, Expenses — same totals this
                // report already computes for its own Gross Sales / Net Cash math.
                'discount'              => $totalDiscount,
                'marketing_pull_out'    => $marketingExpense,
                'expenses'              => $expenses,
                // Short/Over — this report's own cash-reconciliation figure
                // (Cash on Hand − Net Cash), mirrored as-is.
                'short_over'            => $shortOver,
            ];
            $sumFields = array_merge(['store_name','report_date'], array_keys($summaryMapped));
            $sumData   = array_merge([CW_STORE, $reportDate], array_values($summaryMapped));
            $sumUpdate = implode(',', array_map(fn($f) => "`$f`=VALUES(`$f`)", array_keys($summaryMapped)));
            $sumSql = "INSERT INTO h_carwash_summary_entries (" . implode(',', array_map(fn($f)=>"`$f`",$sumFields)) . ")
                       VALUES (" . implode(',', array_fill(0,count($sumFields),'?')) . ")
                       ON DUPLICATE KEY UPDATE $sumUpdate";
            $pdo->prepare($sumSql)->execute($sumData);
        } catch (Throwable $ignored) {}

        logAudit($pdo, 'H', 'Carwash Sales Report', 'updated', $reportDate, 'Saved daily summary totals',
            ['gross_sales' => $grossSales, 'net_cash' => $netCash, 'short_over' => $shortOver]);
        echo json_encode(['ok'=>true,
            'gross_sales'=>$grossSales, 'staff_cf'=>$staffCf, 'pos_reading'=>$posReading,
            'net_cash'=>$netCash, 'coh'=>$coh, 'short_over'=>$shortOver,
            'total_commission'=>$totalCommission]);
    } catch (Throwable $e) { echo json_encode(['ok'=>false,'msg'=>$e->getMessage()]); }
    exit;
}

// ── Handle Excel (.xlsx) download ─────────────────────────
// Styled export (branch-colored title/header, bordered totals) —
// replaces the old plain-text CSV export.
if (isset($_GET['export_csv'])) {
    require_once __DIR__ . '/../lib/xlsx_writer.php';
    require_once __DIR__ . '/../lib/branch_colors.php';

    $reportDate = $_GET['date'] ?? date('Y-m-d');
    $stmt = $pdo->prepare("SELECT * FROM h_carwash_report WHERE store_name=? AND report_date=?");
    $stmt->execute([CW_STORE, $reportDate]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $g = fn($k) => number_format((float)($r[$k] ?? 0), 2, '.', '');

    $filename = 'HeroCarwash_SalesReport_'.$reportDate.'.xlsx';

    $xlsx = new SimpleXlsxWriter(salesReportAccentColor('H Carwash'));
    $xlsx->title('Hero Carwash — Daily Sales Report');
    $xlsx->subtitle(date('F j, Y', strtotime($reportDate))
        . ' · Opening Cashier: ' . (string)($r['opening_cashier'] ?? '—')
        . ' · Closing Cashier: ' . (string)($r['closing_cashier'] ?? '—'));
    $xlsx->blank();

    // — TRANSACTIONS —
    $xlsx->sectionRow('TRANSACTIONS');
    $xlsx->header(['No.','Plate No.','Service','Staff','Price','Discount','Commission Fee 25%','Net Sales','MOP','Remarks']);
    $txStmt = $pdo->prepare("SELECT * FROM h_carwash_transactions WHERE store_name=? AND report_date=? ORDER BY sort_order ASC");
    $txStmt->execute([CW_STORE, $reportDate]);
    $n = 1;
    foreach ($txStmt->fetchAll(PDO::FETCH_ASSOC) as $tx) {
        $xlsx->row([$n++, $tx['plate_no'], $tx['service'], $tx['staff'],
            number_format((float)$tx['price'],2,'.',''), number_format((float)$tx['discount'],2,'.',''),
            number_format((float)$tx['commission'],2,'.',''), number_format((float)$tx['net_sales'],2,'.',''),
            $tx['mop'], $tx['remarks']]);
    }
    $xlsx->blank();

    // — CASH BREAKDOWN —
    $xlsx->sectionRow('CASH BREAKDOWN');
    $xlsx->header(['Qty','Denomination','Total Collection']);
    $cashStmt = $pdo->prepare("SELECT * FROM h_carwash_cash_rows WHERE store_name=? AND report_date=? ORDER BY sort_order ASC");
    $cashStmt->execute([CW_STORE, $reportDate]);
    foreach ($cashStmt->fetchAll(PDO::FETCH_ASSOC) as $cr) {
        $xlsx->row([(float)$cr['qty'] ?: '', (float)$cr['denomination'] ?: '',
            number_format((float)$cr['qty'] * (float)$cr['denomination'], 2, '.', '')]);
    }
    $xlsx->blank();

    // — EXPENSES — / — UNPAIDS —
    foreach (['expenses'=>'EXPENSES','unpaids'=>'UNPAIDS'] as $sec => $label) {
        $xlsx->sectionRow($label);
        $xlsx->header(['Particular','Amount']);
        $ds = $pdo->prepare("SELECT * FROM h_carwash_detail_rows WHERE store_name=? AND report_date=? AND section=? ORDER BY sort_order ASC");
        $ds->execute([CW_STORE, $reportDate, $sec]);
        foreach ($ds->fetchAll(PDO::FETCH_ASSOC) as $d) {
            $xlsx->row([$d['particular'], number_format((float)$d['amount'],2,'.','')]);
        }
        $xlsx->blank();
    }

    // — MARKETING —
    $xlsx->sectionRow('MARKETING');
    $xlsx->header(['Particular','Amount','Staff','Commission']);
    $ms = $pdo->prepare("SELECT * FROM h_carwash_marketing_rows WHERE store_name=? AND report_date=? ORDER BY sort_order ASC");
    $ms->execute([CW_STORE, $reportDate]);
    foreach ($ms->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $xlsx->row([$m['particular'], number_format((float)$m['amount'],2,'.',''), $m['staff'], number_format((float)$m['commission'],2,'.','')]);
    }
    $xlsx->blank();

    // — SUMMARY REPORT —
    $xlsx->sectionRow('SUMMARY REPORT');
    $xlsx->header(['Particular', 'Amount']);
    $xlsx->row(['Gross Sales', $g('gross_sales')]);
    $xlsx->row(['Staff CF', $g('staff_cf')]);
    $xlsx->row(['Sold GC', $g('sold_gc')]);
    $xlsx->row(['POS Reading', $g('pos_reading')]);
    $xlsx->row(['Expenses', $g('expenses')]);
    $xlsx->row(['Unpaids', $g('unpaids')]);
    $xlsx->row(['Discounts', $g('discounts')]);
    $xlsx->row(['Marketing Expense', $g('marketing_expense')]);
    $xlsx->row(['QR/Palawan Pay', $g('qr_palawan_pay')]);
    $xlsx->row(['Card Payments', $g('card_payments')]);
    $xlsx->totalRow(['Net Cash', $g('net_cash')]);
    $xlsx->totalRow(['COH (Cash on Hand)', $g('coh')]);
    $xlsx->totalRow(['(Short)Over', $g('short_over')]);
    $xlsx->totalRow(['Total Commission', $g('total_commission')]);
    $xlsx->row(['Remarks', (string)($r['remarks'] ?? '')]);
    $xlsx->blank();
    $xlsx->footer('Generated by SalesHub — ' . date('Y-m-d H:i:s'));
    $xlsx->columnWidths([8, 14, 18, 16, 12, 12, 16, 14, 10, 22]);
    $xlsx->output($filename);
}

// ── Fetch data for display ─────────────────────────────────
$fDate  = $_GET['date'] ?? date('Y-m-d');
$locked = isDateLocked($pdo, CW_STORE, $fDate);
$stmt   = $pdo->prepare("SELECT * FROM h_carwash_report WHERE store_name=? AND report_date=?");
$stmt->execute([CW_STORE, $fDate]);
$row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
$v   = fn($k) => (float)($row[$k] ?? 0);
$vs  = fn($k) => (string)($row[$k] ?? '');
$fmt = fn($n)  => number_format((float)$n, 2);

// Transactions
$txStmt = $pdo->prepare("SELECT * FROM h_carwash_transactions WHERE store_name=? AND report_date=? ORDER BY sort_order ASC");
$txStmt->execute([CW_STORE, $fDate]);
$txRows = $txStmt->fetchAll(PDO::FETCH_ASSOC);
$txTotalPrice    = array_sum(array_column($txRows, 'price'));
$txTotalDiscount = array_sum(array_column($txRows, 'discount'));
$txTotalCommission = ($txTotalPrice - $txTotalDiscount) * 0.25;
$txTotalNetSales = $txTotalPrice - $txTotalCommission;

// Cash breakdown
$cashStmt = $pdo->prepare("SELECT * FROM h_carwash_cash_rows WHERE store_name=? AND report_date=? ORDER BY sort_order ASC");
$cashStmt->execute([CW_STORE, $fDate]);
$cashRows = $cashStmt->fetchAll(PDO::FETCH_ASSOC);
if (empty($cashRows)) {
    // Seed with the workbook's default denominations (empty rows for QTY)
    $cashRows = array_map(fn($d) => ['qty'=>0, 'denomination'=>$d], $DEFAULT_DENOMS);
}
$cashTotal = 0;
foreach ($cashRows as $cr) $cashTotal += (float)$cr['qty'] * (float)$cr['denomination'];

// Expenses / Unpaids detail rows
$detStmt = $pdo->prepare("SELECT * FROM h_carwash_detail_rows WHERE store_name=? AND report_date=? ORDER BY section, sort_order ASC");
$detStmt->execute([CW_STORE, $fDate]);
$allDetails = $detStmt->fetchAll(PDO::FETCH_ASSOC);
$details = [];
foreach ($allDetails as $d) $details[$d['section']][] = $d;
$expensesTotal = array_sum(array_column($details['expenses'] ?? [], 'amount'));
$unpaidsTotal  = array_sum(array_column($details['unpaids'] ?? [], 'amount'));

// Marketing rows
$mktStmt = $pdo->prepare("SELECT * FROM h_carwash_marketing_rows WHERE store_name=? AND report_date=? ORDER BY sort_order ASC");
$mktStmt->execute([CW_STORE, $fDate]);
$mktRows = $mktStmt->fetchAll(PDO::FETCH_ASSOC);
$mktAmountTotal     = array_sum(array_column($mktRows, 'amount'));
$mktCommissionTotal = array_sum(array_column($mktRows, 'commission'));

// Summary calcs (mirrors the workbook's formula chain)
$qrAuto = 0.0; $cardAuto = 0.0;
foreach ($txRows as $__t) {
    $__amt = (float)$__t['price'] - (float)$__t['discount'];
    $__b = cwMopBucket($__t['mop'] ?? 'CASH');
    if ($__b === 'qr') $qrAuto += $__amt; elseif ($__b === 'card') $cardAuto += $__amt;
}
// A saved QR / Card amount that differs from the MOP total was typed by hand -> keep it as a manual amount
$cardSaved  = (float)$v('card_payments');
$cardManual = (!empty($row) && abs($cardSaved - $cardAuto) > 0.004);
$cardEff = $cardManual ? $cardSaved : $cardAuto;
$qrSaved  = (float)$v('qr_palawan_pay');
$qrManual = (!empty($row) && abs($qrSaved - $qrAuto) > 0.004);
$qrEff = $qrManual ? $qrSaved : $qrAuto;
$posReadingCalc  = $txTotalPrice + $mktAmountTotal;
$grossSalesCalc  = $posReadingCalc - $txTotalCommission;
$netCashCalc     = $posReadingCalc - $expensesTotal - $unpaidsTotal - $txTotalDiscount - $mktAmountTotal - $qrEff - $cardEff;
$shortOverCalc   = $cashTotal - $netCashCalc;
$totalCommissionCalc = $txTotalCommission + $mktCommissionTotal;

$pageTitle  = 'Hero Carwash Sales Report';
$activePage = 'h_carwash_sales_report';
include '../layout.php';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css">

<!-- Shared floating panel for the Service search dropdown (positioned via JS) -->
<div id="cw-service-dropdown"></div>

<style id="cw2-css">
/* ═══ Hero Carwash Sales Report — same design as the H Sales Report (light + dark). Design only: no formulas / ids / saving changed. ═══ */
/* ═══ Sales Report — new design (v2) ═══ light + dark. Design only: no formulas / ids / saving changed. ═══ */
body.page-h_carwash_sales_report.sr2 { --f:'Inter',system-ui,-apple-system,'Segoe UI',sans-serif; --m:ui-monospace,'JetBrains Mono',Menlo,Consolas,monospace; font-family:var(--f); }
body.page-h_carwash_sales_report.sr2-light { --bg:#f3f4f6; --card:#fff; --ink:#0f172a; --mut:#64748b; --line:#e5e7eb; --acc:#0f766e; --accbg:#ccfbf1; --neg:#be123c; --negbg:#ffe4e6; --inp:#f8fafc; --hero1:#0f172a; --hero2:#134e4a; --ring:rgba(15,118,110,.22); }
body.page-h_carwash_sales_report.sr2-dark  { --bg:#0b1210; --card:#131d1a; --ink:#e6f2ee; --mut:#8ba39b; --line:#22332e; --acc:#34d399; --accbg:#0f2f27; --neg:#fb7185; --negbg:#3a1520; --inp:#0f1815; --hero1:#071311; --hero2:#0f3a31; --ring:rgba(52,211,153,.28); }
body.page-h_carwash_sales_report.sr2 { background:var(--bg) !important; color:var(--ink); }
body.page-h_carwash_sales_report.sr2 .main-wrapper { background:var(--bg) !important; }
body.page-h_carwash_sales_report.sr2 .topbar { background:var(--card) !important; border-color:var(--line) !important; }
body.page-h_carwash_sales_report.sr2 .topbar * { color:var(--ink); }
body.page-h_carwash_sales_report.sr2 .sr-main { font-family:var(--f); }

/* ── title ── */
body.page-h_carwash_sales_report.sr2 .cw-header-card { background:none !important; box-shadow:none !important; border:0 !important; padding:0 2px !important; margin:0 0 12px !important; border-radius:0 !important; display:block !important; }
body.page-h_carwash_sales_report.sr2 .cw-header-card::before { display:none !important; }
body.page-h_carwash_sales_report.sr2 .cw-header-card > span { display:none !important; }
body.page-h_carwash_sales_report.sr2 .cw-header-card .eyebrow { color:var(--mut) !important; font-family:var(--f) !important; font-size:.66rem !important; letter-spacing:.14em !important; font-weight:700; }
body.page-h_carwash_sales_report.sr2 .cw-header-card .title { color:var(--ink) !important; font-size:1.55rem !important; font-weight:800 !important; letter-spacing:-.025em !important; }
body.page-h_carwash_sales_report.sr2 .cw-header-card .subtitle { color:var(--mut) !important; font-family:var(--f) !important; font-size:.74rem !important; }

/* ── top bar: date stepper · cashier · status · lock · theme · excel ── */
body.page-h_carwash_sales_report.sr2 .sr2-bar { display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin:0 0 18px; }
body.page-h_carwash_sales_report.sr2 .sr2-bar .sr-controls, body.page-h_carwash_sales_report.sr2 .sr2-bar .sr-controls > form { display:contents !important; }
body.page-h_carwash_sales_report.sr2 .sr2-step { order:1; width:38px; height:40px; border:1px solid var(--line); background:var(--card); color:var(--ink); border-radius:12px; font-size:1.1rem; font-weight:700; cursor:pointer; line-height:1; }
body.page-h_carwash_sales_report.sr2 .sr2-step:hover { border-color:var(--acc); color:var(--acc); }
body.page-h_carwash_sales_report.sr2 .sr2-bar input[type=date] { order:2; height:40px; border:1px solid var(--line) !important; background:var(--card) !important; color:var(--ink) !important; border-radius:12px !important; padding:0 12px !important; font:700 .86rem var(--f) !important; width:auto !important; }
body.page-h_carwash_sales_report.sr2 .sr2-step.next { order:3; }
body.page-h_carwash_sales_report.sr2 .sr2-bar .sr-cashier-bar { order:4; flex:1 1 240px; max-width:340px; margin:0 !important; padding:0 12px !important; height:40px; background:var(--card) !important; border:1px solid var(--line) !important; border-radius:12px !important; box-shadow:none !important; gap:8px !important; }
body.page-h_carwash_sales_report.sr2 .sr-cashier-bar label { font:700 .62rem var(--f) !important; letter-spacing:.12em; text-transform:uppercase; color:var(--mut) !important; }
body.page-h_carwash_sales_report.sr2 .sr-cashier-bar input { background:transparent !important; border:0 !important; box-shadow:none !important; color:var(--ink) !important; font:600 .88rem var(--f) !important; padding:0 !important; height:100%; }
body.page-h_carwash_sales_report.sr2 .sr-cashier-bar:focus-within { border-color:var(--acc) !important; box-shadow:0 0 0 3px var(--ring) !important; }
body.page-h_carwash_sales_report.sr2 .sr2-bar .sr-controls > form > span:not(#saveStatus), body.page-h_carwash_sales_report.sr2 .sr2-bar .sr-controls span.sr2-chip { order:5; margin-left:auto; font:700 .74rem var(--f) !important; color:var(--acc) !important; background:var(--accbg); padding:8px 12px !important; border-radius:999px; }
body.page-h_carwash_sales_report.sr2 .sr2-bar #saveStatus { order:6; font:700 .74rem var(--f) !important; color:var(--mut) !important; }
body.page-h_carwash_sales_report.sr2 .sr2-bar #saveStatus:empty { display:none; }
body.page-h_carwash_sales_report.sr2 .sr2-bar .lock-wrap, body.page-h_carwash_sales_report.sr2 .sr2-bar .lock-badge-static { order:7; }
body.page-h_carwash_sales_report.sr2 .sr2-bar #srThemeBtn { order:8; }
body.page-h_carwash_sales_report.sr2 .sr2-bar a.btn { order:9; }
body.page-h_carwash_sales_report.sr2 .sr2-bar a.btn, body.page-h_carwash_sales_report.sr2 #srThemeBtn, body.page-h_carwash_sales_report.sr2 .btn-lock { height:40px; display:inline-flex !important; align-items:center; background:var(--card) !important; color:var(--ink) !important; border:1px solid var(--line) !important; border-radius:12px !important; padding:0 14px !important; font:700 .78rem var(--f) !important; box-shadow:none !important; text-decoration:none; cursor:pointer; }
body.page-h_carwash_sales_report.sr2 .sr2-bar a.btn:hover, body.page-h_carwash_sales_report.sr2 #srThemeBtn:hover { border-color:var(--acc) !important; }

/* ── section headings ── */
body.page-h_carwash_sales_report.sr2 .sr2-eyebrow { display:flex; align-items:center; gap:10px; font:800 .68rem var(--f); letter-spacing:.14em; text-transform:uppercase; color:var(--mut); margin:4px 2px 10px; }
body.page-h_carwash_sales_report.sr2 .sr2-eyebrow::after { content:''; flex:1; height:1px; background:var(--line); }
body.page-h_carwash_sales_report.sr2 .sr2-eyebrow i { font-style:normal; font-weight:500; letter-spacing:.02em; text-transform:none; opacity:.8; }

/* ── entry cards ── */
body.page-h_carwash_sales_report.sr2 .sr-section { background:transparent !important; border:0 !important; box-shadow:none !important; border-radius:0 !important; margin:0 0 16px !important; padding:0 !important; overflow:visible !important; }
body.page-h_carwash_sales_report.sr2 .sr-section:hover { box-shadow:none !important; }
body.page-h_carwash_sales_report.sr2 .sub-grid { display:grid !important; grid-template-columns:repeat(auto-fill,minmax(285px,1fr)) !important; gap:12px !important; border:0 !important; }
body.page-h_carwash_sales_report.sr2 .sub-col { display:grid !important; grid-template-columns:minmax(0,1fr) auto; grid-template-areas:"title total" "rows rows" "add add"; align-content:start; background:var(--card) !important; border:1px solid var(--line) !important; border-radius:14px !important; padding:12px 14px 6px !important; transition:border-color .15s, box-shadow .15s; }
body.page-h_carwash_sales_report.sr2 .sub-col:focus-within { border-color:var(--acc) !important; box-shadow:0 0 0 3px var(--ring); }
body.page-h_carwash_sales_report.sr2 .sr-section .sub-grid .sub-col:nth-child(n) .sub-col-title { grid-area:title; background:none !important; color:var(--ink) !important; padding:0 !important; margin:0 0 8px !important; border:0 !important; font:800 .72rem var(--f) !important; letter-spacing:.05em !important; text-transform:uppercase; display:flex !important; align-items:center; justify-content:flex-start !important; text-align:left !important; gap:8px; align-self:center; box-shadow:none !important; border-radius:0 !important; }
body.page-h_carwash_sales_report.sr2 .sub-col-title::before { content:''; width:9px; height:9px; border-radius:50%; background:var(--acc); flex:none; }
body.page-h_carwash_sales_report.sr2 .sub-col.sr2-out .sub-col-title::before { background:var(--neg); }
body.page-h_carwash_sales_report.sr2 .sub-col-hdr { display:none !important; }
body.page-h_carwash_sales_report.sr2 .sub-rows { grid-area:rows; }
body.page-h_carwash_sales_report.sr2 .sub-row { display:grid !important; grid-template-columns:minmax(0,1fr) 98px 22px !important; gap:6px; align-items:center; border:0 !important; border-top:1px solid var(--line) !important; background:none !important; padding:3px 0 !important; }
body.page-h_carwash_sales_report.sr2 .sub-row:hover { background:none !important; }
body.page-h_carwash_sales_report.sr2 .sub-inp { background:transparent !important; border:1px solid transparent !important; border-radius:8px !important; color:var(--ink) !important; font:600 .8rem var(--f) !important; padding:6px 7px !important; box-shadow:none !important; }
body.page-h_carwash_sales_report.sr2 .sub-inp.num { text-align:right; font-family:var(--m) !important; }
body.page-h_carwash_sales_report.sr2 .sub-inp::placeholder { color:var(--mut); opacity:.55; font-weight:500; }
body.page-h_carwash_sales_report.sr2 .sub-inp:hover { background:var(--inp) !important; }
body.page-h_carwash_sales_report.sr2 .sub-inp:focus { background:var(--inp) !important; border-color:var(--acc) !important; box-shadow:0 0 0 3px var(--ring) !important; }
body.page-h_carwash_sales_report.sr2 .sub-col .btn-del-row { opacity:0; width:22px; height:22px; padding:0 !important; border-radius:50% !important; background:var(--negbg) !important; color:var(--neg) !important; font-size:.6rem; margin:0 !important; transition:opacity .15s; }
body.page-h_carwash_sales_report.sr2 .sub-row:hover .btn-del-row, body.page-h_carwash_sales_report.sr2 .sub-row:focus-within .btn-del-row { opacity:1; }
body.page-h_carwash_sales_report.sr2 .sub-col .btn-add-row { grid-area:add; font-size:0 !important; background:none !important; color:var(--mut) !important; border:0 !important; border-top:1px dashed var(--line) !important; border-radius:0 !important; box-shadow:none !important; margin:2px 0 0 !important; padding:9px 2px 8px !important; text-align:left; width:100%; transform:none !important; }
body.page-h_carwash_sales_report.sr2 .sub-col .btn-add-row::before { content:'＋ add a line…'; font:600 .74rem var(--f); }
body.page-h_carwash_sales_report.sr2 .sub-col .btn-add-row:hover { color:var(--acc) !important; }
body.page-h_carwash_sales_report.sr2 .sub-footer { display:contents !important; }
body.page-h_carwash_sales_report.sr2 .sub-footer span { border:0 !important; padding:0 !important; background:none !important; }
body.page-h_carwash_sales_report.sr2 .sub-footer span:first-child { display:none; }
body.page-h_carwash_sales_report.sr2 .sub-footer span:last-child { grid-area:total; align-self:center; margin:0 0 8px; font:800 .78rem var(--m) !important; color:var(--acc) !important; background:var(--accbg) !important; padding:3px 9px !important; border-radius:8px; }
body.page-h_carwash_sales_report.sr2 .sub-col.sr2-out .sub-footer span:last-child { color:var(--neg) !important; background:var(--negbg) !important; }

/* ── dine-in ── */
body.page-h_carwash_sales_report.sr2 .sr-section.sr2-dine { background:var(--card) !important; border:1px solid var(--line) !important; border-radius:14px !important; overflow:hidden !important; }
body.page-h_carwash_sales_report.sr2 .sr2-dine .sr-section-title { display:none !important; background:none !important; color:var(--ink) !important; font:800 .8rem var(--f) !important; letter-spacing:.12em !important; padding:13px 16px !important; }
body.page-h_carwash_sales_report.sr2 .di-table { border-collapse:separate !important; border-spacing:0; width:100% !important; min-width:0 !important; table-layout:fixed; }
body.page-h_carwash_sales_report.sr2 .di-table th:last-child, body.page-h_carwash_sales_report.sr2 .di-table td:last-child { width:42px; }
body.page-h_carwash_sales_report.sr2 .di-table thead tr:nth-child(2) { display:none; }
body.page-h_carwash_sales_report.sr2 .di-table th { background:var(--inp) !important; color:var(--mut) !important; font:800 .6rem var(--f) !important; letter-spacing:.09em; text-transform:uppercase; padding:9px 6px !important; white-space:normal !important; overflow-wrap:anywhere; line-height:1.25; font-size:.56rem !important; border:0 !important; border-top:1px solid var(--line) !important; border-bottom:1px solid var(--line) !important; text-align:right !important; }
body.page-h_carwash_sales_report.sr2 .di-table td { background:transparent !important; border:0 !important; border-bottom:1px solid var(--line) !important; padding:3px 6px !important; color:var(--ink) !important; }
body.page-h_carwash_sales_report.sr2 .di-table tbody tr:hover td { background:var(--inp) !important; }
body.page-h_carwash_sales_report.sr2 .di-inp { background:var(--inp) !important; border:1px solid var(--line) !important;  color:var(--ink) !important; font:600 .82rem var(--m) !important; text-align:right; border-radius:8px; padding:7px 8px !important; width:100% !important; box-shadow:none !important; }
body.page-h_carwash_sales_report.sr2 .di-inp:hover { border-color:var(--mut) !important; }
body.page-h_carwash_sales_report.sr2 .di-inp:focus { background:var(--card) !important; border-color:var(--acc) !important; box-shadow:0 0 0 3px var(--ring) !important; }
body.page-h_carwash_sales_report.sr2 .di-table tfoot td { background:var(--accbg) !important; color:var(--acc) !important; font:800 .82rem var(--m) !important; text-align:right !important; padding:10px 12px !important; border:0 !important; }
body.page-h_carwash_sales_report.sr2 .di-table tfoot tr:last-child td { background:var(--hero2) !important; background-image:none !important; color:#fff !important; font-size:.95rem !important; }
body.page-h_carwash_sales_report.sr2 .di-table tfoot td.grand-total { text-align:right !important; }
body.page-h_carwash_sales_report.sr2 .di-table tfoot td.total-label { text-align:left !important; letter-spacing:.14em; font-family:var(--f) !important; }
body.page-h_carwash_sales_report.sr2 .di-table .btn-del-row { background:var(--negbg) !important; color:var(--neg) !important; border-radius:50% !important; width:22px; height:22px; padding:0 !important; opacity:.35; }
body.page-h_carwash_sales_report.sr2 .di-table tr:hover .btn-del-row { opacity:1; }
body.page-h_carwash_sales_report.sr2 .sr2-dine > .btn-add-row { display:block; width:calc(100% - 24px); margin:10px 12px 12px !important; background:none !important; color:var(--mut) !important; border:1px dashed var(--line) !important; border-radius:10px !important; padding:9px !important; font:700 .74rem var(--f) !important; box-shadow:none !important; }
body.page-h_carwash_sales_report.sr2 .sr2-dine > .btn-add-row:hover { color:var(--acc) !important; border-color:var(--acc) !important; }

/* ── layout: summary rail on the LEFT, always fits the screen (no scrolling) | main ── */
body.page-h_carwash_sales_report.sr2 .cw-main-grid { display:grid !important; grid-template-columns:392px minmax(0,1fr); gap:18px; align-items:start; }
body.page-h_carwash_sales_report.sr2 .cw-main-grid .sr-main { order:1 !important; min-width:0; }
body.page-h_carwash_sales_report.sr2 .cw-main-grid .sr-wrap { order:-1 !important; flex:none !important; width:auto !important; max-width:none !important; margin:0 !important; position:sticky !important; top:12px !important; height:calc(100vh - 104px); max-height:none !important; overflow:hidden !important; border-radius:18px !important; container-type:size; }
@media (max-width:1180px) { body.page-h_carwash_sales_report.sr2 .cw-main-grid { grid-template-columns:1fr; } body.page-h_carwash_sales_report.sr2 .cw-main-grid .sr-wrap { order:0 !important; position:static !important; height:auto !important; container-type:normal; overflow:visible !important; } }

/* ── summary rail (sizes scale with the rail's height so every row is visible at once) ── */
body.page-h_carwash_sales_report.sr2 .cw-main-grid .sr-card { height:100% !important; display:flex !important; flex-direction:column; gap:.8cqh; background:transparent !important; border:0 !important; box-shadow:none !important; overflow:hidden !important; border-radius:0 !important; }
body.page-h_carwash_sales_report.sr2 .sr-title-row { display:none !important; }
body.page-h_carwash_sales_report.sr2 .sr2-hero { flex:0 0 auto; background:linear-gradient(160deg,var(--hero1),var(--hero2)); color:#e2e8f0; border-radius:14px; padding:1.5cqh 14px 1.6cqh; box-shadow:0 10px 26px rgba(15,23,42,.2); }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr2-cap { display:flex; justify-content:flex-start; gap:8px; font:800 clamp(.5rem,1.2cqh,.62rem) var(--f); letter-spacing:.14em; text-transform:uppercase; color:#fca5a5; margin-bottom:.4cqh; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row { min-height:0 !important; flex:none !important; background:none !important; border:0 !important; padding:0 !important; overflow:visible !important; gap:8px; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-label { text-align:left !important; padding:0 !important; color:#cbd5e1 !important; font:600 clamp(.62rem,1.55cqh,.78rem) var(--f) !important; font-style:normal !important; flex:1; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-label span { display:inline !important; font-size:.6rem !important; opacity:.7; color:#cbd5e1 !important; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-value-wrap { width:auto !important; flex:none; display:block !important; align-self:auto !important; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-note { display:none; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.net { display:block !important; margin:0 0 .8cqh !important; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.net .sr-label { display:block; flex:none; font:700 clamp(.56rem,1.3cqh,.7rem) var(--f) !important; color:#94a3b8 !important; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.net .sr-value-wrap { width:100% !important; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.net .sr-input { width:100%; background:none !important; border:0 !important; padding:0 !important; height:auto !important; max-height:none !important; min-height:0 !important; text-align:left !important; color:#fff !important; -webkit-text-fill-color:#fff !important; font:800 clamp(1.3rem,4.6cqh,2.05rem) var(--m) !important; letter-spacing:-.02em; line-height:1.1; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.coh { display:flex !important; align-items:center; margin:0 0 .7cqh !important; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.coh .sr-input { width:128px; height:clamp(24px,3.7cqh,34px) !important; max-height:none !important; background:rgba(255,255,255,.1) !important; border:1px solid rgba(255,255,255,.22) !important; border-radius:9px !important; color:#fff !important; -webkit-text-fill-color:#fff !important; text-align:right !important; padding:0 10px !important; font:700 clamp(.7rem,1.8cqh,.9rem) var(--m) !important; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.coh .sr-input:focus { border-color:#fca5a5 !important; box-shadow:0 0 0 3px rgba(125,211,200,.25) !important; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.coh .sr-input::placeholder { color:rgba(255,255,255,.4); }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.short { display:flex !important; align-items:center; padding:clamp(5px,1.1cqh,10px) 12px !important; border-radius:11px !important; background:#065f46 !important; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.short[data-state=short] { background:#9f1239 !important; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.short[data-state=over] { background:#92400e !important; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.short .sr-label { color:#fff !important; font:800 clamp(.54rem,1.3cqh,.66rem) var(--f) !important; letter-spacing:.12em; text-transform:uppercase; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.short .sr-value-wrap { display:flex !important; align-items:center; gap:10px; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.short .sr-input { width:110px; background:none !important; border:0 !important; padding:0 !important; height:auto !important; max-height:none !important; text-align:right !important; color:#fff !important; -webkit-text-fill-color:#fff !important; font:800 clamp(.85rem,2.4cqh,1.15rem) var(--m) !important; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.short .sr-value-wrap::after { content:'✓ Tally'; font:800 .72rem var(--f); color:#d1fae5; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.short[data-state=short] .sr-value-wrap::after { content:'Short'; color:#ffe4e6; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.short[data-state=over] .sr-value-wrap::after { content:'Over'; color:#fef3c7; }

body.page-h_carwash_sales_report.sr2 .sr2-g { flex:var(--n,4) 1 0; min-height:0; display:flex; flex-direction:column; background:var(--card); border:1px solid var(--line); border-radius:12px; margin:0; overflow:hidden; }
body.page-h_carwash_sales_report.sr2 .sr2-gh { flex:0 0 auto; display:flex; align-items:center; gap:8px; padding:clamp(3px,.8cqh,8px) 12px; background:var(--inp); border-bottom:1px solid var(--line); font:800 clamp(.5rem,1.15cqh,.62rem) var(--f); letter-spacing:.12em; text-transform:uppercase; color:var(--mut); }
body.page-h_carwash_sales_report.sr2 .sr2-gh span { margin-left:auto; font:800 clamp(.58rem,1.4cqh,.74rem) var(--m); letter-spacing:0; text-transform:none; color:var(--acc); }
body.page-h_carwash_sales_report.sr2 .sr2-gh.neg span { color:var(--neg); }
body.page-h_carwash_sales_report.sr2 .sr2-g .sr-row { display:flex !important; align-items:center !important; flex:1 1 0 !important; min-height:0 !important; padding:0 12px !important; gap:10px !important; background:transparent !important; border:0 !important; border-bottom:1px solid var(--line) !important; overflow:hidden !important; }
body.page-h_carwash_sales_report.sr2 .sr2-g .sr-row:last-child { border-bottom:0 !important; }
body.page-h_carwash_sales_report.sr2 .sr2-g .sr-label { text-align:left !important; padding:0 !important; color:var(--ink) !important; font:600 clamp(.58rem,1.55cqh,.8rem)/1.1 var(--f) !important; font-style:normal !important; flex:1; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
body.page-h_carwash_sales_report.sr2 .sr2-g .sr-label span { display:none !important; }
@container (min-height: 900px) { body.page-h_carwash_sales_report.sr2 .sr2-g .sr-label span { display:inline !important; font:500 .62rem var(--f) !important; color:var(--mut) !important; margin-left:4px; } }
body.page-h_carwash_sales_report.sr2 .sr2-g .sr-value-wrap { width:auto !important; flex:none; display:flex !important; align-items:center; align-self:stretch !important; }
body.page-h_carwash_sales_report.sr2 .sr2-g .sr-input.readout { width:118px; background:transparent !important; border:0 !important; box-shadow:none !important; padding:0 !important; height:auto !important; max-height:none !important; min-height:0 !important; text-align:right !important; color:var(--ink) !important; -webkit-text-fill-color:var(--ink) !important; font:700 clamp(.6rem,1.6cqh,.85rem) var(--m) !important; }
body.page-h_carwash_sales_report.sr2 .sr2-g .sr-row.pink-val .sr-input.readout { color:var(--neg) !important; -webkit-text-fill-color:var(--neg) !important; }
body.page-h_carwash_sales_report.sr2 .sr2-g .sr-input:not(.readout) { width:116px; height:min(82%,30px) !important; max-height:none !important; min-height:16px !important; background:var(--inp) !important; border:1.5px solid var(--acc) !important; border-radius:8px !important; padding:0 10px !important; text-align:right !important; color:var(--ink) !important; -webkit-text-fill-color:var(--ink) !important; font:700 clamp(.62rem,1.6cqh,.85rem) var(--m) !important; box-shadow:none !important; }
body.page-h_carwash_sales_report.sr2 .sr2-g .sr-input:not(.readout):focus { box-shadow:0 0 0 3px var(--ring) !important; }
body.page-h_carwash_sales_report.sr2 .sr2-g .sr-note { display:none; }
body.page-h_carwash_sales_report.sr2 .cw-main-grid .sr-wrap .sr2-rem { flex:2.2 1 0; min-height:44px; display:flex; flex-direction:column; background:var(--card); border:1px solid var(--line); border-radius:12px; padding:.8cqh 12px 1cqh; margin:0; }
body.page-h_carwash_sales_report.sr2 .sr2-rem label { flex:none; color:var(--mut) !important; font:800 clamp(.5rem,1.15cqh,.62rem) var(--f) !important; letter-spacing:.12em; text-transform:uppercase; margin:0 0 .5cqh !important; }
body.page-h_carwash_sales_report.sr2 .sr2-rem textarea { flex:1; min-height:0; resize:none !important; background:var(--inp) !important; color:var(--ink) !important; border:1px solid var(--line) !important; border-radius:9px !important; font:500 clamp(.6rem,1.5cqh,.8rem)/1.35 var(--f) !important; padding:6px 9px !important; width:100%; box-sizing:border-box; }
body.page-h_carwash_sales_report.sr2 .sr2-rem textarea:focus { border-color:var(--acc) !important; box-shadow:0 0 0 3px var(--ring) !important; }
@media (max-width:1180px) {
  body.page-h_carwash_sales_report.sr2 .cw-main-grid .sr-card { height:auto !important; }
  body.page-h_carwash_sales_report.sr2 .sr2-g { flex:none; } body.page-h_carwash_sales_report.sr2 .sr2-g .sr-row { flex:none !important; min-height:34px !important; }
  body.page-h_carwash_sales_report.sr2 .sr2-rem { min-height:110px; }
}
body.page-h_carwash_sales_report.sr2 .locked-banner { border-radius:12px; }
body.page-h_carwash_sales_report.sr2 #replenRow[style*="display: none"], body.page-h_carwash_sales_report.sr2 #replenRow[style*="display:none"] { display:none !important; }

/* ── entry boxes: coloured header band (no dot), Excel-style Name | Amount row ── */
body.page-h_carwash_sales_report.sr2 .sub-col { grid-template-rows:40px auto auto auto; grid-template-areas:"title total" "hdr hdr" "rows rows" "add add"; padding:0 !important; overflow:hidden; background:linear-gradient(var(--acc) 0 40px, var(--card) 40px) !important; }
body.page-h_carwash_sales_report.sr2 .sub-col.sr2-out { background:linear-gradient(var(--neg) 0 40px, var(--card) 40px) !important; }
body.page-h_carwash_sales_report.sr2 .sr-section .sub-grid .sub-col:nth-child(n) .sub-col-title { color:#fff !important; margin:0 !important; padding:0 14px !important; justify-content:center !important; text-align:center !important; font-size:.8rem !important; letter-spacing:.08em !important; }
body.page-h_carwash_sales_report.sr2 .sub-col-title::before, body.page-h_carwash_sales_report.sr2 .sub-col.sr2-out .sub-col-title::before { display:none !important; content:none !important; }
body.page-h_carwash_sales_report.sr2 .sub-col-hdr { grid-area:hdr; display:grid !important; grid-template-columns:minmax(0,1fr) 98px 22px; gap:6px; padding:7px 12px !important; background:var(--inp) !important; border-bottom:1px solid var(--line) !important; border-top:0 !important; }
body.page-h_carwash_sales_report.sr2 .sub-col-hdr span { font:800 .62rem var(--f) !important; letter-spacing:.1em; text-transform:uppercase; color:var(--mut) !important; border:0 !important; padding:0 !important; background:none !important; text-align:left; }
body.page-h_carwash_sales_report.sr2 .sub-col-hdr span:nth-child(2) { text-align:right; padding-right:8px !important; }
body.page-h_carwash_sales_report.sr2 .sub-rows { padding:2px 12px 0; }
body.page-h_carwash_sales_report.sr2 .sub-row:first-child { border-top:0 !important; }
body.page-h_carwash_sales_report.sr2 .sub-col .btn-add-row { margin:2px 12px 0 !important; padding:9px 2px 8px !important; }
body.page-h_carwash_sales_report.sr2 .sub-footer span:last-child { margin:0 12px 0 0 !important; align-self:center; background:rgba(255,255,255,.22) !important; color:#fff !important; }
body.page-h_carwash_sales_report.sr2 .sub-col.sr2-out .sub-footer span:last-child { background:rgba(255,255,255,.22) !important; color:#fff !important; }
body.page-h_carwash_sales_report.sr2 .sub-col:focus-within { box-shadow:0 0 0 3px var(--ring); }

/* ── Add Row buttons: clearly visible ── */
body.page-h_carwash_sales_report.sr2 .sr2-dine > .btn-add-row { display:flex !important; align-items:center; justify-content:center; width:auto !important; margin:12px 14px 14px auto !important; padding:9px 22px !important; background:var(--acc) !important; color:#fff !important; border:0 !important; border-radius:10px !important; font:800 .8rem var(--f) !important; letter-spacing:.04em; box-shadow:0 2px 6px rgba(0,0,0,.18) !important; cursor:pointer; }
body.page-h_carwash_sales_report.sr2 .sr2-dine > .btn-add-row:hover { filter:brightness(1.1); color:#fff !important; border:0 !important; }
body.page-h_carwash_sales_report.sr2 .di-table th { letter-spacing:.03em !important; font-size:.5rem !important; overflow-wrap:normal !important; word-break:normal !important; hyphens:none; }
body.page-h_carwash_sales_report.sr2 .sr2-cap span + span::before { content:'·'; margin-right:8px; opacity:.7; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr2-cap span + span::before { content:'·'; margin-right:8px; }
body.page-h_carwash_sales_report.sr2 .sr2-hero { flex:0 0 auto; position:relative; z-index:2; }
/* zoomed-out / big numbers: keep typed values fully visible */
body.page-h_carwash_sales_report.sr2 .sr2-g .sr-input:not(.readout) { width:140px !important; min-width:0; font-size:clamp(.74rem,1.5cqh,.9rem) !important; padding:0 8px !important; }
body.page-h_carwash_sales_report.sr2 .sr2-g .sr-input.readout { width:140px !important; font-size:clamp(.74rem,1.5cqh,.9rem) !important; }
body.page-h_carwash_sales_report.sr2 .sr2-g .sr-label { font-size:clamp(.7rem,1.5cqh,.84rem) !important; min-width:0; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.coh .sr-input { width:150px !important; font-size:clamp(.8rem,1.7cqh,.95rem) !important; padding:0 8px !important; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.short .sr-input { width:150px !important; font-size:clamp(.85rem,1.9cqh,1.05rem) !important; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.short .sr-value-wrap { gap:6px; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.short .sr-value-wrap::after { font-size:.62rem; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.net .sr-input { font-size:clamp(1.3rem,3.6cqh,1.9rem) !important; }
/* ── box total: just the number, tinted, under the entries ── */
body.page-h_carwash_sales_report.sr2 .sub-col { grid-template-columns:minmax(0,1fr) !important; grid-template-areas:"title" "hdr" "rows" "total" "add" !important; grid-template-rows:40px auto auto auto auto !important; }
body.page-h_carwash_sales_report.sr2 .sub-footer span:last-child, body.page-h_carwash_sales_report.sr2 .sub-col.sr2-out .sub-footer span:last-child { grid-area:total; display:block !important; text-align:right; margin:6px 12px 0 !important; padding:7px 12px !important; border-radius:8px !important; background:var(--accbg) !important; color:var(--acc) !important; font:800 .95rem var(--m) !important; box-shadow:inset 0 0 0 1.5px var(--acc) !important; }
body.page-h_carwash_sales_report.sr2 .sub-col.sr2-out .sub-footer span:last-child { background:var(--negbg) !important; color:var(--neg) !important; box-shadow:inset 0 0 0 1.5px var(--neg) !important; }
body.page-h_carwash_sales_report.sr2 .sub-footer span:last-child::before { content:none !important; }
/* ── Dine-in / extra tables: same coloured title band + readable column headings ── */
body.page-h_carwash_sales_report.sr2 .sr2-dine .sr-section-title { display:flex !important; justify-content:center; align-items:center; background:var(--acc) !important; color:#fff !important; padding:0 14px !important; height:40px; font:800 .8rem var(--f) !important; letter-spacing:.08em !important; text-align:center !important; }
body.page-h_carwash_sales_report.sr2 .sr2-dine.extra-section-col .sr-section-title::before { display:none !important; }
body.page-h_carwash_sales_report.sr2 .di-table th { font-size:.64rem !important; letter-spacing:.06em !important; color:var(--ink) !important; font-weight:800 !important; padding:10px 6px !important; text-align:center !important; }
/* ═══ calmer, cleaner polish (final layer) ═══ */
body.page-h_carwash_sales_report.sr2 .sub-col { background:var(--card) !important; border:1px solid var(--line) !important; border-radius:12px !important; box-shadow:0 1px 2px rgba(15,23,42,.05) !important; grid-template-areas:"title" "hdr" "rows" "add" "total" !important; grid-template-rows:auto auto auto auto auto !important; }
body.page-h_carwash_sales_report.sr2 .sub-col.sr2-out { background:var(--card) !important; }
body.page-h_carwash_sales_report.sr2 .sub-col:focus-within { box-shadow:0 0 0 3px var(--ring) !important; border-color:var(--acc) !important; }
body.page-h_carwash_sales_report.sr2 .sr-section .sub-grid .sub-col:nth-child(n) .sub-col-title { background:var(--accbg) !important; color:var(--acc) !important; justify-content:flex-start !important; text-align:left !important; padding:11px 14px !important; font-size:.72rem !important; letter-spacing:.09em !important; border-bottom:1px solid var(--line) !important; }
body.page-h_carwash_sales_report.sr2 .sr-section .sub-grid .sub-col.sr2-out:nth-child(n) .sub-col-title { background:var(--negbg) !important; color:var(--neg) !important; }
body.page-h_carwash_sales_report.sr2 .sub-col-hdr { background:transparent !important; padding:8px 14px 2px !important; }
body.page-h_carwash_sales_report.sr2 .sub-rows { padding:2px 14px 0 !important; }
body.page-h_carwash_sales_report.sr2 .sub-col .btn-add-row { margin:2px 14px 6px !important; }
body.page-h_carwash_sales_report.sr2 .sub-footer span:last-child, body.page-h_carwash_sales_report.sr2 .sub-col.sr2-out .sub-footer span:last-child { grid-area:total; margin:0 !important; padding:10px 14px !important; border-radius:0 !important; box-shadow:none !important; border-top:1px solid var(--line) !important; background:var(--accbg) !important; color:var(--acc) !important; font:800 1.02rem var(--m) !important; text-align:right; }
body.page-h_carwash_sales_report.sr2 .sub-col.sr2-out .sub-footer span:last-child { background:var(--negbg) !important; color:var(--neg) !important; }
/* dine-in + extra tables */
body.page-h_carwash_sales_report.sr2 .sr2-dine .sr-section-title { background:var(--accbg) !important; color:var(--acc) !important; justify-content:flex-start !important; text-align:left !important; height:auto; padding:11px 16px !important; font-size:.72rem !important; letter-spacing:.09em !important; border-bottom:1px solid var(--line) !important; }
body.page-h_carwash_sales_report.sr2 .di-table th { background:transparent !important; color:var(--mut) !important; font-size:.62rem !important; font-weight:700 !important; text-transform:uppercase; border-bottom:1px solid var(--line) !important; }
body.page-h_carwash_sales_report.sr2 .di-table tfoot tr:first-child td { background:var(--inp) !important; color:var(--ink) !important; font-size:.8rem !important; padding:8px 12px !important; }
body.page-h_carwash_sales_report.sr2 .di-table tfoot tr:last-child td { background:var(--accbg) !important; background-image:none !important; color:var(--acc) !important; font-size:1rem !important; padding:10px 12px !important; border-top:1px solid var(--line) !important; }
body.page-h_carwash_sales_report.sr2 .di-table tfoot td.total-label { color:var(--acc) !important; }
body.page-h_carwash_sales_report.sr2 .sr2-dine > .btn-add-row { padding:8px 18px !important; font-size:.76rem !important; border-radius:8px !important; box-shadow:none !important; }
/* darker title bars */
body.page-h_carwash_sales_report.sr2 .sr-section .sub-grid .sub-col:nth-child(n) .sub-col-title, body.page-h_carwash_sales_report.sr2 .sr2-dine .sr-section-title { background:var(--acc) !important; color:#fff !important; border-bottom:0 !important; }
body.page-h_carwash_sales_report.sr2 .sr-section .sub-grid .sub-col.sr2-out:nth-child(n) .sub-col-title { background:var(--neg) !important; color:#fff !important; }
body.page-h_carwash_sales_report.sr2-dark .sr-section .sub-grid .sub-col:nth-child(n) .sub-col-title, body.page-h_carwash_sales_report.sr2-dark .sr2-dine .sr-section-title, body.page-h_carwash_sales_report.sr2-dark .sr-section .sub-grid .sub-col.sr2-out:nth-child(n) .sub-col-title { color:#0b1210 !important; }
/* Gross Sales highlighted */
body.page-h_carwash_sales_report.sr2 .sr2-g .sr-row:has(#gross_sales) { background:var(--accbg) !important; box-shadow:inset 4px 0 0 var(--acc); }
body.page-h_carwash_sales_report.sr2 .sr2-g .sr-row:has(#gross_sales) .sr-label { color:var(--acc) !important; font-weight:800 !important; }
body.page-h_carwash_sales_report.sr2 .sr2-g .sr-row:has(#gross_sales) .sr-input.readout { color:var(--acc) !important; -webkit-text-fill-color:var(--acc) !important; font-weight:800 !important; font-size:clamp(.82rem,1.8cqh,1rem) !important; }
/* Summary heading on top, Cash Replenishment hidden (still calculated) */
body.page-h_carwash_sales_report.sr2 .sr2-sumhead { flex:0 0 auto; display:flex; align-items:center; gap:8px; padding:clamp(5px,1.1cqh,9px) 14px; border-radius:10px; background:linear-gradient(160deg,var(--hero1),var(--hero2)); color:#fff; font:800 clamp(.56rem,1.3cqh,.7rem) var(--f); letter-spacing:.14em; text-transform:uppercase; }
body.page-h_carwash_sales_report.sr2 .sr2-sumhead span + span::before { content:'·'; margin-right:8px; }
body.page-h_carwash_sales_report.sr2 #replenRow { display:none !important; }
/* entry boxes laid out in rows of 4 like the Excel listing (2 per row on smaller screens) */
body.page-h_carwash_sales_report.sr2 .sub-grid { grid-template-columns:repeat(2,minmax(0,1fr)) !important; }
@media (min-width:1750px) { body.page-h_carwash_sales_report.sr2 .sub-grid { grid-template-columns:repeat(4,minmax(0,1fr)) !important; } }
/* Excel arrangement: 5 across on wide screens (Marketing | Grab | Expenses | Late | Advance Deposit), 2nd row Advance Payment | GC Sponsorship | GC Sold */
body.page-h_carwash_sales_report.sr2 .sub-grid.sr2-xl { grid-template-columns:repeat(2,minmax(0,1fr)) !important; align-items:start; }
body.page-h_carwash_sales_report.sr2 .sub-grid.sr2-xl .extra-section-col { margin:0 !important; min-width:0; }
@media (min-width:1150px) { body.page-h_carwash_sales_report.sr2 .sub-grid.sr2-xl { grid-template-columns:repeat(3,minmax(0,1fr)) !important; } }
@media (min-width:1700px) {
  body.page-h_carwash_sales_report.sr2 .sub-grid.sr2-xl { grid-template-columns:repeat(4,minmax(0,1fr)) minmax(0,1.55fr) !important; }
  body.page-h_carwash_sales_report.sr2 .sr2-xl .sub-col[data-section=marketing_pullout] { grid-column:1; grid-row:1; }
  body.page-h_carwash_sales_report.sr2 .sr2-xl .sub-col[data-section=grab]              { grid-column:2; grid-row:1; }
  body.page-h_carwash_sales_report.sr2 .sr2-xl .sub-col[data-section=expenses]          { grid-column:3; grid-row:1; }
  body.page-h_carwash_sales_report.sr2 .sr2-xl .sub-col[data-section=late_payment]      { grid-column:4; grid-row:1; }
  body.page-h_carwash_sales_report.sr2 .sr2-xl .extra-section-col[data-xsec=advance_deposit] { grid-column:5; grid-row:1; }
  body.page-h_carwash_sales_report.sr2 .sr2-xl .sub-col[data-section=advance_payment]   { grid-column:1; grid-row:2; }
  body.page-h_carwash_sales_report.sr2 .sr2-xl .sub-col[data-section=gc_sponsorship]    { grid-column:2; grid-row:2; }
  body.page-h_carwash_sales_report.sr2 .sr2-xl .sub-col[data-section=gc_sold]           { grid-column:3; grid-row:2; }
}
/* ── 5 boxes side by side: Name | Amount | ✕ always stay on ONE line (compact, never wrapped underneath) ── */
body.page-h_carwash_sales_report.sr2 .sr2-xl .sub-rows { padding:2px 8px 0 !important; }
body.page-h_carwash_sales_report.sr2 .sr2-xl .sub-row { display:grid !important; grid-template-columns:minmax(0,1fr) 80px 18px !important; gap:4px !important; padding:4px 0 !important; align-items:center; }
body.page-h_carwash_sales_report.sr2 .sr2-xl .sub-col-hdr { grid-template-columns:minmax(0,1fr) 80px 18px !important; gap:4px !important; padding:8px 8px 2px !important; }
body.page-h_carwash_sales_report.sr2 .sr2-xl .sub-inp { width:100% !important; min-width:0 !important; background:var(--inp) !important; border:1px solid var(--line) !important; border-radius:6px !important; padding:6px 5px !important; font-size:.76rem !important; text-overflow:ellipsis; }
body.page-h_carwash_sales_report.sr2 .sr2-xl .sub-inp.num { padding-right:6px !important; }
body.page-h_carwash_sales_report.sr2 .sr2-xl .sub-inp:focus { border-color:var(--acc) !important; }
body.page-h_carwash_sales_report.sr2 .sr2-xl .sub-row .btn-del-row { width:18px !important; height:18px !important; min-width:0 !important; margin:0 !important; padding:0 !important; font-size:.6rem !important; line-height:1 !important; justify-self:center; opacity:1 !important; }
body.page-h_carwash_sales_report.sr2 .sr2-xl .sub-col .btn-add-row { margin:2px 8px 6px !important; }
/* Excel-style placement (wide screens): Marketing Pull Out under Grab; Deposit / Late / Cash-out tall beside it */
@media (min-width:1750px) {
  body.page-h_carwash_sales_report.sr2 #subsec-in .sub-col[data-section=grab] { grid-column:1; grid-row:1; }
  body.page-h_carwash_sales_report.sr2 #subsec-in .sub-col[data-section=marketing_pullout] { grid-column:1; grid-row:2; }
  body.page-h_carwash_sales_report.sr2 #subsec-in .sub-col[data-section=deposit_card] { grid-column:2; grid-row:1 / span 2; }
  body.page-h_carwash_sales_report.sr2 #subsec-in .sub-col[data-section=late_payment] { grid-column:3; grid-row:1 / span 2; }
  body.page-h_carwash_sales_report.sr2 #subsec-in .sub-col[data-section=cash_out_interest] { grid-column:4; grid-row:1 / span 2; }
}
body.page-h_carwash_sales_report.sr2 #subsec-in { align-items:start !important; }


/* Excel-style block selection: make the blue selection clearly visible (drag across boxes) */
html body.page-h_carwash_sales_report.sr2 input.xl-sel.xl-sel { background:rgba(59,130,246,.22) !important; box-shadow:inset 0 0 0 1.5px #3b82f6 !important; border-radius:4px !important; transition:none !important; }
html body.page-h_carwash_sales_report.sr2 input.xl-selhi.xl-selhi { background:rgba(59,130,246,.10) !important; box-shadow:inset 0 0 0 2px #2563eb !important; transition:none !important; }
html body.page-h_carwash_sales_report.sr2 input.xl-pv.xl-pv { background:rgba(59,130,246,.08) !important; outline:1.5px dashed #3b82f6 !important; outline-offset:-1.5px; }
html body.page-h_carwash_sales_report.sr2 #xlFill { width:10px !important; height:10px !important; background:#2563eb !important; border:2px solid #fff !important; border-radius:2px; z-index:60 !important; }
body.page-h_carwash_sales_report.sr2.xl-dragging, body.page-h_carwash_sales_report.sr2.xl-dragging * { user-select:none !important; cursor:cell !important; }

/* Undo / Redo buttons */
body.page-h_carwash_sales_report.sr2 .sr-undo-btn { order:7; height:40px; display:inline-flex !important; align-items:center; background:var(--card) !important; color:var(--ink) !important; border:1px solid var(--line) !important; border-radius:12px !important; padding:0 14px !important; font:700 .78rem var(--f) !important; cursor:pointer; }
body.page-h_carwash_sales_report.sr2 .sr-undo-btn:hover:not(:disabled) { border-color:var(--acc) !important; color:var(--acc) !important; }
body.page-h_carwash_sales_report.sr2 .sr-undo-btn:disabled { opacity:.4; cursor:default; }

/* ── H branch: red identity, amber for deductions ── */
body.page-h_carwash_sales_report.sr2-light { --acc:#b91c1c; --accbg:#fee2e2; --neg:#b45309; --negbg:#fef3c7; --hero1:#1f1112; --hero2:#5b1522; --ring:rgba(185,28,28,.2); }
body.page-h_carwash_sales_report.sr2-dark  { --bg:#140d0d; --card:#1e1414; --ink:#f3e8e6; --mut:#b49e99; --line:#3a2626; --inp:#170f0f; --acc:#f87171; --accbg:#3a1517; --neg:#fbbf24; --negbg:#3a2a0a; --hero1:#1a0b0c; --hero2:#4a1219; --ring:rgba(248,113,113,.28); }
body.page-h_carwash_sales_report.sr2 .sr2-rem textarea, body.page-h_carwash_sales_report.sr2 .sr2-rem textarea:hover { box-shadow:none !important; }
body.page-h_carwash_sales_report.sr2 .sr2-rem textarea:focus { box-shadow:0 0 0 3px var(--ring) !important; }
body.page-h_carwash_sales_report.sr2 .sr2-g .sr-input:not(.readout):hover { box-shadow:none !important; }
/* Opening / Closing cashier pills sit in the top bar */
body.page-h_carwash_sales_report.sr2 .sr2-bar .sr-oc-bar { display:contents !important; }
body.page-h_carwash_sales_report.sr2 .sr2-bar .sr-oc-field { order:4; flex:1 1 190px; max-width:250px; min-width:0; margin:0 !important; padding:0 12px !important; height:40px; background:var(--card) !important; border:1px solid var(--line) !important; border-radius:12px; display:flex !important; align-items:center; gap:8px !important; }
body.page-h_carwash_sales_report.sr2 .sr-oc-field label { font:700 .62rem var(--f) !important; letter-spacing:.12em; text-transform:uppercase; color:var(--mut) !important; white-space:nowrap; margin:0 !important; }
body.page-h_carwash_sales_report.sr2 .sr-oc-field input { flex:1; min-width:0; background:transparent !important; border:0 !important; box-shadow:none !important; color:var(--ink) !important; font:600 .88rem var(--f) !important; padding:0 !important; height:100%; outline:none; }
body.page-h_carwash_sales_report.sr2 .sr-oc-field:focus-within { border-color:var(--acc) !important; box-shadow:0 0 0 3px var(--ring) !important; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.coh .sr-input, body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.coh .sr-input:hover { box-shadow:none !important; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-row.coh .sr-input:focus { box-shadow:0 0 0 3px rgba(252,165,165,.3) !important; border-color:#fca5a5 !important; }
body.page-h_carwash_sales_report.sr2 .sr2-hero .sr-label span { display:none !important; }
body.page-h_carwash_sales_report.sr2 .di-table th { letter-spacing:.03em !important; font-size:.5rem !important; overflow-wrap:normal !important; word-break:normal !important; hyphens:none; }
body.page-h_carwash_sales_report.sr2 #di-table thead tr:first-child th:nth-child(4) { width:24%; }
/* Advance Deposit / Bar Sales tables as cards */
body.page-h_carwash_sales_report.sr2 .extra-sections-row { display:grid !important; grid-template-columns:repeat(auto-fit,minmax(340px,1fr)); gap:12px !important; margin:0 0 16px !important; }
body.page-h_carwash_sales_report.sr2 .extra-sections-row .sr-section.sr2-dine { margin:0 !important; }
body.page-h_carwash_sales_report.sr2 .sr2-dine.extra-section-col .sr-section-title { display:flex !important; align-items:center; gap:8px; text-align:left !important; }
body.page-h_carwash_sales_report.sr2 .sr2-dine.extra-section-col .sr-section-title::before { content:''; width:9px; height:9px; border-radius:50%; background:var(--acc); }
body.page-h_carwash_sales_report.sr2 .extra-table th:first-child, body.page-h_carwash_sales_report.sr2 .extra-table td:first-child { width:34%; }
body.page-h_carwash_sales_report.sr2 .extra-table { table-layout:fixed; }
body.page-h_carwash_sales_report.sr2 .extra-table .di-inp.txt { text-align:left; font-family:var(--f) !important; }

/* ═══ Carwash-specific layout on top of the H skin ═══ */
body.page-h_carwash_sales_report.sr2 .cw-main-grid { display:grid !important; grid-template-columns:372px 292px minmax(0,1fr) !important; grid-template-areas:"sum cash main"; gap:18px !important; align-items:start; }
body.page-h_carwash_sales_report.sr2 .cw-main-grid > .cw-col-sum  { grid-area:sum; order:0 !important; }
body.page-h_carwash_sales_report.sr2 .cw-main-grid > .cw-col-cash { grid-area:cash; min-width:0; }
body.page-h_carwash_sales_report.sr2 .cw-main-grid > .cw-col-main { grid-area:main; min-width:0; }
@media (max-width:2049px) { body.page-h_carwash_sales_report.sr2 .cw-main-grid { grid-template-columns:372px minmax(0,1fr) !important; grid-template-areas:"sum main" "sum cash"; } }
@media (max-width:1180px) { body.page-h_carwash_sales_report.sr2 .cw-main-grid { grid-template-columns:1fr !important; grid-template-areas:"sum" "main" "cash"; } }
body.page-h_carwash_sales_report.sr2 .cw-main-grid > .sr-wrap { height:min(calc(100vh - 104px), 760px); }
@media (max-width:1180px) { body.page-h_carwash_sales_report.sr2 .cw-main-grid > .sr-wrap { height:auto; } }
/* Cash Breakdown sits directly below the Summary Report (left column) */
body.page-h_carwash_sales_report.sr2 .cw-main-grid { grid-template-columns:372px minmax(0,1fr) !important; grid-template-areas:"left main" !important; }
body.page-h_carwash_sales_report.sr2 .cw-main-grid > .cw-col-left { grid-area:left; min-width:0; display:flex; flex-direction:column; gap:16px; }
body.page-h_carwash_sales_report.sr2 .cw-main-grid > .cw-col-main { grid-area:main; }
body.page-h_carwash_sales_report.sr2 .cw-col-left > .cw-col-sum { position:static !important; width:100% !important; flex:none; }
body.page-h_carwash_sales_report.sr2 .cw-col-left > .cw-col-cash { width:100%; }
@media (max-width:1180px) { body.page-h_carwash_sales_report.sr2 .cw-main-grid { grid-template-columns:1fr !important; grid-template-areas:"left" "main" !important; } }
body.page-h_carwash_sales_report.sr2 .sr2-bar .sr-controls { margin:0 !important; }
body.page-h_carwash_sales_report.sr2 .sr2-bar button[onclick="saveAll()"] { display:none !important; }
/* cards (Cash breakdown / Transactions / Marketing) */
body.page-h_carwash_sales_report.sr2 .sr-section.sr2-dine { margin-bottom:16px !important; }
body.page-h_carwash_sales_report.sr2 .sr2-dine .sr-section-title { display:flex !important; align-items:center; gap:8px; }
body.page-h_carwash_sales_report.sr2 .sr2-dine .sr-section-title::before { content:''; width:9px; height:9px; border-radius:50%; background:rgba(255,255,255,.85); }
body.page-h_carwash_sales_report.sr2 .sr2-dine .sr-section-title.dark-gold { background:var(--neg) !important; color:#fff !important; }
body.page-h_carwash_sales_report.sr2-dark .sr2-dine .sr-section-title.dark-gold { color:#140d0d !important; }
/* Transactions table: text columns left, numbers right, sensible widths */
body.page-h_carwash_sales_report.sr2 #tx-table th:nth-child(2), body.page-h_carwash_sales_report.sr2 #tx-table th:nth-child(3), body.page-h_carwash_sales_report.sr2 #tx-table th:nth-child(4), body.page-h_carwash_sales_report.sr2 #tx-table th:nth-child(9), body.page-h_carwash_sales_report.sr2 #tx-table th:nth-child(10) { text-align:left !important; }
body.page-h_carwash_sales_report.sr2 #tx-table th:nth-child(1) { width:42px; text-align:center !important; }
body.page-h_carwash_sales_report.sr2 #tx-table th:nth-child(2) { width:11%; } body.page-h_carwash_sales_report.sr2 #tx-table th:nth-child(3) { width:19%; }
body.page-h_carwash_sales_report.sr2 #tx-table th:nth-child(4) { width:11%; } body.page-h_carwash_sales_report.sr2 #tx-table { table-layout:auto !important; width:100% !important; min-width:0 !important; }
body.page-h_carwash_sales_report.sr2 #tx-table th { white-space:nowrap !important; width:auto; }
body.page-h_carwash_sales_report.sr2 #tx-table th:nth-child(1) { width:42px; text-align:center !important; }
body.page-h_carwash_sales_report.sr2 #tx-table th:nth-child(5), body.page-h_carwash_sales_report.sr2 #tx-table th:nth-child(6), body.page-h_carwash_sales_report.sr2 #tx-table th:nth-child(7), body.page-h_carwash_sales_report.sr2 #tx-table th:nth-child(8) { min-width:80px; white-space:normal !important; }
body.page-h_carwash_sales_report.sr2 #tx-table th:nth-child(9) { min-width:98px; }
body.page-h_carwash_sales_report.sr2 #tx-table td:nth-child(11), body.page-h_carwash_sales_report.sr2 #tx-table th:nth-child(11) { width:40px; }
body.page-h_carwash_sales_report.sr2 #tx-table input.txt, body.page-h_carwash_sales_report.sr2 #tx-table input.tx-service { text-overflow:clip; }
body.page-h_carwash_sales_report.sr2 .di-inp.txt, body.page-h_carwash_sales_report.sr2 .di-inp.tx-service, body.page-h_carwash_sales_report.sr2 select.di-inp { text-align:left !important; font-family:var(--f) !important; }
body.page-h_carwash_sales_report.sr2 .tx-no { color:var(--mut); font:700 .76rem var(--m); }
body.page-h_carwash_sales_report.sr2 .di-inp[readonly] { background:transparent !important; border-color:transparent !important; }
body.page-h_carwash_sales_report.sr2 .di-table tfoot td { white-space:nowrap; }
/* ═══ Transactions: real spreadsheet (Excel-style) grid ═══ */
body.page-h_carwash_sales_report.sr2 { --xl-grid:#c9d0d9; --xl-head:#eef1f5; --xl-sel:#1f7a4d; }
body.page-h_carwash_sales_report.sr2-dark { --xl-grid:#3b4352; --xl-head:#1d232d; --xl-sel:#4ade80; }
body.page-h_carwash_sales_report.sr2 #tx-table { border-collapse:collapse !important; border-spacing:0 !important; border:1px solid var(--xl-grid) !important; table-layout:fixed !important; }
body.page-h_carwash_sales_report.sr2 #tx-table th { background:var(--xl-head) !important; color:var(--ink) !important; border:1px solid var(--xl-grid) !important; text-align:center !important; padding:7px 6px !important; font-size:.6rem !important; font-weight:800 !important; letter-spacing:.04em !important; white-space:normal !important; text-transform:uppercase; }
body.page-h_carwash_sales_report.sr2 #tx-table td { border:1px solid var(--xl-grid) !important; padding:0 !important; height:30px; background:transparent !important; position:relative; }
body.page-h_carwash_sales_report.sr2 #tx-table tbody tr:hover td { background:transparent !important; }
body.page-h_carwash_sales_report.sr2 #tx-table tbody tr:nth-child(even) td { background:rgba(127,127,127,.045) !important; }
/* row-number column looks like Excel's row header */
body.page-h_carwash_sales_report.sr2 #tx-table td.tx-no { background:var(--xl-head) !important; color:var(--mut); font-weight:700; text-align:center !important; width:42px; }
/* inputs fill the whole cell: no boxes, no rounding */
body.page-h_carwash_sales_report.sr2 #tx-table .di-inp { background:transparent !important; border:0 !important; border-radius:0 !important; box-shadow:none !important; height:30px; width:100% !important; padding:0 8px !important; margin:0; outline:0; }
body.page-h_carwash_sales_report.sr2 #tx-table select.di-inp { padding:0 4px !important; appearance:auto; }
body.page-h_carwash_sales_report.sr2 #tx-table .di-inp[readonly] { background:transparent !important; border:0 !important; color:var(--ink) !important; }
body.page-h_carwash_sales_report.sr2 #tx-table .di-inp:hover { border:0 !important; }
/* selected cell = green outline, like Excel */
body.page-h_carwash_sales_report.sr2 #tx-table td:focus-within { outline:2px solid var(--xl-sel); outline-offset:-2px; z-index:1; }
body.page-h_carwash_sales_report.sr2 #tx-table .di-inp:focus { background:var(--card) !important; border:0 !important; box-shadow:none !important; }
/* delete button: small, quiet, centered in its cell */
body.page-h_carwash_sales_report.sr2 #tx-table td:last-child { text-align:center; width:36px; background:var(--xl-head) !important; }
body.page-h_carwash_sales_report.sr2 #tx-table .btn-del-row { width:20px; height:20px; margin:0 auto; border-radius:3px !important; opacity:.5; }
/* total row: bold with a heavier top rule */
body.page-h_carwash_sales_report.sr2 #tx-table tfoot td { border:1px solid var(--xl-grid) !important; border-top:2px solid var(--ink) !important; background:var(--xl-head) !important; color:var(--ink) !important; font:800 .85rem var(--m) !important; padding:7px 8px !important; text-align:right !important; }
body.page-h_carwash_sales_report.sr2 #tx-table tfoot td.total-label { text-align:left !important; letter-spacing:.14em; font-family:var(--f) !important; }
/* Services cell: input + visible ▾ button, and the suggestion list */
body.page-h_carwash_sales_report.sr2 #tx-table td:nth-child(3) .tx-service { padding-right:28px !important; }
body.page-h_carwash_sales_report.sr2 #tx-table input.txt, body.page-h_carwash_sales_report.sr2 #tx-table input.tx-service { text-overflow:clip; white-space:nowrap; }
body.page-h_carwash_sales_report.sr2 #tx-table th { overflow:hidden; word-break:normal !important; overflow-wrap:normal !important; }
body.page-h_carwash_sales_report.sr2 #tx-table input.txt { text-overflow:clip; }
body.page-h_carwash_sales_report.sr2 #tx-table th:nth-child(3), body.page-h_carwash_sales_report.sr2 #tx-table th:nth-child(4) { white-space:nowrap !important; }
body.page-h_carwash_sales_report.sr2 .cw-sd-arrow { position:absolute; right:0; top:0; bottom:0; width:26px; border:0; border-left:1px solid var(--xl-grid); background:var(--xl-head); color:var(--mut); cursor:pointer; font-size:.8rem; line-height:1; padding:0; }
body.page-h_carwash_sales_report.sr2 .cw-sd-arrow:hover { background:var(--accbg); color:var(--acc); }
body.page-h_carwash_sales_report.sr2 #cw-service-dropdown { background:var(--card) !important; color:var(--ink); border:1px solid var(--xl-grid) !important; border-radius:6px !important; min-width:340px; max-height:360px !important; z-index:99999 !important; padding:4px !important; }
body.page-h_carwash_sales_report.sr2 .cw-sd-group { background:var(--xl-head); color:var(--mut) !important; position:sticky; top:-4px; }
body.page-h_carwash_sales_report.sr2 .cw-sd-item { color:var(--ink) !important; border-radius:4px !important; }
body.page-h_carwash_sales_report.sr2 .cw-sd-item:hover, body.page-h_carwash_sales_report.sr2 .cw-sd-item.active { background:var(--accbg) !important; }
body.page-h_carwash_sales_report.sr2 .cw-sd-price { color:var(--acc) !important; }
body.page-h_carwash_sales_report.sr2 .cw-sd-empty { color:var(--mut) !important; }
/* Keep the Excel-style block selection (highlight / Delete / copy / fill handle) visible in the grid */
body.page-h_carwash_sales_report.sr2 #tx-table .di-inp.xl-sel { background-color:rgba(37,99,235,.18) !important; box-shadow:inset 0 0 0 1px rgba(37,99,235,.6) !important; }
body.page-h_carwash_sales_report.sr2 #tx-table .di-inp.xl-selhi { box-shadow:inset 0 0 0 2px #2563eb !important; }
body.page-h_carwash_sales_report.sr2 #tx-table .di-inp.xl-pv { background-color:rgba(37,99,235,.09) !important; outline:1px dashed #2563eb; outline-offset:-1px; }
body.page-h_carwash_sales_report.sr2 #tx-table td:has(.xl-sel) { outline:0 !important; }
body.page-h_carwash_sales_report.sr2 #tx-table td:focus-within:has(.xl-sel) { outline:0 !important; }
body.page-h_carwash_sales_report.sr2 #tx-table .di-inp::selection { background:rgba(37,99,235,.3); }
/* Marketing: compact Particular / Amount, and a wide Staff column so full names are visible */
body.page-h_carwash_sales_report.sr2 .mkt-hdr, body.page-h_carwash_sales_report.sr2 .mkt-row, body.page-h_carwash_sales_report.sr2 .mkt-footer { grid-template-columns:160px 100px minmax(320px,1fr) 110px 34px !important; gap:8px !important; }
body.page-h_carwash_sales_report.sr2 .mkt-row .sub-inp { min-width:0; text-overflow:clip; white-space:nowrap; }
body.page-h_carwash_sales_report.sr2 .mkt-hdr span:nth-child(2), body.page-h_carwash_sales_report.sr2 .mkt-hdr span:nth-child(4) { text-align:right; }
@media (max-width:900px) { body.page-h_carwash_sales_report.sr2 .mkt-hdr, body.page-h_carwash_sales_report.sr2 .mkt-row, body.page-h_carwash_sales_report.sr2 .mkt-footer { grid-template-columns:120px 90px minmax(200px,1fr) 90px 30px !important; } }
/* editable Card Payments box: tinted + dashed amber border so it is obvious it can be typed in */
body.page-h_carwash_sales_report.sr2 .sr-input.cw-editable { background:#fffbeb !important; border:1.5px dashed #d97706 !important; color:#7c2d12 !important; font-weight:800; }
body.page-h_carwash_sales_report.sr2 .sr-input.cw-editable:focus { background:#fff !important; border-style:solid !important; box-shadow:0 0 0 3px rgba(217,119,6,.25) !important; }
body.page-h_carwash_sales_report.sr2-dark .sr-input.cw-editable { background:#2a2110 !important; color:#fcd34d !important; }
/* Marketing rows */
body.page-h_carwash_sales_report.sr2 .mkt-hdr, body.page-h_carwash_sales_report.sr2 .mkt-row { grid-template-columns:160px 100px minmax(320px,1fr) 110px 34px !important; gap:8px; }
body.page-h_carwash_sales_report.sr2 .mkt-hdr { background:var(--inp) !important; border-top:1px solid var(--line); border-bottom:1px solid var(--line) !important; padding:0 12px; }
body.page-h_carwash_sales_report.sr2 .mkt-hdr span { border:0 !important; color:var(--mut) !important; font:800 .56rem var(--f) !important; letter-spacing:.09em; padding:9px 4px !important; }
body.page-h_carwash_sales_report.sr2 .mkt-hdr span:nth-child(2), body.page-h_carwash_sales_report.sr2 .mkt-hdr span:nth-child(4) { text-align:right; }
body.page-h_carwash_sales_report.sr2 .mkt-row { border-bottom:1px solid var(--line) !important; padding:3px 12px; background:none !important; }
body.page-h_carwash_sales_report.sr2 .mkt-row .btn-del-row { margin:0 !important; justify-self:center; }
body.page-h_carwash_sales_report.sr2 .mkt-footer { grid-template-columns:160px 100px minmax(320px,1fr) 110px 34px !important; gap:8px; background:var(--accbg) !important; border:0 !important; padding:0 12px; }
body.page-h_carwash_sales_report.sr2 .mkt-footer span { border:0 !important; color:var(--acc) !important; font:800 .82rem var(--m) !important; padding:10px 4px !important; }
body.page-h_carwash_sales_report.sr2 .mkt-footer span:first-child { font-family:var(--f) !important; letter-spacing:.14em; }
body.page-h_carwash_sales_report.sr2 .mkt-footer span:nth-child(2) { text-align:right; }
/* Total commission chip */
body.page-h_carwash_sales_report.sr2 .total-commission-box { display:flex; align-items:center; justify-content:space-between; gap:14px; background:var(--negbg) !important; border:1px solid var(--line) !important; border-radius:14px !important; padding:12px 16px !important; margin:0 0 16px !important; box-shadow:none !important; }
body.page-h_carwash_sales_report.sr2 .total-commission-box .label { color:var(--neg) !important; font:800 .68rem var(--f) !important; letter-spacing:.1em; }
body.page-h_carwash_sales_report.sr2 .total-commission-box .value { color:var(--neg) !important; font:800 1rem var(--m) !important; }
body.page-h_carwash_sales_report.sr2 .sub-grid#subsec-row1 { grid-template-columns:repeat(2,minmax(0,1fr)) !important; }
body.page-h_carwash_sales_report.sr2 .sub-col .sub-inp { min-width:0; }
body.page-h_carwash_sales_report.sr2 .sr2-g .sr-row.tan .sr-label { color:var(--ink) !important; }
body.page-h_carwash_sales_report.sr2 .locked-banner { border-radius:12px; }
body.page-h_carwash_sales_report.sr2 .sr2-bar a.btn { white-space:nowrap; }
</style>
<script>
// Light / Dark (same as the H Sales Report). Remembered per browser. Design only.
(function () {
  var cur = 'sr2-light';
  try { var sv = localStorage.getItem('hCwSr2Theme'); if (sv === 'sr2-light' || sv === 'sr2-dark') cur = sv; } catch (e) {}
  function apply() {
    document.body.classList.remove('sr-soft', 'sr-dark', 'sr-orig', 'sr2-light', 'sr2-dark');
    document.body.classList.add('sr2', cur);
    var b = document.getElementById('srThemeBtn'); if (b) b.textContent = cur === 'sr2-dark' ? '☀ Light' : '🌙 Dark';
  }
  window.srCycleTheme = function () {
    cur = cur === 'sr2-dark' ? 'sr2-light' : 'sr2-dark';
    try { localStorage.setItem('hCwSr2Theme', cur); } catch (e) {}
    apply();
  };
  // ‹ › buttons next to the date
  window.srStepDate = function (d) {
    var i = document.querySelector('.sr-controls input[type=date]');
    if (!i || !i.value) return;
    var t = new Date(i.value + 'T00:00:00'); t.setDate(t.getDate() + d);
    var p = function (n) { return (n < 10 ? '0' : '') + n; };
    i.value = t.getFullYear() + '-' + p(t.getMonth() + 1) + '-' + p(t.getDate());
    i.dispatchEvent(new Event('change', {bubbles: true}));
  };
  document.addEventListener('DOMContentLoaded', function () {
    var ctl = document.querySelector('.sr-controls');
    var btn = document.createElement('button'); btn.type = 'button'; btn.id = 'srThemeBtn'; btn.title = 'Switch Light / Dark';
    btn.onclick = window.srCycleTheme;
    if (ctl) ctl.appendChild(btn); else document.body.appendChild(btn);
    apply();
  });
  document.body && document.body.classList.add('sr2', cur);
  apply();
})();
</script>

<!-- Header -->
<div class="cw-header-card">
  <div>
    <div class="eyebrow">Hero Carwash · Sales</div>
    <div class="title">Daily Sales Report</div>
    <div class="subtitle">Cash Breakdown + Transactions · Commission &amp; Net Sales auto-calculated</div>
  </div>
  <span style="background:rgba(255,255,255,.15);color:#fff;padding:5px 14px;border-radius:20px;font-family:var(--font-m);font-size:.65rem;font-weight:600;align-self:flex-start">📌 HERO CARWASH</span>
</div>

<?php if ($locked): ?>
<div class="locked-banner">
  🔒 <?= date('M j, Y', strtotime($fDate)) ?> is locked by management. All fields on this page are read-only.
</div>
<?php endif; ?>

<div class="sr2-bar">
<!-- Opening / Closing Cashier -->
<div class="sr-oc-bar">
  <div class="sr-oc-field">
    <label for="opening_cashier">Opening Cashier:</label>
    <input type="text" id="opening_cashier" style="text-transform:uppercase" value="<?= htmlspecialchars($vs('opening_cashier')) ?>" placeholder="e.g. HENCEL">
  </div>
  <div class="sr-oc-field">
    <label for="closing_cashier">Closing Cashier:</label>
    <input type="text" id="closing_cashier" style="text-transform:uppercase" value="<?= htmlspecialchars($vs('closing_cashier')) ?>" placeholder="e.g. HENCEL">
  </div>
</div>

<!-- Controls -->
<div class="sr-controls">
  <form method="GET" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
    <button type="button" class="sr2-step prev" onclick="srStepDate(-1)" title="Previous day">‹</button>
    <input type="date" name="date" class="form-control" value="<?= htmlspecialchars($fDate) ?>" onchange="this.form.submit()">
    <button type="button" class="sr2-step next" onclick="srStepDate(1)" title="Next day">›</button>
    <button type="button" class="btn btn-primary" onclick="saveAll()" style="visibility:hidden">💾 Save All</button>
    <a href="h_carwash_sales_report.php?export_csv=1&date=<?= htmlspecialchars($fDate) ?>" class="btn btn-ghost">⬇ Download Excel</a>
    <a href="carwash_services.php" class="btn btn-ghost">⚙ Manage Services</a>
    <span id="saveStatus" class="sr-save-status"></span>
  </form>

  <?php if ($canLock): ?>
  <div class="lock-wrap">
    <button type="button" class="btn-lock <?= $locked ? 'is-locked' : '' ?>" id="lockBtn" onclick="toggleLockPopover(event)"
      title="<?= $locked ? 'Unlock '.date('M j, Y', strtotime($fDate)) : 'Lock '.date('M j, Y', strtotime($fDate)) ?>">
      <?= $locked ? '🔒 Locked' : '🔓 Lock' ?>
    </button>
    <div class="lock-popover" id="lockPopover">
      <div class="lock-popover-title"><?= $locked ? 'Unlock this date?' : 'Lock this date?' ?></div>
      <div class="lock-popover-date">📅 <?= date('l, M j, Y', strtotime($fDate)) ?></div>
      <div class="lock-popover-desc">
        <?= $locked
            ? 'This will make the Carwash Sales Report editable again for this date.'
            : 'This will make the Carwash Sales Report read-only for this date. No one will be able to edit or save changes until it’s unlocked.' ?>
      </div>
      <div class="lock-popover-actions">
        <button type="button" class="btn-cancel" onclick="hideLockPopover()">Cancel</button>
        <button type="button" class="btn-confirm <?= $locked ? 'unlock' : '' ?>" onclick="confirmToggleLock()"><?= $locked ? 'Unlock' : 'Lock' ?></button>
      </div>
    </div>
  </div>
  <?php elseif ($locked): ?>
  <span class="lock-badge-static" title="Locked by management">🔒 Locked</span>
  <?php endif; ?>
</div>

</div><!-- /.sr2-bar -->

<div class="cw-main-grid">
<!-- ══════════════════════════════════════════════════════════
     LEFT COLUMN: Summary Report (top, no scrolling)
════════════════════════════════════════════════════════════ -->
<div class="cw-col-left">
<div class="sr-wrap cw-col-sum">
<div class="sr-card">
<div class="sr2-sumhead"><span>Summary report</span><span><?= date('D, M j, Y', strtotime($fDate)) ?></span></div>

<div class="sr2-g" style="--n:4">
  <div class="sr2-gh">Sales build-up<span id="cw2-sum-gross"></span></div>
  <div class="sr-row tan">
    <div class="sr-label">Gross Sales <span>(auto: POS Reading − Staff CF)</span></div>
    <div class="sr-value-wrap"><input type="text" class="sr-input readout" id="gross_sales" value="<?= $fmt($grossSalesCalc) ?>" readonly tabindex="-1"></div>
  </div>
  <div class="sr-row tan">
    <div class="sr-label">Staff CF <span>(auto: Total Commission Fee 25%)</span></div>
    <div class="sr-value-wrap"><input type="text" class="sr-input readout" id="staff_cf" value="<?= $fmt($txTotalCommission) ?>" readonly tabindex="-1"></div>
  </div>
  <div class="sr-row tan">
    <div class="sr-label">Sold GC</div>
    <div class="sr-value-wrap"><input type="number" step="0.01" class="sr-input" id="sold_gc" value="<?= $v('sold_gc') ?: '' ?>" oninput="recalc()" placeholder="0.00"></div>
  </div>
  <div class="sr-row tan">
    <div class="sr-label">POS Reading <span>(auto: Total Price + Marketing)</span></div>
    <div class="sr-value-wrap"><input type="text" class="sr-input readout" id="pos_reading" value="<?= $fmt($posReadingCalc) ?>" readonly tabindex="-1"></div>
  </div>
</div>

<div class="sr2-g" style="--n:4">
  <div class="sr2-gh neg">Less from Gross Sales → Net Cash<span id="cw2-sum-less"></span></div>
  <div class="sr-row pink-val">
    <div class="sr-label">Expenses <span>(auto from Expenses)</span></div>
    <div class="sr-value-wrap"><input type="text" class="sr-input readout" id="expenses" value="<?= $fmt($expensesTotal) ?>" readonly tabindex="-1"></div>
  </div>
  <div class="sr-row pink-val">
    <div class="sr-label">Unpaids <span>(auto from Unpaids)</span></div>
    <div class="sr-value-wrap"><input type="text" class="sr-input readout" id="unpaids" value="<?= $fmt($unpaidsTotal) ?>" readonly tabindex="-1"></div>
  </div>
  <div class="sr-row pink-val">
    <div class="sr-label">Discounts <span>(auto from Discount col)</span></div>
    <div class="sr-value-wrap"><input type="text" class="sr-input readout" id="discounts" value="<?= $fmt($txTotalDiscount) ?>" readonly tabindex="-1"></div>
  </div>
  <div class="sr-row pink-val">
    <div class="sr-label">Marketing Expense <span>(auto from Marketing)</span></div>
    <div class="sr-value-wrap"><input type="text" class="sr-input readout" id="marketing_expense" value="<?= $fmt($mktAmountTotal) ?>" readonly tabindex="-1"></div>
  </div>
</div>

<div class="sr2-g" style="--n:2">
  <div class="sr2-gh">Swipe breakdown<span id="cw2-sum-swipe"></span></div>
  <div class="sr-row">
    <div class="sr-label">QR/Palawan Pay <span>✎ type to edit · auto from MOP</span></div>
    <div class="sr-value-wrap"><input type="number" step="0.01" class="sr-input cw-editable" id="qr_palawan_pay" value="<?= number_format((float)$qrEff, 2, '.', '') ?>" data-manual="<?= $qrManual ? '1' : '0' ?>" oninput="payTyped(this)" placeholder="<?= number_format((float)$qrAuto, 2, '.', '') ?>" title="Auto-filled from the MOP column. Type an amount to override it; clear the box to go back to auto."></div>
  </div>
  <div class="sr-row">
    <div class="sr-label">Card Payments <span>✎ type to edit · auto from MOP</span></div>
    <div class="sr-value-wrap"><input type="number" step="0.01" class="sr-input cw-editable" id="card_payments" value="<?= number_format((float)$cardEff, 2, '.', '') ?>" data-manual="<?= $cardManual ? '1' : '0' ?>" oninput="payTyped(this)" placeholder="<?= number_format((float)$cardAuto, 2, '.', '') ?>" title="Auto-filled from the MOP column. Type an amount to override it; clear the box to go back to auto."></div>
  </div>
</div>

<div class="sr2-hero">
  <div class="sr-row net">
    <div class="sr-label">Net Cash</div>
    <div class="sr-value-wrap"><input type="text" class="sr-input readout" id="net_cash" value="<?= $fmt($netCashCalc) ?>" readonly tabindex="-1"></div>
  </div>
  <div class="sr-row coh">
    <div class="sr-label">COH (Cash on Hand) <span>(auto from Cash Breakdown)</span></div>
    <div class="sr-value-wrap"><input type="text" class="sr-input readout" id="coh" value="<?= $fmt($cashTotal) ?>" readonly tabindex="-1"></div>
  </div>
  <div class="sr-row short" data-state="<?= $shortOverCalc < -0.004 ? 'short' : ($shortOverCalc > 0.004 ? 'over' : 'tally') ?>">
    <div class="sr-label">(Short)Over</div>
    <div class="sr-value-wrap"><input type="text" class="sr-input readout" id="short_over" value="<?= $fmt($shortOverCalc) ?>" readonly tabindex="-1"></div>
  </div>
</div>

<div class="sr2-rem"><label for="remarks">Remarks</label>
<textarea class="sr-remarks" id="remarks" rows="3" placeholder="Optional notes…"><?= htmlspecialchars($vs('remarks')) ?></textarea>
</div>
</div>
</div>

<!-- ══ Cash Breakdown (directly below the Summary Report) ══ -->
<div class="cw-col-cash">

  <div class="sr-section sr2-dine">
    <div class="sr-section-title dark-red">Cash Breakdown</div>
    <div style="overflow-x:auto">
    <table class="di-table cash-table" id="cash-table">
      <thead>
        <tr><th>Qty</th><th>Denomination</th><th>Total Collection</th><th style="width:32px"></th></tr>
      </thead>
      <tbody id="cash-body">
        <?php foreach ($cashRows as $cr): $tot = (float)$cr['qty'] * (float)$cr['denomination']; ?>
        <tr>
          <td><input class="di-inp" type="number" step="0.01" value="<?= (float)$cr['qty'] ?: '' ?>" placeholder="" oninput="cashChanged()"></td>
          <td><input class="di-inp" type="number" step="0.01" value="<?= $cr['denomination']!==null ? (float)$cr['denomination'] : '' ?>" placeholder="" oninput="cashChanged()"></td>
          <td class="cash-row-total"><?= $fmt($tot) ?></td>
          <td><button class="btn-del-row" onclick="delCashRow(this)">✕</button></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr>
          <td class="total-label" colspan="2">TOTAL</td>
          <td class="grand-total" id="cash-grand-total"><?= $fmt($cashTotal) ?></td>
          <td></td>
        </tr>
      </tfoot>
    </table>
    </div>
    <button class="btn-add-row" onclick="addCashRow()">+ Add Row</button>
  </div>


</div>

</div><!-- /.cw-col-left -->

<!-- ══════════════════════════════════════════════════════════
     RIGHT COLUMN: Transactions + Expenses/Unpaids/Marketing
════════════════════════════════════════════════════════════ -->
<div class="cw-col-main">

  <div class="sr-section sr2-dine">
    <div class="sr-section-title dark-red">Transactions</div>
    <div style="overflow-x:auto">
    <table class="di-table" id="tx-table">
      <thead>
        <tr>
          <th style="width:36px">No.</th>
          <th>Plate No.</th>
          <th>Services</th>
          <th>Staff</th>
          <th>Price</th>
          <th>Discount</th>
          <th>Commission Fee 25%</th>
          <th>Net Sales</th>
          <th>MOP</th>
          <th>Remarks</th>
          <th style="width:32px"></th>
        </tr>
      </thead>
      <tbody id="tx-body">
        <?php foreach ($txRows as $i => $tx): ?>
        <tr>
          <td class="tx-no" style="text-align:center"><?= $i+1 ?></td>
          <td><input class="di-inp txt" type="text" value="<?= htmlspecialchars($tx['plate_no'] ?? '') ?>" placeholder="Plate No."></td>
          <td>
            <input class="di-inp tx-service" type="text" autocomplete="off"
                   value="<?= htmlspecialchars($tx['service'] ?? '') ?>" placeholder="🔍 Search service…">
            <button type="button" class="cw-sd-arrow" tabindex="-1" title="Show all services">▾</button>
          </td>
          <td><input class="di-inp txt" type="text" value="<?= htmlspecialchars($tx['staff'] ?? '') ?>" placeholder="Staff"></td>
          <td><input class="di-inp tx-price" type="number" step="0.01" value="<?= (float)$tx['price'] ?: '' ?>" readonly tabindex="-1"></td>
          <td><input class="di-inp tx-discount" type="number" step="0.01" value="<?= (float)$tx['discount'] ?: '' ?>" placeholder="" oninput="txChanged()"></td>
          <td><input class="di-inp tx-commission" type="number" step="0.01" value="<?= $fmt($tx['commission']) ?>" readonly tabindex="-1"></td>
          <td><input class="di-inp tx-net" type="number" step="0.01" value="<?= $fmt($tx['net_sales']) ?>" readonly tabindex="-1"></td>
          <td>
            <select class="di-inp">
              <?php foreach ($MOP_OPTIONS as $mop): ?>
              <option value="<?= htmlspecialchars($mop) ?>" <?= (strtoupper(trim((string)($tx['mop'] ?? 'CASH'))) === 'CARD - CAFE' ? 'CARD' : ($tx['mop'] ?? 'CASH')) === $mop ? 'selected' : '' ?>><?= $mop === '' ? '&nbsp;' : htmlspecialchars($mop) ?></option>
              <?php endforeach; ?>
            </select>
          </td>
          <td><input class="di-inp txt" type="text" value="<?= htmlspecialchars($tx['remarks'] ?? '') ?>" placeholder=""></td>
          <td><button class="btn-del-row" onclick="delTxRow(this)">✕</button></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr>
          <td class="total-label" colspan="4">TOTAL</td>
          <td id="tx-tot-price"><?= $fmt($txTotalPrice) ?></td>
          <td id="tx-tot-discount"><?= $fmt($txTotalDiscount) ?></td>
          <td id="tx-tot-commission"><?= $fmt($txTotalCommission) ?></td>
          <td id="tx-tot-net"><?= $fmt($txTotalNetSales) ?></td>
          <td colspan="3"></td>
        </tr>
      </tfoot>
    </table>
    </div>
    <button class="btn-add-row" onclick="addTxRow()">+ Add Row</button>
  </div>

  <div class="total-commission-box">
    <span class="label">Total Commission (Staff + Marketing)</span>
    <span class="value" id="total-commission-display">₱<?= $fmt($totalCommissionCalc) ?></span>
  </div>

  <!-- ══════════════════════════════════════════════════════
       EXPENSES | UNPAIDS
  ═══════════════════════════════════════════════════════ -->
  <div class="sr-section">
    <div class="sub-grid" id="subsec-row1">
      <?php
      $subsec1 = ['expenses' => 'EXPENSES', 'unpaids' => 'UNPAIDS'];
      foreach ($subsec1 as $sec => $label):
          $secRows = $details[$sec] ?? [['particular'=>'','amount'=>0]];
      ?>
      <div class="sub-col sr2-out" data-section="<?= $sec ?>">
        <div class="sub-col-title"><?= $label ?></div>
        <div class="sub-col-hdr"><span>Particular</span><span>Amount</span><span></span></div>
        <div class="sub-rows">
          <?php foreach ($secRows as $sr): ?>
          <div class="sub-row">
            <input class="sub-inp" type="text" placeholder="Enter particular…" value="<?= htmlspecialchars($sr['particular'] ?? '') ?>" oninput="subChanged('<?= $sec ?>')">
            <input class="sub-inp num" type="number" step="0.01" placeholder="0.00" value="<?= (float)$sr['amount'] ?: '' ?>" oninput="subChanged('<?= $sec ?>')">
            <button class="btn-del-row" onclick="delSubRow(this,'<?= $sec ?>')" style="margin:2px 4px">✕</button>
          </div>
          <?php endforeach; ?>
        </div>
        <button class="btn-add-row" onclick="addSubRow('<?= $sec ?>')">+ Add</button>
        <div class="sub-footer">
          <span>Total</span>
          <span id="sub-tot-<?= $sec ?>">₱<?= number_format(array_sum(array_column($secRows,'amount')),2) ?></span>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- ══════════════════════════════════════════════════════
       MARKETING
  ═══════════════════════════════════════════════════════ -->
  <div class="sr-section sr2-dine">
    <div class="sr-section-title dark-gold">Marketing</div>
    <div class="mkt-hdr"><span>Particular</span><span>Amount</span><span>Staff</span><span>Commission</span><span></span></div>
    <div id="mkt-rows">
      <?php $mktSeed = empty($mktRows) ? [['particular'=>'','amount'=>0,'staff'=>'','commission'=>0]] : $mktRows; ?>
      <?php foreach ($mktSeed as $mr): ?>
      <div class="mkt-row">
        <input class="sub-inp" type="text" placeholder="Enter particular…" value="<?= htmlspecialchars($mr['particular'] ?? '') ?>" oninput="mktChanged()">
        <input class="sub-inp num" type="number" step="0.01" placeholder="0.00" value="<?= (float)$mr['amount'] ?: '' ?>" oninput="mktChanged()">
        <input class="sub-inp" type="text" placeholder="Staff" value="<?= htmlspecialchars($mr['staff'] ?? '') ?>" oninput="mktChanged()">
        <input class="sub-inp num" type="number" step="0.01" placeholder="0.00" value="<?= (float)$mr['commission'] ?: '' ?>" oninput="mktChanged()">
        <button class="btn-del-row" onclick="delMktRow(this)" style="margin:2px 4px">✕</button>
      </div>
      <?php endforeach; ?>
    </div>
    <button class="btn-add-row" onclick="addMktRow()">+ Add</button>
    <div class="mkt-footer">
      <span>Total</span>
      <span id="mkt-tot-amount">₱<?= $fmt($mktAmountTotal) ?></span>
      <span></span>
      <span id="mkt-tot-commission">₱<?= $fmt($mktCommissionTotal) ?></span>
    </div>
  </div>

</div>
</div>

<script>
const FDATE = <?= json_encode($fDate) ?>;
const REPORT_LOCKED = <?= $locked ? 'true' : 'false' ?>;
const fmt = n => (parseFloat(n)||0).toFixed(2);
function gv(id) { const el = document.getElementById(id); return el ? (parseFloat(el.value)||0) : 0; }
function setVal(id, val) { const el = document.getElementById(id); if (el) el.value = val; }

// ── Service → Price lookup map (mirrors the workbook's VLOOKUP table) ──
const SERVICE_PRICES = <?= json_encode($SERVICE_PRICE_MAP) ?>;
const SERVICE_LIST   = <?= json_encode($SERVICE_LIST) ?>;

// ── Cash Breakdown ──────────────────────────────────────────
function cashRowData(tr) {
  const inps = tr.querySelectorAll('input');
  return { qty: parseFloat(inps[0]?.value)||0, denomination: parseFloat(inps[1]?.value)||0 };
}
function cashChanged() {
  let total = 0;
  document.querySelectorAll('#cash-body tr').forEach(tr => {
    const d = cashRowData(tr);
    const rowTotal = d.qty * d.denomination;
    tr.querySelector('.cash-row-total').textContent = fmt(rowTotal);
    total += rowTotal;
  });
  document.getElementById('cash-grand-total').textContent = fmt(total);
  setVal('coh', fmt(total));
  recalc();
}
function addCashRow() {
  const tr = document.createElement('tr');
  tr.innerHTML = `
    <td><input class="di-inp" type="number" step="0.01" placeholder="" oninput="cashChanged()"></td>
    <td><input class="di-inp" type="number" step="0.01" placeholder="" oninput="cashChanged()"></td>
    <td class="cash-row-total">0.00</td>
    <td><button class="btn-del-row" onclick="delCashRow(this)">✕</button></td>`;
  document.getElementById('cash-body').appendChild(tr);
}
function delCashRow(btn) { btn.closest('tr').remove(); cashChanged(); }

// ── Transactions ────────────────────────────────────────────
function renumberTx() {
  document.querySelectorAll('#tx-body tr').forEach((tr, i) => {
    tr.querySelector('.tx-no').textContent = i + 1;
  });
}
// ── Custom Service Search Dropdown (replaces native <select>/<datalist>) ──
let activeServiceInput = null;

function escHtml(s) {
  return (s + '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}
function escAttr(s) { return escHtml(s).replace(/"/g, '&quot;'); }
function highlightMatch(name, q) {
  const toks = (q || '').toLowerCase().split(/\s+/).filter(Boolean);
  if (!toks.length) return escHtml(name);
  const lower = name.toLowerCase();
  const mark = new Array(name.length).fill(false);
  toks.forEach(t => { let i = lower.indexOf(t); while (i !== -1) { for (let k = i; k < i + t.length; k++) mark[k] = true; i = lower.indexOf(t, i + t.length); } });
  let out = '', open = false;
  for (let k = 0; k < name.length; k++) {
    if (mark[k] && !open) { out += '<mark>'; open = true; }
    if (!mark[k] && open) { out += '</mark>'; open = false; }
    out += escHtml(name[k]);
  }
  return out + (open ? '</mark>' : '');
}

function positionServiceDropdown(input) {
  const dd = document.getElementById('cw-service-dropdown');
  const rect = input.getBoundingClientRect();
  const vh = window.innerHeight;
  dd.style.left  = rect.left + 'px';
  dd.style.width = Math.max(rect.width, 240) + 'px';
  const spaceBelow = vh - rect.bottom;
  if (spaceBelow < 260 && rect.top > 260) {
    dd.style.top = 'auto';
    dd.style.bottom = (vh - rect.top + 4) + 'px';
  } else {
    dd.style.bottom = 'auto';
    dd.style.top = (rect.bottom + 4) + 'px';
  }
}

// showAll = true -> list EVERY service (grouped by category). Otherwise filter by what was typed.
function filterServiceDropdown(query, showAll) {
  const dd = document.getElementById('cw-service-dropdown');
  const q = showAll ? '' : (query || '').trim().toLowerCase();
  const toks = q.split(/\s+/).filter(Boolean);
  let matches = SERVICE_LIST.filter(s => { const n = s.name.toLowerCase(); return toks.every(t => n.includes(t)); });
  if (toks.length) {
    // best suggestions first: starts-with, then word-starts-with, then anywhere
    const score = s => { const n = s.name.toLowerCase(); if (n.startsWith(q)) return 0; if (n.split(/\s+/).some(w => w.startsWith(toks[0]))) return 1; return 2; };
    matches = matches.map((s, i) => ({ s, i, sc: score(s) })).sort((a, b) => a.sc - b.sc || a.i - b.i).map(x => x.s);
  }
  if (!matches.length) {
    dd.innerHTML = '<div class="cw-sd-empty">No matching services — try Manage Services to add one</div>';
    return;
  }
  const cur = (activeServiceInput ? activeServiceInput.value : '').trim().toLowerCase();
  let lastCat = null, html = '', activeSet = false;
  matches.forEach((s, i) => {
    if (!toks.length && s.category !== lastCat) {
      html += `<div class="cw-sd-group">${escHtml(s.category)}</div>`;
      lastCat = s.category;
    }
    let isActive = false;
    if (!activeSet && (toks.length ? i === 0 : (cur && s.name.toLowerCase() === cur))) { isActive = true; activeSet = true; }
    html += `<div class="cw-sd-item${isActive ? ' active' : ''}" data-name="${escAttr(s.name)}" data-price="${s.price}">
               <span class="cw-sd-name">${highlightMatch(s.name, q)}</span>
               <span class="cw-sd-price">₱${Number(s.price).toFixed(2)}</span>
             </div>`;
  });
  if (!activeSet) html = html.replace('class="cw-sd-item"', 'class="cw-sd-item active"');
  dd.innerHTML = html;
  const act = dd.querySelector('.cw-sd-item.active'); if (act) act.scrollIntoView({ block: 'nearest' });
}

// Opening (focus / arrow button) always shows ALL services; typing narrows them down.
function openServiceDropdown(input, showAll) {
  activeServiceInput = input;
  positionServiceDropdown(input);
  filterServiceDropdown(input.value, showAll !== false);
  document.getElementById('cw-service-dropdown').style.display = 'block';
}

function closeServiceDropdown() {
  const dd = document.getElementById('cw-service-dropdown');
  dd.style.display = 'none';
  dd.innerHTML = '';
  activeServiceInput = null;
}

function selectServiceItem(item) {
  if (!activeServiceInput || !item) return;
  activeServiceInput.value = item.dataset.name;
  const tr = activeServiceInput.closest('tr');
  if (tr) tr.querySelector('.tx-price').value = parseFloat(item.dataset.price) || '';
  txChanged();
  closeServiceDropdown();
}

document.addEventListener('focusin', e => {
  if (e.target.classList && e.target.classList.contains('tx-service')) openServiceDropdown(e.target, true);
});
document.addEventListener('input', e => {
  if (e.target.classList && e.target.classList.contains('tx-service')) {
    activeServiceInput = e.target;
    positionServiceDropdown(e.target);
    filterServiceDropdown(e.target.value, false);
    document.getElementById('cw-service-dropdown').style.display = 'block';
  }
});
document.addEventListener('change', e => {
  if (e.target.classList && e.target.classList.contains('tx-service')) {
    const price = SERVICE_PRICES[e.target.value] || 0;
    const tr = e.target.closest('tr');
    if (tr) { tr.querySelector('.tx-price').value = price || ''; txChanged(); }
  }
});
document.addEventListener('keydown', e => {
  if (!e.target.classList || !e.target.classList.contains('tx-service')) return;
  const dd = document.getElementById('cw-service-dropdown');
  if (dd.style.display === 'none') {
    if (e.key === 'ArrowDown') { e.preventDefault(); openServiceDropdown(e.target, true); }
    return;
  }
  const items = Array.from(dd.querySelectorAll('.cw-sd-item'));
  if (!items.length) return;
  let idx = items.findIndex(i => i.classList.contains('active'));
  if (e.key === 'ArrowDown') {
    e.preventDefault();
    idx = Math.min(items.length - 1, idx + 1);
    items.forEach(i => i.classList.remove('active'));
    items[idx].classList.add('active'); items[idx].scrollIntoView({ block: 'nearest' });
  } else if (e.key === 'ArrowUp') {
    e.preventDefault();
    idx = Math.max(0, idx - 1);
    items.forEach(i => i.classList.remove('active'));
    items[idx].classList.add('active'); items[idx].scrollIntoView({ block: 'nearest' });
  } else if (e.key === 'Enter') {
    e.preventDefault();
    selectServiceItem(items[idx] || items[0]);
  } else if (e.key === 'Escape') {
    closeServiceDropdown();
  }
});
document.addEventListener('mousedown', e => {
  const dd = document.getElementById('cw-service-dropdown');
  const arrow = e.target.closest && e.target.closest('.cw-sd-arrow');
  if (arrow) {  // ▾ button: toggle the full list for this row
    e.preventDefault();
    const inp = arrow.parentElement.querySelector('.tx-service');
    if (activeServiceInput === inp && dd.style.display === 'block') { closeServiceDropdown(); }
    else { inp.focus(); openServiceDropdown(inp, true); }
    return;
  }
  const item = e.target.closest('.cw-sd-item');
  if (item && dd.contains(item)) { e.preventDefault(); selectServiceItem(item); return; }
  if (!dd.contains(e.target) && !(e.target.classList && e.target.classList.contains('tx-service'))) closeServiceDropdown();
});
window.addEventListener('scroll', () => { if (activeServiceInput) positionServiceDropdown(activeServiceInput); }, true);
window.addEventListener('resize', () => { if (activeServiceInput) positionServiceDropdown(activeServiceInput); });

// ── Auto-fit Services + Staff columns so long text is never cut off ──
const __fitCtx = document.createElement('canvas').getContext('2d');
function fitTxColumn(col, minW, extra) {
  const table = document.getElementById('tx-table'); if (!table) return;
  const th = table.querySelectorAll('thead th')[col - 1]; if (!th) return;
  let max = minW;
  table.querySelectorAll('#tx-body tr').forEach(tr => {
    const inp = tr.children[col - 1] && tr.children[col - 1].querySelector('input'); if (!inp) return;
    __fitCtx.font = getComputedStyle(inp).font;
    max = Math.max(max, Math.ceil(__fitCtx.measureText(inp.value || '').width) + 16 + extra + 8);
  });
  max = Math.min(max, 460);
  th.style.width = max + 'px'; th.style.minWidth = max + 'px';
}
// Fixed widths for the other columns so nothing is squeezed/overlapped at any zoom level;
// the table gets a min-width and scrolls sideways inside its card if the screen is too narrow.
const TX_FIXED_W = { 1:46, 2:125, 5:84, 6:96, 7:118, 8:106, 9:118, 10:150, 11:40 };
function fitTxColumns() {
  fitTxColumn(3, 200, 28); fitTxColumn(4, 150, 0);
  const table = document.getElementById('tx-table'); if (!table) return;
  const ths = table.querySelectorAll('thead th'); let sum = 0;
  ths.forEach((th, i) => {
    const w = TX_FIXED_W[i + 1];
    if (w) { th.style.width = w + 'px'; th.style.minWidth = w + 'px'; }
    sum += parseFloat(th.style.width) || 0;
  });
  table.style.minWidth = sum + 'px';
}
document.addEventListener('input', e => {
  if (e.target.closest && e.target.closest('#tx-body') && e.target.tagName === 'INPUT') fitTxColumns();
});
document.addEventListener('change', e => { if (e.target.closest && e.target.closest('#tx-body')) { fitTxColumns(); if (e.target.tagName === 'SELECT') txChanged(); } });
(function () {
  const body = document.getElementById('tx-body');
  if (body) new MutationObserver(fitTxColumns).observe(body, { childList: true });
  fitTxColumns();
  if (document.fonts && document.fonts.ready) document.fonts.ready.then(fitTxColumns);
  window.addEventListener('load', fitTxColumns);
})();
function txChanged() {
  let totPrice=0, totDiscount=0;
  document.querySelectorAll('#tx-body tr').forEach(tr => {
    const price    = parseFloat(tr.querySelector('.tx-price')?.value) || 0;
    const discount = parseFloat(tr.querySelector('.tx-discount')?.value) || 0;
    const commission = (price - discount) * 0.25;
    const netSales    = price - commission;
    tr.querySelector('.tx-commission').value = fmt(commission);
    tr.querySelector('.tx-net').value        = fmt(netSales);
    totPrice += price; totDiscount += discount;
  });
  const totCommission = (totPrice - totDiscount) * 0.25;
  const totNet         = totPrice - totCommission;
  document.getElementById('tx-tot-price').textContent      = fmt(totPrice);
  document.getElementById('tx-tot-discount').textContent   = fmt(totDiscount);
  document.getElementById('tx-tot-commission').textContent = fmt(totCommission);
  document.getElementById('tx-tot-net').textContent        = fmt(totNet);

  setVal('staff_cf',  fmt(totCommission));
  setVal('discounts', fmt(totDiscount));
  recalc();
}
function buildMopOptions() {
  let html = '';
  <?php foreach ($MOP_OPTIONS as $mop): ?>
  html += '<option value="<?= htmlspecialchars($mop, ENT_QUOTES) ?>"<?= $mop === 'CASH' ? ' selected' : '' ?>><?= $mop === '' ? '&nbsp;' : htmlspecialchars($mop, ENT_QUOTES) ?></option>';
  <?php endforeach; ?>
  return html;
}
function addTxRow() {
  const tr = document.createElement('tr');
  tr.innerHTML = `
    <td class="tx-no" style="text-align:center"></td>
    <td><input class="di-inp txt" type="text" placeholder="Plate No."></td>
    <td><input class="di-inp tx-service" type="text" autocomplete="off" placeholder="🔍 Search service…"><button type="button" class="cw-sd-arrow" tabindex="-1" title="Show all services">▾</button></td>
    <td><input class="di-inp txt" type="text" placeholder="Staff"></td>
    <td><input class="di-inp tx-price" type="number" step="0.01" readonly tabindex="-1"></td>
    <td><input class="di-inp tx-discount" type="number" step="0.01" placeholder="" oninput="txChanged()"></td>
    <td><input class="di-inp tx-commission" type="number" step="0.01" readonly tabindex="-1"></td>
    <td><input class="di-inp tx-net" type="number" step="0.01" readonly tabindex="-1"></td>
    <td><select class="di-inp">${buildMopOptions()}</select></td>
    <td><input class="di-inp txt" type="text" placeholder=""></td>
    <td><button class="btn-del-row" onclick="delTxRow(this)">✕</button></td>`;
  document.getElementById('tx-body').appendChild(tr);
  renumberTx();
}
function delTxRow(btn) { btn.closest('tr').remove(); renumberTx(); txChanged(); }

// ── Expenses / Unpaids sub-sections ────────────────────────
function subChanged(sec) {
  const col = document.querySelector(`.sub-col[data-section="${sec}"]`);
  let tot = 0;
  col.querySelectorAll('input[type=number]').forEach(i => tot += parseFloat(i.value)||0);
  const totEl = document.getElementById(`sub-tot-${sec}`);
  if (totEl) totEl.textContent = '₱' + fmt(tot);

  if (sec === 'expenses') { setVal('expenses', fmt(tot)); recalc(); }
  if (sec === 'unpaids')  { setVal('unpaids',  fmt(tot)); recalc(); }
}
function addSubRow(sec) {
  const col  = document.querySelector(`.sub-col[data-section="${sec}"]`);
  const rows = col.querySelector('.sub-rows');
  const div  = document.createElement('div');
  div.className = 'sub-row';
  div.innerHTML = `
    <input class="sub-inp" type="text" placeholder="Enter particular…" oninput="subChanged('${sec}')">
    <input class="sub-inp num" type="number" step="0.01" placeholder="0.00" oninput="subChanged('${sec}')">
    <button class="btn-del-row" onclick="delSubRow(this,'${sec}')" style="margin:2px 4px">✕</button>`;
  rows.appendChild(div);
}
function delSubRow(btn, sec) { btn.closest('.sub-row').remove(); subChanged(sec); }

// ── Marketing section ──────────────────────────────────────
function mktChanged() {
  let totAmount=0, totCommission=0;
  document.querySelectorAll('#mkt-rows .mkt-row').forEach(row => {
    const inps = row.querySelectorAll('input[type=number]');
    totAmount     += parseFloat(inps[0]?.value)||0;
    totCommission += parseFloat(inps[1]?.value)||0;
  });
  document.getElementById('mkt-tot-amount').textContent     = '₱' + fmt(totAmount);
  document.getElementById('mkt-tot-commission').textContent = '₱' + fmt(totCommission);
  setVal('marketing_expense', fmt(totAmount));
  recalc();
}
function addMktRow() {
  const wrap = document.getElementById('mkt-rows');
  const div = document.createElement('div');
  div.className = 'mkt-row';
  div.innerHTML = `
    <input class="sub-inp" type="text" placeholder="Enter particular…" oninput="mktChanged()">
    <input class="sub-inp num" type="number" step="0.01" placeholder="0.00" oninput="mktChanged()">
    <input class="sub-inp" type="text" placeholder="Staff" oninput="mktChanged()">
    <input class="sub-inp num" type="number" step="0.01" placeholder="0.00" oninput="mktChanged()">
    <button class="btn-del-row" onclick="delMktRow(this)" style="margin:2px 4px">✕</button>`;
  wrap.appendChild(div);
}
function delMktRow(btn) { btn.closest('.mkt-row').remove(); mktChanged(); }

// ── Summary recalc (mirrors the workbook's formula chain) ──
function payTyped(el) {
  el.dataset.manual = el.value.trim() === '' ? '0' : '1';
  recalc();
}
function cardTyped() { payTyped(document.getElementById('card_payments')); }
function recalc() {
  const totPriceText = document.getElementById('tx-tot-price')?.textContent || '0';
  const mktAmountText = (document.getElementById('mkt-tot-amount')?.textContent || '₱0').replace('₱','');
  const posReading = (parseFloat(totPriceText)||0) + (parseFloat(mktAmountText)||0);
  setVal('pos_reading', fmt(posReading));

  const staffCf = gv('staff_cf');
  const grossSales = posReading - staffCf;
  setVal('gross_sales', fmt(grossSales));

  const expenses  = gv('expenses');
  const unpaids   = gv('unpaids');
  const discounts = gv('discounts');
  const marketing = gv('marketing_expense');
  // QR/Palawan Pay + Card Payments come from each row's MOP (amount = price - discount)
  let qrPay = 0, cardPay = 0;
  document.querySelectorAll('#tx-body tr').forEach(tr => {
    const amt = (parseFloat(tr.querySelector('.tx-price')?.value) || 0) - (parseFloat(tr.querySelector('.tx-discount')?.value) || 0);
    const m = (tr.querySelector('select')?.value || 'CASH').trim().toUpperCase();
    if (m === 'CASH' || m === '') return;
    if (m === 'CARD' || m === 'CARD - CAFE') cardPay += amt; else qrPay += amt;
  });
  const qrEl = document.getElementById('qr_palawan_pay');
  if (qrEl) {
    if (qrEl.dataset.manual === '1') { qrPay = parseFloat(qrEl.value) || 0; }
    else { qrEl.placeholder = fmt(qrPay); if (document.activeElement !== qrEl) qrEl.value = fmt(qrPay); }
  }
  const cardEl = document.getElementById('card_payments');
  window.__cardAuto = cardPay;
  if (cardEl) {
    if (cardEl.dataset.manual === '1') { cardPay = parseFloat(cardEl.value) || 0; }
    else { cardEl.placeholder = fmt(cardPay); if (document.activeElement !== cardEl) cardEl.value = fmt(cardPay); }
  }

  const netCash = posReading - expenses - unpaids - discounts - marketing - qrPay - cardPay;
  setVal('net_cash', fmt(netCash));

  const coh = gv('coh');
  const shortOver = coh - netCash;
  setVal('short_over', fmt(shortOver));
  const soEl = document.getElementById('short_over');
  soEl.style.color = shortOver < 0 ? '#ffd54f' : '#b71c1c';

  const mktCommission = parseFloat(document.getElementById('mkt-tot-commission')?.textContent.replace('₱',''))||0;
  const totalCommission = staffCf + mktCommission;
  document.getElementById('total-commission-display').textContent = '₱' + fmt(totalCommission);
}

// ── Save All ───────────────────────────────────────────────
async function saveAll() {
  if (REPORT_LOCKED) {
    showToast('🔒 This date is locked and cannot be edited.', 'error');
    return;
  }
  const status = document.getElementById('saveStatus');
  status.textContent = 'Saving…';

  // 1. Save Cash Breakdown rows
  const cashRows = [];
  document.querySelectorAll('#cash-body tr').forEach(tr => cashRows.push(cashRowData(tr)));
  const fd1 = new FormData();
  fd1.append('ajax_save_cash','1');
  fd1.append('report_date', FDATE);
  fd1.append('rows', JSON.stringify(cashRows));
  await fetch('h_carwash_sales_report.php', {method:'POST', body:fd1});

  // 2. Save Transactions
  const txRows = [];
  document.querySelectorAll('#tx-body tr').forEach(tr => {
    txRows.push({
      plate_no: tr.querySelectorAll('input.di-inp.txt')[0]?.value || '',
      service:  tr.querySelector('.tx-service')?.value || '',
      staff:    tr.querySelectorAll('input.di-inp.txt')[1]?.value || '',
      price:    parseFloat(tr.querySelector('.tx-price')?.value) || 0,
      discount: parseFloat(tr.querySelector('.tx-discount')?.value) || 0,
      mop:      tr.querySelector('select')?.value ?? '',   // blank is allowed
      remarks:  tr.querySelectorAll('input.di-inp.txt')[2]?.value || '',
    });
  });
  const fd2 = new FormData();
  fd2.append('ajax_save_transactions','1');
  fd2.append('report_date', FDATE);
  fd2.append('rows', JSON.stringify(txRows));
  await fetch('h_carwash_sales_report.php', {method:'POST', body:fd2});

  // 3. Save Expenses / Unpaids
  for (const sec of ['expenses','unpaids']) {
    const col = document.querySelector(`.sub-col[data-section="${sec}"]`);
    if (!col) continue;
    const rows = [];
    col.querySelectorAll('.sub-row').forEach(row => {
      const inps = row.querySelectorAll('input');
      rows.push({ particular: inps[0]?.value||'', amount: parseFloat(inps[1]?.value)||0 });
    });
    const fd3 = new FormData();
    fd3.append('ajax_save_detail','1');
    fd3.append('report_date', FDATE);
    fd3.append('section', sec);
    fd3.append('rows', JSON.stringify(rows));
    await fetch('h_carwash_sales_report.php', {method:'POST', body:fd3});
  }

  // 4. Save Marketing rows
  const mktRows = [];
  document.querySelectorAll('#mkt-rows .mkt-row').forEach(row => {
    const txtInps = row.querySelectorAll('input[type=text]');
    const numInps = row.querySelectorAll('input[type=number]');
    mktRows.push({
      particular: txtInps[0]?.value || '',
      amount:     parseFloat(numInps[0]?.value) || 0,
      staff:      txtInps[1]?.value || '',
      commission: parseFloat(numInps[1]?.value) || 0,
    });
  });
  const fd4 = new FormData();
  fd4.append('ajax_save_marketing','1');
  fd4.append('report_date', FDATE);
  fd4.append('rows', JSON.stringify(mktRows));
  await fetch('h_carwash_sales_report.php', {method:'POST', body:fd4});

  // 5. Save main summary
  const fd5 = new FormData();
  fd5.append('ajax_save','1');
  fd5.append('report_date', FDATE);
  fd5.append('opening_cashier', document.getElementById('opening_cashier')?.value || '');
  fd5.append('closing_cashier', document.getElementById('closing_cashier')?.value || '');
  fd5.append('sold_gc', gv('sold_gc'));
  fd5.append('qr_palawan_pay', gv('qr_palawan_pay'));
  fd5.append('qr_manual', (document.getElementById('qr_palawan_pay')||{dataset:{}}).dataset.manual === '1' ? '1' : '0');
  fd5.append('card_payments', gv('card_payments'));
  fd5.append('card_manual', (document.getElementById('card_payments')||{dataset:{}}).dataset.manual === '1' ? '1' : '0');
  fd5.append('remarks', document.getElementById('remarks')?.value || '');

  const res  = await fetch('h_carwash_sales_report.php', {method:'POST', body:fd5});
  const data = await res.json();
  if (data.ok) {
    status.textContent = '✓ Saved'; status.style.color = 'var(--accent)';
    showToast('✓ Carwash sales report saved', 'success');
  } else {
    showToast('❌ ' + data.msg, 'error'); status.textContent = '❌ Error';
  }
  setTimeout(() => { status.textContent = ''; }, 4000);
}

function showToast(msg, type) {
  const t = document.createElement('div');
  t.className = 'flash flash-'+(type||'success')+' toast';
  t.textContent = msg;
  document.body.appendChild(t);
  setTimeout(() => t.remove(), 4000);
}

// ── Lock popover ─────────────────────────────────────────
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
    const res  = await fetch('h_carwash_sales_report.php', {method:'POST', body:fd});
    const data = await res.json();
    if (data.ok) {
      showToast(willLock ? ('🔒 Locked ' + FDATE) : ('🔓 Unlocked ' + FDATE), 'success');
      setTimeout(function(){ location.reload(); }, 700);
    } else {
      showToast('❌ ' + (data.msg || 'Could not update lock.'), 'error');
    }
  } catch (e) {
    showToast('❌ Network error', 'error');
  }
}

// ── Lock the whole page (all fields read-only) ──────────────
function lockPage() {
  document.querySelectorAll('input, select, textarea').forEach(function(el) {
    if (el.name === 'date' && el.closest('.sr-controls')) return;
    el.disabled = true;
  });
  document.querySelectorAll('.btn-add-row, .btn-del-row').forEach(function(el) {
    el.style.display = 'none';
  });
  document.querySelectorAll('.sr-controls button').forEach(function(btn) {
    if (btn.textContent.includes('Save')) {
      btn.disabled = true;
      btn.style.opacity = '.5';
      btn.style.cursor = 'not-allowed';
    }
  });
}

document.addEventListener('DOMContentLoaded', () => {
  renumberTx();
  cashChanged();
  txChanged();
  mktChanged();
  recalc();
  if (REPORT_LOCKED) lockPage();
});
</script>
<style>
.xl-sel { background-color:rgba(37,99,235,.16) !important; box-shadow:inset 0 0 0 1px rgba(37,99,235,.55) !important; }
.xl-selhi { box-shadow:inset 0 0 0 2px #2563eb !important; }
.xl-pv { background-color:rgba(37,99,235,.08) !important; box-shadow:inset 0 0 0 1px dashed #2563eb; outline:1px dashed #2563eb; outline-offset:-1px; }
#xlFill { position:fixed; width:9px; height:9px; background:#2563eb; border:1px solid #fff; cursor:crosshair; z-index:9999; display:none; box-sizing:content-box; }
body.xl-dragging, body.xl-dragging * { user-select:none !important; cursor:crosshair !important; }
</style>
<div id="xlFill" title="Drag to fill down / up / across"></div>
<script>
// ── Excel-style cell selection + fill handle ─────────────────────────────────────
//  • drag across boxes to select a block (blue)      • Ctrl+C copies it, Ctrl+V pastes at the top-left
//  • Delete clears the block                         • drag the little blue square to copy/fill cells
(function () {
  if (typeof REPORT_LOCKED !== 'undefined' && REPORT_LOCKED) return;
  const handle = document.getElementById('xlFill');
  // Every box in a row, in column order. In the Transactions table the grey (auto-calculated) boxes and the MOP
  // drop-down count as columns too, so an Excel block lines up with the headings; they are skipped when pasting.
  const cellsOf = row => { const tx = !!row.closest('#tx-table');
    return [...row.querySelectorAll('input,select')].filter(i => !['button','hidden','checkbox','radio','date'].includes(i.type) && !i.disabled && (tx || !i.readOnly)); };
  function gridOf(el) {
    if (!el || !el.closest) return null;
    const sub = el.closest('.sub-row');
    if (sub) { const col = sub.closest('.sub-col'), sec = col.dataset.section;
      return { key:'sub:'+sec, rows:() => [...col.querySelectorAll('.sub-rows .sub-row')], add:() => addSubRow(sec), after:() => subChanged(sec), rowOf:e => e.closest('.sub-row') }; }
    const mk = el.closest('.mkt-row');
    if (mk) return { key:'mkt', rows:() => [...document.querySelectorAll('#mkt-rows .mkt-row')], add:() => addMktRow(), after:() => mktChanged(), rowOf:e => e.closest('.mkt-row') };
    const table = el.closest('table.di-table'); if (!table || !el.closest('tbody')) return null;
    const body = table.querySelector('tbody');
    if (table.id === 'cash-table') return { key:'cash', rows:() => [...body.querySelectorAll('tr')], add:() => addCashRow(), after:() => cashChanged(), rowOf:e => e.closest('tr') };
    if (table.id === 'tx-table')   return { key:'tx',   rows:() => [...body.querySelectorAll('tr')], add:() => addTxRow(),   after:() => txChanged(),   rowOf:e => e.closest('tr') };
    return null;
  }
  const pos = (g, el) => { const row = g.rowOf(el), rows = g.rows(), r = rows.indexOf(row); return r < 0 ? null : { r, c: cellsOf(row).indexOf(el) }; };
  const cellAt = (g, r, c) => { const rows = g.rows(); if (r < 0 || r >= rows.length) return null; return cellsOf(rows[r])[c] || null; };
  function setVal(inp, v) {
    if (inp.readOnly) return;
    v = v == null ? '' : String(v).trim();
    if (inp.tagName === 'SELECT') {
      const o = [...inp.options].find(o => o.value.toLowerCase() === v.toLowerCase() || o.text.toLowerCase() === v.toLowerCase());
      if (o) { inp.value = o.value; inp.dispatchEvent(new Event('change', {bubbles:true})); }
      return;
    }
    if (inp.type === 'number') { if (v === '') inp.value = ''; else { const neg = /^\(.*\)$/.test(v) || /^-/.test(v); const n = parseFloat(v.replace(/[^0-9.]/g,'')); if (!isFinite(n)) return; inp.value = neg ? -n : n; } }
    else inp.value = v;
    if (inp.classList.contains('tx-service')) { inp.dispatchEvent(new Event('change', {bubbles:true})); return; }   // looks up the price, no pop-up list
    inp.dispatchEvent(new Event('input', {bubbles:true}));
  }
  let sel = null, multi = false, down = null, fill = null, pv = [];
  const clearMarks = () => document.querySelectorAll('.xl-sel,.xl-selhi,.xl-pv').forEach(e => e.classList.remove('xl-sel','xl-selhi','xl-pv'));
  function range(a, b) { return { r1:Math.min(a.r,b.r), r2:Math.max(a.r,b.r), c1:Math.min(a.c,b.c), c2:Math.max(a.c,b.c) }; }
  function paint() {
    clearMarks(); if (!sel) { handle.style.display = 'none'; return; }
    const {g, r1, r2, c1, c2} = sel; let last = null;
    for (let r = r1; r <= r2; r++) for (let c = c1; c <= c2; c++) { const e = cellAt(g, r, c); if (e) { e.classList.add('xl-sel'); last = e; } }
    if (!multi) { const f = cellAt(g, r1, c1); if (f) f.classList.add('xl-selhi'); }
    placeHandle(last);
  }
  function placeHandle(last) {
    if (!last || !last.offsetParent) { handle.style.display = 'none'; return; }
    const b = last.getBoundingClientRect();
    handle.style.left = (b.right - 5) + 'px'; handle.style.top = (b.bottom - 5) + 'px'; handle.style.display = 'block';
  }
  const refresh = () => { if (sel) { const l = cellAt(sel.g, sel.r2, sel.c2); placeHandle(l); } };
  window.addEventListener('scroll', refresh, true); window.addEventListener('resize', refresh);

  function hit(x, y, g) {
    let t = document.elementFromPoint(x, y); if (!t) return null;
    if (t === handle) return null;
    let inp = t.matches && t.matches('input,select') ? t : null;
    if (!inp) { const host = t.closest('td,.sub-row,.mkt-row'); if (host) { const arr = cellsOf(host.matches('td') ? host.parentElement : host); inp = host.matches('td') ? (host.querySelector('input,select') && [...host.querySelectorAll('input,select')].find(i => cellsOf(host.parentElement).includes(i))) : arr[0]; } }
    if (!inp) return null;
    const g2 = gridOf(inp); if (!g2 || g2.key !== g.key) return null;
    return { el: inp, p: pos(g2, inp) };
  }

  document.addEventListener('mousedown', function (ev) {
    if (ev.button !== 0) return;
    if (ev.target === handle) {
      if (!sel) return; ev.preventDefault();
      fill = { g: sel.g, src: {...sel}, to: null }; document.body.classList.add('xl-dragging'); return;
    }
    const inp = ev.target.closest && ev.target.closest('input,select'); const g = inp && gridOf(inp);
    if (!g || !cellsOf(g.rowOf(inp)).includes(inp)) { sel = null; multi = false; paint(); return; }
    const p = pos(g, inp); if (!p) return;
    down = { g, p, el: inp, moved: false };
    sel = { g, r1:p.r, r2:p.r, c1:p.c, c2:p.c }; multi = false; paint();
  }, true);

  document.addEventListener('mousemove', function (ev) {
    if (fill) {
      const g = fill.g, rows = g.rows(), src = fill.src;
      // find target row / col under pointer; below the last row → extra rows
      let tr = src.r2, tc = src.c2;
      const lastCell = cellAt(g, rows.length - 1, 0), lb = lastCell ? lastCell.getBoundingClientRect() : null;
      let h = hit(ev.clientX, ev.clientY, g);
      if (h) { tr = h.p.r; tc = h.p.c; }
      else if (lb && ev.clientY > lb.bottom) { const rh = Math.max(20, lb.height); tr = rows.length - 1 + Math.ceil((ev.clientY - lb.bottom) / rh); tc = src.c2; }
      // choose the axis with the bigger move
      const dr = tr > src.r2 ? tr - src.r2 : (tr < src.r1 ? src.r1 - tr : 0), dc = tc > src.c2 ? tc - src.c2 : (tc < src.c1 ? src.c1 - tc : 0);
      fill.to = (dr >= dc) ? { r: tr, c: null } : { r: null, c: tc };
      document.querySelectorAll('.xl-pv').forEach(e => e.classList.remove('xl-pv'));
      const R = fill.to.r != null ? [Math.min(src.r1, tr), Math.max(src.r2, tr)] : [src.r1, src.r2];
      const C = fill.to.c != null ? [Math.min(src.c1, tc), Math.max(src.c2, tc)] : [src.c1, src.c2];
      for (let r = R[0]; r <= Math.min(R[1], rows.length - 1); r++) for (let c = C[0]; c <= C[1]; c++) { const e = cellAt(g, r, c); if (e && !e.classList.contains('xl-sel')) e.classList.add('xl-pv'); }
      fill.R = R; fill.C = C; return;
    }
    if (!down || !(ev.buttons & 1)) return;
    const h = hit(ev.clientX, ev.clientY, down.g);
    if (!h || (h.p.r === down.p.r && h.p.c === down.p.c && !down.moved)) return;
    if (!down.moved) { down.moved = true; multi = true; document.body.classList.add('xl-dragging'); try { document.activeElement.blur(); } catch (e) {} }
    const rg = range(down.p, h.p); sel = { g: down.g, ...rg }; paint(); window.getSelection().removeAllRanges();
  }, true);

  document.addEventListener('mouseup', function () {
    if (fill) {
      const f = fill; fill = null; document.body.classList.remove('xl-dragging'); document.querySelectorAll('.xl-pv').forEach(e => e.classList.remove('xl-pv'));
      if (f.R && f.C) doFill(f);
      return;
    }
    if (down) { document.body.classList.remove('xl-dragging'); down = null; }
  }, true);

  function valuesOf(g, r1, r2, c1, c2) { const out = []; for (let r = r1; r <= r2; r++) { const row = []; for (let c = c1; c <= c2; c++) { const e = cellAt(g, r, c); row.push(e ? e.value : ''); } out.push(row); } return out; }
  function doFill(f) {
    const g = f.g, s = f.src, [R1, R2] = f.R, [C1, C2] = f.C;
    const srcVals = valuesOf(g, s.r1, s.r2, s.c1, s.c2), nr = srcVals.length, nc = srcVals[0].length;
    // make sure the rows exist
    for (let guard = 0; g.rows().length <= R2 && guard < 200; guard++) { const before = g.rows().length; g.add(); if (g.rows().length === before) break; }
    // numeric series: 2+ numeric cells in a column continue the step (like Excel)
    const colSeries = c => { if (nr < 2) return null; const v = srcVals.map(r => parseFloat(String(r[c]).replace(/,/g,''))); if (v.some(x => !isFinite(x))) return null; const st = v[1] - v[0]; for (let i = 2; i < v.length; i++) if (Math.abs(v[i] - v[i-1] - st) > 1e-9) return null; return { v, st }; };
    for (let r = R1; r <= R2; r++) for (let c = C1; c <= C2; c++) {
      if (r >= s.r1 && r <= s.r2 && c >= s.c1 && c <= s.c2) continue;
      const e = cellAt(g, r, c); if (!e) continue;
      const dr = r - s.r1, dc = c - s.c1; const ri = ((dr % nr) + nr) % nr, ci = ((dc % nc) + nc) % nc;
      let val = srcVals[ri][ci];
      if (f.to && f.to.r != null && c >= s.c1 && c <= s.c2) { const ser = colSeries(ci); if (ser) val = ser.v[0] + ser.st * dr; }
      setVal(e, val);
    }
    sel = { g, r1: Math.min(s.r1, R1), r2: Math.max(s.r2, R2), c1: Math.min(s.c1, C1), c2: Math.max(s.c2, C2) }; multi = true; paint(); g.after();
    if (typeof showToast === 'function') showToast('✓ Filled', 'success');
  }

  document.addEventListener('focusin', function (ev) {
    if (down || fill) return;
    const g = gridOf(ev.target); if (!g) return; const p = pos(g, ev.target); if (!p || p.c < 0) return;
    if (multi && sel && sel.g.key === g.key && p.r >= sel.r1 && p.r <= sel.r2 && p.c >= sel.c1 && p.c <= sel.c2) return;
    sel = { g, r1:p.r, r2:p.r, c1:p.c, c2:p.c }; multi = false; paint();
  });

  const tsv = () => valuesOf(sel.g, sel.r1, sel.r2, sel.c1, sel.c2).map(r => r.join('\t')).join('\n');
  document.addEventListener('keydown', function (ev) {
    if (!sel || !multi) return;
    const k = ev.key.toLowerCase();
    if ((ev.ctrlKey || ev.metaKey) && (k === 'c' || k === 'x')) {
      ev.preventDefault(); const t = tsv();
      const done = () => { if (typeof showToast === 'function') showToast('✓ Copied — paste into Excel', 'success'); if (k === 'x') clearSel(); };
      if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(t).then(done, () => legacy(t, done)); else legacy(t, done);
    } else if (k === 'delete' || k === 'backspace') { ev.preventDefault(); clearSel(); }
    else if (k === 'escape') { sel = null; multi = false; paint(); }
  }, true);
  function legacy(t, done) { const ta = document.createElement('textarea'); ta.value = t; ta.style.cssText = 'position:fixed;opacity:0'; document.body.appendChild(ta); ta.select(); try { document.execCommand('copy'); done(); } catch (e) {} ta.remove(); }
  function clearSel() { for (let r = sel.r1; r <= sel.r2; r++) for (let c = sel.c1; c <= sel.c2; c++) { const e = cellAt(sel.g, r, c); if (e) setVal(e, ''); } sel.g.after(); }

  // paste while a block is selected (focus is not inside a box)
  document.addEventListener('paste', function (ev) {
    if (!sel || !multi) return;
    const a = document.activeElement; if (a && a.matches && a.matches('input,textarea') && !a.closest('.xl-sel')) return;
    const text = (ev.clipboardData || window.clipboardData).getData('text'); if (!text) return;
    ev.preventDefault(); ev.stopImmediatePropagation();
    const g = sel.g; let data = text.replace(/\r/g,'').replace(/\n$/,'').split('\n').map(l => l.split('\t'));
    if (data.length === 1 && data[0].length === 1) { for (let r = sel.r1; r <= sel.r2; r++) for (let c = sel.c1; c <= sel.c2; c++) { const e = cellAt(g, r, c); if (e) setVal(e, data[0][0]); } }
    else data.forEach((line, i) => {
      for (let guard = 0; g.rows().length <= sel.r1 + i && guard < 5; guard++) { const b = g.rows().length; g.add(); if (g.rows().length === b) break; }
      line.forEach((v, j) => { const e = cellAt(g, sel.r1 + i, sel.c1 + j); if (e) setVal(e, v); });
    });
    g.after(); if (typeof showToast === 'function') showToast('✓ Pasted', 'success'); paint();
  }, true);

  // paste straight into a box (focus inside): the block spreads right and down from that box
  document.addEventListener('paste', function (ev) {
    const el = ev.target; if (!el || !el.matches || !el.matches('input,textarea') || el.readOnly || el.disabled) return;
    const g = gridOf(el); if (!g) return;
    const text = (ev.clipboardData || window.clipboardData).getData('text');
    if (!text || (text.indexOf('\t') < 0 && !/\r?\n./.test(text))) return;       // single value → normal paste
    const data = text.replace(/\r/g,'').replace(/\n$/,'').split('\n').map(l => l.split('\t'));
    ev.preventDefault(); ev.stopImmediatePropagation();
    const p = pos(g, el); if (!p || p.c < 0) return;
    data.forEach((line, i) => {
      for (let guard = 0; g.rows().length <= p.r + i && guard < 5; guard++) { const b = g.rows().length; g.add(); if (g.rows().length === b) break; }
      line.forEach((v, j) => { const e = cellAt(g, p.r + i, p.c + j); if (e) setVal(e, v); });
    });
    g.after(); if (typeof showToast === 'function') showToast('✓ Pasted ' + data.length + ' row' + (data.length > 1 ? 's' : ''), 'success');
  }, true);
})();
</script>
<script>
// ── AUTO-SAVE: every change saves by itself — no Save button / Enter needed ──
document.addEventListener('DOMContentLoaded', function () {
  var __sb = document.querySelector('button[onclick="saveAll()"]'); if (__sb) __sb.style.visibility = 'visible';   // shown only if auto-save does NOT take over
  if (typeof saveAll !== 'function') return;
  if (typeof REPORT_LOCKED !== 'undefined' && REPORT_LOCKED) return;
  const origToast = window.showToast;
  let quiet = false;
  if (typeof origToast === 'function') {
    window.showToast = function (m, t) { if (quiet && t !== 'error') return; return origToast.apply(this, arguments); };
  }
  let timer = null, running = false, again = false, dirty = false;
  async function run() {
    if (running) { again = true; return; }
    running = true; dirty = false; quiet = true;
    try { await saveAll(); }
    catch (e) { quiet = false; if (origToast) origToast('❌ Auto-save failed — check your connection', 'error'); }
    quiet = false; running = false;
    if (again) { again = false; run(); }
  }
  function schedule(ms) { dirty = true; clearTimeout(timer); timer = setTimeout(run, ms); }
  const skip = el => !el || !el.matches || !el.matches('input,select,textarea') || el.readOnly || el.disabled ||
    el.closest('#filterForm,.sr-controls,#lockPopover,.lock-wrap,.se-controls');
  document.addEventListener('input',  e => { if (!skip(e.target)) schedule(900); });
  document.addEventListener('change', e => { if (!skip(e.target)) schedule(200); });
  document.addEventListener('click', e => {
    const b = e.target.closest && e.target.closest('[onclick^="del"],[onclick^="pick"],.btn-del-row,.bdel');
    if (b) schedule(500);
  });
  window.addEventListener('beforeunload', e => { if (dirty || running) { e.preventDefault(); e.returnValue = ''; } });
  document.addEventListener('visibilitychange', () => { if (document.hidden && dirty) { clearTimeout(timer); run(); } });
  const sb = document.querySelector('button[onclick="saveAll()"]');
  if (sb) { const chip = document.createElement('span'); chip.textContent = '✓ Auto-save on';
    chip.style.cssText = 'font-family:var(--font-m);font-size:.72rem;font-weight:700;color:var(--accent);padding:6px 10px';
    sb.replaceWith(chip); }
});
</script>

<script>
// New design helpers: Short/Over colour state + group subtotals. Reads the figures the page already calculates (no formulas changed).
(function () {
  function num(id) { var e = document.getElementById(id); if (!e) return 0; var v = parseFloat(String(e.value != null && e.value !== '' ? e.value : e.textContent).replace(/,/g, '')); return isNaN(v) ? 0 : v; }
  function fmt(n) { return '₱' + n.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}); }
  function tick() {
    var a = document.getElementById('cw2-sum-gross'); if (a) a.textContent = 'Gross ' + fmt(num('gross_sales'));
    var b = document.getElementById('cw2-sum-swipe'); if (b) b.textContent = fmt(num('qr_palawan_pay') + num('card_payments'));
    var c = document.getElementById('cw2-sum-less'); if (c) c.textContent = '− ' + fmt(num('expenses') + num('unpaids') + num('discounts') + num('marketing_expense'));
    var so = document.getElementById('short_over'), row = so && so.closest('.sr-row.short');
    if (row) { var v = num('short_over'); row.setAttribute('data-state', v < -0.004 ? 'short' : (v > 0.004 ? 'over' : 'tally')); }
  }
  document.addEventListener('DOMContentLoaded', function () {
    var orig = window.recalc;
    if (typeof orig === 'function') window.recalc = function () { var r = orig.apply(this, arguments); tick(); return r; };
    tick();
    document.addEventListener('input', function () { setTimeout(tick, 0); }, true);
    setInterval(tick, 1500);
  });
})();
</script>

<script>
// Transactions: every text column (Plate No., Services, Staff, Remarks) widens to fit its longest entry, so nothing is cut off.
(function () {
  var COLS = [2, 3, 4, 10];   // 1-based: plate, services, staff, remarks
  var ctx = document.createElement('canvas').getContext('2d');
  function fit() {
    var tbl = document.getElementById('tx-table'); if (!tbl) return;
    COLS.forEach(function (c) {
      var th = tbl.querySelector('thead th:nth-child(' + c + ')'); if (!th) return;
      var w = 0;
      tbl.querySelectorAll('tbody tr').forEach(function (tr) {
        var inp = tr.children[c - 1] && tr.children[c - 1].querySelector('input'); if (!inp) return;
        ctx.font = getComputedStyle(inp).font;
        var t = (inp.value || inp.placeholder || '');
        w = Math.max(w, ctx.measureText(t).width);
      });
      ctx.font = '800 10px system-ui'; w = Math.max(w, ctx.measureText(th.textContent).width + 8);
      th.style.minWidth = Math.ceil(w + 28) + 'px';   // + cell padding and input padding
    });
  }
  document.addEventListener('DOMContentLoaded', function () {
    fit();
    document.addEventListener('input', function (e) { if (e.target.closest && e.target.closest('#tx-table')) fit(); }, true);
    document.addEventListener('change', function (e) { if (e.target.closest && e.target.closest('#tx-table')) setTimeout(fit, 0); }, true);
    var body = document.getElementById('tx-body');
    if (body && window.MutationObserver) new MutationObserver(function () { setTimeout(fit, 0); }).observe(body, {childList: true});
    window.addEventListener('load', fit); setTimeout(fit, 400); setInterval(fit, 2000);   // service picks / fonts loading
  });
})();
</script>