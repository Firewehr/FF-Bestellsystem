#!/usr/bin/env python3
"""
UI-Usability-Test für Kellner-App und Station (Playwright, Chromium headless).

Anders als tools/ui_smoke_test.py bedient dieser Test die Oberfläche wie im Festbetrieb und
speichert WIRKLICH: Bestellungen aufnehmen, an der Station abschließen, kassieren, offline
bestellen und nachsenden. Gemessen wird, wie gut sich das bedienen lässt:

  * Tipps, Eingaben, Scrollweg und geschätzte Bedienzeit (Keystroke-Level-Modell) je Aufgabe
  * Reaktionszeit der Oberfläche nach dem Tipp und Wartezeit auf das Ergebnis
  * Zeit, bis eine neue Bestellung an der Station erscheint
  * Verhalten bei Funkloch, langsamem Netz, Doppeltipp und abgelehnter Bestellung
  * Prüfungen je Bildschirm: zu kleine Tippflächen (< 44 px), zu schwacher Kontrast,
    zu kleine Schrift, Schaltflächen ohne Beschriftung, seitliches Scrollen

Abgesichert wird über tools/ui_usability_fixture.php (läuft deshalb nur auf dem Server mit
Datenbankzugang): eigene Testtische 7771–7774, Abbruch wenn ein Druck-Client online ist,
danach werden alle neuen Zeilen gelöscht, Zähler und AUTO_INCREMENT zurückgesetzt und die
Prüfsummen aller Tabellen mit dem Stand vorher verglichen.

Aufruf:
    FF_UI_USER=... FF_UI_PASS=... python3 tools/ui_usability_test.py --label vorher [--out DIR]
    python3 tools/ui_usability_test.py --compare DIR/vorher.json DIR/nachher.json --report bericht.html
    python3 tools/ui_usability_test.py --report bericht.html DIR/lauf.json      (ein Lauf, ohne Vergleich)

Ergebnisse (JSON + Screenshots) landen standardmäßig in ~/ff-usability-runs. Exit-Code 0 = alle
Szenarien bestanden und die Datenbank ist wieder im Ausgangszustand.
"""
import argparse
import datetime
import html
import json
import os
import re
import subprocess
import sys
import time

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
FIXTURE = os.path.join(ROOT, "tools", "ui_usability_fixture.php")

# Testartikel (Name, Kategorie-Reiter). Bewusst Artikel ohne Beilagen-Auswahl und ohne Mengenlimit.
FOOD, FRIES, BEER, RADLER, COLA, WATER = (
    ("Bratwurst mit Semmel", "Speise"), ("Pommes Frites", "Speise"), ("Bier 0.5L Krügerl", "Getränk"),
    ("Radler 0.5L", "Getränk"), ("Cola 0.33L", "Getränk"), ("Mineralwasser 1L", "Getränk"))
T1, T2, T3, T4 = "UX-Test 1", "UX-Test 2", "UX-Test 3", "UX-Test 4"
TABLE_NO = {T1: "7771", T2: "7772", T3: "7773", T4: "7774"}

# Keystroke-Level-Modell (Card/Moran/Newell, für Touch angepasst): Zeigen + Tippen, Zeichen, Scrollen
KLM_TAP_S, KLM_CHAR_S, KLM_SCROLL_S_PER_1000PX = 1.1, 0.28, 1.0
MIN_TARGET_PX = 44

# Messwerte: Anzeige-Name, Einheit, kleiner ist besser?
METRICS = {
    "taps": ("Tipps", "", True),
    "chars": ("Zeichen getippt", "", True),
    "scroll_px": ("Scrollweg", "px", True),
    "klm_s": ("Geschätzte Bedienzeit", "s", True),
    "wait_ms": ("Wartezeit auf Ergebnis", "ms", True),
    "feedback_ms": ("Erste Reaktion nach Tipp (max.)", "ms", True),
    "station_ms": ("Bis Bestellung an Station erscheint", "ms", True),
    "sync_ms": ("Nachsenden nach Funkloch", "ms", True),
    "load_ms": ("Ladezeit bis Speisekarte", "ms", True),
}
AUDIT_KINDS = {
    "small_targets": "Tippflächen < 44 px",
    "low_contrast": "Kontrast zu schwach",
    "tiny_text": "Schrift < 12 px",
    "unlabeled": "Schaltfläche ohne Beschriftung",
    "overflow": "Seitliches Scrollen",
}

INIT_JS = """
(() => {
  window.__ux = { fb: [], last: 0, pending: false, toasts: [], lastToast: '' };
  document.addEventListener('pointerdown', () => {
    window.__ux.last = performance.now(); window.__ux.pending = true;
  }, true);
  const start = () => new MutationObserver(() => {
    const u = window.__ux;
    if (u.pending) { u.fb.push(performance.now() - u.last); u.pending = false; }
    const t = document.querySelector('.toast-msg, .toast-container .toast, .ff-toast');
    const txt = t ? t.innerText.trim() : '';
    if (txt && txt !== u.lastToast) u.toasts.push(txt);
    u.lastToast = txt;
  }).observe(document.documentElement, { subtree: true, childList: true, attributes: true, characterData: true });
  if (document.documentElement) start(); else document.addEventListener('DOMContentLoaded', start);
})();
"""

AUDIT_JS = """
(minTarget) => {
  const vw = innerWidth, vh = innerHeight;
  const cs = el => getComputedStyle(el);
  const visible = el => {
    const r = el.getBoundingClientRect(), s = cs(el);
    if (r.width < 1 || r.height < 1 || s.visibility === 'hidden' || s.display === 'none') return false;
    for (let e = el; e; e = e.parentElement) if (parseFloat(cs(e).opacity) < 0.1) return false;
    return r.bottom > 0 && r.right > 0 && r.left < vw && r.top < vh * 4;
  };
  const text = el => (el.getAttribute('aria-label') || el.getAttribute('title') || el.innerText || el.value || el.placeholder || '')
    .trim().replace(/\\s+/g, ' ').slice(0, 48);
  const sel = el => el.tagName.toLowerCase() + [...el.classList].slice(0, 2).map(c => '.' + c).join('');
  const hasWord = s => /[\\p{L}\\p{N}]/u.test(s);
  const out = { small_targets: [], low_contrast: [], tiny_text: [], unlabeled: [], overflow: [] };
  const seen = {};
  const add = (kind, el, extra) => {
    const key = kind + '|' + sel(el) + '|' + (extra.text || '');
    if (seen[key]) { seen[key].n++; return; }
    seen[key] = { sel: sel(el), n: 1, ...extra };
    out[kind].push(seen[key]);
  };

  // Tippflächen: echte Bedienelemente + alles mit Hand-Cursor (Vue-@click auf div)
  const all = [...document.querySelectorAll('body *')];
  const interactive = new Set([...document.querySelectorAll('button, a[href], input:not([type=hidden]), select, textarea, [role=button]')]);
  for (const el of all) {
    if (cs(el).cursor === 'pointer' && !(el.parentElement && cs(el.parentElement).cursor === 'pointer')) interactive.add(el);
  }
  for (const el of interactive) {
    if (el.disabled || !visible(el)) continue;
    const r = el.getBoundingClientRect();
    if (r.width < minTarget || r.height < minTarget) {
      add('small_targets', el, { text: text(el), w: Math.round(r.width), h: Math.round(r.height) });
    }
    if (el.tagName === 'BUTTON' || el.getAttribute('role') === 'button') {
      const t = (el.innerText || '').trim();
      if (!hasWord(t) && !hasWord(el.textContent || '') && !el.getAttribute('aria-label') && !el.getAttribute('title')) add('unlabeled', el, { text: t.slice(0, 8) });
    }
  }

  // Kontrast und Schriftgröße für Elemente mit eigenem Text
  const parse = c => {
    const m = /rgba?\\(([^)]+)\\)/.exec(c || ''); if (!m) return null;
    const p = m[1].split(/[\\s,\\/]+/).filter(Boolean).map(Number);
    return { r: p[0], g: p[1], b: p[2], a: p.length > 3 ? p[3] : 1 };
  };
  const over = (top, base) => ({ r: top.r * top.a + base.r * (1 - top.a), g: top.g * top.a + base.g * (1 - top.a), b: top.b * top.a + base.b * (1 - top.a) });
  const background = el => {
    const layers = [];
    for (let e = el; e; e = e.parentElement) {
      const s = cs(e);
      if (s.backgroundImage && s.backgroundImage !== 'none') return null;  // Verlauf/Bild: nicht messbar
      const c = parse(s.backgroundColor);
      if (c && c.a > 0) { layers.push(c); if (c.a >= 0.99) break; }
    }
    let base = { r: 255, g: 255, b: 255 };
    for (let i = layers.length - 1; i >= 0; i--) base = over(layers[i], base);
    return base;
  };
  const lum = c => {
    const f = v => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
    return 0.2126 * f(c.r) + 0.7152 * f(c.g) + 0.0722 * f(c.b);
  };
  for (const el of all) {
    const own = [...el.childNodes].filter(n => n.nodeType === 3).map(n => n.textContent).join('').trim();
    if (!own || !hasWord(own) || !visible(el)) continue;
    const s = cs(el), size = parseFloat(s.fontSize), weight = parseInt(s.fontWeight, 10) || 400;
    if (size < 12) add('tiny_text', el, { text: own.slice(0, 40), px: Math.round(size * 10) / 10 });
    const bg = background(el), fgRaw = parse(s.color);
    if (!bg || !fgRaw) continue;
    const fg = over(fgRaw, bg);
    const L1 = lum(fg), L2 = lum(bg);
    const ratio = (Math.max(L1, L2) + 0.05) / (Math.min(L1, L2) + 0.05);
    const large = size >= 24 || (size >= 18.66 && weight >= 700);
    if (ratio < (large ? 3 : 4.5)) add('low_contrast', el, { text: own.slice(0, 40), ratio: Math.round(ratio * 100) / 100 });
  }
  if (document.documentElement.scrollWidth > vw + 1) {
    out.overflow.push({ sel: 'html', n: 1, text: 'Seite ' + document.documentElement.scrollWidth + ' px breit bei ' + vw + ' px' });
  }
  return out;
}
"""


