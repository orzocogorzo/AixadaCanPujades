<?php

namespace Aixada\Bridge\Dolibarr;

use Exception;
use RuntimeException;
use Throwable;

/**
 * Roadmap step 1: when an Aixada order to a provider is finalized, create
 *  - one Dolibarr supplier order (ordre de compra) for the provider, and
 *  - one Dolibarr customer order (comanda) per UF in the order,
 * all as drafts, with free-text lines.
 *
 * Mapping (aixada_dolibarr_map):
 *  - 'provider'      <provider_id>          -> thirdparty id  (must exist)
 *  - 'uf'            <uf_id>                -> thirdparty id  (must exist)
 *  - 'supplierorder' <order_id>             -> supplier order id
 *  - 'order'         <order_id>-<uf_id>     -> customer order id
 *
 * Every document also carries ref_ext, so a document created by a request
 * whose response got lost is found again instead of created twice.
 *
 * Prices: subprice = Aixada net price (2 decimals), VAT rate sent as tva_tx.
 * The supplier order mirrors the UF orders' product lines (one line per
 * product and UF) so both cancel out exactly. Rev tax goes in separate lines
 * on the UF orders only, never on the supplier order (see buildDocuments()).
 * After each create, the totals Dolibarr computed are compared with the
 * expected ones; any difference fails the job.
 */
final class OrdersSync
{
    public const MODULE = 'orders';
    public const OPER_SYNC = 'sync';
    public const OPER_REMOVE = 'remove';

    /** Dolibarr status of a draft order (supplier and customer). */
    private const DRAFT = 0;

    /**
     * @param object $client Dolibarr API client. Either an instance of
     *                       Dolibarr (its static methods are called through
     *                       the instance) or a fake with the same methods.
     */
    public function __construct(
        private object $client,
        private Store $store,
        private array $options = array()
    ) {
    }

    /* ---------------------------------------------------------------------
     * Jobs
     * ------------------------------------------------------------------- */

    /**
     * Run one queue job. Never throws: errors are stored on the job and logged.
     *
     * @param array{id: int, oper: string, aixada_id: int} $job
     */
    public function runJob(array $job): void
    {
        $lock = 'aixada_dolibarr_orders_' . $job['aixada_id'];
        if (!$this->store->lock($lock)) {
            // Another process is working on this order; the job stays pending.
            return;
        }

        try {
            $this->store->startJob($job['id']);

            if ($job['oper'] === self::OPER_SYNC) {
                $this->syncOrder($job['aixada_id']);
            } elseif ($job['oper'] === self::OPER_REMOVE) {
                $this->removeOrder($job['aixada_id']);
            } else {
                throw new RuntimeException("Unknown oper '{$job['oper']}'");
            }

            $this->store->finishJob($job['id'], Store::STATUS_DONE);
        } catch (Throwable $e) {
            $msg = self::describeError($e);
            $this->store->finishJob($job['id'], Store::STATUS_FAILED, $msg);
            error_log("[dolibarr] orders job {$job['id']} ({$job['oper']} order {$job['aixada_id']}) failed: {$msg}");
        } finally {
            $this->store->unlock($lock);
        }
    }

    /**
     * Create the supplier order and the UF orders of an Aixada order.
     * Idempotent: documents that already exist are only re-checked.
     *
     * @throws RuntimeException listing every document that failed.
     */
    public function syncOrder(int $order_id): void
    {
        $order = $this->store->getOrder($order_id);
        if ($order === null) {
            // Reopened (deleted) in Aixada before we got to it: nothing to do.
            return;
        }

        $docs = self::buildDocuments($order, $this->store->getOrderLines($order_id), $this->options);
        if ($docs['supplier'] === null) {
            return; // Nothing ordered.
        }

        if (self::hasFreeTextRevTax($docs, $this->options)) {
            error_log("[dolibarr] orders: 'rev_tax_product_id' not configured, rev tax lines of order {$order_id} are free text");
        }

        $errors = array();

        $provider_id = (int) $order['provider_id'];
        $socid = $this->store->getMap('provider', (string) $provider_id);
        if ($socid === null) {
            $errors[] = "provider {$provider_id} has no Dolibarr thirdparty mapped";
        } else {
            try {
                $this->ensureDocument(
                    'supplierorder',
                    (string) $order_id,
                    $socid,
                    $docs['supplier'],
                    'getSupplierOrders',
                    'addSupplierOrder',
                    'getSupplierOrder',
                    'updateSupplierOrder'
                );
            } catch (Throwable $e) {
                $errors[] = "supplier order: " . self::describeError($e);
            }
        }

        foreach ($docs['ufs'] as $uf_id => $doc) {
            $socid = $this->store->getMap('uf', (string) $uf_id);
            if ($socid === null) {
                $errors[] = "UF {$uf_id} has no Dolibarr thirdparty mapped";
                continue;
            }
            try {
                $this->ensureDocument(
                    'order',
                    "{$order_id}-{$uf_id}",
                    $socid,
                    $doc,
                    'getOrders',
                    'addOrder',
                    'getOrder',
                    'updateOrder'
                );
            } catch (Throwable $e) {
                $errors[] = "UF {$uf_id} order: " . self::describeError($e);
            }
        }

        if ($errors) {
            throw new RuntimeException(implode('; ', $errors));
        }
    }

