"""Скобочный формат 1С: разбор в списки и обратно (с сохранением исходного написания значений)."""
import re


def parse(text):
    if text.startswith('﻿'):
        text = text[1:]
    pos = 0
    n = len(text)

    def skip():
        nonlocal pos
        while pos < n and text[pos] in ' \r\n\t':
            pos += 1

    def value():
        nonlocal pos
        skip()
        if text[pos] == '{':
            pos += 1
            items = []
            skip()
            if text[pos] == '}':
                pos += 1
                return items
            while True:
                items.append(value())
                skip()
                c = text[pos]
                pos += 1
                if c == '}':
                    return items
                assert c == ',', (pos, text[pos - 20:pos + 20])
        if text[pos] == '"':
            j = pos + 1
            while True:
                k = text.index('"', j)
                if k + 1 < n and text[k + 1] == '"':
                    j = k + 2
                    continue
                s = text[pos:k + 1]
                pos = k + 1
                return s
        j = pos
        while pos < n and text[pos] not in ',}':
            pos += 1
        return text[j:pos].strip()

    res = value()
    return res


def dump(v, top=True):
    if isinstance(v, list):
        if not v:
            return '{}'
        return '{' + ','.join(('\r\n' if isinstance(x, list) else '') + dump(x, False) for x in v) + '}' if False else \
            '{\r\n' + ',\r\n'.join(dump(x, False) for x in v) + '\r\n}' if False else _compact(v)
    return v


def _compact(v):
    # формат как у платформы: после '{' перевод строки перед вложенными списками
    out = '{'
    first = True
    for x in v:
        if not first:
            out += ','
        if isinstance(x, list):
            out += '\r\n' + _compact(x)
        else:
            out += x
        first = False
    if v and isinstance(v[-1], list):
        out += '\r\n}'
    else:
        out += '}'
    return out


def text(v):
    return '﻿' + _compact(v)


def find_uuid(v, u, path=()):
    """пути ко всем вхождениям строки u"""
    res = []
    if isinstance(v, list):
        for i, x in enumerate(v):
            res += find_uuid(x, u, path + (i,))
    elif v == u:
        res.append(path)
    return res
