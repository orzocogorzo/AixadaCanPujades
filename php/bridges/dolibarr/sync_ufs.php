<?php

/**
 * One-off / maintenance sync of all Aixada UFs to Dolibarr customer third
 * parties and members (module 'members'). CLI only.
 *
 *   php php/bridges/dolibarr/sync_ufs.php               dry run: what would happen, no writes
 *   php php/bridges/dolibarr/sync_ufs.php --run         create / link / update every UF
 *   php php/bridges/dolibarr/sync_ufs.php --link 7=23   link UF 7 to third party 23, then sync it
 *   php php/bridges/dolibarr/sync_ufs.php --create 7    create UF 7 even if a third party has the same name
 *
 * Only UF names (cvNN) are printed, not personal data. Each UF is a queue job:
 * failures stay in aixada_dolibarr_queue and retry.php picks them up.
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
use Aixada\Bridge\Dolibarr\Store;
use Aixada\Bridge\Dolibarr\Sync;

$args = array_slice($_SERVER['argv'] ?? array(), 1);
$run = in_array('--run', $args, true);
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

if (!Dolibarr::moduleEnabled(MembersSync::MODULE)) {
    fwrite(STDERR, "Dolibarr bridge or its 'members' module is not enabled.\n");
    exit(1);
}

$store = Store::instance();
$sync = new MembersSync(new Dolibarr(), $store, Dolibarr::moduleConfig(MembersSync::MODULE));

$show = function (int $uf_id, array $ids) {
    echo "UF {$uf_id}: third party " . ($ids['thirdparty'] ?? '-') . ', member ' . ($ids['member'] ?? '-')
        . ', user ' . ($ids['user'] ?? '-') . "\n";
};

try {
    if ($link !== null) {
        [$uf_id, $dolibarr_id] = $link;
        $sync->link($uf_id, $dolibarr_id);
        $show($uf_id, $sync->syncUf($uf_id));
        exit(0);
    }
    if ($create !== null) {
        $show($create, $sync->syncUf($create, true));
        exit(0);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'failed: ' . Sync::describeError($e) . "\n");
    exit(1);
}

$n = $sync->preloadThirdparties();
$nm = $run ? 0 : $sync->preloadMembers();
echo "Dolibarr third parties loaded: {$n}" . ($run ? '' : ", members: {$nm}") . "\n";
echo ($run ? "RUN" : "DRY RUN (nothing is written; add --run)") . "\n\n";

$counts = array();
foreach ($store->getUfs() as $uf_id => $uf) {
    if ($sync->excluded($uf_id)) {
        $action = 'excluded';
        $label = $action;
        $reason = '';
    } elseif (!MembersSync::isActive($uf)) {
        $mapped = $store->getMap('uf', (string) $uf_id);
        $action = $mapped === null ? 'skip (inactive)' : 'close';
        $label = $action . ($mapped ? " -> {$mapped}" : '');
        $reason = '';
    } else {
        $d = $sync->decide($uf);
        $action = $d['action'];
        $label = $action . ($d['dolibarr_id'] ? " -> {$d['dolibarr_id']}" : '');
        $reason = $action === 'blocked' || $action === 'link' ? $d['reason'] : '';
        if (!$run && $action !== 'blocked') {
            $member_id = $store->getMap('member', (string) $uf_id);
            try {
                $m = $member_id !== null ? array('id' => $member_id)
                    : $sync->matchMember($uf_id, $d['dolibarr_id'] !== null ? (int) $d['dolibarr_id'] : null);
                $label .= $m === null ? ', member: create' : ", member -> {$m['id']}";
            } catch (Throwable $e) {
                $action = 'blocked';
                $label = 'blocked';
                $reason = Sync::describeError($e);
            }
        }
    }

    if ($run && !in_array($action, array('excluded', 'skip (inactive)', 'blocked'), true)) {
        $job = $store->enqueue(MembersSync::MODULE, MembersSync::OPER_SYNC, $uf_id);
        $sync->runJob($job);
        $label .= in_array($uf_id, array_column($store->retryableJobs(MembersSync::MODULE), 'aixada_id'), true)
            ? '  FAILED (see aixada_dolibarr_queue)'
            : '  ok';
    }

    $counts[$action] = ($counts[$action] ?? 0) + 1;
    printf("%4d  %-8s  %-36s %s\n", $uf_id, mb_substr(trim((string) $uf['name']), 0, 8), $label, $reason);
}

echo "\n";
foreach ($counts as $action => $c) {
    echo "{$action}: {$c}\n";
}
