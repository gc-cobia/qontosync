"""Navigateur headless du lab, lancé par dev/lab/browse.sh (voir son en-tête pour l'usage).

Lancé par le Python de dev/tools/playwright/ ; reçoit de browse.sh : BROWSE_CHROME (chrome-headless-shell),
BROWSE_VAR_DIR (dev/lab/var), BROWSE_PHP_ERROR_LOG, LAB_HTTP_PORT, LAB_ADMIN_LOGIN, LAB_ADMIN_PASS.
"""

import argparse
import json
import os
import re
import sys
from pathlib import Path
from urllib.parse import urljoin, urlsplit

try:
    from playwright.sync_api import Error as PlaywrightError
    from playwright.sync_api import sync_playwright
except ImportError:
    # Environnement virtuel cassé, en général par un changement de version du Python système
    sys.exit("❌ Erreur : Playwright ne se charge plus. Lancez : dev/setup/fetch-tools.sh browser")

VAR_DIR = Path(os.environ["BROWSE_VAR_DIR"])
SHOTS_DIR = VAR_DIR / "screenshots"
STATE_FILE = VAR_DIR / "browser" / "state.json"
PHP_ERROR_LOG = Path(os.environ["BROWSE_PHP_ERROR_LOG"])
BASE_URL = f"http://127.0.0.1:{os.environ.get('LAB_HTTP_PORT', '8091')}/"
LOGIN = os.environ.get("LAB_ADMIN_LOGIN", "admin")
PASSWORD = os.environ.get("LAB_ADMIN_PASS", "admin")
# Après une étape, la page est jugée prête quand aucune requête n'est en cours depuis QUIET_MS, ou au bout de
# NETWORK_IDLE_MS (requêtes longues, interrogations périodiques)
QUIET_MS = 500
NETWORK_IDLE_MS = 10_000


class OrderedAction(argparse.Action):
    """Range les actions dans une seule liste, dans l'ordre de la ligne de commande."""

    def __call__(self, parser, namespace, values, option_string=None):
        namespace.actions.append((self.dest, values))


def parse_args():
    p = argparse.ArgumentParser(prog="dev/lab/browse.sh", add_help=False)
    p.add_argument("page")
    p.add_argument("-o", "--out")
    p.add_argument("--full", action="store_true")
    p.add_argument("--size", default="1440x900")
    p.add_argument("--element")
    p.add_argument("--dark", action="store_true")
    p.add_argument("--no-shot", action="store_true")
    p.add_argument("--no-login", action="store_true")
    p.add_argument("--text", nargs="?", const="body")
    p.add_argument("--html", nargs="?", const="html")
    p.add_argument("--timeout", type=float, default=30)
    for name in ("click", "fill", "select", "press", "wait", "wait-ms", "eval", "goto", "shot"):
        p.add_argument(f"--{name}", dest=name.replace("-", "_"), action=OrderedAction)
    p.set_defaults(actions=[])
    args = p.parse_args()
    if not re.fullmatch(r"\d+x\d+", args.size):
        p.error("--size attend LARGEURxHAUTEUR, par exemple 1440x900")
    return args


def page_url(page):
    """Chemin du lab ou URL complète."""
    return page if re.match(r"https?://", page) else urljoin(BASE_URL, page.lstrip("/"))


def slug(url):
    """Nom de fichier tiré du chemin et des paramètres de l'URL."""
    parts = urlsplit(url)
    name = re.sub(r"\.php$", "", parts.path.strip("/")) or "index"
    if parts.query:
        name += "_" + parts.query
    return re.sub(r"[^A-Za-z0-9._=-]+", "-", name).strip("-")[:120]


def split_pair(value, option):
    if "=" not in value:
        sys.exit(f"❌ {option} attend SÉLECTEUR=VALEUR : {value}")
    return value.split("=", 1)


class Report:
    """Problèmes relevés pendant la visite, affichés au fil de l'eau puis comptés à la fin."""

    def __init__(self):
        self.count = 0

    def add(self, kind, text):
        self.count += 1
        print(f"⚠️  {kind} : {text}")


class Network:
    """Requêtes en cours. Le « networkidle » de Playwright ne vaut que pour le chargement initial d'une page :
    il ne voit pas les appels AJAX lancés ensuite par un clic."""

    def __init__(self, page):
        self.pending = set()
        # Playwright refuse les méthodes natives (set.add) comme gestionnaires : lambdas
        page.on("request", lambda req: self.pending.add(req))
        page.on("requestfinished", lambda req: self.pending.discard(req))
        page.on("requestfailed", lambda req: self.pending.discard(req))

    def settle(self, page):
        quiet = waited = 0
        while quiet < QUIET_MS and waited < NETWORK_IDLE_MS:
            page.wait_for_timeout(100)  # laisse passer les événements de Playwright
            waited += 100
            quiet = quiet + 100 if not self.pending else 0


def watch(page, report):
    def on_console(msg):
        if msg.type in ("error", "warning"):
            loc = msg.location or {}
            where = f" ({loc.get('url', '')}:{loc.get('lineNumber', '')})" if loc.get("url") else ""
            report.add(f"console.{msg.type}", msg.text + where)

    def on_response(resp):
        if resp.status >= 400:
            report.add(f"HTTP {resp.status}", f"{resp.request.method} {resp.url}")

    def on_failed(req):
        report.add("requête en échec", f"{req.method} {req.url} ({req.failure})")

    page.on("console", on_console)
    page.on("pageerror", lambda exc: report.add("exception JavaScript", str(exc)))
    page.on("response", on_response)
    page.on("requestfailed", on_failed)
    page.on("dialog", lambda d: (print(f"💬 Boîte {d.type} : {d.message} (acceptée)"), d.accept()))


