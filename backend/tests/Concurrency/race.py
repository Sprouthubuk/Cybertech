import json, threading, urllib.request, sys, time
d=json.load(open(sys.argv[1] if len(sys.argv)>1 else '/tmp/race.json')); A=(sys.argv[2] if len(sys.argv)>2 else 'http://127.0.0.1:8000')+'/api'
def call(method, path, tok, body=None):
    req=urllib.request.Request(A+path, method=method, data=json.dumps(body).encode() if body is not None else None, headers={'Accept':'application/json','Content-Type':'application/json','Authorization':'Bearer '+tok})
    try:
        with urllib.request.urlopen(req, timeout=30) as r: return r.status, json.loads(r.read() or b'null')
    except urllib.error.HTTPError as e:
        try: return e.code, json.loads(e.read() or b'null')
        except Exception: return e.code, None
def parallel(fns):
    out=[None]*len(fns); ts=[]
    for i,f in enumerate(fns):
        t=threading.Thread(target=lambda i=i,f=f: out.__setitem__(i,f())); ts.append(t)
    for t in ts: t.start()
    for t in ts: t.join()
    return out
T=d['tokens']; C=d['comp']; F=d['free']; BIG=d['big']
# A: 10 players race for a 10-ticket drop with 2 tickets each (only 5 can win holds)
res=parallel([lambda t=t: call('POST','/checkout',t,{'items':[{'competition_id':C,'quantity':2,'skill_answer':0}],'agree':True,'allocate_now':True}) for t in T[1:11]])
ok=[r for r in res if r[0]==200]; print('A holds granted:', len(ok), 'of 10 (max 5 allowed)', [r[0] for r in res])
# pay them all concurrently, plus double-confirm each
refs=[(T[1+i], r[1]['order']['reference']) for i,r in enumerate(res) if r[0]==200]
res2=parallel([lambda t=t,ref=ref: call('POST',f'/orders/{ref}/confirm',t,{'status':'success'}) for t,ref in refs]*2)
print('A confirms:', [r[1]['order']['status'] if r[0]==200 else r[0] for r in res2])
# B: wallet race: 5 parallel checkouts using £5 credit on a £3.49 bundle each
res=parallel([lambda: call('POST','/checkout',T[0],{'items':[{'competition_id':BIG,'quantity':1,'skill_answer':0}],'agree':True,'allocate_now':True,'use_wallet':True}) for _ in range(5)])
print('B wallet orders:', [ (r[0], r[1]['order']['wallet_pence'] if r[0]==200 else (r[1] or {}).get('message','')[:50]) for r in res])
# C: free entry double claim
res=parallel([lambda: call('POST','/free-entry',T[11],{'competition_id':F,'skill_answer':0,'agree':True}) for _ in range(6)])
print('C free claims statuses:', [r[0] for r in res])
# E: tier bonus once: player 12 makes 4 parallel £31.99 orders (crosses Silver 2,500 once)
res=parallel([lambda: call('POST','/checkout',T[12],{'items':[{'competition_id':BIG,'quantity':10,'skill_answer':0}],'agree':True,'allocate_now':True}) for _ in range(4)])
refs=[r[1]['order']['reference'] for r in res if r[0]==200]
parallel([lambda ref=ref: call('POST',f'/orders/{ref}/confirm',T[12],{'status':'success'}) for ref in refs])
print('E orders placed:', len(refs))