# ---------------------------------------------------------------------------
# Datenbank-Helfer (PHP)
# ---------------------------------------------------------------------------
def fixture(cmd, state=None, check=True):
    args = ["php", FIXTURE, cmd] + ([state] if state else [])
    p = subprocess.run(args, capture_output=True, text=True, cwd=ROOT)
    try:
        data = json.loads(p.stdout)
    except ValueError:
        data = {"ok": False, "error": (p.stdout + p.stderr).strip()[:500]}
    if check and p.returncode != 0:
        raise RuntimeError(f"Fixture {cmd} fehlgeschlagen: {json.dumps(data, ensure_ascii=False)}")
    return data


def db_rows(state, table_name, sent=True):
    """Bestellzeilen eines Testtisches. sent=True: nur abgeschickte (ohne Entwürfe im Warenkorb)."""
    rows = fixture("rows", state)["rows"]
    rows = [r for r in rows if r["tischnummer"] == TABLE_NO[table_name] and r["is_deleted"] in ("0", None)]
    return [r for r in rows if r["bestellt"] == "1"] if sent else [r for r in rows if r["bestellt"] != "1"]


# ---------------------------------------------------------------------------
# Messung einer Aufgabe
# ---------------------------------------------------------------------------
class Scenario:
    def __init__(self, run, sid, title, page):
        self.run, self.page = run, page
        self.data = {"id": sid, "title": title, "ok": True, "checks": [], "metrics": {}, "notes": []}
        self.taps = self.chars = 0
        self.scroll = 0.0
        self.feedback = []
        run["scenarios"].append(self.data)
        print(f"\n▶ {title}")

    def check(self, name, ok, detail=""):
        self.data["checks"].append({"name": name, "ok": bool(ok), "detail": str(detail)})
        if not ok:
            self.data["ok"] = False
        print(f"  [{'OK  ' if ok else 'FAIL'}] {name}" + (f" – {detail}" if detail else ""))
        return ok

    def stable_box(self, loc):
        """Position erst lesen, wenn das Element ruht (Bodensheets fahren animiert herein)."""
        prev = None
        for _ in range(30):
            try:
                box = loc.bounding_box(timeout=3000)
            except Exception:
                return prev
            if box and prev and abs(box["y"] - prev["y"]) < 0.5 and abs(box["x"] - prev["x"]) < 0.5:
                return box
            prev = box
            self.page.wait_for_timeout(40)
        return prev

    def tap(self, loc, timeout=8000):
        loc.wait_for(state="visible", timeout=timeout)
        box = self.stable_box(loc)
        vh = self.page.viewport_size["height"]
        if box:
            need = box["y"] + box["height"] - vh if box["y"] + box["height"] > vh else (-box["y"] if box["y"] < 0 else 0)
            if need > 0:
                self.scroll += need
                label = (loc.inner_text(timeout=1000) or "").strip().splitlines()
                self.data.setdefault("scrolls", []).append({"target": (label[0] if label else "?")[:40], "px": round(need)})
        if self.page.viewport_size["width"] < 600:  # Handy-Kontext mit Touch
            loc.tap(timeout=timeout)
        else:
            loc.click(timeout=timeout)
        self.taps += 1

    def type(self, loc, text):
        self.tap(loc)
        loc.fill(text)
        self.chars += len(text)

    def last_feedback(self):
        """Millisekunden vom letzten Tipp bis zur ersten Änderung am Bildschirm (None = keine)."""
        self.page.wait_for_timeout(50)
        v = self.page.evaluate("window.__ux && window.__ux.fb.length ? window.__ux.fb[window.__ux.fb.length - 1] : null")
        pending = self.page.evaluate("window.__ux ? window.__ux.pending : false")
        return None if pending else v

    def finish(self, **metrics):
        m = self.data["metrics"]
        m["taps"], m["chars"], m["scroll_px"] = self.taps, self.chars, round(self.scroll)
        m["klm_s"] = round(self.taps * KLM_TAP_S + self.chars * KLM_CHAR_S + self.scroll / 1000 * KLM_SCROLL_S_PER_1000PX, 1)
        if self.feedback:
            m["feedback_ms"] = round(max(self.feedback))
        for k, v in metrics.items():
            if v is not None:
                m[k] = round(v)


def audit(run, page, screen, shots):
    if screen in run["audits"]:
        return
    page.wait_for_timeout(300)
    res = page.evaluate(AUDIT_JS, MIN_TARGET_PX)
    res["viewport"] = f'{page.viewport_size["width"]}×{page.viewport_size["height"]}'
    if shots:
        fn = re.sub(r"[^a-z0-9]+", "_", screen.lower()).strip("_") + ".jpg"
        page.screenshot(path=os.path.join(shots, fn), type="jpeg", quality=70)
        res["shot"] = fn
    run["audits"][screen] = res
    counts = ", ".join(f"{AUDIT_KINDS[k]}: {len(res[k])}" for k in AUDIT_KINDS if res[k])
    print(f"  ◎ Prüfung „{screen}“ – {counts or 'keine Befunde'}")


# ---------------------------------------------------------------------------
# Browser
# ---------------------------------------------------------------------------
def new_context(browser, base, user, pw, mobile=True, errors=None, tablet=False):
    opts = dict(locale="de-AT", service_workers="block")
    if tablet:  # Kassa: Tablet quer mit Touch
        opts.update(viewport={"width": 1280, "height": 800}, has_touch=True)
    elif mobile:
        opts.update(viewport={"width": 390, "height": 844}, device_scale_factor=2, is_mobile=True, has_touch=True)
    else:
        opts.update(viewport={"width": 1280, "height": 800})
    ctx = browser.new_context(**opts)
    ctx.add_init_script(INIT_JS)
    r = ctx.request.post(base + "/api/v1/auth.php", data=json.dumps({"action": "login", "username": user, "password": pw}),
                         headers={"Content-Type": "application/json"})
    if not r.ok:
        sys.exit(f"Login fehlgeschlagen (HTTP {r.status}) – FF_UI_USER/FF_UI_PASS prüfen.")
    # Drucker-Routen nie aus dem Browser erreichen (zusätzlich zum Preflight)
    ctx.route(re.compile(r".*(direktverkauf_abholbon_thermo_enqueue|socket_print_test_api)\.php.*"),
              lambda route: route.fulfill(status=200, content_type="application/json", body='{"ok":true}'))
    return ctx


def watch_errors(page, sink, ignore=()):
    page.on("pageerror", lambda e: sink.append(str(e)[:200]))

    def on_console(msg):
        if msg.type == "error" and not any(i in msg.text for i in ignore):
            sink.append(msg.text[:200])
    page.on("console", on_console)


