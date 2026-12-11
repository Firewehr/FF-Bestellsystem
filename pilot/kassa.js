import { createApp, ref, reactive, computed, watch, onMounted, onBeforeUnmount, nextTick } from './assets/vue.esm-browser.prod.js';
import { createPilotApi } from './api.js';
import { useCashCalc, CashCalcPanel } from './cash_calc.js?v=20261211_1';

/**
 * Kassa / Direktverkauf (Pilot).
 * Warenkorb lokal im Browser (bleibt bei Neuladen erhalten), beim Bezahlen ein Aufruf
 * an api/v1/direct_sale.php: Bon-Nummer, alle Zeilen bezahlt, Abholbon.
 */

const LS_CART = 'ff_kassa_cart_v1';
const LS_PRINT = 'ff_kassa_print_mode';
const LS_TYPE = 'ff_kassa_type';

const lsGet = (k, d = null) => { try { const v = localStorage.getItem(k); return v === null ? d : v; } catch (e) { return d; } };
const lsSet = (k, v) => { try { if (v === null) localStorage.removeItem(k); else localStorage.setItem(k, v); } catch (e) { /* privat/gesperrt */ } };

createApp({
  setup() {
    const isOnline = ref(navigator.onLine);
    const csrfToken = ref('');
    const user = ref({ username: '', label: '', is_admin: false });
    const fest = ref({ id: 0, name: '', payment_mode: 'after' });
    const printer = ref({ saved: null, resolved: 0, auto_label: '', targets: [] });
    const printMode = ref(['thermo', 'pdf', 'none'].includes(lsGet(LS_PRINT)) ? lsGet(LS_PRINT) : 'thermo');
    const loadError = ref('');
    const toast = ref(null);

    const types = ref([]);
    const subcategories = ref([]);
    const items = ref([]);
    const isMenuLoading = ref(false);
    const activeType = ref(Number(lsGet(LS_TYPE, '2')) || 2);
    const activeSub = ref(null);
    const tilesEl = ref(null);

    const cart = ref([]);
    const sideOpen = ref(false);
    const isSubmitting = ref(false);
    const pendingKey = ref(null); // Idempotenz: gleicher Schlüssel für Wiederholung desselben Bons
    const lastResult = ref(null);
    const showResult = ref(false);

    const showHistory = ref(false);
    const historyLoading = ref(false);
    const history = ref({ bons: [], all_users: false });
    const showSettings = ref(false);

    const canFullscreen = !!document.documentElement.requestFullscreen
      && !window.matchMedia('(display-mode: standalone)').matches;
    const isFullscreen = ref(!!document.fullscreenElement);

    // ---------------------------------------------------------------------
    // Helfer
    // ---------------------------------------------------------------------
    const vibrate = (p = 20) => { try { navigator.vibrate && navigator.vibrate(p); } catch (e) { /* egal */ } };
    const formatPrice = (v) => (Number(v) || 0).toLocaleString('de-AT', { style: 'currency', currency: 'EUR' });
    const round2 = (v) => Math.round((Number(v) || 0) * 100) / 100;
    let toastTimer = null;
    const showToast = (text, icon = '✓', ms = 3000, kind = '') => {
      toast.value = { text, icon, kind };
      clearTimeout(toastTimer);
      toastTimer = setTimeout(() => { toast.value = null; }, ms);
    };
    const newKey = () => (crypto && crypto.randomUUID
      ? crypto.randomUUID()
      : `kassa-${Date.now()}-${Math.random().toString(36).slice(2, 14)}`);

    const getCsrfToken = () => {
      if (csrfToken.value) return csrfToken.value;
      const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
      return m ? decodeURIComponent(m[1]) : '';
    };
    const toLogin = () => {
      window.location.href = '../login.php?redirect=' + encodeURIComponent(window.location.pathname + window.location.search);
    };
    const api = createPilotApi({
      getCsrfToken,
      setCsrfToken: (t) => { csrfToken.value = t; },
      onUnauthorized: toLogin,
    });

    // ---------------------------------------------------------------------
    // Laden
    // ---------------------------------------------------------------------
    const loadAuth = async () => {
      const data = await api.request(`../api/v1/auth.php?_t=${Date.now()}`, { cache: 'no-store' });
      csrfToken.value = data.csrf_token || getCsrfToken();
      if (!data.logged_in) { toLogin(); return false; }
      return true;
    };
    const loadConfig = async () => {
      try {
        const data = await api.request('../api/v1/direct_sale.php?action=config', { cache: 'no-store' });
        user.value = data.user;
        fest.value = data.fest;
        printer.value = data.printer;
      } catch (e) {
        if (e.status === 403) {
          loadError.value = 'Dein Benutzer darf den Direktverkauf nicht verwenden. Ein Admin kann das unter Personal → Benutzer („Direktverkauf“) freischalten.';
        } else {
          showToast('Kassa-Einstellungen konnten nicht geladen werden', '⚠', 4000, 'warn');
        }
      }
    };
    const loadMenu = async () => {
      isMenuLoading.value = true;
      try {
        const data = await api.request(`../api/v1/menu.php?_t=${Date.now()}`, { cache: 'no-store' });
        types.value = data.types || [];
        subcategories.value = data.subcategories || [];
        items.value = data.items || [];
        if (!types.value.some(t => t.id === activeType.value) && types.value.length) activeType.value = types.value[0].id;
        refreshCartItems();
      } catch (e) {
        if (!items.value.length) showToast('Speisekarte konnte nicht geladen werden', '⚠', 4000, 'warn');
      } finally {
        isMenuLoading.value = false;
      }
    };

    // ---------------------------------------------------------------------
    // Artikel
    // ---------------------------------------------------------------------
    const itemById = (id) => items.value.find(i => i.id === Number(id));
    const typeItems = computed(() => items.value.filter(i => i.type === activeType.value));
    const visibleSubs = computed(() => {
      const used = new Set(typeItems.value.map(i => i.subcategory_id));
      const subs = subcategories.value.filter(s => s.type === activeType.value && used.has(s.id));
      if (typeItems.value.some(i => !i.subcategory_id)) subs.push({ id: 0, name: 'Sonstiges', type: activeType.value });
      return subs;
    });
    const visibleItems = computed(() => (activeSub.value === null
      ? typeItems.value
      : typeItems.value.filter(i => (i.subcategory_id || 0) === activeSub.value)));
    const selectType = (id) => {
      activeType.value = id;
      activeSub.value = null;
      lsSet(LS_TYPE, String(id));
      nextTick(() => { if (tilesEl.value) tilesEl.value.scrollTop = 0; });
    };
    // „⋯“ an jeder Kachel: Menge, Notiz, Beilagen, Zutaten, verknüpfte Artikel
    const hasOptions = () => true;
    const qtyInCart = (id) => cart.value.filter(l => l.item.id === id).reduce((a, l) => a + l.qty, 0);

    // ---------------------------------------------------------------------
    // Bon (Warenkorb)
    // ---------------------------------------------------------------------
    const beilagenSurcharge = (item, names) => (item.beilagen || [])
      .filter(b => names.includes(b.name))
      .reduce((a, b) => a + (Number(b.price) || 0), 0);
    const defaultRecipe = (item) => (item.recipe_components || [])
      .filter(c => c.optional_enabled && c.default_selected).map(c => c.bestandteil_id);
    const sameIds = (a, b) => JSON.stringify([...a].sort((x, y) => x - y)) === JSON.stringify([...b].sort((x, y) => x - y));
    const lineKey = (itemId, beilagen, note, recipe, linkedParentId) =>
      `${itemId}|${[...beilagen].sort().join(',')}|${note}|${recipe ? [...recipe].sort((a, b) => a - b).join(',') : '-'}|${linkedParentId || 0}`;

    const recipeDiffText = (item, recipe) => {
      if (!recipe) return [];
      const out = [];
      (item.recipe_components || []).forEach((c) => {
        if (!c.optional_enabled) return;
        const sel = recipe.includes(c.bestandteil_id);
        if (sel && !c.default_selected) out.push('extra ' + c.name);
        if (!sel && c.default_selected) out.push('ohne ' + c.name);
      });
      return out;
    };
    const lineNote = (line) => [...line.beilagen, ...recipeDiffText(line.item, line.recipe), line.note].filter(Boolean).join(', ');

    const addToCart = (item, qty = 1, { beilagen = [], note = '', recipe = null, linkedParentId = null } = {}) => {
      // Rezeptur = Standard → wie „nichts gewählt“ (gleiche Zeile wie einfacher Tipp)
      const rec = recipe && !sameIds(recipe, defaultRecipe(item)) ? recipe : null;
      const key = lineKey(item.id, beilagen, note.trim(), rec, linkedParentId);
      const existing = cart.value.find(l => l.key === key);
      if (existing) {
        existing.qty = Math.min(50, existing.qty + qty);
      } else {
        cart.value.push({
          key,
          item,
          qty: Math.min(50, qty),
          beilagen: [...beilagen],
          note: note.trim(),
          recipe: rec,
          linkedParentId,
          unitPrice: round2((Number(item.price) || 0) + beilagenSurcharge(item, beilagen)),
        });
      }
    };
    const restLeft = (item) => (item.is_limited && item.rest !== null ? item.rest - qtyInCart(item.id) : Infinity);
    const canIncrease = (line) => restLeft(line.item) > 0 && line.qty < 50;

    const tapItem = (item) => {
      if (showResult.value) closeResult();
      if (item.is_locked) { showToast(item.lock_reason || `${item.name} ist gesperrt`, '⚠', 3000, 'warn'); return; }
      if (item.is_sold_out || restLeft(item) <= 0) { showToast(`${item.name}: nichts mehr verfügbar`, '⚠', 3000, 'warn'); return; }
      if (item.linked_articles && item.linked_articles.length) { openOptions(item); return; }
      addToCart(item, 1);
      vibrate(15);
    };

    const parentCount = (parentId) => cart.value.filter(l => l.item.id === parentId && !l.linkedParentId).reduce((a, l) => a + l.qty, 0);
    const clampLinked = () => {
      // Verknüpfte Artikel (z. B. Pfand) nie häufiger als ihr Hauptartikel
      const byParent = {};
      cart.value.forEach((l) => { if (l.linkedParentId) (byParent[l.linkedParentId] = byParent[l.linkedParentId] || []).push(l); });
      Object.keys(byParent).forEach((pid) => {
        const max = parentCount(Number(pid));
        const perChild = {};
        byParent[pid].forEach((l) => {
          const used = perChild[l.item.id] || 0;
          l.qty = Math.max(0, Math.min(l.qty, max - used));
          perChild[l.item.id] = used + l.qty;
        });
      });
      cart.value = cart.value.filter(l => l.qty > 0);
    };
    const changeQty = (line, delta) => {
      if (delta > 0 && !canIncrease(line)) return;
      line.qty += delta;
      if (line.qty <= 0) cart.value = cart.value.filter(l => l !== line);
      clampLinked();
      vibrate(10);
    };
    const clearCart = () => {
      if (cart.value.length > 2 && !window.confirm('Bon wirklich leeren?')) return;
      cart.value = [];
    };
    const refreshCartItems = () => {
      // Nach dem Neuladen der Karte: Artikelobjekte (Bestand, Sperre) aktualisieren, Preise bleiben wie getippt
      cart.value.forEach((l) => { const fresh = itemById(l.item.id); if (fresh) l.item = fresh; });
    };

    // #kassa ist das Einhänge-Element: eigene :class-Bindungen wertet Vue dort nicht aus
    watch(sideOpen, (open) => {
      const root = document.getElementById('kassa');
      if (root) root.classList.toggle('side-open', open);
      window.scrollTo(0, 0);
    });

    const cartCount = computed(() => cart.value.reduce((a, l) => a + l.qty, 0));
    const cartTotal = computed(() => round2(cart.value.reduce((a, l) => a + l.qty * l.unitPrice, 0)));

    // Bon im Browser sichern: Neuladen/Absturz verliert nichts
    watch(cart, (v) => {
      pendingKey.value = null; // geänderter Bon = neue Anfrage
      lsSet(LS_CART, v.length ? JSON.stringify(v.map(l => ({
        id: l.item.id, qty: l.qty, beilagen: l.beilagen, note: l.note, recipe: l.recipe, linkedParentId: l.linkedParentId, unitPrice: l.unitPrice,
      }))) : null);
    }, { deep: true });
    const restoreCart = () => {
      try {
        const raw = JSON.parse(lsGet(LS_CART, '[]') || '[]');
        raw.forEach((r) => {
          const it = itemById(r.id);
          if (it) addToCart(it, r.qty, { beilagen: r.beilagen || [], note: r.note || '', recipe: r.recipe, linkedParentId: r.linkedParentId || null });
        });
        if (cart.value.length) showToast('Offener Bon wiederhergestellt', '↺');
      } catch (e) { lsSet(LS_CART, null); }
    };

    // ---------------------------------------------------------------------
    // Abrechnen
    // ---------------------------------------------------------------------
    const cashCalc = useCashCalc({ ref, computed, watch, reactive }, cartTotal, vibrate);
    watch(cartTotal, (t) => {
      // Neuer Betrag: Zahlbetrag folgt; schon gezählte Scheine bleiben stehen
      cashCalc.calcWishRaw = t > 0 ? t.toFixed(2).replace('.', ',') : '0,00';
    });

    const canPay = computed(() => cart.value.length > 0 && !isSubmitting.value && isOnline.value
      && !cashCalc.isWishTooLow && !cashCalc.isGivenTooLow);
    const payButtonText = computed(() => {
      if (isSubmitting.value) return '⏳ Wird verbucht …';
      if (!cart.value.length) return 'Bon ist leer';
      if (!isOnline.value) return 'Offline – kassieren nicht möglich';
      if (cashCalc.isGivenTooLow) return `Noch ${formatPrice(cashCalc.missingAmount)} fehlen`;
      const wish = cashCalc.calcWish || cartTotal.value;
      const tip = cashCalc.calcTip;
      const change = cashCalc.calcChange;
      if (change > 0) return `✓ Bezahlt · Rückgeld ${formatPrice(change)}${tip > 0 ? ` (Trinkgeld ${formatPrice(tip)})` : ''}`;
      if (tip > 0) return `✓ Bezahlt (${formatPrice(wish)}) · Trinkgeld ${formatPrice(tip)}`;
      return `✓ Passend bezahlt (${formatPrice(cartTotal.value)})`;
    });

    const printSummary = computed(() => {
      if (printMode.value === 'pdf') return 'PDF-Bon';
      if (printMode.value === 'none') return 'kein Abholbon';
      const t = printer.value.targets.find(x => x.id === (printer.value.saved ?? printer.value.resolved));
      return t ? t.name : 'Bondrucker';
    });

    const openPdf = (bonId) => {
      window.open('../direktverkauf_abholbon.php?bon_id=' + encodeURIComponent(bonId), '_blank', 'width=400,height=640');
    };

    const checkout = async () => {
      if (!canPay.value) return;
      isSubmitting.value = true;
      if (!pendingKey.value) pendingKey.value = newKey();
      const snapshot = {
        wish: cashCalc.calcWish || cartTotal.value,
        given: cashCalc.cashGivenMode === 'exact' ? 0 : cashCalc.calcGiven,
        change: cashCalc.calcChange,
        tip: cashCalc.calcTip,
        total: cartTotal.value,
      };
      // Bei PDF-Modus das Fenster gleich beim Tipp öffnen (sonst blockiert der Popup-Blocker)
      const pdfWin = printMode.value === 'pdf' ? window.open('', '_blank', 'width=400,height=640') : null;
      try {
        const data = await api.request('../api/v1/direct_sale.php', {
          method: 'POST',
          timeout: 20000,
          body: {
            action: 'checkout',
            idempotency_key: pendingKey.value,
            print: printMode.value,
            print_target: printer.value.saved || 0,
            items: cart.value.map(l => ({
              position_id: l.item.id,
              quantity: l.qty,
              beilagen: l.beilagen,
              zusatzinfo: l.note,
              ...(l.recipe ? { recipe_components: l.recipe } : {}),
              ...(l.linkedParentId ? { linked_parent_id: l.linkedParentId } : {}),
            })),
          },
        });
        const pr = data.print || {};
        let printText = '';
        let printClass = 'ok';
        let printFailed = false;
        if (printMode.value === 'thermo') {
          if (pr.ok) {
            const t = printer.value.targets.find(x => x.id === pr.print_target);
            printText = `Abholbon an ${t ? t.name : 'Drucker ' + pr.print_target} geschickt`;
          } else if (pr.error === 'keine_daten') {
            printText = 'Kein Abholbon nötig (nur Kassa-Artikel)';
            printClass = 'muted';
          } else {
            printText = 'Abholbon konnte nicht gedruckt werden – bitte als PDF öffnen';
            printClass = 'warn';
            printFailed = true;
          }
        } else if (printMode.value === 'pdf') {
          if (pdfWin && !pdfWin.closed) pdfWin.location.href = pr.pdf_url || ('../direktverkauf_abholbon.php?bon_id=' + encodeURIComponent(data.bon_id));
          else openPdf(data.bon_id);
          printText = 'Bon als PDF geöffnet';
        } else {
          printText = 'Ohne Abholbon';
          printClass = 'muted';
        }
        const serverTotal = round2(data.total);
        if (Math.abs(serverTotal - snapshot.total) > 0.004) {
          printText += ` · Achtung: gebucht wurden ${formatPrice(serverTotal)} (Preis geändert?)`;
          printClass = 'warn';
        }
        lastResult.value = { bon_id: data.bon_id, ...snapshot, total: serverTotal, printText, printClass, printFailed };
        showResult.value = true;
        cart.value = [];
        pendingKey.value = null;
        cashCalc.reset(0);
        sideOpen.value = false;
        vibrate([60, 60, 120]);
        loadMenu();
      } catch (e) {
        if (pdfWin && !pdfWin.closed) pdfWin.close();
        // Ohne HTTP-Status (Netz weg, Zeitüberschreitung) ist unklar, ob gebucht wurde → gleichen Schlüssel behalten
        const offline = !navigator.onLine || !e.status;
        showToast(offline
          ? 'Keine Antwort vom Server. Bon ist noch offen – nochmal „Bezahlt“ tippen (wird nicht doppelt gebucht).'
          : (e.message || 'Bon konnte nicht verbucht werden'), '⚠', 6000, 'warn');
        if (!offline && e.code !== 'in_progress') pendingKey.value = null;
        if (e.code === 'max_cap' || e.code === 'item_locked') loadMenu();
      } finally {
        isSubmitting.value = false;
      }
    };
    const closeResult = () => { showResult.value = false; };

    // ---------------------------------------------------------------------
    // Optionen-Dialog
    // ---------------------------------------------------------------------
    const optItem = ref(null);
    const optQty = ref(1);
    const optBeilagen = ref([]);
    const optNote = ref('');
    const optRecipe = ref([]);
    const optLinked = ref([]);
    const openOptions = (item) => {
      if (showResult.value) closeResult();
      optItem.value = item;
      optQty.value = 1;
      optBeilagen.value = [];
      optNote.value = '';
      optRecipe.value = defaultRecipe(item);
      optLinked.value = [];
    };
    const optRecipeParts = computed(() => {
      const rc = (optItem.value && optItem.value.recipe_components) || [];
      return {
        fixed: rc.filter(c => !c.optional_enabled),
        standard: rc.filter(c => c.optional_enabled && c.default_selected),
        extra: rc.filter(c => c.optional_enabled && !c.default_selected),
      };
    });
    const optRecipeDiff = computed(() => (optItem.value ? recipeDiffText(optItem.value, optRecipe.value) : []));
    const optUnitPrice = computed(() => (optItem.value ? round2((Number(optItem.value.price) || 0) + beilagenSurcharge(optItem.value, optBeilagen.value)) : 0));
    const optLinkedTotal = computed(() => (optItem.value ? (optItem.value.linked_articles || [])
      .filter(l => optLinked.value.includes(Number(l.position_id)))
      .reduce((a, l) => a + (Number(l.price) || 0) * optQty.value, 0) : 0));
    const optMaxQty = computed(() => (optItem.value ? Math.max(1, Math.min(50, restLeft(optItem.value))) : 50));
    const toggleIn = (arrRef, v) => {
      const i = arrRef.value.indexOf(v);
      if (i >= 0) arrRef.value.splice(i, 1); else arrRef.value.push(v);
      vibrate(10);
    };
    const toggleOptBeilage = (name) => toggleIn(optBeilagen, name);
    const toggleOptRecipe = (id) => toggleIn(optRecipe, id);
    const toggleOptLinked = (id) => toggleIn(optLinked, Number(id));
    const confirmOptions = () => {
      const item = optItem.value;
      if (!item) return;
      addToCart(item, optQty.value, { beilagen: optBeilagen.value, note: optNote.value, recipe: optRecipe.value });
      (item.linked_articles || []).forEach((l) => {
        if (!optLinked.value.includes(Number(l.position_id))) return;
        const child = itemById(l.position_id);
        if (!child || child.is_locked || child.is_sold_out) return;
        addToCart(child, optQty.value, { linkedParentId: item.id });
      });
      optItem.value = null;
      vibrate(20);
    };

    // ---------------------------------------------------------------------
    // Historie, Nachdruck, Storno
    // ---------------------------------------------------------------------
    const loadHistory = async () => {
      historyLoading.value = true;
      try {
        const data = await api.request(`../api/v1/direct_sale.php?action=history&_t=${Date.now()}`, { cache: 'no-store' });
        history.value = { bons: data.bons || [], all_users: !!data.all_users };
      } catch (e) {
        showToast(e.message || 'Historie konnte nicht geladen werden', '⚠', 4000, 'warn');
      } finally {
        historyLoading.value = false;
      }
    };
    const openHistory = () => { showHistory.value = true; loadHistory(); };
    const reprint = async (bonId) => {
      try {
        const data = await api.request('../api/v1/direct_sale.php', {
          method: 'POST',
          body: { action: 'print', bon_id: bonId, print_target: printer.value.saved || 0 },
        });
        const t = printer.value.targets.find(x => x.id === data.print.print_target);
        showToast(`Abholbon #${bonId} an ${t ? t.name : 'Drucker'} geschickt`, '🖨');
      } catch (e) {
        showToast(e.message || 'Nachdruck fehlgeschlagen', '⚠', 5000, 'warn');
      }
    };
    const stornoRows = async (bon, rowids, what) => {
      if (!rowids.length) return;
      if (!window.confirm(`Wirklich ${what} von Bon #${bon.bon_id} stornieren? Das Geld muss zurückgegeben werden.`)) return;
      try {
        const data = await api.request('../api/v1/order_actions.php', {
          method: 'POST',
          body: { action: 'storno', rowids },
        });
        showToast(data.message || 'Storniert', '✓');
        loadHistory();
        loadMenu();
      } catch (e) {
        showToast(e.message || 'Storno fehlgeschlagen', '⚠', 5000, 'warn');
      }
    };

    // ---------------------------------------------------------------------
    // Einstellungen
    // ---------------------------------------------------------------------
    const setPrintMode = (m) => { printMode.value = m; lsSet(LS_PRINT, m); };
    const savePrinter = async (val) => {
      try {
        const data = await api.request('../api/v1/direct_sale.php', {
          method: 'POST',
          body: { action: 'save_printer', print_target: val === '' ? null : Number(val) },
        });
        printer.value = data.printer;
        showToast('Drucker gespeichert', '🖨');
      } catch (e) {
        showToast(e.message || 'Drucker konnte nicht gespeichert werden', '⚠', 4000, 'warn');
      }
    };
    const toggleFullscreen = async () => {
      try {
        if (document.fullscreenElement) await document.exitFullscreen();
        else await document.documentElement.requestFullscreen({ navigationUI: 'hide' });
      } catch (e) { showToast('Vollbild wird nicht unterstützt', '⚠'); }
    };

    // ---------------------------------------------------------------------
    // Start
    // ---------------------------------------------------------------------
    let menuTimer = null;
    const onOnline = () => { isOnline.value = true; loadMenu(); };
    const onOffline = () => { isOnline.value = false; };
    const onFs = () => { isFullscreen.value = !!document.fullscreenElement; };
    onMounted(async () => {
      window.addEventListener('online', onOnline);
      window.addEventListener('offline', onOffline);
      document.addEventListener('fullscreenchange', onFs);
      try {
        if (!(await loadAuth())) return;
      } catch (e) {
        showToast('Server nicht erreichbar', '⚠', 4000, 'warn');
      }
      await Promise.all([loadConfig(), loadMenu()]);
      restoreCart();
      menuTimer = setInterval(() => { if (!document.hidden && !isSubmitting.value) loadMenu(); }, 60000);
    });
    onBeforeUnmount(() => clearInterval(menuTimer));

    return {
      isOnline, user, fest, printer, printMode, loadError, toast,
      types, subcategories, items, isMenuLoading, activeType, activeSub, tilesEl,
      visibleSubs, visibleItems, selectType, hasOptions, qtyInCart, tapItem,
      cart, cartCount, cartTotal, sideOpen, changeQty, canIncrease, clearCart, lineNote,
      cashCalc, canPay, payButtonText, checkout, isSubmitting,
      lastResult, showResult, closeResult, openPdf, printSummary,
      optItem, optQty, optBeilagen, optNote, optRecipe, optLinked, optRecipeParts, optRecipeDiff,
      optUnitPrice, optLinkedTotal, optMaxQty, openOptions, toggleOptBeilage, toggleOptRecipe, toggleOptLinked, confirmOptions,
      showHistory, historyLoading, history, openHistory, reprint, stornoRows,
      showSettings, setPrintMode, savePrinter,
      canFullscreen, isFullscreen, toggleFullscreen,
      formatPrice,
    };
  },
}).component('cash-calc-panel', CashCalcPanel).mount('#kassa');
