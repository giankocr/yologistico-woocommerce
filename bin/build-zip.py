#!/usr/bin/env python3
"""Empaqueta el plugin y el manifiesto público de actualización.

Genera:
  dist/yologistico-woocommerce-<versión>.zip  (para la release)
  dist/yologistico-woocommerce.zip            (nombre estable = «última»)
  update.json                                 (manifiesto público para WordPress)

Uso: python3 bin/build-zip.py
"""
import json
import pathlib
import re
import shutil
import zipfile

ROOT = pathlib.Path(__file__).resolve().parent.parent
version = re.search(r"Version:\s*([0-9.]+)", (ROOT / "yologistico.php").read_text()).group(1)
dist = ROOT / "dist"
dist.mkdir(exist_ok=True)

versioned = dist / f"yologistico-woocommerce-{version}.zip"
stable = dist / "yologistico-woocommerce.zip"

files = [
    ROOT / "yologistico.php",
    ROOT / "uninstall.php",
    ROOT / "readme.txt",
    ROOT / "LICENSE",
    ROOT / "README.md",
]
files += sorted((ROOT / "includes").glob("*.php"))
files += sorted((ROOT / "languages").glob("*.*"))
files += sorted((ROOT / "assets").rglob("*.*"))

with zipfile.ZipFile(versioned, "w", zipfile.ZIP_DEFLATED) as z:
    for f in files:
        if f.is_file():
            z.write(f, f"yologistico/{f.relative_to(ROOT)}")

shutil.copyfile(versioned, stable)

# Manifiesto público: WordPress lo lee sin que el dueño de la tienda entre a GitHub.
# download_url apunta al ZIP con versión (más fiable que /latest/ + nombre estable).
update = {
    "name": "YoLogistico para WooCommerce",
    "slug": "yologistico",
    "version": version,
    "download_url": (
        "https://github.com/giankocr/yologistico-woocommerce/"
        f"releases/download/v{version}/yologistico-woocommerce-{version}.zip"
    ),
    "details_url": "https://yologistico.com",
    "homepage": "https://yologistico.com",
    "requires": "6.3",
    "requires_php": "7.4",
    "tested": "6.7",
    "last_updated": None,
}
(ROOT / "update.json").write_text(json.dumps(update, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")

print(versioned)
print(stable)
print(ROOT / "update.json")
