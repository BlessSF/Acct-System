<?php
// ============================================================
//  lib/h_fs_source.php — H "Source" switch for COGS + Income Statement
//
//  Two ways of reading the H Disbursement, exactly like the workbook:
//    copy = "Copy of SUM"  → Oct & Nov are summed on GROSS ('10'!I:I, '11'!I:I),
//                            every other month on NET OF VAT (column K).
//                            This is what the Excel FS and COGS sheets use.
//    og   = original "SUM" → NET OF VAT for every month (the H Sum page).
//
//  The choice is ONE saved setting for the H branch, so the COGS page, the
//  Income Statement and every Disbursement save (which re-syncs COGS) always
//  agree — H COGS keeps PURC./COS stored in h_cogs, and the Income Statement
//  reads that stored Cost of Sales.
//
//  Months that Copy of SUM sums on GROSS live ONLY here (H_FS_GROSS_MONTHS).
//  When December should also be gross, change this one list.
// ============================================================
if (!defined('H_FS_GROSS_MONTHS')) define('H_FS_GROSS_MONTHS', [10, 11]);

function hFsGrossMonths(): array { return H_FS_GROSS_MONTHS; }

/** 'gross' or 'net' for one month under the given source. */
function hFsBasis(string $source, int $month): string
{
    return ($source === 'copy' && in_array($month, H_FS_GROSS_MONTHS, true)) ? 'gross' : 'net';
}

function hFsSourceClean($v): string { return $v === 'og' ? 'og' : 'copy'; }

function hFsSourceEnsureTable(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `h_fs_source` (
            `id`         int NOT NULL PRIMARY KEY,
            `source`     varchar(10) NOT NULL DEFAULT 'copy',
            `updated_by` varchar(100) DEFAULT NULL,
            `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP
        )");
    } catch (Throwable $e) {}
    $done = true;
}

/** Saved source for H ('copy' by default). Cached per request. */
function hFsSourceGet(PDO $pdo, ?string $set = null): string
{
    static $cache = null;
    if ($set !== null) { $cache = hFsSourceClean($set); return $cache; }
    if ($cache !== null) return $cache;
    $cache = 'copy';
    try {
        hFsSourceEnsureTable($pdo);
        $v = $pdo->query("SELECT `source` FROM `h_fs_source` WHERE `id` = 1")->fetchColumn();
        if ($v !== false && $v !== null) $cache = hFsSourceClean($v);
    } catch (Throwable $e) {}
    return $cache;
}

/** Saves the source. Returns true when it actually changed. */
function hFsSourceSet(PDO $pdo, string $source, ?string $by = null): bool
{
    $source = hFsSourceClean($source);
    $old = hFsSourceGet($pdo);
    try {
        hFsSourceEnsureTable($pdo);
        $has = (int)$pdo->query("SELECT COUNT(*) FROM `h_fs_source` WHERE `id` = 1")->fetchColumn();
        if ($has) $pdo->prepare("UPDATE `h_fs_source` SET `source` = ?, `updated_by` = ? WHERE `id` = 1")->execute([$source, $by]);
        else      $pdo->prepare("INSERT INTO `h_fs_source` (`id`, `source`, `updated_by`) VALUES (1, ?, ?)")->execute([$source, $by]);
    } catch (Throwable $e) { return false; }
    hFsSourceGet($pdo, $source);
    return $source !== $old;
}

/**
 * Call once per page with $_GET['source']: a valid ?source=copy|og is saved
 * (that is what the dropdowns do); otherwise the saved value is used.
 * Returns the source now in force.
 */
function hFsSourceResolve(PDO $pdo, $requested, ?string $by = null): string
{
    if ($requested === 'copy' || $requested === 'og') hFsSourceSet($pdo, $requested, $by);
    return hFsSourceGet($pdo);
}

/** Disbursement column to sum for a month under the saved source: 'gross' or 'net_of_vat'. */
function hFsAmountColumn(PDO $pdo, int $month): string
{
    return hFsBasis(hFsSourceGet($pdo), $month) === 'gross' ? 'gross' : 'net_of_vat';
}