class Waiter:
    """Bedienschritte der Kellner-App (pilot/index.html)."""

    def __init__(self, page):
        self.page = page

    def mark(self):
        """Position im Meldungsprotokoll merken (Meldungen ersetzen sich gegenseitig)."""
        return self.page.evaluate("window.__ux.toasts.length")

    def toasts(self, since=0):
        return self.page.evaluate("(n) => window.__ux.toasts.slice(n)", since)

    def wait_toast(self, pattern, since=0, timeout=15000):
        self.page.wait_for_function("([n, re]) => window.__ux.toasts.slice(n).some(t => new RegExp(re, 'i').test(t))",
                                    arg=[since, pattern], timeout=timeout)
        return next(t for t in self.toasts(since) if re.search(pattern, t, re.I)).replace("\n", " ")

    def toast_blocks(self):
        """Bedienelemente, deren Mitte gerade von einer Meldung abgedeckt wird (Tipp käme nicht an)."""
        return self.page.evaluate("""() => {
            const t = document.querySelector('.toast-msg'); if (!t) return [];
            const tr = t.getBoundingClientRect(), hit = [];
            for (const el of document.querySelectorAll('button, a[href], input, [role=button]')) {
                if (t.contains(el)) continue;
                const r = el.getBoundingClientRect();
                if (r.width < 1 || r.right < tr.left || r.left > tr.right || r.bottom < tr.top || r.top > tr.bottom) continue;
                const x = Math.min(Math.max(r.left + r.width / 2, tr.left + 1), tr.right - 1);
                const y = Math.min(Math.max(r.top + r.height / 2, tr.top + 1), tr.bottom - 1);
                const top = document.elementFromPoint(x, y);
                if (top && t.contains(top)) hit.push((el.innerText || el.title || el.className).trim().slice(0, 30));
            }
            return hit;
        }""")

    def clear_cart(self):
        """Warenkorb über das Minus der Karten leeren (Aufräumen nach einem Befund)."""
        for _ in range(20):
            minus = self.page.locator(".menu-card .card-mini-btn:not(.opt)").first
            if minus.count() == 0:
                break
            minus.tap()
            self.page.wait_for_timeout(150)

    def select_table(self, sc, name):
        p = self.page
        sc.tap(p.locator(".table-badge"))
        sc.type(p.locator(".modal-overlay input.text-input").first, name)
        sc.tap(p.locator(".modal-overlay .table-tile", has=p.locator(".table-tile-name", has_text=re.compile("^" + re.escape(name) + "$"))))
        p.locator(".table-badge.has-table", has_text=name).wait_for(timeout=8000)
        p.wait_for_timeout(250)  # Entwurf des Tisches lädt

    def card(self, item):
        title = self.page.locator(".card-title", has_text=re.compile("^" + re.escape(item[0]) + "$"))
        return self.page.locator(".menu-card", has=title).first

    def ensure_category(self, sc, item):
        btn = self.page.locator(".main-tab-btn", has_text=item[1]).first
        if "active" not in (btn.get_attribute("class") or ""):
            sc.tap(btn)

    def add(self, sc, item, qty=1):
        self.ensure_category(sc, item)
        for _ in range(qty):
            sc.tap(self.card(item))

    def add_with_note(self, sc, item, note):
        self.ensure_category(sc, item)
        sc.tap(self.card(item).locator(".card-mini-btn.opt"))
        sheet = self.page.locator(".options-sheet").last
        sc.type(sheet.locator("textarea.note-textarea").first, note)
        return sheet

    def open_review(self, sc):
        sc.tap(self.page.locator(".cart-sticky-btn"))
        self.page.locator(".order-summary-sheet").wait_for(timeout=5000)

    def submit_button(self):
        return self.page.locator(".order-summary-sheet button", has_text="Bestellung aufgeben")


# ---------------------------------------------------------------------------
# Szenarien
# ---------------------------------------------------------------------------
def guarded(run, page, shots, fn):
    """Eine Aufgabe ausführen; bricht sie ab, wird sie als nicht bestanden gezählt und die nächste läuft trotzdem."""
    n = len(run["scenarios"])
    try:
        fn()
    except Exception as e:
        msg = str(e).splitlines()[0][:300]
        if len(run["scenarios"]) > n:
            s = run["scenarios"][-1]
        else:
            s = {"id": fn.__name__, "title": fn.__name__, "ok": True, "checks": [], "metrics": {}, "notes": []}
            run["scenarios"].append(s)
        s["ok"] = False
        s["checks"].append({"name": "Ablauf", "ok": False, "detail": "Abbruch: " + msg})
        print(f"  [FAIL] Abbruch: {msg}")
        if shots:
            fn_shot = f"abbruch_{s['id']}.png"
            try:
                page.screenshot(path=os.path.join(shots, fn_shot))
                s["notes"].append(fn_shot)
            except Exception:
                pass
        try:
            page.context.set_offline(False)
            page.reload(wait_until="domcontentloaded")
            page.wait_for_timeout(1500)
        except Exception:
            pass


