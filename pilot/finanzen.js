import { createApp, ref, reactive, computed, onMounted } from './assets/vue.esm-browser.prod.js';
import { createPilotApi } from './api.js';

/**
 * Finanzen (Pilot). Lesen/Schreiben über die bestehenden Finanz-Endpunkte
 * (finance_*_api.php, gewinn_api.php, buchungen_*.php) – dieselben Regeln und Rechte
 * wie die klassische Finanzseite. Neu ist nur api/v1/finance.php (Rechte, Buchungsliste).
 */

const LS_TAB = 'ff_fin_tab';
const lsGet = (k, d = null) => { try { const v = localStorage.getItem(k); return v === null ? d : v; } catch (e) { return d; } };
const lsSet = (k, v) => { try { localStorage.setItem(k, v); } catch (e) { /* egal */ } };

const ERRORS = {
  missing_kellner: 'Bitte zuerst eine Person wählen.',
  invalid_range: '„Von“ muss vor „Bis“ liegen.',
  no_open_orders: 'Keine offenen Positionen zum Abrechnen.',
  already_open: 'Diese Kasse ist schon offen.',
  session_not_open: 'Diese Kasse ist nicht mehr offen.',
  bad_params: 'Bitte einen Betrag größer 0 eingeben.',
  confirm_phrase: 'Bestätigungswort falsch – bitte AUFHEBEN eintippen.',
  missing_name: 'Bitte einen Namen eingeben.',
  finance_forbidden: 'Keine Berechtigung für die Finanzverwaltung.',
  bad_bereich: 'Unbekannter Bereich.',
};

