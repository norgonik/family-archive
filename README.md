# Family Archive — Family Tree (Web + Windows Desktop)

An interactive family archive for managing a family tree, photo gallery, archival documents, timeline, migration map, and voice memories.

The project is available in **two fully compatible editions**:
1. **`web/`** — a private website for standard shared hosting (**PHP 8.0+ / MySQL**).
2. **`desktop/`** — a standalone offline desktop application for Windows (**PHP Desktop + SQLite**) that works without an internet connection.

Both editions use a **unified, interchangeable backup format (`.zip`)**, allowing you to freely transfer and synchronize data, photos, audio recordings, and place coordinates between your PC and website.

---

## Key Features

- **Interactive Family Tree (SVG):**
  - automatic generational layout, panning, zooming (mouse wheel and touch gestures), search, and filters;
  - view modes: **Full Tree**, **Selected Branch**, **Ancestors Only**, **Descendants Only**;
  - customizable color and thickness for male/female lines, circular portraits on person cards;
  - export the tree to **PNG**, **SVG**, and print a large poster or an individual person card.
- **Person Directory & Family Links:**
  - separate fields for **First Name**, **Patronymic / Middle Name**, **Last Name**, **Married Name**, **Birthplace**, **Residence**, and **Place of Death / Burial**;
  - convenient selection of father, mother (including single parents), and linking children directly from a person's card.
- **Gallery (Photos & Documents):**
  - "Photos" and "Documents" folders, tags, year taken, and search;
  - built-in image cropping, rotation, and compression before upload;
  - rectangular face/region tagging on group photos with a **"Set as Avatar"** button.
- **Timeline & Anniversary Calendar:**
  - unified feed of family life events (births, marriages, memorial dates) and a list of upcoming anniversaries for the next 30 days.
- **Relationships & Database Audit:**
  - relationship calculator between any two people;
  - automatic database audit (detecting unlinked cards, potential duplicates, and date inconsistencies).
- **World Map:**
  - three modes: **offline vector map** (176 countries + dynamic cities), **historical "Pre-1914" map**, and **online OpenStreetMap**;
  - markers for birth, residence, and burial locations, curved migration routes with a locomotive icon, and distance calculation;
  - automatic coordinate lookup via Nominatim and manual pin placement by clicking on the map.
- **Family Notebook (Text & Audio):**
  - notes with tags, linked to specific people and displayed directly in the person's side card;
  - microphone voice recording (`HTTPS` required in the web edition) and uploading existing audio files (`.mp3`, `.wav`, `.m4a`, `.ogg`, `.webm`);
  - *(Windows desktop edition only)* optional offline speech-to-text transcription powered by **`whisper.cpp`** (`small` model).
- **GEDCOM 5.5.1 (`.ged`) Import/Export:** supports UTF-8 and Windows-1251 encodings, with merge and full-replace modes.
- **Interchangeable `.zip` Backup (v4 format):** full export/import of all database tables, profile photos, gallery items, and audio recordings between PC and web.

---

## Repository Structure

```text
├── web/                        # Web edition (PHP 8.0+ / MySQL)
│   ├── index.html
│   ├── api.php
│   ├── api-client.js
│   ├── world-vector-data.js
│   ├── schema.sql
│   ├── config.example.php
│   ├── favicon.svg
│   ├── uploads/.htaccess
│   └── README_INSTALL.md       # Detailed hosting installation guide
├── desktop/                    # Windows desktop edition (PHP Desktop + SQLite)
│   ├── settings.json
│   ├── favicon.ico
│   ├── BUILD_WINDOWS_EXE.md    # Step-by-step guide for building .exe and setting up whisper.cpp
│   ├── FamilyArchiveSetup.iss  # Ready-to-use Inno Setup installer script
│   └── www/
├── LICENSE                     # MIT License
├── THIRD_PARTY_NOTICES.txt     # License notices for third-party components and geodata
└── .gitignore
```

---

## Quick Start

### 1. Web Edition (`web/`)
See [`web/README_INSTALL.md`](web/README_INSTALL.md) for the full guide.
1. Create a MySQL database and import `web/schema.sql` via phpMyAdmin.
2. Copy `web/config.example.php` to `web/config.php`, enter your MySQL credentials and `bcrypt` password hashes.
3. Upload the contents of `web/` to your hosting and ensure the `uploads/` folder is writable (`755` or `775`).

