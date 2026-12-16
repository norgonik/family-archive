<?php
// Скопируйте этот файл в config.php и заполните данные вашей базы MySQL на хостинге.
// ВАЖНО: Никогда не загружайте config.php в открытый репозиторий.

return [
    'db' => [
        'host' => 'localhost',
        'name' => 'family_archive',
        'user' => 'db_user',
        'pass' => 'db_password',
        'charset' => 'utf8mb4',
    ],

    // Хэши паролей (bcrypt).
    // Чтобы сгенерировать свой хэш, выполните в PHP:
    // echo password_hash('Ваш_Новый_Пароль', PASSWORD_BCRYPT);
    'auth' => [
        // Пароль администратора (личный кабинет с полным редактированием)
        // Замените на свой хэш перед публикацией!
        'admin_password_hash' => '$2y$10$REPLACE_WITH_REAL_BCRYPT_HASH_FOR_ADMIN',

        // Гостевой пароль для родственников (просмотр древа, опросник и подача заявок)
        // Замените на свой хэш перед публикацией!
        'guest_password_hash' => '$2y$10$REPLACE_WITH_REAL_BCRYPT_HASH_FOR_GUEST',
    ],

    'uploads' => [
        'dir' => __DIR__ . '/uploads',
        'url_prefix' => 'uploads/',
        'max_size_bytes' => 5 * 1024 * 1024, // 5 МБ
        'allowed_mime' => [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
        ],
    ],
];
