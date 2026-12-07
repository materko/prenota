"""Zabalí plugin do dist/rezervacie-<verzia>.zip (priečinok rezervacie/ v koreni archívu)."""
import pathlib
import re
import zipfile

root = pathlib.Path(__file__).resolve().parent.parent
src = root / 'rezervacie'
version = re.search(r"define\(\s*'REZERVACIE_VERSION',\s*'([^']+)'", (src / 'rezervacie.php').read_text(encoding='utf-8')).group(1)
dist = root / 'dist'
dist.mkdir(exist_ok=True)
out = dist / f'rezervacie-{version}.zip'

skip = {'.DS_Store', 'Thumbs.db'}
core = root / 'core' / 'src'
with zipfile.ZipFile(out, 'w', zipfile.ZIP_DEFLATED) as z:
    for f in sorted(src.rglob('*')):
        rel = f.relative_to(src).parts
        # rezervacie/core a rezervacie/admin-ui sú pri vývoji len body pripojenia; obsah sa berie z core/src a admin-ui.
        if f.is_file() and f.name not in skip and rel[0] not in ('core', 'admin-ui'):
            z.write(f, pathlib.PurePosixPath('rezervacie', *rel))
    for f in sorted(core.rglob('*.php')):
        z.write(f, pathlib.PurePosixPath('rezervacie', 'core', *f.relative_to(core).parts))
    for f in sorted((root / 'admin-ui').rglob('*')):
        if f.is_file() and f.name not in skip:
            z.write(f, pathlib.PurePosixPath('rezervacie', 'admin-ui', *f.relative_to(root / 'admin-ui').parts))

print(out, f'{out.stat().st_size / 1024:.0f} kB')
