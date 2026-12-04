<?php

final class Hooks
{
    /** @var array<string, array<int, array<array-key, array{callback: callable, priority: int, accepted_args: int, id: string}>>> */
    private array $hooks = [];

    /** @var array<string, array<int, array{callback: callable, accepted_args: int}>> */
    private array $current = [];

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
    public function add_filter(string $hook, callable|array|string $callback, int $priority = 10, int $accepted_args = 1): bool
    {
        return $this->add($hook, $callback, $priority, $accepted_args);
    }

    /** Register an action callback. Same signature as add_filter(). */
    public function add_action(string $hook, callable|array|string $callback, int $priority = 10, int $accepted_args = 1): bool
    {
        return $this->add($hook, $callback, $priority, $accepted_args);
    }

    private function add(string $hook, callable|array|string $callback, int $priority, int $accepted_args): bool
    {
        $this->hooks[$hook][$priority][] = [
            'callback'      => $this->resolve_callback($callback),
            'priority'      => $priority,
            'accepted_args' => max(0, $accepted_args),
            'id'            => (string) $this->idCounter++,
        ];

        ksort($this->hooks[$hook], SORT_NUMERIC);
        return true;
    }

    /**
     * Remove a previously registered callback.
     * Pass $callback=null and $priority=null to remove everything for the hook.
     */
    public function remove_filter(string $hook, callable|array|string|null $callback = null, ?int $priority = null): bool
    {
        return $this->remove($hook, $callback, $priority);
    }

    public function remove_action(string $hook, callable|array|string|null $callback = null, ?int $priority = null): bool
    {
        return $this->remove($hook, $callback, $priority);
    }

    private function remove(string $hook, callable|array|string|null $callback, ?int $priority): bool
    {
        if (!isset($this->hooks[$hook])) {
            return false;
        }

        $target = $this->resolve_callback($callback);
        foreach ($this->hooks[$hook] as $prio => $items) {
            if ($priority !== null && $prio !== $priority) {
                continue;
            }
            foreach ($items as $key => $item) {
                if ($this->same_callback($item['callback'], $target)) {
                    unset($this->hooks[$hook][$prio][$key]);
                }
            }
            if ($this->hooks[$hook][$prio] === []) {
                unset($this->hooks[$hook][$prio]);
            }
        }
        if ($this->hooks[$hook] === []) {
            unset($this->hooks[$hook]);
        }
        return true;
    }

    /** Remove all callbacks for a hook. */
    public function remove_all(string $hook): void
    {
        unset($this->hooks[$hook]);
    }

    /** Number of callbacks registered for a hook (optionally at a priority). */
    public function count(string $hook, ?int $priority = null): int
    {
        if (!isset($this->hooks[$hook])) {
            return 0;
        }
        if ($priority !== null) {
            return count($this->hooks[$hook][$priority] ?? []);
        }
        return array_sum(array_map('count', $this->hooks[$hook]));
    }

    public function has(string $hook, callable|array|string|null $callback = null): bool
    {
        if ($callback === null) {
            return isset($this->hooks[$hook]) && $this->hooks[$hook] !== [];
        }
        $target = $this->resolve_callback($callback);
        foreach ($this->hooks[$hook] ?? [] as $items) {
            foreach ($items as $item) {
                if ($this->same_callback($item['callback'], $target)) {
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
    public function apply_filters(string $hook, mixed $value, mixed ...$extra_args): mixed
    {
        if (!$this->has($hook)) {
            return $value;
        }

        $args = [$value, ...$extra_args];

        foreach ($this->sorted_callbacks($hook) as $item) {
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
    public function filter_value(string $hook, mixed $value, mixed ...$extra_args): mixed
    {
        return $this->apply_filters($hook, $value, ...$extra_args);
    }

    /**
     * Run all action callbacks for $hook. Return values are ignored.
     */
    public function do_action(string $hook, mixed ...$args): void
    {
        if (!$this->has($hook)) {
            return;
        }

        $this->current[$hook] = [];

        foreach ($this->sorted_callbacks($hook) as $item) {
            $this->current[$hook][] = $item;
            $cb = $item['callback'];
            $n  = $item['accepted_args'];

            if ($n === 0) {
                $cb();
            } else {
                $cb(...array_slice($args, 0, $n));
            }
        }

        unset($this->current[$hook]);
    }

    /**
     * Run a filter exactly once per process (useful for defaults/singletons).
     */
    public function apply_filters_once(string $hook, mixed $value, mixed ...$extra_args): mixed
    {
        static $done = [];
        $key = $hook . '|' . json_encode([$value, ...$extra_args]);
        if (isset($done[$key])) {
            return $done[$key];
        }
        return $done[$key] = $this->apply_filters($hook, $value, ...$extra_args);
    }

    /* ---------------------------------------------------------------------
     * Internals
     * ------------------------------------------------------------------- */

    /** @return list<array{callback: callable, accepted_args: int}> */
    private function sorted_callbacks(string $hook): array
    {
        $out = [];
        foreach ($this->hooks[$hook] ?? [] as $items) {
            foreach ($items as $item) {
                $out[] = ['callback' => $item['callback'], 'accepted_args' => $item['accepted_args']];
            }
        }
        return $out;
    }

    private function resolve_callback(callable|array|string $callback): callable
    {
        // "Class::method" string form.
        if (is_string($callback) && str_contains($callback, '::')) {
            [$class, $method] = explode('::', $callback, 2);
            $callback = [$class, $method];
        }

        // [class, method] where class is a service id in the container.
        if (is_array($callback) && is_string($callback[0] ?? null) && $this->container !== null && !$this->is_real_class($callback[0])) {
            $service = $this->container->get($callback[0]);
            return [$service, $callback[1]];
        }

        // Plain "class" string with a container: resolve a lazy invokable? Not
        // supported; require a real callable.
        return $callback;
    }

    private function is_real_class(string $name): bool
    {
        return class_exists($name) || interface_exists($name);
    }

    private function same_callback(callable $a, callable $b): bool
    {
        if ($a instanceof Closure || $b instanceof Closure) {
            return $a === $b;
        }
        return $this->normalize_id($a) === $this->normalize_id($b);
    }

    private function normalize_id(callable $c): string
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
