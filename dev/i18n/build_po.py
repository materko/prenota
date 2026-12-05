"""
Zostaví súbory .po z šablóny rezervacie.pot a zo slovníkov.

- sk_SK: dev/i18n/map/*.json (pôvodné slovenské texty ku anglickým).
- Ďalší jazyk <loc>: dev/i18n/<loc>/*.json v tom istom tvare, kľúč prekladu je "t" (alebo kód jazyka).
- Existujúci preklad v rezervacie/languages/rezervacie-<loc>.po má prednosť pred slovníkom (ručné opravy v Poedit ostanú).

Použitie: python -X utf8 dev/i18n/build_po.py sk_SK cs_CZ
"""
import glob
import json
import os
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
LANG_DIR = os.path.join(ROOT, 'rezervacie', 'languages')
POT = os.path.join(LANG_DIR, 'rezervacie.pot')

PLURAL = {
    'sk_SK': 'nplurals=3; plural=(n==1) ? 0 : (n>=2 && n<=4) ? 1 : 2;',
    'cs_CZ': 'nplurals=3; plural=(n==1) ? 0 : (n>=2 && n<=4) ? 1 : 2;',
}
NAMES = {'sk_SK': 'Slovak', 'cs_CZ': 'Czech'}


def unq(s):
    s = s.strip()
    assert s.startswith('"') and s.endswith('"'), s
    s = s[1:-1]
    return re.sub(r'\\(.)', lambda m: {'n': '\n', 't': '\t', '"': '"', '\\': '\\'}.get(m.group(1), '\\' + m.group(1)), s)


def q(s):
    s = s.replace('\\', '\\\\').replace('"', '\\"').replace('\t', '\\t')
    if '\n' in s and s != '\n':
        parts = s.split('\n')
        lines = [p + '\\n' for p in parts[:-1]] + ([parts[-1]] if parts[-1] else [])
        return '""\n' + '\n'.join('"' + line + '"' for line in lines)
    return '"' + s.replace('\n', '\\n') + '"'


def parse(path):
    """Vráti zoznam položiek: dict(comments=[...], ctx, id, plural, str=[...])."""
    items, cur, key = [], None, None

    def flush():
        if cur is not None:
            items.append(cur)

    for raw in open(path, encoding='utf-8'):
        line = raw.rstrip('\n')
        if not line.strip():
            flush()
            cur, key = None, None
            continue
        if cur is None:
            cur = {'comments': [], 'ctx': None, 'id': None, 'plural': None, 'str': {}}
        if line.startswith('#'):
            cur['comments'].append(line)
            continue
        m = re.match(r'(msgctxt|msgid_plural|msgid|msgstr(?:\[(\d+)\])?)\s+(".*")$', line)
        if m:
            key = (m.group(1), m.group(2))
            val = unq(m.group(3))
        else:
            val = unq(line)
        k, idx = key
        if k == 'msgctxt':
            cur['ctx'] = (cur['ctx'] or '') + val
        elif k == 'msgid':
            cur['id'] = (cur['id'] or '') + val
        elif k == 'msgid_plural':
            cur['plural'] = (cur['plural'] or '') + val
        else:
            i = int(idx or 0)
            cur['str'][i] = cur['str'].get(i, '') + val
    flush()
    return items


def load_dict(loc):
    d = {}
    files = glob.glob(os.path.join(ROOT, 'dev', 'i18n', 'map', '*.json')) if loc == 'sk_SK' \
        else glob.glob(os.path.join(ROOT, 'dev', 'i18n', loc, '*.json'))
    conflicts = []
    for f in sorted(files):
        for e in json.load(open(f, encoding='utf-8')):
            t = e.get('sk') if loc == 'sk_SK' else e.get('t', e.get(loc[:2]))
            if t is None:
                continue
            k = (e.get('msgctxt'), e['msgid'], 'msgid_plural' in e or isinstance(t, list))
            if k in d and d[k] != t:
                conflicts.append((k, d[k], t, os.path.basename(f)))
            d.setdefault(k, t)
    return d, conflicts


def build(loc):
    pot = parse(POT)
    header, entries = pot[0], pot[1:]
    d, conflicts = load_dict(loc)
    old = {}
    po_path = os.path.join(LANG_DIR, f'rezervacie-{loc}.po')
    if os.path.exists(po_path):
        for e in parse(po_path)[1:]:
            if any(v for v in e['str'].values()) and not any(c.startswith('#, fuzzy') for c in e['comments']):
                old[(e['ctx'], e['id'], e['plural'] is not None)] = e['str']
    missing = []
    out = []
    head = header['str'].get(0, '')
    head = re.sub(r'Language: [^\n]*\n', '', head)
    head = re.sub(r'Plural-Forms: [^\n]*\n', '', head)
    head += f'Language: {loc}\nPlural-Forms: {PLURAL.get(loc, "nplurals=2; plural=(n != 1);")}\n'
    out.append('# ' + NAMES.get(loc, loc) + ' translation of Prenota (text domain rezervacie).\nmsgid ""\nmsgstr ' + q(head) + '\n')
    nplurals = int(re.search(r'nplurals=(\d+)', PLURAL.get(loc, 'nplurals=2')).group(1))
    for e in entries:
        k = (e['ctx'], e['id'], e['plural'] is not None)
        if k in old:
            tr = old[k]
        elif k in d:
            v = d[k]
            if e['plural'] is not None:
                v = v if isinstance(v, list) else [v] * nplurals
                tr = {i: v[min(i, len(v) - 1)] for i in range(nplurals)}
            else:
                tr = {0: v if isinstance(v, str) else v[0]}
        else:
            tr = {}
            missing.append(k)
        lines = [c for c in e['comments']]
        if e['ctx'] is not None:
            lines.append('msgctxt ' + q(e['ctx']))
        lines.append('msgid ' + q(e['id']))
        if e['plural'] is not None:
            lines.append('msgid_plural ' + q(e['plural']))
            for i in range(nplurals):
                lines.append(f'msgstr[{i}] ' + q(tr.get(i, '')))
        else:
            lines.append('msgstr ' + q(tr.get(0, '')))
        out.append('\n'.join(lines) + '\n')
    open(po_path, 'w', encoding='utf-8', newline='\n').write('\n'.join(out))
    print(f'{loc}: {len(entries)} textov, chýba {len(missing)}, konflikty v slovníku {len(conflicts)} -> {po_path}')
    for k in missing[:40]:
        print('  CHÝBA', k)
    for k, a, b, f in conflicts[:40]:
        print('  KONFLIKT', k, '|', a, '|', b, '|', f)
    return missing, conflicts


if __name__ == '__main__':
    for loc in sys.argv[1:] or ['sk_SK']:
        build(loc)