def run_waiter_and_station(run, browser, base, user, pw, state, shots):
    errors = []
    ctx = new_context(browser, base, user, pw, mobile=True)
    page = ctx.new_page()
    watch_errors(page, errors, ignore=("Failed to load resource", "net::ERR_INTERNET_DISCONNECTED"))
    page.on("dialog", lambda d: d.accept())
    w = Waiter(page)

    sctx = new_context(browser, base, user, pw, mobile=False)
    station = sctx.new_page()
    serr = []
    watch_errors(station, serr, ignore=("Failed to load resource",))
    station.goto(base + "/pilot/station.html", wait_until="domcontentloaded")
    station.locator(".station-header").wait_for(timeout=15000)

    t = time.perf_counter()
    page.goto(base + "/pilot/index.html", wait_until="domcontentloaded")
    page.locator(".menu-card").first.wait_for(timeout=20000)
    run["load"]["Kellner-App (schnelles Netz)"] = round((time.perf_counter() - t) * 1000)

    def order_standard():
        sc = Scenario(run, "order_standard", "Tisch wählen und Standardbestellung aufgeben (5 Positionen)", page)
        w.select_table(sc, T1)
        blocked = w.toast_blocks()
        sc.check("Meldung verdeckt keine Bedienelemente", not blocked,
                 ("blockiert: " + ", ".join(blocked)) if blocked else "")
        audit(run, page, "Kellner: Speisekarte", shots)
        w.add(sc, FOOD, 2)
        w.add(sc, FRIES, 1)
        w.add(sc, BEER, 2)
        count = page.locator(".cart-sticky-count")
        sc.check("Warenkorb zeigt 5 Positionen", count.count() == 1 and "5 Positionen" in count.inner_text(),
                 count.inner_text().strip() if count.count() else "kein Warenkorb")
        w.open_review(sc)
        audit(run, page, "Kellner: Bestellung prüfen", shots)
        mark = w.mark()
        t = time.perf_counter()
        sc.tap(w.submit_button())
        sc.feedback.append(sc.last_feedback() or 0)
        msg = w.wait_toast("erfolgreich|freigegeben", mark)
        wait_ms = (time.perf_counter() - t) * 1000
        sent_at = time.perf_counter()
        sc.check("Erfolgsmeldung sichtbar", True, msg)
        rows = db_rows(state, T1)
        sc.check("In der Datenbank genau 5 Zeilen", len(rows) == 5, f"{len(rows)} Zeilen")
        station_ms = None
        try:
            station.locator(".order-card", has_text=T1).first.wait_for(timeout=20000)
            station_ms = (time.perf_counter() - sent_at) * 1000 + wait_ms
            sc.check("Bestellung erscheint an der Station", True, f"{station_ms / 1000:.1f} s nach dem Tipp")
        except Exception:
            sc.check("Bestellung erscheint an der Station", False, "nach 20 s nicht sichtbar")
        sc.finish(wait_ms=wait_ms, station_ms=station_ms)

    def order_note():
        sc = Scenario(run, "order_note", "Artikel mit Sonderwunsch bestellen", page)
        sheet = w.add_with_note(sc, FRIES, "ohne Salz")
        audit(run, page, "Kellner: Optionen & Notiz", shots)
        sc.tap(sheet.locator(".sheet-footer .btn-primary-block").first)
        w.open_review(sc)
        sc.check("Notiz in der Zusammenfassung",
                 page.locator(".order-summary-sheet .summary-item-notes", has_text="ohne Salz").count() > 0)
        mark = w.mark()
        t = time.perf_counter()
        sc.tap(w.submit_button())
        sc.feedback.append(sc.last_feedback() or 0)
        w.wait_toast("erfolgreich|freigegeben", mark)
        wait_ms = (time.perf_counter() - t) * 1000
        rows = db_rows(state, T1)
        noted = [r for r in rows if "ohne Salz" in (r.get("note") or "")]
        sc.check("Notiz in der Datenbank", len(noted) == 1, f"{len(noted)} Zeilen mit Notiz, {len(rows)} gesamt")
        sc.finish(wait_ms=wait_ms)

    def double_tap():
        sc = Scenario(run, "double_tap", "Doppeltipp auf „Bestellung aufgeben“ erzeugt nur eine Bestellung", page)
        w.select_table(sc, T2)
        w.add(sc, RADLER, 1)
        w.open_review(sc)
        btn = w.submit_button()
        btn.wait_for()
        box = sc.stable_box(btn)
        vh = page.viewport_size["height"]
        if box["y"] + box["height"] > vh:
            sc.scroll += box["y"] + box["height"] - vh
            sc.data.setdefault("scrolls", []).append({"target": "Bestellung aufgeben", "px": round(box["y"] + box["height"] - vh)})
        btn.scroll_into_view_if_needed()
        box = sc.stable_box(btn)
        x, y = box["x"] + box["width"] / 2, box["y"] + box["height"] / 2
        mark = w.mark()
        page.touchscreen.tap(x, y)
        page.wait_for_timeout(250)  # typischer Abstand eines Doppeltipps (Daumen prellt nach)
        page.touchscreen.tap(x, y)
        sc.taps += 2
        try:
            w.wait_toast("erfolgreich|freigegeben", mark)
            sc.check("Erfolgsmeldung sichtbar", True)
        except Exception:
            sc.check("Erfolgsmeldung sichtbar", False, " | ".join(w.toasts(mark)) or "keine Meldung")
        page.wait_for_timeout(1500)
        rows = db_rows(state, T2)
        sc.check("Genau 1 Zeile abgeschickt", len(rows) == 1, f"{len(rows)} Zeilen")
        drafts = db_rows(state, T2, sent=False)
        sc.check("Kein ungewollter Entwurf am Tisch", not drafts, ", ".join(r["name"] for r in drafts))
        ghost = page.locator(".cart-sticky-count")
        sc.check("Zweiter Tipp landet nicht im nächsten Warenkorb", ghost.count() == 0,
                 ghost.inner_text().strip() if ghost.count() else "")
        if ghost.count():
            w.clear_cart()
        sc.finish()

    def offline():
        sc = Scenario(run, "offline", "Bestellung im Funkloch aufgeben, später automatisch nachsenden", page)
        w.select_table(sc, T3)
        ctx.set_offline(True)
        page.wait_for_timeout(300)
        sc.check("Offline-Hinweis erscheint", page.locator(".offline-banner").is_visible())
        w.add(sc, COLA, 2)
        w.open_review(sc)
        mark = w.mark()
        sc.tap(w.submit_button())
        sc.feedback.append(sc.last_feedback() or 0)
        try:
            msg = w.wait_toast("offline|lokal|gesichert", mark, 20000)
            sc.check("Meldung: lokal gesichert", True, msg)
        except Exception:
            sc.check("Meldung: lokal gesichert", False, " | ".join(w.toasts(mark)) or "keine Meldung")
        pending = page.evaluate("JSON.parse(localStorage.getItem('ff_pending_orders') || '[]').length")
        sc.check("Bestellung wartet im Gerät", pending == 1, f"{pending} wartend")
        sc.check("Wartende Bestellung im Banner sichtbar", page.locator(".offline-banner", has_text="wartend").count() > 0)
        audit(run, page, "Kellner: Offline", shots)
        mark = w.mark()
        t = time.perf_counter()
        ctx.set_offline(False)
        sync_ms = None
        try:
            w.wait_toast("übermittelt", mark, 30000)
            sync_ms = (time.perf_counter() - t) * 1000
            sc.check("Automatisch nachgesendet", True, f"{sync_ms / 1000:.1f} s nach Wiederverbindung")
        except Exception:
            sc.check("Automatisch nachgesendet", False, " | ".join(w.toasts(mark)) or "nach 30 s nicht übermittelt")
        page.wait_for_timeout(1000)
        rows = db_rows(state, T3)
        sc.check("Genau 2 Zeilen gespeichert (kein Duplikat)", len(rows) == 2, f"{len(rows)} Zeilen")
        sc.finish(sync_ms=sync_ms)

    def station_complete():
        sc = Scenario(run, "station_complete", "Station schließt die Bestellungen von UX-Test 1 ab", station)
        audit(run, station, "Station", shots)
        done = 0
        for _ in range(8):
            card = station.locator(".order-card", has_text=T1).first
            if card.count() == 0:
                station.wait_for_timeout(1500)
                if station.locator(".order-card", has_text=T1).count() == 0:
                    break
                continue
            sc.tap(card.locator(".act-btn-complete").first)
            sc.feedback.append(sc.last_feedback() or 0)
            done += 1
            station.wait_for_timeout(1200)
        sc.check("Karten abgeschlossen", done >= 1, f"{done} Karte(n)")
        station.wait_for_timeout(1500)
        rows = db_rows(state, T1)
        open_rows = [r for r in rows if r["ausgeliefert"] in ("0", None, "")]
        sc.check("Alle Zeilen ausgeliefert", rows and not open_rows, f"{len(open_rows)} von {len(rows)} offen")
        sc.finish()

    def pay():
        sc = Scenario(run, "pay", "Tisch UX-Test 1 komplett bar kassieren", page)
        w.select_table(sc, T1)
        sc.tap(page.locator(".nav-item-btn", has_text="Zahlen"))
        page.locator(".pay-sticky-main").wait_for(timeout=10000)
        audit(run, page, "Kellner: Zahlen", shots)
        sc.tap(page.locator(".pay-sticky-main"))
        page.locator(".modal-overlay .calc-amount-large").wait_for(timeout=5000)
        audit(run, page, "Kellner: Abrechnen-Dialog", shots)
        mark = w.mark()
        t = time.perf_counter()
        sc.tap(page.locator(".modal-overlay .sheet-footer .btn-primary-block").last)
        sc.feedback.append(sc.last_feedback() or 0)
        try:
            msg = w.wait_toast("erfolg|bezahlt|verbucht", mark)
            sc.check("Zahlung bestätigt", True, msg)
        except Exception:
            sc.check("Zahlung bestätigt", False, " | ".join(w.toasts(mark)) or "keine Meldung")
        wait_ms = (time.perf_counter() - t) * 1000
        rows = db_rows(state, T1)
        unpaid = [r for r in rows if not r.get("timestampBezahlung")]
        sc.check("Alle Zeilen bezahlt", rows and not unpaid, f"{len(unpaid)} von {len(rows)} offen")
        sc.tap(page.locator(".nav-item-btn", has_text="Bestellen"))
        sc.finish(wait_ms=wait_ms)

    for fn in (order_standard, order_note, double_tap, offline):
        guarded(run, page, shots, fn)
    guarded(run, station, shots, station_complete)
    guarded(run, page, shots, pay)

    run["js_errors"] += [f"Kellner: {e}" for e in errors] + [f"Station: {e}" for e in serr]
    ctx.close()
    sctx.close()


def dv_rows(state):
    return fixture("dv_rows", state)["rows"]


