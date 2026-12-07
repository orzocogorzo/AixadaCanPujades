<?php

/**
 * Lightweight, static event system modelled after the WordPress hooks API.
 *
 * It supports two kinds of hooks:
 *  - Filters: callbacks receive a value, may modify it, and return it so the
 *    next callback gets the updated value (see applyFilters()).
 *  - Actions: callbacks are run for their side effects and return nothing
 *    meaningful.
 *
 * Callbacks are registered per hook name with a priority (lower runs earlier,
 * default 10) and a maximum number of accepted arguments. Callbacks sharing
 * the same priority run in registration order. Callbacks can be given as any
 * PHP callable, a "Class::method" string, or a [class, method] array.
 *
 * Example:
 * <code>
 * Hooks::addFilter('product_name', fn(string $name) => strtoupper($name));
 * $name = Hooks::applyFilters('product_name', 'tomatoes'); // "TOMATOES"
 * </code>
 */
final class Hooks
{
    /** @var array<string, array<int, array<array-key, array{callback: callable, priority: int, accepted_args: int, id: string}>>> */
    private static array $hooks = [];

    /** @var array<string, array<int, array{callback: callable, accepted_args: int}>> */
    private static array $current = [];

    private static int $idCounter = 0;

    /* ---------------------------------------------------------------------
     * Registration
     * ------------------------------------------------------------------- */

    /**
     * Register a filter callback.
     *
     * @param string                $hook          Hook name.
     * @param callable|string|array $callback      Callable, "Class::method" string, or [class,method].
     * @param int                   $priority      Lower runs earlier.
     * @param int                   $accepted_args Max args passed to the callback (0..N).
     */
    public static function addFilter(string $hook, callable|array|string $callback, int $priority = 10, int $accepted_args = 1): bool
    {
        return self::add($hook, $callback, $priority, $accepted_args);
    }

    /** Register an action callback. Same signature as add_filter(). */
    public static function addAction(string $hook, callable|array|string $callback, int $priority = 10, int $accepted_args = 1): bool
    {
        return self::add($hook, $callback, $priority, $accepted_args);
    }

    private static function add(string $hook, callable|array|string $callback, int $priority, int $accepted_args): bool
    {
        self::$hooks[$hook][$priority][] = [
            'callback'      => self::resolveCallback($callback),
            'priority'      => $priority,
            'accepted_args' => max(0, $accepted_args),
            'id'            => (string) self::$idCounter++,
        ];

        ksort(self::$hooks[$hook], SORT_NUMERIC);
        return true;
    }

    /**
     * Remove a previously registered callback.
     * Pass $callback=null and $priority=null to remove everything for the hook.
     */
    public static function removeFilter(string $hook, callable|array|string|null $callback = null, ?int $priority = null): bool
    {
        return self::remove($hook, $callback, $priority);
    }

    public static function removeAction(string $hook, callable|array|string|null $callback = null, ?int $priority = null): bool
    {
        return self::remove($hook, $callback, $priority);
    }

    private static function remove(string $hook, callable|array|string|null $callback, ?int $priority): bool
    {
        if (!isset(self::$hooks[$hook])) {
            return false;
        }

        $target = $callback === null ? null : self::resolveCallback($callback);
        foreach (self::$hooks[$hook] as $prio => $items) {
            if ($priority !== null && $prio !== $priority) {
                continue;
            }
            foreach ($items as $key => $item) {
                if ($target === null || self::sameCallback($item['callback'], $target)) {
                    unset(self::$hooks[$hook][$prio][$key]);
                }
            }
            if (self::$hooks[$hook][$prio] === []) {
                unset(self::$hooks[$hook][$prio]);
            }
        }
        if (self::$hooks[$hook] === []) {
            unset(self::$hooks[$hook]);
        }
        return true;
    }

    /** Remove all callbacks for a hook. */
    public static function removeAll(string $hook): void
    {
        unset(self::$hooks[$hook]);
    }

    /** Number of callbacks registered for a hook (optionally at a priority). */
    public static function count(string $hook, ?int $priority = null): int
    {
        if (!isset(self::$hooks[$hook])) {
            return 0;
        }
        if ($priority !== null) {
            return count(self::$hooks[$hook][$priority] ?? []);
        }
        return array_sum(array_map('count', self::$hooks[$hook]));
    }

