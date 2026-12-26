<?php
declare(strict_types=1);

// Harvester sangia-apis untuk Cron Jobs cPanel (pemicu utama). Contoh jadwal tiap 5 menit:
//
//   */5 * * * * /usr/local/bin/php /home/<akun>/<folder-wizdam-apis>/bin/harvest.php >/dev/null 2>&1
//
// Opsi:
//   --budget=<detik>  lama satu putaran (bawaan HARVEST_CLI_BUDGET di .env, atau 240)
//   --verbose         cetak ringkasan JSON putaran
//
// Hanya bisa dijalankan dari baris perintah (bukan lewat browser).

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/library/autoload.php';

use Sangia\Api\Config\Config;
use Sangia\Api\Harvest\Harvester;

Config::load();
@set_time_limit(0);
ignore_user_abort(true);

$opts    = getopt('', ['budget::', 'verbose']);
$budget  = (float) ($opts['budget'] ?? Config::get('HARVEST_CLI_BUDGET', '240'));
$result  = Harvester::tick('cli', max(20.0, min(3000.0, $budget)));

if (isset($opts['verbose'])) {
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
}
exit(isset($result['error']) ? 1 : 0);
