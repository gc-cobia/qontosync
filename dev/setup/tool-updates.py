"""Cherche si des versions plus récentes des outils figés de dev/setup/fetch-tools.sh sont publiées.

Lancé par fetch-tools.sh (au plus une fois tous les 7 jours, ou avec --check-updates) : n'installe rien, ne modifie
aucun fichier figé. Passer à une nouvelle version reste manuel (procédure en tête de fetch-tools.sh), car chaque
version figée va avec son empreinte SHA256.

Usage : tool-updates.py NOM=VERSION...   (noms : phpstan, phpunit, biome, mariadb, playwright, greenlet, python, fonts)
Sortie : une ligne par outil ; code 0 si tout a pu être vérifié, 2 si au moins une source n'a pas répondu.
"""

import json
import re
import sys
import urllib.request

USER_AGENT = "qontosync-dev-tools"
TIMEOUT = 20


def get_json(url):
    req = urllib.request.Request(url, headers={"User-Agent": USER_AGENT, "Accept": "application/json"})
    with urllib.request.urlopen(req, timeout=TIMEOUT) as resp:
        return json.load(resp)


def version_key(version):
    return tuple(int(n) for n in re.findall(r"\d+", version))


def github_latest(repo):
    return get_json(f"https://api.github.com/repos/{repo}/releases/latest")["tag_name"].lstrip("v")


def pypi_latest(package):
    return get_json(f"https://pypi.org/pypi/{package}/json")["info"]["version"]


def latest_phpstan(_pinned):
    return github_latest("phpstan/phpstan"), None


def latest_phpunit(_pinned):
    return github_latest("sebastianbergmann/phpunit"), "vérifier le PHP minimum demandé"


def latest_biome(_pinned):
    # Le dépôt publie aussi d'autres paquets (@biomejs/js-api...) : seules les versions de la CLI comptent
    releases = get_json("https://api.github.com/repos/biomejs/biome/releases?per_page=50")
    versions = [
        r["tag_name"].split("@")[-1]
        for r in releases
        if r["tag_name"].startswith("@biomejs/biome@") and not r["prerelease"] and not r["draft"]
    ]
    return max(versions, key=version_key), None


def latest_mariadb(pinned):
    # Dernière version de la même série (correctifs), plus la série LTS la plus récente si elle a changé
    series = ".".join(pinned.split(".")[:2])
    releases = get_json(f"https://downloads.mariadb.org/rest-api/mariadb/{series}/")["releases"]
    stable = [v for v, r in releases.items() if not re.search(r"\b(RC|alpha|beta)\b", r["release_name"], re.I)]
    majors = get_json("https://downloads.mariadb.org/rest-api/mariadb/")["major_releases"]
    lts = [
        m["release_id"]
        for m in majors
        if m["release_status"] == "Stable" and m["release_support_type"] == "Long Term Support"
    ]
    newest_lts = max(lts, key=version_key) if lts else series
    note = f"nouvelle série LTS {newest_lts}" if version_key(newest_lts) > version_key(series) else None
    return max(stable, key=version_key), note


def latest_playwright(_pinned):
    return pypi_latest("playwright"), "Chromium suit la version de Playwright"


def latest_greenlet(_pinned):
    return pypi_latest("greenlet"), None


def latest_python(pinned):
    # pinned = 3.14.10+20261201 : dernier correctif de la même version mineure dans la dernière publication
    minor = ".".join(pinned.split("+")[0].split(".")[:2])
    release = get_json("https://api.github.com/repos/astral-sh/python-build-standalone/releases/latest")
    found = set()
    for asset in release["assets"]:
        m = re.match(rf"cpython-({re.escape(minor)}\.\d+)\+(\d+)-x86_64-unknown-linux-gnu-install_only", asset["name"])
        if m:
            found.add(f"{m.group(1)}+{m.group(2)}")
    if not found:
        return pinned, None
    best = max(found, key=lambda v: version_key(v.split("+")[0]))
    # Une publication plus récente du même correctif (reconstruction) n'est pas une mise à jour utile
    if version_key(best.split("+")[0]) <= version_key(pinned.split("+")[0]):
        return pinned, None
    return best, None


def latest_fonts(_pinned):
    return github_latest("liberationfonts/liberation-fonts"), None


CHECKS = {
    "phpstan": ("PHPStan", latest_phpstan),
    "phpunit": ("PHPUnit", latest_phpunit),
    "biome": ("Biome", latest_biome),
    "mariadb": ("MariaDB", latest_mariadb),
    "playwright": ("Playwright", latest_playwright),
    "greenlet": ("greenlet", latest_greenlet),
    "python": ("Python autonome", latest_python),
    "fonts": ("Polices Liberation", latest_fonts),
}


def main():
    failed = False
    for arg in sys.argv[1:]:
        name, _, pinned = arg.partition("=")
        label, check = CHECKS[name]
        try:
            latest, note = check(pinned)
        except Exception as exc:  # réseau, quota de l'API GitHub, format inattendu : on réessaiera
            print(f"   ⚠️  {label} : vérification impossible ({exc})")
            failed = True
            continue
        newer = version_key(latest.split("+")[0]) > version_key(pinned.split("+")[0])
        if newer:
            print(f"   🔔 {label} : {pinned} → {latest}" + (f" ({note})" if note else ""))
        elif note and name == "mariadb":
            print(f"   🔔 {label} : {pinned} à jour dans sa série, {note}")
        else:
            print(f"   ✅ {label} {pinned} : à jour")
    return 2 if failed else 0


if __name__ == "__main__":
    sys.exit(main())
