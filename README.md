**Language:** [English](#family-archive--family-tree-web--windows--android) | [Русский](#семейный-архив--родословное-древо-веб--windows--android)

---

# Family Archive — Family Tree (Web + Windows + Android)

An interactive family archive for managing a family tree, photo gallery, archival documents, timeline, migration map, and voice memories.

The project is available in **three fully compatible editions**:
1. **`web/`** — a private website for standard shared hosting (**PHP 8.0+ / MySQL**).
2. **`desktop/`** — a standalone offline desktop application for Windows (**PHP Desktop + SQLite**).
3. **Android (`.apk`)** — an offline mobile app available in the **Releases** section.

All editions share a **unified, interchangeable backup format (`.zip`)**, and the Windows and Android apps also support **direct local Wi-Fi synchronization via QR code** without internet access or third-party servers.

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
- **Bilingual Interface (RU / EN) & Themes:** instant switching between Russian and English, plus light and dark themes.
- **GEDCOM 5.5.1 (`.ged`) Import/Export:** supports UTF-8 and Windows-1251 encodings, with merge and full-replace modes.
- **Interchangeable `.zip` Backup & Wi-Fi Sync:** full export/import of all database tables, profile photos, gallery items, and audio recordings across PC, Android, and Web.

---

## Downloads (Windows & Android)

Ready-to-use installers are published in the repository's **Releases** section:
- **Windows:** `FamilyArchiveSetup.exe` *(supports standard installation and portable USB flash drive mode)*.
- **Android:** `.apk` package for offline mobile use.

---

## Quick Start & Documentation

### 1. Web Edition (`web/`)
- **English guide:** [`web/README_INSTALL-en.md`](web/README_INSTALL-en.md)
- **Русская инструкция:** [`web/README_INSTALL.md`](web/README_INSTALL.md)

1. Create a MySQL database and import `web/schema.sql` via phpMyAdmin.
2. Copy `web/config.example.php` to `web/config.php`, enter your MySQL credentials and `bcrypt` password hashes.
3. Upload the contents of `web/` to your hosting and ensure the `uploads/` folder is writable (`755` or `775`).

### 2. Windows Desktop Edition (`desktop/`)
- **English guide:** [`desktop/BUILD_WINDOWS_EXE-en.md`](desktop/BUILD_WINDOWS_EXE-en.md)
- **Русская инструкция:** [`desktop/BUILD_WINDOWS_EXE.md`](desktop/BUILD_WINDOWS_EXE.md)

1. Download **PHP Desktop Chrome** (PHP 8.x) from `cztomczak/phpdesktop` on GitHub and extract it to `C:\FamilyArchiveBuild\`.
2. Copy the files from `desktop/` (`settings.json`, `favicon.ico`, `www/`, `LICENSE`, `THIRD_PARTY_NOTICES.txt`) into `C:\FamilyArchiveBuild\`.
3. Optionally, add offline speech recognition (`whisper.cpp` + `ggml-small.bin`) to `C:\FamilyArchiveBuild\whisper\`.
4. To build `FamilyArchiveSetup.exe`, open `desktop/FamilyArchiveSetup.iss` in **Inno Setup** and click **Compile**.

### 3. Android Mobile Edition (`.apk`)
1. Download the `.apk` file from **Releases** directly to your phone.
2. Open the downloaded file. If Android asks for permission to install apps from your browser or file manager, allow it in settings and tap **Install**.
3. Transfer your archive between PC and phone:
   - **Over local Wi-Fi (QR code):** in the desktop app, open **Backup & GEDCOM → Enable Wi-Fi Sync** and scan the QR code with your phone.
   - **Via `.zip` backup:** use **Save Project** / **Open Project** (compatible across Windows, Android, and Web).

---

## Repository Structure

```text
├── web/                        # Web edition (PHP 8.0+ / MySQL)
│   ├── README_INSTALL.md       # Hosting installation guide (RU)
│   ├── README_INSTALL-en.md    # Hosting installation guide (EN)
│   ├── schema.sql
│   ├── config.example.php
│   └── ...
├── desktop/                    # Windows desktop edition (PHP Desktop + SQLite)
│   ├── BUILD_WINDOWS_EXE.md    # Windows .exe build guide (RU)
│   ├── BUILD_WINDOWS_EXE-en.md # Windows .exe build guide (EN)
│   ├── FamilyArchiveSetup.iss  # Inno Setup installer script
│   └── www/
├── LICENSE                     # MIT License
├── THIRD_PARTY_NOTICES.txt     # License notices for third-party components and geodata
└── .gitignore
```

---

## Changelog

### [v1.0.3] — 2026-12-17
- **Local Wi-Fi & QR-code sync with phone:** added Wi-Fi sync mode in the "Backup & GEDCOM" tab with QR code and one-time 6-digit code generation for direct transfer of the database and photos within a home network.
- **Fixes:** fixed display of the "Settings" tab in the desktop edition and added proper file version metadata to `FamilyArchiveSetup.exe`.

---

## License & Third-Party Components

This project is licensed under the **[MIT License](LICENSE)**.  
Details on third-party components and data sources (OpenStreetMap / Nominatim ODbL 1.0, Natural Earth, PHP Desktop, CEF/Chromium, PHP, whisper.cpp) are listed in **[THIRD_PARTY_NOTICES.txt](THIRD_PARTY_NOTICES.txt)**.

---
---

**Язык:** [English](#family-archive--family-tree-web--windows--android) | [Русский](#семейный-архив--родословное-древо-веб--windows--android)

# Семейный архив — Родословное древо (Веб + Windows + Android)

Интерактивный семейный архив для ведения родословного древа, фотогалереи, архивных документов, хронологии, карты переездов и голосовых воспоминаний.

Проект поставляется в **трёх полностью совместимых вариантах**:
1. **`web/`** — закрытый веб-сайт для обычного виртуального хостинга (**PHP 8.0+ / MySQL**).
2. **`desktop/`** — автономная настольная программа для Windows (**PHP Desktop + SQLite**), работающая без интернета.
3. **Android (`.apk`)** — мобильное офлайн-приложение в разделе **Releases**.

Все версии используют **единый взаимозаменяемый формат резервной копии (`.zip`)**, а программы для Windows и Android также поддерживают **прямую синхронизацию по локальному Wi-Fi и QR-коду** без интернета и сторонних серверов.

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
- **Двуязычный интерфейс (RU / EN) и темы:** мгновенное переключение русского и английского языков, светлая и тёмная темы.
- **Импорт/экспорт GEDCOM 5.5.1 (`.ged`):** поддержка UTF-8 и Windows-1251, режимы слияния и полной замены.
- **Взаимозаменяемый `.zip`-бэкап и Wi-Fi синхронизация:** полный перенос базы данных, фотографий, аудиозаписей и координат между ПК, Android и веб-сайтом.

---

## Скачать готовые сборки (Windows и Android)

Установочные файлы доступны в разделе **Releases** репозитория:
- **Windows:** `FamilyArchiveSetup.exe` *(поддерживает обычную установку и портативный режим для USB-флешки)*.
- **Android:** `.apk` для автономной работы на телефоне.

---

## Быстрый старт и инструкции

### 1. Веб-версия (`web/`)
- **Русская инструкция:** [`web/README_INSTALL.md`](web/README_INSTALL.md)
- **English guide:** [`web/README_INSTALL-en.md`](web/README_INSTALL-en.md)

1. Создайте базу данных MySQL и импортируйте `web/schema.sql` через phpMyAdmin.
2. Скопируйте `web/config.example.php` в `web/config.php`, укажите параметры MySQL и `bcrypt`-хэши паролей.
3. Загрузите содержимое папки `web/` на хостинг и убедитесь, что папка `uploads/` доступна для записи (`755` или `775`).

### 2. Настольная версия для Windows (`desktop/`)
- **Русская инструкция:** [`desktop/BUILD_WINDOWS_EXE.md`](desktop/BUILD_WINDOWS_EXE.md)
- **English guide:** [`desktop/BUILD_WINDOWS_EXE-en.md`](desktop/BUILD_WINDOWS_EXE-en.md)

1. Скачайте **PHP Desktop Chrome** (PHP 8.x) с `cztomczak/phpdesktop` на GitHub и распакуйте в `C:\FamilyArchiveBuild\`.
2. Скопируйте файлы из `desktop/` (`settings.json`, `favicon.ico`, `www/`, `LICENSE`, `THIRD_PARTY_NOTICES.txt`) в `C:\FamilyArchiveBuild\`.
3. При необходимости подключите офлайн-расшифровку речи (`whisper.cpp` + `ggml-small.bin`) в папку `C:\FamilyArchiveBuild\whisper\`.
4. Для создания установщика `FamilyArchiveSetup.exe` откройте `desktop/FamilyArchiveSetup.iss` в **Inno Setup** и нажмите **Compile**.

### 3. Мобильная версия для Android (`.apk`)
1. Скачайте `.apk`-файл из раздела **Releases** прямо на телефон.
2. Откройте скачанный файл. Если Android запросит разрешение на установку приложений из браузера или файлового менеджера, разрешите его в настройках и нажмите **«Установить»**.
3. Перенос базы и фотографий между ПК и телефоном:
   - **По локальному Wi-Fi (по QR-коду):** в программе на ПК откройте вкладку **«Бэкап и GEDCOM» → «Включить Wi-Fi обмен»** и отсканируйте QR-код с телефона.
   - **Через файл-бэкап `.zip`:** через кнопки **«Сохранить проект»** / **«Открыть проект»** (единый формат для Windows, Android и веб-версии).

---

## Структура репозитория

```text
├── web/                        # Веб-версия (PHP 8.0+ / MySQL)
│   ├── README_INSTALL.md       # Подробная инструкция по установке на хостинг (RU)
│   ├── README_INSTALL-en.md    # Подробная инструкция по установке на хостинг (EN)
│   ├── schema.sql
│   ├── config.example.php
│   └── ...
├── desktop/                    # Настольная версия для Windows (PHP Desktop + SQLite)
│   ├── BUILD_WINDOWS_EXE.md    # Инструкция по сборке .exe и whisper.cpp (RU)
│   ├── BUILD_WINDOWS_EXE-en.md # Инструкция по сборке .exe и whisper.cpp (EN)
│   ├── FamilyArchiveSetup.iss  # Скрипт установщика Inno Setup
│   └── www/
├── LICENSE                     # Лицензия MIT
├── THIRD_PARTY_NOTICES.txt     # Лицензионные уведомления сторонних компонентов и геоданных
└── .gitignore
```

---

## История изменений

### [v1.0.3] — 2026-12-17
- **Синхронизация с телефоном по локальному Wi-Fi и QR-коду:** во вкладке «Бэкап и GEDCOM» добавлен режим Wi-Fi обмена с генерацией QR-кода и одноразового 6-значного кода для прямой передачи базы и фотографий внутри домашней сети.
- **Исправления:** исправлено отображение вкладки «Настройки» в настольной версии, добавлена корректная версия файла в свойствах установщика `FamilyArchiveSetup.exe`.

---

## Лицензия и сторонние компоненты

Проект распространяется под лицензией **[MIT](LICENSE)**.  
Сведения об используемых сторонних компонентах и данных (OpenStreetMap / Nominatim ODbL 1.0, Natural Earth, PHP Desktop, CEF/Chromium, PHP, whisper.cpp) приведены в файле **[THIRD_PARTY_NOTICES.txt](THIRD_PARTY_NOTICES.txt)**.


---

<img width="1913" height="1026" alt="Screenshot_33" src="https://github.com/user-attachments/assets/17f62b12-b574-49b7-94dc-e70c3c3d5ecf" />
<img width="1910" height="1028" alt="Screenshot_32" src="https://github.com/user-attachments/assets/67a20759-bc0b-4338-abbe-a76602fd3ab2" />
<img width="1915" height="1028" alt="Screenshot_31" src="https://github.com/user-attachments/assets/d5e94efd-8c8a-4d39-bbf3-baf950bfe3e9" />
<img width="1917" height="1031" alt="Screenshot_30" src="https://github.com/user-attachments/assets/fa8c0a61-c361-47b3-af24-641ea3533fc5" />
<img width="1915" height="1030" alt="Screenshot_34" src="https://github.com/user-attachments/assets/e1263bd1-25c3-4a02-b607-3f6003f7256a" />
