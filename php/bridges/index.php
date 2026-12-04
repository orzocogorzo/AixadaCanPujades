<?php

$entries = scandir(__DIR__);

foreach ($entries as $entry) {
    $index = __DIR__ . DS . $entry . DS . $entry . '.php';
    if (is_file($index)) {
        require_once(__DIR__ . DS . $entry . DS . $entry . '.php');
    }
}
