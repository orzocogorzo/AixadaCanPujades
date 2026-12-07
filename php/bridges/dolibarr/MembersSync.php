<?php

namespace Aixada\Bridge\Dolibarr;

use RuntimeException;

/**
 * Roadmap 8.2: keep every Aixada UF (household, cvNN) as a Dolibarr customer
 * third party plus a Dolibarr member (one-way, Aixada -> Dolibarr).
 *
 * One UF = one third party + one member, filled from the UF's "main member":
 * its oldest active Aixada member (lowest id). Other members of the UF are not
 * sent.
 *
 * Mapping (aixada_dolibarr_map, all keyed by uf_id):
 *  - 'uf'     -> third party (customer, name_alias = UF name, ref_ext aixada-uf-<id>)
 *  - 'member' -> member (type from config, natural person, linked to the third party)
 *  - 'user'   -> the Dolibarr user linked to that member, if someone created one.
 *    The bridge never creates users: the Dolibarr 24 API can only create
 *    internal users (it does not set fk_soc) and gives them the default rights.
 *    Create them from the member card ("Create Dolibarr user"); the next sync
 *    records the link, and Dolibarr copies the member's data to the user.
 *
 * A UF is "active" when it is active in Aixada and has an active member.
 * An inactive UF gets its third party closed (status 0) and its member
 * resiliated (statut 0); nothing is deleted and the mappings are kept. A UF
 * that was never synced and is inactive is left alone.
 *
 * Finding the third party (decide()): mapping, ref_ext, then a single customer
 * with name_alias = UF name; a free third party with the same name as the main
 * member blocks the job (link it by hand with sync_ufs.php --link), otherwise
 * it is created. The member: mapping, ref_ext, then the member linked to that
 * third party (fk_soc).
 *
 * Dolibarr quirks handled here:
 *  - PUT members/{id} copies address, zip, town, email, phone and country to
 *    the linked third party and user. So the member is written first and the
 *    third party last, and country_id is always sent to both.
 *  - A new member is a draft; it is validated with PUT statut=1. Status changes
 *    (validate/resiliate) are only sent when they change something.
 *  - Bank accounts: GET thirdparties/{id}/bankaccounts answers 404 when there
 *    are none. The IBAN is never logged nor put in an error message.
 */
final class MembersSync extends Sync
{
    public const MODULE = 'members';
    public const OPER_SYNC = 'sync';

    /** Spain in Dolibarr's country dictionary. */
    private const COUNTRY_ES = 4;
    /** Default member type: "Consumidora" (natural persons). */
    private const DEFAULT_TYPE = 2;
    /** Aixada's own system UF ("Admin"). */
    private const DEFAULT_EXCLUDED = array(1);
    /** Label of the bank account the bridge manages on each third party. */
    public const BANK_LABEL = 'Aixada';

    /** @var array<string, array<int|string, list<array>>>|null third parties by ref_ext/alias/name, when preloaded */
    private ?array $index = null;
    /** @var array<string, array<int|string, list<array>>>|null members by ref_ext/socid, when preloaded */
    private ?array $members_index = null;

    protected function handle(string $oper, int $aixada_id): void
    {
        if ($oper !== self::OPER_SYNC) {
            throw new RuntimeException("unknown members oper '{$oper}'");
        }
        $this->syncUf($aixada_id);
    }

    public static function refExt(int $uf_id): string
    {
        return 'aixada-uf-' . $uf_id;
    }

    public function excluded(int $uf_id): bool
    {
        $ids = $this->options['exclude_ufs'] ?? self::DEFAULT_EXCLUDED;
        return in_array($uf_id, array_map('intval', (array) $ids), true);
    }

    private function memberType(): int
    {
        $type = (int) ($this->options['type'] ?? 0);
        return $type > 0 ? $type : self::DEFAULT_TYPE;
    }

    public static function isActive(array $uf): bool
    {
        return (int) $uf['active'] === 1 && !empty($uf['member_id']);
    }