createApp({
  setup() {
    const csrfToken = ref('');
    const me = ref({ username: '', label: '', is_admin: false, is_super_admin: false });
    const fest = ref({ id: 0, name: '' });
    const forbidden = ref(false);
    const toast = ref(null);
    const busy = ref(false);
    const loading = reactive({ overview: false, open: false, preview: false, kassen: false, bereich: false });

    const tabs = [
      { id: 'overview', icon: '📊', label: 'Übersicht' },
      { id: 'kellner', icon: '🧑‍🍳', label: 'Kellner abrechnen', badge: () => (tab.value !== 'kellner' ? openCounts.kellner || '' : '') },
      { id: 'dv', icon: '🧾', label: 'Kassa-Schicht', badge: () => (tab.value !== 'dv' ? openCounts.dv || '' : '') },
      { id: 'kassen', icon: '💶', label: 'Kassen' },
      { id: 'buchungen', icon: '📒', label: 'Buchungen' },
      { id: 'bereiche', icon: '🗂', label: 'Bereiche' },
    ];
    const tab = ref(tabs.some(t => t.id === lsGet(LS_TAB)) ? lsGet(LS_TAB) : 'overview');
    const openCounts = reactive({ kellner: 0, dv: 0 });

    // ------------------------------------------------------------------ Helfer
    const eur = (v) => (Number(v) || 0).toLocaleString('de-AT', { style: 'currency', currency: 'EUR' });
    const money = (v) => (Number(v) || 0).toFixed(2).replace('.', ',');
    const num = (s) => { const n = parseFloat(String(s || '').trim().replace(/\s/g, '').replace(',', '.')); return isFinite(n) ? n : 0; };
    const dt = (s) => {
      if (!s || String(s).startsWith('0000')) return '—';
      const d = new Date(String(s).replace(' ', 'T'));
      if (isNaN(d.getTime())) return String(s);
      return d.toLocaleString('de-AT', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
    };
    let toastTimer = null;
    const showToast = (text, icon = '✓', ms = 3500, kind = '') => {
      toast.value = { text, icon, kind };
      clearTimeout(toastTimer);
      toastTimer = setTimeout(() => { toast.value = null; }, ms);
    };
    const fail = (e, fallback) => {
      const msg = (e && (ERRORS[e.code] || (e.message && !/^HTTP-Fehler/.test(e.message) ? e.message : ''))) || fallback;
      showToast(msg, '⚠', 5000, 'warn');
    };

    const getCsrfToken = () => {
      if (csrfToken.value) return csrfToken.value;
      const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
      return m ? decodeURIComponent(m[1]) : '';
    };
    const toLogin = () => { window.location.href = '../login.php?redirect=' + encodeURIComponent(window.location.pathname); };
    const api = createPilotApi({ getCsrfToken, setCsrfToken: (t) => { csrfToken.value = t; }, onUnauthorized: toLogin });
    const get = (url) => api.request('../' + url + (url.includes('?') ? '&' : '?') + '_t=' + Date.now(), { cache: 'no-store' });
    // Bestehende Endpunkte lesen Formularfelder ($_POST)
    const post = (url, fields) => {
      const fd = new FormData();
      Object.entries(fields).forEach(([k, v]) => fd.append(k, v === null || v === undefined ? '' : String(v)));
      fd.append('csrf_token', getCsrfToken());
      return api.request('../' + url, { method: 'POST', body: fd });
    };
    const rangeQuery = (r) => (r.von ? '&von=' + encodeURIComponent(r.von) : '') + (r.bis ? '&bis=' + encodeURIComponent(r.bis) : '');

    // ------------------------------------------------------------------ Übersicht
    const range = reactive({ von: '', bis: '' });
    const ov = ref(null);
    const stock = ref([]);
    const stockLow = computed(() => stock.value.filter(s => s.rest < 10));
    const setToday = () => {
      const d = new Date();
      const day = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
      range.von = day + 'T00:00';
      range.bis = day + 'T23:59';
      if (tab.value === 'overview') loadOverview(); else loadBereichEval();
    };
    const clearRange = () => { range.von = ''; range.bis = ''; loadOverview(); };
    const loadOverview = async () => {
      loading.overview = true;
      try {
        const [o, g] = await Promise.all([
          get('finance_overview_api.php?x=1' + rangeQuery(range)),
          get('gewinn_api.php?x=1' + (range.von ? '&von=' + range.von.slice(0, 10) : '') + (range.bis ? '&bis=' + range.bis.slice(0, 10) : '')),
        ]);
        ov.value = o;
        stock.value = (g.position_stock || []).slice().sort((a, b) => a.rest - b.rest);
      } catch (e) {
        fail(e, 'Übersicht konnte nicht geladen werden');
      } finally {
        loading.overview = false;
      }
    };

    // ------------------------------------------------------------------ Kellner / Kassa-Schicht
    const scope = computed(() => (tab.value === 'dv' ? 'dv' : 'kellner'));
    const openList = ref([]);
    const people = ref([]);
    const history = ref([]);
    const sel = reactive({ login: '', label: '', von: '', bis: '', abgegeben: '', wechsel: '', showRange: false });
    const preview = ref(null);
    const movements = ref([]);
    const mov = reactive({ betrag: '', notiz: '' });

    const loadOpenCounts = async () => {
      try {
        const [k, d] = await Promise.all([
          get('finance_kellner_api.php?action=list_open_summary&scope=kellner'),
          get('finance_kellner_api.php?action=list_open_summary&scope=dv'),
        ]);
        openCounts.kellner = (k.kellner || []).length;
        openCounts.dv = (d.kellner || []).length;
      } catch (e) { /* nur Hinweiszahl */ }
    };
    const loadSettleTab = async () => {
      loading.open = true;
      const s = scope.value;
      try {
        const [o, p, h] = await Promise.all([
          get(`finance_kellner_api.php?action=list_open_summary&scope=${s}`),
          get(`finance_kellner_api.php?action=list_kellner&scope=${s}`),
          get(`finance_kellner_api.php?action=history&scope=${s}`),
        ]);
        if (s !== scope.value) return;
        openList.value = o.kellner || [];
        openCounts[s] = openList.value.length;
        people.value = p.kellner || [];
        history.value = h.history || [];
        if (sel.login) loadPreview();
      } catch (e) {
        fail(e, 'Abrechnungsdaten konnten nicht geladen werden');
      } finally {
        loading.open = false;
      }
    };
    const resetSel = () => {
      Object.assign(sel, { login: '', label: '', von: '', bis: '', abgegeben: '', wechsel: '', showRange: false });
      preview.value = null;
      movements.value = [];
    };
    const selectPerson = (login, label) => {
      Object.assign(sel, { login, label: label || login, von: '', bis: '', abgegeben: '', wechsel: '', showRange: false });
      loadPreview();
    };
    const pickOther = (ev) => {
      const login = ev.target.value;
      const p = people.value.find(x => x.login === login);
      if (login) selectPerson(login, p ? p.label : login);
      ev.target.value = '';
    };
    const loadPreview = async () => {
      if (!sel.login) return;
      loading.preview = true;
      try {
        const [p, m] = await Promise.all([
          post('finance_kellner_api.php', { action: 'preview', scope: scope.value, kellner: sel.login, von: sel.von, bis: sel.bis }),
          get(`finance_kellner_api.php?action=list_movements&kellner=${encodeURIComponent(sel.login)}`),
        ]);
        preview.value = p;
        movements.value = m.movements || [];
      } catch (e) {
        preview.value = null;
        fail(e, 'Vorschau fehlgeschlagen');
      } finally {
        loading.preview = false;
      }
    };
    const settleGiven = computed(() => (String(sel.abgegeben).trim() === '' ? Number(preview.value ? preview.value.umsatz_abgabe : 0) : num(sel.abgegeben)));
    const settleTip = computed(() => Math.round((settleGiven.value - num(sel.wechsel) - Number(preview.value ? preview.value.umsatz_abgabe : 0)) * 100) / 100);
    const breakdownNotes = computed(() => {
      const bd = preview.value && preview.value.breakdown;
      if (!bd) return [];
      const out = [];
      const c = (o) => (o && o.count) || 0;
      if (c(bd.settled)) out.push(`Bereits abgerechnet: ${c(bd.settled)} Pos. · ${eur(bd.settled.sum)}`);
      if (c(bd.open_other_fest)) out.push(`Offen aus anderem Fest: ${c(bd.open_other_fest)} Pos. · ${eur(bd.open_other_fest.sum)} (nicht in dieser Abrechnung)`);
      if (c(bd.paid_other_kellner)) out.push(`Aufgenommen, aber von anderer Person kassiert: ${c(bd.paid_other_kellner)} Pos. · ${eur(bd.paid_other_kellner.sum)}`);
      if (c(bd.excluded_unpaid)) out.push(`Noch unbezahlt (zählt nicht): ${c(bd.excluded_unpaid)} Pos.`);
      if (c(bd.excluded_gratis)) out.push(`Ehrengast/Personal (0 €): ${c(bd.excluded_gratis)} Pos.`);
      if (c(bd.excluded_schreibaus)) out.push(`Schreibaus: ${c(bd.excluded_schreibaus)} Pos.`);
      return out;
    });
    const settle = async () => {
      if (!preview.value || !preview.value.lines.length) return;
      const given = settleGiven.value;
      const tip = settleTip.value;
      const what = tip < -0.004 ? `Fehlbetrag ${eur(-tip)}` : `Trinkgeld ${eur(tip)}`;
      if (!window.confirm(`${sel.label} abrechnen?\n\nErwartet: ${eur(preview.value.umsatz_abgabe)}\nAbgegeben: ${eur(given)}\nWechselgeld zurück: ${eur(num(sel.wechsel))}\n${what}`)) return;
      busy.value = true;
      try {
        const r = await post('finance_kellner_api.php', {
          action: 'settle', scope: scope.value, kellner: sel.login, von: sel.von, bis: sel.bis,
          betrag_abgegeben: money(given), wechselgeld_zurueck: sel.wechsel || '0',
        });
        showToast(`${sel.label} abgerechnet · Trinkgeld ${eur(r.trinkgeld)}`, '✓', 5000);
        resetSel();
        loadSettleTab();
      } catch (e) {
        fail(e, 'Abrechnen fehlgeschlagen');
      } finally {
        busy.value = false;
      }
    };
    const addMovement = async (typ) => {
      if (num(mov.betrag) <= 0) { showToast(ERRORS.bad_params, '⚠', 3500, 'warn'); return; }
      busy.value = true;
      try {
        await post('finance_kellner_api.php', { action: 'movement', kellner: sel.login, typ, betrag: mov.betrag, notiz: mov.notiz });
        showToast(typ === 'entnahme' ? 'Entnahme erfasst' : 'Zuzahlung erfasst');
        mov.betrag = '';
        mov.notiz = '';
        loadPreview();
        loadSettleTab();
      } catch (e) {
        fail(e, 'Bewegung konnte nicht gespeichert werden');
      } finally {
        busy.value = false;
      }
    };
    const askUndo = (what) => {
      const phrase = window.prompt(`${what} aufheben?\nPositionen werden wieder als „offen“ geführt.\n\nZum Bestätigen AUFHEBEN eintippen:`);
      if (phrase === null) return null;
      const reason = window.prompt('Grund (optional):') || '';
      return { phrase, reason };
    };
    const unsettle = async (h) => {
      const c = askUndo(`Abrechnung #${h.id} (${h.kellner_label})`);
      if (!c) return;
      try {
        await post('finance_kellner_api.php', { action: 'unsettle', settlement_id: h.id, confirm_phrase: c.phrase, reason: c.reason });
        showToast(`Abrechnung #${h.id} aufgehoben`);
        loadSettleTab();
      } catch (e) {
        fail(e, 'Aufheben fehlgeschlagen');
      }
    };

    // ------------------------------------------------------------------ Kassen
    const kassen = ref({ bereiche: [], open_sessions: [], recent_closed: [] });
    const allBereiche = ref([]);
    const kasseInputs = reactive({});
    const kasseInput = (id) => {
      if (!kasseInputs[id]) kasseInputs[id] = { betrag: '', notiz: '', closing: '', opening: '' };
      return kasseInputs[id];
    };
    const newBereich = reactive({ name: '', kontrolle: false });
    const kasseHist = reactive({ von: '', bis: '', rows: [] });
    const closedBereiche = computed(() => kassen.value.bereiche.filter(b => !b.session_id));
    const kasseRevenue = (os) => {
      const s = os.session;
      const closing = num(kasseInput(s.session_id).closing);
      return Math.round((closing - Number(s.opening_amount || 0) + Number(os.entnahmen || 0) - Number(os.zuzahlungen || 0)) * 100) / 100;
    };
    const loadBereicheList = async () => {
      try {
        const d = await get('finance_kassen_api.php?action=list_bereiche');
        allBereiche.value = d.bereiche || [];
      } catch (e) { /* Liste optional */ }
    };
    const loadKassen = async () => {
      loading.kassen = true;
      try {
        const d = await get('finance_kassen_api.php?action=status');
        kassen.value = { bereiche: d.bereiche || [], open_sessions: d.open_sessions || [], recent_closed: d.recent_closed || [] };
        await Promise.all([loadBereicheList(), loadKasseHistory()]);
      } catch (e) {
        fail(e, 'Kassen konnten nicht geladen werden');
      } finally {
        loading.kassen = false;
      }
    };
    const loadKasseHistory = async () => {
      try {
        const d = await get('finance_kassen_api.php?action=list_closed&limit=200' + rangeQuery(kasseHist));
        kasseHist.rows = d.closed_sessions || [];
      } catch (e) {
        fail(e, 'Kassen-Historie konnte nicht geladen werden');
      }
    };
    const kasseCsv = (mode) => '../finance_kassen_export.php?mode=' + mode + rangeQuery(kasseHist);
    const kasseOpen = async (b) => {
      try {
        await post('finance_kassen_api.php', { action: 'open', bereich_id: b.id, opening_amount: kasseInput('b' + b.id).opening || '0' });
        showToast(`Kasse ${b.name} geöffnet`);
        kasseInput('b' + b.id).opening = '';
        loadKassen();
      } catch (e) { fail(e, 'Kasse konnte nicht geöffnet werden'); }
    };
    const kasseMovement = async (sid, typ) => {
      const inp = kasseInput(sid);
      if (num(inp.betrag) <= 0) { showToast(ERRORS.bad_params, '⚠', 3500, 'warn'); return; }
      try {
        await post('finance_kassen_api.php', { action: 'movement', session_id: sid, typ, betrag: inp.betrag, notiz: inp.notiz });
        inp.betrag = '';
        inp.notiz = '';
        showToast(typ === 'entnahme' ? 'Entnahme erfasst' : 'Zuzahlung erfasst');
        loadKassen();
      } catch (e) { fail(e, 'Bewegung konnte nicht gespeichert werden'); }
    };
    const kasseClose = async (os) => {
      const s = os.session;
      const inp = kasseInput(s.session_id);
      if (String(inp.closing).trim() === '') { showToast('Bitte die gezählte Tageslosung eintragen.', '⚠', 3500, 'warn'); return; }
      if (!window.confirm(`Kasse ${s.name} abschließen?\nTageslosung ${eur(num(inp.closing))} → Umsatz ${eur(kasseRevenue(os))}`)) return;
      try {
        const r = await post('finance_kassen_api.php', { action: 'close', session_id: s.session_id, closing_amount: inp.closing });
        showToast(`${s.name} abgeschlossen · Umsatz ${eur(r.revenue_amount)}`, '✓', 5000);
        inp.closing = '';
        loadKassen();
      } catch (e) { fail(e, 'Abschluss fehlgeschlagen'); }
    };
    const kasseReopen = async (s) => {
      const c = askUndo(`Kassenabschluss ${s.bereich_name} (${dt(s.closed_at)})`);
      if (!c) return;
      try {
        await post('finance_kassen_api.php', { action: 'reopen', session_id: s.id, confirm_phrase: c.phrase, reason: c.reason });
        showToast('Kassenabschluss aufgehoben');
        loadKassen();
      } catch (e) { fail(e, 'Aufheben fehlgeschlagen'); }
    };
    const saveBereich = async (b = null, patch = {}) => {
      const fields = b
        ? { action: 'save_bereich', id: b.id, name: b.name, is_active: b.is_active, kontrolle_only: b.kontrolle_only, ...patch }
        : { action: 'save_bereich', name: newBereich.name.trim(), is_active: 1, kontrolle_only: newBereich.kontrolle ? 1 : 0 };
      if (!b && !fields.name) { showToast(ERRORS.missing_name, '⚠', 3500, 'warn'); return; }
      try {
        await post('finance_kassen_api.php', fields);
        if (!b) { newBereich.name = ''; newBereich.kontrolle = false; }
        showToast('Bereich gespeichert');
        loadKassen();
      } catch (e) { fail(e, 'Bereich konnte nicht gespeichert werden'); }
    };
    const deleteBereich = async (b) => {
      if (!window.confirm(`Bereich „${b.name}“ löschen?`)) return;
      try {
        await post('finance_kassen_api.php', { action: 'delete_bereich', id: b.id });
        showToast('Bereich gelöscht');
        loadKassen();
      } catch (e) { fail(e, 'Bereich kann nicht gelöscht werden (noch in Verwendung?)'); }
    };

    // ------------------------------------------------------------------ Buchungen
    const today = () => new Date().toISOString().slice(0, 10);
    const emptyBooking = () => ({ id: 0, typ: 'ausgabe', bezeichnung: '', betrag: '', datum: today(), bereich_id: '', kategorie: '', notiz: '' });
    const bk = reactive(emptyBooking());
    const bookings = ref([]);
    const bookingSums = computed(() => bookings.value.reduce((a, b) => {
      if (b.typ === 'einnahme') a.ein += b.betrag; else a.aus += b.betrag;
      return a;
    }, { ein: 0, aus: 0 }));
    const loadBookings = async () => {
      try {
        const [d] = await Promise.all([get('api/v1/finance.php?action=bookings'), loadBereicheList()]);
        bookings.value = d.bookings || [];
      } catch (e) { fail(e, 'Buchungen konnten nicht geladen werden'); }
    };
    const resetBooking = () => Object.assign(bk, emptyBooking());
    const editBooking = (b) => {
      Object.assign(bk, { id: b.id, typ: b.typ, bezeichnung: b.bezeichnung, betrag: money(b.betrag), datum: b.datum || '', bereich_id: b.bereich_id ? String(b.bereich_id) : '', kategorie: b.kategorie, notiz: b.notiz });
      window.scrollTo({ top: 0, behavior: 'smooth' });
    };
    const saveBooking = async () => {
      if (!bk.bezeichnung.trim() || num(bk.betrag) <= 0) { showToast('Bitte Beschreibung und Betrag eingeben.', '⚠', 3500, 'warn'); return; }
      busy.value = true;
      try {
        await post('buchungen_save.php', {
          id: bk.id || '', typ: bk.typ, bezeichnung: bk.bezeichnung.trim(), betrag: bk.betrag,
          datum: bk.datum, bereich_id: bk.bereich_id, kategorie: bk.kategorie, notiz: bk.notiz,
        });
        showToast(bk.id ? 'Buchung geändert' : 'Buchung erfasst');
        resetBooking();
        loadBookings();
      } catch (e) {
        fail(e, 'Buchung konnte nicht gespeichert werden');
      } finally {
        busy.value = false;
      }
    };
    const deleteBooking = async (b) => {
      if (!window.confirm(`Buchung „${b.bezeichnung}“ (${eur(b.betrag)}) löschen?`)) return;
      try {
        await post('buchungen_delete.php', { id: b.id });
        showToast('Buchung gelöscht');
        if (bk.id === b.id) resetBooking();
        loadBookings();
      } catch (e) { fail(e, 'Löschen fehlgeschlagen'); }
    };

    // ------------------------------------------------------------------ Bereiche
    const brSel = ref('-1');
    const brRows = ref([]);
    const brKd = ref(null);
    const printMap = ref({ print_targets: [], print_targets_kellner_direkt_fixed: [], bereiche: [] });
    const loadBereichEval = async () => {
      loading.bereich = true;
      try {
        const d = await get(`finance_bereich_api.php?action=evaluate&bereich_id=${encodeURIComponent(brSel.value)}` + rangeQuery(range));
        const rows = [];
        brKd.value = null;
        if (d.metrics) {
          const id = Number(brSel.value);
          rows.push({ label: d.name, m: d.metrics, showVerkauf: id === -2 || id === 0 });
          if (d.kellner_direkt_breakdown) brKd.value = d.kellner_direkt_breakdown;
        } else {
          (d.bereiche || []).forEach(r => rows.push({ label: r.name, m: r, showVerkauf: false }));
          if (d.kellner_direktverkauf) rows.push({ label: 'Kellner / Direktverkauf', m: d.kellner_direktverkauf, showVerkauf: true });
          if (d.unzugeordnet && Math.abs(Number(d.unzugeordnet.umsatz_gesamt || 0)) > 0.004) rows.push({ label: 'Unzugeordnet (sonstig)', m: d.unzugeordnet, showVerkauf: true });
          if (d.gesamt) rows.push({ label: 'Gesamt (Fest)', m: d.gesamt, showVerkauf: true, total: true });
        }
        brRows.value = rows;
      } catch (e) {
        fail(e, 'Auswertung fehlgeschlagen');
      } finally {
        loading.bereich = false;
      }
    };
    const loadPrintMap = async () => {
      try {
        printMap.value = await get('finance_bereich_api.php?action=list_print_targets');
      } catch (e) { fail(e, 'Druckziele konnten nicht geladen werden'); }
    };
    const savePrintMap = async (pt, bid) => {
      try {
        await post('finance_bereich_api.php', { action: 'save_print_mapping', print_target: pt.print_target, finance_bereich_id: bid });
        showToast(`${pt.name} zugeordnet`);
        loadPrintMap();
      } catch (e) { fail(e, 'Zuordnung fehlgeschlagen'); loadPrintMap(); }
    };

    // ------------------------------------------------------------------ Navigation
    const loadTab = () => {
      if (tab.value === 'overview') loadOverview();
      else if (tab.value === 'kellner' || tab.value === 'dv') loadSettleTab();
      else if (tab.value === 'kassen') loadKassen();
      else if (tab.value === 'buchungen') loadBookings();
      else if (tab.value === 'bereiche') { loadBereicheList(); loadPrintMap(); loadBereichEval(); }
    };
    const setTab = (id) => {
      if (tab.value !== id && (id === 'kellner' || id === 'dv')) resetSel();
      tab.value = id;
      lsSet(LS_TAB, id);
      window.scrollTo(0, 0);
      loadTab();
    };
    const reloadTab = () => { loadTab(); loadOpenCounts(); };

    onMounted(async () => {
      try {
        const a = await api.request(`../api/v1/auth.php?_t=${Date.now()}`, { cache: 'no-store' });
        csrfToken.value = a.csrf_token || getCsrfToken();
        if (!a.logged_in) { toLogin(); return; }
        const d = await get('api/v1/finance.php?action=me');
        me.value = d.user;
        fest.value = d.fest;
      } catch (e) {
        if (e.status === 403) { forbidden.value = true; return; }
        fail(e, 'Server nicht erreichbar');
      }
      loadTab();
      loadOpenCounts();
    });

    return {
      me, fest, forbidden, toast, busy, loading, tabs, tab, setTab, reloadTab,
      eur, money, dt,
      range, ov, stock, stockLow, setToday, clearRange, loadOverview,
      openList, people, history, sel, preview, movements, mov, selectPerson, pickOther, loadPreview,
      settleGiven, settleTip, breakdownNotes, settle, addMovement, unsettle,
      kassen, allBereiche, kasseInput, newBereich, kasseHist, closedBereiche, kasseRevenue,
      loadKasseHistory, kasseCsv, kasseOpen, kasseMovement, kasseClose, kasseReopen, saveBereich, deleteBereich,
      bk, bookings, bookingSums, resetBooking, editBooking, saveBooking, deleteBooking,
      brSel, brRows, brKd, printMap, loadBereichEval, savePrintMap,
    };
  },
}).mount('#fin');
