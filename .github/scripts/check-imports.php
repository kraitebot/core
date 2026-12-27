<?php

declare(strict_types=1);

/**
 * Fails when a source file imports a package class that has no file.
 * `php -l` accepts such an import; it only breaks when the line runs.
 */
$root = dirname(__DIR__, 2);
$folders = [
    'Kraite\\Core\\Database\\Factories\\' => 'database/factories/',
    'Kraite\\Core\\Database\\Seeders\\' => 'database/seeders/',
    'Kraite\\Core\\' => 'src/',
];
$missing = [];

foreach (['src', 'database', 'routes'] as $folder) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$folder, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        preg_match_all('/^use (Kraite\\\\Core\\\\[\w\\\\]+)(?: as \w+)?;/m', (string) file_get_contents($file->getPathname()), $imports);

        foreach ($imports[1] as $class) {
            foreach ($folders as $namespace => $path) {
                if (str_starts_with($class, $namespace)) {
                    $target = $root.'/'.$path.str_replace('\\', '/', substr($class, strlen($namespace))).'.php';

                    if (! is_file($target)) {
                        $missing[] = $file->getPathname().': '.$class;
                    }

                    break;
                }
            }
        }
    }
}

echo $missing === [] ? "All package imports exist.\n" : implode("\n", $missing)."\n";
exit($missing === [] ? 0 : 1);
