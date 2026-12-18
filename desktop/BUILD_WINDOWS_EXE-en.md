# Build Guide for the "Family Archive" Windows Desktop App (.exe)

This kit already includes all web project files adapted for offline operation on Windows via **PHP Desktop + SQLite**:
- `settings.json` — window and embedded PHP Desktop browser settings;
- `favicon.ico` — multi-layer application icon (16×16 — 256×256);
- `www/` — adapted files (`index.html`, `api-client.js`, `api.php`, `config.php`, `schema.sql`, `favicon.svg`).

The `archive.db` database and uploaded photos (`uploads/`) are automatically created and stored in the user's `%APPDATA%\FamilyArchive\` folder, so the app runs without administrator privileges even when installed in `Program Files`.

**Portable mode (for a USB flash drive):** if you create a `portable.txt` file next to `FamilyArchive.exe` (or check the corresponding option during installation via `FamilyArchiveSetup.exe`), the app will automatically store `archive.db`, `uploads/`, `backups/`, and the map cache **directly inside the program folder**. You can plug this USB drive into any Windows PC and run `FamilyArchive.exe` without installation.

---

## Step 1. Download PHP Desktop Chrome
1. Download the latest **PHP Desktop Chrome** build for Windows (with PHP 8.x support) from the official GitHub repository (`cztomczak/phpdesktop`).
2. Extract the archive into a working folder, for example: `C:\FamilyArchiveBuild\`.

## Step 2. Copy the Project Files
1. Delete the demo files from `C:\FamilyArchiveBuild\www\`.
2. Copy the contents of `www/` from this kit into `C:\FamilyArchiveBuild\www\`.
3. Copy `settings.json` and `favicon.ico` into the root of `C:\FamilyArchiveBuild\` (replacing the existing `settings.json`).

## Step 3. Check PHP Extensions (`php/php.ini`)
Open `C:\FamilyArchiveBuild\php\php.ini` in Notepad and make sure the following extensions are uncommented (no `;` at the start of the line):
```ini
extension=pdo_sqlite
extension=sqlite3
extension=zip
extension=gd
extension=mbstring
extension=fileinfo
```
It is also recommended to increase limits for photo uploads and `.zip` backup restoration:
```ini
upload_max_filesize = 64M
post_max_size = 64M
memory_limit = 256M
```

## Step 4. Test Launching the App
1. Run `phpdesktop-chrome.exe` (optionally rename it to `FamilyArchive.exe`).
2. The app should open directly in owner mode without a login screen and with a demo card.
3. Verify:
   - adding/editing a person;
   - uploading a photo to the gallery (the file should appear in `%APPDATA%\FamilyArchive\uploads\`);
   - exporting and restoring a `.zip` backup.

## Step 5. Replace the Embedded `.exe` Icon (Optional)
To change the icon of `FamilyArchive.exe` itself in Windows Explorer:
1. Open `FamilyArchive.exe` in the free **Resource Hacker** utility.
2. Choose **Action → Replace Icon...**, select `favicon.ico` from this kit, and save changes (`Ctrl+S`).

## Step 6. Build the `Setup.exe` Installer (via Inno Setup)
To distribute the app as a single Windows installer:
1. Install **Inno Setup** (free tool).
2. Create a new script (or use the wizard) with these key parameters:
   - Executable file: `C:\FamilyArchiveBuild\FamilyArchive.exe`
   - Include all files and subfolders from `C:\FamilyArchiveBuild\` (`Flags: recursesubdirs createallsubdirs`)
   - Installer icon: `SetupIconFile=C:\FamilyArchiveBuild\favicon.ico`
   - Default installation folder: `{autopf}\FamilyArchive`
3. Click **Compile** — this will produce the standalone `FamilyArchiveSetup.exe` installer.

---

## Step 7. Enable Offline Speech-to-Text (`small` model)
To make the **Transcribe to text** button in the **Notebook** tab work completely offline:
1. Create a `C:\FamilyArchiveBuild\whisper\` folder (next to `FamilyArchive.exe` and `www\`).
2. Download the official **whisper.cpp** build for Windows (`whisper-bin-x64.zip` from `ggml-org/whisper.cpp` releases on GitHub) and copy `whisper-cli.exe` (along with any accompanying `.dll` files from the archive) into `C:\FamilyArchiveBuild\whisper\`.
3. Download the **`ggml-small.bin`** language model (~466 MB, from Hugging Face: `ggerganov/whisper.cpp`) and place it in the same folder: `C:\FamilyArchiveBuild\whisper\ggml-small.bin`.
4. Microphone recordings are automatically converted to the required format (16 kHz mono WAV) inside the app — installing `ffmpeg` is not required.
