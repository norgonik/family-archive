// Адаптер для подключения интерфейса сайта (index.html) к серверу api.php
// Автор: @norgonik | Лицензия: MIT
// Полностью согласует формат данных нового интерфейса (словарь persons/families) с таблицами MySQL в api.php.

const FamilyArchiveAPI = {
  baseUrl: 'api.php',

  async request(action, options = {}) {
    const res = await fetch(`${this.baseUrl}?action=${encodeURIComponent(action)}`, {
      credentials: 'same-origin',
      ...options,
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      const err = new Error(data.error || 'Ошибка запроса к серверу');
      err.status = res.status;
      err.data = data;
      throw err;
    }
    return data;
  },

  // Авторизация
  me() {
    return this.request('me');
  },

  login(passwordOrPayload) {
    const password = (passwordOrPayload && typeof passwordOrPayload === 'object')
      ? (passwordOrPayload.password || '')
      : (passwordOrPayload || '');
    return this.request('login', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ password }),
    });
  },

  logout() {
    return this.request('logout', { method: 'POST' });
  },

  // Чтение древа с преобразованием MySQL -> словарь { persons: {...}, families: {...} }
  async getTree() {
    const raw = await this.request('tree');
    if (raw && raw.persons && !Array.isArray(raw.persons) && typeof raw.persons === 'object') {
      return raw;
    }

    const rawPersons = Array.isArray(raw && raw.persons) ? raw.persons : [];
    const rawFamilies = Array.isArray(raw && raw.families) ? raw.families : [];

    const dbIdToXref = new Map();
    const usedXrefs = new Set();
    const persons = {};

    rawPersons.forEach((row) => {
      let xref = row.gedcom_id
        ? `@${String(row.gedcom_id).replace(/^@+|@+$/g, '')}@`
        : `@I${row.id}@`;
      if (usedXrefs.has(xref)) {
        xref = `@I${row.id}@`;
      }
      usedXrefs.add(xref);
      dbIdToXref.set(String(row.id), xref);

      let meta = {};
      if (row.document_links && typeof row.document_links === 'string' && row.document_links.trim().startsWith('{')) {
        try {
          meta = JSON.parse(row.document_links) || {};
        } catch (_e) {
          meta = {};
        }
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
      let famXref = f.gedcom_id
        ? `@${String(f.gedcom_id).replace(/^@+|@+$/g, '')}@`
        : `@F${f.id}@`;
      if (usedFamXrefs.has(famXref)) {
        famXref = `@F${f.id}@`;
      }
      usedFamXrefs.add(famXref);

      const hRaw = f.husband_id || f.partner1_id;
      const wRaw = f.wife_id || f.partner2_id;
      const husbandId = hRaw && dbIdToXref.has(String(hRaw)) ? dbIdToXref.get(String(hRaw)) : '';
      const wifeId = wRaw && dbIdToXref.has(String(wRaw)) ? dbIdToXref.get(String(wRaw)) : '';
      const childIds = Array.isArray(f.children_ids)
        ? f.children_ids.map((cid) => dbIdToXref.get(String(cid))).filter(Boolean)
        : [];

      let famMeta = {};
      let notes = f.notes || '';
      if (typeof notes === 'string' && notes.trim().startsWith('{')) {
        try {
          famMeta = JSON.parse(notes) || {};
          notes = famMeta.notes || '';
        } catch (_e) {
          famMeta = {};
        }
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
        if (persons[cid] && !persons[cid].familyAsChild) {
          persons[cid].familyAsChild = famXref;
        }
      });
    });

    return { persons, families };
  },

  tree() {
    return this.getTree();
  },

  // Преобразование словаря/массива интерфейса -> формат для import_gedcom в api.php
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

  // Лёгкий парсер GEDCOM-строки на случай передачи текста из serializeToGedcom
  _parseGedcomString(text) {
    const lines = String(text || '').replace(/^\uFEFF/, '').split(/\r?\n/);
    const persons = {};
    const families = {};
    let curType = null;
    let curRec = null;
    let curSub = '';
    let lastField = '';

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
        curSub = '';
        lastField = '';
        if (tag === 'INDI' && xref) {
          curType = 'INDI';
          curRec = {
            id: xref, givenName: '', surname: '', marriedName: '', sex: 'U',
            birthDate: '', birthPlace: '', deathDate: '', deathPlace: '',
            isDeceased: false, occupation: '', education: '', notes: '', photoUrl: ''
          };
          persons[xref] = curRec;
        } else if (tag === 'FAM' && xref) {
          curType = 'FAM';
          curRec = {
            id: xref, husbandId: '', wifeId: '', childIds: [],
            marriageDate: '', marriagePlace: '', notes: '', divorced: false
          };
          families[xref] = curRec;
        } else {
          curType = null;
          curRec = null;
        }
        continue;
      }

      if (!curRec) continue;

      if (level === 1) {
        curSub = tag;
        lastField = '';
        if (curType === 'INDI') {
          if (tag === 'NAME') {
            const nm = val.match(/^(.*?)\/([^/]*)\/(.*)$/);
            if (nm) {
              curRec.givenName = (nm[1] + ' ' + nm[3]).trim();
              curRec.surname = nm[2].trim();
            } else {
              curRec.givenName = val.trim();
            }
          } else if (tag === 'SEX') {
            const sx = val.trim().toUpperCase();
            curRec.sex = sx === 'M' || sx === 'F' ? sx : 'U';
          } else if (tag === 'DEAT') {
            curRec.isDeceased = true;
            if (val && val.trim().toUpperCase() !== 'Y') curRec.deathDate = val.trim();
          } else if (tag === 'BURI') {
            curRec.isDeceased = true;
          } else if (tag === 'OCCU') {
            curRec.occupation = val.trim();
          } else if (tag === 'EDUC') {
            curRec.education = val.trim();
          } else if (tag === 'NOTE') {
            curRec.notes = (curRec.notes ? curRec.notes + '\n' : '') + val;
            lastField = 'notes';
          }
        } else if (curType === 'FAM') {
          if (tag === 'HUSB') curRec.husbandId = val.trim();
          else if (tag === 'WIFE') curRec.wifeId = val.trim();
          else if (tag === 'CHIL' && val.trim()) curRec.childIds.push(val.trim());
          else if (tag === 'DIV') curRec.divorced = true;
          else if (tag === 'NOTE') {
            curRec.notes = (curRec.notes ? curRec.notes + '\n' : '') + val;
            lastField = 'notes';
          }
        }
      } else if (level === 2) {
        if (curType === 'INDI') {
          if ((tag === 'CONC' || tag === 'CONT') && lastField === 'notes') {
            curRec.notes += (tag === 'CONT' ? '\n' : '') + val;
          } else if (curSub === 'NAME') {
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

  // Сохранение всего древа (используется при редактировании/добавлении/удалении персон и связей)
  saveTree(tree) {
    const body = this._toServerTreePayload(tree, null, 'replace');
    return this.request('import_gedcom', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
    });
  },

  // Пакетный импорт GEDCOM (.ged) в MySQL (поддерживает строку GEDCOM или объект)
  importGedcom(gedcomOrPayload, modeOrFamilies, mode = 'replace') {
    let body;
    if (typeof gedcomOrPayload === 'string') {
      const parsed = this._parseGedcomString(gedcomOrPayload);
      const effectiveMode = typeof modeOrFamilies === 'string' ? modeOrFamilies : mode;
      body = this._toServerTreePayload(parsed, null, effectiveMode);
    } else if (gedcomOrPayload && !Array.isArray(gedcomOrPayload) && typeof gedcomOrPayload === 'object') {
      body = this._toServerTreePayload(gedcomOrPayload, null, gedcomOrPayload.mode || 'replace');
    } else {
      body = this._toServerTreePayload(gedcomOrPayload, modeOrFamilies, mode);
    }

    return this.request('import_gedcom', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
    });
  },

  // Управление отдельной персоной/связью (совместимость)
  savePerson(person) {
    return this.request('save_person', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(person),
    });
  },

  deletePerson(idOrPayload) {
    const id = (idOrPayload && typeof idOrPayload === 'object') ? idOrPayload.id : idOrPayload;
    return this.request('delete_person', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ id }),
    });
  },

  saveFamily(family) {
    return this.request('save_family', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(family),
    });
  },

  // Заявки родственников (опросник и модерация)
  submitRequest(req) {
    const actionType = req.type === 'add_person'
      ? 'add_person'
      : (req.type === 'memory' ? 'add_story' : 'update_person');

    const body = {
      applicant_name: req.author || 'Родственник',
      applicant_relation: req.relation || null,
      applicant_contact: null,
      target_person_id: null,
      action_type: actionType,
      payload: req,
      photo_url: req.photoUrl || null,
    };

    return this.request('submit_application', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
    });
  },

  submitApplication(appData) {
    return this.request('submit_application', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(appData),
    });
  },

  async getSubmissions() {
    const res = await this.request('applications');
    const rows = Array.isArray(res && res.applications) ? res.applications : [];
    return rows.map((r) => {
      const p = (r.payload && typeof r.payload === 'object') ? r.payload : {};
      return {
        id: String(r.id),
        type: p.type || (r.action_type === 'add_person' ? 'add_person' : (r.action_type === 'add_story' ? 'memory' : 'edit_person')),
        targetPersonId: p.targetPersonId || '',
        personName: p.personName || '',
        relation: p.relation || r.applicant_relation || '',
        sex: p.sex || 'U',
        birth: p.birth || '',
        death: p.death || '',
        notes: p.notes || '',
        author: p.author || r.applicant_name || 'Родственник',
        createdAt: p.createdAt || r.created_at || '',
        status: r.status || 'pending',
        photoUrl: r.photo_url || p.photoUrl || '',
        photoName: p.photoName || '',
        moderatorNote: r.admin_comment || '',
      };
    });
  },

  applications() {
    return this.request('applications');
  },

  getApplications() {
    return this.request('applications');
  },

  moderateSubmission(subId, decision, adminComment = '') {
    return this.request('review_application', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        id: Number(subId),
        status: decision,
        admin_comment: adminComment,
      }),
    });
  },

  reviewApplication(idOrPayload, status, adminComment = '') {
    const body = (idOrPayload && typeof idOrPayload === 'object')
      ? {
          id: idOrPayload.id,
          status: idOrPayload.status,
          admin_comment: idOrPayload.admin_comment || '',
        }
      : { id: idOrPayload, status, admin_comment: adminComment };

    return this.request('review_application', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
    });
  },

  // Загрузка фотографии на сервер
  async uploadPhoto(file) {
    const formData = new FormData();
    formData.append('photo', file, file && file.name ? file.name : 'photo.jpg');
    const res = await fetch(`${this.baseUrl}?action=upload_photo`, {
      method: 'POST',
      credentials: 'same-origin',
      body: formData,
    });
    const rawText = await res.text().catch(() => '');
    let data = {};
    try {
      data = rawText ? JSON.parse(rawText) : {};
    } catch (_e) {
      data = {};
    }
    if (!res.ok) {
      const fallbackMsg = res.status === 413
        ? 'Файл слишком большой для сервера (ошибка 413)'
        : `Ошибка сервера (${res.status})`;
      throw new Error(data.error || fallbackMsg);
    }
    if (!data || !data.photo_url) {
      const rawSnippet = rawText ? rawText.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 180) : '';
      throw new Error((data && data.error) || (rawSnippet ? `Ответ сервера: ${rawSnippet}` : 'Сервер не вернул путь к загруженному фото (проверьте права на папку uploads/)'));
    }
    return {
      url: data.photo_url,
      photo_url: data.photo_url,
    };
  },

  // Скачать полную резервную копию проекта (БД + фото) одним ZIP-файлом
  async downloadBackupZip() {
    const res = await fetch(`${this.baseUrl}?action=export_backup`, {
      method: 'GET',
      credentials: 'same-origin',
    });
    if (!res.ok) {
      const errData = await res.json().catch(() => ({}));
      throw new Error(errData.error || `Не удалось сформировать резервную копию (${res.status})`);
    }
    const cd = res.headers.get('Content-Disposition') || '';
    const match = cd.match(/filename="?([^";]+)"?/i);
    const filename = (match && match[1]) ? match[1] : `family-archive-${new Date().toISOString().slice(0, 10)}.zip`;
    const blob = await res.blob();
    return { blob, filename };
  },

  // Восстановить проект из ZIP-архива (загрузка частями по 1 МБ, чтобы обойти лимиты хостинга)
  async restoreBackupZip(file, onProgress) {
    if (!file) throw new Error('Выберите ZIP-файл резервной копии.');
    const chunkSize = 1024 * 1024; // 1 МБ
    const totalChunks = Math.max(1, Math.ceil(file.size / chunkSize));
    const uploadId = 'res_' + Date.now() + '_' + Math.random().toString(36).slice(2, 10);

    for (let i = 0; i < totalChunks; i++) {
      const start = i * chunkSize;
      const end = Math.min(file.size, start + chunkSize);
      const slice = file.slice(start, end);

      const formData = new FormData();
      formData.append('upload_id', uploadId);
      formData.append('chunk_index', String(i));
      formData.append('total_chunks', String(totalChunks));
      formData.append('chunk', slice, `chunk_${i}.part`);

      const res = await fetch(`${this.baseUrl}?action=restore_upload_chunk`, {
        method: 'POST',
        credentials: 'same-origin',
        body: formData,
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok) {
        throw new Error(data.error || `Ошибка загрузки фрагмента ${i + 1} из ${totalChunks}`);
      }
      if (typeof onProgress === 'function') {
        const pct = Math.round(((i + 1) / totalChunks) * 85);
        onProgress(pct, `Загрузка архива: ${i + 1} / ${totalChunks}…`);
      }
    }

    if (typeof onProgress === 'function') {
      onProgress(92, 'Проверка архива и восстановление базы данных…');
    }

    const result = await this.request('restore_backup', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ upload_id: uploadId }),
    });

    if (typeof onProgress === 'function') {
      onProgress(100, 'Готово');
    }
    return result;
  },

  // Получить настройки оформления сайта (публично, для экрана входа и шапки)
  async getSiteSettings() {
    return this.request('site_settings');
  },

  // Сохранить настройки оформления сайта (только владелец)
  async saveSiteSettings(settings) {
    return this.request('save_site_settings', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ settings }),
    });
  },

  // Получить список временных паролей (только владелец)
  async getTempPasswords() {
    return this.request('temp_passwords');
  },

  // Создать временный пароль для гостевого просмотра только древа (только владелец)
  async createTempPassword(payload) {
    return this.request('create_temp_password', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload || {}),
    });
  },

  // Досрочно отозвать временный пароль (только владелец)
  async revokeTempPassword(id) {
    return this.request('revoke_temp_password', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ id: Number(id) }),
    });
  },
  // Полностью очистить древо (и опционально заявки/фото) для старта с нуля (только владелец)
  async clearTree(options = {}) {
    return this.request('clear_tree', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        clear_applications: Boolean(options.clearApplications),
        clear_photos: Boolean(options.clearPhotos),
      }),
    });
  },

  // Получить элементы галереи и отметки людей (admin и guest)
  async getGalleryItems() {
    return this.request('gallery_items');
  },

  // Сохранить/добавить фото или документ в галерею (владелец сразу approved, родственник — на модерацию)
  async saveGalleryItem(payload) {
    return this.request('save_gallery_item', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload || {}),
    });
  },

  // Сохранить отметки лиц и привязки персон к элементу галереи (только владелец)
  async saveGalleryPersonTags(galleryItemId, personTags) {
    return this.request('save_gallery_person_tags', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        gallery_item_id: Number(galleryItemId),
        person_tags: Array.isArray(personTags) ? personTags : [],
      }),
    });
  },

  // Одобрить или отклонить элемент галереи от родственника (только владелец)
  async reviewGalleryItem(id, status) {
    return this.request('review_gallery_item', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ id: Number(id), status }),
    });
  },

  // Удалить элемент галереи (только владелец)
  async deleteGalleryItem(id) {
    return this.request('delete_gallery_item', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ id: Number(id) }),
    });
  },

  // Автоматические снимки archive.db
  async getDbBackups() {
    return this.request("db_backups");
  },
  async createDbBackup() {
    return this.request("create_db_backup", { method: "POST" });
  },
  async restoreDbBackup(filename) {
    return this.request("restore_db_backup", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ filename }),
    });
  },

  // Профили (несколько независимых архивов)
  async getProfiles() {
    return this.request("profiles");
  },
  async createProfile(name, switchImmediately = true) {
    return this.request("create_profile", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ name, switch: !!switchImmediately }),
    });
  },
  async switchProfile(id) {
    return this.request("switch_profile", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ id }),
    });
  },
  async renameProfile(id, name) {
    return this.request("rename_profile", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ id, name }),
    });
  },
  async deleteProfile(id) {
    return this.request("delete_profile", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ id }),
    });
  },

  // Опциональный локальный ПИН-код
  async getPinStatus() {
    return this.request("pin_status");
  },
  async verifyPin(pin) {
    return this.request("verify_pin", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ pin }),
    });
  },
  async setPin(enabled, pin, currentPin = "") {
    return this.request("set_pin", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ enabled: !!enabled, pin: pin || "", current_pin: currentPin || "" }),
    });
  },
  // Кэш координат мест (карта мира)
  async getPlaceCoords() {
    return this.request("place_coords");
  },
  async savePlaceCoord(placeName, lat, lon, source = "manual") {
    return this.request("save_place_coord", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ place_name: placeName, lat: Number(lat), lon: Number(lon), source }),
    });
  },
  async deletePlaceCoord(placeName) {
    return this.request("delete_place_coord", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ place_name: placeName }),
    });
  },
  // Статистика локального кэша тайлов карты OpenStreetMap
  async getOsmCacheStats() {
    return this.request("osm_cache_stats");
  },

  // Блокнот: заметки и аудиозаписи с микрофона
  async getNotes() {
    return this.request("notes_list");
  },
  async saveNote(payload) {
    return this.request("save_note", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(payload || {}),
    });
  },
  async deleteNote(id) {
    return this.request("delete_note", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ id: Number(id) }),
    });
  },
  async uploadNoteAudio(blob, filename = "voice.webm") {
    const fd = new FormData();
    fd.append("audio", blob, filename);
    const res = await fetch(`${this.baseUrl}?action=upload_note_audio`, {
      method: "POST",
      credentials: "same-origin",
      body: fd,
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      throw new Error(data.error || `Ошибка загрузки аудио (${res.status})`);
    }
    return data;
  },
  async deleteNoteAudio(file) {
    return this.request("delete_note_audio", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ file: String(file || "") }),
    });
  },
  async getWhisperStatus() {
    return this.request("whisper_status");
  },
  async getWifiSyncStatus() {
    return this.request("wifi_sync_status");
  },
  async toggleWifiSync(enabled) {
    return this.request("wifi_sync_toggle", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ enabled: !!enabled }),
    });
  },
  async transcribeAudioWav(wavBlob, lang = "ru") {
    const fd = new FormData();
    fd.append("audio_wav", wavBlob, "audio_16k.wav");
    fd.append("lang", String(lang || "ru"));
    const res = await fetch(`${this.baseUrl}?action=transcribe_audio`, {
      method: "POST",
      credentials: "same-origin",
      body: fd,
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      throw new Error(data.error || `Ошибка расшифровки (${res.status})`);
    }
    return data;
  },
};

window.FamilyArchiveAPI = FamilyArchiveAPI;
