<?php

namespace Aixada\Bridge\Dolibarr;

use Throwable;

/**
 * Callback for the `orders` action fired by php/ctrl/Orders.php after the
 * operation has finished (and its transaction is committed).
 *
 * Each change is first stored in aixada_dolibarr_queue and then run after
 * Aixada's response has been sent (AfterResponse), so the user never waits
 * for Dolibarr. If Dolibarr fails, the job stays 'failed' and
 * php/bridges/dolibarr/retry.php picks it up later.
 *
 * Never throws into Aixada.
 */
function orders_reducer(string $oper)
{
    try {
        if (!Dolibarr::moduleEnabled(OrdersSync::MODULE)) {
            return;
        }

        $store = Store::instance();

        switch ($oper) {
            case 'finalizeOrder':
                $order_id = $store->findLatestOrderId(
                    (int) get_param_int('provider_id'),
                    (string) get_param_date('date')
                );

                orders_enqueue_sync($store, $order_id);
                break;

            case 'preorderToOrder':
                // Same default date as finalize_order() for preorders.
                $order_id = $store->findLatestOrderId(
                    (int) get_param_int('provider_id'),
                    get_param_date('date_for_order') ?: date('Y-m-d')
                );
                orders_enqueue_sync($store, $order_id);
                break;

            case 'reopenOrder':
                // reopen_order deletes the Aixada order; drop its drafts in Dolibarr.
                $order_id = (int) get_param_int('order_id', 0);
                if ($order_id <= 0) {
                    break;
                }
                $store->cancelJobs(OrdersSync::MODULE, OrdersSync::OPER_SYNC, $order_id);
                if ($store->findMaps('supplierorder', (string) $order_id)
                    || $store->findMaps('order', (string) $order_id)) {
                    $job = $store->enqueue(OrdersSync::MODULE, OrdersSync::OPER_REMOVE, $order_id);
                    orders_run_after_response($job);
                }
                break;

            // TODO roadmap step 2 (tancament de comandes): apply the revised
            // quantities/prices and mark the supplier order as received.
        }
    } catch (Throwable $e) {
        error_log("[dolibarr] orders hook '{$oper}' failed: " . OrdersSync::describeError($e));
    }
}

function orders_enqueue_sync(Store $store, ?int $order_id): void
{
    if ($order_id === null) {
        error_log('[dolibarr] orders hook: finalized order not found, nothing queued');
        return;
    }

    $order = $store->getOrder($order_id);
    // 3 = postponed, 4 = cancelled: nothing is bought from the provider.
    if ($order === null || in_array((int) $order['revision_status'], array(3, 4), true)) {
        return;
    }

    $job = $store->enqueue(OrdersSync::MODULE, OrdersSync::OPER_SYNC, $order_id);
    orders_run_after_response($job);
}

/**
 * The job is already stored in the queue (so it survives a crash); run it
 * once Aixada's response has been sent. If it fails, retry.php retries it.
 */
function orders_run_after_response(array $job): void
{
    AfterResponse::add(function () use ($job) {
        orders_sync()->runJob($job);
    });
}

function orders_sync(): OrdersSync
{
    return new OrdersSync(new Dolibarr(), Store::instance(), Dolibarr::moduleConfig(OrdersSync::MODULE));
}

\Hooks::addAction('orders', '\Aixada\Bridge\Dolibarr\orders_reducer', 10, 1);
