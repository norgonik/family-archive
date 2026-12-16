<?php
declare(strict_types=1);

// Серверный обработчик API для шаблона «Семейный архив»
// Автор: @norgonik | Лицензия: MIT
// Работает на обычном PHP-хостинге (PHP 8.0+) с базой данных MySQL.

header('Content-Type: application/json; charset=utf-8');

$configFile = __DIR__ . '/config.php';
if (!file_exists($configFile)) {
    http_response_code(500);
    echo json_encode(['error' => 'Файл config.php не найден. Скопируйте config.example.php в config.php.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$config = require $configFile;

// Безопасные настройки cookie-сессии
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['SERVER_PORT'] ?? null) == 443);

session_set_cookie_params([
    'lifetime' => 86400 * 7, // 7 дней
    'path'     => '/',
    'secure'   => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

// Подключение к MySQL через PDO
try {
    $dsn = sprintf(
        'mysql:host=%s;dbname=%s;charset=%s',
        $config['db']['host'],
        $config['db']['name'],
        $config['db']['charset']
    );
    $pdo = new PDO($dsn, $config['db']['user'], $config['db']['pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Ошибка подключения к базе данных.'], JSON_UNESCAPED_UNICODE);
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
    return $_SESSION['role'] ?? null; // 'admin' | 'guest' | null
}

function requireAuth(): string {
    $role = currentRole();
    if (!$role) {
        respond(['error' => 'Требуется вход по паролю.'], 401);
    }
    return $role;
}

function requireAdmin(): void {
    $role = requireAuth();
    if ($role !== 'admin') {
        respond(['error' => 'Доступ разрешён только владельцу архива.'], 403);
    }
}

$action = $_GET['action'] ?? '';


function ensureSiteSettingsTable(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `site_settings` (
            `setting_key` VARCHAR(64) NOT NULL,
            `setting_value` TEXT DEFAULT NULL,
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`setting_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

function ensureGalleryTables(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `gallery_items` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `title` VARCHAR(255) NOT NULL,
            `folder` ENUM(\'photo\', \'document\') NOT NULL DEFAULT \'photo\',
            `tags` VARCHAR(500) DEFAULT NULL,
            `year_taken` VARCHAR(50) DEFAULT NULL,
            `description` TEXT DEFAULT NULL,
            `image_url` VARCHAR(500) NOT NULL,
            `uploaded_by` VARCHAR(255) DEFAULT NULL,
            `status` ENUM(\'approved\', \'pending\', \'rejected\') NOT NULL DEFAULT \'approved\',
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            INDEX `idx_gallery_status_folder` (`status`, `folder`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `gallery_person_tags` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `gallery_item_id` INT UNSIGNED NOT NULL,
            `person_id` INT UNSIGNED NOT NULL,
            `x_pct` DECIMAL(6,2) DEFAULT NULL,
            `y_pct` DECIMAL(6,2) DEFAULT NULL,
            `w_pct` DECIMAL(6,2) DEFAULT NULL,
            `h_pct` DECIMAL(6,2) DEFAULT NULL,
            `note` VARCHAR(255) DEFAULT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            INDEX `idx_gpt_item` (`gallery_item_id`),
            INDEX `idx_gpt_person` (`person_id`),
            CONSTRAINT `fk_gpt_item` FOREIGN KEY (`gallery_item_id`) REFERENCES `gallery_items` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_gpt_person` FOREIGN KEY (`person_id`) REFERENCES `persons` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

function ensurePlaceCoordsTable(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `place_coords` (
            `place_key` VARCHAR(255) NOT NULL,
            `place_name` VARCHAR(255) NOT NULL,
            `lat` DOUBLE NOT NULL,
            `lon` DOUBLE NOT NULL,
            `source` VARCHAR(50) NOT NULL DEFAULT \'manual\',
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`place_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

function ensureNotebookTable(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `notebook_notes` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `title` VARCHAR(255) NOT NULL,
            `body` MEDIUMTEXT DEFAULT NULL,
            `tags` VARCHAR(255) DEFAULT NULL,
            `person_id` INT UNSIGNED DEFAULT NULL,
            `audio_file` VARCHAR(255) DEFAULT NULL,
            `audio_duration` INT UNSIGNED NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            INDEX `idx_notebook_updated` (`updated_at`),
            CONSTRAINT `fk_nb_person` FOREIGN KEY (`person_id`) REFERENCES `persons` (`id`) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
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

function ensureTempPasswordsTable(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `temp_passwords` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `label` VARCHAR(255) DEFAULT NULL,
            `password_hash` VARCHAR(255) NOT NULL,
            `expires_at` DATETIME NOT NULL,
            `revoked_at` DATETIME DEFAULT NULL,
            `last_used_at` DATETIME DEFAULT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            INDEX `idx_tp_expires` (`expires_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

function validateCurrentSession(PDO $pdo): ?string
{
    $role = currentRole();
    if ($role !== 'viewer') {
        return $role;
    }
    $tpId = (int)($_SESSION['temp_pass_id'] ?? 0);
    if ($tpId <= 0) {
        $_SESSION = [];
        return null;
    }
    try {
        ensureTempPasswordsTable($pdo);
        $stmt = $pdo->prepare('SELECT id, expires_at, revoked_at FROM temp_passwords WHERE id = ? LIMIT 1');
        $stmt->execute([$tpId]);
        $row = $stmt->fetch();
        $now = date('Y-m-d H:i:s');
        if (!$row || $row['revoked_at'] !== null || (string)$row['expires_at'] <= $now) {
            $_SESSION = [];
            return null;
        }
        $_SESSION['temp_expires_at'] = (string)$row['expires_at'];
        return 'viewer';
    } catch (Throwable $e) {
        $_SESSION = [];
        return null;
    }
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

switch ($action) {
    // 0. Совместимость со ссылками вида api.php?action=media&file=...
    case 'media':
        $rawFile = (string)($_GET['file'] ?? '');
        $safeFile = basename(str_replace('\\', '/', $rawFile));
        if ($safeFile === '' || $safeFile === '.' || $safeFile === '..') {
            http_response_code(400);
            exit;
        }
        $uploadDir = rtrim((string)$config['uploads']['dir'], '/\\');
        $fullPath = $uploadDir . '/' . $safeFile;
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
        ];
        if (!isset($mimeMap[$ext])) {
            http_response_code(403);
            exit;
        }
        header('Content-Type: ' . $mimeMap[$ext]);
        header('Content-Length: ' . (string)filesize($fullPath));
        header('Cache-Control: public, max-age=86400');
        readfile($fullPath);
        exit;

    // 1. Проверка текущей сессии
    case 'me':
        $activeRole = validateCurrentSession($pdo);
        respond([
            'authenticated' => $activeRole !== null,
            'role'          => $activeRole,
            'expires_at'    => $activeRole === 'viewer' ? ($_SESSION['temp_expires_at'] ?? null) : null,
        ]);

    // 2. Вход по паролю (единая точка входа для владельца и родственников)
    case 'login':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $body = getJsonBody();
        $password = (string)($body['password'] ?? '');

        if ($password === '') {
            respond(['error' => 'Введите пароль.'], 400);
        }

        $adminHash = trim((string)($config['auth']['admin_password_hash'] ?? ''));
        $guestHash = trim((string)($config['auth']['guest_password_hash'] ?? ''));

        if ($adminHash !== '' && password_verify($password, $adminHash)) {
            session_regenerate_id(true);
            $_SESSION['role'] = 'admin';
            respond(['authenticated' => true, 'role' => 'admin']);
        }

        if ($guestHash !== '' && password_verify($password, $guestHash)) {
            session_regenerate_id(true);
            $_SESSION['role'] = 'guest';
            respond(['authenticated' => true, 'role' => 'guest']);
        }

        // Проверка временных гостевых паролей (ограниченный режим «только древо»)
        try {
            ensureTempPasswordsTable($pdo);
            $now = date('Y-m-d H:i:s');
            $stmtTp = $pdo->prepare('SELECT id, password_hash, expires_at FROM temp_passwords WHERE revoked_at IS NULL AND expires_at > ? ORDER BY id DESC');
            $stmtTp->execute([$now]);
            $tpRows = $stmtTp->fetchAll();
            foreach ($tpRows as $tp) {
                if (password_verify($password, (string)$tp['password_hash'])) {
                    session_regenerate_id(true);
                    $_SESSION['role'] = 'viewer';
                    $_SESSION['temp_pass_id'] = (int)$tp['id'];
                    $_SESSION['temp_expires_at'] = (string)$tp['expires_at'];
                    $pdo->prepare('UPDATE temp_passwords SET last_used_at = ? WHERE id = ?')->execute([$now, (int)$tp['id']]);
                    respond([
                        'authenticated' => true,
                        'role'          => 'viewer',
                        'expires_at'    => (string)$tp['expires_at'],
                    ]);
                }
            }
        } catch (Throwable $e) {
            // ignore table error and continue to 401
        }

        // Небольшая задержка от перебора паролей
        usleep(400000);
        respond(['error' => 'Неверный пароль.'], 401);

    // 3. Выход
    case 'logout':
        $_SESSION = [];
        session_destroy();
        respond(['authenticated' => false, 'role' => null]);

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
                photo_url = :photo_url, document_links = :document_links, updated_at = NOW()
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

            $stmtChild = $pdo->prepare('INSERT IGNORE INTO family_children (family_id, child_id) VALUES (?, ?)');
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

    // 8. Подача заявки родственником через опросник (доступно гостю и владельцу)
    case 'submit_application':
        if (validateCurrentSession($pdo) === null) {
            respond(['error' => 'Требуется авторизация.'], 401);
        }
        if (currentRole() === 'viewer') {
            respond(['error' => 'Временный доступ разрешает только просмотр древа.'], 403);
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $applicantName = trim((string)($b['applicant_name'] ?? ''));
        if ($applicantName === '') {
            respond(['error' => 'Укажите ваше имя в заявке.'], 400);
        }

        $actionType = in_array(($b['action_type'] ?? 'add_person'), ['add_person', 'update_person', 'add_story'], true)
            ? $b['action_type']
            : 'add_person';

        $payload = json_encode($b['payload'] ?? [], JSON_UNESCAPED_UNICODE);

        $stmt = $pdo->prepare('INSERT INTO applications
            (applicant_name, applicant_relation, applicant_contact, target_person_id, action_type, payload_json, photo_url)
            VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([
            $applicantName,
            $b['applicant_relation'] ?? null,
            $b['applicant_contact'] ?? null,
            !empty($b['target_person_id']) ? (int)$b['target_person_id'] : null,
            $actionType,
            $payload,
            $b['photo_url'] ?? null,
        ]);

        respond(['status' => 'submitted', 'id' => (int)$pdo->lastInsertId()], 201);

    // 9. Список заявок для модерации (ТОЛЬКО владелец)
    case 'applications':
        requireAdmin();
        $rows = $pdo->query('SELECT * FROM applications ORDER BY created_at DESC')->fetchAll();
        foreach ($rows as &$r) {
            $r['payload'] = json_decode((string)$r['payload_json'], true);
            unset($r['payload_json']);
        }
        unset($r);
        respond(['applications' => $rows]);

    // 10. Одобрение или отклонение заявки (ТОЛЬКО владелец)
    case 'review_application':
        requireAdmin();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $id = (int)($b['id'] ?? 0);
        $status = in_array(($b['status'] ?? ''), ['approved', 'rejected'], true) ? $b['status'] : '';
        if ($id <= 0 || $status === '') {
            respond(['error' => 'Некорректные параметры модерации.'], 400);
        }
        $pdo->prepare('UPDATE applications SET status = ?, admin_comment = ?, reviewed_at = NOW() WHERE id = ?')
            ->execute([$status, $b['admin_comment'] ?? null, $id]);
        respond(['status' => $status]);

    // 11. Загрузка фотографии (доступно гостю для заявки и владельцу для карточки)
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
        if (empty($_FILES['photo']) || $_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
            respond(['error' => 'Файл не загружен или повреждён.'], 400);
        }

        $file = $_FILES['photo'];
        if ($file['size'] > $config['uploads']['max_size_bytes']) {
            respond(['error' => 'Размер фото превышает допустимый лимит (5 МБ).'], 400);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        $allowed = $config['uploads']['allowed_mime'];
        if (!isset($allowed[$mime])) {
            respond(['error' => 'Разрешены только изображения JPG, PNG и WebP.'], 400);
        }

        $uploadDir = $config['uploads']['dir'];
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        $filename = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
        $dest = rtrim($uploadDir, '/') . '/' . $filename;

        if (!move_uploaded_file($file['tmp_name'], $dest)) {
            respond(['error' => 'Не удалось сохранить файл на сервере.'], 500);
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

        // При полной замене безопасно очищаем таблицы (без TRUNCATE, чтобы не требовать права DROP и не конфликтовать с FK)
        if ($mode === 'replace') {
            $pdo->exec('UPDATE applications SET target_person_id = NULL WHERE target_person_id IS NOT NULL');
            $pdo->exec('DELETE FROM family_children');
            $pdo->exec('DELETE FROM families');
            $pdo->exec('DELETE FROM persons');
            try {
                $pdo->exec('ALTER TABLE families AUTO_INCREMENT = 1');
                $pdo->exec('ALTER TABLE persons AUTO_INCREMENT = 1');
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
            $stmtChild = $pdo->prepare('INSERT IGNORE INTO family_children (family_id, child_id) VALUES (?, ?)');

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

    // 13. Полный экспорт проекта одним ZIP-архивом (взаимозаменяем с ПК-версией) (ТОЛЬКО владелец)
    case 'export_backup':
        requireAdmin();
        if (!class_exists('ZipArchive')) {
            respond(['error' => 'Расширение PHP ZipArchive не включено на хостинге.'], 500);
        }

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
            $applications = $pdo->query('SELECT * FROM applications ORDER BY id ASC')->fetchAll();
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

            $zip = new ZipArchive();
            if ($zip->open($tmpZip, ZipArchive::OVERWRITE) !== true) {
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
                        if ($item === '.' || $item === '..' || strpos($item, '.') === 0 || strpos($item, 'bak_') === 0) {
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
    case 'restore_upload_chunk':
        requireAdmin();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }

        $uploadId = (string)($_POST['upload_id'] ?? '');
        $chunkIndex = isset($_POST['chunk_index']) ? (int)$_POST['chunk_index'] : -1;
        if (!preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $uploadId) || $chunkIndex < 0) {
            respond(['error' => 'Некорректные параметры загрузки архива.'], 400);
        }
        if (empty($_FILES['chunk']) || $_FILES['chunk']['error'] !== UPLOAD_ERR_OK) {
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
        $chunkData = file_get_contents($_FILES['chunk']['tmp_name']);
        if ($chunkData === false) {
            respond(['error' => 'Не удалось прочитать загруженный фрагмент.'], 500);
        }

        $flags = ($chunkIndex === 0) ? 0 : FILE_APPEND;
        if (file_put_contents($partPath, $chunkData, $flags) === false) {
            respond(['error' => 'Не удалось сохранить фрагмент архива на сервере.'], 500);
        }

        respond([
            'ok'             => true,
            'received_chunk' => $chunkIndex,
        ]);

    // 15. Применение загруженного ZIP-архива резервной копии (ТОЛЬКО владелец)
    case 'restore_backup':
        requireAdmin();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        if (!class_exists('ZipArchive')) {
            respond(['error' => 'Расширение PHP ZipArchive не включено на хостинге.'], 500);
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

        $zip = new ZipArchive();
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
            if ($notesIn !== null) {
                ensureNotebookTable($pdo);
            }
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            $pdo->beginTransaction();

            $pdo->exec('DELETE FROM applications');
            $pdo->exec('DELETE FROM family_children');
            $pdo->exec('DELETE FROM families');
            $pdo->exec('DELETE FROM persons');

            $uploadDir = rtrim((string)$config['uploads']['dir'], '/\\');
            if (!is_dir($uploadDir)) {
                @mkdir($uploadDir, 0755, true);
            }
            $dummyZip = null;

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

            $stmtFC = $pdo->prepare('INSERT IGNORE INTO family_children (family_id, child_id) VALUES (?, ?)');
            foreach ($fcIn as $row) {
                $stmtFC->execute([(int)$row['family_id'], (int)$row['child_id']]);
            }

            $stmtA = $pdo->prepare('INSERT INTO applications (id, applicant_name, applicant_relation, applicant_contact, target_person_id, action_type, payload_json, photo_url, status, admin_comment, created_at, reviewed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($appsIn as $row) {
                $act = in_array(($row['action_type'] ?? ''), ['add_person', 'update_person', 'add_story'], true) ? $row['action_type'] : 'add_person';
                $st = in_array(($row['status'] ?? ''), ['pending', 'approved', 'rejected'], true) ? $row['status'] : 'pending';
                $stmtA->execute([
                    (int)$row['id'],
                    (string)($row['applicant_name'] ?? 'Родственник'),
                    $row['applicant_relation'] ?? null,
                    $row['applicant_contact'] ?? null,
                    isset($row['target_person_id']) && $row['target_person_id'] !== null ? (int)$row['target_person_id'] : null,
                    $act,
                    (string)($row['payload_json'] ?? '{}'),
                    $row['photo_url'] ?? null,
                    $st,
                    $row['admin_comment'] ?? null,
                    $row['created_at'] ?? date('Y-m-d H:i:s'),
                    $row['reviewed_at'] ?? null,
                ]);
            }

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
                $pdo->exec('DELETE FROM notebook_notes');
                $stmtNB = $pdo->prepare('INSERT INTO notebook_notes (id, title, body, tags, person_id, audio_file, audio_duration, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
                foreach ($notesIn as $nRow) {
                    $stmtNB->execute([
                        (int)($nRow['id'] ?? 0),
                        (string)($nRow['title'] ?? 'Без названия'),
                        $nRow['body'] ?? null,
                        $nRow['tags'] ?? null,
                        isset($nRow['person_id']) && $nRow['person_id'] !== null && $nRow['person_id'] !== '' ? (int)$nRow['person_id'] : null,
                        !empty($nRow['audio_file']) ? basename(str_replace('\\', '/', (string)$nRow['audio_file'])) : null,
                        (int)($nRow['audio_duration'] ?? 0),
                        normalizeSqlDatetime($nRow['created_at'] ?? null, false),
                        normalizeSqlDatetime($nRow['updated_at'] ?? null, false),
                    ]);
                }
            }

            $pdo->commit();
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            $zip->close();
            @unlink($zipPath);
            respond(['error' => 'Ошибка восстановления базы данных: ' . $e->getMessage()], 500);
        }

        // Восстановление фотографий из uploads/ внутри архива
        $uploadDir = rtrim((string)$config['uploads']['dir'], '/\\');
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }
        $allowedPhotoExt = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'webm', 'ogg', 'wav', 'mp3', 'm4a'];
        $existingItems = scandir($uploadDir);
        if (is_array($existingItems)) {
            foreach ($existingItems as $item) {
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
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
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

    // 18. Список временных паролей (ТОЛЬКО владелец)
    case 'temp_passwords':
        requireAdmin();
        try {
            ensureTempPasswordsTable($pdo);
            $rows = $pdo->query('SELECT id, label, expires_at, revoked_at, last_used_at, created_at FROM temp_passwords ORDER BY id DESC LIMIT 50')->fetchAll();
            $now = date('Y-m-d H:i:s');
            foreach ($rows as &$r) {
                if ($r['revoked_at'] !== null) {
                    $r['status'] = 'revoked';
                } elseif ((string)$r['expires_at'] <= $now) {
                    $r['status'] = 'expired';
                } else {
                    $r['status'] = 'active';
                }
            }
            unset($r);
            respond(['items' => $rows, 'server_now' => $now]);
        } catch (Throwable $e) {
            respond(['error' => 'Не удалось загрузить список временных паролей: ' . $e->getMessage()], 500);
        }

    // 19. Создание временного пароля на ограниченный просмотр древа (ТОЛЬКО владелец)
    case 'create_temp_password':
        requireAdmin();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $label = trim((string)($b['label'] ?? ''));
        if ($label === '') {
            $label = 'Гостевой просмотр';
        }
        $customPass = trim((string)($b['password'] ?? ''));
        $plainPass = $customPass !== '' ? $customPass : generateReadableTempPassword(8);
        if (strlen($plainPass) < 4) {
            respond(['error' => 'Пароль должен содержать минимум 4 символа.'], 400);
        }

        $expiresAt = '';
        if (!empty($b['expires_at'])) {
            $ts = strtotime((string)$b['expires_at']);
            if ($ts === false || $ts <= time()) {
                respond(['error' => 'Укажите корректную будущую дату и время окончания.'], 400);
            }
            $expiresAt = date('Y-m-d H:i:s', $ts);
        } else {
            $hours = (float)($b['duration_hours'] ?? 24);
            if ($hours <= 0 || $hours > 24 * 365) {
                $hours = 24;
            }
            $expiresAt = date('Y-m-d H:i:s', time() + (int)round($hours * 3600));
        }

        try {
            ensureTempPasswordsTable($pdo);
            $hash = password_hash($plainPass, PASSWORD_BCRYPT);
            $stmt = $pdo->prepare('INSERT INTO temp_passwords (label, password_hash, expires_at) VALUES (?, ?, ?)');
            $stmt->execute([$label, $hash, $expiresAt]);
            $newId = (int)$pdo->lastInsertId();
            respond([
                'status'   => 'created',
                'password' => $plainPass,
                'item'     => [
                    'id'         => $newId,
                    'label'      => $label,
                    'expires_at' => $expiresAt,
                    'status'     => 'active',
                ],
            ], 201);
        } catch (Throwable $e) {
            respond(['error' => 'Не удалось создать временный пароль: ' . $e->getMessage()], 500);
        }

    // 20. Досрочный отзыв временного пароля (ТОЛЬКО владелец)
    case 'revoke_temp_password':
        requireAdmin();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        $b = getJsonBody();
        $id = (int)($b['id'] ?? 0);
        if ($id <= 0) {
            respond(['error' => 'Некорректный ID пароля.'], 400);
        }
        try {
            ensureTempPasswordsTable($pdo);
            $now = date('Y-m-d H:i:s');
            $pdo->prepare('UPDATE temp_passwords SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL')->execute([$now, $id]);
            respond(['status' => 'revoked', 'id' => $id]);
        } catch (Throwable $e) {
            respond(['error' => 'Не удалось отозвать пароль: ' . $e->getMessage()], 500);
        }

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
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            $pdo->beginTransaction();
            if ($clearApps) {
                $pdo->exec('DELETE FROM applications');
            }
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
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
            );
            foreach (['pageTitle', 'authTitle', 'siteTitle', 'footerLeft'] as $sk) {
                $stmtSet->execute([$sk, 'Семейный Архив']);
            }
            $pdo->commit();
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

            if ($clearPhotos) {
                $uploadDir = rtrim((string)$config['uploads']['dir'], '/\\');
                $allowedPhotoExt = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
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
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            respond(['error' => 'Ошибка очистки базы данных: ' . $e->getMessage()], 500);
        }

    // 27. Кэш координат мест для «Карты мира»
    case 'place_coords':
        if (validateCurrentSession($pdo) === null) {
            respond(['error' => 'Требуется авторизация.'], 401);
        }
        if (currentRole() === 'viewer') {
            respond(['coords' => []]);
        }
        try {
            ensurePlaceCoordsTable($pdo);
            $rows = $pdo->query('SELECT place_key, place_name, lat, lon, source FROM place_coords')->fetchAll();
            $map = [];
            foreach ($rows as $r) {
                $map[(string)$r['place_key']] = [
                    'name'   => (string)$r['place_name'],
                    'lat'    => (float)$r['lat'],
                    'lon'    => (float)$r['lon'],
                    'source' => (string)$r['source'],
                ];
            }
            respond(['coords' => $map]);
        } catch (Throwable $e) {
            respond(['error' => 'Ошибка загрузки координат: ' . $e->getMessage()], 500);
        }

    case 'save_place_coord':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        requireAdmin();
        $b = getJsonBody();
        $placeName = trim((string)($b['place_name'] ?? ''));
        $lat = isset($b['lat']) ? (float)$b['lat'] : null;
        $lon = isset($b['lon']) ? (float)$b['lon'] : null;
        $source = trim((string)($b['source'] ?? 'manual'));
        if ($placeName === '' || $lat === null || $lon === null) {
            respond(['error' => 'Укажите название места и координаты.'], 400);
        }
        $key = mb_strtolower(preg_replace('/\s+/u', ' ', $placeName), 'UTF-8');
        try {
            ensurePlaceCoordsTable($pdo);
            $stmt = $pdo->prepare(
                'INSERT INTO place_coords (place_key, place_name, lat, lon, source)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE place_name = VALUES(place_name), lat = VALUES(lat), lon = VALUES(lon), source = VALUES(source)'
            );
            $stmt->execute([$key, $placeName, $lat, $lon, $source ?: 'manual']);
            respond(['status' => 'saved', 'place_key' => $key, 'lat' => $lat, 'lon' => $lon]);
        } catch (Throwable $e) {
            respond(['error' => 'Ошибка сохранения координат: ' . $e->getMessage()], 500);
        }

    case 'delete_place_coord':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        requireAdmin();
        $b = getJsonBody();
        $placeName = trim((string)($b['place_name'] ?? ''));
        $key = mb_strtolower(preg_replace('/\s+/u', ' ', $placeName), 'UTF-8');
        if ($key !== '') {
            ensurePlaceCoordsTable($pdo);
            $pdo->prepare('DELETE FROM place_coords WHERE place_key = ?')->execute([$key]);
        }
        respond(['status' => 'deleted']);

    // 28. Семейный блокнот (текстовые и аудиозаметки; скрыт от временных паролей viewer)
    case 'notes_list':
        if (validateCurrentSession($pdo) === null) {
            respond(['error' => 'Требуется авторизация.'], 401);
        }
        if (currentRole() === 'viewer') {
            respond(['error' => 'Временный доступ разрешает только просмотр схемы древа.'], 403);
        }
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
            respond(['error' => 'Ошибка загрузки блокнота: ' . $e->getMessage()], 500);
        }

    case 'save_note':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        requireAdmin();
        $b = getJsonBody();
        $id = isset($b['id']) ? (int)$b['id'] : 0;
        $title = trim((string)($b['title'] ?? ''));
        if ($title === '') {
            $title = 'Заметка от ' . date('d.m.Y H:i');
        }
        $body = (string)($b['body'] ?? '');
        $tags = trim((string)($b['tags'] ?? ''));
        $personId = (isset($b['person_id']) && $b['person_id'] !== '' && $b['person_id'] !== null) ? (int)$b['person_id'] : null;
        $audioFile = trim((string)($b['audio_file'] ?? ''));
        $audioDuration = isset($b['audio_duration']) ? max(0, (int)$b['audio_duration']) : 0;

        try {
            ensureNotebookTable($pdo);
            if ($id > 0) {
                $stmt = $pdo->prepare(
                    'UPDATE notebook_notes
                     SET title = ?, body = ?, tags = ?, person_id = ?, audio_file = ?, audio_duration = ?
                     WHERE id = ?'
                );
                $stmt->execute([$title, $body, $tags !== '' ? $tags : null, $personId, $audioFile !== '' ? $audioFile : null, $audioDuration, $id]);
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO notebook_notes (title, body, tags, person_id, audio_file, audio_duration)
                     VALUES (?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([$title, $body, $tags !== '' ? $tags : null, $personId, $audioFile !== '' ? $audioFile : null, $audioDuration]);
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
        requireAdmin();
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
                $path = rtrim((string)$config['uploads']['dir'], '/\\') . '/' . $safe;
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
        requireAdmin();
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
        $targetPath = $uploadDir . '/' . $targetName;
        if (!@move_uploaded_file((string)$file['tmp_name'], $targetPath)) {
            respond(['error' => 'Не удалось сохранить аудиофайл на сервере.'], 500);
        }
        respond([
            'status' => 'uploaded',
            'file'   => $targetName,
            'url'    => $config['uploads']['url_prefix'] . $targetName,
        ]);

    case 'delete_note_audio':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(['error' => 'Метод не поддерживается.'], 405);
        }
        requireAdmin();
        $b = getJsonBody();
        $safe = basename(trim((string)($b['file'] ?? '')));
        if ($safe !== '' && strpos($safe, 'note_audio_') === 0) {
            $path = rtrim((string)$config['uploads']['dir'], '/\\') . '/' . $safe;
            if (is_file($path)) {
                @unlink($path);
            }
        }
        respond(['status' => 'ok']);

    default:
        respond(['error' => 'Неизвестное действие API.'], 404);
}
