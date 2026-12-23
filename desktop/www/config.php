<?php
// Конфигурация автономной настольной версии «Семейный архив» для Windows (PHP Desktop + SQLite).
// Поддерживает два режима хранения данных:
// 1) Портативный (для USB-флешки или отдельной папки): если рядом с .exe есть файл portable.txt
//    (или уже лежат локальные archive.db / папка uploads/), то база, uploads/, backups/ и кэш карты
//    хранятся прямо в папке с программой — проект можно переносить на флешке без установки.
// 2) Обычный (для установки в Program Files): данные хранятся в %APPDATA%\FamilyArchive,
//    чтобы программа работала без прав администратора.

$appRootDir = dirname(__DIR__);
$portableMarker = $appRootDir . DIRECTORY_SEPARATOR . 'portable.txt';
$hasPortableMarker = is_file($portableMarker)
    || is_file($appRootDir . DIRECTORY_SEPARATOR . 'archive.db')
    || is_file($appRootDir . DIRECTORY_SEPARATOR . 'profiles.json')
    || is_dir($appRootDir . DIRECTORY_SEPARATOR . 'uploads');

if ($hasPortableMarker && is_writable($appRootDir)) {
    $dataDir = $appRootDir;
    $isPortable = true;
} else {
    $appDataBase = getenv('APPDATA');
    if (!$appDataBase) {
        $appDataBase = getenv('LOCALAPPDATA') ?: (__DIR__ . DIRECTORY_SEPARATOR . 'data');
    }
    $dataDir = rtrim($appDataBase, "/\\") . DIRECTORY_SEPARATOR . 'FamilyArchive';
    $isPortable = false;
}

if (!is_dir($dataDir)) {
    @mkdir($dataDir, 0775, true);
}

// Управление профилями (несколько независимых архивов)
$profilesFile = $dataDir . DIRECTORY_SEPARATOR . 'profiles.json';
$profilesData = [
    'active' => 'default',
    'items' => [
        'default' => ['id' => 'default', 'name' => 'Основной архив', 'created_at' => date('c')],
    ],
];

if (file_exists($profilesFile)) {
    $rawProfiles = @file_get_contents($profilesFile);
    $decodedProfiles = $rawProfiles ? json_decode($rawProfiles, true) : null;
    if (is_array($decodedProfiles) && !empty($decodedProfiles['items']) && is_array($decodedProfiles['items'])) {
        $profilesData = $decodedProfiles;
    }
} else {
    @file_put_contents($profilesFile, json_encode($profilesData, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}

$activeProfileId = (string)($profilesData['active'] ?? 'default');
if (!isset($profilesData['items'][$activeProfileId])) {
    $activeProfileId = 'default';
    if (!isset($profilesData['items']['default'])) {
        $profilesData['items']['default'] = ['id' => 'default', 'name' => 'Основной архив', 'created_at' => date('c')];
    }
    $profilesData['active'] = 'default';
}

if ($activeProfileId === 'default') {
    $profileDir = $dataDir;
} else {
    $profileDir = $dataDir . DIRECTORY_SEPARATOR . 'profiles' . DIRECTORY_SEPARATOR . $activeProfileId;
}

$uploadsDir = $profileDir . DIRECTORY_SEPARATOR . 'uploads';
$backupsDir = $profileDir . DIRECTORY_SEPARATOR . 'backups';

if (!is_dir($profileDir)) {
    @mkdir($profileDir, 0775, true);
}
if (!is_dir($uploadsDir)) {
    @mkdir($uploadsDir, 0775, true);
}
if (!is_dir($backupsDir)) {
    @mkdir($backupsDir, 0775, true);
}

return [
    'desktop' => [
        'mode' => true,
        'portable' => $isPortable,
        'data_dir' => $dataDir,
        'profile_dir' => $profileDir,
        'profiles_file' => $profilesFile,
        'active_profile' => $activeProfileId,
        'backups_dir' => $backupsDir,
        'security_file' => $dataDir . DIRECTORY_SEPARATOR . 'desktop_security.json',
    ],
    'db' => [
        'driver' => 'sqlite',
        'path' => $profileDir . DIRECTORY_SEPARATOR . 'archive.db',
    ],
    'uploads' => [
        'dir' => $uploadsDir,
        'url_prefix' => 'uploads/',
        'max_size_bytes' => 10 * 1024 * 1024, // 10 МБ для локальной работы
        'allowed_mime' => [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
        ],
    ],
];
