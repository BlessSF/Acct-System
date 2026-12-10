<?php
// ============================================================
//  lib/expense_sync.php — Disbursement → Expenses auto-posting
// ============================================================
//  Each Account Title (<branch>_acc_titles) has an "Expenses column"
//  setting. Every Disbursement entry under that title is posted to the
//  Expenses ledger (<branch>_expenses) as ONE linked row:
//
//    - the GROSS amount goes into the mapped Expenses column
//      (never the net-of-VAT amount);
//    - the VAT breakdown columns carry what the Disbursement entry has
//      (Amount w/ VAT = gross, VAT = input tax, Amount w/out VAT = net);
//    - TOTAL AMOUNT = gross, so the CHECK column is 0.00.
//
//  The Expenses page is view-only. Add / edit / delete happens in the
//  Disbursement and flows through here, so the two can never drift apart.
//
//  Titles with no Expenses column are simply not posted (the Disbursement
//  page flags them).  Currently enabled for the H branch only.
// ============================================================

/** Expenses columns a title may be mapped to: column => label shown in the setting. */
const EXP_SYNC_COLUMNS = [
    'purchases'            => 'Purchases',
    'salaries'             => 'Salaries',
    'rent'                 => 'Rent',
    'medicine'             => 'Medicine',
    'lpg'                  => 'LPG',
    'repairs_maintenance'  => 'Repairs & Maintenance',
    'fuel_trans'           => 'Fuel & Trans',
    'communication'        => 'Communication',
    'transportation'       => 'Transportation / Delivery fee',
    'light'                => 'Light',
    'drinking_water'       => 'Drinking Water',
    'water'                => 'Water',
    'sss_phic_hdmf'        => 'SSS / PHIC / HDMF',
    'taxes_licences'       => 'Taxes & Licences',
    'office_supplies'      => 'Office Supplies',
    'kitchen_supplies'     => 'Kitchen Supplies',
    'bio_pest_control'     => 'Bio Aug. / Pest Control',
    'representation'       => 'Representation',
    'miscellaneous'        => 'Miscellaneous',
    'sir_budoy_nikki'      => "Sir Budoy / M'Nikki",
    'staff_meal'           => 'Staff Meal',
    'pest_control_bio_aug' => 'Pest Control, Bio Aug',
    'commission_fees'      => 'Commission Fees',
    'exhaust_cleaning'     => 'Exhaust Cleaning',
    'bank_fees'            => 'Bank Fees',
    'admin_salary_shares'  => 'Admin Salary Shares',
    'marketing'            => 'Marketing',
    'sales_discounts'      => 'Sales Discounts',
    'pdc'                  => 'PDC',
    'ca'                   => 'CA',
    'withdrawal'           => 'Withdrawal',
    'depreciation_expense' => 'Depreciation Expense',
];

/** Starting suggestion for the H branch titles (can be changed on the Account Titles page). */
const EXP_SYNC_H_DEFAULTS = [
    'Purchases - Non-Vat'        => 'purchases',
    'Purchases - Vatable'        => 'purchases',
    'Kitchen Supplies'           => 'kitchen_supplies',
    'Solane'                     => 'lpg',
    'Miscellaneous'              => 'miscellaneous',
    'Rent'                       => 'rent',
    'Office Supplies'            => 'office_supplies',
    'Pest Control'               => 'bio_pest_control',
    'Advertisement'              => 'marketing',
    'Bio Augmentation'           => 'pest_control_bio_aug',
    'Fare & Transportation'      => 'transportation',
    'Fuel & Oil'                 => 'fuel_trans',
    'Repairs and Maintenance'    => 'repairs_maintenance',
    'Salaries and Wages'         => 'salaries',
    'Representation Expense'     => 'representation',
    'Meals'                      => 'staff_meal',
    'Taxes and Licenses'         => 'taxes_licences',
    'SSS, PHIC, HDMF Contribution' => 'sss_phic_hdmf',
    'Telephone, Light & Water'   => 'light',
    'Delivery Expense'           => 'transportation',
    'Commission Expense'         => 'commission_fees',
    "M'Nikki"                    => 'sir_budoy_nikki',
    'c/o Nikki'                  => 'sir_budoy_nikki',
    'Others'                     => 'miscellaneous',
];

