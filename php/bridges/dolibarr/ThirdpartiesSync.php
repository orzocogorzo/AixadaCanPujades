<?php

namespace Aixada\Bridge\Dolibarr;

use RuntimeException;

/**
 * Roadmap 8.1: keep every Aixada provider as a Dolibarr supplier third party
 * (one-way, Aixada -> Dolibarr).
 *
 * Mapping: aixada_dolibarr_map 'provider' <provider_id> -> thirdparty id.
 * Every third party we manage carries ref_ext = aixada-provider-<id>.
 *
 * Opers:
 *  - sync:  create or update the supplier (create, edit, (de)activation).
 *  - close: the provider was deleted in Aixada; the third party is never
 *           deleted (accounting history), only closed (status 0).
 *
 * Finding the third party, in this order (decide()):
 *  1. the mapping table;
 *  2. ref_ext;
 *  3. NIF (idprof1), only if the NIF is unique among Aixada providers and
 *     exactly one Dolibarr third party has it, without ref_ext and not linked
 *     to another provider;
 *  4. otherwise create it, unless an unlinked Dolibarr third party has the same
 *     name or an ambiguous NIF: then the job fails ("blocked") so a person
 *     links it by hand (sync_providers.php --link) instead of a duplicate
 *     being created.
 *
 * Fields: Aixada is the source of truth. On update, empty Aixada values are not
 * sent, so data typed in Dolibarr (e.g. a NIF) is not wiped.
 */
final class ThirdpartiesSync extends Sync
{
    public const MODULE = 'thirdparties';
    public const OPER_SYNC = 'sync';
    public const OPER_CLOSE = 'close';

    /** Spain in Dolibarr's country dictionary. */
    private const COUNTRY_ES = 4;

    /**
     * Optional local copy of all Dolibarr third parties (bulk runs), so that
     * decide() needs no API search per provider.
     *
     * @var array{by_ref_ext: array<string, list<array>>, by_nif: array<string, list<array>>, by_name: array<string, list<array>>}|null
     */
    private ?array $index = null;

    protected function handle(string $oper, int $aixada_id): void
    {
        if ($oper === self::OPER_SYNC) {
            $this->syncProvider($aixada_id);
        } elseif ($oper === self::OPER_CLOSE) {
            $this->closeProvider($aixada_id);
        } else {
            throw new RuntimeException("Unknown oper '{$oper}'");
        }
    }

    public static function refExt(int $provider_id): string
    {
        return "aixada-provider-{$provider_id}";
    }

    /* ---------------------------------------------------------------------
     * Operations
     * ------------------------------------------------------------------- */

    /**
     * Create or update the supplier of an Aixada provider.
     *
     * @param bool $allow_same_name Create even if an unlinked Dolibarr third
     *                              party has the same name (after a person
     *                              checked it is a different one).
     * @return int Dolibarr third party id
     */
    public function syncProvider(int $provider_id, bool $allow_same_name = false): int
    {
        $provider = $this->store->getProvider($provider_id);
        if ($provider === null) {
            // Deleted in Aixada before we got to it.
            $this->closeProvider($provider_id);
            return 0;
        }

        $decision = $this->decide($provider, $allow_same_name);

        switch ($decision['action']) {
            case 'blocked':
                throw new RuntimeException($decision['reason']);

            case 'create':
                $payload = self::fields($provider, true);
                $id = (int) $this->client->addThirdparty($payload);
                if ($id <= 0) {
                    throw new RuntimeException("Dolibarr returned no id when creating the supplier of provider {$provider_id}");
                }
                $this->store->setMap('provider', (string) $provider_id, $id);
                $this->remember(array('id' => $id, 'name' => $payload['name'], 'ref_ext' => $payload['ref_ext'], 'idprof1' => $payload['idprof1'] ?? ''));
                $this->check($provider_id, $id, $this->client->getThirdparty($id), $payload);
                return $id;

            default: // update, link
                $id = (int) $decision['dolibarr_id'];
                $this->store->setMap('provider', (string) $provider_id, $id);
                $payload = self::fields($provider, false);
                $this->check($provider_id, $id, $this->client->updateThirdparty($id, $payload), $payload);
                return $id;
        }
    }

