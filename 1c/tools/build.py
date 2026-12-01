"""Сборка расширения СкладСборка (.cfe) без конфигуратора.

На компьютере стоит только тонкий клиент, конфигуратора нет, поэтому .cfe собирается напрямую:
контейнер v8 (v8c.py), объекты в скобочном формате (brace.py), хэши в configinfo (rehash.py).

Каркас (корневой объект, язык, заголовок configinfo) берётся из любого установленного в эту базу расширения
с назначением «Дополнение», выгруженного через РасширениеКонфигурации.ПолучитьДанные() и распакованного
v8c.py unpack. Из каркаса берётся только формат: все объекты-потомки удаляются, идентификаторы заменяются.

  python -I build.py <распакованный каркас> <имя корневого объекта каркаса> <выход.cfe>

Идентификаторы своих объектов фиксированы (ниже), чтобы повторная сборка обновляла то же расширение.
"""
import json, os, re, shutil, sys, tempfile, uuid

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
import brace, rehash, v8c

NAME = 'СкладСборка'
SYNONYM = 'Склад: сборка заказов'
PREFIX = 'СкладСборка_'
VERSION = '1.12.0'
MODULE = 'СкладСборка_Обмен'
JOB = 'СкладСборка_Обмен'

# Постоянные идентификаторы объектов расширения.
ID = {
    'root': 'b7c2a0e4-3f51-4c8e-9a2d-6e1f0c5b7a01',
    'name': 'b7c2a0e4-3f51-4c8e-9a2d-6e1f0c5b7a02',
    'lang': 'b7c2a0e4-3f51-4c8e-9a2d-6e1f0c5b7a03',
    'module': 'b7c2a0e4-3f51-4c8e-9a2d-6e1f0c5b7a04',
    'job': 'b7c2a0e4-3f51-4c8e-9a2d-6e1f0c5b7a05',
}
CLASS_LANG = '9cd510ce-abfc-11d4-9434-004095e12fc7'
CLASS_MODULE = '0fe48980-252d-11d6-a3c7-0050bae0a776'
CLASS_JOB = '11bdaf85-d5ad-4d91-bb24-aa0eee139052'
UUID = re.compile(r'[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}')


def read(path):
    return open(path, encoding='utf-8-sig', newline='').read()


def write(path, text):
    # BOM ровно один: brace.text() уже добавляет его, utf-8-sig добавил бы второй (платформа на этом падала).
    with open(path, 'w', encoding='utf-8-sig', newline='') as f:
        f.write(text.lstrip('﻿'))


def q(s):
    return '"' + s.replace('"', '""') + '"'


def is_class_list(x):
    return (isinstance(x, list) and len(x) >= 2 and isinstance(x[0], str) and UUID.fullmatch(x[0])
            and isinstance(x[1], str) and x[1].isdigit() and len(x) == 2 + int(x[1])
            and all(isinstance(u, str) and UUID.fullmatch(u) for u in x[2:]))


def set_children(v):
    """Все списки объектов-потомков очистить, кроме языка, модуля и задания."""
    if not isinstance(v, list):
        return
    for i, x in enumerate(v):
        if is_class_list(x):
            own = {CLASS_LANG: ID['lang'], CLASS_MODULE: ID['module'], CLASS_JOB: ID['job']}.get(x[0])
            v[i] = [x[0], '1', own] if own else [x[0], '0']
        else:
            set_children(x)


def main(tpl, tpl_root, out_cfe):
    work = tempfile.mkdtemp(prefix='sklad-')
    try:
        build(tpl, tpl_root, work)
        open(out_cfe, 'wb').write(v8c.pack(work))
        print('собрано:', out_cfe, os.path.getsize(out_cfe), 'байт')
    finally:
        shutil.rmtree(work)