function expSyncColClean($c): string {
    $c = (string)$c;
    return isset(EXP_SYNC_COLUMNS[$c]) ? $c : '';
}

/**
 * Make sure the schema is ready (idempotent, cheap):
 *   <titles>.expense_col   NULL = never set (gets the default), '' = deliberately not posted
 *   <expenses>.disbursement_id   link to the Disbursement entry
 */
function expSyncEnsure(PDO $pdo, string $titlesTable, string $expTable, array $defaults = []): void {
    $has = fn($t, $c) => (bool)$pdo->query("SHOW COLUMNS FROM `$t` LIKE '$c'")->fetch();
    if (!$has($titlesTable, 'expense_col')) {
        try { $pdo->exec("ALTER TABLE `$titlesTable` ADD COLUMN `expense_col` varchar(40) NULL DEFAULT NULL"); } catch (Throwable $e) {}
    }
    if (!$has($expTable, 'disbursement_id')) {
        try { $pdo->exec("ALTER TABLE `$expTable` ADD COLUMN `disbursement_id` int(11) NULL DEFAULT NULL"); } catch (Throwable $e) {}
        try { $pdo->exec("ALTER TABLE `$expTable` ADD UNIQUE KEY `uniq_disbursement` (`disbursement_id`)"); } catch (Throwable $e) {}
    }
    if ($defaults) {
        $st = $pdo->prepare("UPDATE `$titlesTable` SET `expense_col`=? WHERE `title`=? AND `expense_col` IS NULL");
        foreach ($defaults as $title => $col) $st->execute([$col, $title]);
    }
}

/** title => expense column ('' when not posted). */
function expSyncTitleMap(PDO $pdo, string $titlesTable): array {
    $map = [];
    foreach ($pdo->query("SELECT `title`, `expense_col` FROM `$titlesTable`")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $map[$r['title']] = expSyncColClean($r['expense_col']);
    }
    return $map;
}

/** Post (or re-post / remove) the Expenses row for one Disbursement entry. Returns 'synced' | 'removed' | 'unmapped'. */
function expSyncOne(PDO $pdo, string $disbTable, string $expTable, string $titlesTable, int $disbId, ?array $map = null): string {
    $st = $pdo->prepare("SELECT * FROM `$disbTable` WHERE id=?");
    $st->execute([$disbId]);
    $d = $st->fetch(PDO::FETCH_ASSOC);
    if (!$d) { // entry is gone
        $pdo->prepare("DELETE FROM `$expTable` WHERE `disbursement_id`=?")->execute([$disbId]);
        return 'removed';
    }
    $map = $map ?? expSyncTitleMap($pdo, $titlesTable);
    $col = $map[$d['account_title']] ?? '';
    if ($col === '' || empty($d['entry_date'])) {
        $pdo->prepare("DELETE FROM `$expTable` WHERE `disbursement_id`=?")->execute([$disbId]);
        return 'unmapped';
    }

    $gross = round((float)$d['gross'], 2);
    $row = [
        'expense_date'    => $d['entry_date'],
        'voucher_no'      => '',
        'tin'             => $d['tin'],
        'company_name'    => $d['company_name'],
        'address'         => $d['address'],
        'particulars'     => $d['particular'],
        'document_type'   => $d['account_title'],
        'document_no'     => $d['invoice_no'],
        'amount_w_vat'    => $gross,
        'vat'             => round((float)$d['input_tax'], 2),
        'amount_wo_vat'   => round((float)$d['net_of_vat'], 2),
        'non_vat'         => 0,
        'total_amount'    => $gross,
        'row_total'       => $gross,
        'saved_by'        => $d['saved_by'],
    ];
    foreach (array_keys(EXP_SYNC_COLUMNS) as $c) $row[$c] = ($c === $col) ? $gross : 0;

    $ex = $pdo->prepare("SELECT id FROM `$expTable` WHERE `disbursement_id`=?");
    $ex->execute([$disbId]);
    $existing = $ex->fetchColumn();
    if ($existing) {
        $sets = implode(',', array_map(fn($k) => "`$k`=?", array_keys($row)));
        $pdo->prepare("UPDATE `$expTable` SET $sets WHERE id=?")->execute([...array_values($row), $existing]);
    } else {
        $row['disbursement_id'] = $disbId;
        $cols = implode(',', array_map(fn($k) => "`$k`", array_keys($row)));
        $pdo->prepare("INSERT INTO `$expTable` ($cols) VALUES (" . implode(',', array_fill(0, count($row), '?')) . ")")
            ->execute(array_values($row));
    }
    return 'synced';
}

