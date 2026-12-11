#!/usr/bin/env python3
"""
Bildschirm-Prüfung über alle Geräteklassen: Kellner-App, Station und Pilot-Admin
in Smartphone-, Tablet- und Desktop-Auflösung (Playwright, Chromium headless).

Prüft je Bildschirm und Auflösung:
  * Lesbarkeit:   Schrift < 12 px, Kontrast unter WCAG AA (4,5:1 bzw. 3:1 für große Schrift)
  * Eindeutigkeit: abgeschnittene Texte („…“), Schaltflächen ohne Beschriftung,
                   verdeckte Bedienelemente, seitliches Scrollen
  * Bedienbarkeit: Tippflächen < 44 px (Touch) bzw. < 24 px (Desktop, WCAG 2.5.8)
  * Klicks:       Kernaufgaben der Kellner-App mit Tipps, Scrollweg und Tippen von Text

Speichert NICHTS: Alle Schreibaufrufe (POST/PUT/DELETE außer Login) werden im Browser
abgefangen und mit {"ok":true} beantwortet; Tisch-Daten für „Zahlen“/„Historie“ sind
feste Beispieldaten aus tools/ui_smoke_test.py.

Aufruf:
    FF_UI_USER=... FF_UI_PASS=... python3 tools/ui_responsive_audit.py --label vorher
    python3 tools/ui_responsive_audit.py --compare A.json B.json --report bericht.html

Ergebnisse (JSON + Screenshots) in ~/ff-responsive-runs. Zugangsdaten nie in diese Datei schreiben.
"""
import argparse
import base64
import datetime
import html
import io
import json
import os
import re
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
try:
    from playwright.sync_api import sync_playwright
except ImportError:
    sys.exit("Playwright fehlt: pip install playwright && python -m playwright install chromium")
import ui_smoke_test as smoke  # noqa: E402  (Beispieldaten)
from ui_usability_test import AUDIT_JS  # noqa: E402  (Lesbarkeit/Kontrast/Tippflächen)

VIEWPORTS = [
    # key, Name, Breite, Höhe, Pixeldichte, Touch
    ("iphone_se", "iPhone SE", 375, 667, 2, True),
    ("iphone_15", "iPhone 15", 393, 852, 3, True),
    ("pixel_7a", "Pixel 7a", 412, 915, 2.625, True),
    ("ipad_hoch", "iPad hoch", 820, 1180, 2, True),
    ("ipad_quer", "iPad quer", 1180, 820, 2, True),
    ("desktop", "Desktop", 1440, 900, 1, False),
]
KINDS = {
    "tiny_text": ("Schrift < 12 px", "Lesbarkeit"),
    "low_contrast": ("Kontrast zu schwach", "Lesbarkeit"),
    "truncated": ("Text abgeschnitten", "Eindeutigkeit"),
    "unlabeled": ("Schaltfläche ohne Beschriftung", "Eindeutigkeit"),
    "covered": ("Bedienelement verdeckt", "Eindeutigkeit"),
    "overflow": ("Seitliches Scrollen", "Eindeutigkeit"),
    "small_targets": ("Tippfläche zu klein", "Bedienbarkeit"),
}

