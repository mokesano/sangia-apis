<?php
declare(strict_types=1);

/**
 * Pemeriksa penamaan (composer check-branding).
 *
 * Gagal (exit 1) bila menemukan nama lama yang sudah diseragamkan:
 *   - WIZDAM / Wizdam / Wizdam Scola / Wizdam Sikola  (kecuali "Sangia Wizdam Score")
 *   - Sicola / Sikola                                  → Sciecola
 *   - Scieco (tanpa "-la")                             → Sciecola
 *     kecuali nama repo terpisah "sangia-scieco" / "sangia_scieco" / "scieco_password"
 *   - "Impact Score" yang melekat pada nama metrik Sangia
 *
 * Pemakaian: php tools/check-branding.php [folder]
 */

$root = realpath($argv[1] ?? dirname(__DIR__));
if ($root === false) {
    fwrite(STDERR, "Folder tidak ditemukan\n");
    exit(2);
}

$skipDirs = ['.git', 'library', 'vendor', 'node_modules', 'writable', '.phpunit.cache'];
$textExt  = ['php', 'md', 'json', 'js', 'jsx', 'yml', 'yaml', 'sql', 'txt', 'example', 'dist', 'htaccess', 'html', 'css', 'sh'];

$rules = [
    'Wizdam'       => '/(?<!Sangia )\bwizdam\b(?! score)/i',
    'Sicola/Sikola'=> '/\bsi[ck]ola/i',
    'Scieco'       => '/(?<![-_])\bscieco(?!la)(?!_password)/i',
    'Impact Score' => '/(?:wizdam|sangia)\s+impact\s+score/i',
];

$self  = realpath(__FILE__);
$found = 0;
$it = new RecursiveIteratorIterator(
    new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        fn(SplFileInfo $f) => !($f->isDir() && in_array($f->getFilename(), $skipDirs, true))
    )
);

foreach ($it as $file) {
    /** @var SplFileInfo $file */
    $ext = strtolower($file->getExtension() ?: ltrim($file->getFilename(), '.'));
    if (!in_array($ext, $textExt, true) || $file->getRealPath() === $self) continue;

    $lines = @file($file->getPathname(), FILE_IGNORE_NEW_LINES);
    if ($lines === false) continue;

    foreach ($lines as $i => $line) {
        foreach ($rules as $label => $rx) {
            if (preg_match($rx, $line)) {
                $rel = ltrim(substr($file->getPathname(), strlen($root)), '/\\');
                printf("%s:%d  [%s]  %s\n", $rel, $i + 1, $label, trim(mb_substr($line, 0, 160)));
                $found++;
            }
        }
    }
}

if ($found > 0) {
    fwrite(STDERR, "\n$found penamaan tidak sesuai ditemukan.\n");
    exit(1);
}
echo "Penamaan bersih.\n";
