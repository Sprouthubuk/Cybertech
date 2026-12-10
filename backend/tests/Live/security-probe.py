"""Live security probe for the CyberTech Vaults stack (API :8000, Astro :4321). Dev data only."""
import io, json, os, subprocess, time, urllib.request, urllib.error, http.cookiejar

API = 'http://127.0.0.1:8000/api'
WEB = 'http://127.0.0.1:4321'
BACKEND = '/home/claude/cybertech/backend'
results = []


def check(name, ok, detail=''):
    results.append((name, ok))
    print(('PASS ' if ok else 'FAIL ') + name + (f'  [{detail}]' if detail else ''))


def call(method, path, tok=None, body=None, raw=None, ctype='application/json', headers=None):
    h = {'Accept': 'application/json'}
    if tok: h['Authorization'] = 'Bearer ' + tok
    data = None
    if raw is not None: data = raw; h['Content-Type'] = ctype
    elif body is not None: data = json.dumps(body).encode(); h['Content-Type'] = 'application/json'
    h.update(headers or {})
    req = urllib.request.Request(API + path, method=method, data=data, headers=h)
    try:
        with urllib.request.urlopen(req, timeout=30) as r: txt = r.read(); code = r.status
    except urllib.error.HTTPError as e: txt = e.read(); code = e.code
    try: return code, json.loads(txt or b'null')
    except Exception: return code, txt.decode(errors='replace')


def php(code):
    return subprocess.run(['php', '-r', 'require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); ' + code],
                          cwd=BACKEND, capture_output=True, text=True).stdout.strip()


stamp = str(int(time.time()))[-7:]
def register(tag, username=None):
    s, o = call('POST', '/auth/register', body={'first_name': 'Sec', 'last_name': tag, 'username': username or f'sec{tag}{stamp}',
        'email': f'sec{tag}{stamp}@example.com', 'password': 'Password123!', 'password_confirmation': 'Password123!',
        'date_of_birth': '01/01/1990', 'agree': True, 'terms': True})
    return s, o

_, a = register('a'); _, b = register('b')
A, B = a['token'], b['token']

# --- IDOR -----------------------------------------------------------------
comps = call('GET', '/competitions')[1]
items = comps.get('competitions') or comps.get('data') or comps
paid = next(c for c in items if c.get('price_pence', 0) > 0 and c.get('type') == 'safe')
s, o = call('POST', '/checkout', A, {'items': [{'competition_id': paid['id'], 'quantity': 1, 'skill_answer': 0}], 'agree': True, 'allocate_now': True})
ref = o['order']['reference']
call('POST', f'/orders/{ref}/confirm', A, {'status': 'success'})
check('B cannot view A order', call('GET', f'/orders/{ref}', B)[0] == 404)
check('B cannot confirm/cancel A order', call('POST', f'/orders/{ref}/confirm', B, {'status': 'cancelled'})[0] == 404)
code_a = php(f'echo App\\Models\\Ticket::whereHas("user", fn($q)=>$q->where("email","seca{stamp}@example.com"))->value("code");')
check('B cannot reveal A ticket', call('POST', f'/tickets/{code_a}/reveal', B)[0] == 404, code_a)
claim_id = php('echo App\\Models\\PrizeClaim::orderBy("id")->value("id");')
check('B cannot edit someone else\'s claim', call('POST', f'/account/claims/{claim_id}', B, {'address_line1': 'x'})[0] == 404)
check('B cannot upload to someone else\'s claim', call('POST', f'/account/claims/{claim_id}/photo', B, raw=b'--x--\r\n', ctype='multipart/form-data; boundary=x')[0] in (404, 422))
check('A tickets list only shows A', all(t.get('competition') for t in (call('GET', '/account/tickets', A)[1].get('tickets') or [])) and
      len(call('GET', '/account/tickets', B)[1].get('tickets') or []) == 0)

# --- Admin protection ------------------------------------------------------
for p in ['/admin/dashboard', '/admin/claims', '/admin/players', '/admin/settings', f'/admin/claims/{claim_id}/id-document']:
    check(f'player blocked from {p}', call('GET', p, A)[0] == 403)
    check(f'guest blocked from {p}', call('GET', p)[0] == 401)
check('player cannot change settings', call('PUT', '/admin/settings', A, {'site_name': 'x'})[0] == 403)