# Abgeschnittene Texte und verdeckte Bedienelemente (ergänzt AUDIT_JS)
EXTRA_JS = """
() => {
  const vw = innerWidth, vh = innerHeight, cs = el => getComputedStyle(el);
  const out = { truncated: [], covered: [] }, seen = {};
  const sel = el => el.tagName.toLowerCase() + [...el.classList].slice(0, 2).map(c => '.' + c).join('');
  const add = (kind, el, extra) => {
    const key = kind + '|' + sel(el) + '|' + (extra.text || '');
    if (seen[key]) { seen[key].n++; return; }
    seen[key] = { sel: sel(el), n: 1, ...extra }; out[kind].push(seen[key]);
  };
  const shown = el => {
    const r = el.getBoundingClientRect(), s = cs(el);
    if (r.width < 2 || r.height < 2 || s.visibility === 'hidden') return false;
    for (let e = el; e; e = e.parentElement) if (parseFloat(cs(e).opacity) < 0.1) return false;
    return r.bottom > 0 && r.top < vh && r.right > 0 && r.left < vw;
  };
  const overlays = [...document.querySelectorAll('.modal-overlay, .modal.show, [role=dialog]')].filter(shown);
  const root = overlays.length ? overlays[overlays.length - 1] : document.body;
  // Abgeschnitten: Element mit eigenem Text, das seinen Inhalt kürzt (Ellipse, line-clamp, overflow hidden)
  for (const el of root.querySelectorAll('*')) {
    if (!shown(el)) continue;
    const s = cs(el);
    const clips = s.overflow !== 'visible' || s.overflowX !== 'visible' || s.textOverflow === 'ellipsis' || s.webkitLineClamp !== 'none';
    if (!clips || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName)) continue;
    if (/(auto|scroll)/.test(s.overflowX + s.overflowY)) continue;  // Scrollbereich, nicht abgeschnitten
    const txt = (el.innerText || '').trim().replace(/\\s+/g, ' ');
    if (!txt || el.children.length > 3) continue;
    if (el.scrollWidth > el.clientWidth + 2 || el.scrollHeight > el.clientHeight + 3) add('truncated', el, { text: txt.slice(0, 48) });
  }
  // Verdeckt: Bedienelement vollständig im sichtbaren Bereich, aber an seiner Mitte liegt etwas anderes
  const clipRect = el => {
    let r = { top: 0, left: 0, bottom: vh, right: vw };
    for (let e = el.parentElement; e && e !== document.body; e = e.parentElement) {
      const s = cs(e);
      if (s.overflow !== 'visible' || s.overflowY !== 'visible' || s.overflowX !== 'visible') {
        const b = e.getBoundingClientRect();
        r = { top: Math.max(r.top, b.top), left: Math.max(r.left, b.left), bottom: Math.min(r.bottom, b.bottom), right: Math.min(r.right, b.right) };
      }
    }
    return r;
  };
  const atEnd = el => {
    for (let e = el.parentElement; e; e = e.parentElement) {
      const s = cs(e);
      const scrolls = e === document.body || e === document.documentElement || /(auto|scroll)/.test(s.overflowY);
      if (scrolls && e.scrollHeight - e.clientHeight - e.scrollTop > 2) return false;
    }
    const se = document.scrollingElement;
    return se.scrollHeight - se.clientHeight - se.scrollTop <= 2;
  };
  const atStart = el => {
    for (let e = el.parentElement; e; e = e.parentElement) if (e.scrollTop > 2) return false;
    return document.scrollingElement.scrollTop <= 2;
  };
  for (const el of root.querySelectorAll('button, a[href], input:not([type=hidden]), select, textarea, [role=button]')) {
    if (el.disabled || !shown(el)) continue;
    const r = el.getBoundingClientRect(), c = clipRect(el);
    if (r.top < c.top || r.bottom > c.bottom || r.left < c.left || r.right > c.right) continue;
    const x = r.left + r.width / 2, y = r.top + r.height / 2;
    const hit = document.elementFromPoint(x, y);
    if (!hit || hit === el || el.contains(hit) || hit.contains(el)) continue;
    if (cs(hit).pointerEvents === 'none') continue;
    // Unter einer festen Leiste, aber der Bereich lässt sich noch weiter scrollen → erreichbar
    // oben (Kopfleiste) erst ein Problem ganz oben, unten (Fußleiste) erst ganz unten
    if (y < vh / 2 ? !atStart(el) : !atEnd(el)) continue;
    const t = (el.getAttribute('aria-label') || el.innerText || el.placeholder || '').trim().replace(/\\s+/g, ' ').slice(0, 40);
    add('covered', el, { text: t, by: sel(hit) });
  }
  return out;
}
"""


SCROLL_END_JS = """
(saved) => {
  const boxes = [document.scrollingElement, document.body,
    ...[...document.querySelectorAll('*')].filter(e => /(auto|scroll)/.test(getComputedStyle(e).overflowY) && e.scrollHeight > e.clientHeight + 2)];
  if (saved) { boxes.forEach((b, i) => { if (saved[i] !== undefined) b.scrollTop = saved[i]; }); return null; }
  const before = boxes.map(b => b.scrollTop);
  boxes.forEach(b => b.scrollTop = b.scrollHeight);
  return before;
}
"""


FOCUS_MODAL_JS = """
(on) => {
  document.querySelectorAll('[data-audit-focus]').forEach(e => e.removeAttribute('data-audit-focus'));
  document.getElementById('__audit_focus_css')?.remove();
  if (!on) return;
  const shown = [...document.querySelectorAll('.modal-overlay, .modal.show, [role=dialog]')]
    .filter(e => e.getBoundingClientRect().height > 1 && getComputedStyle(e).display !== 'none');
  if (!shown.length) return;
  shown[shown.length - 1].setAttribute('data-audit-focus', '1');
  const st = document.createElement('style'); st.id = '__audit_focus_css';
  st.textContent = 'body * { visibility: hidden !important } [data-audit-focus], [data-audit-focus] * { visibility: visible !important }';
  document.head.appendChild(st);
}
"""


class Run:
    def __init__(self, label, out_dir):
        self.label = label
        self.out = out_dir
        self.data = {"label": label, "started": datetime.datetime.now().isoformat(timespec="seconds"),
                     "viewports": [{"key": k, "name": n, "w": w, "h": h} for k, n, w, h, _, _ in VIEWPORTS],
                     "screens": {}, "tasks": {}, "errors": [], "posts": 0, "method": 2}

    def audit(self, page, vp, app, screen, touch):
        page.wait_for_timeout(350)
        try:
            # Offener Dialog: nur ihn prüfen, nicht die abgedunkelte Seite dahinter
            page.evaluate(FOCUS_MODAL_JS, True)
            res = page.evaluate(AUDIT_JS, 44 if touch else 24)
            res.update(page.evaluate(EXTRA_JS))
            # Zweiter Blick ganz unten: bleibt etwas dauerhaft unter einer festen Leiste?
            saved = page.evaluate(SCROLL_END_JS, None)
            page.wait_for_timeout(150)
            more = page.evaluate(EXTRA_JS)["covered"]
            page.evaluate(SCROLL_END_JS, saved)
            known = {(c["sel"], c["text"]) for c in res["covered"]}
            res["covered"] += [c for c in more if (c["sel"], c["text"]) not in known]
            page.evaluate(FOCUS_MODAL_JS, False)
        except Exception as e:  # Seite navigiert gerade o. Ä.
            self.data["errors"].append(f"{app}/{screen}/{vp}: Prüfung fehlgeschlagen: {str(e)[:120]}")
            return
        key = f"{app} · {screen}"
        fn = re.sub(r"[^a-z0-9]+", "_", f"{app}_{screen}_{vp}".lower()).strip("_") + ".jpg"
        page.screenshot(path=os.path.join(self.out, fn), type="jpeg", quality=65)
        res["shot"] = fn
        self.data["screens"].setdefault(key, {"app": app, "screen": screen, "by_vp": {}})["by_vp"][vp] = res
        n = sum(len(res.get(k, [])) for k in KINDS)
        print(f"  ◎ {key} [{vp}] – {n} Befunde")


