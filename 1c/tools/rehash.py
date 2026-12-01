"""Пересчитать хэши в configinfo распакованного каталога (SHA1 от сжатых байтов элемента)."""
import base64, hashlib, json, os, re, sys, zlib
sys.path.insert(0, os.path.dirname(__file__))
import v8c


def stored_bytes(d, e):
    path = os.path.join(d, e['name'])
    body = v8c.pack(path) if e['dir'] else open(path, 'rb').read()
    if e['z']:
        c = zlib.compressobj(9, zlib.DEFLATED, -15)
        body = c.compress(body) + c.flush()
    return body


def rehash(d, root=None):
    man = json.load(open(os.path.join(d, '_manifest.json'), encoding='utf-8'))
    ci = open(os.path.join(d, 'configinfo'), encoding='utf-8-sig', newline='').read()
    head = ci[:ci.index('},\n{') + 3] if '},\n{' in ci else None
    m = re.search(r'\{2,[0-9a-f-]{36},[A-Za-z0-9+/=\s]+\}', ci)
    rootpart = m.group(0)
    if root:
        rootpart = re.sub(r'\{2,[0-9a-f-]{36},', '{2,%s,' % root, rootpart)
    first = ci[:m.start()]
    names = sorted(e['name'] for e in man if e['name'] != 'configinfo')
    byname = {e['name']: e for e in man}
    pairs = []
    for n in names:
        h = base64.b64encode(hashlib.sha1(stored_bytes(d, byname[n])).digest()).decode()
        pairs.append('"%s",%s' % (n, h))
    text = first + rootpart + ',\n{%d,%s}' % (len(names), ','.join(pairs))
    with open(os.path.join(d, 'configinfo'), 'w', encoding='utf-8-sig', newline='') as f:
        f.write(text)
    # проверка: сжатие детерминировано, значит pack даст те же байты
    return len(names)


if __name__ == '__main__':
    print(rehash(sys.argv[1], sys.argv[2] if len(sys.argv) > 2 else None))
