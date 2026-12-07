#!/usr/bin/env python3
"""Empaqueta el plugin en dist/yologistico-woocommerce-<versión>.zip (sin pruebas ni vendor).

Uso: python3 bin/build-zip.py
"""
import pathlib, re, zipfile

ROOT = pathlib.Path(__file__).resolve().parent.parent
version = re.search(r"Version:\s*([0-9.]+)", (ROOT / 'yologistico.php').read_text()).group(1)
out = ROOT / 'dist' / f'yologistico-woocommerce-{version}.zip'
out.parent.mkdir(exist_ok=True)

files = [ROOT / 'yologistico.php', ROOT / 'uninstall.php', ROOT / 'readme.txt', ROOT / 'LICENSE', ROOT / 'README.md']
files += sorted((ROOT / 'includes').glob('*.php'))
files += sorted((ROOT / 'languages').glob('*.*'))
files += sorted((ROOT / 'assets').rglob('*.*'))

with zipfile.ZipFile(out, 'w', zipfile.ZIP_DEFLATED) as z:
    for f in files:
        if f.is_file():
            z.write(f, f'yologistico/{f.relative_to(ROOT)}')

print(out)
