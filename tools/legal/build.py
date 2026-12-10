"""Turn Sprintlaw's Word documents into the HTML shown on the policy pages.

Run after dropping a new version of a .docx in this folder:
    python3 tools/legal/build.py
Writes frontend/src/content/legal/<name>.html. The wording is used exactly as supplied.
"""
import re, subprocess, pathlib
HERE = pathlib.Path(__file__).parent
OUT = HERE.parent.parent / 'frontend/src/content/legal'
SITE = 'cybertechvaults.co.uk'

def convert(name):
    html = subprocess.run(['pandoc', str(HERE / f'{name}.docx'), '-t', 'html5', '--wrap=none'], capture_output=True, text=True, check=True).stdout
    body = html.strip()
    # Drop the title and the "CyberTech Vaults Ltd – cybertechvaults.co.uk" line: the page has its own heading.
    for _ in range(2):
        m = re.match(r'<p>(<strong>[A-Z ]+</strong>|CyberTech Vaults Ltd –[^<]*)</p>\s*', body)
        if m:
            body = body[m.end():]
    def heading(m):
        text = m.group(1).strip()
        # Numbered section headings (and "Key points…") become headings; other bold-only lines are sub-headings.
        if re.match(r'\d+\.\s', text) or text.lower().startswith('key points'):
            return f'<h2 id="{slug(text)}">{text}</h2>'
        return f'<h3>{text}</h3>'
    body = re.sub(r'<p><strong>([^<]+)</strong></p>', heading, body)
    # Word bullets sometimes arrive as one list item holding several paragraphs: split them back out.
    body = re.sub(r'<ul>.*?</ul>', lambda m: m.group(0).replace('</p>\n<p>', '</p></li>\n<li><p>'), body, flags=re.S)
    body = re.sub(r'<table[^>]*>', '<div class="tbl"><table>', body).replace('</table>', '</table></div>')
    body = re.sub(r'<col[^>]*/?>|</?colgroup>', '', body)
    body = re.sub(r' style="[^"]*"', '', body)
    body = linkify(body)
    return body

def slug(t):
    return re.sub(r'[^a-z0-9]+', '-', t.lower()).strip('-')

def linkify(h):
    def text_only(fn):
        # Only touch text between tags, never inside attributes.
        return lambda s: re.sub(r'>([^<]+)<', lambda m: '>' + fn(m.group(1)) + '<', s)
    def links(t):
        t = re.sub(r'\b([\w.+-]+@[\w-]+\.[\w.]+\w)', r'<a href="mailto:\1">\1</a>', t)
        def site(m):
            path = m.group(1) or ''
            return f'<a href="{path or "/"}">{SITE}{path}</a>'
        t = re.sub(r'(?<![@\w/.])' + re.escape(SITE) + r'((?:/[a-z-]+)+)?', site, t)
        t = re.sub(r'(?<![@\w/.-])((?:ico\.org\.uk|citizensadvice\.org\.uk|gamcare\.org\.uk|samaritans\.org|allaboutcookies\.org)(?:/[\w/-]*[\w])?)', r'<a href="https://\1" target="_blank" rel="noopener">\1</a>', t)
        return t
    h = text_only(links)(h)
    # "/policies/responsible-play and /policies/complaints" style follow-ons.
    h = re.sub(r'(?<=[ ,])(/policies/[a-z-]+)', r'<a href="\1">\1</a>', h)
    return h

for name in ['competition-terms', 'privacy', 'cookies', 'website-terms']:
    (OUT / f'{name}.html').write_text(convert(name) + '\n')
    print(name, 'ok')