def goto(page, net, url, login):
    resp = page.goto(url)
    net.settle(page)
    if login and url.startswith(BASE_URL) and page.locator("form#login input#username").count():
        print(f"🔑 Connexion en tant que {LOGIN}")
        page.fill("input#username", LOGIN)
        page.fill("input#password", PASSWORD)
        with page.expect_navigation():
            page.click("form#login [type=submit]")
        net.settle(page)
        if page.locator("form#login input#username").count():
            sys.exit("❌ Échec de la connexion au lab (identifiants LAB_ADMIN_LOGIN / LAB_ADMIN_PASS ?)")
        if page.url != url:
            resp = page.goto(url)
            net.settle(page)
    return resp


def screenshot(page, path, full=False, element=None):
    path = Path(path)
    path.parent.mkdir(parents=True, exist_ok=True)
    if element:
        page.locator(element).first.screenshot(path=path)
    else:
        page.screenshot(path=path, full_page=full)
    print(f"📸 {path}")


def run_action(page, net, kind, value, login):
    if kind == "click":
        page.locator(value).first.click()
    elif kind == "fill":
        sel, val = split_pair(value, "--fill")
        page.locator(sel).first.fill(val)
    elif kind == "select":
        # force : Dolibarr cache souvent le <select> d'origine derrière select2, qui suit l'événement change envoyé
        sel, val = split_pair(value, "--select")
        loc = page.locator(sel).first
        try:
            loc.select_option(value=val, force=True, timeout=2000)
        except PlaywrightError:
            loc.select_option(label=val, force=True)
    elif kind == "press":
        page.keyboard.press(value)
    elif kind == "wait":
        page.locator(value).first.wait_for(state="visible")
    elif kind == "wait_ms":
        page.wait_for_timeout(int(value))
    elif kind == "eval":
        result = page.evaluate(value)
        print(f"🧮 {value}\n{json.dumps(result, ensure_ascii=False, indent=2, default=str)}")
    elif kind == "goto":
        goto(page, net, page_url(value), login)
    elif kind == "shot":
        screenshot(page, SHOTS_DIR / f"{value}.png")
    net.settle(page)


def main():
    args = parse_args()
    url = page_url(args.page)
    width, height = (int(n) for n in args.size.split("x"))
    log_offset = PHP_ERROR_LOG.stat().st_size if PHP_ERROR_LOG.exists() else 0
    report = Report()

    with sync_playwright() as pw:
        # Le pilote de Playwright (Node.js) hérite de notre stderr et le passe en mode non bloquant. Quand stdout et
        # stderr partagent le même pipe (`browse.sh ... 2>&1 | ...`), stdout le devient aussi : un long résultat
        # (--eval, --html) échouait alors avec BlockingIOError, tronqué. On le remet en mode bloquant.
        os.set_blocking(sys.stdout.fileno(), True)
        browser = pw.chromium.launch(executable_path=os.environ["BROWSE_CHROME"])
        context = browser.new_context(
            viewport={"width": width, "height": height},
            locale="fr-FR",
            color_scheme="dark" if args.dark else "light",
            storage_state=STATE_FILE if STATE_FILE.exists() and not args.no_login else None,
        )
        context.set_default_timeout(args.timeout * 1000)
        page = context.new_page()
        watch(page, report)
        net = Network(page)
        status = 0
        try:
            resp = goto(page, net, url, not args.no_login)
            print(f"🌐 {page.url} — HTTP {resp.status if resp else '?'} — « {page.title()} »")
            for kind, value in args.actions:
                run_action(page, net, kind, value, not args.no_login)
            if args.text:
                print(f"📝 Texte de {args.text} :\n{page.locator(args.text).first.inner_text()}")
            if args.html:
                print(f"🧾 HTML de {args.html} :\n{page.locator(args.html).first.evaluate('e => e.outerHTML')}")
            if not args.no_shot:
                screenshot(page, args.out or SHOTS_DIR / f"{slug(page.url)}.png", args.full, args.element)
        except PlaywrightError as exc:
            print(f"❌ {exc.message.splitlines()[0] if exc.message else exc}")
            try:
                screenshot(page, SHOTS_DIR / "error.png")
            except PlaywrightError:
                pass
            status = 1
        if not args.no_login:
            STATE_FILE.parent.mkdir(parents=True, exist_ok=True)
            context.storage_state(path=STATE_FILE)
        browser.close()

    if PHP_ERROR_LOG.exists() and PHP_ERROR_LOG.stat().st_size > log_offset:
        with PHP_ERROR_LOG.open(errors="replace") as f:
            f.seek(log_offset)
            for line in f.read().splitlines():
                if line.strip():
                    report.add("PHP", line)
    print("✅ Aucun problème relevé." if report.count == 0 else f"⚠️  {report.count} problème(s) relevé(s).")
    return status


if __name__ == "__main__":
    sys.exit(main())
