#!/usr/bin/env python3
"""Porownanie snu liczonego przez firmware (v5/stats.cpp) i strone (web-php/engine/Domain.php) na tych samych danych.
Uzycie: python3 sen_porownanie.py [plik.csv [katalog panel-data z folderem noce]]
Bez argumentow: 720 porownan na danych losowych. Wymaga g++, php i strefy Europe/Warsaw. Poprawny wynik: 0 roznic."""
import subprocess,random,datetime as D,os,shutil,sys,tempfile
H=os.path.dirname(os.path.abspath(__file__)); V=os.path.join(H,'..','..','v5'); W=tempfile.mkdtemp()
open(W+'/cam_glue.h','w').write(subprocess.run([sys.executable,H+'/cam_glue.py',V+'/host_sync.cpp'],capture_output=True,text=True,check=True).stdout)
subprocess.run(['g++','-std=c++17','-O1','-w','-I'+V,'-I'+W,H+'/sen_porownanie.cpp',V+'/store.cpp',V+'/stats.cpp','-o',W+'/eq'],check=True)
os.environ['TZ']='Europe/Warsaw'
def run(csv,times,data=None):
    ts=','.join(map(str,times)); js=W+'/cs.json'
    if os.path.exists(js): os.remove(js)
    a=subprocess.run(['php','-d','date.timezone=Europe/Warsaw',H+'/sen_porownanie.php',csv,ts,js if data else '']+([data] if data else []),capture_output=True,text=True).stdout.strip().split('\n')
    b=subprocess.run([W+'/eq',csv,ts]+([js] if data else []),capture_output=True,text=True).stdout.strip().split('\n')
    bad=0
    for x,y in zip(a,b):
        y2=' | '.join(y.split(' | ')[:2])
        # dzien w srodku sesji >14 dni itp. nie wystepuje
        xa,xe=x.strip().rsplit(' est ',1); ya,ye=y2.strip().rsplit(' est ',1)
        if xa!=ya or abs(int(xe)-int(ye))>1:
            bad+=1
            if bad<=1 and SH[0]<6: SH[0]+=1; print('PHP',D.datetime.fromtimestamp(int(x.split()[0])),x,'\nC++',y2); shutil.copy(csv,W+'/roznica%d.csv'%SH[0])
    return len(a),bad
SH=[0]
T=lambda s:int(D.datetime.fromisoformat(s).timestamp())
if len(sys.argv)>1:
    base=int(D.datetime.now().timestamp())
    print(sys.argv[1],run(sys.argv[1],[base-3600*k*5 for k in range(100)],sys.argv[2] if len(sys.argv)>2 else None))
tot=[0,0]
for seed in range(60):
    R=random.Random(seed); rows=[]; t=D.datetime(2026,10,10,6,0) if seed%2 else D.datetime(2026,12,1,6,0); end=t+D.timedelta(days=20)
    f=lambda x,k,m=0:rows.append(f"{x:%Y-%m-%d},{x:%H:%M},{k},{m}")
    while t<end:
        f(t,'KARMIENIE')
        if R.random()<.5: f(t,'MLEKO_MATKI',60)
        old=R.random()<.4
        if old and R.random()<.6: f(t+D.timedelta(minutes=R.randint(0,9)),'SEN_STOP')
        if R.random()<.97: f(t-D.timedelta(minutes=30),'SEN_STOP',0 if old else 1); f(t+D.timedelta(minutes=60),'SEN_START',0 if old else 1)
        for _ in range(R.choice([0,0,1,2,3])):
            f(t+D.timedelta(minutes=R.randint(1,170)),R.choice(['SEN_START','SEN_STOP']))
        t+=D.timedelta(minutes=R.randint(20,330))
    if seed%5==0: rows.sort(key=lambda r:r[:16])
    open(W+'/rnd.csv','w').write('data,godzina,typ,ml,piers_lewa_min,piers_prawa_min\n'+'\n'.join(rows)+'\n')
    n,b=run(W+'/rnd.csv',[int(end.timestamp())+R.randint(3600,86400) for _ in range(12)]); tot[0]+=n; tot[1]+=b
print('losowe (karmienia co 20-330 min, przyciski, stare i nowe wpisy, zmiana czasu)',tot)
if tot[1]: print('pliki z roznicami:',W)
sys.exit(1 if tot[1] else 0)
