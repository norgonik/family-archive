// Локальный адаптер для Android (Capacitor SQLite + Filesystem + ZIP-бэкап)
// Совместим с интерфейсом FamilyArchiveAPI из настольной и веб-версии.
// При отсутствии нативного SQLite (например, при открытии в браузере ПК) автоматически работает через IndexedDB.

(function () {
  const PROFILES_KEY = 'fa_mobile_profiles_v1';

  function getCap() {
    return (typeof window !== 'undefined' && window.Capacitor) ? window.Capacitor : null;
  }
  function getPlugins() {
    const cap = getCap();
    return (cap && cap.Plugins) ? cap.Plugins : {};
  }
  function hasSQLite() {
    const p = getPlugins();
    return Boolean(p.CapacitorSQLite && typeof p.CapacitorSQLite.createConnection === 'function');
  }
  function hasFilesystem() {
    const p = getPlugins();
    return Boolean(p.Filesystem && typeof p.Filesystem.writeFile === 'function');
  }

  function arrayBufferToBase64(buffer) {
    const bytes = new Uint8Array(buffer);
    const chunk = 0x8000;
    let binary = '';
    for (let i = 0; i < bytes.length; i += chunk) {
      binary += String.fromCharCode.apply(null, bytes.subarray(i, i + chunk));
    }
    return btoa(binary);
  }

  function base64ToUint8Array(b64) {
    const clean = String(b64 || '').replace(/^data:[^;]+;base64,/, '');
    const bin = atob(clean);
    const len = bin.length;
    const bytes = new Uint8Array(len);
    for (let i = 0; i < len; i++) {
      bytes[i] = bin.charCodeAt(i);
    }
    return bytes;
  }

  function mimeFromExt(ext) {
    const e = String(ext || '').toLowerCase();
    if (e === 'jpg' || e === 'jpeg') return 'image/jpeg';
    if (e === 'png') return 'image/png';
    if (e === 'webp') return 'image/webp';
    if (e === 'gif') return 'image/gif';
    if (e === 'webm') return 'audio/webm';
    if (e === 'ogg') return 'audio/ogg';
    if (e === 'mp3') return 'audio/mpeg';
    if (e === 'wav') return 'audio/wav';
    if (e === 'm4a') return 'audio/mp4';
    if (e === 'aac') return 'audio/aac';
    return 'application/octet-stream';
  }

  function extFromName(name, fallbackMime) {
    const m = String(name || '').toLowerCase().match(/\.([a-z0-9]+)$/);
    if (m) return m[1];
    if (fallbackMime && fallbackMime.includes('png')) return 'png';
    if (fallbackMime && fallbackMime.includes('webp')) return 'webp';
    if (fallbackMime && fallbackMime.includes('webm')) return 'webm';
    if (fallbackMime && fallbackMime.includes('ogg')) return 'ogg';
    if (fallbackMime && (fallbackMime.includes('mp4') || fallbackMime.includes('m4a'))) return 'm4a';
    if (fallbackMime && fallbackMime.includes('aac')) return 'aac';
    if (fallbackMime && fallbackMime.includes('mpeg')) return 'mp3';
    if (fallbackMime && fallbackMime.includes('wav')) return 'wav';
    return 'jpg';
  }

  function nowSql() {
    const d = new Date();
    const pad = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
  }

  // =========================================================================
  // ВСТРОЕННЫЙ ZIP (STORE + CRC32 + ПОДДЕРЖКА РАСПАКОВКИ DEFLATE)
  // =========================================================================
  const CRC_TABLE = (() => {
    const t = new Uint32Array(256);
    for (let i = 0; i < 256; i++) {
      let c = i;
      for (let k = 0; k < 8; k++) c = (c & 1) ? (0xedb88320 ^ (c >>> 1)) : (c >>> 1);
      t[i] = c >>> 0;
    }
    return t;
  })();

  function crc32(bytes) {
    let c = 0xffffffff;
    for (let i = 0; i < bytes.length; i++) {
      c = CRC_TABLE[(c ^ bytes[i]) & 0xff] ^ (c >>> 8);
    }
    return (c ^ 0xffffffff) >>> 0;
  }

  function buildZipBlob(entries) {
    // entries: [{ name: 'backup.json', data: Uint8Array }]
    const enc = new TextEncoder();
    const localParts = [];
    const centralParts = [];
    let offset = 0;

    for (const ent of entries) {
      const nameBytes = enc.encode(ent.name);
      const data = ent.data instanceof Uint8Array ? ent.data : new Uint8Array(ent.data);
      const crc = crc32(data);
      const size = data.length;

      const lh = new ArrayBuffer(30);
      const lv = new DataView(lh);
      lv.setUint32(0, 0x04034b50, true);
      lv.setUint16(4, 20, true);
      lv.setUint16(6, 0x0800, true); // UTF-8
      lv.setUint16(8, 0, true);      // Store
      lv.setUint16(10, 0, true);
      lv.setUint16(12, 0x5421, true);
      lv.setUint32(14, crc, true);
      lv.setUint32(18, size, true);
      lv.setUint32(22, size, true);
      lv.setUint16(26, nameBytes.length, true);
      lv.setUint16(28, 0, true);

      localParts.push(new Uint8Array(lh), nameBytes, data);

      const ch = new ArrayBuffer(46);
      const cv = new DataView(ch);
      cv.setUint32(0, 0x02014b50, true);
      cv.setUint16(4, 20, true);
      cv.setUint16(6, 20, true);
      cv.setUint16(8, 0x0800, true);
      cv.setUint16(10, 0, true);
      cv.setUint16(12, 0, true);
      cv.setUint16(14, 0x5421, true);
      cv.setUint32(16, crc, true);
      cv.setUint32(20, size, true);
      cv.setUint32(24, size, true);
      cv.setUint16(28, nameBytes.length, true);
      cv.setUint16(30, 0, true);
      cv.setUint16(32, 0, true);
      cv.setUint16(34, 0, true);
      cv.setUint16(36, 0, true);
      cv.setUint32(38, 0, true);
      cv.setUint32(42, offset, true);

      centralParts.push(new Uint8Array(ch), nameBytes);
      offset += 30 + nameBytes.length + size;
    }

    const centralSize = centralParts.reduce((s, a) => s + a.length, 0);
    const eocd = new ArrayBuffer(22);
    const ev = new DataView(eocd);
    ev.setUint32(0, 0x06054b50, true);
    ev.setUint16(4, 0, true);
    ev.setUint16(6, 0, true);
    ev.setUint16(8, entries.length, true);
    ev.setUint16(10, entries.length, true);
    ev.setUint32(12, centralSize, true);
    ev.setUint32(16, offset, true);
    ev.setUint16(20, 0, true);

    return new Blob([...localParts, ...centralParts, new Uint8Array(eocd)], { type: 'application/zip' });
  }

  async function parseZipArrayBuffer(buf) {
    const bytes = new Uint8Array(buf);
    const view = new DataView(buf);
    const dec = new TextDecoder('utf-8');

    // Find End of Central Directory (0x06054b50)
    let eocdOffset = -1;
    const minOff = Math.max(0, bytes.length - 65557);
    for (let i = bytes.length - 22; i >= minOff; i--) {
      if (view.getUint32(i, true) === 0x06054b50) {
        eocdOffset = i;
        break;
      }
    }
    if (eocdOffset < 0) throw new Error('Файл не является корректным ZIP-архивом.');

    const totalEntries = view.getUint16(eocdOffset + 10, true);
    const cdOffset = view.getUint32(eocdOffset + 16, true);
    let pos = cdOffset;
    const out = [];

    for (let i = 0; i < totalEntries; i++) {
      if (view.getUint32(pos, true) !== 0x02014b50) break;
      const method = view.getUint16(pos + 10, true);
      const compSize = view.getUint32(pos + 20, true);
      const nameLen = view.getUint16(pos + 28, true);
      const extraLen = view.getUint16(pos + 30, true);
      const commentLen = view.getUint16(pos + 32, true);
      const localOff = view.getUint32(pos + 42, true);
      const name = dec.decode(bytes.subarray(pos + 46, pos + 46 + nameLen));
      pos += 46 + nameLen + extraLen + commentLen;

      if (name.endsWith('/')) continue;
      if (view.getUint32(localOff, true) !== 0x04034b50) continue;
      const lNameLen = view.getUint16(localOff + 26, true);
      const lExtraLen = view.getUint16(localOff + 28, true);
      const dataStart = localOff + 30 + lNameLen + lExtraLen;
      const compBytes = bytes.subarray(dataStart, dataStart + compSize);

      let rawBytes;
      if (method === 0) {
        rawBytes = compBytes;
      } else if (method === 8) {
        if (typeof DecompressionStream === 'undefined') {
          throw new Error('Устройство не поддерживает распаковку DEFLATE ZIP.');
        }
        const ds = new DecompressionStream('deflate-raw');
        const stream = new Blob([compBytes]).stream().pipeThrough(ds);
        const ab = await new Response(stream).arrayBuffer();
        rawBytes = new Uint8Array(ab);
      } else {
        throw new Error(`Неподдерживаемый метод сжатия ZIP (${method}).`);
      }
      out.push({ name, data: rawBytes });
    }
    return out;
  }

  // =========================================================================
  // ХРАНИЛИЩЕ МЕДИАФАЙЛОВ (CAPACITOR FILESYSTEM + FALLBACK INDEXEDDB)
  // =========================================================================
  const MediaStore = {
    urlCache: new Map(), // 'uploads/foo.jpg' -> playable URL
    idbPromise: null,

    _getIdb() {
      if (this.idbPromise) return this.idbPromise;
      this.idbPromise = new Promise((resolve, reject) => {
        const req = indexedDB.open('fa_mobile_media_idb', 1);
        req.onupgradeneeded = () => {
          const db = req.result;
          if (!db.objectStoreNames.contains('files')) db.createObjectStore('files');
        };
        req.onsuccess = () => resolve(req.result);
        req.onerror = () => reject(req.error);
      });
      return this.idbPromise;
    },

    _relPath(profileId, filename) {
      const clean = String(filename || '').replace(/^uploads\//i, '').replace(/^\/+/, '');
      return `uploads/${profileId}/${clean}`;
    },

    async writeBinary(profileId, filename, uint8arr, mime) {
      const cleanName = String(filename || '').replace(/^uploads\//i, '').replace(/^\/+/, '');
      const key = `uploads/${cleanName}`;
      if (hasFilesystem()) {
        const fs = getPlugins().Filesystem;
        const path = this._relPath(profileId, cleanName);
        const b64 = arrayBufferToBase64(uint8arr.buffer.slice(uint8arr.byteOffset, uint8arr.byteOffset + uint8arr.byteLength));
        await fs.writeFile({ path, data: b64, directory: 'DATA', recursive: true });
        try {
          const uriRes = await fs.getUri({ path, directory: 'DATA' });
          const cap = getCap();
          if (uriRes && uriRes.uri && cap && typeof cap.convertFileSrc === 'function') {
            this.urlCache.set(key, cap.convertFileSrc(uriRes.uri) + '?t=' + Date.now());
          } else {
            this.urlCache.set(key, `data:${mime || 'application/octet-stream'};base64,${b64}`);
          }
        } catch (_e) {
          this.urlCache.set(key, `data:${mime || 'application/octet-stream'};base64,${b64}`);
        }
        return key;
      }

      // Fallback IndexedDB
      const db = await this._getIdb();
      const idbKey = `${profileId}/${cleanName}`;
      const blob = new Blob([uint8arr], { type: mime || 'application/octet-stream' });
      await new Promise((res, rej) => {
        const tx = db.transaction('files', 'readwrite');
        tx.objectStore('files').put(blob, idbKey);
        tx.oncomplete = () => res();
        tx.onerror = () => rej(tx.error);
      });
      this.urlCache.set(key, URL.createObjectURL(blob));
      return key;
    },

    async readBinary(profileId, filename) {
      const cleanName = String(filename || '').replace(/^uploads\//i, '').replace(/^\/+/, '');
      if (!cleanName) return null;
      if (hasFilesystem()) {
        const fs = getPlugins().Filesystem;
        try {
          const res = await fs.readFile({ path: this._relPath(profileId, cleanName), directory: 'DATA' });
          if (res && res.data) return base64ToUint8Array(res.data);
        } catch (_e) {
          return null;
        }
      }
      const db = await this._getIdb();
      const idbKey = `${profileId}/${cleanName}`;
      const blob = await new Promise((res) => {
        const tx = db.transaction('files', 'readonly');
        const rq = tx.objectStore('files').get(idbKey);
        rq.onsuccess = () => res(rq.result || null);
        rq.onerror = () => res(null);
      });
      if (!blob) return null;
      return new Uint8Array(await blob.arrayBuffer());
    },

    async deleteFile(profileId, filename) {
      const cleanName = String(filename || '').replace(/^uploads\//i, '').replace(/^\/+/, '');
      if (!cleanName) return;
      this.urlCache.delete(`uploads/${cleanName}`);
      if (hasFilesystem()) {
        const fs = getPlugins().Filesystem;
        try {
          await fs.deleteFile({ path: this._relPath(profileId, cleanName), directory: 'DATA' });
        } catch (_e) {}
        return;
      }
      const db = await this._getIdb();
      await new Promise((res) => {
        const tx = db.transaction('files', 'readwrite');
        tx.objectStore('files').delete(`${profileId}/${cleanName}`);
        tx.oncomplete = () => res();
        tx.onerror = () => res();
      });
    },

    async listFiles(profileId) {
      if (hasFilesystem()) {
        const fs = getPlugins().Filesystem;
        try {
          const r = await fs.readdir({ path: `uploads/${profileId}`, directory: 'DATA' });
          const arr = Array.isArray(r && r.files) ? r.files : [];
          return arr.map((f) => (typeof f === 'string' ? f : f.name)).filter(Boolean);
        } catch (_e) {
          return [];
        }
      }
      const db = await this._getIdb();
      const prefix = `${profileId}/`;
      return new Promise((res) => {
        const tx = db.transaction('files', 'readonly');
        const rq = tx.objectStore('files').getAllKeys();
        rq.onsuccess = () => {
          const keys = Array.isArray(rq.result) ? rq.result : [];
          res(keys.filter((k) => String(k).startsWith(prefix)).map((k) => String(k).slice(prefix.length)));
        };
        rq.onerror = () => res([]);
      });
    },

    async clearProfileMedia(profileId) {
      const files = await this.listFiles(profileId);
      for (const f of files) {
        await this.deleteFile(profileId, f);
      }
    },

    async preloadCache(profileId) {
      this.urlCache.clear();
      const files = await this.listFiles(profileId);
      if (hasFilesystem()) {
        const fs = getPlugins().Filesystem;
        const cap = getCap();
        for (const f of files) {
          const key = `uploads/${f}`;
          const path = this._relPath(profileId, f);
          try {
            const uriRes = await fs.getUri({ path, directory: 'DATA' });
            if (uriRes && uriRes.uri && cap && typeof cap.convertFileSrc === 'function') {
              this.urlCache.set(key, cap.convertFileSrc(uriRes.uri));
            }
          } catch (_e) {}
        }
      } else {
        const db = await this._getIdb();
        for (const f of files) {
          const blob = await new Promise((res) => {
            const tx = db.transaction('files', 'readonly');
            const rq = tx.objectStore('files').get(`${profileId}/${f}`);
            rq.onsuccess = () => res(rq.result || null);
            rq.onerror = () => res(null);
          });
          if (blob) this.urlCache.set(`uploads/${f}`, URL.createObjectURL(blob));
        }
      }
    },

    resolve(url) {
      const s = String(url || '').trim();
      if (!s) return '';
      if (/^(data:|blob:|https?:|file:|_capacitor_file_)/i.test(s)) return s;
      const clean = s.replace(/^\/+/, '');
      const key = clean.startsWith('uploads/') ? clean : ('uploads/' + clean);
      return this.urlCache.get(key) || '';
    }
  };

  // =========================================================================
  // ДВИЖОК БАЗЫ ДАННЫХ (CAPACITOR SQLITE + FALLBACK LOCALSTORAGE)
  // =========================================================================
  const SCHEMA_SQL = `
    PRAGMA foreign_keys = ON;
    CREATE TABLE IF NOT EXISTS persons (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      gedcom_id TEXT DEFAULT NULL,
      full_name TEXT NOT NULL,
      maiden_name TEXT DEFAULT NULL,
      gender TEXT NOT NULL DEFAULT 'M',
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
    CREATE TABLE IF NOT EXISTS families (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      gedcom_id TEXT DEFAULT NULL,
      husband_id INTEGER DEFAULT NULL,
      wife_id INTEGER DEFAULT NULL,
      marriage_date TEXT DEFAULT NULL,
      marriage_place TEXT DEFAULT NULL,
      notes TEXT DEFAULT NULL,
      created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE IF NOT EXISTS family_children (
      family_id INTEGER NOT NULL,
      child_id INTEGER NOT NULL,
      PRIMARY KEY (family_id, child_id)
    );
    CREATE TABLE IF NOT EXISTS site_settings (
      setting_key TEXT PRIMARY KEY NOT NULL,
      setting_value TEXT DEFAULT NULL,
      updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE IF NOT EXISTS gallery_items (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      title TEXT NOT NULL,
      folder TEXT NOT NULL DEFAULT 'photo',
      tags TEXT DEFAULT NULL,
      year_taken TEXT DEFAULT NULL,
      description TEXT DEFAULT NULL,
      image_url TEXT NOT NULL,
      uploaded_by TEXT DEFAULT NULL,
      status TEXT NOT NULL DEFAULT 'approved',
      created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE IF NOT EXISTS gallery_person_tags (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      gallery_item_id INTEGER NOT NULL,
      person_id INTEGER NOT NULL,
      x_pct REAL DEFAULT NULL,
      y_pct REAL DEFAULT NULL,
      w_pct REAL DEFAULT NULL,
      h_pct REAL DEFAULT NULL,
      note TEXT DEFAULT NULL,
      created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE IF NOT EXISTS place_coords (
      place_key TEXT PRIMARY KEY NOT NULL,
      place_name TEXT NOT NULL,
      lat REAL NOT NULL,
      lon REAL NOT NULL,
      source TEXT NOT NULL DEFAULT 'manual',
      updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE IF NOT EXISTS notebook_notes (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      title TEXT NOT NULL DEFAULT 'Без названия',
      body TEXT DEFAULT '',
      tags TEXT DEFAULT '',
      person_id INTEGER DEFAULT NULL,
      audio_file TEXT DEFAULT NULL,
      audio_duration INTEGER DEFAULT 0,
      created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    );
  `;

  class LocalDbDriver {
    constructor() {
      this.activeProfileId = this._loadProfiles().active || 'default';
      this.currentDbName = null;
      this.useNativeSqlite = false;
      this._initPromise = null;
    }

    _loadProfiles() {
      try {
        const raw = localStorage.getItem(PROFILES_KEY);
        if (raw) {
          const parsed = JSON.parse(raw);
          if (parsed && parsed.items && parsed.items.default) return parsed;
        }
      } catch (_e) {}
      const def = {
        active: 'default',
        items: {
          default: { id: 'default', name: 'Основной архив', created_at: nowSql() }
        }
      };
      this._saveProfiles(def);
      return def;
    }

    _saveProfiles(reg) {
      try { localStorage.setItem(PROFILES_KEY, JSON.stringify(reg)); } catch (_e) {}
    }

    _dbNameFor(profileId) {
      return `family_archive_${profileId}`;
    }

    async ensureReady() {
      if (this._initPromise) return this._initPromise;
      this._initPromise = (async () => {
        const reg = this._loadProfiles();
        this.activeProfileId = reg.active || 'default';
        const dbName = this._dbNameFor(this.activeProfileId);

        if (hasSQLite()) {
          try {
            const sq = getPlugins().CapacitorSQLite;
            const isConn = await sq.isConnection({ database: dbName });
            if (!isConn || !isConn.result) {
              await sq.createConnection({
                database: dbName,
                encrypted: false,
                mode: 'no-encryption',
                version: 1,
                readonly: false,
              });
            }
            await sq.open({ database: dbName });
            await sq.execute({ database: dbName, statements: SCHEMA_SQL, transaction: false });
            this.currentDbName = dbName;
            this.useNativeSqlite = true;

            const cntRes = await this.query('SELECT COUNT(*) AS cnt FROM persons');
            const cnt = Number((cntRes[0] && cntRes[0].cnt) || 0);
            if (cnt === 0) {
              await this.run(
                `INSERT INTO persons (gedcom_id, full_name, gender, birth_date, occupation, biography, document_links)
                 VALUES (?, ?, ?, ?, ?, ?, ?)`,
                [
                  'I1',
                  'Соколов Алексей Николаевич',
                  'M',
                  '15.05.1955',
                  'Основатель семейного архива',
                  'Демонстрационная карточка. Вы можете отредактировать её или очистить древо в разделе «Настройки».',
                  JSON.stringify({ surname: 'Соколов', givenName: 'Алексей Николаевич', isDeceased: false })
                ]
              );
            }
            await MediaStore.preloadCache(this.activeProfileId);
            return;
          } catch (e) {
            console.warn('CapacitorSQLite init failed, falling back to localStorage DB:', e);
            this.useNativeSqlite = false;
          }
        }

        // Fallback in-browser storage
        this._ensureLsDb(this.activeProfileId);
        await MediaStore.preloadCache(this.activeProfileId);
      })();
      return this._initPromise;
    }

    async switchDbProfile(profileId) {
      if (this.useNativeSqlite && this.currentDbName) {
        try {
          await getPlugins().CapacitorSQLite.close({ database: this.currentDbName });
        } catch (_e) {}
      }
      const reg = this._loadProfiles();
      reg.active = profileId;
      this._saveProfiles(reg);
      this.activeProfileId = profileId;
      this._initPromise = null;
      await this.ensureReady();
    }

    _lsKey(profileId) {
      return `fa_mobile_lsdb_${profileId}`;
    }

    _ensureLsDb(profileId) {
      const k = this._lsKey(profileId);
      let data = null;
      try {
        const raw = localStorage.getItem(k);
        if (raw) data = JSON.parse(raw);
      } catch (_e) {}
      if (!data || typeof data !== 'object') {
        data = {
          seq: { persons: 1, families: 0, gallery_items: 0, gallery_person_tags: 0, notebook_notes: 0 },
          persons: [{
            id: 1,
            gedcom_id: 'I1',
            full_name: 'Соколов Алексей Николаевич',
            maiden_name: null,
            gender: 'M',
            birth_date: '15.05.1955',
            death_date: null,
            birth_place: null,
            residence: null,
            occupation: 'Основатель семейного архива',
            biography: 'Демонстрационная карточка. Вы можете отредактировать её или очистить древо в разделе «Настройки».',
            photo_url: null,
            document_links: JSON.stringify({ surname: 'Соколов', givenName: 'Алексей Николаевич', isDeceased: false }),
            created_at: nowSql(),
            updated_at: nowSql(),
          }],
          families: [],
          family_children: [],
          site_settings: [],
          gallery_items: [],
          gallery_person_tags: [],
          place_coords: [],
          notebook_notes: [],
        };
        localStorage.setItem(k, JSON.stringify(data));
      }
      return data;
    }

    _saveLsDb(data) {
      localStorage.setItem(this._lsKey(this.activeProfileId), JSON.stringify(data));
    }

    async query(sql, values = []) {
      const sq = getPlugins().CapacitorSQLite;
      const res = await sq.query({ database: this.currentDbName, statement: sql, values });
      return Array.isArray(res && res.values) ? res.values : [];
    }

    async run(sql, values = []) {
      const sq = getPlugins().CapacitorSQLite;
      const res = await sq.run({ database: this.currentDbName, statement: sql, values, transaction: true });
      return (res && res.changes) ? res.changes : { changes: 0, lastId: 0 };
    }
  }

  const DB = new LocalDbDriver();

  // =========================================================================
  // АДАПТЕР FamilyArchiveAPI (ПОЛНАЯ СОВМЕСТИМОСТЬ С index.html)
  // =========================================================================
  const FamilyArchiveAPI = {
    isLocalMobile: true,

    resolveMediaUrl(url) {
      return MediaStore.resolve(url);
    },

    async readMediaBlob(url) {
      await DB.ensureReady();
      const s = String(url || '').trim();
      if (!s) return null;
      const clean = s.replace(/^\/+/, '');
      const bytes = await MediaStore.readBinary(DB.activeProfileId, clean);
      if (!bytes) return null;
      const ext = extFromName(clean);
      return new Blob([bytes], { type: mimeFromExt(ext) });
    },

    async me() {
      await DB.ensureReady();
      const reg = DB._loadProfiles();
      const cur = reg.items[DB.activeProfileId] || { id: DB.activeProfileId, name: 'Основной архив' };
      let pinEnabled = false;
      try {
        const secRaw = localStorage.getItem('fa_mobile_security');
        if (secRaw) {
          const sec = JSON.parse(secRaw);
          pinEnabled = Boolean(sec && (sec.pinEnabled || sec.bioEnabled));
        }
      } catch (_e) {}
      return {
        authenticated: true,
        role: 'admin',
        active_profile: { id: cur.id, name: cur.name },
        pin_enabled: pinEnabled,
      };
    },

    async login() { return this.me(); },
    async logout() { return { ok: true }; },

    // ---------- Древо ----------
    async getTree() {
      await DB.ensureReady();
      let rawPersons = [];
      let rawFamilies = [];
      let rawChildren = [];

      if (DB.useNativeSqlite) {
        rawPersons = await DB.query('SELECT * FROM persons ORDER BY id ASC');
        rawFamilies = await DB.query('SELECT * FROM families ORDER BY id ASC');
        rawChildren = await DB.query('SELECT * FROM family_children');
      } else {
        const ls = DB._ensureLsDb(DB.activeProfileId);
        rawPersons = ls.persons || [];
        rawFamilies = ls.families || [];
        rawChildren = ls.family_children || [];
      }

      const childrenByFam = new Map();
      for (const fc of rawChildren) {
        const fid = String(fc.family_id);
        if (!childrenByFam.has(fid)) childrenByFam.set(fid, []);
        childrenByFam.get(fid).push(fc.child_id);
      }

      const dbIdToXref = new Map();
      const usedXrefs = new Set();
      const persons = {};

      rawPersons.forEach((row) => {
        let xref = row.gedcom_id ? `@${String(row.gedcom_id).replace(/^@+|@+$/g, '')}@` : `@I${row.id}@`;
        if (usedXrefs.has(xref)) xref = `@I${row.id}@`;
        usedXrefs.add(xref);
        dbIdToXref.set(String(row.id), xref);

        let meta = {};
        if (row.document_links && typeof row.document_links === 'string' && row.document_links.trim().startsWith('{')) {
          try { meta = JSON.parse(row.document_links) || {}; } catch (_e) {}
        }
        let surname = meta.surname || '';
        let givenName = meta.givenName || meta.given || '';
        if (!surname && !givenName && row.full_name) {
          const parts = String(row.full_name).trim().split(/\s+/);
          surname = parts[0] || '';
          givenName = parts.slice(1).join(' ');
        }
        const rawDeath = String(row.death_date || '').trim();
        const isUnknownDeath = rawDeath === 'Дата неизвестна';
        const deathDate = isUnknownDeath ? '' : rawDeath;
        const deathPlace = meta.deathPlace || meta.deatPlace || '';
        const isDeceased = Boolean(meta.isDeceased || rawDeath || deathPlace || meta.buriDate || meta.buriPlace);
        const sex = row.gender === 'M' || row.gender === 'F' ? row.gender : 'U';

        persons[xref] = {
          id: xref,
          dbId: row.id,
          givenName,
          surname,
          marriedName: row.maiden_name || '',
          sex,
          birthDate: row.birth_date || '',
          birthPlace: row.birth_place || '',
          residence: row.residence || '',
          deathDate,
          deathPlace,
          isDeceased,
          occupation: row.occupation || '',
          education: meta.education || meta.educ || '',
          notes: row.biography || '',
          photoUrl: row.photo_url || '',
          familyAsChild: '',
          familiesAsSpouse: [],
        };
      });

      const usedFamXrefs = new Set();
      const families = {};
      rawFamilies.forEach((f) => {
        let famXref = f.gedcom_id ? `@${String(f.gedcom_id).replace(/^@+|@+$/g, '')}@` : `@F${f.id}@`;
        if (usedFamXrefs.has(famXref)) famXref = `@F${f.id}@`;
        usedFamXrefs.add(famXref);

        const hRaw = f.husband_id;
        const wRaw = f.wife_id;
        const husbandId = hRaw && dbIdToXref.has(String(hRaw)) ? dbIdToXref.get(String(hRaw)) : '';
        const wifeId = wRaw && dbIdToXref.has(String(wRaw)) ? dbIdToXref.get(String(wRaw)) : '';
        const cids = childrenByFam.get(String(f.id)) || f.children_ids || [];
        const childIds = cids.map((cid) => dbIdToXref.get(String(cid))).filter(Boolean);

        let famMeta = {};
        let notes = f.notes || '';
        if (typeof notes === 'string' && notes.trim().startsWith('{')) {
          try { famMeta = JSON.parse(notes) || {}; notes = famMeta.notes || ''; } catch (_e) {}
        }

        families[famXref] = {
          id: famXref,
          dbId: f.id,
          husbandId,
          wifeId,
          childIds,
          marriageDate: f.marriage_date || '',
          marriagePlace: f.marriage_place || '',
          notes,
          divorced: Boolean(famMeta.divorced),
        };
        if (husbandId && persons[husbandId] && !persons[husbandId].familiesAsSpouse.includes(famXref)) {
          persons[husbandId].familiesAsSpouse.push(famXref);
        }
        if (wifeId && persons[wifeId] && !persons[wifeId].familiesAsSpouse.includes(famXref)) {
          persons[wifeId].familiesAsSpouse.push(famXref);
        }
        childIds.forEach((cid) => {
          if (persons[cid] && !persons[cid].familyAsChild) persons[cid].familyAsChild = famXref;
        });
      });

      return { persons, families };
    },

    tree() { return this.getTree(); },

    _toServerTreePayload(treeOrPersons, familiesArg, mode = 'replace') {
      const rawPersons = Array.isArray(treeOrPersons && treeOrPersons.persons)
        ? treeOrPersons.persons
        : (treeOrPersons && treeOrPersons.persons && typeof treeOrPersons.persons === 'object')
          ? Object.values(treeOrPersons.persons)
          : (Array.isArray(treeOrPersons) ? treeOrPersons : []);
      const rawFamilies = Array.isArray(treeOrPersons && treeOrPersons.families)
        ? treeOrPersons.families
        : (treeOrPersons && treeOrPersons.families && typeof treeOrPersons.families === 'object')
          ? Object.values(treeOrPersons.families)
          : (Array.isArray(familiesArg) ? familiesArg : []);

      const persons = rawPersons.map((p) => {
        const surname = String(p.surname || '').trim();
        const givenName = String(p.givenName || p.given || '').trim();
        const fullName = String(p.full_name || [surname, givenName].filter(Boolean).join(' ') || 'Без имени').trim();
        const sexRaw = String(p.sex || p.gender || 'U').toUpperCase();
        const gender = sexRaw === 'M' || sexRaw === 'F' ? sexRaw : 'O';
        const deathDateRaw = String(p.deathDate || p.death_date || p.deatDate || '').trim();
        const deathPlace = String(p.deathPlace || p.deatPlace || '').trim();
        const isDeceased = Boolean(p.isDeceased || p.deceased || deathDateRaw || deathPlace);
        const deathDate = deathDateRaw || (isDeceased ? 'Дата неизвестна' : null);
        const rawPhoto = String(p.photoUrl || p.photo_url || '').trim();
        const photoUrl = (rawPhoto && !/^data:image\//i.test(rawPhoto) && !/^blob:/i.test(rawPhoto)) ? rawPhoto : null;
        return {
          gedcom_id: String(p.gedcom_id || p.id || '').replace(/^@+|@+$/g, ''),
          full_name: fullName,
          maiden_name: (p.marriedName || p.maiden_name || p.marnm || '').trim() || null,
          gender,
          birth_date: (p.birthDate || p.birth_date || p.birtDate || '').trim() || null,
          death_date: deathDate,
          birth_place: (p.birthPlace || p.birth_place || p.birtPlace || '').trim() || null,
          residence: (p.residence || '').trim() || null,
          occupation: (p.occupation || p.occu || '').trim() || null,
          biography: (p.notes || p.biography || p.note || '').trim() || null,
          photo_url: photoUrl,
          document_links: JSON.stringify({
            surname,
            givenName,
            deathPlace,
            isDeceased,
            education: String(p.education || p.educ || '').trim(),
          }),
        };
      });

      const families = rawFamilies.map((f) => ({
        gedcom_id: String(f.gedcom_id || f.id || '').replace(/^@+|@+$/g, ''),
        husband_id: String(f.husbandId || f.husband_id || f.husb || '').replace(/^@+|@+$/g, ''),
        wife_id: String(f.wifeId || f.wife_id || f.wife || '').replace(/^@+|@+$/g, ''),
        children_ids: (f.childIds || f.children_ids || f.chil || []).map((c) => String(c).replace(/^@+|@+$/g, '')),
        marriage_date: (f.marriageDate || f.marriage_date || f.marrDate || '').trim() || null,
        marriage_place: (f.marriagePlace || f.marriage_place || f.marrPlace || '').trim() || null,
        notes: JSON.stringify({
          notes: String(f.notes || f.marrNote || '').trim(),
          divorced: Boolean(f.divorced),
        }),
      }));

      return { persons, families, mode };
    },

    async saveTree(tree) {
      const payload = this._toServerTreePayload(tree, null, 'replace');
      return this.importGedcom(payload);
    },

    async importGedcom(gedcomOrPayload, modeOrFamilies, mode = 'replace') {
      await DB.ensureReady();
      let payload;
      if (typeof gedcomOrPayload === 'string') {
        const parsed = this._parseGedcomString(gedcomOrPayload);
        const effectiveMode = typeof modeOrFamilies === 'string' ? modeOrFamilies : mode;
        payload = this._toServerTreePayload(parsed, null, effectiveMode);
      } else if (gedcomOrPayload && !Array.isArray(gedcomOrPayload) && typeof gedcomOrPayload === 'object' && Array.isArray(gedcomOrPayload.persons) && Array.isArray(gedcomOrPayload.families)) {
        payload = gedcomOrPayload;
      } else if (gedcomOrPayload && !Array.isArray(gedcomOrPayload) && typeof gedcomOrPayload === 'object') {
        payload = this._toServerTreePayload(gedcomOrPayload, null, gedcomOrPayload.mode || 'replace');
      } else {
        payload = this._toServerTreePayload(gedcomOrPayload, modeOrFamilies, mode);
      }

      const replaceMode = (payload.mode || 'replace') === 'replace';
      const xrefToDbId = new Map();

      if (DB.useNativeSqlite) {
        // Сохраняем карту старых gedcom_id -> id, чтобы не терять связи заметок/галереи при replace
        const oldPersons = await DB.query('SELECT id, gedcom_id FROM persons');
        const oldIdByGed = new Map();
        oldPersons.forEach((op) => { if (op.gedcom_id) oldIdByGed.set(String(op.gedcom_id), Number(op.id)); });

        if (replaceMode) {
          await DB.run('DELETE FROM family_children');
          await DB.run('DELETE FROM families');
          await DB.run('DELETE FROM persons');
        } else {
          oldPersons.forEach((op) => { if (op.gedcom_id) xrefToDbId.set(String(op.gedcom_id), Number(op.id)); });
        }

        const now = nowSql();
        for (const p of payload.persons) {
          const reusedId = replaceMode ? oldIdByGed.get(p.gedcom_id) : null;
          let dbId;
          if (reusedId) {
            await DB.run(
              `INSERT INTO persons (id, gedcom_id, full_name, maiden_name, gender, birth_date, death_date, birth_place, residence, occupation, biography, photo_url, document_links, created_at, updated_at)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
              [reusedId, p.gedcom_id || null, p.full_name, p.maiden_name, p.gender, p.birth_date, p.death_date, p.birth_place, p.residence, p.occupation, p.biography, p.photo_url, p.document_links, now, now]
            );
            dbId = reusedId;
          } else {
            const r = await DB.run(
              `INSERT INTO persons (gedcom_id, full_name, maiden_name, gender, birth_date, death_date, birth_place, residence, occupation, biography, photo_url, document_links, created_at, updated_at)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
              [p.gedcom_id || null, p.full_name, p.maiden_name, p.gender, p.birth_date, p.death_date, p.birth_place, p.residence, p.occupation, p.biography, p.photo_url, p.document_links, now, now]
            );
            dbId = Number(r.lastId);
          }
          if (p.gedcom_id) xrefToDbId.set(p.gedcom_id, dbId);
        }

        for (const f of payload.families) {
          const hId = f.husband_id ? (xrefToDbId.get(f.husband_id) || null) : null;
          const wId = f.wife_id ? (xrefToDbId.get(f.wife_id) || null) : null;
          const r = await DB.run(
            `INSERT INTO families (gedcom_id, husband_id, wife_id, marriage_date, marriage_place, notes, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)`,
            [f.gedcom_id || null, hId, wId, f.marriage_date, f.marriage_place, f.notes, now]
          );
          const famId = Number(r.lastId);
          for (const cidStr of (f.children_ids || [])) {
            const cid = xrefToDbId.get(cidStr);
            if (cid) {
              await DB.run('INSERT OR IGNORE INTO family_children (family_id, child_id) VALUES (?, ?)', [famId, cid]);
            }
          }
        }
        return { status: 'imported', persons: payload.persons.length, families: payload.families.length };
      }

      // Fallback LS
      const ls = DB._ensureLsDb(DB.activeProfileId);
      const oldIdByGed = new Map();
      (ls.persons || []).forEach((op) => { if (op.gedcom_id) oldIdByGed.set(String(op.gedcom_id), Number(op.id)); });
      if (replaceMode) {
        ls.persons = [];
        ls.families = [];
        ls.family_children = [];
      } else {
        ls.persons.forEach((op) => { if (op.gedcom_id) xrefToDbId.set(String(op.gedcom_id), Number(op.id)); });
      }
      const now = nowSql();
      for (const p of payload.persons) {
        let id = replaceMode ? oldIdByGed.get(p.gedcom_id) : null;
        if (!id) {
          ls.seq.persons = Math.max(ls.seq.persons || 0, ...ls.persons.map((x) => x.id), 0) + 1;
          id = ls.seq.persons;
        }
        ls.persons.push({ id, ...p, created_at: now, updated_at: now });
        if (p.gedcom_id) xrefToDbId.set(p.gedcom_id, id);
      }
      for (const f of payload.families) {
        ls.seq.families = (ls.seq.families || 0) + 1;
        const fid = ls.seq.families;
        const hId = f.husband_id ? (xrefToDbId.get(f.husband_id) || null) : null;
        const wId = f.wife_id ? (xrefToDbId.get(f.wife_id) || null) : null;
        ls.families.push({ id: fid, gedcom_id: f.gedcom_id || null, husband_id: hId, wife_id: wId, marriage_date: f.marriage_date, marriage_place: f.marriage_place, notes: f.notes, created_at: now });
        for (const cidStr of (f.children_ids || [])) {
          const cid = xrefToDbId.get(cidStr);
          if (cid) ls.family_children.push({ family_id: fid, child_id: cid });
        }
      }
      DB._saveLsDb(ls);
      this.scheduleExternalBackup();
      return { status: 'imported', persons: payload.persons.length, families: payload.families.length };
    },

    _parseGedcomString(text) {
      const lines = String(text || '').replace(/^\uFEFF/, '').split(/\r?\n/);
      const persons = {};
      const families = {};
      let curType = null, curRec = null, curSub = '', lastField = '';
      for (let i = 0; i < lines.length; i++) {
        const line = lines[i].trim();
        if (!line) continue;
        const m = line.match(/^(\d+)\s+(?:(@[^@]+@)\s+)?([A-Z0-9_]+)(?:\s(.*))?$/i);
        if (!m) continue;
        const level = parseInt(m[1], 10);
        const xref = m[2] || '';
        const tag = m[3].toUpperCase();
        const val = m[4] !== undefined ? m[4] : '';
        if (level === 0) {
          curSub = ''; lastField = '';
          if (tag === 'INDI' && xref) {
            curType = 'INDI';
            curRec = { id: xref, givenName: '', surname: '', marriedName: '', sex: 'U', birthDate: '', birthPlace: '', deathDate: '', deathPlace: '', isDeceased: false, occupation: '', education: '', notes: '', photoUrl: '' };
            persons[xref] = curRec;
          } else if (tag === 'FAM' && xref) {
            curType = 'FAM';
            curRec = { id: xref, husbandId: '', wifeId: '', childIds: [], marriageDate: '', marriagePlace: '', notes: '', divorced: false };
            families[xref] = curRec;
          } else { curType = null; curRec = null; }
          continue;
        }
        if (!curRec) continue;
        if (level === 1) {
          curSub = tag; lastField = '';
          if (curType === 'INDI') {
            if (tag === 'NAME') {
              const nm = val.match(/^(.*?)\/([^/]*)\/(.*)$/);
              if (nm) { curRec.givenName = (nm[1] + ' ' + nm[3]).trim(); curRec.surname = nm[2].trim(); }
              else curRec.givenName = val.trim();
            } else if (tag === 'SEX') { const sx = val.trim().toUpperCase(); curRec.sex = sx === 'M' || sx === 'F' ? sx : 'U'; }
            else if (tag === 'DEAT') { curRec.isDeceased = true; if (val && val.trim().toUpperCase() !== 'Y') curRec.deathDate = val.trim(); }
            else if (tag === 'BURI') curRec.isDeceased = true;
            else if (tag === 'OCCU') curRec.occupation = val.trim();
            else if (tag === 'EDUC') curRec.education = val.trim();
            else if (tag === 'NOTE') { curRec.notes = (curRec.notes ? curRec.notes + '\n' : '') + val; lastField = 'notes'; }
          } else if (curType === 'FAM') {
            if (tag === 'HUSB') curRec.husbandId = val.trim();
            else if (tag === 'WIFE') curRec.wifeId = val.trim();
            else if (tag === 'CHIL' && val.trim()) curRec.childIds.push(val.trim());
            else if (tag === 'DIV') curRec.divorced = true;
            else if (tag === 'NOTE') { curRec.notes = (curRec.notes ? curRec.notes + '\n' : '') + val; lastField = 'notes'; }
          }
        } else if (level === 2) {
          if (curType === 'INDI') {
            if ((tag === 'CONC' || tag === 'CONT') && lastField === 'notes') curRec.notes += (tag === 'CONT' ? '\n' : '') + val;
            else if (curSub === 'NAME') {
              if (tag === 'GIVN' && val.trim()) curRec.givenName = val.trim();
              else if (tag === 'SURN') curRec.surname = val.trim();
              else if (tag === '_MARNM') curRec.marriedName = val.trim();
            } else if (curSub === 'BIRT') {
              if (tag === 'DATE') curRec.birthDate = val.trim();
              else if (tag === 'PLAC') curRec.birthPlace = val.trim();
            } else if (curSub === 'DEAT') {
              curRec.isDeceased = true;
              if (tag === 'DATE') curRec.deathDate = val.trim();
              else if (tag === 'PLAC') curRec.deathPlace = val.trim();
            } else if (curSub === 'BURI') {
              curRec.isDeceased = true;
              if (tag === 'PLAC' && !curRec.deathPlace) curRec.deathPlace = val.trim();
            }
          } else if (curType === 'FAM') {
            if (curSub === 'MARR') {
              if (tag === 'DATE') curRec.marriageDate = val.trim();
              else if (tag === 'PLAC') curRec.marriagePlace = val.trim();
            } else if ((tag === 'CONC' || tag === 'CONT') && lastField === 'notes') {
              curRec.notes += (tag === 'CONT' ? '\n' : '') + val;
            }
          }
        }
      }
      return { persons, families };
    },

    async clearTree(options = {}) {
      await DB.ensureReady();
      if (DB.useNativeSqlite) {
        await DB.run('DELETE FROM family_children');
        await DB.run('DELETE FROM families');
        await DB.run('DELETE FROM persons');
        if (options.clearPhotos) {
          await DB.run('DELETE FROM gallery_person_tags');
          await DB.run('DELETE FROM gallery_items');
        }
      } else {
        const ls = DB._ensureLsDb(DB.activeProfileId);
        ls.persons = [];
        ls.families = [];
        ls.family_children = [];
        if (options.clearPhotos) {
          ls.gallery_person_tags = [];
          ls.gallery_items = [];
        }
        DB._saveLsDb(ls);
      }
      if (options.clearPhotos) {
        await MediaStore.clearProfileMedia(DB.activeProfileId);
      }
      return { status: 'cleared' };
    },

    // ---------- Медиа (фото и аудио) ----------
    async uploadPhoto(file) {
      await DB.ensureReady();
      if (!file) throw new Error('Файл не выбран.');
      const ext = extFromName(file.name, file.type);
      const fname = `photo_${Date.now()}_${Math.random().toString(36).slice(2, 7)}.${ext}`;
      const ab = await file.arrayBuffer();
      const url = await MediaStore.writeBinary(DB.activeProfileId, fname, new Uint8Array(ab), file.type || mimeFromExt(ext));
      this.scheduleExternalBackup();
      return { url, photo_url: url };
    },

    // ---------- Галерея ----------
    async getGalleryItems() {
      await DB.ensureReady();
      let items = [];
      let tagsRows = [];
      if (DB.useNativeSqlite) {
        items = await DB.query("SELECT * FROM gallery_items WHERE status <> 'rejected' ORDER BY id DESC");
        tagsRows = await DB.query('SELECT * FROM gallery_person_tags ORDER BY id ASC');
      } else {
        const ls = DB._ensureLsDb(DB.activeProfileId);
        items = (ls.gallery_items || []).filter((i) => i.status !== 'rejected').slice().sort((a, b) => b.id - a.id);
        tagsRows = ls.gallery_person_tags || [];
      }
      const tagsByItem = {};
      for (const tr of tagsRows) {
        const iid = Number(tr.gallery_item_id);
        if (!tagsByItem[iid]) tagsByItem[iid] = [];
        tagsByItem[iid].push({
          id: Number(tr.id),
          gallery_item_id: iid,
          person_id: Number(tr.person_id),
          x_pct: tr.x_pct !== null && tr.x_pct !== undefined ? Number(tr.x_pct) : null,
          y_pct: tr.y_pct !== null && tr.y_pct !== undefined ? Number(tr.y_pct) : null,
          w_pct: tr.w_pct !== null && tr.w_pct !== undefined ? Number(tr.w_pct) : null,
          h_pct: tr.h_pct !== null && tr.h_pct !== undefined ? Number(tr.h_pct) : null,
          note: tr.note || '',
        });
      }
      items.forEach((it) => {
        it.id = Number(it.id);
        it.person_tags = tagsByItem[it.id] || [];
      });
      return { items };
    },

    async saveGalleryItem(payload) {
      await DB.ensureReady();
      const p = payload || {};
      const id = Number(p.id || 0);
      const title = String(p.title || '').trim();
      const imageUrl = String(p.image_url || '').trim();
      if (!title || !imageUrl) throw new Error('Укажите название и загрузите изображение.');
      const folder = p.folder === 'document' ? 'document' : 'photo';
      const tags = String(p.tags || '').trim();
      const yearTaken = String(p.year_taken || '').trim();
      const description = String(p.description || '').trim();
      const uploadedBy = String(p.uploaded_by || '').trim();
      const status = p.status || 'approved';
      const now = nowSql();

      if (DB.useNativeSqlite) {
        if (id > 0) {
          await DB.run(
            `UPDATE gallery_items SET title = ?, folder = ?, tags = ?, year_taken = ?, description = ?, image_url = ?, status = ? WHERE id = ?`,
            [title, folder, tags, yearTaken, description, imageUrl, status, id]
          );
          return { status: 'saved', id };
        }
        const r = await DB.run(
          `INSERT INTO gallery_items (title, folder, tags, year_taken, description, image_url, uploaded_by, status, created_at)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)`,
          [title, folder, tags, yearTaken, description, imageUrl, uploadedBy, status, now]
        );
        return { status: 'saved', id: Number(r.lastId) };
      }

      const ls = DB._ensureLsDb(DB.activeProfileId);
      if (id > 0) {
        const idx = ls.gallery_items.findIndex((x) => Number(x.id) === id);
        if (idx >= 0) {
          Object.assign(ls.gallery_items[idx], { title, folder, tags, year_taken: yearTaken, description, image_url: imageUrl, status });
        }
        DB._saveLsDb(ls);
        return { status: 'saved', id };
      }
      ls.seq.gallery_items = (ls.seq.gallery_items || 0) + 1;
      const newId = ls.seq.gallery_items;
      ls.gallery_items.push({ id: newId, title, folder, tags, year_taken: yearTaken, description, image_url: imageUrl, uploaded_by: uploadedBy, status, created_at: now });
      DB._saveLsDb(ls);
      return { status: 'saved', id: newId };
    },

    async saveGalleryPersonTags(galleryItemId, personTags) {
      await DB.ensureReady();
      const iid = Number(galleryItemId);
      const list = Array.isArray(personTags) ? personTags : [];
      const now = nowSql();
      if (DB.useNativeSqlite) {
        await DB.run('DELETE FROM gallery_person_tags WHERE gallery_item_id = ?', [iid]);
        for (const t of list) {
          await DB.run(
            `INSERT INTO gallery_person_tags (gallery_item_id, person_id, x_pct, y_pct, w_pct, h_pct, note, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)`,
            [iid, Number(t.person_id), t.x_pct ?? null, t.y_pct ?? null, t.w_pct ?? null, t.h_pct ?? null, t.note || '', now]
          );
        }
        return { status: 'saved' };
      }
      const ls = DB._ensureLsDb(DB.activeProfileId);
      ls.gallery_person_tags = (ls.gallery_person_tags || []).filter((x) => Number(x.gallery_item_id) !== iid);
      for (const t of list) {
        ls.seq.gallery_person_tags = (ls.seq.gallery_person_tags || 0) + 1;
        ls.gallery_person_tags.push({
          id: ls.seq.gallery_person_tags,
          gallery_item_id: iid,
          person_id: Number(t.person_id),
          x_pct: t.x_pct ?? null,
          y_pct: t.y_pct ?? null,
          w_pct: t.w_pct ?? null,
          h_pct: t.h_pct ?? null,
          note: t.note || '',
          created_at: now,
        });
      }
      DB._saveLsDb(ls);
      return { status: 'saved' };
    },

    async reviewGalleryItem(id, status) {
      await DB.ensureReady();
      if (DB.useNativeSqlite) {
        await DB.run('UPDATE gallery_items SET status = ? WHERE id = ?', [status, Number(id)]);
      } else {
        const ls = DB._ensureLsDb(DB.activeProfileId);
        const it = ls.gallery_items.find((x) => Number(x.id) === Number(id));
        if (it) it.status = status;
        DB._saveLsDb(ls);
      }
      return { status: 'ok' };
    },

    async deleteGalleryItem(id) {
      await DB.ensureReady();
      const iid = Number(id);
      if (DB.useNativeSqlite) {
        const rows = await DB.query('SELECT image_url FROM gallery_items WHERE id = ?', [iid]);
        await DB.run('DELETE FROM gallery_person_tags WHERE gallery_item_id = ?', [iid]);
        await DB.run('DELETE FROM gallery_items WHERE id = ?', [iid]);
        if (rows[0] && rows[0].image_url) await MediaStore.deleteFile(DB.activeProfileId, rows[0].image_url);
      } else {
        const ls = DB._ensureLsDb(DB.activeProfileId);
        const it = ls.gallery_items.find((x) => Number(x.id) === iid);
        ls.gallery_person_tags = ls.gallery_person_tags.filter((x) => Number(x.gallery_item_id) !== iid);
        ls.gallery_items = ls.gallery_items.filter((x) => Number(x.id) !== iid);
        DB._saveLsDb(ls);
        if (it && it.image_url) await MediaStore.deleteFile(DB.activeProfileId, it.image_url);
      }
      return { status: 'deleted' };
    },

    // ---------- Блокнот ----------
    async getNotes() {
      await DB.ensureReady();
      if (DB.useNativeSqlite) {
        const rows = await DB.query(
          `SELECT n.*, p.full_name AS person_name, p.gedcom_id AS person_gedcom_id
           FROM notebook_notes n
           LEFT JOIN persons p ON p.id = n.person_id
           ORDER BY n.updated_at DESC, n.id DESC`
        );
        return { items: rows };
      }
      const ls = DB._ensureLsDb(DB.activeProfileId);
      const pMap = new Map((ls.persons || []).map((p) => [Number(p.id), p]));
      const items = (ls.notebook_notes || []).map((n) => {
        const p = n.person_id ? pMap.get(Number(n.person_id)) : null;
        return { ...n, person_name: p ? p.full_name : null, person_gedcom_id: p ? p.gedcom_id : null };
      }).sort((a, b) => String(b.updated_at).localeCompare(String(a.updated_at)));
      return { items };
    },

    async saveNote(payload) {
      await DB.ensureReady();
      const b = payload || {};
      const id = Number(b.id || 0);
      const title = String(b.title || '').trim() || 'Без названия';
      const body = String(b.body || '');
      const tags = String(b.tags || '').trim();
      const personId = (b.person_id !== undefined && b.person_id !== '' && b.person_id !== null) ? Number(b.person_id) : null;
      const audioFile = b.audio_file ? String(b.audio_file).replace(/^uploads\//i, '').split('/').pop() : null;
      const audioDuration = Math.max(0, Number(b.audio_duration || 0));
      const now = nowSql();

      if (DB.useNativeSqlite) {
        let finalId = id;
        if (id > 0) {
          await DB.run(
            `UPDATE notebook_notes SET title = ?, body = ?, tags = ?, person_id = ?, audio_file = ?, audio_duration = ?, updated_at = ? WHERE id = ?`,
            [title, body, tags, personId, audioFile, audioDuration, now, id]
          );
        } else {
          const r = await DB.run(
            `INSERT INTO notebook_notes (title, body, tags, person_id, audio_file, audio_duration, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)`,
            [title, body, tags, personId, audioFile, audioDuration, now, now]
          );
          finalId = Number(r.lastId);
        }
        const rows = await DB.query(
          `SELECT n.*, p.full_name AS person_name, p.gedcom_id AS person_gedcom_id
           FROM notebook_notes n LEFT JOIN persons p ON p.id = n.person_id WHERE n.id = ?`,
          [finalId]
        );
        return { status: 'saved', item: rows[0] };
      }

      const ls = DB._ensureLsDb(DB.activeProfileId);
      let item;
      if (id > 0) {
        item = ls.notebook_notes.find((x) => Number(x.id) === id);
        if (item) Object.assign(item, { title, body, tags, person_id: personId, audio_file: audioFile, audio_duration: audioDuration, updated_at: now });
      }
      if (!item) {
        ls.seq.notebook_notes = (ls.seq.notebook_notes || 0) + 1;
        item = { id: ls.seq.notebook_notes, title, body, tags, person_id: personId, audio_file: audioFile, audio_duration: audioDuration, created_at: now, updated_at: now };
        ls.notebook_notes.push(item);
      }
      DB._saveLsDb(ls);
      const p = personId ? (ls.persons || []).find((x) => Number(x.id) === personId) : null;
      return { status: 'saved', item: { ...item, person_name: p ? p.full_name : null, person_gedcom_id: p ? p.gedcom_id : null } };
    },

    async deleteNote(id) {
      await DB.ensureReady();
      const nid = Number(id);
      if (DB.useNativeSqlite) {
        const rows = await DB.query('SELECT audio_file FROM notebook_notes WHERE id = ?', [nid]);
        await DB.run('DELETE FROM notebook_notes WHERE id = ?', [nid]);
        if (rows[0] && rows[0].audio_file) await MediaStore.deleteFile(DB.activeProfileId, rows[0].audio_file);
      } else {
        const ls = DB._ensureLsDb(DB.activeProfileId);
        const it = ls.notebook_notes.find((x) => Number(x.id) === nid);
        ls.notebook_notes = ls.notebook_notes.filter((x) => Number(x.id) !== nid);
        DB._saveLsDb(ls);
        if (it && it.audio_file) await MediaStore.deleteFile(DB.activeProfileId, it.audio_file);
      }
      return { status: 'deleted' };
    },

    async uploadNoteAudio(blob, filename = 'voice.webm') {
      await DB.ensureReady();
      const ext = extFromName(filename, blob && blob.type);
      const fname = `note_${Date.now()}_${Math.random().toString(36).slice(2, 6)}.${ext}`;
      const ab = await blob.arrayBuffer();
      await MediaStore.writeBinary(DB.activeProfileId, fname, new Uint8Array(ab), (blob && blob.type) || mimeFromExt(ext));
      return { status: 'uploaded', file: fname };
    },

    async deleteNoteAudio(file) {
      await DB.ensureReady();
      if (file) await MediaStore.deleteFile(DB.activeProfileId, file);
      return { status: 'deleted' };
    },

    // ---------- Координаты карты ----------
    async getPlaceCoords() {
      await DB.ensureReady();
      let rows = [];
      if (DB.useNativeSqlite) {
        rows = await DB.query('SELECT place_key, place_name, lat, lon, source FROM place_coords ORDER BY place_name ASC');
      } else {
        rows = DB._ensureLsDb(DB.activeProfileId).place_coords || [];
      }
      const coords = {};
      rows.forEach((r) => {
        coords[String(r.place_key)] = {
          place_key: String(r.place_key),
          place_name: String(r.place_name),
          lat: Number(r.lat),
          lon: Number(r.lon),
          source: String(r.source || 'manual'),
        };
      });
      return { coords };
    },

    async savePlaceCoord(placeName, lat, lon, source = 'manual') {
      await DB.ensureReady();
      const key = String(placeName || '').trim().toLowerCase();
      const now = nowSql();
      if (DB.useNativeSqlite) {
        await DB.run(
          `INSERT INTO place_coords (place_key, place_name, lat, lon, source, updated_at)
           VALUES (?, ?, ?, ?, ?, ?)
           ON CONFLICT(place_key) DO UPDATE SET place_name=excluded.place_name, lat=excluded.lat, lon=excluded.lon, source=excluded.source, updated_at=excluded.updated_at`,
          [key, placeName, Number(lat), Number(lon), source || 'manual', now]
        );
      } else {
        const ls = DB._ensureLsDb(DB.activeProfileId);
        const idx = ls.place_coords.findIndex((x) => x.place_key === key);
        const obj = { place_key: key, place_name: placeName, lat: Number(lat), lon: Number(lon), source: source || 'manual', updated_at: now };
        if (idx >= 0) ls.place_coords[idx] = obj;
        else ls.place_coords.push(obj);
        DB._saveLsDb(ls);
      }
      return { status: 'saved', place_key: key };
    },

    async deletePlaceCoord(placeName) {
      await DB.ensureReady();
      const key = String(placeName || '').trim().toLowerCase();
      if (DB.useNativeSqlite) {
        await DB.run('DELETE FROM place_coords WHERE place_key = ?', [key]);
      } else {
        const ls = DB._ensureLsDb(DB.activeProfileId);
        ls.place_coords = ls.place_coords.filter((x) => x.place_key !== key);
        DB._saveLsDb(ls);
      }
      return { status: 'deleted' };
    },

    // ---------- Настройки оформления ----------
    async getSiteSettings() {
      await DB.ensureReady();
      let rows = [];
      if (DB.useNativeSqlite) {
        rows = await DB.query('SELECT setting_key, setting_value FROM site_settings');
      } else {
        rows = DB._ensureLsDb(DB.activeProfileId).site_settings || [];
      }
      const settings = {};
      rows.forEach((r) => { settings[r.setting_key] = r.setting_value; });
      return { settings };
    },

    async saveSiteSettings(settings) {
      await DB.ensureReady();
      const now = nowSql();
      const entries = Object.entries(settings || {});
      if (DB.useNativeSqlite) {
        for (const [k, v] of entries) {
          await DB.run(
            `INSERT INTO site_settings (setting_key, setting_value, updated_at) VALUES (?, ?, ?)
             ON CONFLICT(setting_key) DO UPDATE SET setting_value=excluded.setting_value, updated_at=excluded.updated_at`,
            [k, String(v ?? ''), now]
          );
        }
      } else {
        const ls = DB._ensureLsDb(DB.activeProfileId);
        for (const [k, v] of entries) {
          const idx = ls.site_settings.findIndex((x) => x.setting_key === k);
          const obj = { setting_key: k, setting_value: String(v ?? ''), updated_at: now };
          if (idx >= 0) ls.site_settings[idx] = obj;
          else ls.site_settings.push(obj);
        }
        DB._saveLsDb(ls);
      }
      return { status: 'saved' };
    },

    // ---------- Профили (несколько независимых архивов) ----------
    async getProfiles() {
      await DB.ensureReady();
      const reg = DB._loadProfiles();
      const out = Object.values(reg.items).map((item) => ({
        id: item.id,
        name: item.name,
        active: item.id === reg.active,
        created_at: item.created_at || '',
        db_size: 0,
      }));
      return { active: reg.active, profiles: out };
    },

    async createProfile(name, switchImmediately = true) {
      const cleanName = String(name || '').trim();
      if (!cleanName) throw new Error('Введите название архива.');
      const reg = DB._loadProfiles();
      const id = 'p_' + Date.now().toString(36);
      reg.items[id] = { id, name: cleanName, created_at: nowSql() };
      DB._saveProfiles(reg);
      if (switchImmediately) {
        await DB.switchDbProfile(id);
      }
      return { status: 'created', id, name: cleanName };
    },

    async switchProfile(id) {
      const reg = DB._loadProfiles();
      if (!reg.items[id]) throw new Error('Профиль не найден.');
      await DB.switchDbProfile(id);
      return { status: 'switched', active: id };
    },

    async renameProfile(id, name) {
      const cleanName = String(name || '').trim();
      if (!cleanName) throw new Error('Введите название.');
      const reg = DB._loadProfiles();
      if (!reg.items[id]) throw new Error('Профиль не найден.');
      reg.items[id].name = cleanName;
      DB._saveProfiles(reg);
      return { status: 'renamed' };
    },

    async deleteProfile(id) {
      if (id === 'default') throw new Error('Основной архив удалить нельзя.');
      const reg = DB._loadProfiles();
      if (!reg.items[id]) throw new Error('Профиль не найден.');
      delete reg.items[id];
      if (reg.active === id) reg.active = 'default';
      DB._saveProfiles(reg);
      await MediaStore.clearProfileMedia(id);
      try { localStorage.removeItem(DB._lsKey(id)); } catch (_e) {}
      if (DB.activeProfileId === id) {
        await DB.switchDbProfile('default');
      }
      return { status: 'deleted' };
    },

    // ---------- Снимки и полный ZIP-бэкап (совместим с Windows/Web) ----------
    async _exportTablesPayload() {
      await DB.ensureReady();
      if (DB.useNativeSqlite) {
        return {
          persons: await DB.query('SELECT * FROM persons ORDER BY id ASC'),
          families: await DB.query('SELECT * FROM families ORDER BY id ASC'),
          family_children: await DB.query('SELECT * FROM family_children ORDER BY family_id ASC, child_id ASC'),
          applications: [],
          site_settings: await DB.query('SELECT setting_key, setting_value FROM site_settings ORDER BY setting_key ASC'),
          gallery_items: await DB.query('SELECT * FROM gallery_items ORDER BY id ASC'),
          gallery_person_tags: await DB.query('SELECT * FROM gallery_person_tags ORDER BY id ASC'),
          place_coords: await DB.query('SELECT * FROM place_coords ORDER BY place_key ASC'),
          notebook_notes: await DB.query('SELECT * FROM notebook_notes ORDER BY id ASC'),
        };
      }
      const ls = DB._ensureLsDb(DB.activeProfileId);
      return {
        persons: ls.persons || [],
        families: ls.families || [],
        family_children: ls.family_children || [],
        applications: [],
        site_settings: ls.site_settings || [],
        gallery_items: ls.gallery_items || [],
        gallery_person_tags: ls.gallery_person_tags || [],
        place_coords: ls.place_coords || [],
        notebook_notes: ls.notebook_notes || [],
      };
    },

    async _importTablesPayload(tables) {
      await DB.ensureReady();
      const t = tables || {};
      const persons = Array.isArray(t.persons) ? t.persons : [];
      const families = Array.isArray(t.families) ? t.families : [];
      const familyChildren = Array.isArray(t.family_children) ? t.family_children : [];
      const siteSettings = Array.isArray(t.site_settings) ? t.site_settings : [];
      const galleryItems = Array.isArray(t.gallery_items) ? t.gallery_items : [];
      const galleryTags = Array.isArray(t.gallery_person_tags) ? t.gallery_person_tags : [];
      const placeCoords = Array.isArray(t.place_coords) ? t.place_coords : [];
      const notebookNotes = Array.isArray(t.notebook_notes) ? t.notebook_notes : [];

      if (DB.useNativeSqlite) {
        await DB.run('DELETE FROM gallery_person_tags');
        await DB.run('DELETE FROM gallery_items');
        await DB.run('DELETE FROM notebook_notes');
        await DB.run('DELETE FROM family_children');
        await DB.run('DELETE FROM families');
        await DB.run('DELETE FROM persons');
        await DB.run('DELETE FROM site_settings');
        await DB.run('DELETE FROM place_coords');

        for (const p of persons) {
          await DB.run(
            `INSERT INTO persons (id, gedcom_id, full_name, maiden_name, gender, birth_date, death_date, birth_place, residence, occupation, biography, photo_url, document_links, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
            [p.id, p.gedcom_id ?? null, p.full_name || 'Без имени', p.maiden_name ?? null, p.gender || 'M', p.birth_date ?? null, p.death_date ?? null, p.birth_place ?? null, p.residence ?? null, p.occupation ?? null, p.biography ?? null, p.photo_url ?? null, p.document_links ?? null, p.created_at || nowSql(), p.updated_at || nowSql()]
          );
        }
        for (const f of families) {
          await DB.run(
            `INSERT INTO families (id, gedcom_id, husband_id, wife_id, marriage_date, marriage_place, notes, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)`,
            [f.id, f.gedcom_id ?? null, f.husband_id ?? null, f.wife_id ?? null, f.marriage_date ?? null, f.marriage_place ?? null, f.notes ?? null, f.created_at || nowSql()]
          );
        }
        for (const fc of familyChildren) {
          await DB.run('INSERT OR IGNORE INTO family_children (family_id, child_id) VALUES (?, ?)', [fc.family_id, fc.child_id]);
        }
        for (const s of siteSettings) {
          await DB.run('INSERT OR REPLACE INTO site_settings (setting_key, setting_value, updated_at) VALUES (?, ?, ?)', [s.setting_key, s.setting_value ?? '', nowSql()]);
        }
        for (const g of galleryItems) {
          await DB.run(
            `INSERT INTO gallery_items (id, title, folder, tags, year_taken, description, image_url, uploaded_by, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
            [g.id, g.title || 'Без названия', g.folder || 'photo', g.tags ?? '', g.year_taken ?? '', g.description ?? '', g.image_url || '', g.uploaded_by ?? '', g.status || 'approved', g.created_at || nowSql()]
          );
        }
        for (const gt of galleryTags) {
          await DB.run(
            `INSERT INTO gallery_person_tags (id, gallery_item_id, person_id, x_pct, y_pct, w_pct, h_pct, note, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)`,
            [gt.id, gt.gallery_item_id, gt.person_id, gt.x_pct ?? null, gt.y_pct ?? null, gt.w_pct ?? null, gt.h_pct ?? null, gt.note ?? '', gt.created_at || nowSql()]
          );
        }
        for (const pc of placeCoords) {
          await DB.run(
            'INSERT OR REPLACE INTO place_coords (place_key, place_name, lat, lon, source, updated_at) VALUES (?, ?, ?, ?, ?, ?)',
            [pc.place_key, pc.place_name, Number(pc.lat), Number(pc.lon), pc.source || 'manual', nowSql()]
          );
        }
        for (const n of notebookNotes) {
          await DB.run(
            `INSERT INTO notebook_notes (id, title, body, tags, person_id, audio_file, audio_duration, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)`,
            [n.id, n.title || 'Без названия', n.body ?? '', n.tags ?? '', n.person_id ?? null, n.audio_file ?? null, Number(n.audio_duration || 0), n.created_at || nowSql(), n.updated_at || nowSql()]
          );
        }
      } else {
        const ls = DB._ensureLsDb(DB.activeProfileId);
        ls.persons = persons;
        ls.families = families;
        ls.family_children = familyChildren;
        ls.site_settings = siteSettings;
        ls.gallery_items = galleryItems;
        ls.gallery_person_tags = galleryTags;
        ls.place_coords = placeCoords;
        ls.notebook_notes = notebookNotes;
        ls.seq = {
          persons: Math.max(0, ...persons.map((x) => Number(x.id) || 0)),
          families: Math.max(0, ...families.map((x) => Number(x.id) || 0)),
          gallery_items: Math.max(0, ...galleryItems.map((x) => Number(x.id) || 0)),
          gallery_person_tags: Math.max(0, ...galleryTags.map((x) => Number(x.id) || 0)),
          notebook_notes: Math.max(0, ...notebookNotes.map((x) => Number(x.id) || 0)),
        };
        DB._saveLsDb(ls);
      }
    },

    async downloadBackupZip() {
      await DB.ensureReady();
      const tables = await this._exportTablesPayload();
      const payload = {
        app: 'family-archive',
        version: 4,
        exported_at: new Date().toISOString(),
        tables,
      };
      const enc = new TextEncoder();
      const entries = [{ name: 'backup.json', data: enc.encode(JSON.stringify(payload, null, 2)) }];
      const files = await MediaStore.listFiles(DB.activeProfileId);
      for (const f of files) {
        const bin = await MediaStore.readBinary(DB.activeProfileId, f);
        if (bin) entries.push({ name: `uploads/${f}`, data: bin });
      }
      const blob = buildZipBlob(entries);
      const _d = new Date(); const _p = (n) => String(n).padStart(2, '0'); const filename = `family-archive-${_d.getFullYear()}-${_p(_d.getMonth()+1)}-${_p(_d.getDate())}_${_p(_d.getHours())}-${_p(_d.getMinutes())}-${_p(_d.getSeconds())}.zip`;
      return { blob, filename };
    },

    async restoreBackupZip(file, onProgress) {
      if (!file) throw new Error('Выберите ZIP-архив или JSON-снимок резервной копии.');
      await DB.ensureReady();
      if (typeof onProgress === 'function') onProgress(15, 'Чтение файла…');
      const ab = await file.arrayBuffer();
      const u8 = new Uint8Array(ab);

      // Поддержка прямого восстановления из снимка .json (snap_*.json / backup.json)
      const fnameLower = String(file.name || '').toLowerCase();
      const mimeLower = String(file.type || '').toLowerCase();
      let startsWithBrace = false;
      for (let i = 0; i < Math.min(u8.length, 32); i++) {
        const b = u8[i];
        if (b === 0x20 || b === 0x09 || b === 0x0a || b === 0x0d || b === 0xef || b === 0xbb || b === 0xbf) continue;
        startsWithBrace = (b === 0x7b); // '{'
        break;
      }

      if (fnameLower.endsWith('.json') || mimeLower.includes('json') || startsWithBrace) {
        if (typeof onProgress === 'function') onProgress(45, 'Разбор снимка базы (.json)…');
        let parsedJson = null;
        try {
          parsedJson = JSON.parse(new TextDecoder('utf-8').decode(u8));
        } catch (_e) {
          throw new Error('Не удалось прочитать JSON-файл снимка.');
        }
        if (!parsedJson || !parsedJson.tables || typeof parsedJson.tables !== 'object') {
          throw new Error('Некорректный формат файла снимка (.json).');
        }
        if (typeof onProgress === 'function') onProgress(75, 'Запись в базу данных SQLite…');
        await this._importTablesPayload(parsedJson.tables);
        await MediaStore.preloadCache(DB.activeProfileId);
        this.scheduleExternalBackup(1500);
        if (typeof onProgress === 'function') onProgress(100, 'Готово');
        return {
          status: 'restored',
          persons_count: (parsedJson.tables.persons || []).length,
          families_count: (parsedJson.tables.families || []).length,
          photos_count: 0,
        };
      }

      if (typeof onProgress === 'function') onProgress(25, 'Чтение ZIP-архива…');
      const entries = await parseZipArrayBuffer(ab);

      const backupEntry = entries.find((e) => e.name === 'backup.json' || e.name.endsWith('/backup.json'));
      if (!backupEntry) throw new Error('В архиве не найден файл backup.json.');
      const parsed = JSON.parse(new TextDecoder('utf-8').decode(backupEntry.data));
      if (!parsed || !parsed.tables) throw new Error('Некорректный формат backup.json.');

      if (typeof onProgress === 'function') onProgress(45, 'Восстановление медиафайлов…');
      await MediaStore.clearProfileMedia(DB.activeProfileId);
      let photosCount = 0;
      for (const ent of entries) {
        if (ent.name.startsWith('uploads/') && ent.name.length > 8) {
          const fname = ent.name.slice(8).split('/').pop();
          if (!fname) continue;
          const ext = extFromName(fname);
          await MediaStore.writeBinary(DB.activeProfileId, fname, ent.data, mimeFromExt(ext));
          photosCount++;
        }
      }

      if (typeof onProgress === 'function') onProgress(75, 'Запись в базу данных SQLite…');
      await this._importTablesPayload(parsed.tables);
      await MediaStore.preloadCache(DB.activeProfileId);

      this.scheduleExternalBackup(1500);
      if (typeof onProgress === 'function') onProgress(100, 'Готово');
      return {
        status: 'restored',
        persons_count: (parsed.tables.persons || []).length,
        families_count: (parsed.tables.families || []).length,
        photos_count: photosCount,
      };
    },

    isExternalBackupEnabled() {
      try { return localStorage.getItem('fa_ext_backup_enabled') !== '0'; } catch (_e) { return true; }
    },

    setExternalBackupEnabled(enabled) {
      try { localStorage.setItem('fa_ext_backup_enabled', enabled ? '1' : '0'); } catch (_e) {}
    },

    _isUntouchedDemoTables(tables) {
      if (!tables || typeof tables !== 'object') return true;
      const persons = Array.isArray(tables.persons) ? tables.persons : [];
      const families = Array.isArray(tables.families) ? tables.families : [];
      const gallery = Array.isArray(tables.gallery_items) ? tables.gallery_items : [];
      const notes = Array.isArray(tables.notebook_notes) ? tables.notebook_notes : [];
      if (persons.length === 0 && families.length === 0 && gallery.length === 0 && notes.length === 0) return true;
      if (persons.length === 1 && families.length === 0 && gallery.length === 0 && notes.length === 0) {
        const fn = String(persons[0].full_name || '').trim();
        if (fn === 'Соколов Алексей Николаевич') return true;
      }
      return false;
    },

    getExternalBackupStatus() {
      try {
        const raw = localStorage.getItem(`fa_ext_backup_meta_${DB.activeProfileId}`);
        return raw ? JSON.parse(raw) : null;
      } catch (_e) { return null; }
    },

    async _writeExternalBackupNow(reason, options = {}) {
      if (!hasFilesystem()) return { skipped: true, reason: 'no_fs' };
      if (!options.force && !this.isExternalBackupEnabled()) return { skipped: true, reason: 'disabled' };
      if (this._extBackupRunning) {
        this._extBackupPending = true;
        return { skipped: true, reason: 'busy' };
      }
      this._extBackupRunning = true;
      try {
        await DB.ensureReady();
        const tables = options.tables || await this._exportTablesPayload();
        if (!options.force && this._isUntouchedDemoTables(tables)) {
          return { skipped: true, reason: 'demo_state' };
        }
        const fs = getPlugins().Filesystem;
        const pid = DB.activeProfileId || 'default';
        const extDir = `FamilyArchive/backups/${pid}`;
        const snapName = options.snapName || `snap_${new Date().toISOString().replace(/[:.]/g, '-')}.json`;
        const jsonStr = JSON.stringify({ tables });
        const jsonBytes = new TextEncoder().encode(jsonStr);

        await fs.writeFile({
          path: `${extDir}/${snapName}`,
          data: arrayBufferToBase64(jsonBytes.buffer),
          directory: 'DOCUMENTS',
          recursive: true,
        });

        // Keep last 10 external snapshots
        try {
          const rExt = await fs.readdir({ path: extDir, directory: 'DOCUMENTS' });
          const extFiles = (rExt.files || []).map((f) => (typeof f === 'string' ? f : f.name)).filter((n) => n && n.endsWith('.json')).sort().reverse();
          for (let i = 10; i < extFiles.length; i++) {
            try { await fs.deleteFile({ path: `${extDir}/${extFiles[i]}`, directory: 'DOCUMENTS' }); } catch (_e) {}
          }
        } catch (_e) {}

        // Also write rolling full ZIP backup (with photos and audio)
        const { blob } = await this.downloadBackupZip();
        const zipAb = await blob.arrayBuffer();
        const zipPath = `FamilyArchive/auto-backup-${pid}.zip`;
        await fs.writeFile({
          path: zipPath,
          data: arrayBufferToBase64(zipAb),
          directory: 'DOCUMENTS',
          recursive: true,
        });

        const filesList = await MediaStore.listFiles(pid);
        const meta = {
          app: 'family-archive',
          profile_id: pid,
          exported_at: new Date().toISOString(),
          reason: reason || 'auto',
          persons_count: (tables.persons || []).length,
          families_count: (tables.families || []).length,
          notes_count: (tables.notebook_notes || []).length,
          files_count: filesList.length,
          size_bytes: blob.size,
          zip_path: `Documents/${zipPath}`,
        };
        const metaBytes = new TextEncoder().encode(JSON.stringify(meta));
        await fs.writeFile({
          path: `FamilyArchive/auto-backup-${pid}.meta.json`,
          data: arrayBufferToBase64(metaBytes.buffer),
          directory: 'DOCUMENTS',
          recursive: true,
        });
        try { localStorage.setItem(`fa_ext_backup_meta_${pid}`, JSON.stringify(meta)); } catch (_e) {}
        return { saved: true, meta };
      } catch (e) {
        console.warn('External backup failed:', e);
        return { error: (e && e.message) ? e.message : String(e) };
      } finally {
        this._extBackupRunning = false;
        if (this._extBackupPending) {
          this._extBackupPending = false;
          setTimeout(() => { this._writeExternalBackupNow('pending'); }, 500);
        }
      }
    },

    scheduleExternalBackup(delayMs = 3500) {
      if (!hasFilesystem() || !this.isExternalBackupEnabled()) return;
      if (this._extBackupTimer) clearTimeout(this._extBackupTimer);
      this._extBackupTimer = setTimeout(() => {
        this._extBackupTimer = null;
        this._writeExternalBackupNow('auto');
      }, delayMs);
    },

    async flushExternalBackup() {
      if (this._extBackupTimer) {
        clearTimeout(this._extBackupTimer);
        this._extBackupTimer = null;
      }
      return await this._writeExternalBackupNow('flush');
    },

    async checkExternalBackup() {
      if (!hasFilesystem()) return { found: false };
      const fs = getPlugins().Filesystem;
      const pid = DB.activeProfileId || 'default';
      let permDenied = false;

      // 1. Check meta + zip
      try {
        const zipPath = `FamilyArchive/auto-backup-${pid}.zip`;
        await fs.stat({ path: zipPath, directory: 'DOCUMENTS' });
        let meta = null;
        try {
          const mRes = await fs.readFile({ path: `FamilyArchive/auto-backup-${pid}.meta.json`, directory: 'DOCUMENTS' });
          meta = JSON.parse(new TextDecoder('utf-8').decode(base64ToUint8Array(mRes.data)));
        } catch (_e) {}
        return { found: true, type: 'zip', filename: `auto-backup-${pid}.zip`, path: zipPath, meta };
      } catch (e) {
        const msg = String((e && e.message) || e || '').toLowerCase();
        if (msg.includes('permission') || msg.includes('denied') || msg.includes('eacces')) permDenied = true;
      }

      // 2. Fallback to external snapshots
      try {
        const extDir = `FamilyArchive/backups/${pid}`;
        const rExt = await fs.readdir({ path: extDir, directory: 'DOCUMENTS' });
        const extFiles = (rExt.files || []).map((f) => (typeof f === 'string' ? f : f.name)).filter((n) => n && n.endsWith('.json')).sort().reverse();
        if (extFiles.length) {
          return { found: true, type: 'snapshot', filename: extFiles[0], path: `${extDir}/${extFiles[0]}`, meta: null };
        }
      } catch (e) {
        const msg = String((e && e.message) || e || '').toLowerCase();
        if (msg.includes('permission') || msg.includes('denied') || msg.includes('eacces')) permDenied = true;
      }

      return { found: false, permissionDenied: permDenied };
    },

    async restoreFromExternalAutoBackup(onProgress) {
      if (!hasFilesystem()) throw new Error('Файловая система недоступна.');
      const fs = getPlugins().Filesystem;
      const check = await this.checkExternalBackup();
      if (!check.found) throw new Error('Резервная копия в Documents/FamilyArchive не найдена.');
      if (check.type === 'zip') {
        const res = await fs.readFile({ path: check.path, directory: 'DOCUMENTS' });
        const bytes = base64ToUint8Array(res.data);
        const pseudoFile = { arrayBuffer: async () => bytes.buffer };
        return await this.restoreBackupZip(pseudoFile, onProgress);
      }
      const res = await fs.readFile({ path: check.path, directory: 'DOCUMENTS' });
      const bytes = base64ToUint8Array(res.data);
      const parsed = JSON.parse(new TextDecoder('utf-8').decode(bytes));
      await this._importTablesPayload(parsed.tables);
      return {
        status: 'restored',
        persons_count: (parsed.tables.persons || []).length,
        families_count: (parsed.tables.families || []).length,
        photos_count: 0,
      };
    },

    async getDbBackups() {
      await DB.ensureReady();
      if (!hasFilesystem()) return { backups: [] };
      const fs = getPlugins().Filesystem;
      const pid = DB.activeProfileId || 'default';
      const map = new Map();

      const addFromDir = async (dirPath, directory, locTag) => {
        try {
          const r = await fs.readdir({ path: dirPath, directory });
          const entries = Array.isArray(r.files) ? r.files : [];
          for (const f of entries) {
            const name = typeof f === 'string' ? f : f.name;
            if (!name || !name.endsWith('.json')) continue;
            const size = (typeof f === 'object' && f && f.size) ? Number(f.size) : 0;
            const rawDt = name.replace('snap_', '').replace('.json', '');
            const mtime = rawDt.replace('T', ' ').replace(/(\d{2})-(\d{2})-(\d{2})-\d+Z?$/, '$1:$2:$3');
            const prev = map.get(name);
            if (prev) {
              prev.location = 'both';
              if (!prev.size && size) prev.size = size;
            } else {
              map.set(name, { filename: name, size, mtime, created_at: rawDt, location: locTag });
            }
          }
        } catch (_e) {}
      };

      await addFromDir(`backups/${pid}`, 'DATA', 'internal');
      await addFromDir(`FamilyArchive/backups/${pid}`, 'DOCUMENTS', 'external');

      const backups = Array.from(map.values()).sort((a, b) => b.filename.localeCompare(a.filename));
      return { backups };
    },

    async createDbBackup() {
      await DB.ensureReady();
      const tables = await this._exportTablesPayload();
      const name = `snap_${new Date().toISOString().replace(/[:.]/g, '-')}.json`;
      if (hasFilesystem()) {
        const fs = getPlugins().Filesystem;
        const pid = DB.activeProfileId || 'default';
        const jsonStr = JSON.stringify({ tables });
        const bytes = new TextEncoder().encode(jsonStr);
        await fs.writeFile({
          path: `backups/${pid}/${name}`,
          data: arrayBufferToBase64(bytes.buffer),
          directory: 'DATA',
          recursive: true,
        });
        // Keep last 10 internal
        try {
          const rInt = await fs.readdir({ path: `backups/${pid}`, directory: 'DATA' });
          const intFiles = (rInt.files || []).map((f) => (typeof f === 'string' ? f : f.name)).filter((n) => n && n.endsWith('.json')).sort().reverse();
          for (let i = 10; i < intFiles.length; i++) {
            try { await fs.deleteFile({ path: `backups/${pid}/${intFiles[i]}`, directory: 'DATA' }); } catch (_e) {}
          }
        } catch (_e) {}

        // Mirror to Documents/FamilyArchive (skip if untouched demo state)
        await this._writeExternalBackupNow('snapshot', { tables, snapName: name });
      }
      return { status: 'created', filename: name };
    },

    async restoreDbBackup(filename) {
      await DB.ensureReady();
      if (!hasFilesystem()) throw new Error('Снимок недоступен.');
      const fs = getPlugins().Filesystem;
      const pid = DB.activeProfileId || 'default';
      let res = null;
      try {
        res = await fs.readFile({ path: `backups/${pid}/${filename}`, directory: 'DATA' });
      } catch (_e) {
        res = await fs.readFile({ path: `FamilyArchive/backups/${pid}/${filename}`, directory: 'DOCUMENTS' });
      }
      const bytes = base64ToUint8Array(res.data);
      const parsed = JSON.parse(new TextDecoder('utf-8').decode(bytes));
      await this._importTablesPayload(parsed.tables);
      return { status: 'restored', filename };
    },

    async savePerson(person) {
      if (!person) return { status: 'ok' };
      await DB.ensureReady();
      const gedId = String(person.id || '').replace(/^@+|@+$/g, '');
      const rawPhoto = String(person.photoUrl || '').trim();
      const photoUrl = (rawPhoto && !/^data:image\//i.test(rawPhoto) && !/^blob:/i.test(rawPhoto)) ? rawPhoto : null;
      if (DB.useNativeSqlite) {
        if (person.dbId) {
          await DB.run('UPDATE persons SET photo_url = COALESCE(?, photo_url), updated_at = CURRENT_TIMESTAMP WHERE id = ?', [photoUrl, Number(person.dbId)]);
        } else if (gedId) {
          await DB.run('UPDATE persons SET photo_url = COALESCE(?, photo_url), updated_at = CURRENT_TIMESTAMP WHERE gedcom_id = ?', [photoUrl, gedId]);
        }
      } else {
        const ls = DB._ensureLsDb(DB.activeProfileId);
        const row = (ls.persons || []).find((r) => (person.dbId && Number(r.id) === Number(person.dbId)) || (gedId && r.gedcom_id === gedId));
        if (row && photoUrl) row.photo_url = photoUrl;
        DB._saveLsDb(DB.activeProfileId, ls);
      }
      return { status: 'saved' };
    },

    async flush() {
      await DB.ensureReady();
      return { status: 'ok' };
    },

    _normalizeWifiPcUrl(rawUrl) {
      let u = String(rawUrl || '').trim().replace(/\/+$/, '');
      if (!u) throw new Error('Укажите адрес компьютера с экрана ПК.');
      if (!/^https?:\/\//i.test(u)) u = 'http' + '://' + u;
      u = u.replace(/\/api\.php$/i, '');
      return u;
    },

    _formatWifiNetError(err, base) {
      const msg = String((err && err.message) ? err.message : (err || ''));
      if (/cleartext/i.test(msg)) {
        return new Error('Android заблокировал локальный HTTP-запрос. Добавьте android:usesCleartextTraffic="true" в AndroidManifest.xml и пересоберите приложение.');
      }
      if (/failed to fetch|networkerror|econnrefused|timed out|timeout|unable to resolve|connect/i.test(msg)) {
        return new Error(`Нет связи с ПК (${base}). Проверьте: 1) оба устройства в одном Wi-Fi; 2) Брандмауэр Windows не блокирует порт 8765 для php.exe.`);
      }
      return err instanceof Error ? err : new Error(msg || 'Ошибка Wi-Fi подключения');
    },

    _getNativeHttp() {
      const cap = getCap();
      if (cap && cap.Plugins && cap.Plugins.CapacitorHttp && typeof cap.Plugins.CapacitorHttp.request === 'function') {
        return cap.Plugins.CapacitorHttp;
      }
      return null;
    },

    async _wifiRequestJson(url, opts = {}) {
      const nativeHttp = this._getNativeHttp();
      const method = opts.method || 'GET';
      const headers = opts.headers || {};
      const bodyObj = opts.bodyObj || null;

      // In Capacitor Android WebView (https://localhost), native CapacitorHttp avoids Mixed Content & CORS blocks
      if (nativeHttp) {
        try {
          const req = {
            url,
            method,
            headers: Object.assign({}, headers),
            connectTimeout: 15000,
            readTimeout: 60000,
          };
          if (bodyObj !== null) {
            req.headers['Content-Type'] = 'application/json';
            req.data = bodyObj;
          }
          const res = await nativeHttp.request(req);
          const data = typeof res.data === 'string'
            ? (() => { try { return JSON.parse(res.data); } catch (_e) { return {}; } })()
            : (res.data || {});
          if (res.status < 200 || res.status >= 300) {
            throw new Error(data.error || `Ошибка подключения (${res.status})`);
          }
          return data;
        } catch (natErr) {
          if (natErr && natErr.message && !/not implemented|unimplemented/i.test(natErr.message)) {
            throw natErr;
          }
        }
      }

      const fetchOpts = { method, headers: Object.assign({}, headers) };
      if (bodyObj !== null) {
        fetchOpts.headers['Content-Type'] = 'application/json';
        fetchOpts.body = JSON.stringify(bodyObj);
      }
      const res = await fetch(url, fetchOpts);
      const data = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(data.error || `Ошибка подключения (${res.status})`);
      return data;
    },

    async _wifiDownloadBlob(url, headers = {}) {
      const nativeHttp = this._getNativeHttp();
      if (nativeHttp) {
        try {
          const res = await nativeHttp.request({
            url,
            method: 'GET',
            headers: Object.assign({}, headers),
            responseType: 'blob',
            connectTimeout: 15000,
            readTimeout: 120000,
          });
          if (res.status < 200 || res.status >= 300) {
            let errMsg = `Не удалось скачать архив с ПК (${res.status})`;
            if (typeof res.data === 'string') {
              try {
                const parsed = JSON.parse(res.data);
                if (parsed && parsed.error) errMsg = parsed.error;
              } catch (_e) {
                try {
                  const txt = new TextDecoder('utf-8').decode(base64ToUint8Array(res.data));
                  const parsed = JSON.parse(txt);
                  if (parsed && parsed.error) errMsg = parsed.error;
                } catch (_e2) {}
              }
            }
            throw new Error(errMsg);
          }
          const bytes = base64ToUint8Array(String(res.data || ''));
          return new Blob([bytes], { type: 'application/zip' });
        } catch (natErr) {
          if (natErr && natErr.message && !/not implemented|unimplemented/i.test(natErr.message)) {
            throw natErr;
          }
        }
      }

      const res = await fetch(url, { method: 'GET', headers: Object.assign({}, headers) });
      if (!res.ok) {
        const err = await res.json().catch(() => ({}));
        throw new Error(err.error || `Не удалось скачать архив с ПК (${res.status})`);
      }
      return await res.blob();
    },

    async wifiSyncCheck(pcUrl, code) {
      const base = this._normalizeWifiPcUrl(pcUrl);
      const pin = String(code || '').trim();
      if (!pin) throw new Error('Введите 6-значный код с экрана компьютера.');
      try {
        return await this._wifiRequestJson(`${base}/api.php?action=wifi_ping`, {
          method: 'GET',
          headers: { 'X-Wifi-Sync-Code': pin },
        });
      } catch (e) {
        throw this._formatWifiNetError(e, base);
      }
    },

    async wifiSyncPullFromPc(pcUrl, code, onProgress) {
      const base = this._normalizeWifiPcUrl(pcUrl);
      const pin = String(code || '').trim();
      if (!pin) throw new Error('Введите 6-значный код с экрана компьютера.');
      if (typeof onProgress === 'function') onProgress(10, 'Создание резервного снимка на телефоне…');
      try { await this.createDbBackup(); } catch (_e) {}
      if (typeof onProgress === 'function') onProgress(25, 'Загрузка архива с компьютера по Wi-Fi…');
      let blob;
      try {
        blob = await this._wifiDownloadBlob(`${base}/api.php?action=wifi_export`, { 'X-Wifi-Sync-Code': pin });
      } catch (e) {
        throw this._formatWifiNetError(e, base);
      }
      return await this.restoreBackupZip(blob, (pct, msg) => {
        if (typeof onProgress === 'function') {
          onProgress(Math.min(100, 35 + Math.round(pct * 0.65)), msg);
        }
      });
    },

    async wifiSyncPushToPc(pcUrl, code, onProgress) {
      const base = this._normalizeWifiPcUrl(pcUrl);
      const pin = String(code || '').trim();
      if (!pin) throw new Error('Введите 6-значный код с экрана компьютера.');
      if (typeof onProgress === 'function') onProgress(10, 'Упаковка базы и фотографий на телефоне…');
      const { blob } = await this.downloadBackupZip();
      const chunkSize = 512 * 1024;
      const totalChunks = Math.max(1, Math.ceil(blob.size / chunkSize));
      const uploadId = 'wifi_' + Date.now() + '_' + Math.random().toString(36).slice(2, 10);
      const nativeHttp = this._getNativeHttp();

      try {
        for (let i = 0; i < totalChunks; i++) {
          const start = i * chunkSize;
          const end = Math.min(blob.size, start + chunkSize);
          const slice = blob.slice(start, end);
          if (nativeHttp) {
            const ab = await slice.arrayBuffer();
            const b64 = arrayBufferToBase64(ab);
            await this._wifiRequestJson(`${base}/api.php?action=wifi_upload_chunk`, {
              method: 'POST',
              headers: { 'X-Wifi-Sync-Code': pin },
              bodyObj: {
                upload_id: uploadId,
                chunk_index: i,
                total_chunks: totalChunks,
                chunk_b64: b64,
              },
            });
          } else {
            const fd = new FormData();
            fd.append('upload_id', uploadId);
            fd.append('chunk_index', String(i));
            fd.append('total_chunks', String(totalChunks));
            fd.append('chunk', slice, `chunk_${i}.part`);
            const res = await fetch(`${base}/api.php?action=wifi_upload_chunk`, {
              method: 'POST',
              headers: { 'X-Wifi-Sync-Code': pin },
              body: fd,
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok) throw new Error(data.error || `Ошибка отправки части ${i + 1} из ${totalChunks}`);
          }
          if (typeof onProgress === 'function') {
            onProgress(20 + Math.round(((i + 1) / totalChunks) * 65), `Отправка на ПК: ${i + 1} / ${totalChunks}…`);
          }
        }
        if (typeof onProgress === 'function') onProgress(92, 'Применение архива на компьютере…');
        const finData = await this._wifiRequestJson(`${base}/api.php?action=wifi_restore`, {
          method: 'POST',
          headers: { 'X-Wifi-Sync-Code': pin },
          bodyObj: { upload_id: uploadId },
        });
        if (typeof onProgress === 'function') onProgress(100, 'Готово');
        return finData;
      } catch (e) {
        throw this._formatWifiNetError(e, base);
      }
    },

    // ---------- Заглушки совместимости ----------
    async getOsmCacheStats() { return { tiles: 0, mb: 0 }; },
    async getWhisperStatus() { return { ready: false, mobile: true }; },
    async getSubmissions() { return []; },
    async applications() { return { applications: [] }; },
    async getTempPasswords() { return { passwords: [] }; },
  };

  window.FamilyArchiveAPI = FamilyArchiveAPI;
})();
