<?php
// ============================================================
//  dois_income_statement.php — Dois Income Statement (FS layout)
//
//  Same layout and formulas as the "DOIS" sheet of the Dois Income Statement workbook.
//  Everything is connected, nothing has to be typed twice:
//    Net Sales        ← Dois Sales Report / Summary (Store Gross)   (can be overtyped)
//    Sales Discount   ← Dois Sales Report / Summary (Discount total)
//    Cost of Sales    ← Dois COGS page (Cost of Sales of the month)
//    Expense lines    ← Dois Disbursement, grouped by Account Title (see $FS_LINES below)
//  Typed here (saved automatically): Other Income, Depreciation, VAT Payment, Extra Expenses,
//  Owner / Shareholders pull-out, plus an "+ other" amount beside the lines that have one
// ============================================================
require_once '../config.php';
require_once '../auth.php';
requireLogin();

if (isBranch() && currentBranch() !== 'Dois') {
    header('Location: ../dashboard.php');
    exit;
}

$pdo  = getPDO();
$user = currentUser();

// ── Filters ───────────────────────────────────────────────
$year  = (int)($_GET['year']  ?? date('Y'));
$month = (int)($_GET['month'] ?? date('n'));
if ($year  < 2000 || $year  > 2100) $year  = (int)date('Y');
if ($month < 1    || $month > 12)   $month = (int)date('n');
$basis   = (($_GET['basis'] ?? 'gross') === 'net') ? 'net' : 'gross';      // gross = what the DOIS sheet uses
$compare = (($_GET['compare'] ?? '') === '1');   // show the previous month beside it
$prevY = $month === 1 ? $year - 1 : $year;
$prevM = $month === 1 ? 12 : $month - 1;

// ── Typed-in lines (saved automatically) ──────────────────
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `dois_is_manual` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `fy` int(4) NOT NULL, `fm` tinyint(2) NOT NULL,
        `field` varchar(40) NOT NULL,
        `amount` decimal(15,2) NOT NULL DEFAULT 0.00,
        `saved_by` varchar(100) DEFAULT NULL,
        `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_fym` (`fy`,`fm`,`field`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
} catch (Throwable $e) {}

// Lines that get a "+ other" box beside them: line total = automatic amount (Disbursement) + the typed amount (saved automatically)
// (the Excel has things like =30368.5-918.5 or =1243+2000 on these lines)
const IS_EXTRA = ['transport_fuel' => 'transport_extra', 'lpg' => 'lpg_extra', 'pest' => 'pest_extra', 'salaries' => 'salaries_extra',
                  'gov_premium' => 'gov_extra', 'commission' => 'commission_extra', 'representation' => 'representation_extra',
                  'repairs' => 'repairs_extra', 'marketing' => 'marketing_extra', 'taxes' => 'taxes_extra'];
// Lines you simply type in (saved automatically). A typed amount replaces the Disbursement amount; empty = Disbursement amount.
const IS_OVERRIDE = ['admin_shares', 'management', 'communication', 'professional', 'system_dev', 'insurance', 'capex_roi'];
// Extra Expenses block of the workbook (typed, saved automatically)
const IS_EXTRA_EXP = ['x_team_building' => 'ADDITIONAL TEAM BUILDING SHARE', 'x_utak' => 'UTAK ANNUAL SUBSCRIPTION',
                      'x_permit' => 'BUSINESS RENEWAL PERMIT', 'x_influencer' => 'INFLUENCER & FB POST BOOSTING',
                      'x_obo' => 'OBO/OCCUPANCY PERMIT', 'x_consult' => 'CONSULTATION FEE SIR CHIEF ARIEL',
                      'x_vat_quarterly' => 'VAT QUARTERLY PAYMENT', 'x_loa' => 'ILOILO CITYHALL LOA'];
$MANUAL = array_merge(['net_sales', 'other_income', 'depreciation', 'vat_payment', 'owner_pull', 'share_pull'], IS_OVERRIDE, array_values(IS_EXTRA), array_keys(IS_EXTRA_EXP));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_manual'])) {
    header('Content-Type: application/json');
    $f  = $_POST['field'] ?? '';
    $fy = (int)($_POST['fy'] ?? 0); $fm = (int)($_POST['fm'] ?? 0);
    $raw = trim((string)($_POST['amount'] ?? ''));
    if (!in_array($f, $MANUAL, true) || $fy < 2000 || $fm < 1 || $fm > 12) { echo json_encode(['ok' => false, 'msg' => 'Bad request']); exit; }
    try {
        if ($raw === '') {
            $pdo->prepare("DELETE FROM dois_is_manual WHERE fy=? AND fm=? AND field=?")->execute([$fy, $fm, $f]);
        } else {
            $amt = (float)preg_replace('/[^0-9.\-]/', '', $raw);
            $pdo->prepare("INSERT INTO dois_is_manual (fy,fm,field,amount,saved_by) VALUES (?,?,?,?,?)
                           ON DUPLICATE KEY UPDATE amount=VALUES(amount), saved_by=VALUES(saved_by)")
                ->execute([$fy, $fm, $f, $amt, $user['name']]);
        }
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) { echo json_encode(['ok' => false, 'msg' => $e->getMessage()]); }
    exit;
}