    /**
     * Create or update the third party, member and bank account of a UF, or
     * close them when the UF is no longer active.
     *
     * @return array{thirdparty: int|null, member: int|null, user: int|null}
     */
    public function syncUf(int $uf_id, bool $allow_same_name = false): array
    {
        $none = array('thirdparty' => null, 'member' => null, 'user' => null);
        if ($this->excluded($uf_id)) {
            return $none;
        }

        $uf = $this->store->getUf($uf_id);
        $active = $uf !== null && self::isActive($uf);

        if (!$active) {
            $this->closeUf($uf_id);
            return array(
                'thirdparty' => $this->store->getMap('uf', (string) $uf_id),
                'member' => $this->store->getMap('member', (string) $uf_id),
                'user' => $this->store->getMap('user', (string) $uf_id),
            );
        }

        // 1. Third party: find or create (its fields are written again at the end).
        $decision = $this->decide($uf, $allow_same_name);
        switch ($decision['action']) {
            case 'blocked':
                throw new RuntimeException($decision['reason']);
            case 'create':
                $payload = self::thirdpartyFields($uf, true);
                $tp_id = (int) $this->client->addThirdparty($payload);
                if ($tp_id <= 0) {
                    throw new RuntimeException("Dolibarr returned no id when creating the third party of UF {$uf_id}");
                }
                $this->store->setMap('uf', (string) $uf_id, $tp_id);
                $this->remember(array('id' => $tp_id, 'name' => $payload['name'],
                    'name_alias' => $payload['name_alias'], 'ref_ext' => $payload['ref_ext'], 'client' => 1));
                break;
            default: // update, link
                $tp_id = (int) $decision['dolibarr_id'];
                $this->store->setMap('uf', (string) $uf_id, $tp_id);
        }

        // 2. Member, written before the third party (it overwrites some of its fields).
        $member = $this->ensureMember($uf, $tp_id);

        // 3. User: only link the one someone created in Dolibarr.
        $user_id = (int) ($member['user_id'] ?? 0);
        if ($user_id > 0) {
            $this->store->setMap('user', (string) $uf_id, $user_id);
        }

        // 4. Third party fields, last.
        $payload = self::thirdpartyFields($uf, false);
        $this->checkThirdparty($uf_id, $tp_id, $this->client->updateThirdparty($tp_id, $payload), $payload);

        // 5. Bank account (only when Aixada has one).
        $this->ensureBankAccount($uf, $tp_id);

        return array('thirdparty' => $tp_id, 'member' => (int) $member['id'], 'user' => $user_id ?: null);
    }

    /** Close the third party and resiliate the member of an inactive UF. */
    public function closeUf(int $uf_id): void
    {
        $member_id = $this->store->getMap('member', (string) $uf_id);
        if ($member_id !== null) {
            $member = $this->fetchOrNull('getMember', $member_id);
            if ($member !== null && (int) ($member['statut'] ?? 0) !== 0) {
                $res = $this->client->updateMember($member_id, array('statut' => 0));
                if (!is_array($res) || (int) ($res['statut'] ?? -1) !== 0) {
                    throw new RuntimeException("could not resiliate member {$member_id} of UF {$uf_id}");
                }
            }
        }

        $tp_id = $this->store->getMap('uf', (string) $uf_id);
        if ($tp_id !== null) {
            $res = $this->client->updateThirdparty($tp_id, array('status' => 0));
            if (!is_array($res) || (int) ($res['status'] ?? -1) !== 0) {
                throw new RuntimeException("could not close third party {$tp_id} of UF {$uf_id}");
            }
        }
    }

    /** Link a UF to an existing Dolibarr third party by hand (sync_ufs.php --link). */
    public function link(int $uf_id, int $dolibarr_id): void
    {
        $tp = $this->fetchOrNull('getThirdparty', $dolibarr_id);
        if ($tp === null) {
            throw new RuntimeException("Dolibarr third party {$dolibarr_id} not found");
        }
        $this->assertFree($uf_id, $dolibarr_id, $tp);
        $this->store->setMap('uf', (string) $uf_id, $dolibarr_id);
    }