def run_kassa(run, browser, base, user, pw, state, shots):
    """Kassa (pilot/kassa.html) auf dem Tablet quer: kassiert wirklich (Tisch 999999), ohne Abholbon-Druck."""
    errors = []
    ctx = new_context(browser, base, user, pw, tablet=True)
    # Nie drucken: Abholbon-Modus „kein Abholbon“, leerer Bon beim Start
    ctx.add_init_script("try { localStorage.setItem('ff_kassa_print_mode', 'none'); localStorage.removeItem('ff_kassa_cart_v1'); } catch (e) {}")
    page = ctx.new_page()
    page.on("dialog", lambda d: d.accept())
    watch_errors(page, errors)
    t = time.perf_counter()
    page.goto(base + "/pilot/kassa.html", wait_until="domcontentloaded")
    page.locator(".kassa-tile-main").first.wait_for(timeout=20000)
    run["load"]["Kassa (Tablet)"] = round((time.perf_counter() - t) * 1000)

    def tile(item):
        return page.locator(".kassa-tile", has=page.locator(".kassa-tile-name", has_text=re.compile("^" + re.escape(item[0]) + "$"))).first

    def ensure_type(sc, item):
        btn = page.locator(".kassa-type-btn", has_text="Getränke" if item[1] == "Getränk" else "Speisen").first
        if "active" not in (btn.get_attribute("class") or ""):
            sc.tap(btn)

    def money(text):
        m = re.search(r"(\d+(?:\.\d{3})*,\d{2})", text or "")
        return float(m.group(1).replace(".", "").replace(",", ".")) if m else None

    # 1) Bon mit 2 Bier + 1 Speise, Gast gibt 20 € + 10 €
    sc = Scenario(run, "kassa_cash", "Kassa: 2 Bier + Bratwurst bar kassieren, Gast gibt 20 € + 10 €", page)
    before = len(dv_rows(state))
    ensure_type(sc, BEER)
    sc.tap(tile(BEER).locator(".kassa-tile-main"))
    sc.tap(tile(BEER).locator(".kassa-tile-main"))
    cnt = tile(BEER).locator(".kassa-count")
    cnt_text = cnt.inner_text().strip() if cnt.count() else "kein Zähler"
    sc.check("Anzahl am Artikel sichtbar", cnt_text == "2×", cnt_text)
    ensure_type(sc, FOOD)
    sc.tap(tile(FOOD).locator(".kassa-tile-main"))
    total = money(page.locator(".kassa-pay .kassa-total-val").inner_text())
    pay = page.locator(".kassa-pay")
    sc.tap(pay.locator(".cash-note", has_text="20 €").first)
    sc.tap(pay.locator(".cash-note", has_text="10 €").first)
    change = money(pay.locator(".calc-change-val").inner_text())
    expect = round(30 - (total or 0), 2)
    sc.check("Rückgeld stimmt", change is not None and abs(change - expect) < 0.005, f"{change} statt {expect} (Summe {total})")
    audit(run, page, "Kassa: Bon & Bezahlen", shots)
    sc.tap(page.locator(".kassa-pay-btn"))
    try:
        page.locator(".kassa-result").wait_for(timeout=15000)
        bon = page.locator(".kassa-result-bon strong").inner_text().strip().lstrip("#")
        sc.check("Bon-Nummer angezeigt", bool(re.match(r"^\d{2}-\d{3}$", bon)), bon)
    except Exception:
        bon = ""
        sc.check("Bon-Nummer angezeigt", False, "kein Ergebnis-Fenster")
    audit(run, page, "Kassa: Bon bezahlt", shots)
    rows = [r for r in dv_rows(state)[before:] if r["is_deleted"] in ("0", None)]
    sc.check("3 Zeilen bezahlt mit dieser Bon-Nummer", len(rows) == 3 and all(r["bon_id"] == bon and r["timestampBezahlung"] not in ("", None, "0000-00-00 00:00:00") for r in rows),
             f"{len(rows)} Zeilen, Bons {sorted({r['bon_id'] for r in rows})}")
    booked = round(sum(float(r["betrag"]) for r in rows), 2)
    sc.check("Gebuchte Summe = angezeigte Summe", total is not None and abs(booked - total) < 0.005, f"{booked} / {total}")
    sc.tap(page.locator(".kassa-result .btn-primary-block"))
    sc.check("Bon danach leer", page.locator(".kassa-line").count() == 0)
    sc.finish()

    # 2) Historie
    sc = Scenario(run, "kassa_history", "Kassa: Bon in der Historie finden", page)
    sc.tap(page.locator(".kassa-hbtn", has_text="Historie"))
    try:
        page.locator(".kassa-hist-bon").first.wait_for(timeout=8000)
        found = page.locator(".kassa-hist-bon", has_text="#" + bon).count() > 0 if bon else False
    except Exception:
        found = False
    sc.check("Bon steht in der Historie", found, bon)
    audit(run, page, "Kassa: Historie", shots)
    sc.tap(page.locator(".kassa-history .sheet-close-btn"))
    sc.finish()

    # 3) Antwort geht verloren (WLAN weg nach dem Absenden): zweiter Tipp darf nicht doppelt buchen
    sc = Scenario(run, "kassa_lost_reply", "Kassa: Antwort geht verloren – nochmal tippen bucht nicht doppelt", page)
    before = len(dv_rows(state))
    ensure_type(sc, WATER)
    sc.tap(tile(WATER).locator(".kassa-tile-main"))
    drop = {"n": 0}

    def lose_reply(route):
        if route.request.method == "POST" and drop["n"] == 0:
            drop["n"] += 1
            route.fetch()          # Server bucht …
            return route.abort()   # … aber die Antwort kommt nie an
        return route.continue_()
    page.route("**/api/v1/direct_sale.php*", lose_reply)
    mark = page.evaluate("window.__ux.toasts.length")
    sc.tap(page.locator(".kassa-pay-btn"))
    page.wait_for_timeout(1500)
    kept = page.locator(".kassa-line").count() > 0
    sc.check("Bon bleibt nach Fehler offen", kept, " | ".join(page.evaluate("(n) => window.__ux.toasts.slice(n)", mark)))
    sc.tap(page.locator(".kassa-pay-btn"))
    try:
        page.locator(".kassa-result").wait_for(timeout=15000)
        ok = True
    except Exception:
        ok = False
    sc.check("Zweiter Tipp schließt den Bon ab", ok)
    page.unroute("**/api/v1/direct_sale.php*")
    rows = [r for r in dv_rows(state)[before:] if r["is_deleted"] in ("0", None)]
    sc.check("Genau 1 Zeile gebucht (kein Duplikat)", len(rows) == 1, f"{len(rows)} Zeilen")
    if page.locator(".kassa-result").count():
        sc.tap(page.locator(".kassa-result .btn-primary-block"))
    sc.finish()

    run["js_errors"] += [f"Kassa: {e}" for e in errors]
    ctx.close()

    # Handy hochkant: Bon als Seitenpanel (nur Bildschirm-Prüfung)
    mctx = new_context(browser, base, user, pw, mobile=True)
    mctx.add_init_script("try { localStorage.setItem('ff_kassa_print_mode', 'none'); localStorage.removeItem('ff_kassa_cart_v1'); } catch (e) {}")
    mp = mctx.new_page()
    mp.goto(base + "/pilot/kassa.html", wait_until="domcontentloaded")
    mp.locator(".kassa-tile-main").first.wait_for(timeout=20000)
    mp.locator(".kassa-tile-main:not([disabled])").first.tap()
    audit(run, mp, "Kassa: Handy Artikel", shots)
    mp.locator(".kassa-mobile-bar").tap()
    mp.wait_for_timeout(400)
    audit(run, mp, "Kassa: Handy Bon", shots)
    mctx.close()


def run_rejected(run, browser, base, user, pw, state, shots):
    """Server lehnt ab (z. B. ausverkauft): Das darf nicht wie ein Funkloch behandelt werden."""
    ctx = new_context(browser, base, user, pw, mobile=True)
    page = ctx.new_page()
    page.on("dialog", lambda d: d.accept())
    w = Waiter(page)
    page.goto(base + "/pilot/index.html", wait_until="domcontentloaded")
    page.locator(".menu-card").first.wait_for(timeout=20000)
    sc = Scenario(run, "rejected", "Server lehnt Bestellung ab (Artikel ausverkauft)", page)
    w.select_table(sc, T4)
    w.add(sc, FRIES, 1)
    w.open_review(sc)

    def reject(route):
        if route.request.method == "POST":
            return route.fulfill(status=409, content_type="application/json",
                                 body=json.dumps({"ok": False, "error": "sold_out", "message": "Pommes Frites ist ausverkauft."}))
        return route.continue_()
    ctx.route("**/api/v1/order.php*", reject)
    mark = w.mark()
    sc.tap(w.submit_button())
    sc.feedback.append(sc.last_feedback() or 0)
    page.wait_for_timeout(1500)
    shown = " | ".join(w.toasts(mark))
    sc.check("Grund der Ablehnung wird angezeigt", "ausverkauft" in shown.lower(), shown or "keine Meldung")
    pending = page.evaluate("JSON.parse(localStorage.getItem('ff_pending_orders') || '[]').length")
    sc.check("Nicht als Offline-Bestellung zurückgehalten", pending == 0, f"{pending} wartend")
    cart_kept = page.locator(".cart-sticky-bar").count() > 0 or page.locator(".order-summary-sheet").count() > 0
    sc.check("Warenkorb bleibt zum Korrigieren erhalten", cart_kept)
    audit(run, page, "Kellner: Fehler beim Abschicken", shots)
    sc.finish()
    page.evaluate("localStorage.removeItem('ff_pending_orders')")
    ctx.close()