/**
 * Re-post many entries at once. $onlyTitle limits it to one account title,
 * $from/$to (Y-m-d, $to exclusive) to a date range. Returns counts.
 */
function expSyncMany(PDO $pdo, string $disbTable, string $expTable, string $titlesTable,
                     ?string $onlyTitle = null, ?string $from = null, ?string $to = null): array {
    $where = []; $args = [];
    if ($onlyTitle !== null) { $where[] = 'account_title=?'; $args[] = $onlyTitle; }
    if ($from)               { $where[] = 'entry_date>=?';   $args[] = $from; }
    if ($to)                 { $where[] = 'entry_date<?';    $args[] = $to; }
    $st = $pdo->prepare("SELECT id FROM `$disbTable`" . ($where ? ' WHERE ' . implode(' AND ', $where) : ''));
    $st->execute($args);
    $map = expSyncTitleMap($pdo, $titlesTable);
    $n = ['synced' => 0, 'unmapped' => 0, 'removed' => 0];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $n[expSyncOne($pdo, $disbTable, $expTable, $titlesTable, (int)$id, $map)]++;
    }
    return $n;
}

/** Remove the Expenses row that belongs to a deleted Disbursement entry. */
function expSyncDelete(PDO $pdo, string $expTable, int $disbId): void {
    $pdo->prepare("DELETE FROM `$expTable` WHERE `disbursement_id`=?")->execute([$disbId]);
}

