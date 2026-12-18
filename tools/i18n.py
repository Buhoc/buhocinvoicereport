"""Genera translations/es.php del módulo. Uso: python3 tools/i18n.py (desde la raíz del módulo).

Saca los textos del código: $this->t('...'), $module->t('...'), ->l('...') en PHP (clave del
archivo principal, porque Module::l() usa el nombre del módulo) y {l s='...' mod='buhocinvoicereport'}
en las plantillas (clave del nombre de la plantilla). Las traducciones están en tools/es.json.
Falla si un texto no tiene traducción, y avisa de las traducciones que ya no se usan.

Clave de PrestaShop: '<{modulo}prestashop>' + origen en minúsculas + '_' + md5(texto).
"""
import glob, hashlib, json, os, re, sys

MOD = 'buhocinvoicereport'
ES = json.load(open('tools/es.json', encoding='utf-8'))

found = {}  # key -> text
PHP = re.compile(r"""(?:->(?:t|l)|\$t)\(\s*'((?:[^'\\]|\\.)*)'""")
TPL = re.compile(r"""\{l\s+s='((?:[^'\\]|\\.)*)'[^}]*mod='""" + MOD + r"""'""")

for path in glob.glob('**/*.php', recursive=True):
    if path.startswith(('vendor/', 'tests/', 'tools/')):
        continue
    for m in PHP.finditer(open(path, encoding='utf-8').read()):
        text = m.group(1).replace("\\'", "'")
        found.setdefault(MOD + '|' + text, text)
for path in glob.glob('views/templates/**/*.tpl', recursive=True):
    source = os.path.splitext(os.path.basename(path))[0].lower()
    for m in TPL.finditer(open(path, encoding='utf-8').read()):
        text = m.group(1)
        found.setdefault(source + '|' + text, text)

missing = sorted({t for t in found.values() if t not in ES})
if missing:
    print('Sin traducción (%d):' % len(missing))
    for t in missing:
        print('  ' + json.dumps(t, ensure_ascii=False) + ': "",')
    sys.exit(1)
unused = sorted(set(ES) - set(found.values()))
for t in unused:
    print('No se usa: ' + t)

lines = ['<?php', '', 'global $_MODULE;', '$_MODULE = [];']
for key in sorted(found):
    source, text = key.split('|', 1)
    k = '<{%s}prestashop>%s_%s' % (MOD, source, hashlib.md5(text.encode('utf-8')).hexdigest())
    value = ES[text].replace('\\', '\\\\').replace("'", "\\'")
    lines.append("$_MODULE['%s'] = '%s';" % (k, value))
open('translations/es.php', 'w', encoding='utf-8').write('\n'.join(lines) + '\n')
print('translations/es.php: %d textos' % len(found))