def new_ctx(browser, base, user, pw, vp, posts):
    key, _, w, h, dpr, touch = vp
    ctx = browser.new_context(viewport={"width": w, "height": h}, device_scale_factor=dpr, is_mobile=touch and w < 1000,
                              has_touch=touch, locale="de-AT", service_workers="block")

    def guard(route):
        req = route.request
        if req.method != "GET" and "auth.php" not in req.url:
            posts.append(req.url.split("?")[0].split("/")[-1])
            return route.fulfill(status=200, content_type="application/json", body='{"ok":true}')
        return route.continue_()
    ctx.route("**/*", guard)
    ctx.route("**/table_orders.php*", lambda r: r.fulfill(status=200, content_type="application/json",
              body=json.dumps(smoke.fake_table_orders(5, "Tisch 5"))))
    ctx.route("**/table_history.php*", lambda r: r.fulfill(status=200, content_type="application/json",
              body=json.dumps(smoke.fake_table_history(5, "Tisch 5"))))
    r = ctx.request.post(base + "/api/v1/auth.php", data=json.dumps({"action": "login", "username": user, "password": pw}),
                         headers={"Content-Type": "application/json"})
    if not r.ok:
        sys.exit(f"Login fehlgeschlagen (HTTP {r.status}) – FF_UI_USER/FF_UI_PASS prüfen.")
    return ctx


def guard_check(page, posts):
    before = len(posts)
    page.evaluate("fetch('../api/v1/admin.php', {method: 'POST', body: '{}'}).catch(() => {})")
    page.wait_for_timeout(400)
    if len(posts) != before + 1:
        sys.exit("ABBRUCH: Schreibschutz greift nicht – es wurde nichts geprüft.")


def close_sheets(page):
    for _ in range(4):
        btn = page.locator(".modal-overlay .sheet-close-btn")
        if not btn.count():
            return
        try:
            btn.last.click(timeout=1500)
        except Exception:
            page.keyboard.press("Escape")
        page.wait_for_timeout(250)


# ---------------------------------------------------------------------------
# Klickzähler: Tipps, Scrollweg (bis Ziel sichtbar) und getippte Zeichen
# ---------------------------------------------------------------------------
class Task:
    SCROLL_JS = """el => { let s = document.scrollingElement.scrollTop + document.body.scrollTop;
        for (let e = el.parentElement; e; e = e.parentElement) s += e.scrollTop || 0; return s; }"""

    def __init__(self, page):
        self.page, self.taps, self.scroll, self.chars, self.ok = page, 0, 0, 0, True

    def tap(self, loc, timeout=6000):
        loc = loc.first
        loc.wait_for(state="visible", timeout=timeout)
        before = loc.evaluate(self.SCROLL_JS)
        loc.scroll_into_view_if_needed(timeout=timeout)
        self.page.wait_for_timeout(120)
        self.scroll += abs(loc.evaluate(self.SCROLL_JS) - before)
        loc.click(timeout=timeout)
        self.taps += 1
        self.page.wait_for_timeout(260)

    def type(self, loc, text):
        self.tap(loc)
        loc.first.fill(text)
        self.chars += len(text)

    def result(self, **extra):
        return {"taps": self.taps, "scroll": int(self.scroll), "chars": self.chars, "ok": self.ok, **extra}


def pick_simple_card(page, tab_index):
    """Erste Karte ohne Auswahldialog (verknüpfte Artikel) – Name zurückgeben, Warenkorb unverändert."""
    page.locator(".main-tab-btn").nth(tab_index).click(); page.wait_for_timeout(400)
    cards = page.locator(".menu-card")
    for i in range(min(cards.count(), 14)):
        c = cards.nth(i)
        name = c.locator(".card-title").inner_text().strip()
        c.click(); page.wait_for_timeout(300)
        if page.locator(".modal-overlay").count():
            close_sheets(page); continue
        mb = c.locator(".card-mini-btn:not(.opt)")
        if mb.count():
            mb.first.click(); page.wait_for_timeout(250)
        return name
    return None


def reload(page, url):
    for attempt in range(3):
        try:
            page.goto(url, wait_until="networkidle"); page.wait_for_timeout(900); return
        except Exception:
            page.wait_for_timeout(800)
    raise RuntimeError("Seite lädt nicht: " + url)


