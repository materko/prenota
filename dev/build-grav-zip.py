"""Zabalí plugin pre Grav do dist/prenota-grav-<verzia>.zip (priečinok prenota/ v koreni archívu).

- Obsah je rovnaký ako v kópii z dev/grav/sync.sh: grav/prenota, jadro core/src v core/, formulár a štýly
  z rezervacie/assets v assets/, admin-ui v admin-ui/ a preklady (.l10n.php a JSON) v languages/.
- Verzia je z grav/prenota/blueprints.yaml.
- Do archívu nejdú súbory na vývoj, údaje (user/data) ani kľúče; skript to na konci overí.
"""
import pathlib
import re
import sys
import zipfile

root = pathlib.Path(__file__).resolve().parent.parent
plugin = root / 'grav' / 'prenota'
blueprint = (plugin / 'blueprints.yaml').read_text(encoding='utf-8')
version = re.search(r'^version:\s*([^\s#]+)', blueprint, re.M).group(1).strip('\'"')
dist = root / 'dist'
dist.mkdir(exist_ok=True)
out = dist / f'prenota-grav-{version}.zip'

skip = {'.DS_Store', 'Thumbs.db'}
assets = root / 'rezervacie' / 'assets'
languages = root / 'rezervacie' / 'languages'

# (zdroj, cesta v archíve pod prenota/)
files = []
for f in sorted(plugin.rglob('*')):
    if f.is_file() and f.name not in skip:
        files.append((f, f.relative_to(plugin).parts))
core = root / 'core' / 'src'
for f in sorted(core.rglob('*.php')):
    files.append((f, ('core',) + f.relative_to(core).parts))
for name in ('widget.js', 'widget.css', 'embed.js', 'admin.css'):
    files.append((assets / name, ('assets', name)))
files.append((assets / 'vendor' / 'qrcode.js', ('assets', 'vendor', 'qrcode.js')))
for f in sorted(languages.glob('*.l10n.php')) + sorted(languages.glob('*.json')):
    files.append((f, ('languages', f.name)))
ui = root / 'admin-ui'
for f in sorted(ui.rglob('*')):
    if f.is_file() and f.name not in skip:
        files.append((f, ('admin-ui',) + f.relative_to(ui).parts))

names = [pathlib.PurePosixPath('prenota', *parts).as_posix() for _, parts in files]
bad = [n for n in names if re.search(r'(^|/)(\.|data/|tests?/|dev/)|\.(sqlite|key|po|pot|mo|zip)$', n)]
if bad or len(names) != len(set(names)):
    sys.exit('nečakané súbory v zipe: ' + ', '.join(bad or ['duplicita']))

with zipfile.ZipFile(out, 'w', zipfile.ZIP_DEFLATED) as z:
    for (f, _), name in zip(files, names):
        z.write(f, name)

print(out, f'{out.stat().st_size / 1024:.0f} kB, {len(names)} súborov')
