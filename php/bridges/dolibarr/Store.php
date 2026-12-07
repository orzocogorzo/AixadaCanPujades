<?php

namespace Aixada\Bridge\Dolibarr;

use DBWrap;

/**
 * Database access for the Dolibarr bridge:
 *  - aixada_dolibarr_map:   Aixada entity + id -> Dolibarr id (idempotency).
 *  - aixada_dolibarr_queue: pending / failed syncs, so nothing is lost when
 *                           Dolibarr is unreachable.
 *  - Read-only queries on Aixada orders.
 *
 * Not final on purpose: tests replace it with an in-memory subclass.
 */
class Store
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_DONE = 'done';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';

    private static ?Store $instance = null;

    public static function instance(): Store
    {
        if (self::$instance === null) {
            self::$instance = new Store();
        }

        return self::$instance;
    }

    /* ---------------------------------------------------------------------
     * Mapping
     * ------------------------------------------------------------------- */

    public function getMap(string $entity, string $aixada_id): ?int
    {
        $row = get_row_query(array(
            "select dolibarr_id from aixada_dolibarr_map
            where entity = :1q and aixada_id = :2q;",
            $entity, $aixada_id
        ));

        return $row ? (int) $row['dolibarr_id'] : null;
    }

    /**
     * All mappings of $entity whose aixada_id is $aixada_id or starts with
     * "$aixada_id-" (composite ids such as "<order_id>-<uf_id>").
     *
     * @return array<string, int> aixada_id => dolibarr_id
     */
    public function findMaps(string $entity, string $aixada_id): array
    {
        $rs = DBWrap::get_instance()->Execute(
            "select aixada_id, dolibarr_id from aixada_dolibarr_map
            where entity = :1q and (aixada_id = :2q or aixada_id like :3q);",
            $entity,
            $aixada_id,
            addcslashes($aixada_id, '%_\\') . '-%',
        );

        $out = array();
        while ($row = $rs->fetch_assoc()) {
            $out[$row['aixada_id']] = (int) $row['dolibarr_id'];
        }

        return $out;
    }

    public function setMap(string $entity, string $aixada_id, int $dolibarr_id): void
    {
        DBWrap::get_instance()->Execute(
            "insert into aixada_dolibarr_map (entity, aixada_id, dolibarr_id)
            values (:1q, :2q, :3)
            on duplicate key update dolibarr_id = values(dolibarr_id);",
            $entity, $aixada_id, $dolibarr_id
        );
    }

    public function deleteMap(string $entity, string $aixada_id): void
    {
        DBWrap::get_instance()->Execute(
            "delete from aixada_dolibarr_map where entity = :1q and aixada_id = :2q;",
            $entity, $aixada_id
        );
    }

    /** Aixada id mapped to $dolibarr_id for $entity, or null. */
    public function getAixadaId(string $entity, int $dolibarr_id): ?string
    {
        $row = get_row_query(array(
            "select aixada_id from aixada_dolibarr_map
            where entity = :1q and dolibarr_id = :2
            limit 1;",
            $entity, $dolibarr_id
        ));
        return $row ? (string) $row['aixada_id'] : null;
    }

    /* ---------------------------------------------------------------------
     * Queue
     * ------------------------------------------------------------------- */

    /** @return array{id: int, module: string, oper: string, aixada_id: int} */
    public function enqueue(string $module, string $oper, int $aixada_id): array
    {
        $db = DBWrap::get_instance();
        $db->Execute(
            "insert into aixada_dolibarr_queue (module, oper, aixada_id, status)
            values (:1q, :2q, :3, :4q);",
            $module, $oper, $aixada_id, self::STATUS_PENDING
        );

        return array(
            'id' => (int) $db->last_insert_id(),
            'module' => $module,
            'oper' => $oper,
            'aixada_id' => $aixada_id,
        );
    }

    /** Cancel not-yet-done jobs, e.g. a pending sync of an order that was reopened. */
    public function cancelJobs(string $module, string $oper, int $aixada_id): void
    {
        DBWrap::get_instance()->Execute(
            "update aixada_dolibarr_queue
            set status = :1q, ts_updated = now()
            where module = :2q and oper = :3q and aixada_id = :4
              and status in ('pending', 'failed');",
            self::STATUS_CANCELLED, $module, $oper, $aixada_id
        );
    }

    /** @return list<array{id: int, module: string, oper: string, aixada_id: int}> */
    public function retryableJobs(string $module): array
    {
        $rs = DBWrap::get_instance()->Execute(
            "select id, module, oper, aixada_id from aixada_dolibarr_queue
            where module = :1q and status in ('pending', 'failed')
            order by id;",
            $module,
        );

        $out = array();
        while ($row = $rs->fetch_assoc()) {
            $row['id'] = (int) $row['id'];
            $row['aixada_id'] = (int) $row['aixada_id'];
            $out[] = $row;
        }

        return $out;
    }

    public function startJob(int $job_id): void
    {
        DBWrap::get_instance()->Execute(
            "update aixada_dolibarr_queue
            set attempts = attempts + 1, ts_updated = now()
            where id = :1;",
            $job_id
        );
    }

    public function finishJob(int $job_id, string $status, ?string $error = null): void
    {
        DBWrap::get_instance()->Execute(
            "update aixada_dolibarr_queue
            set status = :2q, last_error = :3q, ts_updated = now()
            where id = :1;",
            // Free text goes last: DBWrap replaces placeholders in order, so a
            // ':N' inside an earlier value would be substituted again.
            $job_id,
            $status,
            (string) $error,
        );
    }

    /**
     * Non-blocking MySQL named lock, so a live hook and the retry script
     * never process the same Aixada object at the same time.
     */
    public function lock(string $name): bool
    {
        $row = get_row_query(array("select get_lock(:1q, 0) as l;", $name));
        return $row && (int) $row['l'] === 1;
    }

    public function unlock(string $name): void
    {
        get_row_query(array("select release_lock(:1q) as l;", $name));
    }

    /* ---------------------------------------------------------------------
     * Aixada providers (read only)
     * ------------------------------------------------------------------- */

    /** @return array<string, string|null>|null */
    public function getProvider(int $provider_id): ?array
    {
        $row = get_row_query(array(
            "select id, name, nif, address, zip, city, phone1, phone2,
                email, web, active
            from aixada_provider where id = :1;",
            $provider_id
        ));
        if (!$row) {
            return null;
        }
        $out = array();
        foreach (array('id', 'name', 'nif', 'address', 'zip', 'city', 'phone1', 'phone2', 'email', 'web', 'active') as $k) {
            $out[$k] = $row[$k];
        }
        return $out;
    }

    /**
     * All providers, as getProvider() returns them, keyed by id. One query;
     * used to see what an import changed.
     *
     * @return array<int, array<string, string|null>>
     */
    public function getProviders(): array
    {
        $rs = DBWrap::get_instance()->Execute(
            'select id, name, nif, address, zip, city, phone1, phone2, email, web, active
            from aixada_provider order by id;'
        );
        $out = array();
        while ($row = $rs->fetch_assoc()) {
            $out[(int) $row['id']] = $row;
        }
        return $out;
    }

    /* -------------------------------------------------------------------
     * Aixada UFs (read only), for MembersSync. A UF's "main member" is its
     * oldest active member; its email comes from the member's user.
     * ------------------------------------------------------------------- */

    private const UF_SELECT = "select u.id, u.name, u.active,
            m.id as member_id, m.name as member_name, m.nif, m.address, m.zip, m.city,
            m.phone1, m.phone2, m.bank_name, m.bank_account,
            (select us.email from aixada_user us where us.member_id = m.id order by us.id limit 1) as email
        from aixada_uf u
        left join aixada_member m on m.id = (
            select min(m2.id) from aixada_member m2 where m2.uf_id = u.id and m2.active = 1)";

    /** @return array<string, string|null>|null */
    public function getUf(int $uf_id): ?array
    {
        $row = get_row_query(array(self::UF_SELECT . ' where u.id = :1;', $uf_id));
        return $row ? self::ufRow($row) : null;
    }

    /** @return array<int, array<string, string|null>> all UFs keyed by id */
    public function getUfs(): array
    {
        $rs = DBWrap::get_instance()->Execute(self::UF_SELECT . ' order by u.id;');
        $out = array();
        while ($row = $rs->fetch_assoc()) {
            $out[(int) $row['id']] = self::ufRow($row);
        }
        return $out;
    }

    private static function ufRow(array $row): array
    {
        $out = array();
        foreach (array('id', 'name', 'active', 'member_id', 'member_name', 'nif', 'address', 'zip', 'city',
            'phone1', 'phone2', 'bank_name', 'bank_account', 'email') as $k) {
            $out[$k] = $row[$k];
        }
        return $out;
    }

    /** @return list<int> */
    public function providerIds(bool $only_active = false): array
    {
        $rs = DBWrap::get_instance()->Execute(
            'select id from aixada_provider' . ($only_active ? ' where active = 1' : '') . ' order by id;'
        );
        $out = array();
        while ($row = $rs->fetch_assoc()) {
            $out[] = (int) $row['id'];
        }
        return $out;
    }

    /**
     * Number of Aixada providers with this NIF (compared without spaces,
     * dots and dashes, case-insensitive).
     */
    public function countProvidersWithNif(string $nif): int
    {
        $row = get_row_query(array(
            "select count(*) as n from aixada_provider
            where upper(replace(replace(replace(nif, ' ', ''), '-', ''), '.', '')) = :1q;",
            $nif
        ));
        return $row ? (int) $row['n'] : 0;
    }

    /* ---------------------------------------------------------------------
     * Aixada orders (read only)
     * ------------------------------------------------------------------- */

    /** Id of the order just created by finalize_order() for provider + date. */
    public function findLatestOrderId(int $provider_id, string $date_for_order): ?int
    {
        $row = get_row_query(array(
            "select max(id) as id from aixada_order
            where provider_id = :1 and date_for_order = :2q;",
            $provider_id,
            $date_for_order,
        ));

        return ($row && $row['id'] !== null) ? (int) $row['id'] : null;
    }

    /** @return array{id: string, provider_id: string, provider_name: string, date_for_order: string, revision_status: string}|null */
    public function getOrder(int $order_id): ?array
    {
        $row = get_row_query(array(
            "select o.id, o.provider_id, pv.name as provider_name,
                o.date_for_order, o.revision_status
            from aixada_order o
            join aixada_provider pv on pv.id = o.provider_id
            where o.id = :1;",
            $order_id,
        ));

        if (!$row) {
            return null;
        }

        return array(
            'id' => $row['id'],
            'provider_id' => $row['provider_id'],
            'provider_name' => $row['provider_name'],
            'date_for_order' => $row['date_for_order'],
            'revision_status' => $row['revision_status'],
        );
    }

    /**
     * Ordered items of an order, one row per UF and product.
     *
     * aixada_order_item.iva_percent / rev_tax_percent are not filled in at
     * order time, so the rates come from the product, exactly as
     * prepare_order_to_shop() does. unit_price is the net price (without VAT
     * and without rev tax) rounded to 2 decimals, with the same formula as
     * prepare_order_to_shop(). All numbers are returned as decimal strings.
     *
     * @return list<array<string, string|null>>
     */
    public function getOrderLines(int $order_id): array
    {
        $rs = DBWrap::get_instance()->Execute(
            "select
                oi.uf_id,
                p.id as product_id,
                p.name as product_name,
                p.custom_product_ref,
                cast(oi.quantity as decimal(10,4)) as qty,
                iva.percent as iva_percent,
                rev.rev_tax_percent as rev_tax_percent,
                round(oi.unit_price_stamp /
                    (1 + iva.percent/100) /
                    (1 + rev.rev_tax_percent/100), 2) as unit_price
            from aixada_order_item oi
            join aixada_product p on p.id = oi.product_id
            left join aixada_iva_type iva on iva.id = p.iva_percent_id
            left join aixada_rev_tax_type rev on rev.id = p.rev_tax_type_id
            where oi.order_id = :1 and oi.quantity > 0
            order by oi.uf_id, p.name, p.id;",
            $order_id
        );

        $out = array();
        while ($row = $rs->fetch_assoc()) {
            $out[] = $row;
        }

        return $out;
    }
}
