<?php
/**
 * Loads every class from src/ and prints JSON {loaded, errors} with all PHP errors raised
 * while loading. Used by Ratchet\PhpCompatibilityTest in a separate process.
 */
require __DIR__ . '/../../vendor/autoload.php';

$errors = [];
set_error_handler(function ($errno, $errstr, $errfile, $errline) use (&$errors) {
    // errors silenced with @ are not escalated by applications either
    if (error_reporting() & $errno) {
        $errors[] = "[$errno] $errstr in $errfile:$errline";
    }
    return true;
});

$skip = [];
if (version_compare(\Composer\InstalledVersions::getVersion('symfony/http-foundation'), '7.0.0', '>=')) {
    // Pre-existing: the session storage classes are not compatible with symfony/http-foundation 7
    $skip = ['Ratchet\Session\Storage\VirtualSessionStorage', 'Ratchet\Session\Storage\Proxy\VirtualProxy'];
}

$src = realpath(__DIR__ . '/../../src/Ratchet');
$loaded = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src)) as $file) {
    $name = $file->getFilename();
    // version specific variants are included by their dispatcher files
    if (substr($name, -4) !== '.php' || strpos($name, '-') !== false) {
        continue;
    }
    $class = 'Ratchet\\' . str_replace('/', '\\', substr($file->getPathname(), strlen($src) + 1, -4));
    if (in_array($class, $skip, true)) {
        continue;
    }
    if (class_exists($class) || interface_exists($class) || trait_exists($class)) {
        $loaded++;
    } else {
        $errors[] = "$class could not be loaded";
    }
}

echo json_encode(['loaded' => $loaded, 'errors' => $errors]);