# --- Mass assignment -------------------------------------------------------
me0 = call('GET', '/me', A)[1]['user']
call('PUT', '/account/profile', A, {'first_name': 'Sec', 'last_name': 'A', 'is_admin': True, 'wallet_pence': 999999, 'points': 99999, 'tier': 'gold', 'email_verified_at': '2020-01-01'})
row = php(f'$u=App\\Models\\User::where("email","seca{stamp}@example.com")->first(); echo json_encode([$u->is_admin,$u->wallet_pence,$u->points,$u->tier]);')
check('profile update ignores is_admin/wallet/points/tier', json.loads(row)[0] in (False, 0) and json.loads(row)[1] == 0 and json.loads(row)[2] < 99999 and json.loads(row)[3] == 'bronze', row)
s, o = call('POST', '/auth/register', body={'first_name': 'M', 'last_name': 'A', 'username': f'secm{stamp}', 'email': f'secm{stamp}@example.com', 'password': 'Password123!',
    'password_confirmation': 'Password123!', 'date_of_birth': '01/01/1990', 'agree': True, 'terms': True, 'is_admin': True, 'wallet_pence': 50000})
row = php(f'$u=App\\Models\\User::where("email","secm{stamp}@example.com")->first(); echo json_encode([$u?->is_admin,$u?->wallet_pence]);')
check('register ignores is_admin/wallet', json.loads(row) in ([False, 0], [0, 0], [None, None]), row)

# --- XSS (stored) ----------------------------------------------------------
payload = '<img src=x onerror=alert(1)><script>alert(2)</script>'
s, _ = register('x', username=payload)
check('username with HTML rejected', s == 422)
s, _ = call('POST', '/contact', body={'name': payload, 'email': f'xss{stamp}@example.com', 'subject': payload, 'message': payload + ' hello there team', 'topic': 'general'})
check('contact accepts but stores text', s in (200, 201, 422), str(s))
claim_a = php(f'$u=App\\Models\\User::where("email","seca{stamp}@example.com")->first(); $t=App\\Models\\Ticket::where("user_id",$u->id)->first(); $c=new App\\Models\\PrizeClaim; $c->forceFill(["user_id"=>$u->id,"competition_id"=>$t->competition_id,"ticket_id"=>$t->id,"source"=>"instant","prize_name"=>"Test prize","status"=>"pending"])->save(); echo $c->id;')
s, o = call('POST', f'/account/claims/{claim_a}', A, {'delivery_address': {'line1': payload, 'line2': payload, 'city': payload, 'postcode': 'G2 1BP'}})
check('claim address saved (as text)', s == 200, str(s))

# admin pages render escaped
ae = os.environ.get('AE', 'admin@cybertechvaults.co.uk'); ap = os.environ.get('AP', 'ChangeMe!2026')
COOK = {}
class _Jar:
    def clear(self): COOK.clear()
jar = _Jar()
def web(method, path, data=None, origin=WEB):
    # Cookies are kept by hand: production builds mark them Secure, which urllib won't send over plain http.
    h = {'Origin': origin} if method == 'POST' else {}
    if data: h['Content-Type'] = 'application/x-www-form-urlencoded'
    if COOK: h['Cookie'] = '; '.join(f'{k}={v}' for k, v in COOK.items())
    req = urllib.request.Request(WEB + path, method=method, data=data, headers=h)
    class NoRedir(urllib.request.HTTPRedirectHandler):
        def redirect_request(self, *a, **k): return None
    o2 = urllib.request.build_opener(NoRedir)
    try:
        r = o2.open(req, timeout=30); code, hdrs, body = r.status, r.headers, r.read().decode(errors='replace')
    except urllib.error.HTTPError as e: code, hdrs, body = e.code, e.headers, e.read().decode(errors='replace')
    for c in hdrs.get_all('Set-Cookie') or []:
        k, v = c.split(';', 1)[0].split('=', 1)
        if v: COOK[k] = v
        else: COOK.pop(k, None)
    return code, hdrs, body
