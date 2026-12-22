<?php
/**
 * Builds the two installable packages from the source in this repository:
 *
 *   php tools/build.php          writes opencart-3/hesabe.ocmod.zip and opencart-4/hesabe.ocmod.zip
 *   php tools/build.php --check  exits 1 when a committed package differs from the source
 *
 * A package whose contents already match the source is left alone, so building twice changes
 * nothing. A package that is rebuilt gets today's date on every file: PHP's OPcache tells a new
 * file from an old one by its date, and a shop that installs an update must run the new code.
 *
 * Each package is its own folder under src/ plus the shared core/ as system/library/hesabe/.
 * OpenCart 3 installs what is under upload/ in the archive; OpenCart 4 installs the archive's
 * root and names the extension after the file, so that file must be called hesabe.ocmod.zip.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$packages = [
    'opencart-3' => ['source' => 'opencart-3/src', 'core' => 'upload/system/library/hesabe'],
    'opencart-4' => ['source' => 'opencart-4/src', 'core' => 'system/library/hesabe'],
];
$check = in_array('--check', $argv, true);
$stale = false;

foreach ($packages as $name => $package) {
    $files = [];
    foreach (filesUnder("$root/{$package['source']}") as $relative => $path) {
        $files[$relative] = $path;
    }
    foreach (filesUnder("$root/core") as $relative => $path) {
        $files[$package['core'] . '/' . $relative] = $path;
    }
    ksort($files, SORT_STRING);

    $target = "$root/$name/hesabe.ocmod.zip";
    $built = is_file($target) ? contents($target) : [];
    $wanted = array_map(static function (string $path): string {
        return hash_file('sha256', $path);
    }, $files);
    if (!$check && $built === $wanted) {
        echo "$name/hesabe.ocmod.zip is up to date (" . count($files) . " files)\n";
        continue;
    }
    if ($check) {
        if ($built !== $wanted) {
            $stale = true;
            echo "$name/hesabe.ocmod.zip does not match the source. Run: php tools/build.php\n";
            foreach (array_keys(array_diff_assoc($wanted, $built) + array_diff_assoc($built, $wanted)) as $entry) {
                echo "  $entry\n";
            }
        } else {
            echo "$name/hesabe.ocmod.zip matches the source (" . count($files) . " files)\n";
        }
        continue;
    }

    $zip = new ZipArchive();
    if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        fwrite(STDERR, "Cannot write $target\n");
        exit(1);
    }
    foreach ($files as $entry => $path) {
        $zip->addFromString($entry, (string)file_get_contents($path));
    }
    $zip->close();
    echo "$name/hesabe.ocmod.zip: " . count($files) . " files\n";
}

exit($stale ? 1 : 0);

/**
 * @return array<string, string> Path below $directory, with forward slashes, to the full path.
 */
function filesUnder(string $directory): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->isFile()) {
            $files[str_replace('\\', '/', substr($file->getPathname(), strlen($directory) + 1))] = $file->getPathname();
        }
    }

    return $files;
}

/**
 * @return array<string, string> Entry name to the SHA-256 of its contents.
 */
function contents(string $archive): array
{
    $zip = new ZipArchive();
    if ($zip->open($archive, ZipArchive::RDONLY) !== true) {
        return [];
    }
    $entries = [];
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $entries[(string)$zip->getNameIndex($index)] = hash('sha256', (string)$zip->getFromIndex($index));
    }
    $zip->close();
    ksort($entries, SORT_STRING);

    return $entries;
}