    /**
     * How to find the UF's third party, without changing anything.
     *
     * @return array{action: string, dolibarr_id: int|null, reason: string}
     */
    public function decide(array $uf, bool $allow_same_name = false): array
    {
        $uf_id = (int) $uf['id'];

        $mapped = $this->store->getMap('uf', (string) $uf_id);
        if ($mapped !== null) {
            return array('action' => 'update', 'dolibarr_id' => $mapped, 'reason' => 'mapped');
        }

        $by_ref = $this->candidates('ref_ext', self::refExt($uf_id));
        if (count($by_ref) > 1) {
            return self::blocked('more than one Dolibarr third party has ref_ext ' . self::refExt($uf_id) . ': ' . self::ids($by_ref));
        }
        if ($by_ref) {
            return array('action' => 'link', 'dolibarr_id' => (int) $by_ref[0]['id'], 'reason' => 'ref_ext');
        }

        $alias = self::cleanText($uf['name']);
        $by_alias = array_values(array_filter($this->candidates('alias', $alias), fn($tp) => (int) ($tp['client'] ?? 0) > 0));
        if ($by_alias) {
            $free = array_values(array_filter($by_alias, fn($tp) => $this->isFree($tp)));
            if (count($by_alias) === 1 && count($free) === 1) {
                return array('action' => 'link', 'dolibarr_id' => (int) $free[0]['id'], 'reason' => "name_alias {$alias}");
            }
            return self::blocked("customer third parties " . self::ids($by_alias) . " have name_alias '{$alias}' "
                . 'but not uniquely (or already linked); link it by hand');
        }

        if (!$allow_same_name) {
            $same = array_values(array_filter(
                $this->candidates('name', ThirdpartiesSync::normalizeName($uf['member_name'])),
                fn($tp) => $this->isFree($tp)
            ));
            if ($same) {
                return self::blocked('Dolibarr third party ' . self::ids($same) . " has the same name as the main member of UF {$uf_id}; "
                    . 'link it by hand, or create a new one if it is a different person');
            }
        }

        return array('action' => 'create', 'dolibarr_id' => null, 'reason' => 'no match');
    }

    /** Load every third party once (sync_ufs.php), so decide() makes no API calls. */
    public function preloadThirdparties(): int
    {
        $all = $this->listOrEmpty('getThirdparties', array(
            'limit' => 10000,
            'properties' => 'id,name,name_alias,ref_ext,fournisseur,client,status',
        ));
        $this->index = array('by_ref_ext' => array(), 'by_alias' => array(), 'by_name' => array());
        foreach ($all as $tp) {
            $this->remember($tp);
        }
        return count($all);
    }

    /* ---------------------------------------------------------------- member */

    /**
     * Find or create the UF's member, write its fields and status.
     *
     * @return array the member as Dolibarr returns it after the update
     */
    private function ensureMember(array $uf, int $tp_id): array
    {
        $uf_id = (int) $uf['id'];
        $member = null;

        $member_id = $this->store->getMap('member', (string) $uf_id);
        if ($member_id !== null) {
            $member = $this->fetchOrNull('getMember', $member_id);
            if ($member === null) {
                throw new RuntimeException("Dolibarr member {$member_id} of UF {$uf_id} no longer exists; fix the mapping by hand");
            }
        } else {
            $member = $this->findMember($uf_id, $tp_id);
        }

        if ($member === null) {
            $payload = self::memberFields($uf, $tp_id, $this->memberType(), null);
            $member_id = (int) $this->client->addMember($payload);
            if ($member_id <= 0) {
                throw new RuntimeException("Dolibarr returned no id when creating the member of UF {$uf_id}");
            }
            $this->store->setMap('member', (string) $uf_id, $member_id);
            $res = $this->client->updateMember($member_id, array('statut' => 1)); // validate the draft
            $this->checkMember($uf_id, $member_id, $res, $payload + array('statut' => 1));
            return $res;
        }

        $member_id = (int) $member['id'];
        $this->store->setMap('member', (string) $uf_id, $member_id);
        $payload = self::memberFields($uf, $tp_id, $this->memberType(), $member);
        if ((int) ($member['statut'] ?? 0) !== 1) {
            $payload['statut'] = 1; // reactivated UF, or a draft
        }
        $res = $this->client->updateMember($member_id, $payload);
        $this->checkMember($uf_id, $member_id, $res, $payload);
        return $res;
    }

    /** Unmapped UF: its member by ref_ext, else the one linked to its third party. */
    private function findMember(int $uf_id, int $tp_id): ?array
    {
        $m = $this->matchMember($uf_id, $tp_id);
        // The list does not carry every field (user_id): read the member.
        return $m === null ? null : $this->fetchOrNull('getMember', (int) $m['id']);
    }