def waiter_tasks(run, page, vp, url):
    tasks = {}
    reload(page, url)
    drink = pick_simple_card(page, 0)
    food = pick_simple_card(page, 1)
    reload(page, url)
    card = lambda name: page.locator(".menu-card", has=page.locator(".card-title", has_text=re.compile("^" + re.escape(name) + "$")))

    # A: Tisch wählen, 2 Getränke + 1 Speise, abschicken
    t = Task(page)
    try:
        t.tap(page.locator(".table-badge"))
        t.tap(page.locator(".modal-overlay .table-tile"))
        page.wait_for_timeout(500)
        t.tap(page.locator(".main-tab-btn").nth(0)); t.tap(card(drink)); t.tap(card(drink))
        t.tap(page.locator(".main-tab-btn").nth(1)); t.tap(card(food))
        t.tap(page.locator(".cart-sticky-btn"))
        t.tap(page.locator(".order-summary-sheet button", has_text="Bestellung aufgeben"))
    except Exception as e:
        t.ok = False; run.data["errors"].append(f"Aufgabe A [{vp}]: {str(e)[:140]}")
    tasks["A"] = t.result(minimum=7)
    close_sheets(page)

    # B: Speise mit Zusatzinfo „ohne Zwiebel“ (Freitext) bestellen
    reload(page, url)
    t = Task(page)
    try:
        if not page.locator(".table-badge.has-table").count():
            t.tap(page.locator(".table-badge")); t.tap(page.locator(".modal-overlay .table-tile"))
        t.tap(page.locator(".main-tab-btn").nth(1))
        t.tap(card(food).locator(".card-mini-btn.opt"))
        t.type(page.locator(".options-sheet textarea.note-textarea"), "ohne Zwiebel")
        t.tap(page.locator(".options-sheet .sheet-footer .btn-primary-block"))
        t.tap(page.locator(".cart-sticky-btn"))
        t.tap(page.locator(".order-summary-sheet button", has_text="Bestellung aufgeben"))
    except Exception as e:
        t.ok = False; run.data["errors"].append(f"Aufgabe B [{vp}]: {str(e)[:140]}")
    tasks["B"] = t.result(minimum=5)
    close_sheets(page)

    # C: Tisch komplett bar kassieren (Beispieldaten)
    t = Task(page)
    try:
        t.tap(page.locator(".nav-item-btn").nth(1))
        t.tap(page.locator(".pay-view button", has_text="Alles bezahlen"))
        t.tap(page.locator(".modal-overlay button", has_text=re.compile("bezahlt")).last)
    except Exception as e:
        t.ok = False; run.data["errors"].append(f"Aufgabe C [{vp}]: {str(e)[:140]}")
    tasks["C"] = t.result(minimum=3)
    close_sheets(page)
    run.data["tasks"][vp] = tasks
    print(f"  ⏱ Aufgaben [{vp}]: " + ", ".join(f"{k}={v['taps']} Tipps/{v['scroll']} px{'' if v['ok'] else ' ✕'}" for k, v in tasks.items()))


TASK_NAMES = {
    "A": "Tisch wählen, 2 Getränke + 1 Speise, abschicken",
    "B": "Speise mit Zusatzinfo (Freitext) bestellen",
    "C": "Tisch komplett bar kassieren",
}


# ---------------------------------------------------------------------------
# Rundgänge
# ---------------------------------------------------------------------------
def tour_waiter(run, browser, base, user, pw, vp, posts, errors):
    key, touch = vp[0], vp[5]
    ctx = new_ctx(browser, base, user, pw, vp, posts)
    pg = ctx.new_page()
    pg.on("pageerror", lambda e: errors.append(f"Kellner [{key}]: {str(e)[:160]}"))
    pg.on("dialog", lambda d: d.dismiss())
    pg.goto(base + "/pilot/index.html", wait_until="networkidle"); pg.wait_for_timeout(1500)
    guard_check(pg, posts)
    A = lambda s: run.audit(pg, key, "Kellner", s, touch)
    A("Start ohne Tisch")
    pg.locator(".table-badge").click(); pg.wait_for_timeout(500); A("Tisch wählen")
    pg.locator(".modal-overlay .table-tile").first.click(); pg.wait_for_timeout(900)
    A("Speisekarte Getränke")
    pg.locator(".main-tab-btn").nth(1).click(); pg.wait_for_timeout(500); A("Speisekarte Speisen")
    food = pick_simple_card(pg, 1)
    card = pg.locator(".menu-card", has=pg.locator(".card-title", has_text=re.compile("^" + re.escape(food or "") + "$"))).first
    if food:
        card.click(); pg.wait_for_timeout(300); A("Speisekarte mit Warenkorb")
        card.locator(".card-mini-btn.opt").click(); pg.wait_for_timeout(600); A("Artikel-Dialog 1 Portion")
        sh = pg.locator(".options-sheet")
        sh.locator(".quick-qty-pill").nth(2).click(); pg.wait_for_timeout(300)
        sh.locator(".options-mode-switch .p-view-btn").nth(1).click(); pg.wait_for_timeout(400)
        A("Artikel-Dialog 3 Portionen einzeln")
        sh.locator(".sheet-footer .btn-primary-block").click(); pg.wait_for_timeout(500)
        pg.locator(".cart-sticky-info").click(); pg.wait_for_timeout(500); A("Warenkorb")
        close_sheets(pg)
        pg.locator(".cart-sticky-btn").click(); pg.wait_for_timeout(500); A("Bestellung prüfen")
        close_sheets(pg)
    names = ["Zahlen", "Historie", "Meine offenen", "Tischübersicht"]
    for i, name in enumerate(names, start=1):
        pg.locator(".nav-item-btn").nth(i).click(); pg.wait_for_timeout(900)
        close_sheets(pg) if name != "Zahlen" else None
        A(name)
        if name == "Zahlen":
            b = pg.locator(".pay-view button", has_text="Alles bezahlen")
            if b.count():
                b.first.click(); pg.wait_for_timeout(600); A("Abrechnen-Dialog"); close_sheets(pg)
    pg.locator(".header-actions button, .icon-btn", has_text="👤").first.click(timeout=3000)
    pg.wait_for_timeout(500); A("Benutzer-Menü"); close_sheets(pg)
    pg.close()
    pg = ctx.new_page()
    pg.on("dialog", lambda d: d.dismiss())
    waiter_tasks(run, pg, key, base + "/pilot/index.html")
    ctx.close()