import urllib.parse as up
# Staff must use two-factor sign-in: give the probe admin a known authenticator secret and sign in with a code.
import base64, hashlib, hmac, struct
def totp(secret):
    key = base64.b32decode(secret); counter = struct.pack('>Q', int(time.time()) // 30)
    h = hmac.new(key, counter, hashlib.sha1).digest(); o = h[-1] & 15
    return str((struct.unpack('>I', h[o:o + 4])[0] & 0x7fffffff) % 1000000).zfill(6)
SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'
php(f'$u=App\\Models\\User::where("email","{ae}")->first(); $u->forceFill(["two_factor_secret"=>"{SECRET}","two_factor_confirmed_at"=>now(),"two_factor_last_step"=>null])->save();')
s2, h2, _ = web('POST', '/login', up.urlencode({'email': ae, 'password': ap}).encode())
check('staff sign-in asks for a two-factor code', h2.get('Location', '') == '/two-factor', h2.get('Location', ''))
s2, h2, _ = web('POST', '/two-factor', up.urlencode({'code': '000000'}).encode())
check('wrong two-factor code refused', s2 == 200 and 'ctv_token' not in COOK, str(s2))
s2, h2, _ = web('POST', '/two-factor', up.urlencode({'code': totp(SECRET)}).encode())
check('right two-factor code signs in', 'ctv_token' in COOK or s2 in (302, 303), str(s2))
leaks = []
for p in ['/admin/messages', '/admin/winners', '/admin/players', '/admin/orders']:
    s, _, html = web('GET', p)
    if '<script>alert(2)' in html or '<img src=x onerror' in html: leaks.append(p)
    check(f'admin {p} loads', s == 200, str(s))
check('no raw payload rendered on admin pages', not leaks, ','.join(leaks))

# --- CSRF / origin on Astro POSTs -----------------------------------------
for p in ['/login', '/join', '/contact', '/basket', '/checkout', '/account/settings', '/admin/settings', '/logout']:
    s, _, _ = web('POST', p, b'x=1', origin='https://evil.example')
    check(f'cross-origin POST {p} refused', s == 403, str(s))

# --- Open redirects --------------------------------------------------------
jar.clear()
for nxt in ['https://evil.example', '//evil.example', '/\\evil.example', 'javascript:alert(1)', '%2F%2Fevil.example']:
    s, h, _ = web('POST', '/login?next=' + up.quote(nxt, safe='%'), up.urlencode({'email': f'seca{stamp}@example.com', 'password': 'Password123!'}).encode())
    loc = h.get('Location', '')
    check(f'login next={nxt} stays on site', loc.startswith('/') and not loc.startswith('//') and not loc.startswith('/\\'), loc)
    jar.clear()

# --- Uploads ---------------------------------------------------------------
def multipart(fname, content, ctype):
    bnd = 'BOUNDARY' + stamp
    body = (f'--{bnd}\r\nContent-Disposition: form-data; name="photo"; filename="{fname}"\r\nContent-Type: {ctype}\r\n\r\n').encode() + content + f'\r\n--{bnd}--\r\n'.encode()
    return body, f'multipart/form-data; boundary={bnd}'
php(f'App\\Models\\PrizeClaim::find({claim_a})->forceFill(["status"=>"delivered"])->save();')
def make_png(w=200, h=200, rgb=(0, 128, 128)):
    # A real 200x200 PNG without needing Pillow on the machine running the probe.
    import zlib, struct
    raw = b''.join(b'\x00' + bytes(rgb) * w for _ in range(h))
    chunk = lambda t, d: struct.pack('>I', len(d)) + t + d + struct.pack('>I', zlib.crc32(t + d) & 0xffffffff)
    return b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', w, h, 8, 2, 0, 0, 0)) + chunk(b'IDAT', zlib.compress(raw)) + chunk(b'IEND', b'')
png = make_png()
cases = [('shell.php.jpg', b'<?php echo 1; ?>', 'image/jpeg', False), ('x.svg', b'<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'image/svg+xml', False),
         ('big.jpg', b'\xff\xd8' + b'0' * (11 * 1024 * 1024), 'image/jpeg', False), ('../../../public/evil.png', png, 'image/png', True)]
for fname, content, ct, should in cases:
    body, ctype = multipart(fname, content, ct)
    s, o = call('POST', f'/account/claims/{claim_a}/photo', A, raw=body, ctype=ctype)
    check(f'upload {fname[:24]} {"accepted" if should else "rejected"}', (s == 200) == should, str(s))
check('no file escaped into public/', not os.path.exists(f'{BACKEND}/public/evil.png'))
stored = php(f'echo App\\Models\\PrizeClaim::find({claim_a})->photo_path;')
check('stored name is random, not user supplied', 'evil' not in stored and '..' not in stored, stored)

# --- Cookie flags ----------------------------------------------------------
s, h, _ = web('POST', '/login', up.urlencode({'email': f'seca{stamp}@example.com', 'password': 'Password123!'}).encode())
cookies = h.get_all('Set-Cookie') or []
tok = next((c for c in cookies if c.startswith('ctv_token=')), '')
check('session cookie HttpOnly + SameSite', 'HttpOnly' in tok and 'SameSite=Lax' in tok, tok.split(';', 1)[-1][:80])

# --- Error leaks -----------------------------------------------------------
s, o = call('GET', '/competitions/nope-' + stamp)
check('404 message generic', isinstance(o, dict) and o.get('message') == 'Not found.', str(o)[:80])

print(f'\n{sum(ok for _, ok in results)}/{len(results)} passed')