/** The H Expenses table (same definition as h/h_expenses.php) so Disbursement can post to it before the Expenses page was ever opened. */
function expSyncCreateExpenses(PDO $pdo, string $table = 'h_expenses'): void {
    $table = preg_replace('/[^a-z0-9_]/i', '', $table);
    $pdo->exec("CREATE TABLE IF NOT EXISTS `$table` (
    `id`                    int(11) NOT NULL AUTO_INCREMENT,
    `expense_date`          date NOT NULL,
    `voucher_no`            varchar(100) DEFAULT '',
    `tin`                   varchar(100) DEFAULT '',
    `company_name`          varchar(255) DEFAULT '',
    `address`               varchar(255) DEFAULT '',
    `particulars`           varchar(255) DEFAULT '',
    `document_type`         varchar(100) DEFAULT '',
    `document_no`           varchar(100) DEFAULT '',
    `amount_w_vat`          decimal(12,2) DEFAULT 0.00,
    `vat`                   decimal(12,2) DEFAULT 0.00,
    `amount_wo_vat`         decimal(12,2) DEFAULT 0.00,
    `non_vat`               decimal(12,2) DEFAULT 0.00,
    `total_amount`          decimal(12,2) DEFAULT 0.00,
    `purchases`             decimal(12,2) DEFAULT 0.00,
    `salaries`              decimal(12,2) DEFAULT 0.00,
    `rent`                  decimal(12,2) DEFAULT 0.00,
    `medicine`              decimal(12,2) DEFAULT 0.00,
    `lpg`                   decimal(12,2) DEFAULT 0.00,
    `repairs_maintenance`   decimal(12,2) DEFAULT 0.00,
    `fuel_trans`            decimal(12,2) DEFAULT 0.00,
    `communication`         decimal(12,2) DEFAULT 0.00,
    `transportation`        decimal(12,2) DEFAULT 0.00,
    `light`                 decimal(12,2) DEFAULT 0.00,
    `drinking_water`        decimal(12,2) DEFAULT 0.00,
    `water`                 decimal(12,2) DEFAULT 0.00,
    `sss_phic_hdmf`         decimal(12,2) DEFAULT 0.00,
    `taxes_licences`        decimal(12,2) DEFAULT 0.00,
    `office_supplies`       decimal(12,2) DEFAULT 0.00,
    `kitchen_supplies`      decimal(12,2) DEFAULT 0.00,
    `bio_pest_control`      decimal(12,2) DEFAULT 0.00,
    `representation`        decimal(12,2) DEFAULT 0.00,
    `miscellaneous`         decimal(12,2) DEFAULT 0.00,
    `sir_budoy_nikki`       decimal(12,2) DEFAULT 0.00,
    `staff_meal`            decimal(12,2) DEFAULT 0.00,
    `pest_control_bio_aug`  decimal(12,2) DEFAULT 0.00,
    `commission_fees`       decimal(12,2) DEFAULT 0.00,
    `exhaust_cleaning`      decimal(12,2) DEFAULT 0.00,
    `bank_fees`             decimal(12,2) DEFAULT 0.00,
    `admin_salary_shares`   decimal(12,2) DEFAULT 0.00,
    `marketing`             decimal(12,2) DEFAULT 0.00,
    `sales_discounts`       decimal(12,2) DEFAULT 0.00,
    `pdc`                   decimal(12,2) DEFAULT 0.00,
    `ca`                    decimal(12,2) DEFAULT 0.00,
    `withdrawal`            decimal(12,2) DEFAULT 0.00,
    `depreciation_expense`  decimal(12,2) DEFAULT 0.00,
    `row_total`             decimal(12,2) DEFAULT 0.00,
    `saved_by`              varchar(100) DEFAULT NULL,
    `created_at`            timestamp NOT NULL DEFAULT current_timestamp(),
    `updated_at`            timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    PRIMARY KEY (`id`),
    KEY `idx_date` (`expense_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    // Self-repair: a table restored from a database export can lose its PRIMARY KEY / AUTO_INCREMENT on `id`
    // (every new row then fails or gets id 0, so Disbursement entries never reach the Expenses ledger / COGS).
    try {
        $col = $pdo->query("SHOW COLUMNS FROM `$table` LIKE 'id'")->fetch(PDO::FETCH_ASSOC);
        if ($col && stripos((string)$col['Extra'], 'auto_increment') === false) {
            $bad = (int)$pdo->query("SELECT COUNT(*) FROM `$table` WHERE id = 0 OR id IN (SELECT id FROM (SELECT id FROM `$table` GROUP BY id HAVING COUNT(*) > 1) d)")->fetchColumn();
            if ($bad > 0 || $col['Key'] !== 'PRI') {
                $pdo->exec("SET @exp_i := 0");
                $pdo->exec("UPDATE `$table` SET id = (@exp_i := @exp_i + 1) ORDER BY expense_date, updated_at");
            }
            if ($col['Key'] === 'PRI') $pdo->exec("ALTER TABLE `$table` MODIFY `id` int(11) NOT NULL AUTO_INCREMENT");
            else                       $pdo->exec("ALTER TABLE `$table` ADD PRIMARY KEY (`id`), MODIFY `id` int(11) NOT NULL AUTO_INCREMENT");
        }
    } catch (Throwable $e) {}
}

// Backwards-compatible wrapper (H branch).
function expSyncCreateHExpenses(PDO $pdo): void { expSyncCreateExpenses($pdo, 'h_expenses'); }
// Same default title → column map is used by every branch.
const EXP_SYNC_DEFAULTS = EXP_SYNC_H_DEFAULTS;

/**
 * Keep a branch's COGS "PURC." equal to the Purchases column of its Expenses ledger
 * (Disbursement "Purchases - Non-Vat" / "Purchases - Vatable" land in that column).
 *
 *  - month already has COGS row(s): the last row's PURC. is set so that the month's
 *    PURC. total equals the ledger total, and COS is recomputed (BEG + PURC - END - MKTG).
 *  - no COGS row: nothing is created (the page shows the ledger total in the Purchases card).
 * Every month that already has a COGS row is refreshed too, which covers an entry
 * whose date was moved to another month or that was deleted.
 */
// Which COGS Monitoring "BILLING TO COMMI (COGS)" column feeds the STELLA line for a month:
// 'rhea' (default) or 'kitchen'. Saved per month in stella_cogs_monitoring_set (changed by the buttons).
function stellaCommiSource(PDO $pdo, int $y, int $m, string $setTable = 'stella_cogs_monitoring_set', string $default = 'rhea'): string {
    $setTable = preg_replace('/[^a-z0-9_]/i', '', $setTable);
    try {
        $q = $pdo->prepare("SELECT commi_source FROM `$setTable` WHERE ym=?");
        $q->execute([sprintf('%04d-%02d', $y, $m)]);
        $v = $q->fetchColumn();
        if ($v === 'kitchen' || $v === 'rhea') return $v;
    } catch (Throwable $e) {}
    return $default;
}

// Permanent "Purchases by Commi" line that is read live from another page (not typed):
//   stella_cogs -> STELLA = month total of COGS Monitoring's BILLING TO COMMI (COGS) column,
//   RHEA COPY (default) or STELLA KITCHEN COPY, whichever is selected for that month.
function expCommiAutoTotal(PDO $pdo, string $cogsTable, int $y, int $m): float {
    // branch COGS table => [COGS Monitoring table, store name]
    $map = ['stella_cogs' => ['stella_cogs_monitoring', 'Stella'], 'dois_cogs' => ['dois_cogs_monitoring', 'Dois']];
    if (!isset($map[$cogsTable])) return 0.0;
    [$monTable, $store] = $map[$cogsTable];
    $col = (stellaCommiSource($pdo, $y, $m, $monTable . '_set', $cogsTable === 'dois_cogs' ? 'kitchen' : 'rhea') === 'kitchen') ? 'sm_kitchen_copy' : 'rhea_copy';
    try {
        $from = sprintf('%04d-%02d-01', $y, $m);
        $q = $pdo->prepare("SELECT COALESCE(SUM(`$col`),0) FROM `$monTable` WHERE store_name=? AND entry_date BETWEEN ? AND ?");
        $q->execute([$store, $from, date('Y-m-t', strtotime($from))]);
        return round((float)$q->fetchColumn(), 2);
    } catch (Throwable $e) { return 0.0; }
}

// ── Stella: Month End Inventory GRAND TOTAL → COGS END. (and next month's BEG.) ──
// The grand total is the one for the LAST day of the month that has inventory entries
// (the page keeps one list per day, and "Duplicate to Other Days" copies it, so the days must not be added up).
// Returns null when the month has no inventory entries yet.
function stellaMeiGrandTotal(PDO $pdo, int $y, int $m, string $meiTable = 'stella_month_end_inv', string $store = 'Stella'): ?float {
    $meiTable = preg_replace('/[^a-z0-9_]/i', '', $meiTable);
    try {
        $q = $pdo->prepare("SELECT MAX(inv_date) FROM `$meiTable` WHERE store_name=? AND inv_year=? AND inv_month=?");
        $q->execute([$store, $y, $m]);
        $d = $q->fetchColumn();
        if (!$d) return null;
        $q = $pdo->prepare("SELECT COALESCE(SUM(total_amount),0) FROM `$meiTable` WHERE store_name=? AND inv_date=?");
        $q->execute([$store, $d]);
        return round((float)$q->fetchColumn(), 2);
    } catch (Throwable $e) { return null; }
}
// Puts the grand total into that month's COGS END. (recomputing COS), then copies it into next month's BEG.
function stellaCogsSyncEnd(PDO $pdo, int $y, int $m, string $cogsTable = 'stella_cogs', string $meiTable = 'stella_month_end_inv', string $store = 'Stella'): void {
    $cogsTable = preg_replace('/[^a-z0-9_]/i', '', $cogsTable);
    $end = stellaMeiGrandTotal($pdo, $y, $m, $meiTable, $store);
    if ($end === null) return;
    try {
        $pdo->prepare("UPDATE `$cogsTable` SET end_inv=?, cos=beg + purc - mktg_cost - ?
                       WHERE store_name=? AND cogs_year=? AND cogs_month=? AND ABS(end_inv - ?) > 0.004")
            ->execute([$end, $end, $store, $y, $m, $end]);
        $ny = $y; $nm = $m + 1; if ($nm > 12) { $nm = 1; $ny++; }
        $pdo->prepare("UPDATE `$cogsTable` SET beg=?, cos=? + purc - mktg_cost - end_inv
                       WHERE store_name=? AND cogs_year=? AND cogs_month=? AND ABS(beg - ?) > 0.004")
            ->execute([$end, $end, $store, $ny, $nm, $end]);
    } catch (Throwable $e) {}
}

// ── Dois: same helpers, pointed at the Dois tables ──
function doisCommiSource(PDO $pdo, int $y, int $m): string { return stellaCommiSource($pdo, $y, $m, 'dois_cogs_monitoring_set', 'kitchen'); }   // Dois: the Excel counts the DOIS KITCHEN COPY (column B) unless switched
function doisMeiGrandTotal(PDO $pdo, int $y, int $m): ?float { return stellaMeiGrandTotal($pdo, $y, $m, 'dois_month_end_inv', 'Dois'); }
function doisCogsSyncEnd(PDO $pdo, int $y, int $m): void { stellaCogsSyncEnd($pdo, $y, $m, 'dois_cogs', 'dois_month_end_inv', 'Dois'); }

require_once __DIR__ . '/h_fs_source.php';   // H "Source" switch (Copy of SUM / original Sum)

function expSyncCogsPurchases(PDO $pdo, string $cogsTable, string $expTable, string $store,
                              ?string $date = null, bool $create = true, string $meiTable = '', string $disTable = ''): void {
    $cogsTable = preg_replace('/[^a-z0-9_]/i', '', $cogsTable);
    $expTable  = preg_replace('/[^a-z0-9_]/i', '', $expTable);
    $disTable  = preg_replace('/[^a-z0-9_]/i', '', $disTable);
    // PURC. source. With a disbursement table: Purchases - Non-Vat + Purchases - Vatable + Carwash Purchases
    // (the same numbers the Sum page shows). Net of VAT — except H's Disbursement, which follows the saved H "Source"
    // switch (lib/h_fs_source.php): Copy of SUM sums Oct & Nov on GROSS, the original Sum is Net of VAT every month.
    // Without a disbursement table: the Expenses "purchases" column (old behaviour).
    $purcSum = function (string $from, string $to) use ($pdo, $expTable, $disTable): float {
        if ($disTable !== '') {
            $amtCol = ($disTable === 'h_disbursement') ? hFsAmountColumn($pdo, (int)date('n', strtotime($from))) : 'net_of_vat';
            $q = $pdo->prepare("SELECT COALESCE(SUM(`$amtCol`),0) FROM `$disTable` WHERE entry_date >= ? AND entry_date <= ? AND account_title IN ('Purchases - Non-Vat','Purchases - Vatable','Carwash Purchases')");
        } else {
            $q = $pdo->prepare("SELECT COALESCE(SUM(purchases),0) FROM `$expTable` WHERE expense_date >= ? AND expense_date <= ?");
        }
        $q->execute([$from, $to]);
        return round((float)$q->fetchColumn(), 2);
    };
    // remove the rows an earlier version auto-created (untouched ones only)
    try { $pdo->prepare("DELETE FROM `$cogsTable` WHERE store_name=? AND saved_by='Auto (Disbursement)'")->execute([$store]); } catch (Throwable $e) {}
    $months = [];
    $q = $pdo->prepare("SELECT DISTINCT cogs_year y, cogs_month m FROM `$cogsTable` WHERE store_name=?");
    $q->execute([$store]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $months["{$r['y']}-{$r['m']}"] = [(int)$r['y'], (int)$r['m'], false];
    if ($date && preg_match('/^(\d{4})-(\d{2})-\d{2}$/', $date, $mm)) {
        $months[(int)$mm[1] . '-' . (int)$mm[2]] = [(int)$mm[1], (int)$mm[2], $create];
    }
    // Optional "Purchases by Commi" table (<cogsTable>_commi, e.g. stella_cogs_commi): its month net
    // (Add rows minus Less rows) is added on top of the Disbursement purchases in the month-end row's PURC.
    $commiTable = $cogsTable . '_commi';
    $hasCommi = false;
    try { $hasCommi = (bool)$pdo->query("SHOW TABLES LIKE " . $pdo->quote($commiTable))->fetchColumn(); } catch (Throwable $e) {}
    $commiNet = function (int $y, int $m) use ($pdo, $commiTable, $hasCommi, $cogsTable): float {
        if (!$hasCommi) return 0.0;
        $q = $pdo->prepare("SELECT COALESCE(SUM(sign * amount),0) FROM `$commiTable` WHERE c_year=? AND c_month=?");
        $q->execute([$y, $m]);
        return round((float)$q->fetchColumn() + expCommiAutoTotal($pdo, $cogsTable, $y, $m), 2);
    };
    foreach ($months as [$y, $m, $mayCreate]) {
        $total = $purcSum(sprintf('%04d-%02d-01', $y, $m), date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $y, $m))));

        $rs = $pdo->prepare("SELECT * FROM `$cogsTable` WHERE store_name=? AND cogs_year=? AND cogs_month=? ORDER BY cogs_date ASC, id ASC");
        $rs->execute([$store, $y, $m]);
        $rows = $rs->fetchAll(PDO::FETCH_ASSOC);

        if ($rows) {
            // Each COGS row (e.g. the 15th and the last day of the month) gets the purchases dated AFTER the
            // previous row up to its own date; the last row also takes anything dated after it, so the month
            // total always equals the Disbursement purchases.
            $monthStart = sprintf('%04d-%02d-01', $y, $m);
            $monthEnd   = date('Y-m-t', strtotime($monthStart));
            $n = count($rows);
            for ($i = 0; $i < $n; $i++) {
                $lower = $i === 0 ? date('Y-m-d', strtotime($monthStart . ' -1 day')) : $rows[$i - 1]['cogs_date'];
                // the last row takes the rest of the month — unless it is only a mid-month (15th or earlier) row
                $upper = ($i === $n - 1 && (int)date('j', strtotime($rows[$i]['cogs_date'])) > 15) ? $monthEnd : $rows[$i]['cogs_date'];
                $purc = $purcSum(date('Y-m-d', strtotime($lower . ' +1 day')), $upper);
                if ($i === $n - 1 && $upper === $monthEnd) $purc = round($purc + $commiNet($y, $m), 2);
                $r = $rows[$i];
                $cos = round((float)$r['beg'] + $purc - (float)$r['end_inv'] - (float)$r['mktg_cost'], 2);
                if ((float)$r['purc'] === $purc && (float)$r['cos'] === $cos) continue;
                $pdo->prepare("UPDATE `$cogsTable` SET purc=?, cos=? WHERE id=?")->execute([$purc, $cos, $r['id']]);
            }
        }
    }
}