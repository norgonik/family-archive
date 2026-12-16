-- Разметка базы данных SQLite для настольной программы «Семейный архив» (Windows)
-- Автор оригинала: @norgonik | Лицензия: MIT
-- Полностью совместима с моделью GEDCOM (persons, families с husband_id/wife_id, family_children).

PRAGMA foreign_keys = ON;

-- 1. Карточки персон (Individual / INDI)
CREATE TABLE IF NOT EXISTS persons (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  gedcom_id TEXT DEFAULT NULL,
  full_name TEXT NOT NULL,
  maiden_name TEXT DEFAULT NULL,
  gender TEXT NOT NULL DEFAULT 'M' CHECK (gender IN ('M', 'F', 'O')),
  birth_date TEXT DEFAULT NULL,
  death_date TEXT DEFAULT NULL,
  birth_place TEXT DEFAULT NULL,
  residence TEXT DEFAULT NULL,
  occupation TEXT DEFAULT NULL,
  biography TEXT DEFAULT NULL,
  photo_url TEXT DEFAULT NULL,
  document_links TEXT DEFAULT NULL,
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TEXT DEFAULT NULL
);

CREATE INDEX IF NOT EXISTS idx_persons_gedcom_id ON persons(gedcom_id);

-- 2. Семейные союзы (Family / FAM)
CREATE TABLE IF NOT EXISTS families (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  gedcom_id TEXT DEFAULT NULL,
  husband_id INTEGER DEFAULT NULL REFERENCES persons(id) ON DELETE SET NULL,
  wife_id INTEGER DEFAULT NULL REFERENCES persons(id) ON DELETE SET NULL,
  marriage_date TEXT DEFAULT NULL,
  marriage_place TEXT DEFAULT NULL,
  notes TEXT DEFAULT NULL,
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_families_gedcom_id ON families(gedcom_id);

-- 3. Дети в семейных союзах (связь родитель-ребёнок / CHIL)
CREATE TABLE IF NOT EXISTS family_children (
  family_id INTEGER NOT NULL REFERENCES families(id) ON DELETE CASCADE,
  child_id INTEGER NOT NULL REFERENCES persons(id) ON DELETE CASCADE,
  PRIMARY KEY (family_id, child_id)
);

-- 4. Настройки текстов и оформления программы
CREATE TABLE IF NOT EXISTS site_settings (
  setting_key TEXT PRIMARY KEY NOT NULL,
  setting_value TEXT DEFAULT NULL,
  updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- 5. Галерея фотографий и архивных документов
CREATE TABLE IF NOT EXISTS gallery_items (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  title TEXT NOT NULL,
  folder TEXT NOT NULL DEFAULT 'photo' CHECK (folder IN ('photo', 'document')),
  tags TEXT DEFAULT NULL,
  year_taken TEXT DEFAULT NULL,
  description TEXT DEFAULT NULL,
  image_url TEXT NOT NULL,
  uploaded_by TEXT DEFAULT NULL,
  status TEXT NOT NULL DEFAULT 'approved' CHECK (status IN ('approved', 'pending', 'rejected')),
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_gallery_status_folder ON gallery_items(status, folder);

-- 6. Привязка персон и областей (лиц) на фотографиях/документах галереи
CREATE TABLE IF NOT EXISTS gallery_person_tags (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  gallery_item_id INTEGER NOT NULL REFERENCES gallery_items(id) ON DELETE CASCADE,
  person_id INTEGER NOT NULL REFERENCES persons(id) ON DELETE CASCADE,
  x_pct REAL DEFAULT NULL,
  y_pct REAL DEFAULT NULL,
  w_pct REAL DEFAULT NULL,
  h_pct REAL DEFAULT NULL,
  note TEXT DEFAULT NULL,
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_gpt_item ON gallery_person_tags(gallery_item_id);
CREATE INDEX IF NOT EXISTS idx_gpt_person ON gallery_person_tags(person_id);

-- Начальная демонстрационная карточка (добавляется только если база пустая)
INSERT INTO persons (gedcom_id, full_name, gender, birth_date, occupation, biography)
SELECT 'I1', 'Соколов Алексей Николаевич', 'M', '15.05.1955', 'Основатель семейного архива',
       'Демонстрационная карточка. Вы можете отредактировать её или очистить древо в разделе «Импорт и управление».'
WHERE NOT EXISTS (SELECT 1 FROM persons);

-- 7. Блокнот (письменные и аудиозаметки)
CREATE TABLE IF NOT EXISTS notebook_notes (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  title TEXT NOT NULL DEFAULT 'Без названия',
  body TEXT DEFAULT '',
  tags TEXT DEFAULT '',
  person_id INTEGER DEFAULT NULL REFERENCES persons(id) ON DELETE SET NULL,
  audio_file TEXT DEFAULT NULL,
  audio_duration INTEGER DEFAULT 0,
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_notebook_updated ON notebook_notes(updated_at);