    /**
     * The Aixada order was reopened (reopen_order deletes it): delete its
     * Dolibarr documents, but only while they are still drafts.
     *
     * @throws RuntimeException listing every document that could not be removed.
     */
    public function removeOrder(int $order_id): void
    {
        $targets = array();
        // PHP turns numeric string keys into ints: cast them back.
        foreach ($this->store->findMaps('supplierorder', (string) $order_id) as $aid => $id) {
            $aid = (string) $aid;
            if ($aid === (string) $order_id) {
                $targets[] = array('supplierorder', $aid, $id, 'getSupplierOrder', 'deleteSupplierOrder');
            }
        }
        foreach ($this->store->findMaps('order', (string) $order_id) as $aid => $id) {
            $aid = (string) $aid;
            if ($aid !== (string) $order_id) {
                $targets[] = array('order', $aid, $id, 'getOrder', 'deleteOrder');
            }
        }

        $errors = array();
        foreach ($targets as [$entity, $aid, $id, $get, $delete]) {
            try {
                $doc = $this->fetchOrNull($get, $id);
                if ($doc === null) {
                    $this->store->deleteMap($entity, $aid); // Already gone.
                    continue;
                }
                if (self::status($doc) !== self::DRAFT) {
                    $errors[] = "{$entity} {$id} is no longer a draft in Dolibarr; cancel it by hand";
                    continue;
                }
                $this->client->$delete($id);
                $this->store->deleteMap($entity, $aid);
            } catch (Throwable $e) {
                $errors[] = "{$entity} {$id}: " . self::describeError($e);
            }
        }

        if ($errors) {
            throw new RuntimeException(implode('; ', $errors));
        }
    }

    /* ---------------------------------------------------------------------
     * Document handling
     * ------------------------------------------------------------------- */

    /**
     * Make sure the document exists exactly once in Dolibarr and that its
     * totals are the expected ones.
     *
     * @param array{payload: array<string, mixed>, expected: array{ht: int, tva: int, localtax1: int}} $doc
     */
    private function ensureDocument(
        string $entity,
        string $aixada_id,
        int $socid,
        array $doc,
        string $list,
        string $add,
        string $get,
        string $update
    ): int {
        $payload = $doc['payload'];
        $payload['socid'] = $socid;

        $id = $this->store->getMap($entity, $aixada_id);

        if ($id === null) {
            $id = $this->findByRefExt($list, $payload['ref_ext']);
        }

        if ($id === null) {
            $id = (int) $this->client->$add($payload);
            if ($id <= 0) {
                throw new RuntimeException("Dolibarr returned no id when creating {$entity}");
            }
        }

        // Save before verifying, so a retry never creates it again.
        $this->store->setMap($entity, $aixada_id, $id);

        $created = $this->client->$get($id);

        // Dolibarr 24 does not store ref_ext when creating a supplier order
        // (CommandeFournisseur::create() leaves it out); only update() writes it.
        // Without it, findByRefExt() could not find the document after a lost
        // response. Set it whenever it is missing, also on retries.
        // GET supplierorders/{id} never returns ref_ext (fetch() does not read
        // the column), so check through the list filter, which queries it.
        if (is_array($created)
            && (string) ($created['ref_ext'] ?? '') !== $payload['ref_ext']
            && $this->findByRefExt($list, $payload['ref_ext']) !== $id
        ) {
            $this->client->$update($id, array('ref_ext' => $payload['ref_ext']));
            if ($this->findByRefExt($list, $payload['ref_ext']) !== $id) {
                throw new RuntimeException("could not set ref_ext on {$entity} {$id}");
            }
        }

        $this->checkTotals($entity, $id, $doc['expected'], $created);

        return $id;
    }