def run_slow_network(run, browser, base, user, pw, state, shots):
    """Festzelt-WLAN: hohe Latenz, wenig Bandbreite."""
    ctx = new_context(browser, base, user, pw, mobile=True)
    page = ctx.new_page()
    page.on("dialog", lambda d: d.accept())
    cdp = ctx.new_cdp_session(page)
    cdp.send("Network.enable")
    cdp.send("Network.emulateNetworkConditions", {"offline": False, "latency": 400,
                                                   "downloadThroughput": 400 * 1024 / 8, "uploadThroughput": 200 * 1024 / 8})
    w = Waiter(page)
    sc = Scenario(run, "slow_network", "Bestellen bei schwachem WLAN (400 ms Latenz, 400 kbit/s)", page)
    t = time.perf_counter()
    page.goto(base + "/pilot/index.html", wait_until="domcontentloaded", timeout=90000)
    page.locator(".menu-card").first.wait_for(timeout=90000)
    load_ms = (time.perf_counter() - t) * 1000
    sc.check("Speisekarte lädt in unter 10 s", load_ms < 10000, f"{load_ms / 1000:.1f} s")
    w.select_table(sc, T3)
    w.add(sc, WATER, 1)  # direkt nach der Tischwahl, während der Tisch-Entwurf noch lädt
    try:
        page.locator(".cart-sticky-btn").wait_for(timeout=4000)
        page.wait_for_timeout(1500)  # Entwurfsantwort abwarten: überschreibt sie den Warenkorb?
        kept = page.locator(".cart-sticky-btn").count() > 0
    except Exception:
        kept = False
    if not sc.check("Artikel direkt nach Tischwahl bleibt im Warenkorb", kept,
                    "" if kept else "Warenkorb vom nachladenden Tisch-Entwurf überschrieben"):
        sc.finish(load_ms=load_ms)
        run["load"]["Kellner-App (schwaches WLAN)"] = round(load_ms)
        ctx.close()
        return
    w.open_review(sc)
    btn = w.submit_button()
    before = btn.inner_text().strip()
    mark = w.mark()
    t = time.perf_counter()
    sc.tap(btn)
    page.wait_for_timeout(250)
    sc.feedback.append(sc.last_feedback() or 0)
    progress = page.evaluate("""([before, mark]) => {
        const b = [...document.querySelectorAll('.order-summary-sheet button')].find(x => x.disabled || /Bestellung|sende/i.test(x.innerText));
        const changed = !!b && b.innerText.trim() !== before;
        const spin = [...document.querySelectorAll('[class*=spin],[class*=loading],[aria-busy=true]')].some(e => e.offsetParent);
        return changed || spin || window.__ux.toasts.length > mark;  // nur neue Meldungen zählen
    }""", [before, mark])
    sc.check("Sichtbare Ladeanzeige nach dem Tipp", progress, "Text/Spinner/Meldung innerhalb 250 ms" if progress else "nur deaktiviert, kein sichtbarer Hinweis")
    try:
        w.wait_toast("erfolgreich|freigegeben", mark, 30000)
        ok = True
    except Exception:
        ok = False
    wait_ms = (time.perf_counter() - t) * 1000
    sc.check("Bestellung kommt an", ok, f"{wait_ms / 1000:.1f} s")
    rows = db_rows(state, T3)
    sc.check("Genau 1 neue Zeile (insgesamt 3 an UX-Test 3)", len(rows) == 3, f"{len(rows)} Zeilen")
    sc.finish(wait_ms=wait_ms, load_ms=load_ms)
    run["load"]["Kellner-App (schwaches WLAN)"] = round(load_ms)
    ctx.close()


# ---------------------------------------------------------------------------
# Lauf
# ---------------------------------------------------------------------------
def git_info():
    try:
        rev = subprocess.run(["git", "rev-parse", "--short", "HEAD"], capture_output=True, text=True, cwd=ROOT).stdout.strip()
        dirty = subprocess.run(["git", "status", "--porcelain", "--", "pilot", "api", "include"], capture_output=True, text=True, cwd=ROOT).stdout.strip()
        return rev + (" + lokale Änderungen" if dirty else "")
    except OSError:
        return ""


def run_tests(args):
    from playwright.sync_api import sync_playwright
    user, pw = os.environ.get("FF_UI_USER"), os.environ.get("FF_UI_PASS")
    if not user or not pw:
        sys.exit("Bitte FF_UI_USER und FF_UI_PASS setzen (Zugangsdaten nie in den Code schreiben).")
    pre = fixture("preflight", check=False)
    if not pre.get("ok"):
        sys.exit("ABBRUCH vor dem Test (nichts gespeichert): " + json.dumps(pre, ensure_ascii=False)
                 + "\nDruck-Clients beenden bzw. Testreste aufräumen, dann erneut starten.")
    stamp = datetime.datetime.now().strftime("%Y%m%d-%H%M%S")
    name = f"{args.label or 'lauf'}-{stamp}"
    out = os.path.expanduser(args.out)
    shots = os.path.join(out, name)
    os.makedirs(shots, exist_ok=True)
    state = os.path.join(shots, "db_state.json")
    run = {"label": args.label or "Lauf", "started": datetime.datetime.now().isoformat(timespec="seconds"),
           "base": args.base, "code": git_info(), "scenarios": [], "audits": {}, "load": {}, "js_errors": [],
           "shots_dir": name}
    fixture("setup", state)
    try:
        with sync_playwright() as p:
            br = p.chromium.launch()
            for fn in (run_waiter_and_station, run_rejected, run_slow_network, run_kassa):
                try:
                    fn(run, br, args.base, user, pw, state, shots)
                except Exception as e:  # ein Szenario-Abbruch darf die anderen nicht verhindern
                    run["scenarios"].append({"id": fn.__name__, "title": f"Abbruch in {fn.__name__}", "ok": False,
                                             "checks": [{"name": "Ablauf", "ok": False, "detail": str(e).splitlines()[0][:300]}],
                                             "metrics": {}, "notes": []})
                    print(f"  [FAIL] Abbruch: {str(e).splitlines()[0][:300]}")
            br.close()
    finally:
        run["cleanup"] = fixture("cleanup", state, check=False)
    c = run["cleanup"]
    print(f"\nAufgeräumt: {sum(c.get('deleted', {}).values())} Zeilen gelöscht, Einstellungen zurückgesetzt: "
          f"{', '.join(c.get('settings_restored', [])) or '—'}")
    if not c.get("ok"):
        print("WARNUNG: Datenbank nicht im Ausgangszustand: " + json.dumps(c, ensure_ascii=False))
    path = os.path.join(out, name + ".json")
    with open(path, "w", encoding="utf-8") as f:
        json.dump(run, f, ensure_ascii=False, indent=2)
    passed = sum(1 for s in run["scenarios"] if s["ok"])
    findings = sum(len(a[k]) for a in run["audits"].values() for k in AUDIT_KINDS)
    print(f"\n{passed}/{len(run['scenarios'])} Szenarien bestanden · {findings} Befunde in {len(run['audits'])} Bildschirmen")
    print(f"Ergebnis: {path}")
    if args.report:
        write_report([run], args.report, [path])
    return 0 if passed == len(run["scenarios"]) and c.get("ok") else 1


# ---------------------------------------------------------------------------
# Bericht (eigenständige HTML-Datei, Vorher/Nachher)
# ---------------------------------------------------------------------------
def fmt(key, v):
    if v is None:
        return "—"
    unit = METRICS[key][1] if key in METRICS else ""
    if unit == "ms":
        return f"{v / 1000:.1f} s".replace(".", ",") if v >= 1000 else f"{v:.0f} ms"
    if unit == "px":
        return f"{v:.0f} px"
    if unit == "s":
        return f"{v:.1f} s".replace(".", ",")
    return f"{v:g}"


def delta_html(key, a, b, lower_better=True):
    """Veränderung von a (vorher) zu b (nachher) als farbiges Kästchen."""
    if a is None or b is None:
        return ""
    unit = METRICS[key][1] if key in METRICS else ""
    if a == b:
        return '<span class="d same">±0</span>'
    if unit == "ms" and abs(b - a) < 100:  # Netz-Rauschen, keine echte Veränderung
        return f'<span class="d same">≈ {abs(b - a):.0f} ms</span>'
    better = (b < a) if lower_better else (b > a)
    sign = "−" if b < a else "+"
    diff = abs(b - a)
    if unit == "ms":
        txt = f"{diff / 1000:.1f} s".replace(".", ",") if diff >= 1000 else f"{diff:.0f} ms"
    elif unit == "s":
        txt = f"{diff:.1f} s".replace(".", ",")
    elif unit == "px":
        txt = f"{diff:.0f} px"
    else:
        txt = f"{diff:g}"
    return f'<span class="d {"good" if better else "bad"}">{sign}{txt}</span>'


def audit_total(run, kind=None):
    kinds = [kind] if kind else list(AUDIT_KINDS)
    return sum(len(a.get(k, [])) for a in run["audits"].values() for k in kinds)


