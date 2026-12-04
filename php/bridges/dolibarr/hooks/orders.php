<?php

namespace Aixada\Bridge\Dolibarr;

use Aixada\Bridge\Dolibarr\Dolibarr;

function orders_reducer(string $oper)
{
    if (!Dolibarr::enabled()) {
        return;
    }

    switch ($oper) {
        case 'finalizeOrder':
            $provider_id = get_param_int('provider_id');
            $date = get_param_date('new_date') ?:  date('Y-m-d');

            $query = "SELECT
					oi.id,
					p.id as product_id,
					oi.unit_price_stamp as unit_price,
					oi.iva_percent,
					oi.rev_tax_percent,
					oi.quantity
				FROM
					aixada_order_item oi,
					aixada_product p
				WHERE
					oi.date_for_order = '{$date}'
					AND oi.order_id IS NOT NULL
					AND oi.product_id = p.id
					AND p.provider_id = {$provider_id};";

            $db = DBWrap::get_instance();
            $rs = $db->Execute($query);

            if (!$rs) {
                return;
            }

            $order = array(
                'provider_id' => $provider_id,
                'date' => $date,
            );

            while ($row = $rs->getch_assoc()) {
                if (!isset($order['id'])) {
                    $order['id'] = $row['id'];
                }

                $order['products'][] = array(
                    'id' => $row['product_id'],
                    'ref' => $row['custom_product_ref'],
                    'name' => $row['product_name'],
                    'tva_tx' => $row['iva_percent'],
                    'localtax1_tx' => $row['rev_tax_percent'] ?: '0.0',
                );
            }

            $order = get_row_query($query);
            if (!$order) {
                return;
            }

            $res = Dolibarr::addSellOrder($order);

            if (Aixada\Http\Exception instanceof $res) {
                return;
            }

            break;

        case 'reopenOrder':
        case 'resetOrder':
        case 'preorderToOrder':
    }
}

Hooks->add_action('orders', '\Aixada\Bridge\Dolibarr\Dolibarr\orders_reducer', 10, 1);