    /**
     * The existing Dolibarr member of an unmapped UF, as the list returns it,
     * or null. Throws when the match is ambiguous or taken.
     */
    public function matchMember(int $uf_id, ?int $tp_id): ?array
    {
        $searches = array('ref_ext' => self::refExt($uf_id));
        if ($tp_id !== null) {
            $searches['soc'] = (string) $tp_id;
        }
        foreach ($searches as $kind => $value) {
            if ($this->members_index !== null) {
                $found = $this->members_index[$kind][$value] ?? array();
            } else {
                $filter = $kind === 'ref_ext' ? "(t.ref_ext:=:'{$value}')" : '(t.fk_soc:=:' . (int) $value . ')';
                $found = $this->listOrEmpty('getMembers', array('sqlfilters' => $filter, 'limit' => 5));
            }
            if (count($found) > 1) {
                throw new RuntimeException("UF {$uf_id}: more than one Dolibarr member matches {$kind} {$value}: " . self::ids($found) . '; link it by hand');
            }
            if ($found) {
                $m = $found[0];
                $other = $this->store->getAixadaId('member', (int) $m['id']);
                if ($other !== null && $other !== (string) $uf_id) {
                    throw new RuntimeException("Dolibarr member {$m['id']} is already linked to UF {$other}");
                }
                $ref = (string) ($m['ref_ext'] ?? '');
                if ($ref !== '' && $ref !== self::refExt($uf_id)) {
                    throw new RuntimeException("Dolibarr member {$m['id']} has ref_ext '{$ref}'");
                }
                return $m;
            }
        }
        return null;
    }

    /** Load every member once (sync_ufs.php dry run). */
    public function preloadMembers(): int
    {
        $all = $this->listOrEmpty('getMembers', array('limit' => 10000));
        $this->members_index = array('ref_ext' => array(), 'soc' => array());
        foreach ($all as $m) {
            $ref = (string) ($m['ref_ext'] ?? '');
            if ($ref !== '') {
                $this->members_index['ref_ext'][$ref][] = $m;
            }
            $soc = (int) ($m['socid'] ?? $m['fk_soc'] ?? 0);
            if ($soc > 0) {
                $this->members_index['soc'][(string) $soc][] = $m;
            }
        }
        return count($all);
    }

    /* ---------------------------------------------------------- bank account */

    private function ensureBankAccount(array $uf, int $tp_id): void
    {
        $raw = self::cleanText($uf['bank_account'] ?? '');
        if ($raw === '') {
            return; // never delete what is in Dolibarr
        }
        $iban = self::normalizeIban($raw);
        if (!self::validIban($iban)) {
            // Do not put the account number in the message.
            throw new RuntimeException("UF {$uf['id']}: the bank account of member {$uf['member_id']} is not a valid IBAN; not sent to Dolibarr");
        }

        $accounts = $this->listOrEmpty('getThirdpartyBankAccounts', array('id' => $tp_id));
        $ours = null;
        foreach ($accounts as $a) {
            if (self::normalizeIban($a['iban'] ?? '') === $iban) {
                return; // already there (ours or typed by hand)
            }
            if ((string) ($a['label'] ?? '') === self::BANK_LABEL) {
                $ours = $a;
            }
        }

        $payload = array(
            'label' => self::BANK_LABEL,
            'iban' => $iban,
            'bank' => self::cleanText($uf['bank_name'] ?? ''),
            'proprio' => mb_substr(self::cleanText($uf['member_name']), 0, 60),
        );
        if ($ours !== null) {
            $this->client->updateThirdpartyBankAccount($tp_id, (int) $ours['id'], $payload);
        } else {
            $payload['default_rib'] = $accounts ? 0 : 1;
            $this->client->addThirdpartyBankAccount($tp_id, $payload);
        }
    }