    private function findByRefExt(string $list, string $ref_ext): ?int
    {
        try {
            $found = $this->client->$list(array(
                'sqlfilters' => "(t.ref_ext:=:'" . $ref_ext . "')",
                'limit' => 2,
            ));
        } catch (Exception $e) {
            if ($e->getCode() === 404) {
                return null; // Dolibarr answers 404 on an empty list.
            }
            throw $e;
        }

        if (!is_array($found) || count($found) === 0) {
            return null;
        }
        if (count($found) > 1) {
            throw new RuntimeException("more than one Dolibarr document with ref_ext {$ref_ext}");
        }
        return (int) reset($found)['id'];
    }

    private function fetchOrNull(string $get, int $id): ?array
    {
        try {
            return $this->client->$get($id);
        } catch (Exception $e) {
            if ($e->getCode() === 404) {
                return null;
            }
            throw $e;
        }
    }

    /** @param array{ht: int, tva: int, localtax1: int} $expected cents */
    private function checkTotals(string $entity, int $id, array $expected, $doc): void
    {
        if (!is_array($doc)) {
            throw new RuntimeException("could not read back {$entity} {$id}");
        }

        $got = array(
            'ht' => Money::toCents((string) ($doc['total_ht'] ?? '0')),
            'tva' => Money::toCents((string) ($doc['total_tva'] ?? '0')),
            'localtax1' => Money::toCents((string) ($doc['total_localtax1'] ?? '0')),
        );

        $diff = array();
        foreach ($expected as $key => $cents) {
            if ($got[$key] !== $cents) {
                $diff[] = "{$key} expected " . Money::format($cents) . ' got ' . Money::format($got[$key]);
            }
        }
        if ($diff) {
            throw new RuntimeException("{$entity} {$id} totals differ from Aixada: " . implode(', ', $diff));
        }
    }

    private static function status(array $doc): int
    {
        return (int) ($doc['status'] ?? $doc['statut'] ?? -1);
    }

    /* ---------------------------------------------------------------------
     * Pure mapping (unit tested)
     * ------------------------------------------------------------------- */