    public static function has(string $hook, callable|array|string|null $callback = null): bool
    {
        if ($callback === null) {
            return isset(self::$hooks[$hook]) && self::$hooks[$hook] !== [];
        }
        $target = self::resolveCallback($callback);
        foreach (self::$hooks[$hook] ?? [] as $items) {
            foreach ($items as $item) {
                if (self::sameCallback($item['callback'], $target)) {
                    return true;
                }
            }
        }
        return false;
    }

    /* ---------------------------------------------------------------------
     * Execution
     * ------------------------------------------------------------------- */

    /**
     * Run all filter callbacks for $hook, passing $value through them.
     * The first callback gets ($value, ...$extra_args); each subsequent
     * callback receives the previous return value.
     */
    public static function applyFilters(string $hook, mixed $value, mixed ...$extra_args): mixed
    {
        if (!self::has($hook)) {
            return $value;
        }

        $args = [$value, ...$extra_args];

        foreach (self::sortedCallbacks($hook) as $item) {
            $cb = $item['callback'];
            $n  = $item['accepted_args'];

            if ($n === 0) {
                $value = $cb();
            } else {
                $value = $cb(...array_slice($args, 0, $n));
            }
            $args[0] = $value;
        }

        return $value;
    }

    /** Alias mirroring WordPress filter_value(). */
    public static function filterValue(string $hook, mixed $value, mixed ...$extra_args): mixed
    {
        return self::applyFilters($hook, $value, ...$extra_args);
    }

    /**
     * Run all action callbacks for $hook. Return values are ignored.
     */
    public static function doAction(string $hook, mixed ...$args): void
    {
        if (!self::has($hook)) {
            return;
        }

        self::$current[$hook] = [];

        foreach (self::sortedCallbacks($hook) as $item) {
            self::$current[$hook][] = $item;
            $cb = $item['callback'];
            $n  = $item['accepted_args'];

            if ($n === 0) {
                $cb();
            } else {
                $cb(...array_slice($args, 0, $n));
            }
        }

        unset(self::$current[$hook]);
    }

    /**
     * Run a filter exactly once per process (useful for defaults/singletons).
     */
    public static function applyFiltersOnce(string $hook, mixed $value, mixed ...$extra_args): mixed
    {
        static $done = [];
        $key = $hook . '|' . json_encode([$value, ...$extra_args]);
        if (isset($done[$key])) {
            return $done[$key];
        }
        return $done[$key] = self::applyFilters($hook, $value, ...$extra_args);
    }

    /* ---------------------------------------------------------------------
     * Internals
     * ------------------------------------------------------------------- */

    /** @return list<array{callback: callable, accepted_args: int}> */
    private static function sortedCallbacks(string $hook): array
    {
        $out = [];
        foreach (self::$hooks[$hook] ?? [] as $items) {
            foreach ($items as $item) {
                $out[] = ['callback' => $item['callback'], 'accepted_args' => $item['accepted_args']];
            }
        }
        return $out;
    }

    private static function resolveCallback(callable|array|string $callback): callable
    {
        // "Class::method" string form.
        if (is_string($callback) && str_contains($callback, '::')) {
            [$class, $method] = explode('::', $callback, 2);
            $callback = [$class, $method];
        }

        // Plain "class" string with a container: resolve a lazy invokable? Not
        // supported; require a real callable.
        return $callback;
    }

    private static function sameCallback(callable $a, callable $b): bool
    {
        if ($a instanceof Closure || $b instanceof Closure) {
            return $a === $b;
        }
        return self::normalizeId($a) === self::normalizeId($b);
    }

    private static function normalizeId(callable $c): string
    {
        if (is_string($c)) {
            return $c;
        }
        if (is_array($c)) {
            return (is_object($c[0]) ? get_class($c[0]) : (string) $c[0]) . '::' . $c[1];
        }
        if ($c instanceof Closure) {
            return spl_object_hash($c);
        }
        return spl_object_hash($c);
    }
}
