"""Проверка содержимого полной сборки и плана подготовки без системных изменений."""
import json
import os
import subprocess
import sys
import tempfile
import zipfile
from pathlib import Path

root = Path(__file__).resolve().parents[1]
archive = Path(sys.argv[1])
with tempfile.TemporaryDirectory() as temp:
    temp = Path(temp)
    with zipfile.ZipFile(archive) as z:
        names = z.namelist()
        assert z.testzip() is None and len(names) == len(set(names))
        assert all(n.startswith(".last_version/") and ".." not in Path(n).parts for n in names)
        assert not any(n.endswith(("/.env", "/config.php", ".xlsx", ".log")) for n in names if "/vendor/" not in n)
        assert ".last_version/config/.env.example" in names
        z.extractall(temp)
    module = temp / ".last_version"
    assert (module / "install/version.php").read_bytes() == (root / "module/ooosib.management/install/version.php").read_bytes()
    for path in (root / "module/ooosib.management/lib").glob("*.php"):
        assert path.read_bytes() == (module / "lib" / path.name).read_bytes()
    env = dict(line.split("=", 1) for line in (module / "config/.env.example").read_text().splitlines() if line and not line.startswith("#"))
    assert env["SIB_ENABLED"] == env["AI_ALLOW_DATA_TO_AI"] == "false"
    assert not any(env[k] for k in ("AI_STAR_API_KEY", "UPP_ODATA_PASSWORD", "BITRIX_BASE_URL", "BITRIX_ALLOWED_USER_IDS"))
    assert env["SIB_REPORT_CONTEXT_TTL"] == env["SIB_CLARIFICATION_TTL"] == "300"
    subprocess.run([os.environ.get("PHP_BIN", "php"), str(root / "tests/market_install.php"), str(module)], check=True)
    subprocess.run([os.environ.get("PHP_BIN", "php"), "-r",
                    'require $argv[1]; $book = new \\PhpOffice\\PhpSpreadsheet\\Spreadsheet(); '
                    'echo "PASS archive Excel dependency loaded\\n";', str(module / "vendor/autoload.php")], check=True)
    portal = temp / "portal"
    (portal / "bitrix/modules/main/include").mkdir(parents=True)
    (portal / "bitrix/modules/main/include/prolog_before.php").touch()
    import shutil
    installed = portal / "bitrix/modules/ooosib.management"
    shutil.copytree(module, installed)
    worker = installed / "bin/worker.php"
    script = module / "deploy/prepare-market.sh"
    php = shutil.which(os.environ.get("PHP_BIN", "php"))
    user = subprocess.check_output(["id", "-un"], text=True).strip()
    if os.getuid() == 0:
        user = "nobody"
    args = ["bash", str(script), "--plan", str(portal), user, php]
    subprocess.run(args, check=True)
    local = portal / "local/modules/ooosib.management"
    local.mkdir(parents=True)
    (local / "bin").mkdir()
    (local / "bin/worker.php").touch()
    assert subprocess.run(args, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode != 0
    shutil.rmtree(local)
    (installed / "vendor/autoload.php").unlink()
    assert subprocess.run(args, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode != 0
    # Alternative standard /local/modules location is accepted.
    (installed / "vendor/autoload.php").touch()
    local.parent.mkdir(parents=True, exist_ok=True)
    installed.rename(local)
    subprocess.run(args, check=True)
    print("PASS archive files, safe defaults, source identity, plans for both module paths, duplicate and missing vendor rejected")
