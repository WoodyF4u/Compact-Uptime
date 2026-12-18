#!/usr/bin/env python3
"""Maakt het releasepakket van de uitbreiding Uptime.

Wordt aangeroepen door .github/workflows/release.yml zodra er een release
gepubliceerd wordt met een tag als uptime-v1.2.3. Doet drie dingen:
  1. het versienummer uit de tag invullen in uitbreiding_versie.php;
  2. uitbreiding-uptime.zip maken (alleen de map uitbreidingen/uptime);
  3. uitbreiding.json bijwerken: versie, datum, downloadlink, sha256 en de
     wijzigingen (de regels uit de beschrijving van de release die met
     "-", "*" of "•" beginnen).

Invoer via omgevingsvariabelen: TAG, REPO (eigenaar/naam), BESCHRIJVING.
Draait ook lokaal, om te testen.
"""
import hashlib
import json
import os
import re
import sys
import zipfile
from datetime import datetime, timezone

MAP = 'uitbreidingen/uptime'
VERSIEBESTAND = MAP + '/uitbreiding_versie.php'
ZIP = 'uitbreiding-uptime.zip'

tag = os.environ.get('TAG', '').strip()
repo = os.environ.get('REPO', '').strip()
beschrijving = os.environ.get('BESCHRIJVING', '')

m = re.fullmatch(r'(?:uptime-)?v?(\d+\.\d+\.\d+)', tag)
if not m:
    print(f'::error::De tag moet de vorm uptime-v1.2.3 hebben (nu: "{tag}").')
    sys.exit(1)
versie = m.group(1)

# 1. Versienummer invullen.
with open(VERSIEBESTAND, encoding='utf-8') as f:
    inhoud = f.read()
nieuw, aantal = re.subn(r"const UPTIME_UITBREIDING_VERSIE = '[^']*';",
                        f"const UPTIME_UITBREIDING_VERSIE = '{versie}';", inhoud)
if aantal != 1:
    print(f'::error::In {VERSIEBESTAND} staat geen regel met UPTIME_UITBREIDING_VERSIE.')
    sys.exit(1)
with open(VERSIEBESTAND, 'w', encoding='utf-8', newline='\n') as f:
    f.write(nieuw)

# 2. De zip: alleen uitbreidingen/uptime, met de mappen erbij.
if os.path.exists(ZIP):
    os.remove(ZIP)
with zipfile.ZipFile(ZIP, 'w', zipfile.ZIP_DEFLATED) as z:
    z.write('uitbreidingen', 'uitbreidingen/')
    for root, dirs, files in os.walk(MAP):
        dirs.sort()
        z.write(root, root + '/')
        for naam in sorted(files):
            if naam in ('.DS_Store', 'Thumbs.db'):
                continue
            pad = os.path.join(root, naam)
            z.write(pad, pad)
with open(ZIP, 'rb') as f:
    sha = hashlib.sha256(f.read()).hexdigest()

# 3. uitbreiding.json.
wijzigingen = []
for regel in beschrijving.replace('\r', '').split('\n'):
    regel = regel.strip()
    if regel[:1] in ('-', '*', '•'):
        tekst = regel[1:].strip()
        if tekst:
            wijzigingen.append(tekst[:200])
if not wijzigingen:
    wijzigingen = [f'Versie {versie}']
wijzigingen = wijzigingen[:8]

manifest = {
    'versie': versie,
    'datum': datetime.now(timezone.utc).strftime('%Y-%m-%d'),
    'download': f'https://github.com/{repo}/releases/download/{tag}/{ZIP}',
    'sha256': sha,
    'wijzigingen': wijzigingen,
}
with open('uitbreiding.json', 'w', encoding='utf-8', newline='\n') as f:
    json.dump(manifest, f, ensure_ascii=False, indent=4)
    f.write('\n')

print(f'Versie {versie}: {ZIP} gemaakt (sha256 {sha}), uitbreiding.json bijgewerkt.')
