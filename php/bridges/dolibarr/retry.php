<?php

/**
 * Retry pending and failed Dolibarr syncs. CLI only, e.g. from cron:
 *
 *   php php/bridges/dolibarr/retry.php
 *
 * Runs the jobs of every enabled module (thirdparties, orders).
 * Exit code 0 when no job is left failed, 1 otherwise.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

define('DS', DIRECTORY_SEPARATOR);
define('__ROOT__', dirname(__FILE__, 4) . DS);

require_once(__ROOT__ . 'local_config' . DS . 'config.php');
require_once(__ROOT__ . 'php' . DS . 'inc' . DS . 'Hooks.php');
require_once(__ROOT__ . 'php' . DS . 'inc' . DS . 'database.php');
require_once(__ROOT__ . 'php' . DS . 'utilities' . DS . 'general.php');
require_once(__ROOT__ . 'php' . DS . 'bridges' . DS . 'index.php');

use Aixada\Bridge\Dolibarr\Dolibarr;
use Aixada\Bridge\Dolibarr\MembersSync;
use Aixada\Bridge\Dolibarr\OrdersSync;
use Aixada\Bridge\Dolibarr\Store;
use Aixada\Bridge\Dolibarr\ThirdpartiesSync;

// Third parties first: an order sync can depend on a provider's mapping.
$modules = array(ThirdpartiesSync::class, MembersSync::class, OrdersSync::class);

$store = Store::instance();
$left = 0;
$ran = 0;

foreach ($modules as $class) {
    $module = $class::MODULE;
    if (!Dolibarr::moduleEnabled($module)) {
        continue;
    }
    $ran++;
    $sync = new $class(new Dolibarr(), $store, Dolibarr::moduleConfig($module));
    foreach ($store->retryableJobs($module) as $job) {
        $sync->runJob($job);
    }
    $n = count($store->retryableJobs($module));
    $left += $n;
    echo "Dolibarr {$module}: {$n} job(s) still pending or failed.\n";
}

if ($ran === 0) {
    fwrite(STDERR, "Dolibarr bridge is not enabled, or none of its queued modules is.\n");
}
exit($left === 0 ? 0 : 1);
