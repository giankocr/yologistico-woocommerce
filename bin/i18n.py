#!/usr/bin/env python3
"""Genera languages/yologistico.pot desde el código y compila los .po a .mo.

Sin dependencias (no hace falta gettext ni WP-CLI). Uso: python3 bin/i18n.py
"""
import re, struct, pathlib, ast

ROOT = pathlib.Path(__file__).resolve().parent.parent
LANG = ROOT / 'languages'
PATTERN = re.compile(r"(?:__|esc_html__|esc_attr__|esc_html_e|esc_attr_e|_e)\(\s*'((?:[^'\\]|\\.)*)'\s*,\s*'yologistico'\s*\)")

def strings():
    seen = {}
    for php in sorted([ROOT / 'yologistico.php', *sorted((ROOT / 'includes').glob('*.php'))]):
        for n, line in enumerate(php.read_text(encoding='utf-8').splitlines(), 1):
            for m in PATTERN.finditer(line):
                text = m.group(1).replace("\\'", "'")
                seen.setdefault(text, []).append(f"{php.relative_to(ROOT)}:{n}")
    return seen

def esc(s):
    return s.replace('\\', '\\\\').replace('"', '\\"')

def write_pot(seen):
    out = ['msgid ""', 'msgstr ""', '"Content-Type: text/plain; charset=UTF-8\\n"', '"Language: es\\n"', '"X-Domain: yologistico\\n"', '']
    for text, refs in seen.items():
        out += [f"#: {' '.join(refs)}", f'msgid "{esc(text)}"', 'msgstr ""', '']
    (LANG / 'yologistico.pot').write_text('\n'.join(out), encoding='utf-8')

def parse_po(path):
    entries, msgid, msgstr, cur = {}, None, None, None
    for line in path.read_text(encoding='utf-8').splitlines() + ['']:
        if line.startswith('msgid '):
            if msgid is not None:
                entries[msgid] = msgstr
            msgid, msgstr, cur = ast.literal_eval(line[6:]), '', 'id'
        elif line.startswith('msgstr '):
            msgstr, cur = ast.literal_eval(line[7:]), 'str'
        elif line.startswith('"'):
            if cur == 'id': msgid += ast.literal_eval(line)
            else: msgstr += ast.literal_eval(line)
    if msgid is not None:
        entries[msgid] = msgstr
    return entries

def write_mo(entries, path):
    items = sorted((k, v) for k, v in entries.items() if v or k == '')
    ids = b''; strs = b''; offsets = []
    for k, v in items:
        kb, vb = k.encode(), v.encode()
        offsets.append((len(ids), len(kb), len(strs), len(vb)))
        ids += kb + b'\0'; strs += vb + b'\0'
    n = len(items); keystart = 7 * 4 + 16 * n; valuestart = keystart + len(ids)
    koffsets, voffsets = [], []
    for o1, l1, o2, l2 in offsets:
        koffsets += [l1, o1 + keystart]; voffsets += [l2, o2 + valuestart]
    data = struct.pack('Iiiiiii', 0x950412de, 0, n, 7 * 4, 7 * 4 + n * 8, 0, 0)
    data += struct.pack(f'{len(koffsets)}i', *koffsets) + struct.pack(f'{len(voffsets)}i', *voffsets) + ids + strs
    path.write_bytes(data)

if __name__ == '__main__':
    seen = strings()
    write_pot(seen)
    for po in LANG.glob('*.po'):
        entries = parse_po(po)
        missing = [s for s in seen if not entries.get(s)]
        if missing:
            print(f'{po.name}: faltan {len(missing)} traducciones:'); [print('  -', m) for m in missing]
        write_mo(entries, po.with_suffix('.mo'))
    print(f'{len(seen)} textos')
