<?php
/**
 * Loads the classes in this folder. OpenCart 3 has no autoloader for extensions and OpenCart 4's
 * expects its own namespace, so both packages include this file instead.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'Hesabe\\OpenCart\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . substr($class, strlen($prefix)) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
