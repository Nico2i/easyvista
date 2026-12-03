/* Calipso : comportements de l'interface (sans dépendance). Le portail reste utilisable sans JavaScript. */
(function () {
  'use strict';

  const $ = (s, el = document) => el.querySelector(s);
  const $$ = (s, el = document) => Array.from(el.querySelectorAll(s));
  const norm = s => String(s || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9@]+/g, ' ').trim();
  const words = s => norm(s).split(' ').filter(Boolean);
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
  const store = {
    get: k => { try { return localStorage.getItem(k); } catch (e) { return null; } },
    set: (k, v) => { try { localStorage.setItem(k, v); } catch (e) { /* stockage indisponible */ } }
  };

  /* ---- Vue DSN : affiche ce qui sera créé dans EasyVista ---- */
  function initLogicToggle() {
    const t = $('#logicToggle');
    if (!t) return;
    if (store.get('calipso-dsn') === '1') { t.checked = true; document.body.classList.add('show-logic'); }
    t.addEventListener('change', () => {
      document.body.classList.toggle('show-logic', t.checked);
      store.set('calipso-dsn', t.checked ? '1' : '0');
    });
  }

  /* ---- Accueil : orientation en direct pendant la saisie ---- */
  function initOrientation() {
    const form = $('#sform'), input = $('#q'), box = $('#results');
    if (!form || !input || !box) return;
    const url = form.dataset.orientationUrl;
    let timer, controller, mode = new URLSearchParams(location.search).get('mode') || '';

    const load = () => {
      const q = input.value.trim();
      if (controller) controller.abort();
      controller = new AbortController();
      const params = new URLSearchParams();
      if (q) params.set('q', q);
      if (q && mode) params.set('mode', mode);
      fetch(url + '?' + params, {headers: {'X-Requested-With': 'XMLHttpRequest'}, signal: controller.signal})
        .then(r => r.ok ? r.text() : Promise.reject(r.status))
        .then(html => {
          box.innerHTML = html;
          history.replaceState(null, '', params.toString() ? '?' + params : location.pathname);
        })
        .catch(e => { if (e && e.name === 'AbortError') return; });
    };

    input.addEventListener('input', () => { clearTimeout(timer); mode = ''; timer = setTimeout(load, 200); });
    form.addEventListener('submit', e => { e.preventDefault(); clearTimeout(timer); mode = ''; load(); });
    $$('[data-example]').forEach(b => b.addEventListener('click', () => {
      input.value = b.dataset.example; mode = ''; load();
      box.scrollIntoView({behavior: 'smooth', block: 'start'});
    }));
    box.addEventListener('click', e => {
      const a = e.target.closest('[data-mode]');
      if (!a) return;
      e.preventDefault(); mode = a.dataset.mode; load();
    });
  }

  /* ---- Listes filtrables (sujets d'incident, ressources d'accès, rubriques) ---- */
  function initFilters() {
    const lists = new Set([...$$('[data-filter]').map(i => i.dataset.filter), ...$$('[data-chips]').map(c => c.dataset.chips)]);
    lists.forEach(sel => {
      const list = $(sel);
      if (!list) return;
      const input = $(`[data-filter="${sel}"]`), chips = $(`[data-chips="${sel}"]`);
      const rows = $$('.row', list);
      const limit = parseInt(list.dataset.limit || '0', 10);
      const empty = $('[data-empty]', list), more = $('[data-more]', list);
      const texts = rows.map(r => norm(r.textContent));
      let cat = chips ? (($('[aria-pressed="true"]', chips) || {}).dataset || {}).chip || 'all' : 'all';

      const draw = () => {
        const tq = words(input ? input.value : '');
        let shown = 0, matching = 0;
        rows.forEach((r, i) => {
          const okCat = cat === 'all' || (r.dataset.cats || '').split(' ').includes(cat);
          const okText = tq.every(t => texts[i].includes(t));
          const ok = okCat && okText;
          if (ok) matching++;
          const visible = ok && (!limit || shown < limit);
          if (visible) shown++;
          r.classList.toggle('is-hidden', !visible);
        });
        if (empty) empty.hidden = matching > 0;
        if (more) {
          more.hidden = matching <= shown;
          more.textContent = `${matching - shown} autres résultats : précisez votre recherche.`;
        }
      };
      if (input) input.addEventListener('input', draw);
      if (chips) $$('[data-chip]', chips).forEach(b => b.addEventListener('click', () => {
        cat = b.dataset.chip;
        $$('[data-chip]', chips).forEach(x => x.setAttribute('aria-pressed', x === b ? 'true' : 'false'));
        draw();
      }));
      draw();
    });
  }

  /* ---- « Pour qui ? » et recherche de collègue ---- */
  function initBeneficiary() {
    $$('[data-beneficiary]').forEach(field => {
      const box = $('[data-colleague]', field);
      const input = $('input[name=collegue]', field);
      const ul = $('ul', box);
      const sync = () => {
        const other = $('#pour-collegue', field).checked;
        box.classList.toggle('is-hidden', !other);
        input.required = other;
        if (other) input.focus();
      };
      $$('input[name=pour]', field).forEach(r => r.addEventListener('change', sync));

      let timer;
      input.addEventListener('input', () => {
        clearTimeout(timer);
        const q = input.value.trim();
        if (q.length < 2) { ul.hidden = true; return; }
        timer = setTimeout(() => {
          fetch(box.dataset.url + '?q=' + encodeURIComponent(q), {headers: {'X-Requested-With': 'XMLHttpRequest'}})
            .then(r => r.ok ? r.json() : [])
            .then(people => {
              ul.innerHTML = people.map(p => `<li><button type="button" data-value="${esc(p.valeur)}">${esc(p.nom)}<small>${esc(p.service || p.email)}</small></button></li>`).join('');
              ul.hidden = people.length === 0;
            })
            .catch(() => { ul.hidden = true; });
        }, 250);
      });
      ul.addEventListener('click', e => {
        const b = e.target.closest('[data-value]');
        if (!b) return;
        input.value = b.dataset.value; ul.hidden = true;
      });
      document.addEventListener('click', e => { if (!box.contains(e.target)) ul.hidden = true; });
    });
  }

  /* ---- Parcours accès : changer d'action recharge la liste ---- */
  function initAccess() {
    const form = $('[data-access-form]');
    if (!form) return;
    $$('[data-autosubmit]', form).forEach(r => r.addEventListener('change', () => {
      const p = new URLSearchParams(location.search);
      p.set('action', r.value);
      const res = $('input[name=ressource]', form);
      if (res) p.set('ressource', res.value);
      location.search = p.toString();
    }));
  }

  /* ---- Mes demandes : panneau de détail ---- */
  function initDrawer() {
    const drawer = $('#drawer'), scrim = $('.scrim'), list = $('#ticket-list');
    if (!drawer || !scrim) return;
    const listUrl = drawer.dataset.listUrl;
    const baseTitle = document.title.replace(/^[A-Z]\d{6}_\d+ · /, '');
    const setTitle = url => {
      const m = url && url.match(/\/mes-demandes\/([^/?]+)/);
      document.title = m ? `${decodeURIComponent(m[1])} · ${baseTitle}` : baseTitle;
    };
    let lastFocus = null, controller = null;

    const isOpen = () => drawer.classList.contains('open');
    const markCurrent = url => $$('.tkrow', list || document).forEach(r =>
      r.setAttribute('aria-current', url && (r.dataset.drawer || r.getAttribute('href')) === url ? 'true' : 'false'));
    const show = () => {
      drawer.classList.add('open'); scrim.classList.add('open');
      drawer.setAttribute('aria-hidden', 'false'); document.body.classList.add('drawer-open');
    };
    const focusClose = () => { const c = $('[data-drawer-close]', drawer); if (c) c.focus(); };

    function open(url, push) {
      lastFocus = document.activeElement;
      if (controller) controller.abort();
      controller = new AbortController();
      drawer.innerHTML = '<div class="drawer-loading">Chargement…</div>';
      show(); markCurrent(url); setTitle(url);
      if (push) history.pushState({drawer: url}, '', url);
      fetch(url, {headers: {'X-Requested-With': 'XMLHttpRequest'}, signal: controller.signal})
        .then(r => r.ok ? r.text() : Promise.reject(r.status))
        .then(html => { drawer.innerHTML = html; focusClose(); })
        .catch(e => {
          if (e && e.name === 'AbortError') return;
          // En cas d'échec, on charge la page complète (le panneau y est ouvert côté serveur)
          location.href = url;
        });
    }
    function close(push) {
      if (!isOpen()) return;
      drawer.classList.remove('open'); scrim.classList.remove('open');
      drawer.setAttribute('aria-hidden', 'true'); document.body.classList.remove('drawer-open');
      markCurrent(null); setTitle(null);
      if (push) history.pushState({}, '', listUrl);
      if (lastFocus && document.body.contains(lastFocus)) lastFocus.focus();
    }

    if (isOpen()) { document.body.classList.add('drawer-open'); focusClose(); }

    if (list) list.addEventListener('click', e => {
      const row = e.target.closest('.tkrow[data-drawer]');
      if (!row || e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return;
      e.preventDefault();
      open(row.dataset.drawer, true);
    });
    scrim.addEventListener('click', () => close(true));
    drawer.addEventListener('click', e => {
      if (e.target.closest('[data-drawer-close]')) { e.preventDefault(); close(true); return; }
      const copy = e.target.closest('[data-copy-link]');
      if (copy) {
        const done = () => { copy.title = 'Lien copié'; copy.classList.add('copied'); setTimeout(() => { copy.title = 'Copier le lien de cette demande'; copy.classList.remove('copied'); }, 2000); };
        if (navigator.clipboard) navigator.clipboard.writeText(copy.dataset.copyLink).then(done, () => window.prompt('Lien de la demande :', copy.dataset.copyLink));
        else window.prompt('Lien de la demande :', copy.dataset.copyLink);
      }
    });
    drawer.addEventListener('change', e => {
      if (e.target.matches('[data-autosubmit-file]') && e.target.files.length) e.target.form.submit();
    });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && isOpen()) close(true); });
    window.addEventListener('popstate', () => {
      const m = location.pathname.match(/\/mes-demandes\/([^/]+)$/);
      if (m) open(location.pathname + location.search, false); else close(false);
    });
  }

  /* ---- Mes demandes : recherche, tri et filtres par colonne ---- */
  function initTicketTable() {
    const table = $('#ticket-list.tk-table');
    if (!table) return;
    const tbody = $('tbody', table);
    const rows = $$('tr.tkrow', tbody);
    if (!rows.length) return;
    const tools = $(`[data-table-tools="#ticket-list"]`);
    const search = tools && $('[data-table-search]', tools);
    const count = tools && $('[data-table-count]', tools);
    const reset = tools && $('[data-table-reset]', tools);
    const empty = $('[data-table-empty]', tbody);
    const colFilters = $$('[data-filter-col]', table);
    const sortButtons = $$('[data-sort]', table);
    const key = table.dataset.storageKey;
    const DEFAULT = {q: '', sort: 'date', dir: 'desc', f: {}};

    // Valeurs pré-calculées : texte normalisé de chaque ligne et de chaque colonne
    const data = rows.map((r, i) => ({
      row: r, index: i, all: norm(r.textContent),
      number: r.dataset.number || '', type: r.dataset.type || '', label: r.dataset.label || '', comment: r.dataset.comment || '',
      date: r.dataset.date || '', status: r.dataset.status || ''
    }));

    let state;
    try { state = Object.assign({}, DEFAULT, JSON.parse(sessionStorage.getItem(key) || '{}')); } catch (e) { state = {...DEFAULT}; }
    state.f = state.f || {};
    const save = () => { try { sessionStorage.setItem(key, JSON.stringify(state)); } catch (e) { /* stockage indisponible */ } };

    // Restaure les champs (en ignorant une valeur absente des listes, ex. un statut qui n'existe plus)
    if (search) search.value = state.q;
    colFilters.forEach(el => {
      const v = state.f[el.dataset.filterCol] || '';
      if (el.tagName === 'SELECT' && v && !$$('option', el).some(o => o.value === v)) { delete state.f[el.dataset.filterCol]; return; }
      el.value = v;
    });

    const collator = new Intl.Collator('fr', {numeric: true, sensitivity: 'base'});
    function apply() {
      const q = words(state.q);
      const now = Date.now();
      const matches = d => {
        if (q.length && !q.every(w => d.all.includes(w))) return false;
        for (const el of colFilters) {
          const col = el.dataset.filterCol, v = state.f[col];
          if (!v) continue;
          if ('filterPeriod' in el.dataset) {
            if (!d.date || (now - Date.parse(d.date)) > v * 86400000) return false;
          } else if ('filterExact' in el.dataset) {
            if (d[col] !== v) return false;
          } else if (!words(v).every(w => norm(d[col]).includes(w))) return false;
        }
        return true;
      };
      const sorted = [...data].sort((a, b) => {
        const r = state.sort === 'date' ? a.date.localeCompare(b.date) : collator.compare(a[state.sort], b[state.sort]);
        return (state.dir === 'asc' ? r : -r) || a.index - b.index;
      });
      let shown = 0;
      sorted.forEach(d => {
        const ok = matches(d);
        d.row.hidden = !ok;
        if (ok) shown++;
        tbody.insertBefore(d.row, empty);
      });
      if (empty) empty.hidden = shown > 0;
      if (count) count.textContent = shown === data.length
        ? `${shown} ${shown > 1 ? 'résultats' : 'résultat'}`
        : `${shown} sur ${data.length}`;
      const filtered = !!state.q || Object.values(state.f).some(Boolean);
      if (reset) reset.hidden = !filtered && state.sort === DEFAULT.sort && state.dir === DEFAULT.dir;
      sortButtons.forEach(b => b.closest('th').setAttribute('aria-sort',
        b.dataset.sort === state.sort ? (state.dir === 'asc' ? 'ascending' : 'descending') : 'none'));
      save();
    }

    let timer;
    if (search) search.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(() => { state.q = search.value; apply(); }, 120); });
    colFilters.forEach(el => el.addEventListener(el.tagName === 'SELECT' ? 'change' : 'input', () => {
      state.f[el.dataset.filterCol] = el.value; apply();
    }));
    sortButtons.forEach(b => b.addEventListener('click', () => {
      if (state.sort === b.dataset.sort) state.dir = state.dir === 'asc' ? 'desc' : 'asc';
      else { state.sort = b.dataset.sort; state.dir = b.dataset.sortType === 'date' ? 'desc' : 'asc'; }
      apply();
    }));
    if (reset) reset.addEventListener('click', () => {
      state = {...DEFAULT, f: {}};
      if (search) search.value = '';
      colFilters.forEach(el => { el.value = ''; });
      apply();
      if (search) search.focus();
    });
    apply();
  }

  /* ---- Back-office : éditeurs de réglages ---- */
  function initAdmin() {
    const form = $('[data-ed-form]');
    if (!form) return;
    let dirty = false, seq = 0, lastTargets = null;
    const dirtyNote = $('[data-ed-dirty]');
    const markDirty = () => { dirty = true; if (dirtyNote) dirtyNote.hidden = false; };
    form.addEventListener('input', markDirty);
    form.addEventListener('change', markDirty);
    form.addEventListener('submit', () => { dirty = false; });
    window.addEventListener('beforeunload', e => { if (dirty) { e.preventDefault(); e.returnValue = ''; } });

    // Lignes : ajouter, supprimer, monter, descendre
    form.addEventListener('click', e => {
      const wrap = e.target.closest('.ed-tablewrap');
      if (!wrap) return;
      const tbody = $('tbody', wrap);
      if (e.target.closest('[data-ed-add]')) {
        const tpl = $('template[data-ed-template]', wrap);
        const html = tpl.innerHTML.replace(/__i__/g, 'n' + Date.now() + (seq++));
        tbody.insertAdjacentHTML('beforeend', html);
        const first = $('tr:last-child .input', tbody);
        if (first) first.focus();
        markDirty();
        return;
      }
      const tr = e.target.closest('tr');
      if (!tr) return;
      if (e.target.closest('[data-ed-del]')) { tr.remove(); markDirty(); }
      else if (e.target.closest('[data-ed-up]') && tr.previousElementSibling) { tbody.insertBefore(tr, tr.previousElementSibling); markDirty(); }
      else if (e.target.closest('[data-ed-down]') && tr.nextElementSibling) { tbody.insertBefore(tr.nextElementSibling, tr); markDirty(); }
    });

    // Recherche dans un grand tableau (valeurs des champs comprises)
    $$('[data-ed-filter]', form).forEach(input => input.addEventListener('input', () => {
      const tq = words(input.value);
      $$('tbody tr', input.closest('.ed-tablewrap')).forEach(tr => {
        const text = norm($$('input, textarea, select', tr).map(el => el.value).join(' '));
        tr.hidden = tq.length > 0 && !tq.every(w => text.includes(w));
      });
    }));

    // Aide aux cibles : la liste du catalogue, insérée dans le dernier champ « Cibles » utilisé
    form.addEventListener('focusin', e => { if (e.target.matches('.ed-targets')) lastTargets = e.target; });
    const list = $('[data-ed-target-list]'), search = $('[data-ed-target-search]');
    if (list && search) {
      const targets = JSON.parse(list.dataset.targets || '[]');
      const draw = () => {
        const tq = words(search.value);
        const found = tq.length ? targets.filter(t => tq.every(w => norm(t.ref + ' ' + t.label).includes(w))).slice(0, 40) : [];
        list.innerHTML = found.map(t => `<li><button type="button" data-ref="${esc(t.ref)}"><code>${esc(t.ref)}</code><small>${esc(t.kind)} · ${esc(t.label)}</small></button></li>`).join('')
          || (tq.length ? '<li class="help">Aucune cible.</li>' : '');
      };
      search.addEventListener('input', draw);
      list.addEventListener('click', e => {
        const b = e.target.closest('[data-ref]');
        if (!b) return;
        const area = lastTargets || $('.ed-targets', form);
        if (!area) return;
        area.value = (area.value.trim() ? area.value.replace(/\s+$/, '') + '\n' : '') + b.dataset.ref;
        area.dispatchEvent(new Event('input', {bubbles: true}));
        area.focus();
      });
    }

    // Tester une phrase avec les réglages enregistrés
    const test = $('[data-ed-test]'), result = $('[data-ed-test-result]');
    if (test && result) {
      let timer;
      const run = () => {
        const q = $('input', test).value.trim();
        if (!q) { result.innerHTML = ''; return; }
        fetch(test.dataset.edTest + '?q=' + encodeURIComponent(q), {headers: {'X-Requested-With': 'XMLHttpRequest'}})
          .then(r => r.ok ? r.text() : '').then(html => { result.innerHTML = html; });
      };
      test.addEventListener('submit', e => { e.preventDefault(); run(); });
      $('input', test).addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(run, 300); });
    }

    // Aller au premier champ en erreur
    const firstError = $('.ed-field.has-error', form);
    if (firstError) firstError.scrollIntoView({block: 'center'});
  }

  /* ---- Questionnaire d'un service : conditions d'affichage (même logique que src/Questionnaire/Visibility.php) ---- */
  function initQuestionnaire() {
    const root = $('[data-questionnaire]');
    if (!root) return;
    const blocks = $$('[data-q]', root);
    const valueOf = id => {
      const block = $(`[data-q="${id}"]`, root);
      if (!block || block.hidden) return '';
      const radio = $('input[type=radio]:checked', block);
      if (radio) return radio.value;
      const box = $('input[type=checkbox]', block);
      if (box) return box.checked ? '1' : '0';
      const field = $('select, textarea, input:not([type=hidden])', block);
      return field ? field.value.trim() : '';
    };
    const test = c => {
      if (c.q === null) return true;
      const v = valueOf(c.q), n = parseFloat(v), m = parseFloat(c.value);
      switch (c.op) {
        case '=': case '==': return v === c.value;
        case '!=': case '<>': return v !== c.value;
        case 'checked': return v === '1';
        case 'unchecked': case 'notchecked': return v !== '1';
        case '>': return !isNaN(n) && n > m;
        case '<': return !isNaN(n) && n < m;
        case '>=': return !isNaN(n) && n >= m;
        case '<=': return !isNaN(n) && n <= m;
        case 'empty': return v === '';
        case 'notempty': return v !== '';
        default: return true;
      }
    };
    const apply = () => {
      // Dans l'ordre d'affichage : une question qui dépend d'une question masquée est masquée
      blocks.forEach(block => {
        const conditions = block.dataset.qConditions ? JSON.parse(block.dataset.qConditions) : [];
        let visible = true;
        if (conditions.length) {
          let result = null, pending = 'AND';
          conditions.forEach(c => {
            const ok = test(c);
            result = result === null ? ok : (pending === 'OR' ? (result || ok) : (result && ok));
            pending = c.sep === 'OR' ? 'OR' : 'AND';
          });
          visible = !!result;
        }
        block.hidden = !visible;
        // Champs masqués : ni envoyés, ni obligatoires
        $$('input, select, textarea', block).forEach(el => { el.disabled = !visible; });
      });
    };
    root.addEventListener('change', apply);
    root.addEventListener('input', apply);
    apply();
  }

  /* ---- Assistant étape par étape : questionnaire en plusieurs sections ---- */
  function initWizard() {
    const form = $('form[data-wizard]');
    if (!form) return;
    const steps = [...$$('[data-questionnaire] > .qn-section', form), $('[data-wizard-final]', form)].filter(Boolean);
    if (steps.length < 2) return;
    const last = steps.length - 1;
    const stepper = $('[data-wizard-steps]', form);
    const items = stepper ? $$('li', stepper) : [];
    const prev = $('[data-wizard-prev]', form), next = $('[data-wizard-next]', form), submit = $('[data-wizard-submit]', form);
    const recap = $('[data-wizard-recap]', form);
    const caption = $('[data-wizard-caption]', form);
    let current = Math.min(Math.max(parseInt(form.dataset.wizardStart, 10) || 0, 0), last);
    let reached = current;

    form.noValidate = true; // validation faite étape par étape (les champs des étapes masquées ne sont pas focalisables)
    form.classList.add('wz-on');
    if (stepper) stepper.hidden = false;

    const fieldsOf = step => $$('input, select, textarea', step)
      .filter(el => !el.disabled && el.type !== 'hidden' && !el.closest('[data-q][hidden]'));
    const validate = i => {
      for (const el of fieldsOf(steps[i])) {
        if (!el.checkValidity()) { show(i); el.reportValidity(); return false; }
      }
      return true;
    };

    function show(i) {
      current = i;
      reached = Math.max(reached, i);
      steps.forEach((s, j) => { s.hidden = j !== i; });
      items.forEach((li, j) => {
        li.classList.toggle('done', j < i);
        li.classList.toggle('cur', j === i);
        li.classList.toggle('reachable', j <= reached && j !== i);
        if (j === i) li.setAttribute('aria-current', 'step'); else li.removeAttribute('aria-current');
      });
      if (caption) {
        caption.hidden = false;
        caption.textContent = `Étape ${i + 1} sur ${steps.length} · ${(($('.wz-label', items[i] || document) || {}).textContent || '').trim()}`;
      }
      prev.hidden = i === 0;
      next.hidden = i === last;
      submit.hidden = i !== last;
      if (i === last) buildRecap();
      form.scrollIntoView({behavior: 'smooth', block: 'start'});
    }

    function answerOf(block) {
      if (block.hidden || block.matches('.qn-comment, .qn-system') || $('.qn-comment, hr', block)) return null;
      const label = ($('.lbl', block) || $('.qn-check span', block) || {}).textContent;
      const radio = $('input[type=radio]:checked', block);
      const box = $('input[type=checkbox]', block);
      const select = $('select', block);
      const file = $('input[type=file]', block);
      let value = '';
      if (radio) value = radio.closest('label').textContent.trim();
      else if (box) value = box.checked ? 'Oui' : '';
      else if (select) value = select.value ? select.options[select.selectedIndex].textContent.trim() : '';
      else if (file) value = file.files.length ? file.files[0].name : '';
      else {
        const field = $('input:not([type=hidden]), textarea', block);
        value = field ? field.value.trim() : '';
        if (field && field.type === 'date' && value) value = value.split('-').reverse().join('/');
        if (field && field.type === 'datetime-local' && value) { const [d, t] = value.split('T'); value = d.split('-').reverse().join('/') + ' ' + t; }
      }
      return value ? {label: (label || '').replace(/\*\s*$/, '').trim(), value} : null;
    }

    function buildRecap() {
      if (!recap) return;
      recap.innerHTML = steps.slice(0, last).map((step, i) => {
        const title = ($('legend', step) || {}).textContent || `Étape ${i + 1}`;
        const rows = $$('[data-q]', step).map(answerOf).filter(Boolean);
        return `<section class="wz-recap-section"><div class="wz-recap-head"><h3>${esc(title)}</h3><button type="button" class="btn" data-wizard-goto="${i}">Modifier</button></div>`
          + (rows.length ? `<dl>${rows.map(r => `<dt>${esc(r.label)}</dt><dd>${esc(r.value)}</dd>`).join('')}</dl>` : '<p class="help">Aucune réponse.</p>')
          + '</section>';
      }).join('');
    }

    next.addEventListener('click', () => { if (validate(current)) show(current + 1); });
    prev.addEventListener('click', () => show(current - 1));
    form.addEventListener('click', e => {
      const goto = e.target.closest('[data-wizard-goto]');
      if (goto) { show(parseInt(goto.dataset.wizardGoto, 10)); return; }
      const li = e.target.closest('[data-wizard-steps] li');
      if (li) {
        const j = items.indexOf(li);
        // Retour en arrière libre ; en avant seulement jusqu'à l'étape déjà atteinte, étapes validées
        if (j < current || (j <= reached && steps.slice(current, j).every((_, k) => validate(current + k)))) show(j);
      }
    });
    // Entrée dans un champ : étape suivante plutôt qu'envoi du formulaire
    form.addEventListener('keydown', e => {
      if (e.key === 'Enter' && current < last && e.target.matches('input:not([type=submit]):not([type=button])')) {
        e.preventDefault();
        if (validate(current)) show(current + 1);
      }
    });
    form.addEventListener('submit', e => {
      for (let i = 0; i <= last; i++) {
        if (!validate(i)) { e.preventDefault(); return; }
      }
    });
    show(current);
  }

  document.addEventListener('DOMContentLoaded', () => {
    initQuestionnaire();
    initWizard();
    initLogicToggle();
    initOrientation();
    initFilters();
    initBeneficiary();
    initAccess();
    initTicketTable();
    initDrawer();
    initAdmin();
  });
})();
