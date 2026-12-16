-- Разметка базы данных MySQL для шаблона «Семейный архив»
-- Автор: @norgonik | Лицензия: MIT
-- Полностью совместима с моделью GEDCOM (persons, families с husband_id/wife_id, family_children).
-- Перед импортом в phpMyAdmin выберите вашу базу данных в левом меню.

SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS `family_children`;
DROP TABLE IF EXISTS `families`;
DROP TABLE IF EXISTS `applications`;
DROP TABLE IF EXISTS `persons`;

-- 1. Карточки персон (Individual / INDI)
CREATE TABLE `persons` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `gedcom_id` VARCHAR(64) DEFAULT NULL COMMENT 'Идентификатор персоны из GEDCOM (например I1)',
  `full_name` VARCHAR(255) NOT NULL COMMENT 'ФИО',
  `maiden_name` VARCHAR(255) DEFAULT NULL COMMENT 'Девичья фамилия',
  `gender` ENUM('M', 'F', 'O') NOT NULL DEFAULT 'M' COMMENT 'Пол',
  `birth_date` VARCHAR(50) DEFAULT NULL COMMENT 'Дата рождения',
  `death_date` VARCHAR(50) DEFAULT NULL COMMENT 'Дата смерти',
  `birth_place` VARCHAR(255) DEFAULT NULL COMMENT 'Место рождения',
  `residence` VARCHAR(255) DEFAULT NULL COMMENT 'Место проживания',
  `occupation` VARCHAR(255) DEFAULT NULL COMMENT 'Род занятий / профессия',
  `biography` TEXT DEFAULT NULL COMMENT 'История жизни и заметки',
  `photo_url` VARCHAR(500) DEFAULT NULL COMMENT 'Путь к фотографии в uploads/',
  `document_links` TEXT DEFAULT NULL COMMENT 'Ссылки на архивные документы (JSON или текст)',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  INDEX `idx_persons_gedcom_id` (`gedcom_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Семейные союзы (Family / FAM)
CREATE TABLE `families` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `gedcom_id` VARCHAR(64) DEFAULT NULL COMMENT 'Идентификатор семьи из GEDCOM (например F1)',
  `husband_id` INT UNSIGNED DEFAULT NULL COMMENT 'ID мужа / отца (persons.id)',
  `wife_id` INT UNSIGNED DEFAULT NULL COMMENT 'ID жены / матери (persons.id)',
  `marriage_date` VARCHAR(50) DEFAULT NULL COMMENT 'Дата брака',
  `marriage_place` VARCHAR(255) DEFAULT NULL COMMENT 'Место брака',
  `notes` VARCHAR(500) DEFAULT NULL COMMENT 'Заметки о семье',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_families_gedcom_id` (`gedcom_id`),
  CONSTRAINT `fk_family_husband` FOREIGN KEY (`husband_id`) REFERENCES `persons` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_family_wife` FOREIGN KEY (`wife_id`) REFERENCES `persons` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Дети в семейных союзах (связь родитель-ребёнок / CHIL)
CREATE TABLE `family_children` (
  `family_id` INT UNSIGNED NOT NULL,
  `child_id` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`family_id`, `child_id`),
  CONSTRAINT `fk_fc_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_fc_child` FOREIGN KEY (`child_id`) REFERENCES `persons` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Заявки из опросника родственников (модерация перед добавлением в древо)
CREATE TABLE `applications` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `applicant_name` VARCHAR(255) NOT NULL COMMENT 'Кто отправил заявку',
  `applicant_relation` VARCHAR(255) DEFAULT NULL COMMENT 'Кем приходится',
  `applicant_contact` VARCHAR(255) DEFAULT NULL COMMENT 'Контакт для связи',
  `target_person_id` INT UNSIGNED DEFAULT NULL COMMENT 'ID персоны, если это правка существующей карточки',
  `action_type` ENUM('add_person', 'update_person', 'add_story') NOT NULL DEFAULT 'add_person',
  `payload_json` LONGTEXT NOT NULL COMMENT 'Данные из анкеты опросника (JSON)',
  `photo_url` VARCHAR(500) DEFAULT NULL COMMENT 'Прикреплённое фото',
  `status` ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
  `admin_comment` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `reviewed_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `fk_app_target_person` FOREIGN KEY (`target_person_id`) REFERENCES `persons` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Настройки текстов и оформления сайта (редактируются владельцем)
CREATE TABLE IF NOT EXISTS `site_settings` (
  `setting_key` VARCHAR(64) NOT NULL,
  `setting_value` TEXT DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- Начальная демонстрационная карточка (можно отредактировать или очистить в панели владельца)
INSERT INTO `persons` (`gedcom_id`, `full_name`, `gender`, `birth_date`, `occupation`, `biography`)
VALUES ('I1', 'Соколов Алексей Николаевич', 'M', '15.05.1955', 'Основатель семейного архива', 'Демонстрационная карточка. Вы можете отредактировать её или очистить древо в панели владельца.');

-- 6. Временные пароли (ограниченный гостевой доступ «только древо»)
CREATE TABLE IF NOT EXISTS `temp_passwords` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `label` VARCHAR(255) DEFAULT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `revoked_at` DATETIME DEFAULT NULL,
  `last_used_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_tp_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Галерея фотографий и архивных документов
CREATE TABLE IF NOT EXISTS `gallery_items` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title` VARCHAR(255) NOT NULL,
  `folder` ENUM('photo', 'document') NOT NULL DEFAULT 'photo',
  `tags` VARCHAR(500) DEFAULT NULL,
  `year_taken` VARCHAR(50) DEFAULT NULL,
  `description` TEXT DEFAULT NULL,
  `image_url` VARCHAR(500) NOT NULL,
  `uploaded_by` VARCHAR(255) DEFAULT NULL,
  `status` ENUM('approved', 'pending', 'rejected') NOT NULL DEFAULT 'approved',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_gallery_status_folder` (`status`, `folder`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Привязка персон и областей (лиц) на фотографиях/документах галереи
CREATE TABLE IF NOT EXISTS `gallery_person_tags` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Кэш координат мест (карта мира)
CREATE TABLE IF NOT EXISTS `place_coords` (
  `place_key` VARCHAR(255) NOT NULL,
  `place_name` VARCHAR(255) NOT NULL,
  `lat` DOUBLE NOT NULL,
  `lon` DOUBLE NOT NULL,
  `source` VARCHAR(50) NOT NULL DEFAULT 'manual',
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`place_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. Семейный блокнот (текстовые и голосовые заметки)
CREATE TABLE IF NOT EXISTS `notebook_notes` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