    /**
     * Build the Dolibarr payloads (without socid) and the totals we expect
     * Dolibarr to compute, in cents.
     *
     * Exact cancellation: the supplier order has one line per product and UF,
     * identical to the product lines of the UF orders. Dolibarr rounds every
     * line, so only identical lines give identical totals (one aggregated line
     * per product would differ by cents).
     *
     * Rev tax: only on UF orders, as extra lines grouped by (VAT rate, rev tax
     * rate). Each line's base is the sum of the product lines' HT of that
     * group and it carries the same VAT rate, because Aixada's price stamp is
     * net * (1 + VAT) * (1 + rev), i.e. the rev tax amount bears VAT too.
     * localtax1 is never used (in Dolibarr it is the legal recargo de
     * equivalencia, not our markup).
     *
     * @param array{id: string|int, provider_name: string, date_for_order: string} $order
     * @param list<array<string, string|null>> $rows from Store::getOrderLines()
     * @param array<string, mixed> $options Dolibarr::moduleConfig('orders'):
     *        'rev_tax_product_id' => Dolibarr service product used for rev tax
     *        lines (optional; free-text lines when missing).
     * @return array{
     *   supplier: array{payload: array<string, mixed>, expected: array{ht: int, tva: int, localtax1: int}}|null,
     *   ufs: array<int, array{payload: array<string, mixed>, expected: array{ht: int, tva: int, localtax1: int}}>
     * }
     */
    public static function buildDocuments(array $order, array $rows, array $options = array()): array
    {
        $order_id = (int) $order['id'];
        $date = strtotime($order['date_for_order'] . ' 12:00:00');
        $rev_product_id = self::revTaxProductId($options);

        $supplier = self::emptyDocument(array(
            'date' => $date,
            // The supplierorders API overwrites 'date' with now(); create()
            // takes the document date from 'date_commande' first.
            'date_commande' => $date,
            'ref_ext' => "aixada-order-{$order_id}",
            'note_private' => "Aixada order #{$order_id} - {$order['provider_name']} - {$order['date_for_order']}",
        ));
        $ufs = array();
        $uf_products = array(); // uf_id => totals of its product lines only
        $rev_groups = array();  // uf_id => "iva|rev" => [iva_bp, rev_bp, base_cents]

        foreach ($rows as $row) {
            if ($row['iva_percent'] === null || $row['rev_tax_percent'] === null || $row['unit_price'] === null) {
                throw new RuntimeException("product {$row['product_id']} has no VAT or rev tax type");
            }
            $qty = Money::toUnits4((string) $row['qty']);
            if ($qty <= 0) {
                continue;
            }

            $uf_id = (int) $row['uf_id'];
            $price = Money::toCents((string) $row['unit_price']);
            $iva = Money::toBasisPoints((string) $row['iva_percent']);
            $rev = Money::toBasisPoints((string) $row['rev_tax_percent']);

            if (!isset($ufs[$uf_id])) {
                $ufs[$uf_id] = self::emptyDocument(array(
                    'date' => $date,
                    'ref_ext' => "aixada-order-{$order_id}-uf-{$uf_id}",
                    'ref_client' => "Aixada #{$order_id}",
                    'note_private' => "Aixada order #{$order_id} - {$order['provider_name']} - {$order['date_for_order']} - UF {$uf_id}",
                ));
                $uf_products[$uf_id] = array('ht' => 0, 'tva' => 0, 'localtax1' => 0);
                $rev_groups[$uf_id] = array();
            }

            $desc = self::cleanText($row['product_name']);
            $ref = self::cleanText($row['custom_product_ref']);
            if ($ref !== '') {
                $desc .= ' [' . $ref . ']';
            }
            $line = array(
                'desc' => $desc,
                'product_type' => 0,
                'qty' => Money::formatUnits4($qty),
                'subprice' => Money::format($price),
                'tva_tx' => Money::formatBasisPoints($iva),
                'localtax1_tx' => '0',
                'localtax2_tx' => '0',
            );
            // Same per-line rounding as Dolibarr's default (MAIN_ROUNDING_RULE_TOT unset).
            $line_ht = Money::mulRound($price, $qty, 10000);
            $line_tva = Money::mulRound($line_ht, $iva, 10000);

            self::addLine($ufs[$uf_id], $line, $line_ht, $line_tva);
            $uf_products[$uf_id]['ht'] += $line_ht;
            $uf_products[$uf_id]['tva'] += $line_tva;

            $supplier_line = $line;
            $supplier_line['desc'] = "{$desc} - UF {$uf_id}";
            self::addLine($supplier, $supplier_line, $line_ht, $line_tva);

            if ($rev > 0) {
                $key = "{$iva}|{$rev}";
                if (!isset($rev_groups[$uf_id][$key])) {
                    $rev_groups[$uf_id][$key] = array($iva, $rev, 0);
                }
                $rev_groups[$uf_id][$key][2] += $line_ht;
            }
        }

        if (!$ufs) {
            return array('supplier' => null, 'ufs' => array());
        }

        // Rev tax lines, UF orders only.
        foreach ($rev_groups as $uf_id => $groups) {
            ksort($groups, SORT_NATURAL); // "400|500" before "2100|500"
            foreach ($groups as [$iva, $rev, $base]) {
                $rev_ht = Money::mulRound($base, $rev, 10000);
                if ($rev_ht === 0) {
                    continue;
                }
                $line = array(
                    'desc' => 'Impost revolucionari ' . Money::formatBasisPoints($rev)
                        . ' % (IVA ' . Money::formatBasisPoints($iva) . ' %)',
                    'product_type' => 1, // service
                    'qty' => '1.0000',
                    'subprice' => Money::format($rev_ht),
                    'tva_tx' => Money::formatBasisPoints($iva),
                    'localtax1_tx' => '0',
                    'localtax2_tx' => '0',
                );
                if ($rev_product_id !== null) {
                    $line['fk_product'] = $rev_product_id;
                }
                self::addLine($ufs[$uf_id], $line, $rev_ht, Money::mulRound($rev_ht, $iva, 10000));
            }
        }

        // Guard: purchase order == sum of the UF orders' product lines.
        $sum = array('ht' => 0, 'tva' => 0, 'localtax1' => 0);
        foreach ($uf_products as $totals) {
            foreach ($totals as $k => $v) {
                $sum[$k] += $v;
            }
        }
        if ($sum !== $supplier['expected']) {
            throw new RuntimeException("order {$order_id}: purchase order does not cancel out the UF orders");
        }

        return array('supplier' => $supplier, 'ufs' => $ufs);
    }