def build(tpl, tpl_root, d):
    man_tpl = {e['name']: e for e in json.load(open(os.path.join(tpl, '_manifest.json'), encoding='utf-8'))}
    ts = man_tpl['configinfo']['c']
    files = set(os.listdir(tpl))

    # --- корневой объект ---
    root_text = read(os.path.join(tpl, tpl_root))
    v = brace.parse(root_text)
    lang_tpl = None
    for x in v[3][1]:
        if isinstance(x, list) and x and x[0] == CLASS_LANG:
            lang_tpl = x[2]
    set_children(v)
    v[1] = [ID['root']]
    hdr = v[3][1][1]                      # {76,{0,{3,{1,0,<id>},"Имя",{синоним},...}},...}
    names = hdr[1][1]
    names[1] = ['1', '0', ID['name']]
    names[2] = q(NAME)
    names[3] = ['1', '"ru"', q(SYNONYM)]
    text = brace.text(v)
    # Прочие собственные идентификаторы каркаса — заменить на новые, детерминированно: имена файлов каркаса
    # и внутренние идентификаторы блоков {1,0,<id>}. Идентификаторы классов метаданных остаются.
    internal = set(re.findall(r'\{1,0,(' + UUID.pattern + r')\}', text))
    for u in sorted(set(UUID.findall(text))):
        if (u in files or u in internal) and u != lang_tpl and u not in ID.values():
            text = text.replace(u, str(uuid.uuid5(uuid.UUID(ID['root']), u)))
    text = text.replace(lang_tpl, ID['lang'])
    # Поставщик, версия, ссылки, префикс.
    t = brace.parse(text)
    h = t[3][1][1]
    for i, x in enumerate(h):
        if isinstance(x, list) and len(x) == 3 and x[1] == '"ru"' and i > 1:
            h[i] = ['0']
    text = brace.text(t)
    text = re.sub(r',"[^"]*(?:""[^"]*)*","[0-9][0-9.]*","",1,', ',"","%s","",1,' % VERSION, text, count=1)
    m = re.search(r'\},2,"([^"]+)",(\d{5}),', text)
    assert m, 'не найден префикс расширения'
    text = text[:m.start(1)] + PREFIX + text[m.end(1):]
    write(os.path.join(d, ID['root']), text)

    # --- язык (заимствованный «Русский») ---
    lang = read(os.path.join(tpl, lang_tpl)).replace(lang_tpl, ID['lang'])
    write(os.path.join(d, ID['lang']), lang)

    # --- общий модуль: сервер, привилегированный ---
    write(os.path.join(d, ID['module']),
          '{1,\r\n{12,\r\n{3,\r\n{1,0,%s},%s,\r\n{1,"ru",%s},"",0,0,00000000-0000-0000-0000-000000000000,0},0,1,0,0,0,0,0,1},0}'
          % (ID['module'], q(MODULE), q('Склад: обмен с сервером')))
    mdir = os.path.join(d, ID['module'] + '.0')
    os.makedirs(mdir)
    write(os.path.join(mdir, 'info'), '{3,1,0,"",0}')
    code = open(os.path.join(HERE, '..', MODULE + '.bsl'), encoding='utf-8').read().replace('\r\n', '\n').replace('\n', '\r\n')
    write(os.path.join(mdir, 'text'), code)
    json.dump([{'name': 'info', 'dir': False, 'z': False, 'c': ts, 'm': ts},
               {'name': 'text', 'dir': False, 'z': False, 'c': ts, 'm': ts}],
              open(os.path.join(mdir, '_manifest.json'), 'w', encoding='utf-8'))

    # --- регламентное задание: предопределённое, метод СкладСборка_Обмен.Обмен ---
    write(os.path.join(d, ID['job']),
          '{1,\r\n{2,\r\n{3,\r\n{1,0,%s},%s,\r\n{1,"ru",%s},"",0,0,00000000-0000-0000-0000-000000000000,0},"",%s,1,1,%s,"Обмен",3,10},0}'
          % (ID['job'], q(JOB), q('Склад: обмен'), q('Склад: обмен'), ID['module']))

    # --- configinfo: заголовок и блок корня из каркаса, хэши пересчитываются ---
    shutil.copy(os.path.join(tpl, 'configinfo'), os.path.join(d, 'configinfo'))
    man = [{'name': n, 'dir': n.endswith('.0'), 'z': True, 'c': ts, 'm': ts}
           for n in sorted([ID['root'], ID['lang'], ID['module'], ID['module'] + '.0', ID['job']])]
    man.append({'name': 'configinfo', 'dir': False, 'z': True, 'c': ts, 'm': ts})
    json.dump(man, open(os.path.join(d, '_manifest.json'), 'w', encoding='utf-8'))
    rehash.rehash(d, ID['root'])


if __name__ == '__main__':
    main(*sys.argv[1:4])
