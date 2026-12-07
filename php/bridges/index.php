<?php

/**
 * Loads every bridge: php/bridges/<name>/<Name>.php (or <name>.php).
 * File names are case-sensitive on Linux, so both spellings are checked.
 */
foreach (scandir(__DIR__) as $entry) {
    if ($entry === '.' || $entry === '..' || !is_dir(__DIR__ . DS . $entry)) {
        continue;
    }
    foreach (array(ucfirst($entry), $entry) as $name) {
        $index = __DIR__ . DS . $entry . DS . $name . '.php';
        if (is_file($index)) {
            require_once($index);
            break;
        }
    }
}
