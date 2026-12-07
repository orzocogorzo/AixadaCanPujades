<?php

namespace Aixada\Bridge\Dolibarr;

use Exception;
use RuntimeException;
use Throwable;

/**
 * Base class of the bridge modules that process aixada_dolibarr_queue jobs
 * (OrdersSync, ThirdpartiesSync, ...).
 *
 * A subclass declares its MODULE name (also the queue `module` column and the
 * config key in $dolibarr['modules']) and implements handle().
 */
abstract class Sync
{
    /** Queue module name; every subclass overrides it. */
    public const MODULE = '';

    /**
     * @param object $client  Dolibarr API client. Either an instance of
     *                        Dolibarr (its static methods are called through
     *                        the instance) or a fake with the same methods.
     * @param array  $options Dolibarr::moduleConfig(static::MODULE).
     */
    public function __construct(
        protected object $client,
        protected Store $store,
        protected array $options = array()
    ) {
    }

    /** Run one operation of this module. Throws on failure. */
    abstract protected function handle(string $oper, int $aixada_id): void;

    /**
     * Run one queue job. Never throws: errors are stored on the job and logged.
     *
     * @param array{id: int, oper: string, aixada_id: int} $job
     */
    public function runJob(array $job): void
    {
        $module = static::MODULE;
        $lock = "aixada_dolibarr_{$module}_{$job['aixada_id']}";
        if (!$this->store->lock($lock)) {
            // Another process is working on this object; the job stays pending.
            return;
        }

        try {
            $this->store->startJob($job['id']);
            $this->handle($job['oper'], $job['aixada_id']);
            $this->store->finishJob($job['id'], Store::STATUS_DONE);
        } catch (Throwable $e) {
            $msg = self::describeError($e);
            $this->store->finishJob($job['id'], Store::STATUS_FAILED, $msg);
            error_log("[dolibarr] {$module} job {$job['id']} ({$job['oper']} {$job['aixada_id']}) failed: {$msg}");
        } finally {
            $this->store->unlock($lock);
        }
    }

    /**
     * Id of the only Dolibarr object of a list endpoint with this ref_ext,
     * null when there is none. Throws when there is more than one.
     */
    protected function findByRefExt(string $list, string $ref_ext): ?int
    {
        $found = $this->listOrEmpty($list, array(
            'sqlfilters' => "(t.ref_ext:=:'" . $ref_ext . "')",
            'limit' => 2,
        ));
        if (count($found) > 1) {
            throw new RuntimeException("more than one Dolibarr object with ref_ext {$ref_ext}");
        }
        return $found ? (int) reset($found)['id'] : null;
    }

    /** A list endpoint's result; Dolibarr answers 404 (or []) on an empty list. */
    protected function listOrEmpty(string $list, array $query): array
    {
        try {
            $found = $this->client->$list($query);
        } catch (Exception $e) {
            if ($e->getCode() === 404) {
                return array();
            }
            throw $e;
        }
        return is_array($found) ? array_values($found) : array();
    }

    protected function fetchOrNull(string $get, int $id): ?array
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

    /** Trim and collapse whitespace (Aixada texts often end with a space). */
    protected static function cleanText(?string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $text));
    }
}