// ── FS lines → Account Titles of the Dois Disbursement (edit here to change the grouping) ──
$FS_LINES = [
    'equipment_supplies' => ['Equipment and Supplies',            ['Kitchen Supplies', 'Other Equipment']],
    'transport_fuel'     => ['Transportation and Fuel',           ['Fare & Transportation', 'Fuel & Oil', 'Delivery Expense']],
    'lpg'                => ['LPG',                               ['Solane']],
    'rent'               => ['Rent',                              ['Rent', 'CUSA']],
    'water_elec'         => ['Water and Electricity',             ['Water', 'Light', 'Telephone, Light & Water']],
    'drinking_water'     => ['Drinking Water',                    ['Drinking Water']],
    'pest'               => ['Pest Control, Bio Aug,',            ['Pest Control', 'Bio Augmentation']],
    'exhaust'            => ['Exhaust Cleaning',                  ['Exhaust Cleaning']],
    'salaries'           => ['Salaries',                          ['Salaries and Wages']],
    'office'             => ['Office Equipment & Supplies',       ['Office Supplies', 'Office Equipment']],
    'gov_premium'        => ['Philhealth, Pag-ibig, SSS Premium', ['SSS, PHIC, HDMF Contribution']],
    'medical'            => ['Medical Supplies',                  ['Medicine']],
    'commission'         => ['AGENCY FEES/COMMISSION',            ['Commission Expense']],
    'staff_meal'         => ['Staff Meal',                        ['Staff Meals', 'Meals']],
    'representation'     => ['Representation/Employee Benefits',  ['Representation Expense']],
    'professional'       => ['Professional/Administrative Fees',  ['Professional Fee', 'Bookkeeping Fee']],
    'communication'      => ['Communication',                     ['Communication']],
    'freight'            => ['Freight Charge & Storage',          []],
    'repairs'            => ['Repairs and Maintenance',           ['Repairs and Maintenance']],
    'marketing'          => ['Sponsorship and Marketing',         ['Advertisement', 'Marketing']],
    'taxes'              => ['Taxes and Licenses-Others(Est)',    ['Taxes and Licenses']],
    'system_dev'         => ['System Development',                []],
    'management'         => ['Management Fee',                    ['Management Fees']],
    'insurance'          => ['Insurance',                         []],
    'admin_shares'       => ['ADMIN Shares',                      ['Admin Salary Share']],
    'capex_roi'          => ['CAPEX ROI',                         ['ROI']],
    'misc'               => ['Miscellaneous Expense',             ['Miscellaneous', 'Others']],
];
const IS_VAR_KEYS   = ['equipment_supplies', 'depreciation', 'transport_fuel', 'lpg'];
const IS_FIXED_KEYS = ['rent', 'water_elec', 'drinking_water', 'pest', 'exhaust', 'salaries'];
const IS_ADMIN_KEYS = ['office', 'gov_premium', 'medical', 'commission', 'staff_meal', 'representation', 'professional', 'communication',
                       'freight', 'repairs', 'marketing', 'taxes', 'system_dev', 'management', 'insurance', 'admin_shares', 'capex_roi', 'misc'];
$OTHER_TITLE_GROUPS = [   // titles that are real but not an expense line of this statement
    'Purchases (in COGS)' => ['Purchases - Non-Vat', 'Purchases - Vatable'],
];

$norm = function ($s) { $s = preg_replace('/\s+/', ' ', trim((string)$s)); return function_exists('mb_strtolower') ? mb_strtolower($s) : strtolower($s); };