    /** The provider was deleted in Aixada: close its supplier, keep the mapping. */
    public function closeProvider(int $provider_id): void
    {
        $id = $this->store->getMap('provider', (string) $provider_id);
        if ($id === null) {
            return; // Never synced: nothing to close.
        }
        $res = $this->client->updateThirdparty($id, array('status' => 0));
        if (!is_array($res) || (int) ($res['status'] ?? -1) !== 0) {
            throw new RuntimeException("could not close third party {$id} of deleted provider {$provider_id}");
        }
    }

    /**
     * Link a provider to an existing Dolibarr third party chosen by a person.
     * Refuses if the third party is linked to another provider.
     */
    public function link(int $provider_id, int $dolibarr_id): void
    {
        $tp = $this->fetchOrNull('getThirdparty', $dolibarr_id);
        if ($tp === null) {
            throw new RuntimeException("Dolibarr third party {$dolibarr_id} not found");
        }
        $other = $this->store->getAixadaId('provider', $dolibarr_id);
        if ($other !== null && $other !== (string) $provider_id) {
            throw new RuntimeException("Dolibarr third party {$dolibarr_id} is already linked to provider {$other}");
        }
        $ref = (string) ($tp['ref_ext'] ?? '');
        if ($ref !== '' && $ref !== self::refExt($provider_id)) {
            throw new RuntimeException("Dolibarr third party {$dolibarr_id} has ref_ext '{$ref}'");
        }
        $this->store->setMap('provider', (string) $provider_id, $dolibarr_id);
    }

    /* ---------------------------------------------------------------------
     * Decision (no writes)
     * ------------------------------------------------------------------- */

    /**
     * What sync would do for this provider, without writing anything.
     *
     * @param array<string, string|null> $provider Store::getProvider()
     * @return array{action: string, dolibarr_id: int|null, reason: string}
     *         action: update | link | create | blocked
     */
    public function decide(array $provider, bool $allow_same_name = false): array
    {
        $provider_id = (int) $provider['id'];

        $mapped = $this->store->getMap('provider', (string) $provider_id);
        if ($mapped !== null) {
            return array('action' => 'update', 'dolibarr_id' => $mapped, 'reason' => 'mapped');
        }

        $by_ref = $this->candidates('ref_ext', self::refExt($provider_id));
        if (count($by_ref) > 1) {
            return self::blocked('more than one Dolibarr third party has ref_ext ' . self::refExt($provider_id) . ': ' . self::ids($by_ref));
        }
        if ($by_ref) {
            return array('action' => 'link', 'dolibarr_id' => (int) $by_ref[0]['id'], 'reason' => 'ref_ext');
        }

        $nif = self::normalizeNif($provider['nif']);
        if ($nif !== '') {
            $by_nif = $this->candidates('nif', $nif);
            if ($by_nif) {
                $free = array_values(array_filter($by_nif, fn($tp) => $this->isFree($tp)));
                if (count($by_nif) === 1 && count($free) === 1 && $this->store->countProvidersWithNif($nif) === 1) {
                    return array('action' => 'link', 'dolibarr_id' => (int) $free[0]['id'], 'reason' => 'NIF ' . $nif);
                }
                return self::blocked("NIF {$nif} matches Dolibarr third party " . self::ids($by_nif)
                    . ' but not uniquely (or it is shared by several Aixada providers, or already linked); link it by hand');
            }
        }

        if (!$allow_same_name) {
            $same = array_values(array_filter(
                $this->candidates('name', self::normalizeName($provider['name'])),
                fn($tp) => $this->isFree($tp)
            ));
            if ($same) {
                return self::blocked('Dolibarr third party ' . self::ids($same) . " has the same name '"
                    . self::cleanText($provider['name']) . "'; link it by hand, or create a new one if it is a different supplier");
            }
        }

        return array('action' => 'create', 'dolibarr_id' => null, 'reason' => 'no match');
    }

