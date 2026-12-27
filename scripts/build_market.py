#!/usr/bin/env python3
"""Полная сборка Маркета из исходников и установленных production-зависимостей."""
import hashlib
import json
import re
import sys
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
MODULE = ROOT / "module/ooosib.management"

def build(output: Path) -> None:
    lock = json.loads((MODULE / "composer.lock").read_text())
    vendor = MODULE / "vendor"
    installed = json.loads((vendor / "composer/installed.json").read_text())
    def versions(packages):
        return {p["name"]: (p["version"], p.get("source", {}).get("reference"),
                            p.get("dist", {}).get("reference")) for p in packages}
    if installed.get("dev") is not False or versions(installed["packages"]) != versions(lock["packages"]):
        raise SystemExit("Зависимости vendor должны точно соответствовать composer.lock (--no-dev).")
    # Только известные файлы модуля, публичные примеры и лицензии. Ни git, ни .env,
    # ни данные базы, ни локальные выгрузки не берутся из дерева репозитория.
    files: dict[str, Path] = {}
    def add(source: Path, destination: str):
        if not source.is_file() or source.is_symlink() or destination in files:
            raise SystemExit(f"Недопустимый файл: {destination}")
        files[destination] = source
    for name in ("include.php", "composer.json", "composer.lock", "THIRD-PARTY-1c-odata-mcp-LICENSE.txt"):
        add(MODULE / name, name)
    for folder in ("bin", "lib", "install"):
        for path in sorted((MODULE / folder).glob("*.php")):
            add(path, f"{folder}/{path.name}")
    for path in sorted(vendor.rglob("*")):
        relative = path.relative_to(vendor)
        if path.is_symlink():
            raise SystemExit(f"Ссылка в vendor: {relative}")
        if any(part in (".git", ".env", ".svn", ".hg", "__pycache__") for part in relative.parts):
            raise SystemExit(f"Недопустимый путь в vendor: {relative}")
        if path.is_file():
            add(path, f"vendor/{relative.as_posix()}")
    for source, target in (
        ("LICENSE", "LICENSE"), ("README.md", "README.md"), ("CHANGELOG.md", "CHANGELOG.md"),
        (".env.example", "config/.env.example"),
        ("config/upp13.sources.json", "config/upp13.sources.json"),
        ("config/upp13.capabilities.json", "config/upp13.capabilities.json"),
        ("deploy/prepare-market.sh", "deploy/prepare-market.sh"),
        ("deploy/sib-upp-management.service", "deploy/sib-upp-management.service"),
        ("docs/marketplace.md", "docs/marketplace.md"),
        ("docs/operations.md", "docs/operations.md"),
        ("docs/native-mcp-port.md", "docs/native-mcp-port.md"),
        ("docs/upp13-project-purchase-classification.md", "docs/upp13-project-purchase-classification.md"),
    ):
        add(ROOT / source, target)
    required = {"include.php", "install/index.php", "install/version.php", "vendor/autoload.php"}
    if not required <= files.keys():
        raise SystemExit("Неполный комплект.")
    version = re.search(r'"VERSION"\s*=>\s*"([^"]+)"', files["install/version.php"].read_text()).group(1)
    output.mkdir(parents=True, exist_ok=True)
    archive = output / ".last_version.zip"
    # Фиксированные атрибуты архива, без путей машины сборки.
    with zipfile.ZipFile(archive, "w", compression=zipfile.ZIP_DEFLATED, compresslevel=9) as z:
        for name, path in sorted(files.items()):
            info = zipfile.ZipInfo(".last_version/" + name, (2026, 12, 27, 0, 0, 0))
            info.compress_type = zipfile.ZIP_DEFLATED
            info.external_attr = 0o100644 << 16
            z.writestr(info, path.read_bytes(), compresslevel=9)
    with zipfile.ZipFile(archive) as z:
        if z.testzip() is not None or len(z.namelist()) != len(files):
            raise SystemExit("Ошибка проверки архива.")
    digest = hashlib.sha256(archive.read_bytes()).hexdigest()
    (output / "SHA256SUMS").write_text(f"{digest}  .last_version.zip\n", encoding="utf-8")
    print(f"Версия {version}: {len(files)} файлов, {archive.stat().st_size} байт, SHA256 {digest}")

if __name__ == "__main__":
    build(Path(sys.argv[1]) if len(sys.argv) == 2 else ROOT / ".local-artifacts/market")
