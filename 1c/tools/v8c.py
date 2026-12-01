"""Распаковка/упаковка контейнера 1С (cf/cfe/epf), 32-битный формат.
  python -I v8c.py unpack file.cfe outdir
  python -I v8c.py pack outdir file.cfe
В каждом каталоге пишется _manifest.json: порядок элементов, сжатие, даты.
"""
import json, os, struct, sys, zlib

END = 0x7FFFFFFF


def read_doc(d, addr):
    out = b''
    total = None
    while addr != END:
        hdr = d[addr:addr + 31]
        assert hdr[:2] == b'\r\n', hex(addr)
        doc_size, blk_size, nxt = (int(x, 16) for x in hdr[2:29].split())
        if total is None:
            total = doc_size
        out += d[addr + 31:addr + 31 + blk_size]
        addr = nxt
    return out[:total]


def is_container(b):
    return len(b) >= 16 and b[:4] == b'\xff\xff\xff\x7f'


def parse(d):
    toc = read_doc(d, 16)
    items = []
    for i in range(0, len(toc) - 11, 12):
        ha, da, _ = struct.unpack_from('<III', toc, i)
        h = read_doc(d, ha)
        ctime, mtime = struct.unpack_from('<QQ', h, 0)
        name = h[20:].decode('utf-16-le').split('\x00')[0]
        items.append((name, ctime, mtime, read_doc(d, da)))
    return items


def unpack(data, outdir, compressed=True):
    os.makedirs(outdir, exist_ok=True)
    man = []
    for name, ct, mt, raw in parse(data):
        body, comp = raw, False
        if compressed:
            try:
                body, comp = zlib.decompress(raw, -15), True
            except zlib.error:
                pass
        path = os.path.join(outdir, name)
        if is_container(body):
            unpack(body, path, compressed=False)
            man.append({'name': name, 'dir': True, 'z': comp, 'c': ct, 'm': mt})
        else:
            with open(path, 'wb') as f:
                f.write(body)
            man.append({'name': name, 'dir': False, 'z': comp, 'c': ct, 'm': mt})
    with open(os.path.join(outdir, '_manifest.json'), 'w', encoding='utf-8') as f:
        json.dump(man, f, ensure_ascii=False, indent=0)


def block(doc, min_size=0):
    size = max(len(doc), min_size)
    return b'\r\n%08x %08x %08x \r\n' % (len(doc), size, END) + doc + b'\0' * (size - len(doc))


def build(entries):
    """entries: [(name, ctime, mtime, rawbytes)] -> container bytes"""
    toc_len = 12 * len(entries)
    toc_block = 31 + max(toc_len, 512)
    pos = 16 + toc_block
    toc = b''
    chunks = []
    for name, ct, mt, raw in entries:
        hdr = struct.pack('<QQI', ct, mt, 0) + name.encode('utf-16-le') + b'\0\0\0\0'
        hb = block(hdr)
        db = block(raw)
        toc += struct.pack('<III', pos, pos + len(hb), END)
        chunks += [hb, db]
        pos += len(hb) + len(db)
    return struct.pack('<IIII', END, 0x200, 0x152, 0) + block(toc, 512) + b''.join(chunks)


def pack(indir):
    with open(os.path.join(indir, '_manifest.json'), encoding='utf-8') as f:
        man = json.load(f)
    entries = []
    for e in man:
        path = os.path.join(indir, e['name'])
        body = pack(path) if e['dir'] else open(path, 'rb').read()
        if e['z']:
            c = zlib.compressobj(9, zlib.DEFLATED, -15)
            body = c.compress(body) + c.flush()
        entries.append((e['name'], e['c'], e['m'], body))
    return build(entries)


if __name__ == '__main__':
    cmd, a, b = sys.argv[1:4]
    if cmd == 'unpack':
        unpack(open(a, 'rb').read(), b)
    else:
        open(b, 'wb').write(pack(a))
