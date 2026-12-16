<?php
// ============================================================
//  dois_cashflow_sheet.php — Dois "CashFlow" workbook
//  One page, tabs that mirror the CASHFLOW - DOIS Excel:
//    2026 (date columns) · 2026-NEW (month-end) · PERSONAL WITHDRAWAL
//    CF STATEMENT · CASHFLOWFS
//  Everything is inputable (amount boxes also accept simple math
//  like 1960965.07+386344.01) and every total / variance uses the
//  same formulas as the Excel. No amounts are pre-filled.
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

$pdo->exec("CREATE TABLE IF NOT EXISTS `dois_cashflow_book` (
    `doc_key`    varchar(40) NOT NULL,
    `rev`        int(11) NOT NULL DEFAULT 0,
    `data`       longtext DEFAULT NULL,
    `updated_by` varchar(100) DEFAULT NULL,
    `updated_at` datetime DEFAULT NULL,
    PRIMARY KEY (`doc_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// ── Save (AJAX) ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax_action'] ?? '') === 'save') {
    header('Content-Type: application/json');
    try {
        $data = $_POST['data'] ?? '';
        if (strlen($data) > 3000000 || json_decode($data, true) === null) {
            echo json_encode(['ok' => false, 'msg' => 'Invalid data']); exit;
        }
        $baseRev = (int)($_POST['rev'] ?? 0);
        $pdo->beginTransaction();
        $cur = $pdo->prepare("SELECT rev FROM dois_cashflow_book WHERE doc_key='main' FOR UPDATE");
        $cur->execute();
        $row = $cur->fetch();
        if ($row === false) {
            $pdo->prepare("INSERT INTO dois_cashflow_book (doc_key, rev, data, updated_by, updated_at) VALUES ('main',1,?,?,NOW())")
                ->execute([$data, $user['name']]);
            $newRev = 1;
        } else {
            if ((int)$row['rev'] !== $baseRev) {
                $pdo->rollBack();
                echo json_encode(['ok' => false, 'conflict' => true, 'msg' => 'This sheet was changed somewhere else. Reload the page.']); exit;
            }
            $newRev = $baseRev + 1;
            $pdo->prepare("UPDATE dois_cashflow_book SET rev=?, data=?, updated_by=?, updated_at=NOW() WHERE doc_key='main'")
                ->execute([$newRev, $data, $user['name']]);
        }
        $pdo->commit();
        echo json_encode(['ok' => true, 'rev' => $newRev]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
    }
    exit;
}

$st = $pdo->query("SELECT rev, data, updated_by, updated_at FROM dois_cashflow_book WHERE doc_key='main'")->fetch();
$initRev  = $st ? (int)$st['rev'] : 0;
$initData = $st && $st['data'] ? $st['data'] : 'null';
$lastInfo = $st ? ($st['updated_by'] . ' · ' . date('M j, Y g:i A', strtotime($st['updated_at']))) : '';

$pageTitle  = 'Cashflow';
$activePage = 'dois_cashflow_sheet';
$bodyClass = 'sp-dois_cashflow_sheet';
include '../layout.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css?v=<?= @filemtime(__DIR__ . '/../assets/css/style.css') ?: time() ?>">

<div class="cf" id="cf">
  <div class="cf-top">
    <div class="cf-tabs" id="cfTabs"></div>
    <div class="cf-save" id="cfSave"><i></i><span><?= $lastInfo ? 'Last saved ' . htmlspecialchars($lastInfo) : 'Nothing saved yet' ?></span></div>
  </div>
  <div id="cfBody"></div>
</div>

<script>
(function () {
  var INIT = <?= $initData ?>;
  var rev  = <?= $initRev ?>;
  var SAVE_URL = location.pathname;

  // ── helpers ─────────────────────────────────────────────
  function uid() { return Math.random().toString(36).slice(2, 9); }
  function esc(s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }
  function evalExpr(t) {
    t = String(t).replace(/[,\s₱]/g, '').replace(/^=/, '');
    if (t === '') return 0;
    if (!/^[0-9+\-*/().]+$/.test(t)) return NaN;
    try { var r = Function('"use strict";return (' + t + ')')(); return isFinite(r) ? r : NaN; } catch (e) { return NaN; }
  }
  function N(v) { if (v === '' || v == null) return 0; if (typeof v === 'number') return v; var r = evalExpr(v); return isNaN(r) ? 0 : r; }
  function has(v) { return v !== '' && v != null; }
  function fmt(v) {
    if (!isFinite(v)) v = 0;
    var s = Math.abs(v).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    return (v < 0 && s !== '0.00' ? '-' : '') + s;
  }
  function round2(v) { return Math.round(v * 100) / 100; }
  function ym(d) { return d ? String(d).slice(0, 7) : ''; }
  var MONTHS = ['JANUARY','FEBRUARY','MARCH','APRIL','MAY','JUNE','JULY','AUGUST','SEPTEMBER','OCTOBER','NOVEMBER','DECEMBER'];
  function monthLabel(m) { if (!m) return 'MONTH'; var p = m.split('-'); return MONTHS[+p[1] - 1] + ' ' + p[0]; }

  // ── definitions (labels follow the Excel) ───────────────
  var BANK = [['op','OP ACCOUNT (2828)'],['grab','GRAB ACCOUNT'],['dep','DEP ACCOUNT'],['egov','EGOV ACCOUNT'],['metro','METRO SWIPER'],['gcash','GCASH'],['rev','REVOLVING FUND'],['cb','CHINABANK EFPS']];
  var AR_TOP = [['coh','COH FOR DEPO'],['grabr','GRAB']];
  var AR_BOT = [['advc','ADV PAYMENT COMMI'],['ca',"STAFF CA'S"]];
  var BILL   = [['bill','BILLING TO COMMI']];
  var LISTS  = {
    unp: ['STAFF & CORP-UNPAID','MEDREP-UNPAID','PALAWAN QR','HERO','SPA','LECHON C/O SIR BUDOY','ADV RENT','HERO-BANK TRANSFER','HERO-CASH PULL OUT FOR RND'],
    own: ["M' NIKKI-UNPAID",'SIR BUDOY-UNPAID'],
    adv: ['MEDREP-ADVANCE DEPO','500 GIFT VOUCHER-SALES'],
    rel: ['','',''],
    pay: ['','','']
  };
  var LIST_TITLE = {unp: 'UNPAID (STAFF/CORP) — list', own: "OWNER'S UNPAID — list", adv: 'ADV DEPOSIT — list', rel: 'OUTSTANDING / RELEASED CHECKS — list', pay: 'ACCNT PAYABLES (FOR CHECK ISSUANCES) — list'};

  var TABS = [['sm','SUMMARY'],['b1','2026'],['b2','2026-NEW'],['wd','PERSONAL WITHDRAWAL'],['cs','CF STATEMENT'],['fs','CASHFLOWFS']];
  var DEF_TITLE = {b1: 'DOIS CASH FLOW BALANCE', b2: 'DOIS CASH FLOW BALANCE — MONTH END'};
  function tabName(k) { var n = (S.names || {})[k]; return has(n) ? n : TABS.filter(function (t) { return t[0] === k; })[0][1]; }

  function mkList(g) { return LISTS[g].map(function (l) { return {l: l, v: ''}; }); }
  function newBsCol() { return {id: uid(), date: '', v: {}, unp: mkList('unp'), own: mkList('own'), adv: mkList('adv'), rel: mkList('rel'), pay: mkList('pay'), begin: '', pull: '', remarks: ''}; }
  function newWdRow() { return {d: '', p: '', a: '', r: ''}; }
  function newRoiRow() { return {p: '', a: ''}; }
  function newWdSec(asof) { var rows = []; for (var i = 0; i < 5; i++) rows.push(newWdRow()); return {id: uid(), asof: asof || '', rows: rows, roi: [newRoiRow()]}; }
  function newCsCol() { return {id: uid(), date: '', begin: '', v: {}, actual: ''}; }
  function newFsBlk() { return {id: uid(), month: '', v: {}, ex: [{l: '', v: ''}, {l: '', v: ''}, {l: '', v: ''}], adjl: ''}; }
  function mkItems(a) { return a.map(function (l) { return {l: l, v: ''}; }); }
  function newSm() {
    return {month: '', beg: '', bank: {}, is: {}, cf: {}, dep: '',
      ar: mkItems(['STAFF & CORP-UNPAID','MEDREP-UNPAID',"M' NIKKI-UNPAID",'SIR BUDOY-UNPAID',"STAFF CA'S"]),
      pay: mkItems(['BILLING FROM COMMI','MEDREP-ADVANCE DEPO','','','']),
      adds: mkItems(['TAX REIMBURSEMENT','SELLING OF OLD MOTORCYCLE']),
      less: mkItems(['HERO RENT & HOUSING LOAN','SIR BUDOY PERSONAL PULL-OUT'])};
  }
  function defaults() {
    return {
      b1: {cols: [newBsCol()]}, b2: {cols: [newBsCol()]},
      wd: {secs: [newWdSec()]},
      cs: {cols: [newCsCol()]},
      fs: {blocks: [newFsBlk()]},
      sm: newSm()
    };
  }
  var S = INIT || defaults();
  (function fix() { if (!S.names) S.names = {}; var d = defaults(); Object.keys(d).forEach(function (k) { if (!S[k]) S[k] = d[k]; }); })();

  var tab = (location.hash || '').replace('#', '');
  if (!TABS.some(function (t) { return t[0] === tab; })) tab = 'sm';

  // ── path get/set ────────────────────────────────────────
  function getP(path) { return path.split('.').reduce(function (o, k) { return o == null ? o : o[k]; }, S); }
  function setP(path, val) {
    var p = path.split('.'), o = S;
    for (var i = 0; i < p.length - 1; i++) { if (o[p[i]] == null) o[p[i]] = {}; o = o[p[i]]; }
    o[p[p.length - 1]] = val;
  }
  function inp(path, cls, ph, type) {
    var v = getP(path);
    if ((path === 'names.b1t' || path === 'names.b2t') && !has(v)) v = ph;
    if (cls === 'n' && has(v)) { var r = evalExpr(v); if (!isNaN(r)) v = fmt(r); }
    return '<input type="' + (type || 'text') + '" data-p="' + path + '" class="' + (cls || '') + '" value="' + esc(v == null ? '' : v) + '"' + (ph ? ' placeholder="' + esc(ph) + '"' : '') + '>';
  }
  function numIn(path, ph) { return inp(path, 'n', ph || '0.00', 'text').replace('<input ', '<input inputmode="decimal" '); }

  // ── withdrawals helpers ─────────────────────────────────
  function wdRowsTotal(sec) { return sec.rows.reduce(function (a, r) { return a + N(r.a); }, 0); }
  function wdRoiTotal(sec) { return (sec.roi || []).reduce(function (a, r) { return a + N(r.a); }, 0); }
  function wdSecTotal(sec) { return wdRowsTotal(sec) + wdRoiTotal(sec); }
  function wdMonthTotal(m) { return S.wd.secs.filter(function (s) { return ym(s.asof) === m; }).reduce(function (a, s) { return a + wdSecTotal(s); }, 0); }

  // ── balance-sheet computations ──────────────────────────
  function sumList(arr) { return (arr || []).reduce(function (a, r) { return a + N(r.v); }, 0); }
  function bsCalc(key) {
    var cols = S[key].cols, out = [];
    cols.forEach(function (c, i) {
      var bt = BANK.reduce(function (a, b) { return a + N(c.v[b[0]]); }, 0);
      var unp = sumList(c.unp), own = sumList(c.own);
      var at = AR_TOP.concat(AR_BOT).reduce(function (a, b) { return a + N(c.v[b[0]]); }, 0) + unp + own;
      var adv = sumList(c.adv), rel = sumList(c.rel), pay = sumList(c.pay);
      var pt = adv + rel + pay + N(c.v.bill);
      var ef = bt + at - pt;
      var prevEf = i > 0 ? out[i - 1].ef : 0;
      var begin = has(c.begin) ? N(c.begin) : (i > 0 ? prevEf - N(c.pull) : 0);
      out.push({bt: bt, unp: unp, own: own, at: at, adv: adv, rel: rel, pay: pay, pt: pt, ef: ef, begin: begin, inc: ef - begin, cob: bt - pt});
    });
    return out;
  }
  function cashflowLink(month) { // last 2026-NEW column falling in that month
    if (!month) return null;
    var calc = bsCalc('b2'), hit = null;
    S.b2.cols.forEach(function (c, i) { if (ym(c.date) === month) { if (!hit || c.date >= S.b2.cols[hit.i].date) hit = {i: i, r: calc[i]}; } });
    return hit ? hit.r : null;
  }

  function kpi(label, id, cls) { return '<div class="kpi' + (cls ? ' ' + cls : '') + '"><span>' + label + '</span><b data-c="' + id + '">0.00</b></div>'; }
  function setK(id, v) { var el = document.querySelector('[data-c="' + id + '"]'); if (el) { el.textContent = fmt(v); el.classList.toggle('cf-neg', v < 0); } }

  // ── render: balance sheet (2026 / 2026-NEW) ─────────────
  function renderBs(key, title, sub) {
    var cols = S[key].cols, h = '';
    h += '<div class="cf-card"><div class="cf-ttl"><div><div class="cf-h cf-titlebox">' + inp('names.' + key + 't', 'cf-bigin', title) + '</div><div class="cf-sub">' + sub + '</div></div><button class="cf-btn" data-act="bsaddcol" data-k="' + key + '">+ Add column</button></div>';
    h += '<div class="cf-kpis">' + kpi('Bank balances', 'kpi:' + key + ':bt') + kpi('Receivables', 'kpi:' + key + ':at') + kpi('Payables', 'kpi:' + key + ':pt') + kpi('Extra fund', 'kpi:' + key + ':ef', 'hi') + kpi('Cash increase / decrease', 'kpi:' + key + ':inc') + '</div>';
    h += '<div class="cf-scroll"><table class="cf-tbl"><thead><tr><th class="lab">DATE</th>';
    cols.forEach(function (c, i) { h += '<th class="c cf-colw"><div class="cf-row">' + inp(key + '.cols.' + i + '.date', '', '', 'date') + '<button class="cf-x" title="Remove column" data-act="bsdelcol" data-k="' + key + '" data-i="' + i + '">×</button></div></th>'; });
    h += '</tr></thead><tbody>';
    function sec(t) { h += '<tr class="sec"><td class="lab">' + t + '</td>' + cols.map(function () { return '<td></td>'; }).join('') + '</tr>'; }
    function line(label, fn, cls) { h += '<tr class="' + (cls || '') + '"><td class="lab">' + label + '</td>' + cols.map(function (c, i) { return '<td>' + fn(c, i) + '</td>'; }).join('') + '</tr>'; }
    function calcRow(label, id, cls) { line(label, function (c, i) { return '<div class="cf-r num" data-c="' + key + ':' + i + ':' + id + '"></div>'; }, cls); }
    function direct(list) { list.forEach(function (b) { line(b[1], function (c, i) { return numIn(key + '.cols.' + i + '.v.' + b[0]); }); }); }
    function listRows(g, sumId) {
      calcRow(LIST_TITLE[g].replace(' — list', '') + ' (total of list)', sumId, 'sub');
      line('<span class="cf-grey">' + LIST_TITLE[g] + '</span>', function (c, i) {
        return (c[g] || []).map(function (r, j) { return '<div class="cf-item">' + inp(key + '.cols.' + i + '.' + g + '.' + j + '.l', '', 'Particulars') + numIn(key + '.cols.' + i + '.' + g + '.' + j + '.v') + '<button class="cf-x" data-act="bsdelitem" data-k="' + key + '" data-i="' + i + '" data-g="' + g + '" data-j="' + j + '">×</button></div>'; }).join('') +
          '<button class="cf-add" data-act="bsadditem" data-k="' + key + '" data-i="' + i + '" data-g="' + g + '">+ Add row</button>';
      });
    }

    sec('BANK BALANCES');
    direct(BANK);
    calcRow('TOTAL', 'bt', 'tot');
    sec('ACCOUNTS RECEIVABLE');
    direct(AR_TOP);
    listRows('unp', 'unp');
    listRows('own', 'own');
    direct(AR_BOT);
    calcRow('TOTAL', 'at', 'tot');
    sec('ACCOUNTS PAYABLE');
    listRows('adv', 'adv');
    listRows('rel', 'rel');
    listRows('pay', 'pay');
    direct(BILL);
    calcRow('TOTAL', 'pt', 'tot');
    sec('EXTRA FUND');
    calcRow('EXTRA FUND', 'ef', 'tot');
    line('OP BEGINNING FUND', function (c, i) { return numIn(key + '.cols.' + i + '.begin', i > 0 ? 'auto = previous extra fund − pull-out' : 'enter beginning fund'); });
    line('PULL-OUT (personal withdrawals) <button class="cf-mini cf-ml" title="Fill from PERSONAL WITHDRAWAL (same month as the date)" data-act="bspull">↧ use Withdrawals</button>', function (c, i) { return numIn(key + '.cols.' + i + '.pull'); });
    calcRow('CASH INCREASE / DECREASE (vs beginning)', 'inc', 'big');
    calcRow('CASH ON BANK (bank − payables)', 'cob', 'tot');
    line('REMARKS', function (c, i) { return '<textarea data-p="' + key + '.cols.' + i + '.remarks" placeholder="REASON OF DECREASE / PULL OUT: …">' + esc(c.remarks) + '</textarea>'; });
    h += '</tbody></table></div>';
    h += '<div class="cf-note">Formulas — Bank / Receivable / Payable totals = sum of the lines · Extra Fund = Bank + Receivables − Payables · OP Beginning Fund = previous column’s Extra Fund − this column’s Pull-out (or type one) · Cash Increase/Decrease = Extra Fund − Beginning Fund · Cash on Bank = Bank − Payables.</div></div>';
    return h;
  }
  function recalcBs(key) {
    var calc = bsCalc(key);
    if (calc.length) { var L = calc[calc.length - 1]; ['bt','at','pt','ef','inc'].forEach(function (id) { setK('kpi:' + key + ':' + id, L[id]); }); }
    calc.forEach(function (r, i) {
      ['bt','unp','own','at','adv','rel','pay','pt','ef','inc','cob'].forEach(function (id) {
        var el = document.querySelector('[data-c="' + key + ':' + i + ':' + id + '"]');
        if (el) { el.textContent = fmt(r[id]); el.classList.toggle('cf-neg', r[id] < 0 && id !== 'inc'); }
      });
      var b = document.querySelector('[data-p="' + key + '.cols.' + i + '.begin"]');
      if (b) b.placeholder = i > 0 ? 'auto = ' + fmt(calc[i - 1].ef - N(S[key].cols[i].pull)) : 'enter beginning fund';
    });
  }


  // ── render: SUMMARY (Income Statement | Cashflow | Bank Balance Sheet) ──
  function smCalc() {
    var m = S.sm, v = function (g, k) { return N((m[g] || {})[k]); };
    var bt = BANK.reduce(function (a, b) { return a + N(m.bank[b[0]]); }, 0), at = sumList(m.ar), pt = sumList(m.pay);
    var extra = bt + at - pt, beg = N(m.beg), inc = extra - beg;
    var gross = v('is', 'sales') - v('is', 'cogs');
    var lessTot = v('is', 'opex') + v('is', 'gen') + v('is', 'extra') + v('is', 'disc');
    var netAfter = gross - lessTot;
    var cfNet = v('is', 'sales') - v('cf', 'purch') - v('cf', 'opex');
    var fsNet = netAfter + N(m.dep) + sumList(m.adds) - sumList(m.less);
    return {bt: bt, at: at, pt: pt, extra: extra, inc: inc, gross: gross, lessTot: lessTot, netAfter: netAfter, cfNet: cfNet,
      vIsCf: netAfter - cfNet, vCogs: v('cf', 'purch') - v('is', 'cogs'),
      fsNet: fsNet, vari: fsNet - inc, cfExp: beg + v('is', 'sales') - v('cf', 'purch') - v('cf', 'opex') + N(m.dep), vCf: extra - (beg + v('is', 'sales') - v('cf', 'purch') - v('cf', 'opex') + N(m.dep))};
  }
  function renderSm() {
    function row(label, path, ph) { return '<tr><td class="k">' + label + '</td><td>' + numIn(path, ph) + '</td></tr>'; }
    function calc(label, id, cls) { return '<tr class="' + (cls || 'tot') + '"><td class="k">' + label + '</td><td class="num" data-c="sm:' + id + '"></td></tr>'; }
    function items(g, addLabel) {
      var o = (S.sm[g] || []).map(function (r, j) { return '<tr><td class="k">' + inp('sm.' + g + '.' + j + '.l', '', 'Particulars') + '</td><td><div class="cf-item">' + numIn('sm.' + g + '.' + j + '.v') + '<button class="cf-x" data-act="smdel" data-g="' + g + '" data-j="' + j + '">×</button></div></td></tr>'; }).join('');
      return o + '<tr><td class="k" colspan="2"><button class="cf-add" data-act="smadd" data-g="' + g + '">+ ' + addLabel + '</button></td></tr>';
    }
    var h = '<div class="cf-card"><div class="cf-ttl"><div class="cf-row2"><b class="cf-f13">SUMMARY FOR</b><div class="cf-w170">' + inp('sm.month', '', '', 'month') + '</div><b class="cf-acc" data-c="sm:lbl"></b></div></div>';
    h += '<div class="cf-kpis">' + kpi('Net after extra expenses', 'sm:k_net') + kpi('FS net income', 'sm:k_fs') + kpi('Bank balance sheet (increase)', 'sm:k_inc') + kpi('Variance', 'sm:k_vari', 'hi') + '</div>';
    h += '<div class="cf-sumgrid">';
    // left: income statement
    h += '<div><table class="cf-mini-tbl"><thead><tr><th colspan="2">INCOME STATEMENT</th></tr></thead><tbody>' +
      row('SALES', 'sm.is.sales') + row('COGS', 'sm.is.cogs') + calc('GROSS (Sales − COGS)', 'gross') +
      '<tr class="sec2"><td colspan="2">LESS:</td></tr>' +
      row('OPERATING EXP.', 'sm.is.opex') + row('GEN & ADMN EXP.', 'sm.is.gen') + row('EXTRA EXP.', 'sm.is.extra') + row('DISCOUNT EXP.', 'sm.is.disc') + calc('TOTAL EXPENSES', 'lessTot') +
      calc('Net after Extra Expenses', 'netAfter', 'big') +
      '<tr class="sec2"><td colspan="2">FS DATA</td></tr>' +
      calc('Net after Extra Expenses', 'netAfter2') + row('DEPRECIATION', 'sm.dep') + items('adds', 'Add line') +
      '<tr class="sec2"><td colspan="2">LESS</td></tr>' + items('less', 'Add line') +
      calc('NET INCOME', 'fsNet', 'big') + calc('BANK BALANCE SHEET (increase)', 'inc2') + calc('VARIANCE', 'vari', 'big') +
      '</tbody></table></div>';
    // middle: cashflow
    h += '<div><table class="cf-mini-tbl"><thead><tr><th colspan="2">CASHFLOW</th></tr></thead><tbody>' +
      calc('SALES INCOME', 'cfSales') + row('INVTRY PURCH (less)', 'sm.cf.purch') + row('OPERATING EXP. (less)', 'sm.cf.opex') + calc('CASHFLOW NET', 'cfNet', 'big') +
      calc('VARIANCE INCOME STATEMENT VS CASHFLOW', 'vIsCf') + calc('VARIANCE COGS VS INVENTORY PURCHASE', 'vCogs') +
      '<tr class="sec2"><td colspan="2">BALANCE CHECK</td></tr>' +
      calc('Beginning + Sales − Purch − Op Exp + Depreciation', 'cfExp') + calc('Bank balance sheet extra fund', 'extra2') + calc('DIFFERENCE', 'vCf', 'big') +
      '</tbody></table></div>';
    // right: bank balance sheet
    h += '<div><table class="cf-mini-tbl"><thead><tr><th colspan="2">BANK BALANCE SHEET</th></tr></thead><tbody>' +
      row('BEG BALANCE', 'sm.beg') +
      '<tr class="sec2"><td colspan="2">BANK BALANCES:</td></tr>' +
      BANK.map(function (b) { return row(b[1], 'sm.bank.' + b[0]); }).join('') + calc('TOTAL:', 'bt') +
      '<tr class="sec2"><td colspan="2">RECEIVABLES:</td></tr>' + items('ar', 'Add receivable') + calc('TOTAL:', 'at') +
      '<tr class="sec2"><td colspan="2">PAYABLES:</td></tr>' + items('pay', 'Add payable') + calc('TOTAL:', 'pt') +
      calc('EXTRA FUND (Bank + Receivables − Payables)', 'extra', 'big') + calc('INCREASE (Extra Fund − Beg Balance)', 'inc', 'big') +
      '</tbody></table></div>';
    h += '</div><div class="cf-note">Formulas — Net after Extra Expenses = Sales − COGS − (Operating + Gen &amp; Admin + Extra + Discount) · Cashflow Net = Sales − Inventory Purchase − Operating Exp · FS Net Income = Net after Extra + Depreciation + added lines − less lines · Variance = FS Net Income − Bank Balance Sheet Increase · Extra Fund = Bank + Receivables − Payables · Increase = Extra Fund − Beg Balance.</div></div>';
    return h;
  }
  function recalcSm() {
    var r = smCalc(), m = S.sm;
    var map = {gross: r.gross, lessTot: r.lessTot, netAfter: r.netAfter, netAfter2: r.netAfter, fsNet: r.fsNet, inc: r.inc, inc2: r.inc, vari: r.vari, cfSales: N((m.is || {}).sales), cfNet: r.cfNet, vIsCf: r.vIsCf, vCogs: r.vCogs, cfExp: r.cfExp, extra: r.extra, extra2: r.extra, vCf: r.vCf, bt: r.bt, at: r.at, pt: r.pt};
    Object.keys(map).forEach(function (k) {
      document.querySelectorAll('[data-c="sm:' + k + '"]').forEach(function (el) { el.textContent = fmt(map[k]); el.classList.toggle('cf-neg', map[k] < 0); });
    });
    setK('sm:k_net', r.netAfter); setK('sm:k_fs', r.fsNet); setK('sm:k_inc', r.inc); setK('sm:k_vari', r.vari);
    var l = document.querySelector('[data-c="sm:lbl"]'); if (l) l.textContent = m.month ? monthLabel(m.month) : '';
  }

  // ── render: PERSONAL WITHDRAWAL ─────────────────────────
  function wdTable(si) {
    var s = S.wd.secs[si], h = '';
    h += '<div class="cf-scroll"><table class="cf-tbl cf-wdtbl"><thead><tr><th class="cf-wc1">DATE</th><th class="cf-wc2">DESCRIPTION</th><th class="cf-wc3 cf-thr">AMOUNT</th><th class="cf-wc4">PULL OUT FROM</th><th class="cf-wc5"></th></tr></thead><tbody>';
    s.rows.forEach(function (r, j) {
      h += '<tr><td>' + inp('wd.secs.' + si + '.rows.' + j + '.d', '', '', 'date') + '</td><td>' + inp('wd.secs.' + si + '.rows.' + j + '.p', '', 'Description') + '</td><td>' + numIn('wd.secs.' + si + '.rows.' + j + '.a') + '</td><td>' + inp('wd.secs.' + si + '.rows.' + j + '.r', '', 'OPERATION / GRAB / COH') + '</td><td><button class="cf-x" data-act="wddelrow" data-si="' + si + '" data-j="' + j + '">×</button></td></tr>';
    });
    h += '<tr class="tot"><td><button class="cf-add" data-act="wdaddrow" data-si="' + si + '">+ Add row</button></td><td class="cf-r">TOTAL</td><td class="num" data-c="wd:' + si + ':rows"></td><td></td><td></td></tr>';
    h += '<tr class="sec"><td colspan="5">ROI (RETURN OF INVESTMENT)</td></tr>';
    (s.roi || []).forEach(function (r, j) {
      h += '<tr><td></td><td>' + inp('wd.secs.' + si + '.roi.' + j + '.p', '', 'e.g. SIR CHUCK-ROI') + '</td><td>' + numIn('wd.secs.' + si + '.roi.' + j + '.a') + '</td><td></td><td><button class="cf-x" data-act="wddelroi" data-si="' + si + '" data-j="' + j + '">×</button></td></tr>';
    });
    h += '<tr class="tot"><td><button class="cf-add" data-act="wdaddroi" data-si="' + si + '">+ Add ROI row</button></td><td class="cf-r">TOTAL ROI</td><td class="num" data-c="wd:' + si + ':roi"></td><td></td><td></td></tr>';
    h += '<tr class="big"><td></td><td class="cf-r">TOTAL PULL OUT &amp; ROI</td><td class="num" data-c="wd:' + si + ':tot"></td><td></td><td></td></tr></tbody></table></div>';
    return h;
  }
  function renderWd() {
    var h = '<div class="cf-intro"><div><div class="cf-h">PERSONAL WITHDRAWALS BREAKDOWN</div><div class="cf-sub cf-m0">One block per month — the totals feed the Pull-out of 2026 / 2026-NEW and the CASHFLOWFS tab.</div></div><button class="cf-btn" data-act="wdaddsec">+ Add month</button></div>';
    S.wd.secs.forEach(function (s, si) {
      h += '<div class="cf-card"><div class="cf-ttl"><div class="cf-row2"><b class="cf-f13">AS OF</b><div class="cf-w170">' + inp('wd.secs.' + si + '.asof', '', '', 'date') + '</div><span class="cf-sub cf-m0">PERSONAL WITHDRAWALS BREAKDOWN</span><span class="cf-pill">Total<b data-c="wd:' + si + ':tot2"></b></span></div><button class="cf-x" title="Remove this month" data-act="wddelsec" data-si="' + si + '">Remove ×</button></div>' + wdTable(si) + '</div>';
    });
    return h;
  }
  function recalcWd() {
    S.wd.secs.forEach(function (s, si) {
      var m = {rows: wdRowsTotal(s), roi: wdRoiTotal(s), tot: wdSecTotal(s), tot2: wdSecTotal(s)};
      Object.keys(m).forEach(function (k) {
        document.querySelectorAll('[data-c="wd:' + si + ':' + k + '"]').forEach(function (el) { el.textContent = fmt(m[k]); });
      });
    });
  }

  // ── render: CF STATEMENT ────────────────────────────────
  var CS_ROWS = [
    ['h','Operations'],
    ['r','sales','Customers'],['r','osales','Other Operation Sales'],
    ['s','Cash paid for'],
    ['p','inv','Inventory Purchases'],['p','gen','General operating and administrative expenses'],['p','wage','Wage Expenses'],['p','tax','Income taxes (disc & taxes)'],['pc','opx1','Other cash paid (name it)'],
    ['t','nops','Net Cash Flow from Operations'],
    ['h','Investing Activities'],
    ['s','Cash receipts from'],
    ['r','isale','Sales of investing property & equipment'],['r','fees','Fees Income'],
    ['s','Cash paid for'],
    ['p','ppe','Purchase of property & equipment'],['pc','invx','Other cash paid (name it)'],
    ['t','ninv','Net Cash Flow from Investing Activities'],
    ['h','Financing Activities'],
    ['s','Cash receipts from'],
    ['r','dep','Depreciation'],['rc','finr','Other cash receipt (name it)'],
    ['s','Cash paid for'],
    ['p','loan','Repayment of loan'],['p','ppo','Profit Pull-out'],['p','div','Dividends'],['p','roi','Return of Investment'],
    ['t','nfin','Net Cash Flow from Financing Activities']
  ];
  function csCalc() {
    var out = [];
    S.cs.cols.forEach(function (c, i) {
      var v = function (k) { return N(c.v[k]); }, ab = function (k) { return Math.abs(v(k)); };
      var nops = v('sales') + v('osales') - ab('inv') - ab('gen') - ab('wage') - ab('tax') - ab('opx1');
      var ninv = v('isale') + v('fees') - ab('ppe') - ab('invx');
      var nfin = v('dep') + v('finr') - ab('loan') - ab('ppo') - ab('div') - ab('roi');
      var prev = i > 0 ? out[i - 1] : null;
      var begin = has(c.begin) ? N(c.begin) : (prev ? prev.end : 0);
      var end = begin + nops + ninv + nfin;
      out.push({nops: nops, ninv: ninv, nfin: nfin, begin: begin, end: end, inc: end - begin, vari: has(c.actual) ? N(c.actual) - end : null});
    });
    return out;
  }
  function renderCs() {
    var cols = S.cs.cols, h = '';
    h += '<div class="cf-card"><div class="cf-ttl"><div><div class="cf-h">CASHFLOW STATEMENT — DOIS</div><div class="cf-sub">Enter every amount as a positive number — “Cash paid for” rows are subtracted automatically.</div></div><button class="cf-btn" data-act="csaddcol">+ Add month</button></div>';
    h += '<div class="cf-kpis">' + kpi('Operations', 'kpi:cs:nops') + kpi('Investing', 'kpi:cs:ninv') + kpi('Financing', 'kpi:cs:nfin') + kpi('Cash at end of month', 'kpi:cs:end', 'hi') + kpi('(Short) / Over', 'kpi:cs:vari') + '</div>';
    h += '<div class="cf-scroll"><table class="cf-tbl"><thead><tr><th class="lab">For the month ending</th>' + cols.map(function (c, i) { return '<th class="c"><div class="cf-row">' + inp('cs.cols.' + i + '.date', '', '', 'date') + '<button class="cf-x" data-act="csdelcol" data-i="' + i + '">×</button></div></th>'; }).join('') + '</tr></thead><tbody>';
    function line(label, fn, cls) { h += '<tr class="' + (cls || '') + '"><td class="lab">' + label + '</td>' + cols.map(function (c, i) { return '<td>' + fn(c, i) + '</td>'; }).join('') + '</tr>'; }
    line('Cash at Beginning of Month', function (c, i) { return numIn('cs.cols.' + i + '.begin', i > 0 ? 'auto' : 'enter beginning cash'); }, 'sub');
    CS_ROWS.forEach(function (r) {
      var t = r[0];
      if (t === 'h') h += '<tr class="sec"><td class="lab">' + r[1].toUpperCase() + '</td>' + cols.map(function () { return '<td></td>'; }).join('') + '</tr>';
      else if (t === 's') h += '<tr class="sub"><td class="lab">' + r[1] + '</td>' + cols.map(function () { return '<td></td>'; }).join('') + '</tr>';
      else if (t === 'r' || t === 'p') line(r[2], function (c, i) { return numIn('cs.cols.' + i + '.v.' + r[1]); });
      else if (t === 'pc' || t === 'rc') line('<input type="text" data-p="cs.lab.' + r[1] + '" value="' + esc((S.cs.lab || {})[r[1]] || '') + '" placeholder="' + r[2] + '">', function (c, i) { return numIn('cs.cols.' + i + '.v.' + r[1]); });
      else if (t === 't') line(r[2], function (c, i) { return '<div class="cf-r" data-c="cs:' + i + ':' + r[1] + '"></div>'; }, 'tot');
    });
    line('Net Increase in Cash', function (c, i) { return '<div class="cf-r" data-c="cs:' + i + ':inc"></div>'; }, 'tot');
    line('Cash at End of Month', function (c, i) { return '<div class="cf-r" data-c="cs:' + i + ':end"></div>'; }, 'big');
    line('Extra Fund Cashflow (actual)', function (c, i) { return numIn('cs.cols.' + i + '.actual', 'optional'); });
    line('(Short) / Over (Actual − Cash at End)', function (c, i) { return '<div class="cf-r" data-c="cs:' + i + ':vari"></div>'; }, 'tot');
    h += '</tbody></table></div><div class="cf-note">Formulas — Operations = Customers + Other Sales − Inventory − G&amp;A − Wages − Taxes · Investing = Receipts − Purchases · Financing = Depreciation − Loan − Profit Pull-out − Dividends − Return of Investment · Cash at End = Beginning + Operations + Investing + Financing · Beginning cash follows the previous month’s end unless you type one.</div></div>';
    return h;
  }
  function recalcCs() {
    var cc = csCalc();
    if (cc.length) { var L = cc[cc.length - 1]; ['nops','ninv','nfin','end'].forEach(function (id) { setK('kpi:cs:' + id, L[id]); }); var kv = document.querySelector('[data-c="kpi:cs:vari"]'); if (kv) { kv.textContent = L.vari === null ? '—' : fmt(L.vari); kv.classList.toggle('cf-neg', L.vari !== null && L.vari < 0); } }
    cc.forEach(function (r, i) {
      ['nops','ninv','nfin','inc','end','vari'].forEach(function (id) {
        var el = document.querySelector('[data-c="cs:' + i + ':' + id + '"]');
        if (!el) return;
        el.textContent = (id === 'vari' && r.vari === null) ? '—' : fmt(id === 'vari' ? r.vari : r[id]);
      });
      var b = document.querySelector('[data-p="cs.cols.' + i + '.begin"]');
      if (b && i > 0) b.placeholder = 'auto = ' + fmt(cc[i - 1].end);
    });
  }

  // ── render: CASHFLOWFS ──────────────────────────────────
  function fsCalc() {
    var blocks = S.fs.blocks, res = {};
    var order = blocks.map(function (b, i) { return i; }).sort(function (a, b) { return (blocks[a].month || '') < (blocks[b].month || '') ? -1 : 1; });
    order.forEach(function (i, pos) {
      var b = blocks[i], v = function (k) { return N(b.v[k]); };
      var link = cashflowLink(b.month);
      var pull = b.month ? wdMonthTotal(b.month) : 0;
      var bank = has(b.v.bank) ? v('bank') : (link ? link.bt : 0);
      var recv = has(b.v.recv) ? v('recv') : (link ? link.at : 0);
      var pay  = has(b.v.pay)  ? v('pay')  : (link ? link.pt : 0);
      var prev = pos > 0 ? res[order[pos - 1]] : null;
      var begin = has(b.v.begin) ? v('begin') : (link ? link.begin : (prev ? prev.extra - pull : 0));
      var exTot = (b.ex || []).reduce(function (a, r) { return a + N(r.v); }, 0);
      var netSale = v('sales') - v('cogs') - v('disc') - v('opex') - v('genex') - exTot;
      var totalNet = netSale + v('dep');
      var totalNet2 = totalNet + v('purch');
      var sub = bank + recv, extra = sub - pay, netInc = extra - begin;
      var noPull = netInc + pull;
      res[i] = {link: link, bank: bank, recv: recv, pay: pay, begin: begin, exTot: exTot, netSale: netSale, totalNet: totalNet, totalNet2: totalNet2, sub: sub, extra: extra, netInc: netInc, pull: pull, noPull: noPull, vari: netInc - totalNet2 - v('adj'), prevExtra: prev ? prev.extra : null};
    });
    return res;
  }
  function renderFs() {
    var h = '<div class="cf-intro"><div><div class="cf-h">CASHFLOWFS — Income Statement vs Cashflow</div><div class="cf-sub cf-m0">One block per month. Bank, receivables, payables and beginning balance fill in from the 2026-NEW tab (same month) and the pull-out from PERSONAL WITHDRAWAL, unless you type over them.</div></div><button class="cf-btn" data-act="fsaddblk">+ Add month</button></div>';
    S.fs.blocks.forEach(function (b, i) {
      var p = 'fs.blocks.' + i + '.v.';
      function row(label, key, ph) { return '<tr><td class="k">' + label + '</td><td>' + numIn(p + key, ph || '') + '</td></tr>'; }
      function calc(label, id, cls) { return '<tr class="' + (cls || 'tot') + '"><td class="k">' + label + '</td><td class="num" data-c="fs:' + i + ':' + id + '"></td></tr>'; }
      h += '<div class="cf-card"><div class="cf-ttl"><div class="cf-row3"><b>DOIS — FOR THE MONTH OF</b><div class="cf-w170">' + inp('fs.blocks.' + i + '.month', '', '', 'month') + '</div><b class="cf-acc" data-c="fs:' + i + ':lbl"></b></div><button class="cf-x" data-act="fsdelblk" data-i="' + i + '">Remove ×</button></div>';
      h += '<div class="cf-kpis">' + kpi('Net sale', 'fs:' + i + ':k_netSale') + kpi('Total net', 'fs:' + i + ':k_totalNet2') + kpi('Extra fund', 'fs:' + i + ':k_extra') + kpi('Net income', 'fs:' + i + ':k_netInc') + kpi('Variance', 'fs:' + i + ':k_vari', 'hi') + '</div>';
      h += '<div class="cf-fsgrid">';
      h += '<div><table class="cf-mini-tbl"><thead><tr><th colspan="2">INCOME STATEMENT</th></tr></thead><tbody>' +
        row('NET SALES', 'sales') + row('COGS', 'cogs') + row('SALES DISCOUNT', 'disc') + row('OPERATING EXPENSES', 'opex') + row('GENERAL EXPENSES', 'genex');
      h += '<tr class="sec2"><td colspan="2">EXTRA EXPENSES</td></tr>';
      (b.ex || []).forEach(function (r, j) {
        h += '<tr><td class="k">' + inp('fs.blocks.' + i + '.ex.' + j + '.l', '', 'e.g. PITCH / BOOSTING / VAT 3RD QUARTER') + '</td><td><div class="cf-item">' + numIn('fs.blocks.' + i + '.ex.' + j + '.v') + '<button class="cf-x" data-act="fsdelx" data-i="' + i + '" data-j="' + j + '">×</button></div></td></tr>';
      });
      h += '<tr><td class="k"><button class="cf-add" data-act="fsaddx" data-i="' + i + '">+ Add expense row</button></td><td class="num" data-c="fs:' + i + ':exTot"></td></tr>';
      h += calc('NET SALE', 'netSale') + row('DEPRECIATION', 'dep') + calc('TOTAL NET', 'totalNet') + row('ACTUAL PURCHASES', 'purch') + calc('TOTAL NET (+ actual purchases)', 'totalNet2', 'big') +
        '</tbody></table></div>';
      h += '<div><table class="cf-mini-tbl"><thead><tr><th colspan="2">CASH POSITIONING</th></tr></thead><tbody>' +
        row('BANK BALANCE', 'bank') + row('RECEIVABLES', 'recv') + calc('BANK + RECEIVABLES', 'sub') + row('PAYABLES / RELEASED CHECK', 'pay') + calc('EXTRA FUND', 'extra') + row('BEGINNING BALANCE', 'begin') + calc('NET INCOME', 'netInc') +
        calc('PULLOUT (from Withdrawals)', 'pull') + calc('TOTAL NET IF NO PULL-OUT', 'noPull') +
        '<tr><td class="k">' + inp('fs.blocks.' + i + '.adjl', '', 'Adjustment (e.g. USEOIL)') + '</td><td>' + numIn(p + 'adj') + '</td></tr>' +
        calc('VARIANCE (Net Income − Total Net − adjustment)', 'vari', 'big') +
        '</tbody></table></div>';
      h += '<div><table class="cf-mini-tbl"><thead><tr><th>WITHDRAWALS BREAKDOWN' + (b.month ? ' — AS OF ' + monthLabel(b.month) : '') + '</th></tr></thead></table>';
      var any = false;
      S.wd.secs.forEach(function (s, si) { if (b.month && ym(s.asof) === b.month) { any = true; h += '<div class="cf-m6">' + wdTable(si) + '</div>'; } });
      if (!any) h += '<div class="cf-note">' + (b.month ? 'No withdrawals entered for this month yet.' : 'Pick the month first.') + '</div>' + (b.month ? '<button class="cf-m8 cf-add" data-act="fsaddwd" data-i="' + i + '">+ Add withdrawals for this month</button>' : '');
      h += '</div></div></div>';
    });
    h += '<div class="cf-note">Formulas — Net Sale = Net Sales − COGS − Discount − Operating − General − Extra Expenses · Total Net = Net Sale + Depreciation · Total Net (+ purchases) = Total Net + Actual Purchases · Extra Fund = Bank + Receivables − Payables · Net Income = Extra Fund − Beginning Balance · Total Net if No Pull-out = Net Income + Pull-out · Variance = Net Income − Total Net (+ purchases) − adjustment.</div>';
    return h;
  }
  function recalcFs() {
    var res = fsCalc();
    S.fs.blocks.forEach(function (b, i) {
      var r = res[i];
      ['exTot','netSale','totalNet','totalNet2','sub','extra','netInc','pull','noPull','vari'].forEach(function (id) {
        var el = document.querySelector('[data-c="fs:' + i + ':' + id + '"]');
        if (el) el.textContent = fmt(r[id]);
      });
      [['netSale','k_netSale'],['totalNet2','k_totalNet2'],['extra','k_extra'],['netInc','k_netInc'],['vari','k_vari']].forEach(function (q) { setK('fs:' + i + ':' + q[1], r[q[0]]); });
      var l = document.querySelector('[data-c="fs:' + i + ':lbl"]'); if (l) l.textContent = b.month ? monthLabel(b.month) : '';
      var set = function (k, text) { var e = document.querySelector('[data-p="fs.blocks.' + i + '.v.' + k + '"]'); if (e) e.placeholder = text || '0.00'; };
      set('bank', r.link ? 'linked: ' + fmt(r.link.bt) : ''); set('recv', r.link ? 'linked: ' + fmt(r.link.at) : ''); set('pay', r.link ? 'linked: ' + fmt(r.link.pt) : '');
      set('begin', r.link ? 'linked: ' + fmt(r.link.begin) : (r.prevExtra !== null ? 'auto: ' + fmt(r.prevExtra - r.pull) : ''));
    });
    recalcWd();
  }

  // ── main render ─────────────────────────────────────────
  function renderTabs() {
    document.getElementById('cfTabs').innerHTML = TABS.map(function (t) { return '<button class="cf-tab' + (t[0] === tab ? ' on' : '') + '" data-tab="' + t[0] + '" title="Double-click to rename">' + esc(tabName(t[0])) + (t[0] === tab ? ' <span class="cf-pen" data-rename="' + t[0] + '" title="Rename this tab">✎</span>' : '') + '</button>'; }).join('');
  }
  function render() {
    renderTabs();
    var body = document.getElementById('cfBody'), h = '';
    if (tab === 'sm') h = renderSm();
    else if (tab === 'b1') h = renderBs('b1', DEF_TITLE.b1, 'Bank balances, receivables and payables per date. Add a column for each cut-off date.');
    else if (tab === 'wd') h = renderWd();
    else if (tab === 'cs') h = renderCs();
    else if (tab === 'b2') h = renderBs('b2', DEF_TITLE.b2, 'Month-end balance sheet (feeds CASHFLOWFS). Add a column for each month-end.');
    else if (tab === 'fs') h = renderFs();
    body.innerHTML = h;
    recalc();
  }
  function recalc() {
    if (tab === 'sm') recalcSm(); else if (tab === 'b1') recalcBs('b1'); else if (tab === 'b2') recalcBs('b2');
    else if (tab === 'wd') recalcWd(); else if (tab === 'cs') recalcCs(); else if (tab === 'fs') recalcFs();
  }

  // ── saving ──────────────────────────────────────────────
  var timer = null, saving = false, dirty = false, el = document.getElementById('cfSave');
  function status(cls, txt) { el.className = 'cf-save ' + cls; el.querySelector('span').textContent = txt; }
  function queueSave() { dirty = true; status('busy', 'Saving…'); clearTimeout(timer); timer = setTimeout(doSave, 700); }
  function doSave() {
    if (saving) { timer = setTimeout(doSave, 400); return; }
    saving = true; dirty = false;
    var fd = new FormData(); fd.append('ajax_action', 'save'); fd.append('rev', rev); fd.append('data', JSON.stringify(S));
    fetch(SAVE_URL, {method: 'POST', body: fd, credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (j) {
      saving = false;
      if (j.ok) { rev = j.rev; status(dirty ? 'busy' : '', dirty ? 'Saving…' : 'Saved ✓ ' + new Date().toLocaleTimeString([], {hour: '2-digit', minute: '2-digit'})); }
      else { status('err', j.msg || 'Could not save'); if (j.conflict) alert(j.msg); }
    }).catch(function () { saving = false; status('err', 'Not saved — check your connection'); });
  }
  window.addEventListener('beforeunload', function (e) { if (dirty || saving) { e.preventDefault(); e.returnValue = ''; } });

  // ── events ──────────────────────────────────────────────
  var body = document.getElementById('cfBody');
  body.addEventListener('input', function (e) {
    var t = e.target, p = t.getAttribute('data-p');
    if (!p) return;
    setP(p, t.value);
    if (/^fs\.blocks\.\d+\.month$/.test(p) && t.value.length === 7) { render(); queueSave(); return; }
    recalc(); queueSave();
  });
  body.addEventListener('focusin', function (e) {
    var t = e.target;
    if (t.classList && t.classList.contains('n') && t.value && t.value.indexOf(',') > -1) { t.value = t.value.replace(/,/g, ''); try { t.select(); } catch (x) {} }
  });
  body.addEventListener('focusout', function (e) {
    var t = e.target;
    if (!(t.classList && t.classList.contains('n')) || !t.value) return;
    var r = evalExpr(t.value);
    if (isNaN(r)) { t.value = ''; setP(t.getAttribute('data-p'), ''); recalc(); queueSave(); return; }
    r = round2(r); t.value = fmt(r); setP(t.getAttribute('data-p'), String(r)); recalc(); queueSave();
  });
  function renameTab(k) {
    var btn = document.querySelector('[data-tab="' + k + '"]'); if (!btn) return;
    var i = document.createElement('input'); i.type = 'text'; i.value = tabName(k); i.className = 'cf-tabedit';
    i.size = Math.max(14, i.value.length + 3);
    btn.replaceWith(i); i.focus(); i.select();
    var done = false;
    function fin(save) { if (done) return; done = true; if (save) { S.names[k] = i.value.trim(); queueSave(); } renderTabs(); }
    i.addEventListener('keydown', function (e) { if (e.key === 'Enter') fin(true); else if (e.key === 'Escape') fin(false); });
    i.addEventListener('blur', function () { fin(true); });
  }
  document.getElementById('cfTabs').addEventListener('dblclick', function (e) { var b = e.target.closest('[data-tab]'); if (b) renameTab(b.getAttribute('data-tab')); });
  document.getElementById('cfTabs').addEventListener('click', function (e) {
    var pen = e.target.closest('[data-rename]'); if (pen) { e.stopPropagation(); renameTab(pen.getAttribute('data-rename')); return; }
    var b = e.target.closest('[data-tab]'); if (!b) return;
    tab = b.getAttribute('data-tab'); location.hash = tab; render();
  });
  body.addEventListener('click', function (e) {
    var b = e.target.closest('[data-act]'); if (!b) return;
    var a = b.getAttribute('data-act'), k = b.getAttribute('data-k'), i = +b.getAttribute('data-i'), j = +b.getAttribute('data-j'), si = +b.getAttribute('data-si'), g = b.getAttribute('data-g');
    var done = true;
    if (a === 'bsaddcol') S[k].cols.push(newBsCol());
    else if (a === 'bsdelcol') { if (S[k].cols.length < 2) { S[k].cols = [newBsCol()]; } else if (confirm('Remove this column and its data?')) S[k].cols.splice(i, 1); else done = false; }
    else if (a === 'bsadditem') { if (!S[k].cols[i][g]) S[k].cols[i][g] = []; S[k].cols[i][g].push({l: '', v: ''}); }
    else if (a === 'bsdelitem') S[k].cols[i][g].splice(j, 1);
    else if (a === 'bspull') {
      var key = tab === 'b1' ? 'b1' : 'b2';
      S[key].cols.forEach(function (c) { if (c.date) c.pull = String(round2(wdMonthTotal(ym(c.date)))); });
    }
    else if (a === 'smadd') S.sm[g].push({l: '', v: ''});
    else if (a === 'smdel') S.sm[g].splice(j, 1);
    else if (a === 'wdaddsec') S.wd.secs.push(newWdSec());
    else if (a === 'wddelsec') { if (confirm('Remove this month and all its withdrawals?')) S.wd.secs.splice(si, 1); else done = false; }
    else if (a === 'wdaddrow') S.wd.secs[si].rows.push(newWdRow());
    else if (a === 'wddelrow') S.wd.secs[si].rows.splice(j, 1);
    else if (a === 'wdaddroi') { if (!S.wd.secs[si].roi) S.wd.secs[si].roi = []; S.wd.secs[si].roi.push(newRoiRow()); }
    else if (a === 'wddelroi') S.wd.secs[si].roi.splice(j, 1);
    else if (a === 'csaddcol') S.cs.cols.push(newCsCol());
    else if (a === 'csdelcol') { if (S.cs.cols.length < 2) { S.cs.cols = [newCsCol()]; } else if (confirm('Remove this month?')) S.cs.cols.splice(i, 1); else done = false; }
    else if (a === 'fsaddblk') S.fs.blocks.push(newFsBlk());
    else if (a === 'fsdelblk') { if (confirm('Remove this month block?')) S.fs.blocks.splice(i, 1); else done = false; }
    else if (a === 'fsaddx') { if (!S.fs.blocks[i].ex) S.fs.blocks[i].ex = []; S.fs.blocks[i].ex.push({l: '', v: ''}); }
    else if (a === 'fsdelx') S.fs.blocks[i].ex.splice(j, 1);
    else if (a === 'fsaddwd') { var m = S.fs.blocks[i].month, d = new Date(+m.slice(0, 4), +m.slice(5, 7), 0); var last = m + '-' + String(d.getDate()).padStart(2, '0'); S.wd.secs.push(newWdSec(last)); }
    else done = false;
    if (done) { render(); queueSave(); }
  });

  render();
})();
</script>