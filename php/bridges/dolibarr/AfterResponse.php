<?php

namespace Aixada\Bridge\Dolibarr;

use Throwable;

/**
 * Runs bridge work after Aixada's response has been sent to the browser, so
 * the user never waits for Dolibarr (calls can take seconds each).
 *
 *   AfterResponse::add(function () { ... });
 *
 * Callbacks run once, at PHP shutdown (after Aixada's `exit`), in the order
 * they were added. Each one is isolated: an exception is logged and the next
 * callback still runs. Anything they print is discarded.
 *
 * How the response is finished:
 *  - PHP-FPM: fastcgi_finish_request().
 *  - Apache mod_php and others: compression is disabled for this response,
 *    the buffered output is sent with Content-Length and "Connection: close",
 *    and flushed. If headers were already sent, the output is flushed and the
 *    browser may wait until the callbacks end (same as before, never worse).
 *  - CLI (tests, retry.php): nothing to finish, callbacks run directly.
 *
 * The session is closed first, otherwise the user's next request would block
 * on the session lock until the callbacks end.
 */
final class AfterResponse
{
    /** @var list<callable> */
    private static array $callbacks = array();

    private static bool $registered = false;

    public static function add(callable $callback): void
    {
        self::$callbacks[] = $callback;

        if (!self::$registered) {
            self::$registered = true;
            register_shutdown_function(array(self::class, 'run'));
        }
    }

    /** @internal Called at shutdown; public only for register_shutdown_function() and tests. */
    public static function run(): void
    {
        if (!self::$callbacks) {
            return;
        }
        $callbacks = self::$callbacks;
        self::$callbacks = array();

        if (PHP_SAPI !== 'cli') {
            self::finishResponse();
            ignore_user_abort(true);
            set_time_limit(600);
        }

        foreach ($callbacks as $callback) {
            ob_start();
            try {
                $callback();
            } catch (Throwable $e) {
                error_log('[dolibarr] deferred task failed: ' . OrdersSync::describeError($e));
            } finally {
                ob_end_clean();
            }
        }
    }

    private static function finishResponse(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
            return;
        }

        if (headers_sent()) {
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            flush();
            return;
        }

        // Collect every output buffer level (outer content comes first).
        $out = '';
        while (ob_get_level() > 0) {
            $out = (string) ob_get_clean() . $out;
        }

        if (function_exists('apache_setenv')) {
            apache_setenv('no-gzip', '1'); // mod_deflate would drop Content-Length
        }
        ini_set('zlib.output_compression', '0');

        header_remove('Content-Encoding');
        header('Content-Length: ' . strlen($out));
        header('Connection: close');

        echo $out;
        flush();
    }
}
