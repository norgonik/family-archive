# Detailed Installation and Setup Guide for the "Family Archive" Website

**Author:** @norgonik · **License:** MIT (see `LICENSE`)

This template is a ready-to-use private website for managing a family tree, relative profiles, a photo album, and submission requests from family members. Everything runs on standard **PHP + MySQL** hosting.

---

## 1. Hosting Requirements
Any standard shared web hosting will work:
* **PHP 7.4** or **8.0+** (8.1 / 8.2 recommended);
* **MySQL 5.7+** or **MariaDB 10.3+**;
* Enabled PHP extensions: `pdo_mysql`, `json`, `fileinfo`, `zip` (`ZipArchive` — required for full `.zip` backups);
* **HTTPS (SSL certificate)** — usually enabled for free in most hosting control panels.

---

## 2. Step 1 — Create the Database and Import Tables (`schema.sql`)
1. Open your hosting control panel → **MySQL Databases**.
2. Create a new database and a database user, and **save the database password**.
   * *Note:* on many hosting providers, database and user names are created with your account prefix.
3. Open **phpMyAdmin** (usually linked right inside the Databases section).
4. In the left sidebar of phpMyAdmin, **click the database you created** to open it.
5. Go to the **Import** tab at the top.
6. Click **Choose File** and select **`schema.sql`** from this archive.
7. Scroll down and click **Go** (or **Import**).
   * Five tables should appear: `persons`, `families`, `family_children`, `applications`, `site_settings`, along with one demo card.

---

## 3. Step 2 — Generate Your Passwords (bcrypt)
The website has two access levels, detected automatically when entering a password:
* **Owner (Administrator)** — sees the entire tree, edits and deletes cards, uploads photos, reviews relative submissions, customizes site appearance, and creates backups.
* **Relative (Guest)** — views the tree and cards, and can submit requests to add new people, edits, and photos.

The `config.php` file stores **secure hashes (`bcrypt`) rather than plain-text passwords**.
You can generate a bcrypt hash for any password using PHP's built-in `password_hash('Your_Password', PASSWORD_BCRYPT)` function (for example, in the server CLI or a local PHP script) — it outputs a string like `$2y$10$...`.

---

## 4. Step 3 — Configure `config.php`
1. Copy **`config.example.php`** and rename the copy to **`config.php`**.
2. Open `config.php` in a text editor and fill in:
   * `host` — MySQL server address (usually `localhost`);
   * `name` — name of the created database;
   * `user` — database username;
   * `pass` — database user password;
   * `admin_password_hash` — bcrypt hash of the owner password;
   * `guest_password_hash` — bcrypt hash of the password for relatives.
3. Save `config.php` in **UTF-8 without BOM** encoding.

---

## 5. Step 4 — Upload Files to Hosting and Set `uploads/` Permissions
1. Open your hosting File Manager (or an FTP client) and navigate to your site's root directory (usually `public_html`, `www`, or `htdocs`).
2. Upload the working files from the archive:
   * `index.html`
   * `favicon.svg`
   * `api.php`
   * `api-client.js`
   * `config.php` *(your configured file)*
   * the `uploads/` folder along with `uploads/.htaccess`
3. Check permissions on the **`uploads/`** folder:
   * Set folder permissions to **`755`** (if the server returns a write error when uploading photos, set **`775`**).
   * The `uploads/.htaccess` file already blocks any script execution inside the photos folder.

---

## 6. Step 5 — First Sign-In, Family Customization, and Getting Started
1. Open your website in a browser.
2. Enter the **owner (administrator) password**.
3. Go to the **GEDCOM Import & Unions** tab (visible only to the administrator):
   * **Site texts:** in the *Site Texts & Appearance* section, enter your family name, login screen description, header title, and footer text. Click **Save Site Appearance** — changes will immediately appear for all visitors.
   * **Clear demo data:** in the *Start Fresh* section, click **Clear Tree & Start from Scratch** (twice to confirm) to remove demo cards.
   * **Load your data:**
     * If you already have a family tree in **GEDCOM (`.ged`)** format, select the file in the *Import GEDCOM File* section and run the import.
     * Otherwise, go straight to the **Family Tree** tab and click **+ Add Person** / **+ Add Family**.

---

## 7. Backup and Site Migration
In the **GEDCOM Import & Unions** tab, there is a **Full Project Export & Restore (.zip)** section:
* **Download Full Backup (.zip)** — saves a single archive to your device containing the **entire MySQL database** (`backup.json`), **site appearance settings**, and **all photos from `uploads/`**.
* **Restore Project from .zip** — uploads the archive back to the server in chunks (bypassing hosting file-size limits) and fully restores the site.
