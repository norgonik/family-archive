# Инструкция по сборке настольной программы «Семейный архив» (.exe) для Windows

В этом комплекте уже подготовлены все адаптированные файлы веб-проекта для автономной работы на Windows через **PHP Desktop + SQLite**:
- `settings.json` — настройки окна и встроенного браузера PHP Desktop;
- `favicon.ico` — многослойная иконка приложения (16×16 — 256×256);
- `www/` — адаптированные файлы (`index.html`, `api-client.js`, `api.php`, `config.php`, `schema.sql`, `favicon.svg`).

База данных `archive.db` и загруженные фотографии (`uploads/`) автоматически создаются и сохраняются в папке пользователя `%APPDATA%\FamilyArchive\`, поэтому программа работает без прав администратора, даже если установлена в `Program Files`.

**Портативный режим (для USB-флешки):** если рядом с `FamilyArchive.exe` создать файл `portable.txt` (или отметить соответствующий пункт при установке через `FamilyArchiveSetup.exe`), программа автоматически начнёт хранить базу `archive.db`, папку `uploads/`, снимки `backups/` и кэш карты **прямо в папке с программой**. Такую флешку можно подключать к любому компьютеру на Windows и запускать `FamilyArchive.exe` без установки.

---

## Шаг 1. Скачайте PHP Desktop Chrome
1. Скачайте актуальную сборку **PHP Desktop Chrome** для Windows (с поддержкой PHP 8.x) с официального репозитория на GitHub (`cztomczak/phpdesktop`).
2. Распакуйте архив в рабочую папку, например: `C:\FamilyArchiveBuild\`.

## Шаг 2. Перенесите файлы проекта
1. Удалите демонстрационные файлы из папки `C:\FamilyArchiveBuild\www\`.
2. Скопируйте содержимое папки `www/` из этого комплекта в `C:\FamilyArchiveBuild\www\`.
3. Скопируйте `settings.json` и `favicon.ico` в корень `C:\FamilyArchiveBuild\` (с заменой существующего `settings.json`).

## Шаг 3. Проверьте расширения PHP (`php/php.ini`)
Откройте файл `C:\FamilyArchiveBuild\php\php.ini` в Блокноте и убедитесь, что раскомментированы (без `;` в начале строки) следующие расширения:
```ini
extension=pdo_sqlite
extension=sqlite3
extension=zip
extension=gd
extension=mbstring
extension=fileinfo
```
Также рекомендуется увеличить лимиты для загрузки фото и восстановления `.zip`-бэкапов:
```ini
upload_max_filesize = 64M
post_max_size = 64M
memory_limit = 256M
```

## Шаг 4. Проверьте запуск программы
1. Запустите `phpdesktop-chrome.exe` (при желании переименуйте его в `FamilyArchive.exe`).
2. Программа должна сразу открыться в режиме владельца без экрана входа и с демонстрационной карточкой.
3. Проверьте:
   - добавление/редактирование персоны;
   - загрузку фото в галерею (файл должен появиться в `%APPDATA%\FamilyArchive\uploads\`);
   - экспорт и восстановление `.zip`-бэкапа.

## Шаг 5. Замените встроенную иконку `.exe` (опционально)
Для замены значка самого файла `FamilyArchive.exe` в Проводнике Windows:
1. Откройте `FamilyArchive.exe` в бесплатной утилите **Resource Hacker**.
2. Выберите **Action → Replace Icon...**, укажите файл `favicon.ico` из этого комплекта и сохраните изменения (`Ctrl+S`).

## Шаг 6. Соберите установщик `Setup.exe` (через Inno Setup)
Чтобы распространять программу одним установщиком для Windows:
1. Установите **Inno Setup** (бесплатный инструмент).
2. Создайте новый скрипт (или используйте мастер) со следующими ключевыми параметрами:
   - Исполняемый файл: `C:\FamilyArchiveBuild\FamilyArchive.exe`
   - Включить все файлы и подпапки из `C:\FamilyArchiveBuild\` (`Flags: recursesubdirs createallsubdirs`)
   - Иконка установщика: `SetupIconFile=C:\FamilyArchiveBuild\favicon.ico`
   - Папка установки по умолчанию: `{autopf}\FamilyArchive`
3. Нажмите **Compile** — на выходе получится готовый автономный установщик `FamilyArchiveSetup.exe`.

---

## Шаг 7. Подключение офлайн-расшифровки аудио в текст (модель `small`)
Чтобы кнопка **«Расшифровать в текст»** во вкладке **«Блокнот»** работала полностью без интернета:
1. Создайте папку `C:\FamilyArchiveBuild\whisper\` (рядом с `FamilyArchive.exe` и `www\`).
2. Скачайте официальную сборку **whisper.cpp** для Windows (`whisper-bin-x64.zip` из релизов `ggml-org/whisper.cpp` на GitHub) и скопируйте из неё `whisper-cli.exe` (и сопутствующие `.dll`, если они есть в архиве) в папку `C:\FamilyArchiveBuild\whisper\`.
3. Скачайте языковую модель **`ggml-small.bin`** (~466 МБ, с Hugging Face: `ggerganov/whisper.cpp`) и положите её в ту же папку `C:\FamilyArchiveBuild\whisper\ggml-small.bin`.
4. Конвертация записи с микрофона в нужный формат (16 кГц моно WAV) происходит автоматически внутри программы — устанавливать `ffmpeg` не требуется.