def tour_station(run, browser, base, user, pw, vp, posts, errors):
    key, touch = vp[0], vp[5]
    ctx = new_ctx(browser, base, user, pw, vp, posts)
    pg = ctx.new_page()
    pg.on("pageerror", lambda e: errors.append(f"Station [{key}]: {str(e)[:160]}"))
    pg.on("dialog", lambda d: d.dismiss())
    pg.goto(base + "/pilot/station.html", wait_until="networkidle"); pg.wait_for_timeout(2500)
    A = lambda s: run.audit(pg, key, "Station", s, touch)
    A("Karten")
    views = pg.locator(".view-mode-btn")
    labels = [t.strip() for t in views.all_inner_texts()][:4]
    for i, lab in enumerate(labels[1:], start=1):
        try:
            views.nth(i).click(timeout=3000); pg.wait_for_timeout(1200)
            A(re.sub(r"[^A-Za-zÄÖÜäöüß\- ]+", "", lab).strip() or f"Ansicht {i}")
        except Exception as e:
            errors.append(f"Station [{key}] Ansicht {lab}: {str(e)[:100]}")
    ctx.close()


def tour_kassa(run, browser, base, user, pw, vp, posts, errors):
    """Kassa (pilot/kassa.html): Artikel, Bon mit Positionen und gezählten Scheinen, Optionen, Historie, Einstellungen."""
    key, touch = vp[0], vp[5]
    ctx = new_ctx(browser, base, user, pw, vp, posts)
    ctx.add_init_script("try { localStorage.setItem('ff_kassa_print_mode', 'none'); localStorage.removeItem('ff_kassa_cart_v1'); } catch (e) {}")
    pg = ctx.new_page()
    pg.on("pageerror", lambda e: errors.append(f"Kassa [{key}]: {str(e)[:160]}"))
    pg.on("dialog", lambda d: d.dismiss())
    pg.goto(base + "/pilot/kassa.html", wait_until="networkidle"); pg.wait_for_timeout(1500)
    A = lambda s: run.audit(pg, key, "Kassa", s, touch)
    tiles = pg.locator(".kassa-tile-main:not([disabled])")
    for i in (0, 0, 1):
        if tiles.count() > i:
            tiles.nth(i).click(); pg.wait_for_timeout(120)
    A("Artikel")
    if pg.locator(".kassa-mobile-bar").is_visible():
        pg.locator(".kassa-mobile-bar").click(); pg.wait_for_timeout(400)
    for lbl in ("20 €", "10 €"):
        pg.locator(".kassa-pay .cash-note", has_text=lbl).first.click(); pg.wait_for_timeout(100)
    A("Bon & Bezahlen")
    if pg.locator(".kassa-side-close").is_visible():
        pg.locator(".kassa-side-close").click(); pg.wait_for_timeout(300)
    pg.locator(".kassa-tile-opt").first.click(); pg.wait_for_timeout(500)
    A("Optionen")
    pg.locator(".modal-overlay .sheet-close-btn").last.click(); pg.wait_for_timeout(300)
    pg.locator(".kassa-hbtn").nth(1).click(); pg.wait_for_timeout(1500)
    A("Historie")
    pg.locator(".modal-overlay .sheet-close-btn").last.click(); pg.wait_for_timeout(300)
    pg.locator(".kassa-hbtn").nth(2).click(); pg.wait_for_timeout(500)
    A("Abholbon-Einstellungen")
    ctx.close()


def tour_finanzen(run, browser, base, user, pw, vp, posts, errors):
    """Finanzen (pilot/finanzen.html): alle Reiter, beim Abrechnen die erste offene Person (Vorschau liest nur)."""
    key, touch = vp[0], vp[5]
    ctx = new_ctx(browser, base, user, pw, vp, posts)
    ctx.route("**/finance_kellner_api.php*", lambda route: route.continue_()
              if route.request.method == "POST" and "preview" in (route.request.post_data or "") else route.fallback())
    pg = ctx.new_page()
    pg.on("pageerror", lambda e: errors.append(f"Finanzen [{key}]: {str(e)[:160]}"))
    pg.on("dialog", lambda d: d.dismiss())
    pg.goto(base + "/pilot/finanzen.html", wait_until="networkidle"); pg.wait_for_timeout(1200)
    tabs = pg.locator(".fin-tab")
    for i in range(tabs.count()):
        name = re.sub(r"[^A-Za-zÄÖÜäöüß\- ]+", "", tabs.nth(i).inner_text()).strip()
        tabs.nth(i).click(); pg.wait_for_timeout(1500)
        if pg.locator(".fin-person").count():
            pg.locator(".fin-person").first.click(); pg.wait_for_timeout(1500)
        run.audit(pg, key, "Finanzen", name or f"Reiter {i}", touch)
    ctx.close()


