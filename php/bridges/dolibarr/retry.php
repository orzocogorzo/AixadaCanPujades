<?php

/**
 * Retry pending and failed Dolibarr syncs. CLI only, e.g. from cron:
 *
 *   php php/bridges/dolibarr/retry.php
 *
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
use Aixada\Bridge\Dolibarr\OrdersSync;
use Aixada\Bridge\Dolibarr\Store;

if (!Dolibarr::moduleEnabled(OrdersSync::MODULE)) {
    fwrite(STDERR, "Dolibarr bridge or its 'orders' module is not enabled.\n");
    exit(0);
}

$store = Store::instance();
$sync = new OrdersSync(new Dolibarr(), $store, Dolibarr::moduleConfig(OrdersSync::MODULE));

foreach ($store->retryableJobs(OrdersSync::MODULE) as $job) {
    $sync->runJob($job);
}

$left = count($store->retryableJobs(OrdersSync::MODULE));
echo "Dolibarr orders: {$left} job(s) still pending or failed.\n";
exit($left === 0 ? 0 : 1);