### 2. Windows Desktop Edition (`desktop/`)
See [`desktop/BUILD_WINDOWS_EXE.md`](desktop/BUILD_WINDOWS_EXE.md) for the full guide.
1. Download **PHP Desktop Chrome** (PHP 8.x) from [GitHub `cztomczak/phpdesktop`](https://github.com/cztomczak/phpdesktop) and extract it to `C:\FamilyArchiveBuild\`.
2. Copy the files from `desktop/` (`settings.json`, `favicon.ico`, `www/`, `LICENSE`, `THIRD_PARTY_NOTICES.txt`) into `C:\FamilyArchiveBuild\`.
3. Optionally, add offline speech recognition (`whisper.cpp` + `ggml-small.bin`) to `C:\FamilyArchiveBuild\whisper\`.
4. To build the `FamilyArchiveSetup.exe` installer, open `desktop/FamilyArchiveSetup.iss` in **Inno Setup** and click **Compile**.

---

## Before Publishing on GitHub

1. In [`LICENSE`](LICENSE), replace `<Ваше имя / GitHub Username>` with your name or username (keeping the line `Based on family-tree-template, Copyright (c) 2026 @norgonik`).
2. Make sure `.gitignore` is present so private `config.php`, `uploads/`, `.db` databases, and large binaries are not committed to the public repository.
3. Attach the compiled Windows installer `FamilyArchiveSetup.exe` under **GitHub Releases** (alongside `LICENSE` and `THIRD_PARTY_NOTICES.txt`).

---

## License & Third-Party Components

This project is licensed under the **[MIT License](LICENSE)**.  
Details on third-party components and data sources (OpenStreetMap / Nominatim ODbL 1.0, Natural Earth, PHP Desktop, CEF/Chromium, PHP, whisper.cpp) are listed in **[THIRD_PARTY_NOTICES.txt](THIRD_PARTY_NOTICES.txt)**.


-----

# Семейный архив — Родословное древо (Веб + Windows Desktop)

Интерактивный семейный архив для ведения родословного древа, фотогалереи, архивных документов, хронологии, карты переездов и голосовых воспоминаний.

Проект поставляется в **двух полностью совместимых вариантах**:
1. **`web/`** — закрытый веб-сайт для обычного виртуального хостинга (**PHP 8.0+ / MySQL**).
2. **`desktop/`** — автономная настольная программа для Windows (**PHP Desktop + SQLite**), работающая без интернета.

Обе версии используют **единый взаимозаменяемый формат резервной копии (`.zip`)**, что позволяет свободно переносить и синхронизировать данные, фотографии, аудиозаписи и координаты мест между компьютером и сайтом.

---

## Основные возможности

- **Интерактивное родословное древо (SVG):**
  - автоматическая раскладка по поколениям, панорамирование, масштабирование (колесо мыши и тач-жесты), поиск и фильтры;
  - режимы отображения: **«Всё древо»**, **«Ветвь выбранного»**, **«Только предки»**, **«Только потомки»**;
  - настройка цвета и толщины мужских/женских линий, круглые портреты в карточках;
  - экспорт схемы в **PNG**, **SVG** и печать большого плаката / отдельной карточки персоны.
- **Картотека и семейные союзы:**
  - раздельные поля **«Имя»**, **«Отчество»**, **«Фамилия»**, **«Фамилия в браке»**, **«Место рождения»**, **«Место жительства»**, **«Место смерти / захоронения»**;
  - удобный выбор отца, матери (включая одиночного родителя) и привязка детей прямо из карточки персоны.
- **Галерея (Фотографии и Документы):**
  - папки «Фотографии» и «Документы», теги, год съёмки и поиск;
  - встроенная обрезка, поворот и сжатие изображений перед загрузкой;
  - отметка лиц/областей прямоугольниками на групповых снимках и кнопка **«На аватар»**.
- **Хронология и календарь памятных дат:**
  - единая лента событий жизни семьи (рождения, браки, даты памяти) и список ближайших юбилеев на 30 дней.
- **Родство и проверка базы:**
  - калькулятор родственной связи между любыми двумя персонами;
  - автоматический аудит базы (поиск одиночных карточек, возможных дубликатов и несостыковок дат).
- **Карта мира:**
  - три режима: **векторная офлайн-карта** (176 стран + динамические города), **историческая карта «До 1914 г.»** и **онлайн-карта OpenStreetMap**;
  - отображение точек рождения, проживания и захоронения, кривые маршруты переезда с иконкой паровоза и расчёт расстояния;
  - автопоиск координат через Nominatim и ручная расстановка точек кликом по карте.
- **Семейный блокнот (текст и аудио):**
  - заметки с тегами, привязкой к персоне и отображением прямо в боковой карточке человека;
  - запись голоса с микрофона (в веб-версии требуется `HTTPS`) и загрузка готовых аудиофайлов (`.mp3`, `.wav`, `.m4a`, `.ogg`, `.webm`);
  - *(только в настольной версии для Windows)* опциональная офлайн-расшифровка аудио в текст на базе **`whisper.cpp`** (модель `small`).
- **Импорт/экспорт GEDCOM 5.5.1 (`.ged`):** поддержка UTF-8 и Windows-1251, режимы слияния и полной замены.
- **Взаимозаменяемый `.zip`-бэкап (формат v4):** полный экспорт/импорт всех таблиц базы данных, фотографий карточек, галереи и аудиозаписей между ПК и веб-сайтом.
- 
---
<img width="1917" height="1031" alt="Screenshot_30" src="https://github.com/user-attachments/assets/8739c5f2-fd5d-492c-bb1c-b6f7fc569caa" />
<img width="1915" height="1028" alt="Screenshot_31" src="https://github.com/user-attachments/assets/bbbd9fa0-334a-4444-b61a-412c5ae4a578" />
<img width="1910" height="1028" alt="Screenshot_32" src="https://github.com/user-attachments/assets/a5de01c4-599d-4df7-9481-04f894d230e9" />
<img width="1919" height="1032" alt="Screenshot_37" src="https://github.com/user-attachments/assets/87c0486b-90d6-4a00-b552-3550bf391f3e" />




---

## Структура репозитория

```text
├── web/                        # Веб-версия (PHP 8.0+ / MySQL)
│   ├── index.html
│   ├── api.php
│   ├── api-client.js
│   ├── world-vector-data.js
│   ├── schema.sql
│   ├── config.example.php
│   ├── favicon.svg
│   ├── uploads/.htaccess
│   └── README_INSTALL.md       # Подробная инструкция по установке на хостинг
├── desktop/                    # Настольная версия для Windows (PHP Desktop + SQLite)
│   ├── settings.json
│   ├── favicon.ico
│   ├── BUILD_WINDOWS_EXE.md    # Пошаговая инструкция по сборке .exe и подключению whisper.cpp
│   ├── FamilyArchiveSetup.iss  # Готовый скрипт установщика Inno Setup
│   └── www/
├── LICENSE                     # Лицензия MIT
├── THIRD_PARTY_NOTICES.txt     # Лицензионные уведомления сторонних компонентов и геоданных
└── .gitignore
```

---

## Быстрый старт

### 1. Веб-версия (`web/`)
Подробное руководство см. в [`web/README_INSTALL.md`](web/README_INSTALL.md).
1. Создайте базу данных MySQL и импортируйте `web/schema.sql` через phpMyAdmin.
2. Скопируйте `web/config.example.php` в `web/config.php`, укажите параметры MySQL и `bcrypt`-хэши паролей.
3. Загрузите содержимое папки `web/` на хостинг и убедитесь, что папка `uploads/` доступна для записи (`755` или `775`).

### 2. Настольная версия для Windows (`desktop/`)
Подробное руководство см. в [`desktop/BUILD_WINDOWS_EXE.md`](desktop/BUILD_WINDOWS_EXE.md).
1. Скачайте **PHP Desktop Chrome** (PHP 8.x) с [GitHub `cztomczak/phpdesktop`](https://github.com/cztomczak/phpdesktop) и распакуйте в `C:\FamilyArchiveBuild\`.
2. Скопируйте файлы из `desktop/` (`settings.json`, `favicon.ico`, `www/`, `LICENSE`, `THIRD_PARTY_NOTICES.txt`) в `C:\FamilyArchiveBuild\`.
3. При необходимости подключите офлайн-расшифровку речи (`whisper.cpp` + `ggml-small.bin`) в папку `C:\FamilyArchiveBuild\whisper\`.
4. Для создания установщика `FamilyArchiveSetup.exe` откройте `desktop/FamilyArchiveSetup.iss` в **Inno Setup** и нажмите **Compile**.

---

### 3. Скачать установочник

**[Скачать последнюю версию (`FamilyArchiveSetup.exe`) в разделе Releases](https://github.com/norgonik/family-archive/releases/download/family-tree/FamilyArchiveSetup.exe)**


## Лицензия и сторонние компоненты

Проект распространяется под лицензией **[MIT](LICENSE)**.  
Сведения об используемых сторонних компонентах и данных (OpenStreetMap / Nominatim ODbL 1.0, Natural Earth, PHP Desktop, CEF/Chromium, PHP, whisper.cpp) приведены в файле **[THIRD_PARTY_NOTICES.txt](THIRD_PARTY_NOTICES.txt)**.

----

=== 1. FOR THE ABOUT BLOCK (top-right on the repository page) ===

Description:
Family Archive: interactive family tree, photo gallery with face tagging, migration map, timeline, and notebook with offline speech transcription (Windows + Web + Android)

Topics:
genealogy family-tree gedcom php sqlite windows-desktop android


=== 2. FOR THE RELEASE PAGE (Releases section) ===

## Family Archive — Offline Version for Windows + Web Template

An offline application for managing a family tree, photo archive, migration map, and voice memories. Works completely locally without an internet connection (including offline speech-to-text transcription).

### Key Features
- **Interactive Family Tree (SVG):** automatic generational layout, "Selected Branch", "Ancestors Only", and "Descendants Only" modes, PNG/SVG export, and poster printing.
- **Person Directory & Family Links:** detailed cards with separate first/middle/patronymic name fields, birth and residence places, and direct linking of parents and children.
- **Gallery & Face Tagging:** "Photos" and "Documents" folders, built-in cropping, face tagging on group photos with a "Set as Avatar" button.
- **Timeline & Relationship Calculator:** family event feed, 30-day anniversary calendar, relationship path finder between any two people, and database audit for errors/duplicates.
- **World Map:** offline vector map, historical "Pre-1914" layer, detailed online OpenStreetMap, migration routes, and burial locations.
- **Notebook with Voice Recorder & Transcription:** microphone recording or audio file upload (`.mp3`, `.wav`, `.m4a`, `.ogg`, `.webm`) linked to a person, with built-in offline speech-to-text transcription (`whisper.cpp`, `small` model).
- **Bilingual Interface (RU / EN):** instant switching of the UI and speech recognition language in the app header.
- **Portable Mode for USB Flash Drives:** when selected during installation, the database and `uploads/` folder are stored next to the app so you can carry your archive and run it on any Windows PC without reinstalling.
- **PC ↔ Web ↔ Android Sync:** unified `.zip` backup format ("Save Project" / "Open Project") with the database, photos, audio notes, and coordinates, plus local Wi-Fi sync via QR code.

---

### Windows Installation
1. Download **`FamilyArchiveSetup.exe`** from **Assets** below and run the installer.
2. **If you see the blue Windows SmartScreen window ("Windows protected your PC"):** this is a standard warning for free apps without a paid digital certificate. Click **More info** → **Run anyway**.
3. Choose the installation folder (on your PC drive or a USB flash drive; for a USB drive, check **Portable mode**).
4. In standard PC installation, your data and photos are saved in `%APPDATA%\FamilyArchive\`; in portable mode, they are stored directly in the program folder.

### Web Edition (PHP 8.0+ / MySQL)
To deploy on your own hosting, use the files from the `web/` folder in the repository (detailed instructions in `web/README_INSTALL.md`). Data between the web edition and the Windows desktop app is fully compatible via `.zip` backups.

### Changelog (v1.0.3 — 2026-12-17)
- **Local Wi-Fi & QR-code sync with phone:** added Wi-Fi sync mode in the "Backup & GEDCOM" tab with QR code and one-time 6-digit code generation for direct transfer of the database and photos within your home network.
- **Fixes:** fixed display of the "Settings" tab in the desktop edition and added proper file version metadata to `FamilyArchiveSetup.exe`.

### Licenses
The project is distributed under the **MIT License** (`LICENSE` file). Licensing and attribution details for third-party components (`PHP Desktop`, `Chromium/CEF`, `PHP`, `whisper.cpp`, `OpenStreetMap`, `Natural Earth`) are provided in `THIRD_PARTY_NOTICES.txt`.


# История изменений

## [v1.0.3] — 2026-12-17

### Новое
- **Синхронизация с телефоном по локальному Wi-Fi и QR-коду:** во вкладке «Бэкап и GEDCOM» добавлен режим Wi-Fi обмена с генерацией QR-кода и одноразового 6-значного кода для прямой передачи базы и фотографий внутри домашней сети.

### Исправления
- Исправлено отображение вкладки «Настройки» в настольной версии.
- Добавлена корректная версия файла в свойствах установщика `FamilyArchiveSetup.exe`.