def tour_admin(run, browser, base, user, pw, vp, posts, errors):
    key, touch = vp[0], vp[5]
    ctx = new_ctx(browser, base, user, pw, vp, posts)
    pg = ctx.new_page()
    pg.on("pageerror", lambda e: errors.append(f"Admin [{key}]: {str(e)[:160]}"))
    pg.on("dialog", lambda d: d.dismiss())
    pg.goto(base + "/pilot/admin.html", wait_until="networkidle"); pg.wait_for_timeout(1500)
    tabs = pg.locator(".nav-tab-btn")
    for i in range(tabs.count()):
        tab = tabs.nth(i)
        tname = re.sub(r"\s+", " ", tab.inner_text()).strip()
        try:
            tab.click(timeout=3000); pg.wait_for_timeout(1500)
        except Exception as e:
            errors.append(f"Admin [{key}] {tname}: {str(e)[:100]}"); continue
        subs = pg.locator(".sub-nav-btn")
        if not subs.count():
            run.audit(pg, key, "Admin", tname, touch); continue
        for j in range(subs.count()):
            sname = re.sub(r"\s+", " ", subs.nth(j).inner_text()).strip()
            if not sname:
                continue
            try:
                subs.nth(j).click(timeout=3000); pg.wait_for_timeout(1400)
                run.audit(pg, key, "Admin", f"{tname} › {sname}", touch)
            except Exception as e:
                errors.append(f"Admin [{key}] {sname}: {str(e)[:100]}")
    ctx.close()


def run_audit(args):
    user, pw = os.environ.get("FF_UI_USER"), os.environ.get("FF_UI_PASS")
    if not user or not pw:
        sys.exit("Bitte FF_UI_USER und FF_UI_PASS setzen.")
    stamp = datetime.datetime.now().strftime("%Y%m%d-%H%M%S")
    out = os.path.join(os.path.expanduser(args.out), f"{args.label}-{stamp}")
    os.makedirs(out, exist_ok=True)
    run = Run(args.label, out)
    posts, errors = [], []
    apps = {"kellner": tour_waiter, "station": tour_station, "kassa": tour_kassa, "finanzen": tour_finanzen, "admin": tour_admin}
    chosen = [a for a in args.apps.split(",") if a in apps]
    with sync_playwright() as p:
        br = p.chromium.launch()
        for vp in VIEWPORTS:
            if args.viewports and vp[0] not in args.viewports.split(","):
                continue
            print(f"▶ {vp[1]} ({vp[2]}×{vp[3]})")
            for a in chosen:
                try:
                    apps[a](run, br, args.base.rstrip("/"), user, pw, vp, posts, errors)
                except SystemExit:
                    raise
                except Exception as e:
                    errors.append(f"{a} [{vp[0]}] abgebrochen: {str(e)[:200]}")
                    print(f"  ✕ {a} abgebrochen: {str(e)[:200]}")
        br.close()
    run.data["errors"] += errors
    run.data["posts"] = len(posts)
    path = out + ".json"
    with open(path, "w") as f:
        json.dump(run.data, f, ensure_ascii=False, indent=1)
    total = sum(len(r.get(k, [])) for s in run.data["screens"].values() for r in s["by_vp"].values() for k in KINDS)
    print(f"\n{len(run.data['screens'])} Bildschirme × Auflösungen geprüft · {total} Befunde · "
          f"{len(posts)} Schreibaufrufe abgefangen (nichts gespeichert)\nErgebnis: {path}")
    return path


# ---------------------------------------------------------------------------
# Bericht
# ---------------------------------------------------------------------------
def load(path):
    with open(path) as f:
        d = json.load(f)
    d["_dir"] = path[:-5]
    return d


def count(run, app=None, vp=None, kind=None, skip=()):
    n = 0
    for s in run["screens"].values():
        if app and s["app"] != app:
            continue
        for v, r in s["by_vp"].items():
            if vp and v != vp:
                continue
            for k in KINDS:
                if (kind and k != kind) or k in skip:
                    continue
                n += len(r.get(k, []))
    return n


def thumb(run, fn, width=260):
    p = os.path.join(run["_dir"], fn)
    if not fn or not os.path.exists(p):
        return ""
    try:
        from PIL import Image
        im = Image.open(p)
        im.thumbnail((width, 2000))
        buf = io.BytesIO(); im.convert("RGB").save(buf, "JPEG", quality=62)
        data = buf.getvalue()
    except ImportError:
        data = open(p, "rb").read()
    return "data:image/jpeg;base64," + base64.b64encode(data).decode()