REPORT_CSS = """
/* Layout: eine Spalte, Zusammenfassung vor Detail; Ampel-Farben nur für besser/schlechter */
:root{
  --bg:#f5f6f4;--surface:#ffffff;--ink:#1b1f1d;--muted:#5d655f;--line:#dfe3de;--chip:#eef1ed;
  --accent:#b3261e;--good:#1c6b3a;--good-bg:#e1f2e6;--bad:#a32019;--bad-bg:#fbe7e5;
  --display:"Space Grotesk",ui-sans-serif,system-ui,sans-serif;--text:"Inter",ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif;
}
@media (prefers-color-scheme:dark){:root:not([data-theme="light"]){
  --bg:#141715;--surface:#1c201e;--ink:#e8ebe8;--muted:#a2aaa4;--line:#2f3532;--chip:#262b28;
  --accent:#f0857c;--good:#7fd69a;--good-bg:#1b3324;--bad:#ff9b92;--bad-bg:#3b1d1a;color-scheme:dark}}
:root[data-theme="dark"]{
  --bg:#141715;--surface:#1c201e;--ink:#e8ebe8;--muted:#a2aaa4;--line:#2f3532;--chip:#262b28;
  --accent:#f0857c;--good:#7fd69a;--good-bg:#1b3324;--bad:#ff9b92;--bad-bg:#3b1d1a;color-scheme:dark}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.55 var(--text);
  padding-left:max(16px,env(safe-area-inset-left,0px));padding-right:max(16px,env(safe-area-inset-right,0px));padding-block:32px 72px}
main{max-width:1060px;margin:0 auto;display:grid;gap:12px}
h1,h2{font-family:var(--display);text-wrap:balance;letter-spacing:-.01em;margin:0}
h1{font-size:clamp(1.6rem,4vw,2.2rem);line-height:1.15}
h2{font-size:1.2rem;margin-top:28px}
.eyebrow{font-size:.75rem;letter-spacing:.08em;text-transform:uppercase;color:var(--accent);font-weight:600}
.sub{color:var(--muted);margin:0;max-width:72ch}
.tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;margin-top:8px}
.tile{background:var(--surface);border:1px solid var(--line);border-radius:10px;padding:14px 16px;display:grid;gap:2px}
.tile .k{color:var(--muted);font-size:.85rem}
.tile .v{font-family:var(--display);font-size:1.9rem;font-weight:600;font-variant-numeric:tabular-nums;line-height:1.2}
.tile .was{color:var(--muted);font-size:.85rem;font-variant-numeric:tabular-nums}
.wrap{overflow-x:auto;background:var(--surface);border:1px solid var(--line);border-radius:10px}
table{border-collapse:collapse;width:100%;font-variant-numeric:tabular-nums}
th,td{text-align:left;padding:10px 14px;border-bottom:1px solid var(--line);vertical-align:top}
th{font-size:.78rem;color:var(--muted);font-weight:600;white-space:nowrap;letter-spacing:.02em}
tr:last-child td{border-bottom:0}
td.num{white-space:nowrap}
.mets{display:grid;gap:2px;font-size:.88rem}.mets div{white-space:nowrap}
.d{font-size:.78rem;font-weight:600;padding:1px 7px;border-radius:999px;white-space:nowrap;margin-left:6px}
.d.good{color:var(--good);background:var(--good-bg)}.d.bad{color:var(--bad);background:var(--bad-bg)}.d.same{color:var(--muted);background:var(--chip)}
.pill{display:inline-block;font-size:.78rem;font-weight:600;padding:2px 9px;border-radius:999px;white-space:nowrap}
.pill.ok{color:var(--good);background:var(--good-bg)}.pill.fail{color:var(--bad);background:var(--bad-bg)}
.arrow{color:var(--muted);margin:0 4px}
.checks{margin:6px 0 0;padding:0;list-style:none;font-size:.85rem;color:var(--muted);display:grid;gap:2px}
.checks li.fail{color:var(--bad)}
.scrolls{font-size:.8rem;color:var(--muted);margin-top:6px}
details{background:var(--surface);border:1px solid var(--line);border-radius:10px;padding:10px 14px}
details+details{margin-top:8px}
summary{cursor:pointer;font-weight:600}
summary:focus-visible{outline:2px solid var(--accent);outline-offset:3px;border-radius:4px}
.ex{font-size:.85rem;color:var(--muted);margin:8px 0 0;padding-left:18px}
code{background:var(--chip);padding:0 5px;border-radius:4px;font-size:.82em}
.changes{display:grid;gap:10px;grid-template-columns:repeat(auto-fit,minmax(280px,1fr))}
.change{background:var(--surface);border:1px solid var(--line);border-radius:10px;padding:14px 16px;display:grid;gap:4px;align-content:start}
.change b{font-family:var(--display);font-weight:600}
.change span{color:var(--muted);font-size:.9rem}
.change .tag{font-size:.72rem;letter-spacing:.06em;text-transform:uppercase;font-weight:600}
.change .tag.fix{color:var(--good)}.change .tag.trade{color:var(--bad)}.change .tag.open{color:var(--muted)}
.shots{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-top:10px}
.shots figure{margin:0;display:grid;gap:4px}
.shots img{width:100%;height:auto;border:1px solid var(--line);border-radius:8px;display:block}
.shots figcaption{font-size:.78rem;color:var(--muted)}
.note{color:var(--muted);font-size:.85rem;max-width:80ch}
"""


def _img(run_dir, run, name):
    """Screenshot als data-URI (falls vorhanden)."""
    import base64
    if not run_dir or not name:
        return ""
    p = os.path.join(run_dir, run.get("shots_dir", ""), name)
    if not os.path.isfile(p):
        return ""
    mime = "image/jpeg" if p.endswith(".jpg") else "image/png"
    with open(p, "rb") as f:
        return f"data:{mime};base64," + base64.b64encode(f.read()).decode()


