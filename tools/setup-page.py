#!/usr/bin/env python3
"""SETUP.md -> chabadbuffalo.com/chabad-mail/setup/index.html (keeps the page's head and top buttons, replaces the guide)."""
import html, re, sys
md_path, page = sys.argv[1], sys.argv[2]

def slug(t):
    t = re.sub(r'<[^>]+>', '', t).lower()
    t = re.sub(r"[^a-z0-9]+", '-', t)
    return t.strip('-')

def inline(t):
    codes = []
    def keep(m):
        codes.append('<code>' + html.escape(m.group(1), quote=False) + '</code>'); return '\x00%d\x00' % (len(codes) - 1)
    t = re.sub(r'`([^`]+)`', keep, t)
    t = html.escape(t, quote=False)
    t = re.sub(r'\[([^\]]+)\]\(([^)\s]+)\)', lambda m: '<a href="%s">%s</a>' % (m.group(2).replace('SETUP.md', 'https://github.com/chabadbuffalo/chabad-mail/blob/main/SETUP.md') if m.group(2).endswith('.md') else m.group(2), m.group(1)), t)
    t = re.sub(r'\*\*(.+?)\*\*', r'<strong>\1</strong>', t)
    t = re.sub(r'(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])', r'<em>\1</em>', t)
    return re.sub(r'\x00(\d+)\x00', lambda m: codes[int(m.group(1))], t)

lines = open(md_path, encoding='utf-8').read().split('\n')
out, i = [], 0
def list_block(i):
    """nested lists by indentation; returns (html, next i)"""
    def parse(i, ind):
        first = lines[i].lstrip(); kind = 'ol' if re.match(r'\d+\.\s', first) else 'ul'
        items = []
        while i < len(lines):
            l = lines[i]
            if not l.strip():
                # blank line: list continues only if the next line is still part of it
                j = i + 1
                if j < len(lines) and re.match(r'\s*([-*]|\d+\.)\s', lines[j]) and len(lines[j]) - len(lines[j].lstrip()) >= ind: i = j; continue
                break
            cur = len(l) - len(l.lstrip())
            m = re.match(r'\s*([-*]|\d+\.)\s+(.*)', l)
            if m and cur == ind:
                items.append([inline(m.group(2))]); i += 1
            elif m and cur > ind and items:
                sub, i = parse(i, cur); items[-1].append(sub)
            elif cur > ind and items and l.strip().startswith('```'):
                j = i + 1; code = []
                while j < len(lines) and not lines[j].strip().startswith('```'): code.append(lines[j][cur:] if lines[j][:cur].strip() == '' else lines[j].strip()); j += 1
                items[-1].append('<pre><code>' + html.escape('\n'.join(code), quote=False) + '</code></pre>'); i = j + 1
            elif cur > ind and items:
                items[-1].append('<br>' + inline(l.strip())); i += 1
            else: break
        return '<%s>%s</%s>' % (kind, ''.join('<li>' + ''.join(x) + '</li>' for x in items), kind), i
    return parse(i, len(lines[i]) - len(lines[i].lstrip()))

while i < len(lines):
    l = lines[i]; s = l.strip()
    if not s: i += 1; continue
    if s.startswith('```'):
        j = i + 1; code = []
        while not lines[j].strip().startswith('```'): code.append(lines[j]); j += 1
        out.append('<pre><code>' + html.escape('\n'.join(code), quote=False) + '</code></pre>'); i = j + 1; continue
    m = re.match(r'(#{1,4})\s+(.*)', l)
    if m:
        n = len(m.group(1)); t = inline(m.group(2)); out.append('<h%d id="%s">%s</h%d>' % (n, slug(t), t, n)); i += 1; continue
    if s == '---': out.append('<hr>'); i += 1; continue
    if s.startswith('>'):
        q = []
        while i < len(lines) and lines[i].strip().startswith('>'): q.append(lines[i].strip()[1:].strip()); i += 1
        out.append('<blockquote>' + inline(' '.join(q)) + '</blockquote>'); continue
    if s.startswith('|'):
        rows = []
        while i < len(lines) and lines[i].strip().startswith('|'): rows.append([c.strip() for c in lines[i].strip().strip('|').split('|')]); i += 1
        h, body = rows[0], rows[2:]
        out.append('<div class="tbl"><table><thead><tr>' + ''.join('<th>%s</th>' % inline(c) for c in h) + '</tr></thead><tbody>' + ''.join('<tr>' + ''.join('<td>%s</td>' % inline(c) for c in r) + '</tr>' for r in body) + '</tbody></table></div>'); continue
    if re.match(r'\s*([-*]|\d+\.)\s', l):
        h, i = list_block(i); out.append(h); continue
    p = []
    while i < len(lines) and lines[i].strip() and not re.match(r'\s*(#|```|\||>|[-*]\s|\d+\.\s|---$)', lines[i]): p.append(lines[i].strip()); i += 1
    if not p: p.append(s); i += 1
    out.append('<p>' + inline(' '.join(p)) + '</p>')

old = open(page, encoding='utf-8').read()
a = old.index('<h1 '); b = old.index('\n<hr><p style="color:var(--mut);font-size:14px">Made by')
open(page, 'w', encoding='utf-8').write(old[:a] + '\n'.join(out) + '\n' + old[b:])
print('ok', len(out), 'blocks')
