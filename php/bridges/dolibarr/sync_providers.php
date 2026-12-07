<?php

/**
 * One-off / maintenance sync of all Aixada providers to Dolibarr suppliers
 * (module 'thirdparties'). CLI only.
 *
 *   php php/bridges/dolibarr/sync_providers.php [--active]          dry run: what would happen, no writes
 *   php php/bridges/dolibarr/sync_providers.php [--active] --run    create / link / update every provider
 *   php php/bridges/dolibarr/sync_providers.php --link 25=7         link provider 25 to third party 7, then sync it
 *   php php/bridges/dolibarr/sync_providers.php --create 2          create provider 2 even if a third party has the same name
 *
 * Dolibarr third parties are loaded once, so a run needs only one write per
 * provider. Each provider is a queue job: failures stay in
 * aixada_dolibarr_queue and retry.php picks them up.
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
use Aixada\Bridge\Dolibarr\Store;
use Aixada\Bridge\Dolibarr\Sync;
use Aixada\Bridge\Dolibarr\ThirdpartiesSync;

$args = array_slice($_SERVER['argv'] ?? array(), 1);
$run = in_array('--run', $args, true);
$only_active = in_array('--active', $args, true);
$link = null;
$create = null;
foreach ($args as $i => $a) {
    if ($a === '--link' && isset($args[$i + 1]) && preg_match('/^(\d+)=(\d+)$/', $args[$i + 1], $m)) {
        $link = array((int) $m[1], (int) $m[2]);
    }
    if ($a === '--create' && isset($args[$i + 1]) && ctype_digit($args[$i + 1])) {
        $create = (int) $args[$i + 1];
    }
}

if (!Dolibarr::moduleEnabled(ThirdpartiesSync::MODULE)) {
    fwrite(STDERR, "Dolibarr bridge or its 'thirdparties' module is not enabled.\n");
    exit(1);
}

$store = Store::instance();
$sync = new ThirdpartiesSync(new Dolibarr(), $store, Dolibarr::moduleConfig(ThirdpartiesSync::MODULE));

try {
    if ($link !== null) {
        [$provider_id, $dolibarr_id] = $link;
        $sync->link($provider_id, $dolibarr_id);
        $id = $sync->syncProvider($provider_id);
        echo "provider {$provider_id} linked to and synced with third party {$id}\n";
        exit(0);
    }
    if ($create !== null) {
        $id = $sync->syncProvider($create, true);
        echo "provider {$create} synced with third party {$id}\n";
        exit(0);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'failed: ' . Sync::describeError($e) . "\n");
    exit(1);
}

$n = $sync->preloadThirdparties();
echo "Dolibarr third parties loaded: {$n}\n";
echo ($run ? "RUN" : "DRY RUN (nothing is written; add --run)") . "\n\n";

$counts = array();
foreach ($store->providerIds($only_active) as $provider_id) {
    $provider = $store->getProvider($provider_id);
    $d = $sync->decide($provider);
    $label = $d['action'] . ($d['dolibarr_id'] ? " -> {$d['dolibarr_id']}" : '');

    if ($run && $d['action'] !== 'blocked') {
        $job = $store->enqueue(ThirdpartiesSync::MODULE, ThirdpartiesSync::OPER_SYNC, $provider_id);
        $sync->runJob($job);
        $label .= in_array($provider_id, array_column($store->retryableJobs(ThirdpartiesSync::MODULE), 'aixada_id'), true)
            ? '  FAILED (see aixada_dolibarr_queue)'
            : '  ok';
    }

    $counts[$d['action']] = ($counts[$d['action']] ?? 0) + 1;
    $name = mb_substr(trim((string) $provider['name']), 0, 40);
    printf("%4d  %s  %-22s %s\n",
        $provider_id,
        $name . str_repeat(' ', 40 - mb_strlen($name)), // printf pads bytes, not characters
        $label,
        $d['action'] === 'blocked' || $d['action'] === 'link' ? $d['reason'] : ''
    );
}

echo "\n";
foreach ($counts as $action => $c) {
    echo "{$action}: {$c}\n";
}
