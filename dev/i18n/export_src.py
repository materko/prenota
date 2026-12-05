"""Rozdelí slovenský .po na časti pre prekladateľa (vstup pre nový jazyk).

- Spustenie: python -X utf8 dev/i18n/export_src.py <jazyk> [počet častí].
- Výstup: dev/i18n/_src/<jazyk>-partN.json s položkami msgctxt, msgid, msgid_plural, sk, note.
- Prekladateľ zapíše dev/i18n/<jazyk>/partN.json s tými istými kľúčmi a prekladom v kľúči "t".
"""
import json
import os
import sys

sys.path.insert(0, os.path.dirname(__file__))
from build_po import LANG_DIR, parse  # noqa: E402

ROOT = os.path.dirname(os.path.abspath(__file__))


def main():
    loc = sys.argv[1]
    parts = int(sys.argv[2]) if len(sys.argv) > 2 else 5
    items = []
    for e in parse(os.path.join(LANG_DIR, 'rezervacie-sk_SK.po'))[1:]:
        it = {'msgid': e['id']}
        if e['ctx'] is not None:
            it['msgctxt'] = e['ctx']
        if e['plural'] is not None:
            it['msgid_plural'] = e['plural']
            it['sk'] = [e['str'].get(i, '') for i in range(3)]
        else:
            it['sk'] = e['str'].get(0, '')
        note = [c[3:].strip() for c in e['comments'] if c.startswith('#. ')]
        if note:
            it['note'] = ' '.join(note)
        items.append(it)
    out = os.path.join(ROOT, '_src')
    os.makedirs(out, exist_ok=True)
    size = -(-len(items) // parts)
    for n in range(parts):
        chunk = items[n * size:(n + 1) * size]
        with open(os.path.join(out, f'{loc}-part{n + 1}.json'), 'w', encoding='utf-8') as f:
            json.dump(chunk, f, ensure_ascii=False, indent=1)
        print(f'part{n + 1}: {len(chunk)}')


if __name__ == '__main__':
    main()