    /**
     * Load all Dolibarr third parties once (bulk runs). Afterwards decide()
     * uses this copy instead of searching the API for each provider.
     */
    public function preloadThirdparties(): int
    {
        $all = $this->listOrEmpty('getThirdparties', array(
            'limit' => 10000,
            'properties' => 'id,name,name_alias,ref_ext,idprof1,fournisseur,client,status',
        ));
        $this->index = array('by_ref_ext' => array(), 'by_nif' => array(), 'by_name' => array());
        foreach ($all as $tp) {
            $this->remember($tp);
        }
        return count($all);
    }

    /** @return list<array> Dolibarr third parties matching $value by $kind. */
    private function candidates(string $kind, string $value): array
    {
        if ($value === '') {
            return array();
        }
        if ($this->index !== null) {
            return $this->index['by_' . $kind][$value] ?? array();
        }

        switch ($kind) {
            case 'ref_ext':
                $filter = "(t.ref_ext:=:'{$value}')";
                break;
            case 'nif':
                $filter = "(t.siren:=:'{$value}')"; // normalizeNif() keeps [A-Z0-9] only
                break;
            default: // name: letters and digits kept, any run of other characters -> '%'
                // (so 'la rural' also finds 'La  Rural' or 'La-Rural'; re-checked below)
                $pattern = preg_replace('/[^\p{L}\p{N}]+/u', '%', $value);
                $filter = "(t.nom:like:'{$pattern}')";
        }
        $found = $this->listOrEmpty('getThirdparties', array(
            'sqlfilters' => $filter,
            'limit' => 20,
            'properties' => 'id,name,name_alias,ref_ext,idprof1,fournisseur,client,status',
        ));

        // The API filter is broader than our comparison: re-check locally.
        return array_values(array_filter($found, function ($tp) use ($kind, $value) {
            if ($kind === 'ref_ext') {
                return (string) ($tp['ref_ext'] ?? '') === $value;
            }
            if ($kind === 'nif') {
                return self::normalizeNif($tp['idprof1'] ?? '') === $value;
            }
            return self::normalizeName($tp['name'] ?? '') === $value;
        }));
    }

    /** Add a third party to the preloaded index (no-op without index). */
    private function remember(array $tp): void
    {
        if ($this->index === null) {
            return;
        }
        $ref = (string) ($tp['ref_ext'] ?? '');
        if ($ref !== '') {
            $this->index['by_ref_ext'][$ref][] = $tp;
        }
        $nif = self::normalizeNif($tp['idprof1'] ?? '');
        if ($nif !== '') {
            $this->index['by_nif'][$nif][] = $tp;
        }
        $name = self::normalizeName($tp['name'] ?? '');
        if ($name !== '') {
            $this->index['by_name'][$name][] = $tp;
        }
    }

    /** Not managed by the bridge yet: no ref_ext and not linked to a provider. */
    private function isFree(array $tp): bool
    {
        return (string) ($tp['ref_ext'] ?? '') === ''
            && $this->store->getAixadaId('provider', (int) $tp['id']) === null;
    }

    private static function blocked(string $reason): array
    {
        return array('action' => 'blocked', 'dolibarr_id' => null, 'reason' => $reason);
    }

    private static function ids(array $tps): string
    {
        return implode(', ', array_map(fn($tp) => (string) $tp['id'], $tps));
    }

    /* ---------------------------------------------------------------------
     * Mapping (pure, unit tested)
     * ------------------------------------------------------------------- */