    public static function normalizeIban(?string $iban): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $iban));
    }

    /** ISO 13616 check (mod 97), on a normalised IBAN. */
    public static function validIban(string $iban): bool
    {
        if (!preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/', $iban)) {
            return false;
        }
        if (substr($iban, 0, 2) === 'ES' && strlen($iban) !== 24) {
            return false;
        }
        $digits = '';
        foreach (str_split(substr($iban, 4) . substr($iban, 0, 4)) as $c) {
            $digits .= ctype_alpha($c) ? (string) (ord($c) - 55) : $c;
        }
        $mod = 0;
        foreach (str_split($digits, 7) as $chunk) {
            $mod = ((int) ($mod . $chunk)) % 97; // at most 9 digits: fits in an int
        }
        return $mod === 1;
    }

    /* ---------------------------------------------------------------- fields */

    /**
     * Third party fields. On update, empty Aixada values are not sent (data
     * typed in Dolibarr is kept).
     */
    public static function thirdpartyFields(array $uf, bool $create): array
    {
        $uf_id = (int) $uf['id'];
        $fields = array(
            'name' => self::cleanText($uf['member_name']),
            'name_alias' => self::cleanText($uf['name']),
            'client' => 1,
            'status' => self::isActive($uf) ? 1 : 0,
            'ref_ext' => self::refExt($uf_id),
            'idprof1' => self::cleanText($uf['nif']),
            'address' => self::cleanText($uf['address']),
            'zip' => self::cleanText($uf['zip']),
            'town' => self::cleanText($uf['city']),
            'phone' => self::cleanText($uf['phone1']),
            'email' => self::cleanText($uf['email']),
            'country_id' => self::COUNTRY_ES,
        );
        if ($fields['name'] === '') {
            throw new RuntimeException("UF {$uf_id} has no member name");
        }
        if ($create) {
            $fields['fournisseur'] = 0;
            $fields['code_client'] = -1; // Dolibarr generates the code
            $fields['note_private'] = "Created by the Aixada-Dolibarr bridge from Aixada UF {$uf_id}.";
            return $fields;
        }
        return array_filter($fields, fn($v) => $v !== '');
    }

    /**
     * Member fields. $current is the Dolibarr member (null to create one):
     * names are only sent when they differ, so a first/last name split fixed in
     * Dolibarr is kept.
     */
    public static function memberFields(array $uf, int $tp_id, int $type, ?array $current): array
    {
        $uf_id = (int) $uf['id'];
        $name = self::cleanText($uf['member_name']);
        if ($name === '') {
            throw new RuntimeException("UF {$uf_id} has no member name");
        }
        $fields = array(
            'socid' => $tp_id,
            'ref_ext' => self::refExt($uf_id),
            'email' => self::cleanText($uf['email']),
            'address' => self::cleanText($uf['address']),
            'zip' => self::cleanText($uf['zip']),
            'town' => self::cleanText($uf['city']),
            'phone_mobile' => self::cleanText($uf['phone1']),
            'phone_perso' => self::cleanText($uf['phone2']),
            'country_id' => self::COUNTRY_ES,
        );

        $current_name = $current === null ? null
            : self::cleanText(($current['firstname'] ?? '') . ' ' . ($current['lastname'] ?? ''));
        if ($current_name === null
            || ThirdpartiesSync::normalizeName($current_name) !== ThirdpartiesSync::normalizeName($name)) {
            [$fields['firstname'], $fields['lastname']] = self::splitName($name);
        }

        if ($current === null) {
            $fields['typeid'] = $type;
            $fields['morphy'] = 'phy';
            $fields['note_private'] = "Created by the Aixada-Dolibarr bridge from Aixada UF {$uf_id}.";
            return $fields;
        }
        return array_filter($fields, fn($v) => $v !== '');
    }

    /** Aixada has one name field: first word -> firstname, the rest -> lastname. */
    public static function splitName(string $name): array
    {
        $parts = explode(' ', self::cleanText($name), 2);
        return count($parts) === 2 ? array($parts[0], $parts[1]) : array('', $parts[0]);
    }

    /**
     * Fingerprint of what we send for each UF: uf_id => hash. Used by the hooks
     * to see which UFs an Aixada operation changed.
     *
     * @param array<int, array<string, mixed>> $ufs as Store::getUfs()
     * @return array<int, string>
     */
    public static function snapshot(array $ufs): array
    {
        $out = array();
        foreach ($ufs as $id => $uf) {
            $values = array((int) ($uf['active'] ?? 0), (int) ($uf['member_id'] ?? 0));
            foreach (array('name', 'member_name', 'nif', 'address', 'zip', 'city', 'phone1', 'phone2', 'email', 'bank_name', 'bank_account') as $k) {
                $values[] = self::cleanText($uf[$k] ?? null);
            }
            $out[(int) $id] = md5(json_encode($values));
        }
        return $out;
    }

    /**
     * UFs that are new, changed, or gone between two snapshots.
     *
     * @return list<int>
     */
    public static function changedUfs(array $before, array $after): array
    {
        $out = array();
        foreach ($after as $id => $hash) {
            if (!isset($before[$id]) || $before[$id] !== $hash) {
                $out[] = (int) $id;
            }
        }
        foreach (array_keys($before) as $id) {
            if (!isset($after[$id])) {
                $out[] = (int) $id;
            }
        }
        sort($out);
        return $out;
    }

    /* --------------------------------------------------------------- helpers */

    private function candidates(string $kind, string $value): array
    {
        if ($value === '') {
            return array();
        }
        if ($this->index !== null) {
            $key = $kind === 'alias' ? mb_strtolower($value) : $value;
            return $this->index['by_' . $kind][$key] ?? array();
        }

        switch ($kind) {
            case 'ref_ext':
                $filter = "(t.ref_ext:=:'{$value}')";
                break;
            case 'alias':
                $filter = "(t.name_alias:like:'" . preg_replace('/[^\p{L}\p{N}]+/u', '%', $value) . "')";
                break;
            default: // name
                $filter = "(t.nom:like:'" . preg_replace('/[^\p{L}\p{N}]+/u', '%', $value) . "')";
        }
        $found = $this->listOrEmpty('getThirdparties', array(
            'sqlfilters' => $filter,
            'limit' => 20,
            'properties' => 'id,name,name_alias,ref_ext,fournisseur,client,status',
        ));

        return array_values(array_filter($found, function ($tp) use ($kind, $value) {
            if ($kind === 'ref_ext') {
                return (string) ($tp['ref_ext'] ?? '') === $value;
            }
            if ($kind === 'alias') {
                return mb_strtolower(self::cleanText($tp['name_alias'] ?? '')) === mb_strtolower($value);
            }
            return ThirdpartiesSync::normalizeName($tp['name'] ?? '') === $value;
        }));
    }

    private function remember(array $tp): void
    {
        if ($this->index === null) {
            return;
        }
        $ref = (string) ($tp['ref_ext'] ?? '');
        if ($ref !== '') {
            $this->index['by_ref_ext'][$ref][] = $tp;
        }
        $alias = mb_strtolower(self::cleanText($tp['name_alias'] ?? ''));
        if ($alias !== '') {
            $this->index['by_alias'][$alias][] = $tp;
        }
        $name = ThirdpartiesSync::normalizeName($tp['name'] ?? '');
        if ($name !== '') {
            $this->index['by_name'][$name][] = $tp;
        }
    }

    /** Not managed by the bridge yet: no ref_ext, not mapped to a UF or provider. */
    private function isFree(array $tp): bool
    {
        $id = (int) $tp['id'];
        return (string) ($tp['ref_ext'] ?? '') === ''
            && $this->store->getAixadaId('uf', $id) === null
            && $this->store->getAixadaId('provider', $id) === null;
    }

    private function assertFree(int $uf_id, int $id, array $tp): void
    {
        $other = $this->store->getAixadaId('uf', $id);
        if ($other !== null && $other !== (string) $uf_id) {
            throw new RuntimeException("Dolibarr third party {$id} is already linked to UF {$other}");
        }
        if ($this->store->getAixadaId('provider', $id) !== null) {
            throw new RuntimeException("Dolibarr third party {$id} is linked to a provider");
        }
        $ref = (string) ($tp['ref_ext'] ?? '');
        if ($ref !== '' && $ref !== self::refExt($uf_id)) {
            throw new RuntimeException("Dolibarr third party {$id} has ref_ext '{$ref}'");
        }
    }

    private static function blocked(string $reason): array
    {
        return array('action' => 'blocked', 'dolibarr_id' => null, 'reason' => $reason);
    }

    private static function ids(array $list): string
    {
        return implode(', ', array_map(fn($x) => (string) $x['id'], $list));
    }

    private function checkThirdparty(int $uf_id, int $id, $tp, array $payload): void
    {
        if (!is_array($tp)) {
            throw new RuntimeException("could not read back third party {$id}");
        }
        foreach (array('name', 'name_alias', 'ref_ext', 'status') as $k) {
            if (array_key_exists($k, $payload) && (string) ($tp[$k] ?? '') !== (string) $payload[$k]) {
                throw new RuntimeException("third party {$id} of UF {$uf_id}: {$k} is '" . ($tp[$k] ?? '') . "', expected '{$payload[$k]}'");
            }
        }
    }

    private function checkMember(int $uf_id, int $id, $m, array $payload): void
    {
        if (!is_array($m)) {
            throw new RuntimeException("could not read back member {$id}");
        }
        foreach (array('socid', 'ref_ext', 'statut', 'firstname', 'lastname') as $k) {
            if (array_key_exists($k, $payload) && (string) ($m[$k] ?? '') !== (string) $payload[$k]) {
                throw new RuntimeException("member {$id} of UF {$uf_id}: {$k} is '" . ($m[$k] ?? '') . "', expected '{$payload[$k]}'");
            }
        }
    }
}