// ── Build one month ───────────────────────────────────────
function hIsBuild(PDO $pdo, int $y, int $m, string $basis, array $FS_LINES, array $OTHER_TITLE_GROUPS, callable $norm): array
{
    // Disbursement totals per account title
    $sums = [];
    $total = 0.0;
    try {
        $st = $pdo->prepare("SELECT account_title, COALESCE(SUM(gross),0) g, COALESCE(SUM(net_of_vat),0) n, COUNT(*) c
                             FROM dois_disbursement WHERE YEAR(entry_date)=? AND MONTH(entry_date)=? GROUP BY account_title");
        $st->execute([$y, $m]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = $norm($r['account_title']);
            $v = $basis === 'net' ? (float)$r['n'] : (float)$r['g'];
            $sums[$k] = ['t' => $r['account_title'], 'v' => ($sums[$k]['v'] ?? 0) + $v, 'c' => ($sums[$k]['c'] ?? 0) + (int)$r['c']];
            $total += $v;
        }
    } catch (Throwable $e) {}

    $used = [];
    $take = function (array $titles) use (&$sums, &$used, $norm): array {
        $v = 0.0; $c = 0;
        foreach ($titles as $t) { $k = $norm($t); if (isset($sums[$k])) { $v += $sums[$k]['v']; $c += $sums[$k]['c']; $used[$k] = true; } }
        return [$v, $c];
    };

    $L = []; $cnt = [];
    foreach ($FS_LINES as $key => [$label, $titles]) { [$L[$key], $cnt[$key]] = $take($titles); }
    // Net Sales (auto) = Store Gross total, Sales Discount = Discount total — same rule as the Dois Summary Report:
    // the Sales Report of the day wins when it has a Gross, otherwise the saved Summary row is used.
    $L['sales_discount'] = 0.0; $cnt['sales_discount'] = 0;
    $L['net_sales_auto'] = 0.0;
    try {
        $sav = []; $sr = [];
        $q = $pdo->prepare("SELECT report_date, gross_sales g, discounted d FROM dois_report_entries WHERE store_name='Dois' AND YEAR(report_date)=? AND MONTH(report_date)=?");
        $q->execute([$y, $m]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $sav[$r['report_date']] = [(float)$r['g'], (float)$r['d']];
        $q = $pdo->prepare("SELECT report_date, gross_sales g, discount d FROM dois_sales_report WHERE store_name='Dois' AND YEAR(report_date)=? AND MONTH(report_date)=?");
        $q->execute([$y, $m]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $sr[$r['report_date']] = [(float)$r['g'], (float)$r['d']];
        $gross = 0.0; $disc = 0.0; $dn = 0;
        foreach (array_unique(array_merge(array_keys($sav), array_keys($sr))) as $d) {
            $pick = (isset($sr[$d]) && $sr[$d][0] != 0) ? $sr[$d] : ($sav[$d] ?? [0.0, 0.0]);
            $gross += $pick[0]; $disc += $pick[1]; if ($pick[1] != 0) $dn++;
        }
        $L['net_sales_auto'] = round($gross, 2); $L['sales_discount'] = round($disc, 2); $cnt['sales_discount'] = $dn;
    } catch (Throwable $e) {}
    [$purch, $purchCnt] = $take($OTHER_TITLE_GROUPS['Purchases (in COGS)']);

    // Cost of Sales from the Dois COGS page
    $L['cogs'] = 0.0; $cogsRows = 0;
    try {
        $st = $pdo->prepare("SELECT COALESCE(SUM(cos),0), COUNT(*) FROM dois_cogs WHERE store_name='Dois' AND cogs_year=? AND cogs_month=?");
        $st->execute([$y, $m]);
        [$L['cogs'], $cogsRows] = array_map('floatval', $st->fetch(PDO::FETCH_NUM));
    } catch (Throwable $e) {}

    // Typed-in lines
    $man = [];
    try {
        $st = $pdo->prepare("SELECT field, amount FROM dois_is_manual WHERE fy=? AND fm=?");
        $st->execute([$y, $m]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $man[$r['field']] = (float)$r['amount'];
    } catch (Throwable $e) {}
    // Depreciation is the same every month → carry the latest earlier value forward when none is typed for this month
    $depCarried = null;
    if (!array_key_exists('depreciation', $man)) {
        try {
            $st = $pdo->prepare("SELECT amount, fy, fm FROM dois_is_manual WHERE field='depreciation' AND (fy < ? OR (fy = ? AND fm < ?)) ORDER BY fy DESC, fm DESC LIMIT 1");
            $st->execute([$y, $y, $m]);
            if ($r = $st->fetch(PDO::FETCH_ASSOC)) { $man['depreciation'] = (float)$r['amount']; $depCarried = date('M Y', mktime(0, 0, 0, (int)$r['fm'], 1, (int)$r['fy'])); }
        } catch (Throwable $e) {}
    }
    // Transportation and Fuel = DF, FARE, FUEL (automatic, from the Disbursement) + a typed "other" amount (like =7144.5+3525 in Excel)
    foreach (IS_EXTRA as $__lk => $__ek) {
        $L[$__lk . '_auto'] = $L[$__lk];
        $L[$__ek]           = $man[$__ek] ?? 0.0;
        $L[$__lk]           = $L[$__lk . '_auto'] + $L[$__ek];
    }
    // ADMIN Shares: type it here (saved automatically); leave empty to use the Disbursement's "Admin Salary Share"
    foreach (IS_OVERRIDE as $__ok) {
        $L[$__ok . '_auto'] = $L[$__ok];
        if (array_key_exists($__ok, $man)) $L[$__ok] = $man[$__ok];
    }
    $L['other_income'] = $man['other_income'] ?? 0.0;
    $L['depreciation'] = $man['depreciation'] ?? 0.0;
    $L['vat_payment']  = $man['vat_payment']  ?? 0.0;
    $L['owner_pull']   = $man['owner_pull']   ?? 0.0;
    $L['share_pull']   = $man['share_pull']   ?? 0.0;
    foreach (IS_EXTRA_EXP as $__xk => $__xl) $L[$__xk] = $man[$__xk] ?? 0.0;
    $netSalesTyped = array_key_exists('net_sales', $man);
    $L['net_sales'] = $netSalesTyped ? $man['net_sales'] : $L['net_sales_auto'];

    // Not part of the statement
    $unmapped = [];
    foreach ($sums as $k => $s) if (!isset($used[$k]) && abs($s['v']) > 0.004) $unmapped[] = [$s['t'] === '' ? '(no account title)' : $s['t'], $s['v'], $s['c']];

    $L = hIsTotals($L);
    return ['L' => $L, 'cnt' => $cnt, 'man' => $man, 'netSalesTyped' => $netSalesTyped, 'depCarried' => $depCarried,
            'cogsRows' => (int)$cogsRows, 'purch' => $purch, 'purchCnt' => $purchCnt, 'unmapped' => $unmapped, 'total' => $total];
}
function hIsTotals(array $L): array
{
    $sum = function (array $keys) use ($L) { $s = 0.0; foreach ($keys as $k) $s += (float)($L[$k] ?? 0); return $s; };
    $L['gross_profit']  = $L['net_sales'] - $L['sales_discount'] - $L['cogs'];
    $L['var_total']     = $sum(IS_VAR_KEYS);
    $L['fixed_total']   = $sum(IS_FIXED_KEYS);
    $L['opex_total']    = $L['var_total'] + $L['fixed_total'];
    $L['admin_total']   = $sum(IS_ADMIN_KEYS);
    $L['total_exp']     = $L['opex_total'] + $L['admin_total'];
    $L['nibt']          = $L['gross_profit'] + $L['other_income'] - $L['total_exp'];
    $L['niat']          = $L['nibt'] - $L['vat_payment'];
    $L['extra_total']   = $sum(array_keys(IS_EXTRA_EXP));
    $L['net_after']     = $L['niat'] - $L['extra_total'];
    $L['net_income']    = $L['net_after'] - $L['owner_pull'] - $L['share_pull'];
    $L['add_dep']       = $L['depreciation'];
    $L['np_final']      = $L['net_income'] + $L['add_dep'];
    return $L;
}

$cur  = hIsBuild($pdo, $year, $month, $basis, $FS_LINES, $OTHER_TITLE_GROUPS, $norm);
$prev = $compare ? hIsBuild($pdo, $prevY, $prevM, $basis, $FS_LINES, $OTHER_TITLE_GROUPS, $norm) : null;

$monthLabel = strtoupper(date('F Y', mktime(0, 0, 0, $month, 1, $year)));
$prevLabel  = strtoupper(date('F Y', mktime(0, 0, 0, $prevM, 1, $prevY)));

$money = function ($n) { $n = (float)$n; return abs($n) < 0.005 ? '—' : number_format($n, 2, '.', ','); };
$pctOf = function ($n, $base) { return (abs($n) < 0.005 || abs($base) < 0.005) ? '' : number_format($n / $base * 100, 0) . '%'; };

// ── Row layout (mirrors the FS sheet) ─────────────────────
// [type, key, label]   types: sec (section heading) · line · total · grand · typed (editable) · note
$ROWS = [
    ['line',  'net_sales',      'Net Sales'],
    ['line',  'sales_discount', 'Sales Discount'],
    ['line',  'cogs',           'Cost of Sales'],
    ['total', 'gross_profit',   'Gross Profit'],
    ['typed', 'other_income',   'Other Income-Royalty'],
    ['sec',   '',               'Operating Expenses'],
    ['line',  'equipment_supplies', null], ['typed', 'depreciation', 'Depreciation Expense'], ['line', 'transport_fuel', null], ['line', 'lpg', null],
    ['sub',   'var_total',      'Total'],
    ['sec2',  '',               'Fixed:'],
    ['line',  'rent', null], ['line', 'water_elec', null], ['line', 'drinking_water', null], ['line', 'pest', null],
    ['line',  'exhaust', null], ['line', 'salaries', null],
    ['sub',   'fixed_total',    'Total'],
    ['total', 'opex_total',     'Total Operating Expenses'],
    ['sec',   '',               'General and Administrative Expenses'],
    ['line', 'office', null], ['line', 'gov_premium', null], ['line', 'medical', null], ['line', 'commission', null],
    ['line', 'staff_meal', null], ['line', 'representation', null], ['line', 'professional', null], ['line', 'communication', null],
    ['line', 'freight', null], ['line', 'repairs', null], ['line', 'marketing', null], ['line', 'taxes', null],
    ['line', 'system_dev', null], ['line', 'management', null], ['line', 'insurance', null],
    ['line', 'admin_shares', null], ['line', 'capex_roi', null], ['line', 'misc', null],
    ['total', 'admin_total',    'Total Administrative Expenses'],
    ['total', 'total_exp',      'Total Expenses'],
    ['grand', 'nibt',           'Net Income (Loss) Before Taxes'],
    ['typed', 'vat_payment',    'VAT PAYMENT'],
    ['grand', 'niat',           'Net Income after Tax'],
    ['sec',   '',               'EXTRA EXPENSES:'],
];
foreach (IS_EXTRA_EXP as $__xk => $__xl) $ROWS[] = ['typed', $__xk, $__xl];
$ROWS = array_merge($ROWS, [
    ['grand', 'net_after',      'Net after Extra Expenses'],
    ['typed', 'owner_pull',     'OWNER PULL OUTSHARES'],
    ['typed', 'share_pull',     'SHAREHOLDERS PULL OUT SHARES'],
    ['grand', 'net_income',     'NET INCOME'],
    ['line',  'add_dep',        'ADD BACK DEPRECIATION'],
    ['final', 'np_final',       'NET PROFIT ADD DEPRECIATION'],
]);
$labelOf = function ($key, $given) use ($FS_LINES) { return $given ?? ($FS_LINES[$key][0] ?? $key); };
$titlesOf = function ($key) use ($FS_LINES) { return isset($FS_LINES[$key]) ? implode(' + ', $FS_LINES[$key][1]) : ''; };

$pageTitle  = 'Dois Income Statement';
$activePage = 'dois_income_statement';
$bodyClass  = 'sp-dois_income_statement';
include '../layout.php';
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

<div class="is-controls">
  <form class="di-1" method="GET" id="isForm">
    <select name="month" class="form-control di-2" onchange="this.form.submit()">
      <?php for ($m = 1; $m <= 12; $m++): ?>
      <option value="<?= $m ?>" <?= $m === $month ? 'selected' : '' ?>><?= date('F', mktime(0, 0, 0, $m, 1)) ?></option>
      <?php endfor; ?>
    </select>
    <select name="year" class="form-control di-3" onchange="this.form.submit()">
      <?php for ($y = (int)date('Y') + 1; $y >= 2024; $y--): ?>
      <option value="<?= $y ?>" <?= $y === $year ? 'selected' : '' ?>><?= $y ?></option>
      <?php endfor; ?>
    </select>
    <select name="basis" class="form-control di-4" onchange="this.form.submit()">
      <option value="gross" <?= $basis === 'gross' ? 'selected' : '' ?>>Amount: Gross</option>
      <option value="net"   <?= $basis === 'net'   ? 'selected' : '' ?>>Amount: Net of VAT</option>
    </select>
    <input type="hidden" name="compare" value="<?= $compare ? '1' : '0' ?>">
  </form>
  <label class="di-5">
    <input type="checkbox" id="hideZero" onchange="toggleZero()"> Hide zero lines
  </label>
  <a href="dois_acc_title.php" class="btn btn-ghost">⚙ Account Titles</a>
  <a href="dois_disbursement.php?month=<?= sprintf('%04d-%02d', $year, $month) ?>" class="btn btn-ghost">🧾 Disbursement</a>
  <button type="button" class="btn btn-ghost" onclick="window.print()">🖨 Print</button>
  <a href="?year=<?= $year ?>&month=<?= $month ?>&basis=<?= $basis ?>&compare=<?= $compare ? '0' : '1' ?>" class="btn btn-ghost"><?= $compare ? '✕ Hide previous month' : '◧ Show previous month' ?></a>
</div>

<div class="is-wrap<?= $compare ? ' compare' : '' ?>">
<div class="is-card">
  <div class="fs-title">
    <b>DOIS INCOME STATEMENT <?= (int)$year ?></b>
    <span>Dois Branch · expenses from Dois Disbursement by Account Title · shown as <?= $basis === 'net' ? 'Net of VAT' : 'Gross (incl. VAT)' ?></span>
  </div>

  <table class="fs-table" data-keynav-hinted="1" id="fsTable">
    <thead>
      <tr>
        <th></th>
        <?php if ($compare): ?><th><?= htmlspecialchars($prevLabel) ?></th><th class="di-6"></th><?php endif; ?>
        <th class="cur"><?= htmlspecialchars($monthLabel) ?></th><th class="cur di-6"></th>
      </tr>
    </thead>
    <tbody>
    <?php
    foreach ($ROWS as [$type, $key, $given]):
        if ($type === 'sec' || $type === 'sec2'):
            $cols = $compare ? 5 : 3; ?>
      <tr class="<?= $type ?>"><td colspan="<?= $cols ?>"><?= htmlspecialchars($given) ?></td></tr>
    <?php   continue; endif;
        $label = $labelOf($key, $given);
        $vCur  = $cur['L'][$key] ?? 0; $vPrev = $prev ? ($prev['L'][$key] ?? 0) : 0;
        $isTyped = ($type === 'typed') || $key === 'net_sales' || in_array($key, IS_OVERRIDE, true);
        $zero = ($type === 'line' && !in_array($key, IS_OVERRIDE, true) && !isset(IS_EXTRA[$key]) && abs($vCur) < 0.005 && (!$prev || abs($vPrev) < 0.005));
        $tip  = $titlesOf($key);
        $showPct = !in_array($key, ['net_sales'], true);
        $rowClass = $type . ($zero ? ' zero' : '');
        $negCls = function ($v) use ($key) { return ($v < 0 && in_array($key, ['gross_profit','nibt','niat','net_after','net_income','np_final'], true)) ? 'neg' : ''; };
    ?>
      <tr class="<?= $rowClass ?>" data-key="<?= htmlspecialchars($key) ?>" data-zero="<?= $zero ? '1' : '0' ?>" <?= $tip ? 'title="' . htmlspecialchars('Account Titles: ' . $tip) . '"' : '' ?>>
        <td class="lbl"><?= htmlspecialchars($label) ?>
          <?php if ($key === 'net_sales'): ?>
            <span class="fs-tag" id="tag_net_sales"><?= $cur['netSalesTyped'] ? '✎ typed (clear to use Sales Report)' : '↳ Sales Report' ?></span>
          <?php elseif (in_array($key, IS_OVERRIDE, true)): ?><span class="fs-tag" id="tag_<?= htmlspecialchars($key) ?>"><?= array_key_exists($key, $cur['man']) ? '✎ typed (clear to use Disbursement)' : '↳ Disbursement (type to change)' ?></span>
          <?php elseif ($key === 'sales_discount'): ?><span class="fs-tag">↳ Sales Report</span>
          <?php elseif ($key === 'cogs'): ?><?php if ($cur['cogsRows']): ?><span class="fs-tag">↳ Dois COGS</span><?php else: ?><a class="fs-tag fs-warn" href="dois_cogs.php?year=<?= (int)$year ?>&month=<?= (int)$month ?>" title="Enter this month's Beginning and Ending inventory in Dois COGS">⚠ no COGS entered for this month — open Dois COGS</a><?php endif; ?>
          <?php elseif ($key === 'depreciation' && $cur['depCarried']): ?><span class="fs-tag">same as <?= htmlspecialchars($cur['depCarried']) ?></span>
          <?php elseif (!empty($cur['cnt'][$key])): ?><span class="fs-tag"><?= (int)$cur['cnt'][$key] ?> entr<?= $cur['cnt'][$key] == 1 ? 'y' : 'ies' ?></span>
          <?php endif; ?>
          <?php if ($isTyped): ?><span class="fs-st" id="st_<?= htmlspecialchars($key) ?>"></span><?php endif; ?>
          <?php if (isset(IS_EXTRA[$key])):
              $ek = IS_EXTRA[$key];
              $exShown = array_key_exists($ek, $cur['man']) ? number_format((float)$cur['man'][$ek], 2, '.', ',') : '';
              $autoTxt = $key === 'transport_fuel' ? 'auto DF, FARE, FUEL ' : 'auto '; ?>
            <span class="fs-tag" id="auto_<?= htmlspecialchars($key) ?>" title="Amount from the Disbursement Account Titles"><?= $autoTxt ?><?= number_format((float)$cur['L'][$key . '_auto'], 2, '.', ',') ?></span>
            <span class="di-7">+ other</span>
            <input class="fs-in fs-in-x" type="text" inputmode="decimal" data-field="<?= htmlspecialchars($ek) ?>" value="<?= $exShown ?>" placeholder="0.00" autocomplete="off" title="Add another amount to this line (saved automatically)">
            <span class="fs-st" id="st_<?= htmlspecialchars($ek) ?>"></span>
          <?php endif; ?>
        </td>
        <?php if ($compare): ?>
        <td class="num <?= $negCls($vPrev) ?>"><?= $money($vPrev) ?></td>
        <td class="pc"><?= $showPct ? $pctOf($vPrev, $prev['L']['net_sales']) : '' ?></td>
        <?php endif; ?>
        <td class="num cur <?= $negCls($vCur) ?>" id="v_<?= htmlspecialchars($key) ?>">
          <?php if ($isTyped):
              $shown = ($key === 'net_sales') ? ($cur['netSalesTyped'] ? $vCur : '') : (array_key_exists($key, $cur['man']) ? $vCur : '');
              $ph    = ($key === 'net_sales') ? number_format($cur['L']['net_sales_auto'], 2, '.', ',')
                     : (in_array($key, IS_OVERRIDE, true) ? number_format($cur['L'][$key . '_auto'], 2, '.', ',') : '0.00'); ?>
            <input class="fs-in" type="text" inputmode="decimal" data-field="<?= htmlspecialchars($key) ?>"
                   value="<?= $shown === '' ? '' : number_format((float)$shown, 2, '.', ',') ?>" placeholder="<?= $ph ?>" autocomplete="off">
          <?php else: ?><?= $money($vCur) ?><?php endif; ?>
        </td>
        <td class="pc cur" id="p_<?= htmlspecialchars($key) ?>"><?= $showPct ? $pctOf($vCur, $cur['L']['net_sales']) : '' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>

  <div class="is-note">
    <b>Check — <?= htmlspecialchars(ucfirst(strtolower($monthLabel))) ?> disbursement</b> (<?= $basis === 'net' ? 'Net of VAT' : 'Gross' ?>): total entered <b><?= $money($cur['total']) ?></b><br>
    Purchases going to Cost of Sales (Purchases Non-Vat + Vatable): <b><?= $money($cur['purch']) ?></b> (<?= (int)$cur['purchCnt'] ?> entries) — these are in COGS, not in the expense lines.<br>
    <?php if ($cur['unmapped']): ?>
      <span class="bad">Not in the statement (no line for these Account Titles — add them to a line in <code>$FS_LINES</code> or check the title name):</span>
      <?php foreach ($cur['unmapped'] as $u): ?><br>&nbsp;&nbsp;• <b><?= htmlspecialchars($u[0]) ?></b> <?= $money($u[1]) ?> (<?= (int)$u[2] ?>)<?php endforeach; ?>
    <?php else: ?>Every other entry of this month is included in a line above. ✓<?php endif; ?>
    <?php if (!$cur['cogsRows']): ?><br><span class="bad"><b>Cost of Sales is empty</b> — Gross Profit and Net Income are overstated until the month's COGS row (Beginning inventory, Ending inventory, Marketing cost) is saved in Dois COGS.</span><?php endif; ?>
    <?php if (!array_key_exists('depreciation', $cur['man'])): ?><br><span class="bad"><b>Depreciation Expense is empty</b> — type it once (it carries forward to the next months).</span><?php endif; ?>
    <br>Net Profit Add Depreciation = Net Income (after Extra Expenses and Owner / Shareholders pull-out) + Depreciation, as in the DOIS sheet.
  </div>
</div>
</div>

<script>
const FS = {
  fy: <?= (int)$year ?>, fm: <?= (int)$month ?>,
  L: <?= json_encode($cur['L'], JSON_UNESCAPED_UNICODE) ?>,
  auto: <?= json_encode((float)$cur['L']['net_sales_auto']) ?>,
  XKEYS: <?= json_encode(array_keys(IS_EXTRA_EXP)) ?>,
  EXTRA: <?= json_encode(IS_EXTRA) ?>, OVERRIDE: <?= json_encode(IS_OVERRIDE) ?>,
  VAR: <?= json_encode(IS_VAR_KEYS) ?>, FIXED: <?= json_encode(IS_FIXED_KEYS) ?>, ADMIN: <?= json_encode(IS_ADMIN_KEYS) ?>
};
const fmtN = n => Math.abs(n) < 0.005 ? '—' : n.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
const sumK = (L, ks) => ks.reduce((a, k) => a + (+L[k] || 0), 0);

function fsRecalc() {
  const L = FS.L;
  L.gross_profit = L.net_sales - L.sales_discount - L.cogs;
  L.var_total = sumK(L, FS.VAR); L.fixed_total = sumK(L, FS.FIXED); L.opex_total = L.var_total + L.fixed_total;
  L.admin_total = sumK(L, FS.ADMIN); L.total_exp = L.opex_total + L.admin_total;
  L.nibt = L.gross_profit + L.other_income - L.total_exp; L.niat = L.nibt - L.vat_payment;
  L.extra_total = FS.XKEYS.reduce(function (a, k) { return a + (+L[k] || 0); }, 0);
  L.net_after = L.niat - L.extra_total; L.net_income = L.net_after - L.owner_pull - L.share_pull;
  L.add_dep = L.depreciation; L.np_final = L.net_income + L.add_dep;
  ['gross_profit','var_total','fixed_total','opex_total','admin_total','total_exp','nibt','niat','net_after','net_income','add_dep','np_final','extra_total'].forEach(function (k) {
    const c = document.getElementById('v_' + k), p = document.getElementById('p_' + k);
    if (c) { c.textContent = fmtN(L[k]); c.classList.toggle('neg', L[k] < 0 && ['gross_profit','nibt','niat','net_after','net_income','np_final'].includes(k)); }
    if (p) p.textContent = (Math.abs(L[k]) < 0.005 || Math.abs(L.net_sales) < 0.005) ? '' : Math.round(L[k] / L.net_sales * 100) + '%';
  });
  // % column of every plain line follows the (possibly new) Net Sales
  document.querySelectorAll('#fsTable tr[data-key]').forEach(function (tr) {
    const k = tr.dataset.key; if (k === 'net_sales' || !(k in L)) return;
    const p = document.getElementById('p_' + k);
    if (p && !['gross_profit','var_total','fixed_total','opex_total','admin_total','total_exp','nibt','niat','net_after','net_income','add_dep','np_final','extra_total'].includes(k))
      p.textContent = (Math.abs(L[k]) < 0.005 || Math.abs(L.net_sales) < 0.005) ? '' : Math.round(L[k] / L.net_sales * 100) + '%';
  });
}

// live thousands separators while typing (1,000 / 1,000,000), caret stays in place
function commaFmt(inp) {
  const v = inp.value, pos = inp.selectionStart;
  const left = v.slice(0, pos).replace(/[^0-9.]/g, '').length;
  let t = v.replace(/[^0-9.\-]/g, '');
  const neg = t.charAt(0) === '-'; t = t.replace(/-/g, '');
  const i = t.indexOf('.');
  let ip = i < 0 ? t : t.slice(0, i), dp = i < 0 ? '' : '.' + t.slice(i + 1).replace(/\./g, '').slice(0, 2);
  ip = ip.replace(/^0+(?=\d)/, '').replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  const out = (neg ? '-' : '') + ip + dp;
  if (out === v) return;
  inp.value = out;
  let c = 0, np = out.length;
  for (let k = 0; k < out.length; k++) { if (c === left) { np = k; break; } if (/[0-9.]/.test(out[k])) c++; }
  if (c === left && np === out.length) np = out.length;
  try { inp.setSelectionRange(np, np); } catch (e) {}
}
const fsTimers = {};
document.querySelectorAll('input.fs-in').forEach(function (inp) {
  inp.addEventListener('input', function () {
    commaFmt(inp);
    const f = inp.dataset.field, raw = inp.value.trim().replace(/,/g, '');
    const n = parseFloat(raw.replace(/[^0-9.\-]/g, ''));
    if (f === 'net_sales') FS.L.net_sales = raw === '' ? FS.auto : (isNaN(n) ? 0 : n);
    else if (FS.OVERRIDE.includes(f)) FS.L[f] = raw === '' ? (+FS.L[f + '_auto'] || 0) : (isNaN(n) ? 0 : n);   // empty = Disbursement amount
    else FS.L[f] = raw === '' ? 0 : (isNaN(n) ? 0 : n);
    const lineKey = Object.keys(FS.EXTRA).find(function (k) { return FS.EXTRA[k] === f; });
    if (lineKey) {   // line total = automatic amount + this typed amount
      FS.L[lineKey] = (+FS.L[lineKey + '_auto'] || 0) + (+FS.L[f] || 0);
      const tc = document.getElementById('v_' + lineKey); if (tc) tc.textContent = fmtN(FS.L[lineKey]);
    }
    fsRecalc();
    const st = document.getElementById('st_' + f); if (st) st.textContent = 'typing…';
    clearTimeout(fsTimers[f]);
    fsTimers[f] = setTimeout(function () { fsSave(f, raw, st); }, 600);
  });
  inp.addEventListener('blur', function () {
    const n = parseFloat(inp.value.replace(/[^0-9.\-]/g, ''));
    if (inp.value.trim() !== '' && !isNaN(n)) inp.value = n.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
  });
});
async function fsSave(field, raw, st) {
  const fd = new FormData(); fd.append('ajax_manual', '1'); fd.append('field', field); fd.append('fy', FS.fy); fd.append('fm', FS.fm); fd.append('amount', raw);
  try {
    const r = await (await fetch('dois_income_statement.php', {method: 'POST', body: fd})).json();
    if (st) st.textContent = r.ok ? '✓ saved' : '✗ ' + (r.msg || 'not saved');
    if (FS.OVERRIDE.includes(field)) { const t = document.getElementById('tag_' + field); if (t) t.textContent = raw === '' ? '↳ Disbursement (type to change)' : '✎ typed (clear to use Disbursement)'; }
    if (field === 'net_sales') { const t = document.getElementById('tag_net_sales'); if (t) t.textContent = raw === '' ? '↳ Sales Report' : '✎ typed (clear to use Sales Report)'; }
  } catch (e) { if (st) st.textContent = '✗ network error'; }
}

function toggleZero() {
  const hide = document.getElementById('hideZero').checked;
  document.querySelectorAll('#fsTable tr[data-zero="1"]').forEach(function (r) { r.style.display = hide ? 'none' : ''; });
  try { sessionStorage.setItem('hIsAcctHideZero', hide ? '1' : '0'); } catch (e) {}
}
(function () {
  try { if (sessionStorage.getItem('hIsAcctHideZero') === '1') { document.getElementById('hideZero').checked = true; toggleZero(); } } catch (e) {}
})();
</script>

</div></div>
<script src="../assets/js/keynav.js"></script>
</body>
</html>