<?php

namespace Aixada\Bridge\Dolibarr;

use Throwable;

/**
 * Providers -> Dolibarr suppliers (module 'thirdparties').
 *
 * Listens to:
 *  - `tablemanager:after` ($oper, $table, $id) from php/ctrl/TableManager.php:
 *    add / edit / del of aixada_provider;
 *  - `providers:after` ($oper, $provider_id) from php/ctrl/Providers.php:
 *    activateProvider / deactivateProvider;
 *  - `importexport:before` / `importexport:after` ($oper, $table) from
 *    php/ctrl/ImportExport.php: the import does not report which rows it
 *    touched, so we compare a snapshot of the providers taken before and after.
 *
 * Each change is queued, then run after Aixada's response has been sent.
 * Never throws into Aixada.
 */
function thirdparties_tablemanager(string $oper, string $table, $id)
{
    try {
        if ($table !== 'aixada_provider' || !Dolibarr::moduleEnabled(ThirdpartiesSync::MODULE)) {
            return;
        }
        $provider_id = (int) $id;
        if ($provider_id <= 0) {
            return;
        }

        switch ($oper) {
            case 'add':
            case 'edit':
                thirdparties_enqueue(ThirdpartiesSync::OPER_SYNC, $provider_id);
                break;
            case 'del':
                thirdparties_enqueue(ThirdpartiesSync::OPER_CLOSE, $provider_id);
                break;
        }
    } catch (Throwable $e) {
        error_log("[dolibarr] thirdparties hook '{$oper}' failed: " . Sync::describeError($e));
    }
}

function thirdparties_providers(string $oper, $provider_id)
{
    try {
        if (!Dolibarr::moduleEnabled(ThirdpartiesSync::MODULE)) {
            return;
        }
        if (in_array($oper, array('activateProvider', 'deactivateProvider'), true) && (int) $provider_id > 0) {
            thirdparties_enqueue(ThirdpartiesSync::OPER_SYNC, (int) $provider_id);
        }
    } catch (Throwable $e) {
        error_log("[dolibarr] thirdparties hook '{$oper}' failed: " . Sync::describeError($e));
    }
}

/** Snapshot taken by `importexport:before`, used by `importexport:after`. */
function thirdparties_import_snapshot(?array $set = null, bool $clear = false): ?array
{
    static $snapshot = null;
    if ($clear) {
        $out = $snapshot;
        $snapshot = null;
        return $out;
    }
    if ($set !== null) {
        $snapshot = $set;
    }
    return $snapshot;
}

function thirdparties_import_before(string $oper, $table)
{
    try {
        if ($oper !== 'import' || $table !== 'aixada_provider' || !Dolibarr::moduleEnabled(ThirdpartiesSync::MODULE)) {
            return;
        }
        thirdparties_import_snapshot(ThirdpartiesSync::snapshot(Store::instance()->getProviders()));
    } catch (Throwable $e) {
        error_log("[dolibarr] thirdparties import snapshot failed: " . Sync::describeError($e));
    }
}

function thirdparties_import_after(string $oper, $table)
{
    try {
        if ($oper !== 'import' || $table !== 'aixada_provider' || !Dolibarr::moduleEnabled(ThirdpartiesSync::MODULE)) {
            return;
        }
        $before = thirdparties_import_snapshot(null, true);
        if ($before === null) {
            error_log('[dolibarr] providers imported without a snapshot; run sync_providers.php');
            return;
        }
        $after = ThirdpartiesSync::snapshot(Store::instance()->getProviders());
        foreach (ThirdpartiesSync::changedProviders($before, $after) as $provider_id) {
            thirdparties_enqueue(ThirdpartiesSync::OPER_SYNC, $provider_id);
        }
    } catch (Throwable $e) {
        error_log("[dolibarr] thirdparties import hook failed: " . Sync::describeError($e));
    }
}

function thirdparties_enqueue(string $oper, int $provider_id): void
{
    $job = Store::instance()->enqueue(ThirdpartiesSync::MODULE, $oper, $provider_id);
    AfterResponse::add(function () use ($job) {
        thirdparties_sync()->runJob($job);
    });
}

function thirdparties_sync(): ThirdpartiesSync
{
    return new ThirdpartiesSync(new Dolibarr(), Store::instance(), Dolibarr::moduleConfig(ThirdpartiesSync::MODULE));
}

\Hooks::addAction('tablemanager:after', '\Aixada\Bridge\Dolibarr\thirdparties_tablemanager', 10, 3);
\Hooks::addAction('providers:after', '\Aixada\Bridge\Dolibarr\thirdparties_providers', 10, 2);
\Hooks::addAction('importexport:before', '\Aixada\Bridge\Dolibarr\thirdparties_import_before', 10, 2);
\Hooks::addAction('importexport:after', '\Aixada\Bridge\Dolibarr\thirdparties_import_after', 10, 2);
