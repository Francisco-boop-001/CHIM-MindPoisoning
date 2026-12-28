from __future__ import annotations

import hashlib
import json
import os
import subprocess
import zipfile
from pathlib import Path


PLUGIN_ID = "mind-poisoning"
VERSION = "0.2.0-beta.2"
FORBIDDEN_SUFFIXES = {".dll", ".esp", ".esl", ".esm", ".pex", ".psc"}


def main() -> None:
    candidate_root = Path(__file__).resolve().parent
    exchange_root = candidate_root.parents[2]
    plugin_root = candidate_root / "CHIM" / "Plugins" / PLUGIN_ID
    runtime = exchange_root / "artifacts" / "chim4-beta1-research" / "host-proof" / "runtime" / "php-8.4.29"
    php = runtime / "php.exe"
    php_ini = runtime / "php.ini"
    extension_dir = runtime / "ext"
    output_dir = candidate_root / "dist"

    if not plugin_root.is_dir():
        raise SystemExit(f"Plugin folder is missing: {plugin_root}")
    if not php.is_file() or not php_ini.is_file():
        raise SystemExit("Pinned CHIM 4 host-proof PHP 8.4.29 is missing.")

    manifest_path = plugin_root / "plugin.json"
    manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
    if manifest.get("id") != PLUGIN_ID or manifest.get("version") != VERSION:
        raise SystemExit("Candidate manifest identity or version is incorrect.")

    payload: list[tuple[Path, str]] = []
    for path in plugin_root.rglob("*"):
        if path.is_symlink():
            raise SystemExit(f"Symlinks are not allowed in the plugin package: {path}")
        if not path.is_file():
            continue
        if path.suffix.lower() in FORBIDDEN_SUFFIXES:
            raise SystemExit(f"Game or native binary is outside this server-only package: {path}")
        arcname = (Path("CHIM") / "Plugins" / PLUGIN_ID / path.relative_to(plugin_root)).as_posix()
        payload.append((path, arcname))
    payload.sort(key=lambda item: item[1])
    if not payload or "CHIM/Plugins/mind-poisoning/plugin.json" not in {name for _, name in payload}:
        raise SystemExit("Plugin package has no plugin.json payload.")

    output_dir.mkdir(parents=True, exist_ok=True)
    environment = os.environ.copy()
    environment["PHPRC"] = str(php_ini)
    environment["PHP_INI_SCAN_DIR"] = ""
    environment["TMP"] = str(output_dir)
    environment["TEMP"] = str(output_dir)
    environment["TMPDIR"] = str(output_dir)

    def run_php(*arguments: str) -> None:
        subprocess.run(
            [str(php), "-d", f"extension_dir={extension_dir}", *arguments],
            cwd=candidate_root,
            env=environment,
            check=True,
        )

    php_files = sorted(
        {path for path, _ in payload if path.suffix.lower() == ".php"}
        | {candidate_root / "tests" / "bootstrap.php", candidate_root / "tests" / "pack_check.php"}
    )
    for path in php_files:
        run_php("-l", str(path))
    run_php(str(candidate_root / "tests" / "pack_check.php"))

    output = output_dir / f"{PLUGIN_ID}-{VERSION}.zip"
    with zipfile.ZipFile(output, "w", compression=zipfile.ZIP_STORED) as archive:
        for path, arcname in payload:
            info = zipfile.ZipInfo(arcname, date_time=(1980, 1, 1, 0, 0, 0))
            info.compress_type = zipfile.ZIP_STORED
            info.create_system = 0
            info.external_attr = 0
            info.extra = b""
            info.comment = b""
            info.flag_bits = 0
            archive.writestr(info, path.read_bytes())

    expected_names = [name for _, name in payload]
    with zipfile.ZipFile(output) as archive:
        if archive.namelist() != expected_names:
            raise SystemExit("Built ZIP entries do not match the sorted server-plugin payload.")
        if any(not name.startswith("CHIM/Plugins/mind-poisoning/") for name in archive.namelist()):
            raise SystemExit("Built ZIP contains a path outside CHIM/Plugins/mind-poisoning.")
        for path, arcname in payload:
            if hashlib.sha256(archive.read(arcname)).digest() != hashlib.sha256(path.read_bytes()).digest():
                raise SystemExit(f"Built ZIP bytes do not match the source file: {path}")

    digest = hashlib.sha256(output.read_bytes()).hexdigest()
    print(f"Built {output}")
    print(f"SHA256 {digest}")


if __name__ == "__main__":
    main()
