<?php
declare(strict_types=1);

// Серверный обработчик API для шаблона «Семейный архив»
// Автор: @norgonik | Лицензия: MIT
// Работает на обычном PHP-хостинге (PHP 8.0+) с базой данных MySQL.

@ini_set('display_errors', '0');

$action = $_GET['action'] ?? '';
$reqOrigin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
if ($reqOrigin !== '') {
    header('Access-Control-Allow-Origin: ' . $reqOrigin);
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, X-Wifi-Sync-Code');
    header('Access-Control-Expose-Headers: Content-Disposition, Content-Length');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($action !== 'media' && $action !== 'osm_tile') {
    header('Content-Type: application/json; charset=utf-8');
}

$configFile = __DIR__ . '/config.php';
if (!file_exists($configFile)) {
    http_response_code(500);
    echo json_encode(['error' => 'Файл config.php не найден.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$config = require $configFile;

// Подключение к локальной базе SQLite через PDO
try {
    $dbPath = (string)($config['db']['path'] ?? (__DIR__ . '/archive.db'));
    $dbDir = dirname($dbPath);
    if (!is_dir($dbDir)) {
        @mkdir($dbDir, 0775, true);
    }
    $isNewDb = !file_exists($dbPath) || filesize($dbPath) === 0;
    $pdo = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON;');
    $pdo->exec('PRAGMA journal_mode = WAL;');

    // Автоматическая инициализация таблиц при первом запуске
    $hasPersons = (bool)$pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='persons'")->fetchColumn();
    if ($isNewDb || !$hasPersons) {
        $schemaFile = __DIR__ . '/schema.sql';
        if (file_exists($schemaFile)) {
            $schemaSql = file_get_contents($schemaFile);
            if ($schemaSql !== false) {
                $pdo->exec($schemaSql);
            }
        }
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Ошибка подключения к локальной базе SQLite: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
    exit;
}

// Вспомогательные функции
function respond(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function getJsonBody(): array {
    $raw = file_get_contents('php://input');
    if (!$raw) {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function normalizeGedcomKey($val): string {
    $s = trim((string)$val, "@ \t\n\r\0\x0B");
    return strtoupper($s);
}

function currentRole(): ?string {
    return 'admin';
}

function requireAuth(): string {
    return 'admin';
}

function requireAdmin(): void {
    // В автономной настольной программе пользователь всегда является владельцем архива
}



function createAutoDbBackup(PDO $pdo, array $config, string $reason = 'auto', bool $force = false): ?string
{
    $dbPath = (string)($config['db']['path'] ?? '');
    $backupsDir = (string)($config['desktop']['backups_dir'] ?? '');
    if ($dbPath === '' || $backupsDir === '' || !file_exists($dbPath) || filesize($dbPath) === 0) {
        return null;
    }
    if (!is_dir($backupsDir)) {
        @mkdir($backupsDir, 0775, true);
    }
    if (!is_dir($backupsDir) || !is_writable($backupsDir)) {
        return null;
    }

    $existing = glob($backupsDir . DIRECTORY_SEPARATOR . 'archive_*.db') ?: [];
    usort($existing, function ($a, $b) {
        return filemtime($b) <=> filemtime($a);
    });

    if (!$force && $reason === 'startup' && !empty($existing)) {
        $latestMtime = @filemtime($existing[0]);
        if ($latestMtime && (time() - $latestMtime) < 43200) {
            return null;
        }
    }

    try {
        $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE);');
    } catch (Throwable $e) {
        // ignore checkpoint warning
    }

    $safeReason = preg_replace('/[^a-zA-Z0-9_-]/', '', $reason) ?: 'auto';
    $filename = 'archive_' . date('Y-m-d_H-i-s') . '_' . $safeReason . '.db';
    $dest = rtrim($backupsDir, '/\\') . DIRECTORY_SEPARATOR . $filename;
    if (!@copy($dbPath, $dest)) {
        return null;
    }

    // Храним максимум 10 последних снимков
    $all = glob($backupsDir . DIRECTORY_SEPARATOR . 'archive_*.db') ?: [];
    usort($all, function ($a, $b) {
        return filemtime($b) <=> filemtime($a);
    });
    if (count($all) > 10) {
        foreach (array_slice($all, 10) as $oldFile) {
            @unlink($oldFile);
        }
    }
    return $filename;
}

function loadProfilesRegistry(array $config): array
{
    $file = (string)($config['desktop']['profiles_file'] ?? '');
    $reg = [
        'active' => 'default',
        'items' => [
            'default' => ['id' => 'default', 'name' => 'Основной архив', 'created_at' => date('c')],
        ],
    ];
    if ($file !== '' && file_exists($file)) {
        $raw = @file_get_contents($file);
        $dec = $raw ? json_decode($raw, true) : null;
        if (is_array($dec) && !empty($dec['items']) && is_array($dec['items'])) {
            $reg = $dec;
        }
    }
    return $reg;
}

function saveProfilesRegistry(array $config, array $reg): void
{
    $file = (string)($config['desktop']['profiles_file'] ?? '');
    if ($file !== '') {
        @file_put_contents($file, json_encode($reg, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }
}

function loadDesktopSecurity(array $config): array
{
    $file = (string)($config['desktop']['security_file'] ?? '');
    $sec = ['pin_enabled' => false, 'pin_hash' => ''];
    if ($file !== '' && file_exists($file)) {
        $raw = @file_get_contents($file);
        $dec = $raw ? json_decode($raw, true) : null;
        if (is_array($dec)) {
            $sec['pin_enabled'] = !empty($dec['pin_enabled']) && !empty($dec['pin_hash']);
            $sec['pin_hash'] = (string)($dec['pin_hash'] ?? '');
        }
    }
    return $sec;
}

function saveDesktopSecurity(array $config, array $sec): void
{
    $file = (string)($config['desktop']['security_file'] ?? '');
    if ($file !== '') {
        @file_put_contents($file, json_encode($sec, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }
}

function deleteDirectoryRecursive(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir);
    if (!is_array($items)) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            deleteDirectoryRecursive($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

function findWhisperSetup(array $config): array
{
    $wwwParent = dirname(__DIR__);
    $dataDir = (string)($config['desktop']['data_dir'] ?? '');
    $dirs = array_values(array_unique(array_filter([
        $wwwParent . DIRECTORY_SEPARATOR . 'whisper',
        $dataDir !== '' ? (rtrim($dataDir, '/\\') . DIRECTORY_SEPARATOR . 'whisper') : '',
    ])));

    $exeCandidates = ['whisper-cli.exe', 'main.exe', 'whisper.exe', 'whisper-cli', 'whisper'];
    $modelCandidates = [
        'ggml-small.bin',
        'ggml-small-q8_0.bin',
        'ggml-small-q5_1.bin',
        'ggml-medium.bin',
        'ggml-base.bin',
        'ggml-tiny.bin',
        'ggml-large-v3.bin',
    ];

    $foundExe = null;
    $foundModel = null;
    $foundModelName = null;

    foreach ($dirs as $d) {
        if (!is_dir($d)) continue;
        if ($foundExe === null) {
            foreach ($exeCandidates as $ex) {
                $p = $d . DIRECTORY_SEPARATOR . $ex;
                if (is_file($p)) {
                    $foundExe = $p;
                    break;
                }
            }
        }
        if ($foundModel === null) {
            foreach ($modelCandidates as $md) {
                $p = $d . DIRECTORY_SEPARATOR . $md;
                if (is_file($p) && filesize($p) > 1024 * 1024) {
                    $foundModel = $p;
                    $foundModelName = $md;
                    break;
                }
            }
        }
    }

    return [
        'ready'        => ($foundExe !== null && $foundModel !== null),
        'exe_found'    => ($foundExe !== null),
        'model_found'  => ($foundModel !== null),
        'exe'          => $foundExe,
        'model'        => $foundModel,
        'model_name'   => $foundModelName,
        'expected_dir' => $dirs[0] ?? ($wwwParent . DIRECTORY_SEPARATOR . 'whisper'),
    ];
}

function ensureNotebookTable(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS notebook_notes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title TEXT NOT NULL DEFAULT 'Без названия',
            body TEXT DEFAULT '',
            tags TEXT DEFAULT '',
            person_id INTEGER DEFAULT NULL REFERENCES persons(id) ON DELETE SET NULL,
            audio_file TEXT DEFAULT NULL,
            audio_duration INTEGER DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )"
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_notebook_updated ON notebook_notes(updated_at)');
}

function ensureSiteSettingsTable(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS site_settings (
            setting_key TEXT PRIMARY KEY NOT NULL,
            setting_value TEXT DEFAULT NULL,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )'
    );
}

function ensureGalleryTables(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS gallery_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title TEXT NOT NULL,
            folder TEXT NOT NULL DEFAULT 'photo',
            tags TEXT DEFAULT NULL,
            year_taken TEXT DEFAULT NULL,
            description TEXT DEFAULT NULL,
            image_url TEXT NOT NULL,
            uploaded_by TEXT DEFAULT NULL,
            status TEXT NOT NULL DEFAULT 'approved',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )"
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_gallery_status_folder ON gallery_items(status, folder)');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS gallery_person_tags (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            gallery_item_id INTEGER NOT NULL REFERENCES gallery_items(id) ON DELETE CASCADE,
            person_id INTEGER NOT NULL REFERENCES persons(id) ON DELETE CASCADE,
            x_pct REAL DEFAULT NULL,
            y_pct REAL DEFAULT NULL,
            w_pct REAL DEFAULT NULL,
            h_pct REAL DEFAULT NULL,
            note TEXT DEFAULT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_gpt_item ON gallery_person_tags(gallery_item_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_gpt_person ON gallery_person_tags(person_id)');
}



function normalizeSqlDatetime($val, bool $allowNull = true): ?string
{
    $s = trim((string)($val ?? ''));
    if ($s === '') {
        return $allowNull ? null : date('Y-m-d H:i:s');
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}:\d{2})?/', $s)) {
        $ts = strtotime($s);
        if ($ts !== false) {
            return date('Y-m-d H:i:s', $ts);
        }
    }
    $ts = @strtotime($s);
    if ($ts !== false) {
        return date('Y-m-d H:i:s', $ts);
    }
    return $allowNull ? null : date('Y-m-d H:i:s');
}

function normalizeBackupMediaRef(?string $raw, string $uploadDir, ?array &$extraZipFiles = null, bool $writeToDisk = false): ?string
{
    $s = trim((string)($raw ?? ''));
    if ($s === '') {
        return null;
    }
    // 1. data:image/...;base64,... -> decode to uploads/bak_<hash>.<ext>
    if (preg_match('/^data:image\/(jpeg|jpg|png|webp|gif);base64,(.+)$/is', $s, $m)) {
        $ext = strtolower($m[1]);
        if ($ext === 'jpeg') $ext = 'jpg';
        $bin = base64_decode(str_replace(' ', '+', $m[2]), true);
        if ($bin !== false && strlen($bin) > 32) {
            $fname = 'bak_' . substr(sha1($bin), 0, 16) . '.' . $ext;
            if (is_array($extraZipFiles)) {
                $extraZipFiles['uploads/' . $fname] = $bin;
            }
            if ($writeToDisk && $uploadDir !== '') {
                if (!is_dir($uploadDir)) {
                    @mkdir($uploadDir, 0775, true);
                }
                @file_put_contents(rtrim($uploadDir, '/\\') . DIRECTORY_SEPARATOR . $fname, $bin);
            }
            return 'uploads/' . $fname;
        }
        return null;
    }
    // 2. api.php?action=media&file=xxx -> uploads/xxx
    if (stripos($s, 'action=media') !== false && preg_match('/[?&]file=([^&]+)/i', $s, $m)) {
        $fname = basename(rawurldecode($m[1]));
        if ($fname !== '' && $fname !== '.' && $fname !== '..') {
            return 'uploads/' . $fname;
        }
    }
    // 3. uploads/xxx or ./uploads/xxx -> uploads/xxx
    if (preg_match('#^(?:\./)?uploads/(.+)$#i', str_replace('\\', '/', $s), $m)) {
        $fname = basename(explode('?', $m[1])[0]);
        if ($fname !== '' && $fname !== '.' && $fname !== '..') {
            return 'uploads/' . $fname;
        }
    }
    return $s;
}

function ensurePlaceCoordsTable(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS place_coords (
            place_key TEXT PRIMARY KEY NOT NULL,
            place_name TEXT NOT NULL,
            lat REAL NOT NULL,
            lon REAL NOT NULL,
            source TEXT NOT NULL DEFAULT "manual",
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )'
    );
}

function validateCurrentSession(PDO $pdo): ?string
{
    return 'admin';
}

function extractBirthYear(?string $dateStr): ?int
{
    if (!$dateStr) {
        return null;
    }
    if (preg_match('/\b(1\d{3}|20\d{2})\b/', $dateStr, $m)) {
        return (int)$m[1];
    }
    return null;
}

function firstInitial(string $word): string
{
    $w = trim($word);
    if ($w === '') {
        return '';
    }
    if (function_exists('mb_substr')) {
        return mb_substr($w, 0, 1, 'UTF-8') . '.';
    }
    return substr($w, 0, 1) . '.';
}

function formatViewerNameInitials(array $row, array $meta): string
{
    $givenRaw = trim((string)($meta['givenName'] ?? $meta['given'] ?? ''));
    $surnameRaw = trim((string)($meta['surname'] ?? ''));
    $marriedRaw = trim((string)($row['maiden_name'] ?? ''));

    $firstName = '';
    $otherInitials = [];

    if ($givenRaw !== '') {
        $gParts = preg_split('/\s+/u', $givenRaw, -1, PREG_SPLIT_NO_EMPTY);
        if (is_array($gParts) && count($gParts) > 0) {
            $firstName = (string)$gParts[0];
            for ($i = 1; $i < count($gParts); $i++) {
                $ini = firstInitial((string)$gParts[$i]);
                if ($ini !== '') {
                    $otherInitials[] = $ini;
                }
            }
        }
    } else {
        $full = trim((string)($row['full_name'] ?? ''));
        $fParts = preg_split('/\s+/u', $full, -1, PREG_SPLIT_NO_EMPTY);
        if (is_array($fParts)) {
            if (count($fParts) >= 3) {
                $firstName = (string)$fParts[1];
                for ($i = 2; $i < count($fParts); $i++) {
                    $ini = firstInitial((string)$fParts[$i]);
                    if ($ini !== '') {
                        $otherInitials[] = $ini;
                    }
                }
                if ($surnameRaw === '') {
                    $surnameRaw = (string)$fParts[0];
                }
            } elseif (count($fParts) === 2) {
                $firstName = (string)$fParts[1];
                if ($surnameRaw === '') {
                    $surnameRaw = (string)$fParts[0];
                }
            } elseif (count($fParts) === 1) {
                $firstName = (string)$fParts[0];
            }
        }
    }

    $surToUse = $marriedRaw !== '' ? $marriedRaw : $surnameRaw;
    if ($surToUse !== '') {
        $surIni = firstInitial($surToUse);
        if ($surIni !== '') {
            $otherInitials[] = $surIni;
        }
    }

    $result = trim($firstName . (count($otherInitials) ? ' ' . implode(' ', $otherInitials) : ''));
    return $result !== '' ? $result : 'Персона';
}

function generateReadableTempPassword(int $len = 8): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789abcdefghjkmnpqrstuvwxyz';
    $max = strlen($alphabet) - 1;
    $out = '';
    for ($i = 0; $i < $len; $i++) {
        $out .= $alphabet[random_int(0, $max)];
    }
    return $out;
}

$allowedSettingKeys = [
    'pageTitle',
    'authKicker',
    'authTitle',
    'authLede',
    'topLine',
    'siteTitle',
    'siteLede',
    'footerLeft',
    'footerRight',
];


class DesktopZipArchive
{
    public const OVERWRITE = 8;
    public int $numFiles = 0;
    private string $path = '';
    private bool $writeMode = false;
    private array $entries = [];
    private string $raw = '';

    public function open(string $filename, int $flags = 0)
    {
        $this->path = $filename;
        $this->entries = [];
        $this->numFiles = 0;
        $this->raw = '';
        if (($flags & self::OVERWRITE) !== 0) {
            $this->writeMode = true;
            return true;
        }
        $this->writeMode = false;
        if (!is_file($filename)) {
            return false;
        }
        $data = @file_get_contents($filename);
        if (!is_string($data) || strlen($data) < 22) {
            return false;
        }
        $this->raw = $data;
        $eocdPos = strrpos($data, "\x50\x4b\x05\x06");
        if ($eocdPos === false || $eocdPos + 22 > strlen($data)) {
            return false;
        }
        $eocd = @unpack('Vsig/vdisk/vcdDisk/vdiskEntries/vtotalEntries/VcdSize/VcdOffset/vcommentLen', substr($data, $eocdPos, 22));
        if (!is_array($eocd) || (int)$eocd['sig'] !== 0x06054b50) {
            return false;
        }
        $pos = (int)$eocd['cdOffset'];
        $total = (int)$eocd['totalEntries'];
        for ($i = 0; $i < $total; $i++) {
            if ($pos + 46 > strlen($data)) {
                break;
            }
            $hdr = @unpack('Vsig/vmadeBy/vneeded/vflags/vmethod/vmtime/vmdate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen/vdisk/vintAttr/VextAttr/VlocalOffset', substr($data, $pos, 46));
            if (!is_array($hdr) || (int)$hdr['sig'] !== 0x02014b50) {
                break;
            }
            $nameLen = (int)$hdr['nameLen'];
            $extraLen = (int)$hdr['extraLen'];
            $commentLen = (int)$hdr['commentLen'];
            $name = substr($data, $pos + 46, $nameLen);
            $this->entries[] = [
                'name'        => $name,
                'method'      => (int)$hdr['method'],
                'compSize'    => (int)$hdr['compSize'],
                'uncompSize'  => (int)$hdr['uncompSize'],
                'localOffset' => (int)$hdr['localOffset'],
            ];
            $pos += 46 + $nameLen + $extraLen + $commentLen;
        }
        $this->numFiles = count($this->entries);
        return true;
    }

    public function addFromString(string $localname, string $contents): bool
    {
        $name = ltrim(str_replace('\\', '/', $localname), '/');
        $this->entries[] = [
            'name' => $name,
            'data' => $contents,
        ];
        $this->numFiles = count($this->entries);
        return true;
    }

    public function addFile(string $filepath, string $entryname = ''): bool
    {
        $contents = @file_get_contents($filepath);
        if (!is_string($contents)) {
            return false;
        }
        return $this->addFromString($entryname !== '' ? $entryname : basename($filepath), $contents);
    }

    public function getNameIndex(int $index)
    {
        return isset($this->entries[$index]) ? $this->entries[$index]['name'] : false;
    }

    public function getFromIndex(int $index)
    {
        if (!isset($this->entries[$index])) {
            return false;
        }
        $e = $this->entries[$index];
        $off = (int)$e['localOffset'];
        if ($off + 30 > strlen($this->raw)) {
            return false;
        }
        $lh = @unpack('Vsig/vneeded/vflags/vmethod/vmtime/vmdate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen', substr($this->raw, $off, 30));
        if (!is_array($lh) || (int)$lh['sig'] !== 0x04034b50) {
            return false;
        }
        $dataStart = $off + 30 + (int)$lh['nameLen'] + (int)$lh['extraLen'];
        $comp = substr($this->raw, $dataStart, (int)$e['compSize']);
        $method = (int)$e['method'];
        if ($method === 0) {
            return $comp;
        }
        if ($method === 8 && function_exists('gzinflate')) {
            $out = @gzinflate($comp);
            return is_string($out) ? $out : false;
        }
        return false;
    }

    public function getFromName(string $name)
    {
        $norm = ltrim(str_replace('\\', '/', $name), '/');
        foreach ($this->entries as $idx => $e) {
            if ($e['name'] === $norm) {
                return $this->getFromIndex($idx);
            }
        }
        return false;
    }

    public function close(): bool
    {
        if (!$this->writeMode) {
            $this->raw = '';
            return true;
        }
        $body = '';
        $cd = '';
        $offset = 0;
        $canDeflate = function_exists('gzdeflate');
        $dt = getdate();
        $dosTime = (($dt['hours'] << 11) | ($dt['minutes'] << 5) | ($dt['seconds'] >> 1)) & 0xFFFF;
        $dosDate = (((max(1980, $dt['year']) - 1980) << 9) | ($dt['mon'] << 5) | $dt['mday']) & 0xFFFF;

        foreach ($this->entries as $e) {
            $name = (string)$e['name'];
            $rawData = (string)$e['data'];
            $crc = crc32($rawData);
            $uncompSize = strlen($rawData);
            if ($canDeflate && $uncompSize > 0) {
                $compData = @gzdeflate($rawData, 6);
                if (is_string($compData)) {
                    $method = 8;
                } else {
                    $compData = $rawData;
                    $method = 0;
                }
            } else {
                $compData = $rawData;
                $method = 0;
            }
            $compSize = strlen($compData);
            $nameLen = strlen($name);

            $localHdr = pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, $method, $dosTime, $dosDate, $crc, $compSize, $uncompSize, $nameLen, 0);
            $body .= $localHdr . $name . $compData;

            $cd .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, $method, $dosTime, $dosDate, $crc, $compSize, $uncompSize, $nameLen, 0, 0, 0, 0, 0, $offset) . $name;
            $offset = strlen($body);
        }

        $count = count($this->entries);
        $eocd = pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($cd), $offset, 0);
        return @file_put_contents($this->path, $body . $cd . $eocd) !== false;
    }
}


function isLocalLoopbackRequest(): bool
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    return in_array($ip, ['127.0.0.1', '::1', '::ffff:127.0.0.1', ''], true);
}

function wifiSyncStatePath(array $config): string
{
    $dataDir = (string)($config['desktop']['data_dir'] ?? dirname((string)($config['uploads']['dir'] ?? __DIR__)));
    return rtrim($dataDir, '/\\') . DIRECTORY_SEPARATOR . 'wifi_sync_state.json';
}

function readWifiSyncState(array $config): array
{
    $path = wifiSyncStatePath($config);
    $state = [
        'enabled' => false,
        'code' => '',
        'expires_at' => 0,
        'last_sync_at' => 0,
        'last_sync_direction' => '',
    ];
    if (is_file($path)) {
        $raw = @file_get_contents($path);
        $dec = $raw ? json_decode($raw, true) : null;
        if (is_array($dec)) {
            $state = array_merge($state, $dec);
        }
    }
    if (!empty($state['enabled']) && (int)$state['expires_at'] > 0 && time() > (int)$state['expires_at']) {
        $state['enabled'] = false;
        $state['code'] = '';
        @file_put_contents($path, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }
    return $state;
}


function findWifiSyncPhpExe(): string
{
    $candidates = [];
    if (defined('PHP_BINARY') && PHP_BINARY) {
        $binDir = dirname(PHP_BINARY);
        $candidates[] = $binDir . DIRECTORY_SEPARATOR . 'php.exe';
        $candidates[] = $binDir . DIRECTORY_SEPARATOR . 'php';
    }
    $appRoot = dirname(__DIR__);
    $candidates[] = $appRoot . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'php.exe';
    $candidates[] = dirname($appRoot) . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'php.exe';
    foreach ($candidates as $cand) {
        if ($cand && is_file($cand)) {
            return $cand;
        }
    }
    return '';
}

function isWifiSyncPortAlive(int $port): bool
{
    if ($port <= 0) {
        return false;
    }
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.35);
    if ($fp) {
        @fclose($fp);
        return true;
    }
    return false;
}

function findFreeWifiSyncPort(): int
{
    for ($p = 8765; $p <= 8795; $p++) {
        $sock = @stream_socket_server("tcp://0.0.0.0:$p", $errno, $errstr);
        if ($sock) {
            @fclose($sock);
            return $p;
        }
    }
    return 0;
}

function stopWifiSyncServer(array &$state): void
{
    $pid = (int)($state['sync_pid'] ?? 0);
    if ($pid > 0 && stripos(PHP_OS, 'WIN') === 0) {
        @exec('taskkill /F /PID ' . $pid . ' > NUL 2>&1');
    } elseif ($pid > 0) {
        @exec('kill -9 ' . $pid . ' > /dev/null 2>&1');
    }
    $state['sync_pid'] = 0;
    $state['sync_port'] = 0;
}

function startWifiSyncServer(int $port): array
{
    $phpExe = findWifiSyncPhpExe();
    if ($phpExe === '') {
        return ['ok' => false, 'error' => 'Не найден файл php/php.exe для запуска Wi-Fi сервера.'];
    }
    $wwwDir = __DIR__;
    $phpDir = dirname($phpExe);
    $iniFile = $phpDir . DIRECTORY_SEPARATOR . 'php.ini';

    $args = [];
    if (is_file($iniFile)) {
        $args[] = '-c';
        $args[] = $iniFile;
    }
    $args[] = '-d';
    $args[] = 'upload_max_filesize=64M';
    $args[] = '-d';
    $args[] = 'post_max_size=64M';
    $args[] = '-d';
    $args[] = 'memory_limit=256M';
    $args[] = '-S';
    $args[] = '0.0.0.0:' . $port;
    $args[] = '-t';
    $args[] = $wwwDir;

    $pid = 0;
    if (stripos(PHP_OS, 'WIN') === 0) {
        $argStr = implode(' ', array_map(function ($a) {
            return '"' . str_replace('"', '\"', $a) . '"';
        }, $args));
        $psArgList = implode(', ', array_map(function ($a) {
            return "'" . str_replace("'", "''", $a) . "'";
        }, $args));
        $psCmd = 'powershell -NoProfile -WindowStyle Hidden -Command "$p = Start-Process -FilePath \'' . str_replace("'", "''", $phpExe) . '\' -ArgumentList ' . $psArgList . ' -WindowStyle Hidden -PassThru; Write-Output $p.Id"';
        $out = @shell_exec($psCmd);
        if (is_string($out) && preg_match('/(\d+)/', trim($out), $m)) {
            $pid = (int)$m[1];
        }
        if ($pid <= 0) {
            $cmd = 'start /B "" "' . $phpExe . '" ' . $argStr . ' > NUL 2>&1';
            $h = @popen($cmd, 'r');
            if (is_resource($h)) {
                @pclose($h);
            }
        }
    } else {
        $argStr = implode(' ', array_map('escapeshellarg', $args));
        $out = @shell_exec(escapeshellarg($phpExe) . ' ' . $argStr . ' > /dev/null 2>&1 & echo $!');
        if (is_string($out) && preg_match('/(\d+)/', trim($out), $m)) {
            $pid = (int)$m[1];
        }
    }

    // Ждём до 1.5 сек, пока порт поднимется
    $alive = false;
    for ($i = 0; $i < 15; $i++) {
        usleep(100000);
        if (isWifiSyncPortAlive($port)) {
            $alive = true;
            break;
        }
    }
    if (!$alive) {
        return ['ok' => false, 'error' => 'Не удалось запустить локальный Wi-Fi сервер на порту ' . $port . '. Проверьте, не блокирует ли его антивирус или брандмауэр.'];
    }
    return ['ok' => true, 'pid' => $pid, 'port' => $port];
}

function writeWifiSyncState(array $config, array $state): void
{
    $path = wifiSyncStatePath($config);
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    @file_put_contents($path, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}

function getLocalLanIps(): array
{
    $ips = [];
    if (function_exists('net_get_interfaces')) {
        $ifaces = @net_get_interfaces();
        if (is_array($ifaces)) {
            foreach ($ifaces as $ifData) {
                if (empty($ifData['up']) || empty($ifData['unicast']) || !is_array($ifData['unicast'])) {
                    continue;
                }
                foreach ($ifData['unicast'] as $u) {
                    if (!empty($u['address']) && filter_var($u['address'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                        $ips[] = $u['address'];
                    }
                }
            }
        }
    }
    $host = @gethostname();
    if ($host) {
        $list = @gethostbynamel($host);
        if (is_array($list)) {
            foreach ($list as $ip) {
                $ips[] = $ip;
            }
        }
    }
    $valid = [];
    foreach (array_unique($ips) as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            continue;
        }
        if (strpos($ip, '127.') === 0 || strpos($ip, '169.254.') === 0) {
            continue;
        }
        $valid[] = $ip;
    }
    usort($valid, function ($a, $b) {
        $score = function ($ip) {
            if (strpos($ip, '192.' . '168.') === 0) return 0;
            if (strpos($ip, '10.') === 0) return 1;
            if (preg_match('/^172\.(1[6-9]|2\d|3[01])\./', $ip)) return 2;
            return 3;
        };
        return $score($a) <=> $score($b);
    });
    return $valid;
}

function verifyWifiSyncRequest(array $config): array
{
    $state = readWifiSyncState($config);
    if (empty($state['enabled']) || empty($state['code'])) {
        respond(['error' => 'Wi-Fi синхронизация на компьютере выключена или истекло время сеанса. Включите её во вкладке «Бэкап и GEDCOM».'], 403);
    }
    $given = (string)($_SERVER['HTTP_X_WIFI_SYNC_CODE'] ?? ($_GET['code'] ?? ($_POST['code'] ?? '')));
    $given = trim($given);
    if ($given === '' || !hash_equals((string)$state['code'], $given)) {
        respond(['error' => 'Неверный код Wi-Fi синхронизации. Проверьте 6-значный код на экране ПК.'], 403);
    }
    $state['expires_at'] = time() + 900;
    writeWifiSyncState($config, $state);
    return $state;
}


$wifiAllowedExternalActions = ['wifi_ping', 'wifi_export', 'wifi_upload_chunk', 'wifi_restore'];
if (!isLocalLoopbackRequest()) {
    if (!in_array($action, $wifiAllowedExternalActions, true)) {
        respond(['error' => 'Внешний доступ разрешён только для Wi-Fi синхронизации.'], 403);
    }
    verifyWifiSyncRequest($config);
}

switch ($action) {
    // 0. Раздача локальных фотографий из %APPDATA%\FamilyArchive\uploads
    case 'media':
        $rawFile = (string)($_GET['file'] ?? '');
        $safeFile = basename(str_replace('\\', '/', $rawFile));
        if ($safeFile === '' || $safeFile === '.' || $safeFile === '..') {
            http_response_code(400);
            exit;
        }
        $uploadDir = rtrim((string)$config['uploads']['dir'], '/\\');
        $fullPath = $uploadDir . DIRECTORY_SEPARATOR . $safeFile;
        if (!is_file($fullPath)) {
            http_response_code(404);
            exit;
        }
        $ext = strtolower(pathinfo($safeFile, PATHINFO_EXTENSION));
        $mimeMap = [
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'webp' => 'image/webp',
            'gif'  => 'image/gif',
            'webm' => 'audio/webm',
            'ogg'  => 'audio/ogg',
            'wav'  => 'audio/wav',
            'mp3'  => 'audio/mpeg',
            'm4a'  => 'audio/mp4',
            'mp4'  => 'audio/mp4',
        ];
        header('Content-Type: ' . ($mimeMap[$ext] ?? 'application/octet-stream'));
        header('Content-Length: ' . (string)filesize($fullPath));
        header('Cache-Control: public, max-age=86400');
        readfile($fullPath);
        exit;

    // 1. Проверка текущей сессии (в десктоп-версии всегда владелец)
    case 'me':
        createAutoDbBackup($pdo, $config, 'startup', false);
        $sec = loadDesktopSecurity($config);
        $reg = loadProfilesRegistry($config);
        $activeId = (string)($config['desktop']['active_profile'] ?? 'default');
        $activeName = (string)($reg['items'][$activeId]['name'] ?? 'Основной архив');
        respond([
            'authenticated'  => true,
            'role'           => 'admin',
            'expires_at'     => null,
            'desktop_mode'   => true,
            'pin_enabled'    => !empty($sec['pin_enabled']),
            'active_profile' => ['id' => $activeId, 'name' => $activeName],
        ]);

    // 2. Вход (автоматически владелец)
    case 'login':
        respond(['authenticated' => true, 'role' => 'admin', 'desktop' => true]);

    // 3. Выход (в десктоп-версии не используется)
    case 'logout':
        respond(['authenticated' => true, 'role' => 'admin', 'desktop' => true]);

    // 4. Получение всего древа (доступно после входа; для временного пароля отдаются только имя+инициалы и год до 1950 / умершим)
    case 'tree':
        $role = validateCurrentSession($pdo);
        if ($role === null) {
            respond(['error' => 'Требуется авторизация (или срок временного пароля истёк).'], 401);
        }
        $persons = $pdo->query('SELECT * FROM persons ORDER BY id ASC')->fetchAll();
        $families = $pdo->query('SELECT * FROM families ORDER BY id ASC')->fetchAll();
        $childrenRows = $pdo->query('SELECT family_id, child_id FROM family_children')->fetchAll();

        $childrenByFamily = [];
        foreach ($childrenRows as $row) {
            $childrenByFamily[(int)$row['family_id']][] = (int)$row['child_id'];
        }
        foreach ($families as $idx => $fam) {
            $families[$idx]['children_ids'] = $childrenByFamily[(int)$fam['id']] ?? [];
        }

        if ($role === 'viewer') {
            $safePersons = [];
            foreach ($persons as $row) {
                $meta = [];
                if (!empty($row['document_links']) && is_string($row['document_links']) && substr(trim($row['document_links']), 0, 1) === '{') {
                    $decoded = json_decode($row['document_links'], true);
                    if (is_array($decoded)) {
                        $meta = $decoded;
                    }
                }
                $isDeceased = trim((string)($row['death_date'] ?? '')) !== ''
                    || !empty($meta['isDeceased'])
                    || trim((string)($meta['deathPlace'] ?? '')) !== ''
                    || trim((string)($meta['buriDate'] ?? '')) !== ''
                    || trim((string)($meta['buriPlace'] ?? '')) !== '';

                $birthYear = extractBirthYear($row['birth_date'] ?? null);
                $showBirthYear = ($birthYear !== null) && ($birthYear < 1950 || $isDeceased);
                $maskedName = formatViewerNameInitials($row, $meta);

                $safePersons[] = [
                    'id'             => (int)$row['id'],
                    'gedcom_id'      => $row['gedcom_id'],
                    'full_name'      => $maskedName,
                    'maiden_name'    => null,
                    'gender'         => $row['gender'],
                    'birth_date'     => $showBirthYear ? (string)$birthYear : null,
                    'death_date'     => null,
                    'birth_place'    => null,
                    'residence'      => null,
                    'occupation'     => null,
                    'biography'      => null,
                    'photo_url'      => null,
                    'document_links' => json_encode([
                        'viewerMasked' => true,
                        'givenName'    => $maskedName,
                        'surname'      => '',
                        'isDeceased'   => $isDeceased,
                    ], JSON_UNESCAPED_UNICODE),
                ];
            }

            $safeFamilies = [];
            foreach ($families as $fam) {
                $safeFamilies[] = [
                    'id'             => (int)$fam['id'],
                    'gedcom_id'      => $fam['gedcom_id'],
                    'husband_id'     => $fam['husband_id'],
                    'wife_id'        => $fam['wife_id'],
                    'children_ids'   => $fam['children_ids'],
                    'marriage_date'  => null,
                    'marriage_place' => null,
                    'notes'          => null,
                ];
            }

            respond([
                'persons'  => $safePersons,
                'families' => $safeFamilies,
            ]);
        }

        respond([
            'persons'  => $persons,
            'families' => $families,
        ]);

    // 5. Создание / обновление карточки персоны (ТОЛЬКО владелец)
    case 'save_person':
        requireAdmin();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $fullName = trim((string)($b['full_name'] ?? ''));
        if ($fullName === '') {
            respond(['error' => 'Укажите ФИО персоны.'], 400);
        }

        $docLinks = $b['document_links'] ?? null;
        if ($docLinks === null && !empty($b['documents']) && is_array($b['documents'])) {
            $docLinks = json_encode($b['documents'], JSON_UNESCAPED_UNICODE);
        }

        $fields = [
            'full_name'      => $fullName,
            'maiden_name'    => $b['maiden_name'] ?? null,
            'gender'         => in_array(($b['gender'] ?? 'M'), ['M', 'F', 'O'], true) ? $b['gender'] : 'M',
            'birth_date'     => $b['birth_date'] ?? null,
            'death_date'     => $b['death_date'] ?? null,
            'birth_place'    => $b['birth_place'] ?? null,
            'residence'      => $b['residence'] ?? null,
            'occupation'     => $b['occupation'] ?? null,
            'biography'      => $b['biography'] ?? null,
            'photo_url'      => $b['photo_url'] ?? null,
            'document_links' => $docLinks,
        ];

        $id = isset($b['id']) ? (int)$b['id'] : 0;
        if ($id > 0) {
            $sql = 'UPDATE persons SET
                full_name = :full_name, maiden_name = :maiden_name, gender = :gender,
                birth_date = :birth_date, death_date = :death_date, birth_place = :birth_place,
                residence = :residence, occupation = :occupation, biography = :biography,
                photo_url = :photo_url, document_links = :document_links, updated_at = CURRENT_TIMESTAMP
                WHERE id = :id';
            $fields['id'] = $id;
            $pdo->prepare($sql)->execute($fields);
            respond(['status' => 'updated', 'id' => $id]);
        } else {
            $fields['gedcom_id'] = !empty($b['gedcom_id']) ? (string)$b['gedcom_id'] : null;
            $sql = 'INSERT INTO persons
                (gedcom_id, full_name, maiden_name, gender, birth_date, death_date, birth_place, residence, occupation, biography, photo_url, document_links)
                VALUES
                (:gedcom_id, :full_name, :maiden_name, :gender, :birth_date, :death_date, :birth_place, :residence, :occupation, :biography, :photo_url, :document_links)';
            $pdo->prepare($sql)->execute($fields);
            respond(['status' => 'created', 'id' => (int)$pdo->lastInsertId()], 201);
        }

    // 6. Удаление карточки (ТОЛЬКО владелец)
    case 'delete_person':
        requireAdmin();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $id = (int)($b['id'] ?? 0);
        if ($id <= 0) {
            respond(['error' => 'Некорректный ID.'], 400);
        }
        $pdo->prepare('DELETE FROM persons WHERE id = ?')->execute([$id]);
        respond(['status' => 'deleted']);

    // 7. Сохранение семейной связи (ТОЛЬКО владелец)
    case 'save_family':
        requireAdmin();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $hRaw = $b['husband_id'] ?? $b['partner1_id'] ?? null;
        $wRaw = $b['wife_id'] ?? $b['partner2_id'] ?? null;
        $hId = !empty($hRaw) ? (int)$hRaw : null;
        $wId = !empty($wRaw) ? (int)$wRaw : null;
        $children = is_array($b['children_ids'] ?? null) ? $b['children_ids'] : [];
        $familyId = isset($b['id']) ? (int)$b['id'] : 0;

        $pdo->beginTransaction();
        try {
            if ($familyId > 0) {
                $pdo->prepare('UPDATE families SET husband_id = ?, wife_id = ?, marriage_date = ?, marriage_place = ?, notes = ? WHERE id = ?')
                    ->execute([$hId, $wId, $b['marriage_date'] ?? null, $b['marriage_place'] ?? null, $b['notes'] ?? null, $familyId]);
                $pdo->prepare('DELETE FROM family_children WHERE family_id = ?')->execute([$familyId]);
            } else {
                $pdo->prepare('INSERT INTO families (husband_id, wife_id, marriage_date, marriage_place, notes) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$hId, $wId, $b['marriage_date'] ?? null, $b['marriage_place'] ?? null, $b['notes'] ?? null]);
                $familyId = (int)$pdo->lastInsertId();
            }

            $stmtChild = $pdo->prepare('INSERT OR IGNORE INTO family_children (family_id, child_id) VALUES (?, ?)');
            foreach ($children as $cid) {
                $cid = (int)$cid;
                if ($cid > 0) {
                    $stmtChild->execute([$familyId, $cid]);
                }
            }
            $pdo->commit();
            respond(['status' => 'saved', 'id' => $familyId]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            respond(['error' => 'Не удалось сохранить связь.'], 500);
        }

    // 8-10. Заявки гостей отключены в автономной настольной версии
    case 'submit_application':
    case 'applications':
    case 'review_application':
        respond(['applications' => [], 'disabled' => true]);

    // 11. Загрузка фотографии в папку uploads/
    case 'upload_photo':
        if (validateCurrentSession($pdo) === null) {
            respond(['error' => 'Требуется авторизация.'], 401);
        }
        if (currentRole() === 'viewer') {
            respond(['error' => 'Временный доступ разрешает только просмотр древа.'], 403);
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        if (empty($_FILES['photo'])) {
            respond(['error' => 'Файл не передан (возможно, размер файла превышает post_max_size в php.ini).'], 400);
        }
        $uploadErr = (int)($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadErr !== UPLOAD_ERR_OK) {
            $errMap = [
                UPLOAD_ERR_INI_SIZE   => 'Файл превышает upload_max_filesize в php.ini.',
                UPLOAD_ERR_FORM_SIZE  => 'Файл превышает допустимый размер формы.',
                UPLOAD_ERR_PARTIAL    => 'Файл загружен только частично.',
                UPLOAD_ERR_NO_FILE    => 'Файл не был выбран.',
                UPLOAD_ERR_NO_TMP_DIR => 'Не найдена временная папка PHP (upload_tmp_dir).',
                UPLOAD_ERR_CANT_WRITE => 'Нет прав на запись во временную папку PHP.',
                UPLOAD_ERR_EXTENSION  => 'Загрузка остановлена расширением PHP.',
            ];
            respond(['error' => $errMap[$uploadErr] ?? ('Ошибка загрузки файла (код ' . $uploadErr . ').')], 400);
        }

        $file = $_FILES['photo'];
        if ($file['size'] > $config['uploads']['max_size_bytes']) {
            respond(['error' => 'Размер фото превышает допустимый лимит (10 МБ).'], 400);
        }

        $mime = '';
        if (class_exists('finfo')) {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = (string)$finfo->file($file['tmp_name']);
        } else {
            $imgInfo = @getimagesize($file['tmp_name']);
            $mime = is_array($imgInfo) ? (string)($imgInfo['mime'] ?? '') : '';
        }
        $allowed = $config['uploads']['allowed_mime'];
        if (!isset($allowed[$mime])) {
            respond(['error' => 'Разрешены только изображения JPG, PNG и WebP.'], 400);
        }

        $uploadDir = (string)$config['uploads']['dir'];
        if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0775, true)) {
            respond(['error' => 'Не удалось создать папку для фото: ' . $uploadDir], 500);
        }

        $filename = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
        $dest = rtrim($uploadDir, "/\\") . DIRECTORY_SEPARATOR . $filename;

        $moved = @move_uploaded_file($file['tmp_name'], $dest);
        if (!$moved) {
            $moved = @copy($file['tmp_name'], $dest);
            if ($moved) {
                @unlink($file['tmp_name']);
            }
        }
        if (!$moved) {
            respond(['error' => 'Не удалось сохранить файл в папку: ' . $uploadDir], 500);
        }

        respond([
            'photo_url' => $config['uploads']['url_prefix'] . $filename,
        ], 201);

    // 12. Пакетный импорт GEDCOM (.ged) в базу данных (ТОЛЬКО владелец)
    case 'import_gedcom':
        requireAdmin();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $personsIn = is_array($b['persons'] ?? null) ? $b['persons'] : [];
        $familiesIn = is_array($b['families'] ?? null) ? $b['families'] : [];
        $mode = (($b['mode'] ?? 'merge') === 'replace') ? 'replace' : 'merge';

        if (count($personsIn) === 0) {
            respond(['error' => 'В файле GEDCOM не найдено ни одной персоны.'], 400);
        }

        createAutoDbBackup($pdo, $config, 'before_gedcom', true);

        // При полной замене безопасно очищаем таблицы (без TRUNCATE, чтобы не требовать права DROP и не конфликтовать с FK)
        if ($mode === 'replace') {
            // applications removed in desktop
            $pdo->exec('DELETE FROM family_children');
            $pdo->exec('DELETE FROM families');
            $pdo->exec('DELETE FROM persons');
            try {
                $pdo->exec("DELETE FROM sqlite_sequence WHERE name IN ('families', 'persons')");
            } catch (Throwable $ignored) {}
        }

        $pdo->beginTransaction();
        try {
            $idMap = [];

            // В режиме merge подхватываем уже существующих персон по gedcom_id
            if ($mode === 'merge') {
                $existingRows = $pdo->query('SELECT id, gedcom_id FROM persons WHERE gedcom_id IS NOT NULL')->fetchAll();
                foreach ($existingRows as $er) {
                    $k = normalizeGedcomKey($er['gedcom_id']);
                    if ($k !== '') {
                        $idMap[$k] = (int)$er['id'];
                    }
                }
            }

            $stmtPerson = $pdo->prepare('INSERT INTO persons
                (gedcom_id, full_name, maiden_name, gender, birth_date, death_date, birth_place, residence, occupation, biography, photo_url, document_links)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');

            $personsCount = 0;
            foreach ($personsIn as $person) {
                $fullName = trim((string)($person['full_name'] ?? ''));
                if ($fullName === '') {
                    $fullName = 'Без имени';
                }
                $gender = in_array(($person['gender'] ?? 'M'), ['M', 'F', 'O'], true) ? $person['gender'] : 'M';
                $docLinks = $person['document_links'] ?? null;
                if ($docLinks === null && !empty($person['documents']) && is_array($person['documents'])) {
                    $docLinks = json_encode($person['documents'], JSON_UNESCAPED_UNICODE);
                }

                $rawGedId = trim((string)($person['gedcom_id'] ?? $person['id'] ?? ''), "@ \t\n\r");
                $normGedId = normalizeGedcomKey($rawGedId);

                if ($mode === 'merge' && $normGedId !== '' && isset($idMap[$normGedId])) {
                    continue;
                }

                $stmtPerson->execute([
                    $rawGedId !== '' ? $rawGedId : null,
                    $fullName,
                    $person['maiden_name'] ?? null,
                    $gender,
                    $person['birth_date'] ?? null,
                    $person['death_date'] ?? null,
                    $person['birth_place'] ?? null,
                    $person['residence'] ?? null,
                    $person['occupation'] ?? null,
                    $person['biography'] ?? null,
                    $person['photo_url'] ?? null,
                    $docLinks,
                ]);
                $newId = (int)$pdo->lastInsertId();
                if ($normGedId !== '') {
                    $idMap[$normGedId] = $newId;
                }
                $personsCount++;
            }

            $stmtFamily = $pdo->prepare('INSERT INTO families (gedcom_id, husband_id, wife_id, marriage_date, marriage_place, notes) VALUES (?, ?, ?, ?, ?, ?)');
            $stmtChild = $pdo->prepare('INSERT OR IGNORE INTO family_children (family_id, child_id) VALUES (?, ?)');

            $familiesCount = 0;
            $childrenLinksCount = 0;
            foreach ($familiesIn as $fam) {
                $rawFamId = trim((string)($fam['gedcom_id'] ?? $fam['id'] ?? ''), "@ \t\n\r");
                $hKey = normalizeGedcomKey($fam['husband_id'] ?? $fam['partner1_gedcom_id'] ?? $fam['partner1_id'] ?? '');
                $wKey = normalizeGedcomKey($fam['wife_id'] ?? $fam['partner2_gedcom_id'] ?? $fam['partner2_id'] ?? '');

                $hId = ($hKey !== '' && isset($idMap[$hKey])) ? $idMap[$hKey] : null;
                $wId = ($wKey !== '' && isset($idMap[$wKey])) ? $idMap[$wKey] : null;

                $rawChildren = $fam['children_ids'] ?? $fam['children_gedcom_ids'] ?? [];
                $childrenKeys = is_array($rawChildren) ? $rawChildren : [];

                $resolvedChildren = [];
                foreach ($childrenKeys as $cKey) {
                    $cNorm = normalizeGedcomKey($cKey);
                    if ($cNorm !== '' && isset($idMap[$cNorm])) {
                        $resolvedChildren[] = $idMap[$cNorm];
                    }
                }

                if ($hId === null && $wId === null && count($resolvedChildren) === 0) {
                    continue;
                }

                $stmtFamily->execute([
                    $rawFamId !== '' ? $rawFamId : null,
                    $hId,
                    $wId,
                    $fam['marriage_date'] ?? null,
                    $fam['marriage_place'] ?? null,
                    $fam['notes'] ?? null,
                ]);
                $famId = (int)$pdo->lastInsertId();
                $familiesCount++;

                foreach ($resolvedChildren as $childDbId) {
                    $stmtChild->execute([$famId, $childDbId]);
                    $childrenLinksCount++;
                }
            }

            $pdo->commit();
            respond([
                'status'               => 'imported',
                'persons_count'        => $personsCount,
                'families_count'       => $familiesCount,
                'children_links_count' => $childrenLinksCount,
            ], 201);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            respond(['error' => 'Ошибка при импорте GEDCOM в базу данных: ' . $e->getMessage()], 500);
        }

    // 13. Полный экспорт проекта одним ZIP-архивом (взаимозаменяем с веб-версией) (ТОЛЬКО владелец)
    case 'wifi_export':
    case 'export_backup':
        requireAdmin();


        try {
            ensureSiteSettingsTable($pdo);
            ensureGalleryTables($pdo);
            ensurePlaceCoordsTable($pdo);
            ensureNotebookTable($pdo);

            $uploadDir = rtrim((string)$config['uploads']['dir'], '/\\');
            $extraZipFiles = [];

            $persons = $pdo->query('SELECT * FROM persons ORDER BY id ASC')->fetchAll();
            foreach ($persons as &$pRow) {
                if (!empty($pRow['photo_url'])) {
                    $pRow['photo_url'] = normalizeBackupMediaRef((string)$pRow['photo_url'], $uploadDir, $extraZipFiles, false);
                }
            }
            unset($pRow);

            $families = $pdo->query('SELECT * FROM families ORDER BY id ASC')->fetchAll();
            $familyChildren = $pdo->query('SELECT * FROM family_children ORDER BY family_id ASC, child_id ASC')->fetchAll();
            $applications = [];
            $siteSettingsRows = $pdo->query('SELECT setting_key, setting_value FROM site_settings ORDER BY setting_key ASC')->fetchAll();

            $galleryItemsRows = $pdo->query('SELECT * FROM gallery_items ORDER BY id ASC')->fetchAll();
            foreach ($galleryItemsRows as &$gRow) {
                if (!empty($gRow['image_url'])) {
                    $gRow['image_url'] = normalizeBackupMediaRef((string)$gRow['image_url'], $uploadDir, $extraZipFiles, false) ?? '';
                }
            }
            unset($gRow);

            $galleryTagsRows = $pdo->query('SELECT * FROM gallery_person_tags ORDER BY id ASC')->fetchAll();
            $placeCoordsRows = $pdo->query('SELECT * FROM place_coords ORDER BY place_key ASC')->fetchAll();
            $notebookNotesRows = $pdo->query('SELECT * FROM notebook_notes ORDER BY id ASC')->fetchAll();
            foreach ($notebookNotesRows as &$nRow) {
                if (!empty($nRow['audio_file'])) {
                    $nRow['audio_file'] = basename(str_replace('\\', '/', (string)$nRow['audio_file']));
                }
            }
            unset($nRow);

            $backupPayload = [
                'app'         => 'family-archive',
                'version'     => 4,
                'exported_at' => date('c'),
                'tables'      => [
                    'persons'             => $persons,
                    'families'            => $families,
                    'family_children'     => $familyChildren,
                    'applications'        => $applications,
                    'site_settings'       => $siteSettingsRows,
                    'gallery_items'       => $galleryItemsRows,
                    'gallery_person_tags' => $galleryTagsRows,
                    'place_coords'        => $placeCoordsRows,
                    'notebook_notes'      => $notebookNotesRows,
                ],
            ];

            $tmpDir = sys_get_temp_dir();
            if (!is_dir($tmpDir) || !is_writable($tmpDir)) {
                $tmpDir = $uploadDir;
                if (!is_dir($tmpDir)) {
                    mkdir($tmpDir, 0755, true);
                }
            }
            $tmpZip = tempnam($tmpDir, 'family_bak_');
            if ($tmpZip === false) {
                respond(['error' => 'Не удалось создать временный файл архива на сервере.'], 500);
            }

            $zip = class_exists('ZipArchive') ? new ZipArchive() : new DesktopZipArchive();
            if ($zip->open($tmpZip, DesktopZipArchive::OVERWRITE) !== true) {
                @unlink($tmpZip);
                respond(['error' => 'Не удалось открыть ZIP-архив для записи.'], 500);
            }

            $zip->addFromString('backup.json', json_encode($backupPayload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            $allowedPhotoExt = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'webm', 'ogg', 'wav', 'mp3', 'm4a'];
            $addedZipEntries = [];
            if (is_dir($uploadDir)) {
                $items = scandir($uploadDir);
                if (is_array($items)) {
                    foreach ($items as $item) {
                        if ($item === '.' || $item === '..' || strpos($item, '.') === 0) {
                            continue;
                        }
                        $fullPath = $uploadDir . '/' . $item;
                        if (!is_file($fullPath)) {
                            continue;
                        }
                        $ext = strtolower(pathinfo($item, PATHINFO_EXTENSION));
                        if (in_array($ext, $allowedPhotoExt, true)) {
                            $entry = 'uploads/' . $item;
                            $zip->addFile($fullPath, $entry);
                            $addedZipEntries[$entry] = true;
                        }
                    }
                }
            }
            foreach ($extraZipFiles as $entryName => $binData) {
                if (!isset($addedZipEntries[$entryName])) {
                    $zip->addFromString($entryName, $binData);
                    $addedZipEntries[$entryName] = true;
                }
            }

            $zip->close();

            if ($action === 'wifi_export') {
                $st = readWifiSyncState($config);
                if (!empty($st['enabled'])) {
                    $st['last_sync_at'] = time();
                    $st['last_sync_direction'] = 'to_mobile';
                    writeWifiSyncState($config, $st);
                }
            }
            $downloadName = 'family-archive-' . date('Y-m-d') . '.zip';
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . $downloadName . '"');
            header('Content-Length: ' . (string)filesize($tmpZip));
            header('Cache-Control: no-store, no-cache, must-revalidate');
            readfile($tmpZip);
            @unlink($tmpZip);
            exit;
        } catch (Throwable $e) {
            respond(['error' => 'Ошибка формирования резервной копии: ' . $e->getMessage()], 500);
        }

    // 14. Загрузка фрагмента (чанка) ZIP-архива для восстановления (ТОЛЬКО владелец)
    case 'wifi_upload_chunk':
    case 'restore_upload_chunk':
        requireAdmin();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }

        $uploadId = (string)($_POST['upload_id'] ?? '');
        $chunkIndex = isset($_POST['chunk_index']) ? (int)$_POST['chunk_index'] : -1;
        $chunkData = false;

        if ($uploadId !== '' && !empty($_FILES['chunk']) && $_FILES['chunk']['error'] === UPLOAD_ERR_OK) {
            $chunkData = file_get_contents($_FILES['chunk']['tmp_name']);
        } else {
            $b = getJsonBody();
            if (!empty($b)) {
                $uploadId = (string)($b['upload_id'] ?? '');
                $chunkIndex = isset($b['chunk_index']) ? (int)$b['chunk_index'] : -1;
                if (isset($b['chunk_b64']) && is_string($b['chunk_b64'])) {
                    $chunkData = base64_decode($b['chunk_b64'], true);
                }
            }
        }

        if (!preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $uploadId) || $chunkIndex < 0) {
            respond(['error' => 'Некорректные параметры загрузки архива.'], 400);
        }
        if ($chunkData === false) {
            respond(['error' => 'Фрагмент архива не получен или повреждён.'], 400);
        }

        $tmpDir = sys_get_temp_dir();
        if (!is_dir($tmpDir) || !is_writable($tmpDir)) {
            $tmpDir = rtrim((string)$config['uploads']['dir'], '/\\');
            if (!is_dir($tmpDir)) {
                mkdir($tmpDir, 0755, true);
            }
        }
        $partPath = rtrim($tmpDir, '/\\') . '/family_restore_' . $uploadId . '.zip';

        $flags = ($chunkIndex === 0) ? 0 : FILE_APPEND;
        if (file_put_contents($partPath, $chunkData, $flags) === false) {
            respond(['error' => 'Не удалось сохранить фрагмент архива на сервере.'], 500);
        }

        respond([
            'ok'             => true,
            'received_chunk' => $chunkIndex,
        ]);

    // 15. Применение загруженного ZIP-архива резервной копии (ТОЛЬКО владелец)
    case 'wifi_restore':
    case 'restore_backup':
        requireAdmin();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }


        $b = getJsonBody();
        $uploadId = (string)($b['upload_id'] ?? '');
        if (!preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $uploadId)) {
            respond(['error' => 'Некорректный идентификатор загрузки.'], 400);
        }

        $tmpDir = sys_get_temp_dir();
        if (!is_dir($tmpDir) || !is_writable($tmpDir)) {
            $tmpDir = rtrim((string)$config['uploads']['dir'], '/\\');
        }
        $zipPath = rtrim($tmpDir, '/\\') . '/family_restore_' . $uploadId . '.zip';
        if (!is_file($zipPath)) {
            respond(['error' => 'Файл резервной копии не найден на сервере.'], 404);
        }

        $zip = class_exists('ZipArchive') ? new ZipArchive() : new DesktopZipArchive();
        if ($zip->open($zipPath) !== true) {
            @unlink($zipPath);
            respond(['error' => 'Не удалось открыть ZIP-архив. Проверьте, что файл не повреждён.'], 400);
        }

        $jsonRaw = $zip->getFromName('backup.json');
        if ($jsonRaw === false) {
            $zip->close();
            @unlink($zipPath);
            respond(['error' => 'В архиве отсутствует файл backup.json. Это не резервная копия сайта.'], 400);
        }

        $backup = json_decode($jsonRaw, true);
        if (!is_array($backup) || !in_array(($backup['app'] ?? ''), ['kizin-family-archive', 'family-archive'], true) || !is_array($backup['tables'] ?? null)) {
            $zip->close();
            @unlink($zipPath);
            respond(['error' => 'Неверный формат файла backup.json внутри архива.'], 400);
        }

        $tables = $backup['tables'];
        $personsIn = is_array($tables['persons'] ?? null) ? $tables['persons'] : [];
        $familiesIn = is_array($tables['families'] ?? null) ? $tables['families'] : [];
        $fcIn = is_array($tables['family_children'] ?? null) ? $tables['family_children'] : [];
        $appsIn = is_array($tables['applications'] ?? null) ? $tables['applications'] : [];
        $settingsIn = is_array($tables['site_settings'] ?? null) ? $tables['site_settings'] : null;
        $galleryIn = is_array($tables['gallery_items'] ?? null) ? $tables['gallery_items'] : null;
        $galleryTagsIn = is_array($tables['gallery_person_tags'] ?? null) ? $tables['gallery_person_tags'] : null;
        $placeCoordsIn = is_array($tables['place_coords'] ?? null) ? $tables['place_coords'] : null;
        $notesIn = is_array($tables['notebook_notes'] ?? null) ? $tables['notebook_notes'] : null;

        $uploadDir = rtrim((string)$config['uploads']['dir'], '/\\');
        if (!is_dir($uploadDir)) {
            @mkdir($uploadDir, 0775, true);
        }
        $dummyZip = null;

        try {
            if ($settingsIn !== null) {
                ensureSiteSettingsTable($pdo);
            }
            if ($galleryIn !== null) {
                ensureGalleryTables($pdo);
            }
            if ($placeCoordsIn !== null) {
                ensurePlaceCoordsTable($pdo);
            }
            createAutoDbBackup($pdo, $config, 'before_restore', true);
            $pdo->exec('PRAGMA foreign_keys = OFF');
            $pdo->beginTransaction();
            $pdo->exec('DELETE FROM family_children');
            $pdo->exec('DELETE FROM families');
            $pdo->exec('DELETE FROM persons');

            $stmtP = $pdo->prepare('INSERT INTO persons (id, gedcom_id, full_name, maiden_name, gender, birth_date, death_date, birth_place, residence, occupation, biography, photo_url, document_links, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($personsIn as $row) {
                $normPhoto = normalizeBackupMediaRef($row['photo_url'] ?? null, $uploadDir, $dummyZip, true);
                $stmtP->execute([
                    (int)$row['id'],
                    $row['gedcom_id'] ?? null,
                    (string)($row['full_name'] ?? 'Без имени'),
                    $row['maiden_name'] ?? null,
                    in_array(($row['gender'] ?? 'M'), ['M', 'F', 'O'], true) ? $row['gender'] : 'M',
                    $row['birth_date'] ?? null,
                    $row['death_date'] ?? null,
                    $row['birth_place'] ?? null,
                    $row['residence'] ?? null,
                    $row['occupation'] ?? null,
                    $row['biography'] ?? null,
                    $normPhoto,
                    $row['document_links'] ?? null,
                    normalizeSqlDatetime($row['created_at'] ?? null, false),
                    normalizeSqlDatetime($row['updated_at'] ?? null, true),
                ]);
            }

            $stmtF = $pdo->prepare('INSERT INTO families (id, gedcom_id, husband_id, wife_id, marriage_date, marriage_place, notes, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($familiesIn as $row) {
                $stmtF->execute([
                    (int)$row['id'],
                    $row['gedcom_id'] ?? null,
                    isset($row['husband_id']) && $row['husband_id'] !== null ? (int)$row['husband_id'] : null,
                    isset($row['wife_id']) && $row['wife_id'] !== null ? (int)$row['wife_id'] : null,
                    $row['marriage_date'] ?? null,
                    $row['marriage_place'] ?? null,
                    $row['notes'] ?? null,
                    $row['created_at'] ?? date('Y-m-d H:i:s'),
                ]);
            }

            $stmtFC = $pdo->prepare('INSERT OR IGNORE INTO family_children (family_id, child_id) VALUES (?, ?)');
            foreach ($fcIn as $row) {
                $stmtFC->execute([(int)$row['family_id'], (int)$row['child_id']]);
            }

            // applications не используются в автономной настольной версии

            if ($settingsIn !== null) {
                $pdo->exec('DELETE FROM site_settings');
                $stmtS = $pdo->prepare('INSERT INTO site_settings (setting_key, setting_value) VALUES (?, ?)');
                foreach ($settingsIn as $sRow) {
                    $sk = trim((string)($sRow['setting_key'] ?? ''));
                    if ($sk !== '') {
                        $stmtS->execute([$sk, $sRow['setting_value'] ?? '']);
                    }
                }
            }

            if ($galleryIn !== null) {
                $pdo->exec('DELETE FROM gallery_person_tags');
                $pdo->exec('DELETE FROM gallery_items');
                $stmtGI = $pdo->prepare('INSERT INTO gallery_items (id, title, folder, tags, year_taken, description, image_url, uploaded_by, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                foreach ($galleryIn as $gRow) {
                    $gFolder = ($gRow['folder'] ?? 'photo') === 'document' ? 'document' : 'photo';
                    $gStatus = in_array(($gRow['status'] ?? 'approved'), ['approved', 'pending', 'rejected'], true) ? $gRow['status'] : 'approved';
                    $stmtGI->execute([
                        (int)$gRow['id'],
                        (string)($gRow['title'] ?? 'Без названия'),
                        $gFolder,
                        $gRow['tags'] ?? null,
                        $gRow['year_taken'] ?? null,
                        $gRow['description'] ?? null,
                        (normalizeBackupMediaRef($gRow['image_url'] ?? null, $uploadDir, $dummyZip, true) ?? ''),
                        $gRow['uploaded_by'] ?? null,
                        $gStatus,
                        $gRow['created_at'] ?? date('Y-m-d H:i:s'),
                    ]);
                }
                if ($galleryTagsIn !== null) {
                    $stmtGT = $pdo->prepare('INSERT INTO gallery_person_tags (id, gallery_item_id, person_id, x_pct, y_pct, w_pct, h_pct, note, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
                    foreach ($galleryTagsIn as $tRow) {
                        $stmtGT->execute([
                            (int)$tRow['id'],
                            (int)$tRow['gallery_item_id'],
                            (int)$tRow['person_id'],
                            $tRow['x_pct'] !== null ? (float)$tRow['x_pct'] : null,
                            $tRow['y_pct'] !== null ? (float)$tRow['y_pct'] : null,
                            $tRow['w_pct'] !== null ? (float)$tRow['w_pct'] : null,
                            $tRow['h_pct'] !== null ? (float)$tRow['h_pct'] : null,
                            $tRow['note'] ?? null,
                            $tRow['created_at'] ?? date('Y-m-d H:i:s'),
                        ]);
                    }
                }
            }

            if ($placeCoordsIn !== null) {
                $pdo->exec('DELETE FROM place_coords');
                $stmtPC = $pdo->prepare('INSERT INTO place_coords (place_key, place_name, lat, lon, source, updated_at) VALUES (?, ?, ?, ?, ?, ?)');
                foreach ($placeCoordsIn as $pcRow) {
                    $pk = trim((string)($pcRow['place_key'] ?? ''));
                    if ($pk !== '') {
                        $stmtPC->execute([
                            $pk,
                            (string)($pcRow['place_name'] ?? $pk),
                            (float)($pcRow['lat'] ?? 0),
                            (float)($pcRow['lon'] ?? 0),
                            (string)($pcRow['source'] ?? 'manual'),
                            normalizeSqlDatetime($pcRow['updated_at'] ?? null, false),
                        ]);
                    }
                }
            }

            if ($notesIn !== null) {
                ensureNotebookTable($pdo);
                $pdo->exec('DELETE FROM notebook_notes');
                $stmtNB = $pdo->prepare('INSERT INTO notebook_notes (id, title, body, tags, person_id, audio_file, audio_duration, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
                foreach ($notesIn as $nRow) {
                    $af = !empty($nRow['audio_file']) ? basename(str_replace('\\', '/', (string)$nRow['audio_file'])) : null;
                    $stmtNB->execute([
                        (int)$nRow['id'],
                        (string)($nRow['title'] ?? 'Без названия'),
                        (string)($nRow['body'] ?? ''),
                        (string)($nRow['tags'] ?? ''),
                        isset($nRow['person_id']) && $nRow['person_id'] !== null && $nRow['person_id'] !== '' ? (int)$nRow['person_id'] : null,
                        $af,
                        (int)($nRow['audio_duration'] ?? 0),
                        normalizeSqlDatetime($nRow['created_at'] ?? null, false),
                        normalizeSqlDatetime($nRow['updated_at'] ?? null, false),
                    ]);
                }
            }

            $pdo->commit();
            $pdo->exec('PRAGMA foreign_keys = ON');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $pdo->exec('PRAGMA foreign_keys = ON');
            $zip->close();
            @unlink($zipPath);
            respond(['error' => 'Ошибка восстановления базы данных: ' . $e->getMessage()], 500);
        }

        // Восстановление фотографий и аудио из uploads/ внутри архива
        $allowedPhotoExt = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'webm', 'ogg', 'wav', 'mp3', 'm4a'];
        $existingItems = scandir($uploadDir);
        if (is_array($existingItems)) {
            foreach ($existingItems as $item) {
                if ($item === '.' || $item === '..' || strpos($item, '.') === 0 || strpos($item, 'bak_') === 0) {
                    continue;
                }
                $ext = strtolower(pathinfo($item, PATHINFO_EXTENSION));
                $fullPath = $uploadDir . '/' . $item;
                if (is_file($fullPath) && in_array($ext, $allowedPhotoExt, true)) {
                    @unlink($fullPath);
                }
            }
        }

        $photosCount = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entryName = $zip->getNameIndex($i);
            if (!is_string($entryName) || strpos($entryName, 'uploads/') !== 0) {
                continue;
            }
            $base = basename($entryName);
            if ($base === '' || strpos($base, '.') === 0) {
                continue;
            }
            $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
            if (!in_array($ext, $allowedPhotoExt, true)) {
                continue;
            }
            $content = $zip->getFromIndex($i);
            if ($content !== false) {
                if (file_put_contents($uploadDir . '/' . $base, $content) !== false) {
                    $photosCount++;
                }
            }
        }

        $zip->close();
        @unlink($zipPath);

        if ($action === 'wifi_restore') {
            $st = readWifiSyncState($config);
            if (!empty($st['enabled'])) {
                $st['last_sync_at'] = time();
                $st['last_sync_direction'] = 'from_mobile';
                writeWifiSyncState($config, $st);
            }
        }
        respond([
            'status'             => 'restored',
            'persons_count'      => count($personsIn),
            'families_count'     => count($familiesIn),
            'applications_count' => count($appsIn),
            'photos_count'       => $photosCount,
        ]);

    // 16. Получить настройки оформления сайта (публичный GET для экрана входа)
    case 'site_settings':
        try {
            ensureSiteSettingsTable($pdo);
            $rows = $pdo->query('SELECT setting_key, setting_value FROM site_settings')->fetchAll();
            $settings = [];
            foreach ($rows as $r) {
                $settings[$r['setting_key']] = (string)($r['setting_value'] ?? '');
            }
            respond(['settings' => $settings]);
        } catch (Throwable $e) {
            respond(['settings' => []]);
        }

    // 17. Сохранить настройки оформления сайта (ТОЛЬКО владелец)
    case 'save_site_settings':
        requireAdmin();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $incoming = is_array($b['settings'] ?? null) ? $b['settings'] : $b;
        try {
            ensureSiteSettingsTable($pdo);
            $stmtUp = $pdo->prepare(
                'INSERT INTO site_settings (setting_key, setting_value) VALUES (?, ?)
                 ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value, updated_at = CURRENT_TIMESTAMP'
            );
            $saved = [];
            foreach ($allowedSettingKeys as $key) {
                if (array_key_exists($key, $incoming)) {
                    $val = trim((string)$incoming[$key]);
                    $stmtUp->execute([$key, $val]);
                    $saved[$key] = $val;
                }
            }
            respond(['status' => 'saved', 'settings' => $saved]);
        } catch (Throwable $e) {
            respond(['error' => 'Не удалось сохранить настройки сайта: ' . $e.getMessage()], 500);
        }

    // 18-20. Временные пароли отключены в автономной настольной версии
    case 'temp_passwords':
    case 'create_temp_password':
    case 'revoke_temp_password':
        respond(['temp_passwords' => [], 'disabled' => true]);

    // 21. Получить элементы галереи и отметки людей (admin и guest; viewer запрещён)
    case 'gallery_items':
        $role = validateCurrentSession($pdo);
        if ($role === null) {
            respond(['error' => 'Требуется авторизация.'], 401);
        }
        if ($role === 'viewer') {
            respond(['error' => 'Галерея недоступна в режиме временного просмотра.'], 403);
        }
        try {
            ensureGalleryTables($pdo);
            if ($role === 'admin') {
                $items = $pdo->query("SELECT * FROM gallery_items WHERE status <> 'rejected' ORDER BY id DESC")->fetchAll();
            } else {
                $items = $pdo->query("SELECT * FROM gallery_items WHERE status = 'approved' ORDER BY id DESC")->fetchAll();
            }
            $tagsRows = $pdo->query('SELECT * FROM gallery_person_tags ORDER BY id ASC')->fetchAll();
            $tagsByItem = [];
            foreach ($tagsRows as $tr) {
                $iid = (int)$tr['gallery_item_id'];
                $tagsByItem[$iid][] = [
                    'id'              => (int)$tr['id'],
                    'gallery_item_id' => $iid,
                    'person_id'       => (int)$tr['person_id'],
                    'x_pct'           => $tr['x_pct'] !== null ? (float)$tr['x_pct'] : null,
                    'y_pct'           => $tr['y_pct'] !== null ? (float)$tr['y_pct'] : null,
                    'w_pct'           => $tr['w_pct'] !== null ? (float)$tr['w_pct'] : null,
                    'h_pct'           => $tr['h_pct'] !== null ? (float)$tr['h_pct'] : null,
                    'note'            => $tr['note'] ?? '',
                ];
            }
            foreach ($items as &$it) {
                $iid = (int)$it['id'];
                $it['id'] = $iid;
                $it['person_tags'] = $tagsByItem[$iid] ?? [];
            }
            unset($it);
            respond(['items' => $items]);
        } catch (Throwable $e) {
            respond(['error' => 'Ошибка загрузки галереи: ' . $e->getMessage()], 500);
        }

    // 22. Добавить или обновить фото/документ в галерее (владелец сразу approved, родственник — pending на модерацию)
    case 'save_gallery_item':
        $role = validateCurrentSession($pdo);
        if ($role === null) {
            respond(['error' => 'Требуется авторизация.'], 401);
        }
        if ($role === 'viewer') {
            respond(['error' => 'Загрузка в галерею недоступна в режиме временного просмотра.'], 403);
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $id = isset($b['id']) ? (int)$b['id'] : 0;
        if ($id > 0 && $role !== 'admin') {
            respond(['error' => 'Редактировать записи галереи может только владелец архива.'], 403);
        }
        $title = trim((string)($b['title'] ?? ''));
        $imageUrl = trim((string)($b['image_url'] ?? ''));
        if ($title === '' || $imageUrl === '') {
            respond(['error' => 'Укажите название и загрузите изображение.'], 400);
        }
        $folder = ($b['folder'] ?? 'photo') === 'document' ? 'document' : 'photo';
        $tags = trim((string)($b['tags'] ?? ''));
        $yearTaken = trim((string)($b['year_taken'] ?? ''));
        $description = trim((string)($b['description'] ?? ''));
        $uploadedBy = trim((string)($b['uploaded_by'] ?? ''));
        $status = $role === 'admin' ? 'approved' : 'pending';
        if ($role === 'admin' && !empty($b['status']) && in_array($b['status'], ['approved', 'pending', 'rejected'], true)) {
            $status = $b['status'];
        }

        try {
            ensureGalleryTables($pdo);
            $pdo->beginTransaction();
            if ($id > 0) {
                $stmt = $pdo->prepare('UPDATE gallery_items SET title = ?, folder = ?, tags = ?, year_taken = ?, description = ?, image_url = ?, uploaded_by = ?, status = ? WHERE id = ?');
                $stmt->execute([
                    $title,
                    $folder,
                    $tags !== '' ? $tags : null,
                    $yearTaken !== '' ? $yearTaken : null,
                    $description !== '' ? $description : null,
                    $imageUrl,
                    $uploadedBy !== '' ? $uploadedBy : null,
                    $status,
                    $id,
                ]);
                $itemId = $id;
            } else {
                $stmt = $pdo->prepare('INSERT INTO gallery_items (title, folder, tags, year_taken, description, image_url, uploaded_by, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                $stmt->execute([
                    $title,
                    $folder,
                    $tags !== '' ? $tags : null,
                    $yearTaken !== '' ? $yearTaken : null,
                    $description !== '' ? $description : null,
                    $imageUrl,
                    $uploadedBy !== '' ? $uploadedBy : null,
                    $status,
                ]);
                $itemId = (int)$pdo->lastInsertId();
            }

            if (array_key_exists('person_tags', $b) && is_array($b['person_tags'])) {
                $pdo->prepare('DELETE FROM gallery_person_tags WHERE gallery_item_id = ?')->execute([$itemId]);
                $stmtPT = $pdo->prepare('INSERT INTO gallery_person_tags (gallery_item_id, person_id, x_pct, y_pct, w_pct, h_pct, note) VALUES (?, ?, ?, ?, ?, ?, ?)');
                foreach ($b['person_tags'] as $pt) {
                    $pid = (int)($pt['person_id'] ?? 0);
                    if ($pid <= 0) {
                        continue;
                    }
                    $stmtPT->execute([
                        $itemId,
                        $pid,
                        isset($pt['x_pct']) && $pt['x_pct'] !== null && $pt['x_pct'] !== '' ? (float)$pt['x_pct'] : null,
                        isset($pt['y_pct']) && $pt['y_pct'] !== null && $pt['y_pct'] !== '' ? (float)$pt['y_pct'] : null,
                        isset($pt['w_pct']) && $pt['w_pct'] !== null && $pt['w_pct'] !== '' ? (float)$pt['w_pct'] : null,
                        isset($pt['h_pct']) && $pt['h_pct'] !== null && $pt['h_pct'] !== '' ? (float)$pt['h_pct'] : null,
                        !empty($pt['note']) ? trim((string)$pt['note']) : null,
                    ]);
                }
            }
            $pdo->commit();
            respond(['status' => $status, 'id' => $itemId], 201);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            respond(['error' => 'Ошибка сохранения в галерею: ' . $e->getMessage()], 500);
        }

    // 23. Сохранить отметки лиц и привязки персон к фото/документу (ТОЛЬКО владелец)
    case 'save_gallery_person_tags':
        requireAdmin();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $itemId = (int)($b['gallery_item_id'] ?? 0);
        $tagsIn = is_array($b['person_tags'] ?? null) ? $b['person_tags'] : [];
        if ($itemId <= 0) {
            respond(['error' => 'Не указан элемент галереи.'], 400);
        }
        try {
            ensureGalleryTables($pdo);
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM gallery_person_tags WHERE gallery_item_id = ?')->execute([$itemId]);
            $stmtPT = $pdo->prepare('INSERT INTO gallery_person_tags (gallery_item_id, person_id, x_pct, y_pct, w_pct, h_pct, note) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ($tagsIn as $pt) {
                $pid = (int)($pt['person_id'] ?? 0);
                if ($pid <= 0) {
                    continue;
                }
                $stmtPT->execute([
                    $itemId,
                    $pid,
                    isset($pt['x_pct']) && $pt['x_pct'] !== null && $pt['x_pct'] !== '' ? (float)$pt['x_pct'] : null,
                    isset($pt['y_pct']) && $pt['y_pct'] !== null && $pt['y_pct'] !== '' ? (float)$pt['y_pct'] : null,
                    isset($pt['w_pct']) && $pt['w_pct'] !== null && $pt['w_pct'] !== '' ? (float)$pt['w_pct'] : null,
                    isset($pt['h_pct']) && $pt['h_pct'] !== null && $pt['h_pct'] !== '' ? (float)$pt['h_pct'] : null,
                    !empty($pt['note']) ? trim((string)$pt['note']) : null,
                ]);
            }
            $pdo->commit();
            respond(['status' => 'saved', 'gallery_item_id' => $itemId]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            respond(['error' => 'Ошибка сохранения отметок: ' . $e->getMessage()], 500);
        }

    // 24. Модерация элемента галереи (одобрить / отклонить) (ТОЛЬКО владелец)
    case 'review_gallery_item':
        requireAdmin();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $id = (int)($b['id'] ?? 0);
        $status = in_array(($b['status'] ?? ''), ['approved', 'rejected'], true) ? $b['status'] : '';
        if ($id <= 0 || $status === '') {
            respond(['error' => 'Некорректные параметры модерации галереи.'], 400);
        }
        try {
            ensureGalleryTables($pdo);
            $pdo->prepare('UPDATE gallery_items SET status = ? WHERE id = ?')->execute([$status, $id]);
            respond(['status' => $status, 'id' => $id]);
        } catch (Throwable $e) {
            respond(['error' => 'Ошибка модерации галереи: ' . $e->getMessage()], 500);
        }

    // 25. Удалить элемент галереи (ТОЛЬКО владелец)
    case 'delete_gallery_item':
        requireAdmin();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $id = (int)($b['id'] ?? 0);
        if ($id <= 0) {
            respond(['error' => 'Некорректный ID элемента галереи.'], 400);
        }
        try {
            ensureGalleryTables($pdo);
            $pdo->prepare('DELETE FROM gallery_items WHERE id = ?')->execute([$id]);
            respond(['status' => 'deleted', 'id' => $id]);
        } catch (Throwable $e) {
            respond(['error' => 'Ошибка удаления из галереи: ' . $e->getMessage()], 500);
        }

    // 18b. Полная очистка древа для старта с нуля или загрузки своего GEDCOM (ТОЛЬКО владелец)
    case 'clear_tree':
        requireAdmin();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $clearApps = !empty($b['clear_applications']);
        $clearPhotos = !empty($b['clear_photos']);
        try {
            createAutoDbBackup($pdo, $config, 'before_clear', true);
            $pdo->exec('PRAGMA foreign_keys = OFF');
            $pdo->beginTransaction();
            // applications removed in desktop
            if ($clearPhotos) {
                ensureGalleryTables($pdo);
                $pdo->exec('DELETE FROM gallery_person_tags');
                $pdo->exec('DELETE FROM gallery_items');
            }
            $pdo->exec('DELETE FROM family_children');
            $pdo->exec('DELETE FROM families');
            $pdo->exec('DELETE FROM persons');
            ensureSiteSettingsTable($pdo);
            $stmtSet = $pdo->prepare(
                'INSERT INTO site_settings (setting_key, setting_value) VALUES (?, ?)
                 ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value, updated_at = CURRENT_TIMESTAMP'
            );
            foreach (['pageTitle', 'authTitle', 'siteTitle', 'footerLeft'] as $sk) {
                $stmtSet->execute([$sk, 'Семейный Архив']);
            }
            $pdo->commit();
            $pdo->exec('PRAGMA foreign_keys = ON');

            if ($clearPhotos) {
                $uploadDir = rtrim((string)$config['uploads']['dir'], '/\\');
                $allowedPhotoExt = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'webm', 'ogg', 'wav', 'mp3', 'm4a'];
                if (is_dir($uploadDir)) {
                    $items = scandir($uploadDir);
                    if (is_array($items)) {
                        foreach ($items as $item) {
                            if ($item === '.' || $item === '..' || strpos($item, '.') === 0) {
                                continue;
                            }
                            $ext = strtolower(pathinfo($item, PATHINFO_EXTENSION));
                            $fullPath = $uploadDir . '/' . $item;
                            if (is_file($fullPath) && in_array($ext, $allowedPhotoExt, true)) {
                                @unlink($fullPath);
                            }
                        }
                    }
                }
            }

            respond(['status' => 'cleared']);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $pdo->exec('PRAGMA foreign_keys = ON');
            respond(['error' => 'Ошибка очистки базы данных: ' . $e->getMessage()], 500);
        }

    // 27. Список автоматических резервных копий archive.db
    case 'db_backups':
        $backupsDir = (string)($config['desktop']['backups_dir'] ?? '');
        $list = [];
        if ($backupsDir !== '' && is_dir($backupsDir)) {
            $files = glob($backupsDir . DIRECTORY_SEPARATOR . 'archive_*.db') ?: [];
            usort($files, function ($a, $b) {
                return filemtime($b) <=> filemtime($a);
            });
            foreach ($files as $f) {
                $list[] = [
                    'filename' => basename($f),
                    'size'     => (int)@filesize($f),
                    'mtime'    => date('Y-m-d H:i:s', (int)@filemtime($f)),
                ];
            }
        }
        respond(['backups' => $list]);

    // 28. Создать снимок базы вручную
    case 'create_db_backup':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $fname = createAutoDbBackup($pdo, $config, 'manual', true);
        if (!$fname) {
            respond(['error' => 'Не удалось создать снимок базы данных.'], 500);
        }
        respond(['status' => 'created', 'filename' => $fname]);

    // 29. Восстановить базу из автоматического снимка
    case 'restore_db_backup':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $fname = basename((string)($b['filename'] ?? ''));
        $backupsDir = (string)($config['desktop']['backups_dir'] ?? '');
        $dbPath = (string)($config['db']['path'] ?? '');
        if ($fname === '' || strpos($fname, 'archive_') !== 0 || substr($fname, -3) !== '.db') {
            respond(['error' => 'Некорректное имя файла снимка.'], 400);
        }
        $src = rtrim($backupsDir, '/\\') . DIRECTORY_SEPARATOR . $fname;
        if (!is_file($src)) {
            respond(['error' => 'Файл снимка не найден.'], 404);
        }
        createAutoDbBackup($pdo, $config, 'before_snapshot_restore', true);
        try {
            $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE);');
        } catch (Throwable $e) {
        }
        $pdo = null;
        // Удаляем WAL/SHM файлы перед заменой базы
        @unlink($dbPath . '-wal');
        @unlink($dbPath . '-shm');
        if (!@copy($src, $dbPath)) {
            respond(['error' => 'Не удалось восстановить файл базы данных.'], 500);
        }
        respond(['status' => 'restored', 'filename' => $fname]);

    // 30. Профили (несколько независимых архивов)
    case 'profiles':
        $reg = loadProfilesRegistry($config);
        $activeId = (string)($reg['active'] ?? 'default');
        $dataDir = (string)($config['desktop']['data_dir'] ?? '');
        $out = [];
        foreach (($reg['items'] ?? []) as $pid => $item) {
            $pDir = ($pid === 'default') ? $dataDir : ($dataDir . DIRECTORY_SEPARATOR . 'profiles' . DIRECTORY_SEPARATOR . $pid);
            $pDb = $pDir . DIRECTORY_SEPARATOR . 'archive.db';
            $out[] = [
                'id'         => (string)$pid,
                'name'       => (string)($item['name'] ?? $pid),
                'active'     => ((string)$pid === $activeId),
                'created_at' => (string)($item['created_at'] ?? ''),
                'db_size'    => file_exists($pDb) ? (int)@filesize($pDb) : 0,
            ];
        }
        respond(['active' => $activeId, 'profiles' => $out]);

    case 'create_profile':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $name = trim((string)($b['name'] ?? ''));
        if ($name === '') {
            respond(['error' => 'Укажите название архива.'], 400);
        }
        $reg = loadProfilesRegistry($config);
        $pid = 'p_' . bin2hex(random_bytes(4));
        $reg['items'][$pid] = [
            'id'         => $pid,
            'name'       => $name,
            'created_at' => date('c'),
        ];
        if (!empty($b['switch'])) {
            $reg['active'] = $pid;
        }
        saveProfilesRegistry($config, $reg);
        respond(['status' => 'created', 'id' => $pid, 'name' => $name, 'active' => $reg['active']]);

    case 'switch_profile':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $pid = trim((string)($b['id'] ?? ''));
        $reg = loadProfilesRegistry($config);
        if ($pid === '' || !isset($reg['items'][$pid])) {
            respond(['error' => 'Профиль не найден.'], 404);
        }
        $reg['active'] = $pid;
        saveProfilesRegistry($config, $reg);
        respond(['status' => 'switched', 'active' => $pid]);

    case 'rename_profile':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $pid = trim((string)($b['id'] ?? ''));
        $name = trim((string)($b['name'] ?? ''));
        if ($name === '') {
            respond(['error' => 'Название не может быть пустым.'], 400);
        }
        $reg = loadProfilesRegistry($config);
        if ($pid === '' || !isset($reg['items'][$pid])) {
            respond(['error' => 'Профиль не найден.'], 404);
        }
        $reg['items'][$pid]['name'] = $name;
        saveProfilesRegistry($config, $reg);
        respond(['status' => 'renamed', 'id' => $pid, 'name' => $name]);

    case 'delete_profile':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $pid = trim((string)($b['id'] ?? ''));
        if ($pid === '' || $pid === 'default') {
            respond(['error' => 'Основной архив нельзя удалить.'], 400);
        }
        $reg = loadProfilesRegistry($config);
        if (!isset($reg['items'][$pid])) {
            respond(['error' => 'Профиль не найден.'], 404);
        }
        if (($reg['active'] ?? 'default') === $pid) {
            respond(['error' => 'Сначала переключитесь на другой профиль, затем удалите этот.'], 400);
        }
        unset($reg['items'][$pid]);
        saveProfilesRegistry($config, $reg);
        $dataDir = (string)($config['desktop']['data_dir'] ?? '');
        $pDir = $dataDir . DIRECTORY_SEPARATOR . 'profiles' . DIRECTORY_SEPARATOR . $pid;
        deleteDirectoryRecursive($pDir);
        respond(['status' => 'deleted', 'id' => $pid]);

    // 31. Опциональный локальный ПИН-код
    case 'pin_status':
        $sec = loadDesktopSecurity($config);
        respond(['enabled' => !empty($sec['pin_enabled'])]);

    case 'verify_pin':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $pin = (string)($b['pin'] ?? '');
        $sec = loadDesktopSecurity($config);
        if (empty($sec['pin_enabled'])) {
            respond(['valid' => true]);
        }
        if ($pin !== '' && password_verify($pin, (string)$sec['pin_hash'])) {
            respond(['valid' => true]);
        }
        usleep(250000);
        respond(['valid' => false, 'error' => 'Неверный ПИН-код.'], 401);

    case 'set_pin':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $enable = !empty($b['enabled']);
        $newPin = trim((string)($b['pin'] ?? ''));
        $currentPin = (string)($b['current_pin'] ?? '');
        $sec = loadDesktopSecurity($config);

        if (!empty($sec['pin_enabled'])) {
            if ($currentPin === '' || !password_verify($currentPin, (string)$sec['pin_hash'])) {
                respond(['error' => 'Введите текущий ПИН-код для изменения защиты.'], 403);
            }
        }

        if ($enable) {
            if (strlen($newPin) < 4) {
                respond(['error' => 'ПИН-код должен содержать минимум 4 символа.'], 400);
            }
            $sec['pin_enabled'] = true;
            $sec['pin_hash'] = password_hash($newPin, PASSWORD_DEFAULT);
        } else {
            $sec['pin_enabled'] = false;
            $sec['pin_hash'] = '';
        }
        saveDesktopSecurity($config, $sec);
        respond(['status' => 'saved', 'enabled' => $sec['pin_enabled']]);


    // 25. Кэш координат мест (для оффлайн и онлайн карты мира)
    case 'place_coords':
        try {
            ensurePlaceCoordsTable($pdo);
            $rows = $pdo->query('SELECT place_key, place_name, lat, lon, source, updated_at FROM place_coords ORDER BY place_name ASC')->fetchAll();
            $map = [];
            foreach ($rows as $r) {
                $map[(string)$r['place_key']] = [
                    'place_key'  => (string)$r['place_key'],
                    'place_name' => (string)$r['place_name'],
                    'lat'        => (float)$r['lat'],
                    'lon'        => (float)$r['lon'],
                    'source'     => (string)$r['source'],
                ];
            }
            respond(['coords' => $map]);
        } catch (Throwable $e) {
            respond(['coords' => []]);
        }

    case 'save_place_coord':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $placeName = trim((string)($b['place_name'] ?? ''));
        if ($placeName === '' || !isset($b['lat']) || !isset($b['lon'])) {
            respond(['error' => 'Укажите название места и координаты (lat, lon).'], 400);
        }
        $lat = (float)$b['lat'];
        $lon = (float)$b['lon'];
        if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
            respond(['error' => 'Некорректные координаты.'], 400);
        }
        $source = trim((string)($b['source'] ?? 'manual'));
        if ($source === '') $source = 'manual';
        $key = function_exists('mb_strtolower') ? mb_strtolower($placeName, 'UTF-8') : strtolower($placeName);
        try {
            ensurePlaceCoordsTable($pdo);
            $stmt = $pdo->prepare(
                'INSERT INTO place_coords (place_key, place_name, lat, lon, source, updated_at)
                 VALUES (?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
                 ON CONFLICT(place_key) DO UPDATE SET
                   place_name = excluded.place_name,
                   lat = excluded.lat,
                   lon = excluded.lon,
                   source = excluded.source,
                   updated_at = CURRENT_TIMESTAMP'
            );
            $stmt->execute([$key, $placeName, $lat, $lon, $source]);
            respond(['status' => 'saved', 'place_key' => $key, 'place_name' => $placeName, 'lat' => $lat, 'lon' => $lon, 'source' => $source]);
        } catch (Throwable $e) {
            respond(['error' => 'Ошибка сохранения координат: ' . $e->getMessage()], 500);
        }

    case 'delete_place_coord':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $placeName = trim((string)($b['place_name'] ?? ''));
        if ($placeName === '') {
            respond(['error' => 'Не указано место.'], 400);
        }
        $key = function_exists('mb_strtolower') ? mb_strtolower($placeName, 'UTF-8') : strtolower($placeName);
        try {
            ensurePlaceCoordsTable($pdo);
            $pdo->prepare('DELETE FROM place_coords WHERE place_key = ?')->execute([$key]);
            respond(['status' => 'deleted', 'place_key' => $key]);
        } catch (Throwable $e) {
            respond(['error' => 'Ошибка удаления координат: ' . $e->getMessage()], 500);
        }

    case 'osm_tile':
        $z = isset($_GET['z']) ? (int)$_GET['z'] : -1;
        $x = isset($_GET['x']) ? (int)$_GET['x'] : -1;
        $y = isset($_GET['y']) ? (int)$_GET['y'] : -1;
        $cacheOnly = !empty($_GET['cache_only']);
        if ($z < 0 || $z > 18 || $x < 0 || $y < 0) {
            http_response_code(400);
            exit;
        }
        $maxTile = (1 << $z) - 1;
        if ($x > $maxTile || $y > $maxTile) {
            http_response_code(400);
            exit;
        }
        $baseDataDir = (string)($config['desktop']['data_dir'] ?? dirname((string)$config['uploads']['dir']));
        $tileDir = rtrim($baseDataDir, '/\\') . DIRECTORY_SEPARATOR . 'map_tiles' . DIRECTORY_SEPARATOR . $z;
        $tileFile = $tileDir . DIRECTORY_SEPARATOR . $x . '_' . $y . '.png';
        if (is_file($tileFile) && filesize($tileFile) > 100) {
            header('Content-Type: image/png');
            header('Content-Length: ' . (string)filesize($tileFile));
            header('Cache-Control: public, max-age=2592000');
            readfile($tileFile);
            exit;
        }
        if ($cacheOnly) {
            http_response_code(404);
            exit;
        }
        $remoteUrl = "https://tile.openstreetmap.org/{$z}/{$x}/{$y}.png";
        $rawPng = false;
        if (function_exists('curl_init')) {
            $ch = @curl_init($remoteUrl);
            if ($ch) {
                @curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_TIMEOUT        => 6,
                    CURLOPT_CONNECTTIMEOUT => 4,
                    CURLOPT_USERAGENT      => 'FamilyArchiveDesktop/1.0 (+https://localhost)',
                    CURLOPT_SSL_VERIFYPEER => false,
                ]);
                $resp = @curl_exec($ch);
                $code = (int)@curl_getinfo($ch, CURLINFO_HTTP_CODE);
                @curl_close($ch);
                if (is_string($resp) && $code === 200) {
                    $rawPng = $resp;
                }
            }
        }
        if ($rawPng === false) {
            $ctx = stream_context_create([
                'http' => [
                    'method'  => 'GET',
                    'timeout' => 6,
                    'header'  => "User-Agent: FamilyArchiveDesktop/1.0 (+https://localhost)\r\n",
                ],
                'ssl' => [
                    'verify_peer'      => false,
                    'verify_peer_name' => false,
                ],
            ]);
            $resp = @file_get_contents($remoteUrl, false, $ctx);
            if (is_string($resp)) {
                $rawPng = $resp;
            }
        }
        if (is_string($rawPng) && strlen($rawPng) > 100 && substr($rawPng, 0, 4) === "\x89PNG") {
            if (!is_dir($tileDir)) {
                @mkdir($tileDir, 0775, true);
            }
            @file_put_contents($tileFile, $rawPng);
            header('Content-Type: image/png');
            header('Content-Length: ' . (string)strlen($rawPng));
            header('Cache-Control: public, max-age=2592000');
            echo $rawPng;
            exit;
        }
        http_response_code(404);
        exit;

    case 'osm_cache_stats':
        $baseDataDir = (string)($config['desktop']['data_dir'] ?? dirname((string)$config['uploads']['dir']));
        $tilesRoot = rtrim($baseDataDir, '/\\') . DIRECTORY_SEPARATOR . 'map_tiles';
        $count = 0;
        $bytes = 0;
        if (is_dir($tilesRoot)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tilesRoot, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $fi) {
                if ($fi->isFile() && strtolower($fi->getExtension()) === 'png') {
                    $count++;
                    $bytes += $fi->getSize();
                }
            }
        }
        respond(['tiles' => $count, 'bytes' => $bytes, 'mb' => round($bytes / (1024 * 1024), 2)]);

    // 25. Блокнот: список заметок, сохранение, удаление, загрузка и удаление аудиозаписи
    case 'notes_list':
        try {
            ensureNotebookTable($pdo);
            $rows = $pdo->query(
                'SELECT n.*, p.full_name AS person_name, p.gedcom_id AS person_gedcom_id
                 FROM notebook_notes n
                 LEFT JOIN persons p ON p.id = n.person_id
                 ORDER BY n.updated_at DESC, n.id DESC'
            )->fetchAll();
            respond(['items' => $rows]);
        } catch (Throwable $e) {
            respond(['error' => 'Ошибка загрузки заметок блокнота: ' . $e->getMessage()], 500);
        }

    case 'save_note':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $id = isset($b['id']) ? (int)$b['id'] : 0;
        $title = trim((string)($b['title'] ?? ''));
        if ($title === '') {
            $title = 'Без названия';
        }
        $body = (string)($b['body'] ?? '');
        $tags = trim((string)($b['tags'] ?? ''));
        $personId = isset($b['person_id']) && $b['person_id'] !== '' && $b['person_id'] !== null ? (int)$b['person_id'] : null;
        $audioFile = isset($b['audio_file']) && trim((string)$b['audio_file']) !== '' ? basename(trim((string)$b['audio_file'])) : null;
        $audioDuration = max(0, (int)($b['audio_duration'] ?? 0));
        $now = date('Y-m-d H:i:s');

        try {
            ensureNotebookTable($pdo);
            if ($personId !== null) {
                $chk = $pdo->prepare('SELECT id FROM persons WHERE id = ?');
                $chk->execute([$personId]);
                if (!$chk->fetchColumn()) {
                    $personId = null;
                }
            }
            if ($id > 0) {
                $stmt = $pdo->prepare(
                    'UPDATE notebook_notes
                     SET title = ?, body = ?, tags = ?, person_id = ?, audio_file = ?, audio_duration = ?, updated_at = ?
                     WHERE id = ?'
                );
                $stmt->execute([$title, $body, $tags, $personId, $audioFile, $audioDuration, $now, $id]);
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO notebook_notes (title, body, tags, person_id, audio_file, audio_duration, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([$title, $body, $tags, $personId, $audioFile, $audioDuration, $now, $now]);
                $id = (int)$pdo->lastInsertId();
            }
            $rowStmt = $pdo->prepare(
                'SELECT n.*, p.full_name AS person_name, p.gedcom_id AS person_gedcom_id
                 FROM notebook_notes n
                 LEFT JOIN persons p ON p.id = n.person_id
                 WHERE n.id = ?'
            );
            $rowStmt->execute([$id]);
            respond(['status' => 'saved', 'item' => $rowStmt->fetch()]);
        } catch (Throwable $e) {
            respond(['error' => 'Ошибка сохранения заметки: ' . $e->getMessage()], 500);
        }

    case 'delete_note':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $id = isset($b['id']) ? (int)$b['id'] : 0;
        if ($id <= 0) {
            respond(['error' => 'Не указан ID заметки.'], 400);
        }
        try {
            ensureNotebookTable($pdo);
            $stmt = $pdo->prepare('SELECT audio_file FROM notebook_notes WHERE id = ?');
            $stmt->execute([$id]);
            $audioFile = $stmt->fetchColumn();
            $pdo->prepare('DELETE FROM notebook_notes WHERE id = ?')->execute([$id]);
            if (is_string($audioFile) && $audioFile !== '') {
                $safe = basename($audioFile);
                $path = rtrim((string)$config['uploads']['dir'], '/\\') . DIRECTORY_SEPARATOR . $safe;
                if (is_file($path) && strpos($safe, 'note_audio_') === 0) {
                    @unlink($path);
                }
            }
            respond(['status' => 'deleted', 'id' => $id]);
        } catch (Throwable $e) {
            respond(['error' => 'Ошибка удаления заметки: ' . $e->getMessage()], 500);
        }

    case 'upload_note_audio':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        if (empty($_FILES['audio']) || !is_array($_FILES['audio'])) {
            respond(['error' => 'Аудиофайл не передан.'], 400);
        }
        $file = $_FILES['audio'];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            respond(['error' => 'Ошибка загрузки аудиофайла.'], 400);
        }
        $size = (int)($file['size'] ?? 0);
        if ($size <= 0 || $size > 25 * 1024 * 1024) {
            respond(['error' => 'Размер аудиозаписи должен быть до 25 МБ.'], 400);
        }
        $origName = (string)($file['name'] ?? 'voice.webm');
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        $allowedAudioExt = ['webm', 'ogg', 'wav', 'mp3', 'm4a'];
        if (!in_array($ext, $allowedAudioExt, true)) {
            $ext = 'webm';
        }
        $uploadDir = rtrim((string)$config['uploads']['dir'], '/\\');
        if (!is_dir($uploadDir)) {
            @mkdir($uploadDir, 0775, true);
        }
        try {
            $rand = bin2hex(random_bytes(5));
        } catch (Throwable $e) {
            $rand = uniqid();
        }
        $targetName = 'note_audio_' . date('Ymd_His') . '_' . $rand . '.' . $ext;
        $targetPath = $uploadDir . DIRECTORY_SEPARATOR . $targetName;
        if (!@move_uploaded_file((string)$file['tmp_name'], $targetPath)) {
            respond(['error' => 'Не удалось сохранить аудиофайл на диск.'], 500);
        }
        respond([
            'status' => 'uploaded',
            'file'   => $targetName,
            'url'    => 'api.php?action=media&file=' . rawurlencode($targetName),
        ]);

    case 'delete_note_audio':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $safe = basename(trim((string)($b['file'] ?? '')));
        if ($safe !== '' && strpos($safe, 'note_audio_') === 0) {
            $path = rtrim((string)$config['uploads']['dir'], '/\\') . DIRECTORY_SEPARATOR . $safe;
            if (is_file($path)) {
                @unlink($path);
            }
        }
        respond(['status' => 'ok']);

    case 'whisper_status':
        $ws = findWhisperSetup($config);
        respond([
            'ready'        => $ws['ready'],
            'exe_found'    => $ws['exe_found'],
            'model_found'  => $ws['model_found'],
            'model_name'   => $ws['model_name'],
            'expected_dir' => $ws['expected_dir'],
        ]);

    case 'transcribe_audio':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        @set_time_limit(600);
        $ws = findWhisperSetup($config);
        if (!$ws['ready']) {
            $missing = [];
            if (!$ws['exe_found']) $missing[] = 'whisper-cli.exe';
            if (!$ws['model_found']) $missing[] = 'ggml-small.bin';
            respond([
                'error' => 'Локальный движок распознавания не найден (' . implode(', ', $missing) . '). Поместите файлы в папку: ' . $ws['expected_dir'],
            ], 400);
        }
        if (empty($_FILES['audio_wav']) || !is_array($_FILES['audio_wav'])) {
            respond(['error' => 'WAV-файл для расшифровки не передан.'], 400);
        }
        $f = $_FILES['audio_wav'];
        if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            respond(['error' => 'Ошибка передачи аудио для расшифровки.'], 400);
        }
        $sz = (int)($f['size'] ?? 0);
        if ($sz <= 44 || $sz > 120 * 1024 * 1024) {
            respond(['error' => 'Недопустимый размер WAV-файла (до 120 МБ).'], 400);
        }
        $tmpDir = sys_get_temp_dir();
        if (!is_dir($tmpDir) || !is_writable($tmpDir)) {
            $tmpDir = rtrim((string)$config['uploads']['dir'], '/\\');
        }
        try {
            $uid = bin2hex(random_bytes(6));
        } catch (Throwable $e) {
            $uid = str_replace('.', '', uniqid('w', true));
        }
        $wavPath = rtrim($tmpDir, '/\\') . DIRECTORY_SEPARATOR . 'fa_wh_' . $uid . '.wav';
        $outPrefix = rtrim($tmpDir, '/\\') . DIRECTORY_SEPARATOR . 'fa_wh_out_' . $uid;
        $txtPath = $outPrefix . '.txt';
        if (!@move_uploaded_file((string)$f['tmp_name'], $wavPath)) {
            respond(['error' => 'Не удалось сохранить временный WAV-файл.'], 500);
        }

        $exeArg = escapeshellarg((string)$ws['exe']);
        $modArg = escapeshellarg((string)$ws['model']);
        $wavArg = escapeshellarg($wavPath);
        $outArg = escapeshellarg($outPrefix);
        $reqLang = strtolower(trim((string)($_POST['lang'] ?? 'ru')));
        if (!in_array($reqLang, ['ru', 'en', 'auto'], true)) {
            $reqLang = 'ru';
        }
        $cmd = $exeArg . ' -m ' . $modArg . ' -f ' . $wavArg . ' -l ' . $reqLang . ' -otxt -of ' . $outArg . ' -np 2>&1';

        $outputLines = [];
        $exitCode = 1;
        @exec($cmd, $outputLines, $exitCode);

        $recognized = '';
        if (is_file($txtPath)) {
            $rawTxt = @file_get_contents($txtPath);
            if (is_string($rawTxt)) {
                $recognized = trim($rawTxt);
            }
            @unlink($txtPath);
        }
        @unlink($wavPath);

        if ($exitCode !== 0 && $recognized === '') {
            $errTail = trim(implode("\n", array_slice($outputLines, -6)));
            respond(['error' => 'Ошибка работы whisper-cli (код ' . $exitCode . '): ' . $errTail], 500);
        }

        respond([
            'status' => 'ok',
            'text'   => $recognized,
            'model'  => $ws['model_name'],
        ]);

    // 26. Синхронизация по локальному Wi-Fi (ПК <-> Телефон)
    case 'wifi_sync_status':
        $state = readWifiSyncState($config);
        $syncPort = (int)($state['sync_port'] ?? 0);
        if (!empty($state['enabled']) && ($syncPort <= 0 || !isWifiSyncPortAlive($syncPort))) {
            $state['enabled'] = false;
            $state['code'] = '';
            $state['sync_pid'] = 0;
            $state['sync_port'] = 0;
            writeWifiSyncState($config, $state);
            $syncPort = 0;
        }
        $port = $syncPort > 0 ? $syncPort : 8765;
        $ips = getLocalLanIps();
        $urls = array_map(function ($ip) use ($port) {
            return 'http' . '://' . $ip . ':' . $port;
        }, $ips);
        respond([
            'enabled' => !empty($state['enabled']),
            'code' => !empty($state['enabled']) ? (string)$state['code'] : '',
            'port' => $port,
            'urls' => $urls,
            'primary_url' => $urls[0] ?? '',
            'expires_in_sec' => !empty($state['enabled']) ? max(0, (int)$state['expires_at'] - time()) : 0,
            'last_sync_at' => (int)($state['last_sync_at'] ?? 0),
            'last_sync_direction' => (string)($state['last_sync_direction'] ?? ''),
        ]);

    case 'wifi_sync_toggle':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $enable = !empty($b['enabled']);
        $state = readWifiSyncState($config);
        if ($enable) {
            stopWifiSyncServer($state);
            $syncPort = findFreeWifiSyncPort();
            if ($syncPort <= 0) {
                respond(['error' => 'Не найден свободный порт (8765–8795) для Wi-Fi обмена.'], 500);
            }
            $srv = startWifiSyncServer($syncPort);
            if (empty($srv['ok'])) {
                respond(['error' => (string)($srv['error'] ?? 'Ошибка запуска Wi-Fi сервера.')], 500);
            }
            try {
                $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            } catch (Throwable $e) {
                $code = str_pad((string)mt_rand(0, 999999), 6, '0', STR_PAD_LEFT);
            }
            $state['enabled'] = true;
            $state['code'] = $code;
            $state['expires_at'] = time() + 900;
            $state['sync_port'] = $syncPort;
            $state['sync_pid'] = (int)($srv['pid'] ?? 0);
        } else {
            stopWifiSyncServer($state);
            $state['enabled'] = false;
            $state['code'] = '';
            $state['expires_at'] = 0;
        }
        writeWifiSyncState($config, $state);
        $port = !empty($state['sync_port']) ? (int)$state['sync_port'] : 8765;
        $ips = getLocalLanIps();
        $urls = array_map(function ($ip) use ($port) {
            return 'http' . '://' . $ip . ':' . $port;
        }, $ips);
        respond([
            'enabled' => !empty($state['enabled']),
            'code' => !empty($state['enabled']) ? (string)$state['code'] : '',
            'port' => $port,
            'urls' => $urls,
            'primary_url' => $urls[0] ?? '',
            'expires_in_sec' => !empty($state['enabled']) ? max(0, (int)$state['expires_at'] - time()) : 0,
            'last_sync_at' => (int)($state['last_sync_at'] ?? 0),
            'last_sync_direction' => (string)($state['last_sync_direction'] ?? ''),
        ]);

    case 'wifi_ping':
        $pCount = (int)$pdo->query('SELECT COUNT(*) FROM persons')->fetchColumn();
        $fCount = (int)$pdo->query('SELECT COUNT(*) FROM families')->fetchColumn();
        respond([
            'ok' => true,
            'app' => 'family-archive-desktop',
            'persons_count' => $pCount,
            'families_count' => $fCount,
        ]);

    default:
        respond(['error' => 'Неизвестное действие API.'], 404);
}
