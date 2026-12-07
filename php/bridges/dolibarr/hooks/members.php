<?php

namespace Aixada\Bridge\Dolibarr;

use Throwable;

/**
 * UFs and members -> Dolibarr customers and members (module 'members').
 *
 * Listens to `members:before` and `members` ($oper), fired by
 * php/ctrl/UserAndUf.php around createUF, editUF, createUserMember,
 * updateMember, delMember, removeMember and assignUF.
 *
 * The opers take different parameters (uf_id, member_id, ...) and some lose
 * the information we need (removeMember forgets the member's UF), so instead of
 * reading them we compare a snapshot of every UF taken before and after the
 * operation, and queue a sync for each UF that changed.
 *
 * Never throws into Aixada.
 */

/** Opers of UserAndUf.php that change UFs or members. */
const MEMBERS_WRITE_OPERS = array(
    'createUF', 'editUF', 'createUserMember', 'updateMember', 'delMember', 'removeMember', 'assignUF',
);

/** Snapshot taken by `members:before`, used by `members`. */
function members_snapshot(?array $set = null, bool $clear = false): ?array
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

function members_before(string $oper)
{
    try {
        if (!in_array($oper, MEMBERS_WRITE_OPERS, true) || !Dolibarr::moduleEnabled(MembersSync::MODULE)) {
            return;
        }
        members_snapshot(MembersSync::snapshot(Store::instance()->getUfs()));
    } catch (Throwable $e) {
        error_log("[dolibarr] members snapshot before '{$oper}' failed: " . Sync::describeError($e));
    }
}

function members_reducer(string $oper)
{
    try {
        if (!in_array($oper, MEMBERS_WRITE_OPERS, true) || !Dolibarr::moduleEnabled(MembersSync::MODULE)) {
            return;
        }
        $before = members_snapshot(null, true);
        if ($before === null) {
            error_log("[dolibarr] '{$oper}' without a members snapshot; run sync_ufs.php");
            return;
        }
        $after = MembersSync::snapshot(Store::instance()->getUfs());
        foreach (MembersSync::changedUfs($before, $after) as $uf_id) {
            members_enqueue($uf_id);
        }
    } catch (Throwable $e) {
        error_log("[dolibarr] members hook '{$oper}' failed: " . Sync::describeError($e));
    }
}

function members_enqueue(int $uf_id): void
{
    $job = Store::instance()->enqueue(MembersSync::MODULE, MembersSync::OPER_SYNC, $uf_id);
    AfterResponse::add(function () use ($job) {
        members_sync()->runJob($job);
    });
}

function members_sync(): MembersSync
{
    return new MembersSync(new Dolibarr(), Store::instance(), Dolibarr::moduleConfig(MembersSync::MODULE));
}

\Hooks::addAction('members:before', '\Aixada\Bridge\Dolibarr\members_before', 10, 1);
\Hooks::addAction('members', '\Aixada\Bridge\Dolibarr\members_reducer', 10, 1);