    /**
     * Dolibarr third party fields for an Aixada provider.
     *
     * @param array<string, string|null> $provider Store::getProvider()
     * @param bool $create Also the fields only set on creation; on update,
     *                     empty values are left out.
     */
    /**
     * Fingerprint of the synced fields of each provider: id => hash.
     *
     * @param array<int, array<string, mixed>> $providers as Store::getProviders()
     * @return array<int, string>
     */
    public static function snapshot(array $providers): array
    {
        $out = array();
        foreach ($providers as $id => $p) {
            $out[(int) $id] = md5(json_encode(array(
                self::cleanText($p['name'] ?? null), self::cleanText($p['nif'] ?? null),
                self::cleanText($p['address'] ?? null), self::cleanText($p['zip'] ?? null),
                self::cleanText($p['city'] ?? null), self::cleanText($p['phone1'] ?? null),
                self::cleanText($p['email'] ?? null), self::cleanText($p['web'] ?? null),
                (int) ($p['active'] ?? 0),
            )));
        }
        return $out;
    }

    /**
     * Providers that are new or whose synced fields changed between two snapshots.
     *
     * @param array<int, string> $before
     * @param array<int, string> $after
     * @return list<int>
     */
    public static function changedProviders(array $before, array $after): array
    {
        $out = array();
        foreach ($after as $id => $hash) {
            if (!isset($before[$id]) || $before[$id] !== $hash) {
                $out[] = (int) $id;
            }
        }
        sort($out);
        return $out;
    }

    public static function fields(array $provider, bool $create): array
    {
        $provider_id = (int) $provider['id'];
        $fields = array(
            'name' => self::cleanText($provider['name']),
            'fournisseur' => 1,
            'status' => ((int) $provider['active']) === 1 ? 1 : 0,
            'ref_ext' => self::refExt($provider_id),
            'idprof1' => self::cleanText($provider['nif']),
            'address' => self::cleanText($provider['address']),
            'zip' => self::cleanText($provider['zip']),
            'town' => self::cleanText($provider['city']),
            'phone' => self::cleanText($provider['phone1']),
            'email' => self::cleanText($provider['email']),
            'url' => self::cleanText($provider['web']),
        );

        if ($fields['name'] === '') {
            throw new RuntimeException("provider {$provider_id} has no name");
        }

        if ($create) {
            $fields['client'] = 0;
            $fields['code_fournisseur'] = -1; // Dolibarr generates the code
            $fields['country_id'] = self::COUNTRY_ES;
            $fields['note_private'] = "Created by the Aixada-Dolibarr bridge from Aixada provider {$provider_id}.";
            return $fields;
        }

        return array_filter($fields, fn($v) => $v !== '');
    }

    /** "b-59.915 249" -> "B59915249"; only letters and digits are kept. */
    public static function normalizeNif(?string $nif): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $nif));
    }

    /** Lowercase, no accents, single spaces: "  Can  Calopà " -> "can calopa". */
    public static function normalizeName(?string $name): string
    {
        $name = mb_strtolower(self::cleanText($name), 'UTF-8');
        if (class_exists('Normalizer')) {
            $name = (string) preg_replace('/\p{Mn}/u', '', (string) \Normalizer::normalize($name, \Normalizer::FORM_D));
        } else { // no intl extension: common Catalan/Spanish/French letters
            $name = strtr($name, array(
                'à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
                'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o',
                'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n', 'ŀ' => 'l',
            ));
        }
        return $name;
    }

    /** Dolibarr must have stored what we sent (name, ref_ext, status). */
    private function check(int $provider_id, int $id, $tp, array $payload): void
    {
        if (!is_array($tp)) {
            throw new RuntimeException("could not read back third party {$id}");
        }
        foreach (array('name', 'ref_ext', 'status') as $k) {
            if (array_key_exists($k, $payload) && (string) ($tp[$k] ?? '') !== (string) $payload[$k]) {
                throw new RuntimeException("third party {$id} of provider {$provider_id}: {$k} is '"
                    . ($tp[$k] ?? '') . "', expected '{$payload[$k]}'");
            }
        }
    }
}