    /** True when the documents contain rev tax lines without a product configured. */
    public static function hasFreeTextRevTax(array $docs, array $options): bool
    {
        if (self::revTaxProductId($options) !== null) {
            return false;
        }
        foreach ($docs['ufs'] as $doc) {
            foreach ($doc['payload']['lines'] as $line) {
                if ($line['product_type'] === 1) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Trim and collapse whitespace (Aixada names often end with a space). */
    private static function cleanText(?string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $text));
    }

    private static function revTaxProductId(array $options): ?int
    {
        if (!isset($options['rev_tax_product_id']) || $options['rev_tax_product_id'] === '') {
            return null;
        }
        $id = filter_var($options['rev_tax_product_id'], FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
        if ($id === false) {
            throw new RuntimeException("orders config 'rev_tax_product_id' must be a positive integer");
        }
        return $id;
    }

    private static function emptyDocument(array $header): array
    {
        $header['lines'] = array();
        return array('payload' => $header, 'expected' => array('ht' => 0, 'tva' => 0, 'localtax1' => 0));
    }

    private static function addLine(array &$doc, array $line, int $ht, int $tva): void
    {
        $doc['payload']['lines'][] = $line;
        $doc['expected']['ht'] += $ht;
        $doc['expected']['tva'] += $tva;
    }

    /**
     * Error text safe to store and log: no API key, no URL, no headers.
     */
    public static function describeError(Throwable $e): string
    {
        if ($e instanceof \Aixada\Http\Exception) {
            // cURL messages can contain the host name.
            return preg_match('/cURL error (\d+)/', $e->getMessage(), $m)
                ? "Dolibarr unreachable (cURL error {$m[1]})"
                : 'Dolibarr unreachable';
        }

        $code = (int) $e->getCode();
        if ($code >= 400 && $code < 600) {
            // Dolibarr::request() throws with the HTTP status and the body.
            $body = json_decode($e->getMessage(), true);
            $msg = is_array($body) && isset($body['error']['message'])
                ? (string) $body['error']['message']
                : $e->getMessage();
            return mb_substr("HTTP {$code}: {$msg}", 0, 500);
        }

        return mb_substr($e->getMessage(), 0, 1000);
    }
}

/**
 * Integer money helpers: amounts in cents, rates in basis points
 * (21.00 % = 2100), quantities in 1/10000 units. No floats.
 */
final class Money
{
    /** "12.345" -> 1235 (half away from zero). */
    public static function toCents(string $value): int
    {
        return self::parse($value, 2);
    }

    /** "21.00" -> 2100 */
    public static function toBasisPoints(string $value): int
    {
        return self::parse($value, 2);
    }

    /** "1.5000" -> 15000 */
    public static function toUnits4(string $value): int
    {
        return self::parse($value, 4);
    }

    /** round($a * $b / $div), half away from zero. */
    public static function mulRound(int $a, int $b, int $div): int
    {
        $p = $a * $b;
        $q = intdiv(abs($p) * 2 + $div, 2 * $div);
        return $p < 0 ? -$q : $q;
    }

    public static function format(int $cents): string
    {
        return self::fmt($cents, 2);
    }

    public static function formatBasisPoints(int $bp): string
    {
        return self::fmt($bp, 2);
    }

    public static function formatUnits4(int $units): string
    {
        return self::fmt($units, 4);
    }

    private static function parse(string $value, int $decimals): int
    {
        $value = trim($value);
        if (!preg_match('/^([+-]?)(\d*)(?:\.(\d*))?$/', $value, $m) || ($m[2] === '' && ($m[3] ?? '') === '')) {
            throw new RuntimeException("not a decimal number: '{$value}'");
        }
        $frac = str_pad($m[3] ?? '', $decimals + 1, '0');
        $int = (int) (($m[2] === '' ? '0' : $m[2]) . substr($frac, 0, $decimals));
        if ((int) $frac[$decimals] >= 5) {
            $int++;
        }
        return $m[1] === '-' ? -$int : $int;
    }

    private static function fmt(int $value, int $decimals): string
    {
        $sign = $value < 0 ? '-' : '';
        $abs = (string) abs($value);
        $abs = str_pad($abs, $decimals + 1, '0', STR_PAD_LEFT);
        return $sign . substr($abs, 0, -$decimals) . '.' . substr($abs, -$decimals);
    }
}