def write_report(runs, path, notes=None, shots=()):
    """runs: [nachher] oder [vorher, nachher]. shots: Liste (app, screen) für die Bildergalerie."""
    after = runs[-1]
    before = runs[0] if len(runs) > 1 else None
    # Messverfahren „verdeckt“ erst ab Version 2 (scrollt bis zum Ende): ältere Läufe nicht vergleichen
    if before and before.get("method", 1) < after.get("method", 1):
        for sc in before["screens"].values():
            for r in sc["by_vp"].values():
                r["covered"] = []
        before["_no_covered"] = True
    vps = after["viewports"]
    esc = html.escape

    def cell(b, a):
        cls = "good" if a == 0 else ("warn" if a <= 3 else "bad")
        if b is None or b == a:
            return f'<td class="n {cls}">{a}</td>'
        arrow = "↓" if a < b else "↑"
        return f'<td class="n {cls}"><span class="was">{b}</span> {arrow} {a}</td>'

    skip = ("covered",) if before and before.get("_no_covered") else ()

    def screen_count(run, key, vp):
        s = run["screens"].get(key) if run else None
        if not s or vp not in s["by_vp"]:
            return None
        return sum(len(s["by_vp"][vp].get(k, [])) for k in KINDS if k not in skip)

    tiles = []
    for app in ("Kellner", "Station", "Admin"):
        b = count(before, app, skip=skip) if before else None
        a = count(after, app, skip=skip)
        tiles.append(f'<div class="tile"><div class="tl">{app}</div><div class="tv">{a}</div>'
                     + (f'<div class="td">vorher {b}</div>' if b is not None else "") + "</div>")
    kind_rows = []
    for k, (label, group) in KINDS.items():
        b = count(before, kind=k) if before else None
        if before and k == "covered" and before.get("_no_covered"):
            b = "–"
        kind_rows.append(f"<tr><td>{esc(label)}</td><td class='muted'>{group}</td>"
                         + (f"<td class='n'>{b}</td>" if before else "") + f"<td class='n'><b>{count(after, kind=k)}</b></td></tr>")

    # Matrix
    head = "".join(f"<th class='n'>{esc(v['name'])}<br><span class='muted'>{v['w']}×{v['h']}</span></th>" for v in vps)
    rows = []
    for key in sorted(after["screens"], key=lambda k: (["Kellner", "Station", "Admin"].index(after["screens"][k]["app"]), k)):
        cells = "".join(cell(screen_count(before, key, v["key"]), screen_count(after, key, v["key"]) or 0)
                        if screen_count(after, key, v["key"]) is not None else "<td class='n muted'>–</td>" for v in vps)
        rows.append(f"<tr><td>{esc(key)}</td>{cells}</tr>")

    # Aufgaben
    trows = []
    for t, name in TASK_NAMES.items():
        cells = []
        for v in vps:
            a = after["tasks"].get(v["key"], {}).get(t)
            b = before["tasks"].get(v["key"], {}).get(t) if before else None
            if not a:
                cells.append("<td class='n muted'>–</td>"); continue
            txt = f"{a['taps']} / {a['scroll']} px"
            if b and (b["taps"], b["scroll"]) != (a["taps"], a["scroll"]):
                txt = f"<span class='was'>{b['taps']} / {b['scroll']} px</span><br>{txt}"
            cells.append(f"<td class='n {'' if a['ok'] else 'bad'}'>{txt}{'' if a['ok'] else ' ✕'}</td>")
        trows.append(f"<tr><td>{esc(name)}</td>{''.join(cells)}</tr>")

    # Restliche Befunde gruppiert
    remain = {}
    for key, s in after["screens"].items():
        for v, r in s["by_vp"].items():
            for k in KINDS:
                for f in r.get(k, []):
                    desc = f"{f.get('sel', '')} „{f.get('text', '')}“"
                    if k == "small_targets":
                        desc += f" ({f.get('w')}×{f.get('h')} px)"
                    elif k == "low_contrast":
                        desc += f" ({f.get('ratio')}:1)"
                    elif k == "tiny_text":
                        desc += f" ({f.get('px')} px)"
                    elif k == "covered":
                        desc += f" unter {f.get('by')}"
                    remain.setdefault((s["app"], k, desc), set()).add(v)
    rem_rows = []
    for (app, k, desc), vset in sorted(remain.items(), key=lambda x: (["Kellner", "Station", "Admin"].index(x[0][0]), x[0][1], x[0][2])):
        names = ", ".join(v["name"] for v in vps if v["key"] in vset)
        rem_rows.append(f"<tr><td>{app}</td><td>{esc(KINDS[k][0])}</td><td class='mono'>{esc(desc)}</td><td class='muted'>{esc(names)}</td></tr>")

    gallery = []
    for app, scr in shots:
        key = f"{app} · {scr}"
        for run, tag in ((before, "vorher"), (after, "nachher")):
            if not run or key not in run["screens"]:
                continue
            imgs = "".join(f"<figure><img loading='lazy' src='{thumb(run, run['screens'][key]['by_vp'][v['key']].get('shot'))}' alt=''>"
                           f"<figcaption>{esc(v['name'])}</figcaption></figure>"
                           for v in vps if v["key"] in run["screens"][key]["by_vp"] and v["w"] < 900)
            gallery.append(f"<h3>{esc(key)} <span class='pill {tag}'>{tag}</span></h3><div class='shots'>{imgs}</div>")

    notes_html = ""
    if notes:
        notes_html = "<section><h2>Was geändert wurde</h2><ul>" + "".join(f"<li>{n}</li>" for n in notes) + "</ul></section>"
    tasks_head = "".join(f"<th class='n'>{esc(v['name'])}</th>" for v in vps)
    doc = f"""<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Bildschirm-Prüfung</title><style>
:root{{--bg:#f8fafc;--fg:#0f172a;--muted:#526075;--card:#fff;--line:#e2e8f0;--good:#dcfce7;--goodf:#166534;--warn:#fef3c7;--warnf:#92400e;--bad:#fee2e2;--badf:#991b1b}}
@media (prefers-color-scheme:dark){{:root:not([data-theme=light]){{--bg:#0b1220;--fg:#e2e8f0;--muted:#94a3b8;--card:#111a2e;--line:#22304a;--good:#052e1a;--goodf:#86efac;--warn:#3a2a05;--warnf:#fcd34d;--bad:#3b0d0d;--badf:#fca5a5}}}}
:root[data-theme=dark]{{--bg:#0b1220;--fg:#e2e8f0;--muted:#94a3b8;--card:#111a2e;--line:#22304a;--good:#052e1a;--goodf:#86efac;--warn:#3a2a05;--warnf:#fcd34d;--bad:#3b0d0d;--badf:#fca5a5}}
body{{margin:0;background:var(--bg);color:var(--fg);font:15px/1.5 system-ui,sans-serif}}
main{{max-width:1200px;margin:0 auto;padding:24px 16px}}h1{{margin:0 0 4px}}h2{{margin:32px 0 10px}}h3{{margin:20px 0 8px;font-size:1rem}}
.muted{{color:var(--muted)}}.tiles{{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin:16px 0}}
.tile{{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:12px}}.tl{{color:var(--muted);font-size:.85rem}}.tv{{font-size:1.8rem;font-weight:800}}.td{{color:var(--muted);font-size:.85rem}}
.scroll{{overflow-x:auto;border:1px solid var(--line);border-radius:12px;background:var(--card)}}
table{{border-collapse:collapse;width:100%;font-size:.88rem}}th,td{{padding:6px 10px;border-bottom:1px solid var(--line);text-align:left;vertical-align:top}}
th{{position:sticky;top:0;background:var(--card)}}.n{{text-align:center;white-space:nowrap}}
.good{{background:var(--good);color:var(--goodf)}}.warn{{background:var(--warn);color:var(--warnf)}}.bad{{background:var(--bad);color:var(--badf)}}
.was{{color:var(--muted);text-decoration:line-through;font-size:.8rem}}.mono{{font-family:ui-monospace,monospace;font-size:.8rem;word-break:break-word}}
.shots{{display:flex;gap:10px;overflow-x:auto;padding-bottom:6px}}figure{{margin:0;flex:0 0 auto}}figure img{{width:200px;border:1px solid var(--line);border-radius:8px;display:block}}
figcaption{{font-size:.8rem;color:var(--muted);text-align:center}}.pill{{font-size:.75rem;padding:2px 8px;border-radius:10px}}.pill.vorher{{background:var(--warn);color:var(--warnf)}}.pill.nachher{{background:var(--good);color:var(--goodf)}}
</style></head><body><main>
<h1>Bildschirm-Prüfung</h1>
<p class="muted">Kellner-App, Station und Admin in {len(vps)} Auflösungen · {esc(after['started'])}{(' · Vergleich mit ' + esc(before['started'])) if before else ''} · nichts gespeichert (alle Schreibaufrufe abgefangen)</p>
<div class="tiles">{''.join(tiles)}</div>
{notes_html}
<section><h2>Befunde nach Art</h2><div class="scroll"><table><tr><th>Art</th><th>Bereich</th>{'<th class=n>vorher</th>' if before else ''}<th class="n">{'nachher' if before else 'Anzahl'}</th></tr>{''.join(kind_rows)}</table></div></section>
<section><h2>Klicks für Kernaufgaben</h2><p class="muted">Tipps / Scrollweg bis zum nächsten Ziel. Gleich viele Tipps auf allen Geräten = keine Extra-Schritte auf kleinen Bildschirmen.</p>
<div class="scroll"><table><tr><th>Aufgabe</th>{tasks_head}</tr>{''.join(trows)}</table></div></section>
<section><h2>Befunde je Bildschirm und Auflösung</h2><div class="scroll"><table><tr><th>Bildschirm</th>{head}</tr>{''.join(rows)}</table></div></section>
<section><h2>Bilder</h2>{''.join(gallery)}</section>
<section><h2>Verbleibende Befunde</h2><div class="scroll"><table><tr><th>App</th><th>Art</th><th>Element</th><th>Auflösungen</th></tr>{''.join(rem_rows)}</table></div></section>
</main></body></html>"""
    with open(path, "w") as f:
        f.write(doc)
    print(f"Bericht: {path}")


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--base", default=os.environ.get("FF_UI_BASE", "https://pos.ballner.ipv64.de"))
    ap.add_argument("--label", default="lauf")
    ap.add_argument("--out", default="~/ff-responsive-runs")
    ap.add_argument("--apps", default="kellner,station,kassa,finanzen,admin")
    ap.add_argument("--viewports", default="", help="z. B. iphone_se,desktop (Standard: alle)")
    ap.add_argument("--compare", nargs=2, metavar=("VORHER", "NACHHER"))
    ap.add_argument("--report", help="HTML-Bericht schreiben")
    ap.add_argument("--notes", help="JSON-Liste mit Änderungen für den Bericht")
    args = ap.parse_args()
    shots = [("Kellner", "Speisekarte Speisen"), ("Kellner", "Artikel-Dialog 1 Portion"), ("Kellner", "Bestellung prüfen"),
             ("Kellner", "Zahlen"), ("Kellner", "Historie"), ("Station", "Karten")]
    notes = json.load(open(args.notes)) if args.notes else None
    if args.compare:
        write_report([load(args.compare[0]), load(args.compare[1])], args.report or "bericht.html", notes, shots)
        return
    path = run_audit(args)
    if args.report:
        write_report([load(path)], args.report, notes, shots)


if __name__ == "__main__":
    main()