def write_report(runs, path, sources=(), notes=None, fragment=False):
    """HTML-Bericht. Mit zwei Läufen: Vorher/Nachher. fragment=True: ohne <html>-Gerüst (für Artifacts)."""
    before, after = (runs[0], runs[-1]) if len(runs) > 1 else (None, runs[0])
    dirs = [os.path.dirname(os.path.abspath(s)) for s in sources] if sources else []
    bdir, adir = (dirs[0] if before and dirs else None), (dirs[-1] if dirs else None)
    E = html.escape
    out = []
    head = ("<title>Usability-Vergleich Bestellsystem</title>"
            "<meta name=\"claude:viewport-fit-sides\" content=\"cover\">"
            "<link rel=\"preconnect\" href=\"https://fonts.googleapis.com\">"
            "<link rel=\"stylesheet\" href=\"https://fonts.googleapis.com/css2?family=Inter:wght@400;600&family=Space+Grotesk:wght@500;600&display=swap\">"
            f"<style>{REPORT_CSS}</style>")
    if fragment:
        out.append(head)
    else:
        out.append("<!doctype html><html lang=\"de\"><head><meta charset=\"utf-8\">"
                   "<meta name=\"viewport\" content=\"width=device-width,initial-scale=1,viewport-fit=cover\">" + head + "</head><body>")
    out.append("<main>")
    out.append("<div class='eyebrow'>Kellner-App &amp; Station · Test im echten Browser</div>")
    out.append(f"<h1>{'Usability vorher / nachher' if before else 'Usability-Test'}</h1>")
    when = " · ".join(E(f"{r['label']}: {r['started'][:16].replace('T', ' ')} (Code {r.get('code') or '?'})")
                      for r in ([before] if before else []) + [after])
    out.append(f"<p class='sub'>Acht Aufgaben aus dem Festbetrieb, ausgeführt wie ein Kellner am Handy (390×844 px, Touch) und an der "
               f"Küchen-/Schankstation (1280×800 px), mit echten Bestellungen auf den Testtischen UX-Test 1–4. {when}</p>")

    def passed(r):
        return sum(1 for s in r["scenarios"] if s["ok"])

    def total(r, key):
        return round(sum(s["metrics"].get(key, 0) for s in r["scenarios"]), 1)

    def tile(label, b, a, key=None, lower=True, unit=""):
        was = ""
        if before is not None:
            d = delta_html(key or "", b, a, lower) if isinstance(a, (int, float)) and isinstance(b, (int, float)) else ""
            was = f"<div class='was'>vorher {E(str(b))}{unit} {d}</div>"
        return f"<div class='tile'><div class='k'>{E(label)}</div><div class='v'>{E(str(a))}{unit}</div>{was}</div>"

    out.append("<div class='tiles'>")
    out.append(tile("Aufgaben bestanden", f"{passed(before)}/{len(before['scenarios'])}" if before else None,
                    f"{passed(after)}/{len(after['scenarios'])}"))
    out.append(tile("Befunde der Bildschirm-Prüfung", audit_total(before) if before else None, audit_total(after)))
    out.append(tile("Tipps für alle Aufgaben", total(before, "taps") if before else None, total(after, "taps")))
    out.append(tile("Scrollweg gesamt", round(total(before, "scroll_px")) if before else None, round(total(after, "scroll_px")),
                    key="scroll_px", unit=" px"))
    out.append("</div>")

    if notes:
        out.append("<h2>Was geändert wurde</h2><div class='changes'>")
        tags = {"fix": "Behoben", "trade": "Kompromiss", "open": "Offen"}
        for n in notes:
            kind = n.get("kind", "fix")
            out.append(f"<div class='change'><span class='tag {E(kind)}'>{E(tags.get(kind, kind))}</span>"
                       f"<b>{E(n['title'])}</b><span>{E(n.get('detail', ''))}</span></div>")
        out.append("</div>")

    # Aufgaben
    out.append("<h2>Aufgaben</h2><div class='wrap'><table><tr><th>Aufgabe und Prüfungen</th><th>Ergebnis</th><th>Messwerte</th></tr>")
    bmap = {s["id"]: s for s in (before["scenarios"] if before else [])}
    for s in after["scenarios"]:
        b = bmap.get(s["id"])
        pill = lambda ok: f"<span class='pill {'ok' if ok else 'fail'}'>{'bestanden' if ok else 'nicht bestanden'}</span>"
        status = (pill(b["ok"]) + "<span class='arrow'>→</span>" if b is not None else "") + pill(s["ok"])
        bchecks = {c["name"]: c for c in (b["checks"] if b else [])}
        lis = []
        for c in s["checks"]:
            prev = bchecks.get(c["name"])
            was = " (vorher ✗)" if prev is not None and not prev["ok"] and c["ok"] else ""
            lis.append(f"<li class='{'ok' if c['ok'] else 'fail'}'>{'✓' if c['ok'] else '✗'} {E(c['name'])}"
                       f"{(' – ' + E(c['detail'])) if c['detail'] else ''}{E(was)}</li>")
        # Prüfungen, die vorher fehlschlugen und nachher gar nicht mehr vorkommen, bleiben sonst unsichtbar
        for name, c in bchecks.items():
            if not c["ok"] and name not in {x["name"] for x in s["checks"]}:
                lis.append(f"<li class='ok'>vorher ✗ {E(name)} – {E(c['detail'])}</li>")
        mets = []
        for k, (label, _, lower) in METRICS.items():
            if k in s["metrics"] or (b and k in b["metrics"]):
                av, bv = s["metrics"].get(k), (b["metrics"].get(k) if b else None)
                mets.append(f"<div>{E(label)}: <b>{fmt(k, av)}</b>{delta_html(k, bv, av, lower) if b else ''}</div>")
        scr = ""
        if s.get("scrolls"):
            scr = "<div class='scrolls'>Scrollen für: " + ", ".join(E(f"{x['target']} ({x['px']} px)") for x in s["scrolls"]) + "</div>"
        out.append(f"<tr><td><b>{E(s['title'])}</b><ul class='checks'>{''.join(lis)}</ul></td><td>{status}</td>"
                   f"<td><div class='mets'>{''.join(mets)}</div>{scr}</td></tr>")
    out.append("</table></div>")
    out.append(f"<p class='note'>Geschätzte Bedienzeit nach dem Keystroke-Level-Modell: {KLM_TAP_S} s je Tipp, {KLM_CHAR_S} s je Zeichen, "
               f"{KLM_SCROLL_S_PER_1000PX} s je 1000 px Scrollen. „Erste Reaktion“ misst die Zeit vom Tipp bis zur ersten Änderung am Bildschirm; "
               "Zeiten unter 100 ms wirken sofort. Kleine Schwankungen bei Wartezeiten (± 100 ms) sind Netz-Rauschen.</p>")

    # Bildschirm-Prüfungen
    out.append("<h2>Prüfung je Bildschirm</h2><div class='wrap'><table><tr><th>Bildschirm</th>")
    out += [f"<th>{E(v)}</th>" for v in AUDIT_KINDS.values()]
    out.append("</tr>")
    screens = list(after["audits"].keys()) + [k for k in (before["audits"] if before else {}) if k not in after["audits"]]
    for scr_name in screens:
        a = after["audits"].get(scr_name, {})
        b = before["audits"].get(scr_name) if before else None
        cells = []
        for k in AUDIT_KINDS:
            av = len(a.get(k, []))
            bv = len(b.get(k, [])) if b is not None else None
            cells.append(f"<td class='num'>{av}{delta_html('n', bv, av) if b is not None else ''}</td>")
        out.append(f"<tr><td>{E(scr_name)}</td>{''.join(cells)}</tr>")
    out.append("</table></div>")
    out.append("<p class='note'>Grenzen: Tippflächen 44 px (Apple, WCAG 2.5.5), Kontrast 4,5:1 bzw. 3:1 für große Schrift (WCAG 2.2), "
               "Schrift 12 px. Gezählt wird je Element-Art und Text einmal.</p>")

    # Restbefunde
    rest = [(scr_name, k, e) for scr_name, a in after["audits"].items() for k in AUDIT_KINDS for e in a.get(k, [])]
    if rest:
        out.append("<h2>Was noch übrig ist</h2><details open><summary>"
                   f"{len(rest)} Befund{'e' if len(rest) != 1 else ''}</summary><ul class='ex'>")
        for scr_name, k, e in rest[:40]:
            extra = (f" {e['w']}×{e['h']} px" if "w" in e else "") + (f", Kontrast {e['ratio']}:1" if "ratio" in e else "") \
                + (f", {e['px']} px" if "px" in e else "")
            out.append(f"<li>{E(scr_name)}: {E(AUDIT_KINDS[k])} – <code>{E(e['sel'])}</code> {E(e.get('text') or '')}{E(extra)}</li>")
        out.append("</ul></details>")

    # Screenshots
    shot_names = [n for n in after["audits"] if after["audits"][n].get("shot")]
    if shot_names and adir:
        out.append("<h2>Bildschirme</h2>")
        for i, name in enumerate(shot_names):
            a_src = _img(adir, after, after["audits"][name].get("shot"))
            b_src = _img(bdir, before, (before["audits"].get(name) or {}).get("shot")) if before else ""
            if not a_src:
                continue
            figs = ""
            if b_src:
                figs += f"<figure><img src='{b_src}' alt='{E(name)} vorher' loading='lazy'><figcaption>vorher</figcaption></figure>"
            figs += f"<figure><img src='{a_src}' alt='{E(name)} nachher' loading='lazy'><figcaption>{'nachher' if b_src else ''}</figcaption></figure>"
            out.append(f"<details{' open' if i == 0 else ''}><summary>{E(name)}</summary><div class='shots'>{figs}</div></details>")

    # Datenbank
    c = after.get("cleanup", {})
    deleted = ", ".join(f"{E(t)} {n}" for t, n in (c.get("deleted") or {}).items()) or "—"
    state = "wieder im Ausgangszustand (Prüfsummen aller Tabellen gleich)" if c.get("ok") else \
        "nicht im Ausgangszustand: " + E(json.dumps({k: c.get(k) for k in ("unexpected_new_rows", "checksum_changed")}, ensure_ascii=False))
    out.append("<h2>Datenbank nach dem Test</h2>")
    out.append(f"<p class='note'>Der Test speichert wirklich und räumt danach auf. Gelöschte Zeilen im letzten Lauf: {deleted}. "
               f"Zurückgesetzt: {E(', '.join(c.get('settings_restored') or []) or '—')} und alle AUTO_INCREMENT-Zähler. "
               f"Datenbank: {state}.</p>")
    if after.get("js_errors"):
        out.append("<h2>JavaScript-Fehler</h2><ul class='ex'>" + "".join(f"<li>{E(e)}</li>" for e in after["js_errors"][:20]) + "</ul>")
    out.append("</main>")
    if not fragment:
        out.append("</body></html>")
    with open(path, "w", encoding="utf-8") as f:
        f.write("".join(out))
    print(f"Bericht: {path}")


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--base", default=os.environ.get("FF_UI_BASE", "https://pos.ballner.ipv64.de"))
    ap.add_argument("--label", help="Name des Laufs, z. B. vorher / nachher")
    ap.add_argument("--out", default="~/ff-usability-runs", help="Ordner für Ergebnisse und Screenshots")
    ap.add_argument("--report", help="HTML-Bericht schreiben (nach dem Lauf oder aus --compare)")
    ap.add_argument("--compare", nargs=2, metavar=("VORHER.json", "NACHHER.json"), help="Zwei Läufe vergleichen, ohne zu testen")
    ap.add_argument("--notes", help="JSON-Liste [{kind: fix|trade|open, title, detail}] für den Abschnitt „Was geändert wurde“")
    ap.add_argument("--fragment", action="store_true", help="Bericht ohne <html>-Gerüst (zum Veröffentlichen als Artifact)")
    ap.add_argument("runs", nargs="*", help="Nur Bericht aus vorhandenen Läufen (mit --report)")
    args = ap.parse_args()
    args.base = args.base.rstrip("/")
    if args.compare or args.runs:
        files = args.compare or args.runs
        runs = [json.load(open(f, encoding="utf-8")) for f in files]
        notes = json.load(open(args.notes, encoding="utf-8")) if args.notes else None
        write_report(runs, args.report or "usability_bericht.html", files, notes, args.fragment)
        return 0
    try:
        import playwright  # noqa: F401
    except ImportError:
        sys.exit("Playwright fehlt: pip install playwright && python -m playwright install chromium")
    return run_tests(args)


if __name__ == "__main__":
    sys.exit(main())
