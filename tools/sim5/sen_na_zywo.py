#!/usr/bin/env python3
"""Noc na zywo (firmware 5.8.0, strona 5.12.0): ten sam stan snu na urzadzeniu i na stronie w trakcie nocy.
Uzycie: python3 sen_na_zywo.py DZIENNIK.csv KATALOG_Z_NOCAMI [od_nocy]. Poprawny wynik: 0 roznic."""
import subprocess,os,sys,glob,shutil,tempfile
H=os.path.dirname(os.path.abspath(__file__)); V=os.path.join(H,'..','..','v5'); W=tempfile.mkdtemp(); os.environ['TZ']='Europe/Warsaw'
open(W+'/cam_glue.h','w').write(subprocess.run([sys.executable,H+'/cam_glue.py',V+'/host_sync.cpp'],capture_output=True,text=True,check=True).stdout)
subprocess.run(['g++','-std=c++17','-O1','-w','-I'+V,'-I'+W,H+'/sen_porownanie.cpp',V+'/store.cpp',V+'/stats.cpp','-o',W+'/eq'],check=True)
csv,noce=sys.argv[1:3]; since=sys.argv[3] if len(sys.argv)>3 else ''
D=W+'/dane'; os.makedirs(D+'/noce'); shutil.copytree(noce,D+'/pelne'); tot=bad=0; linie={}
for f in sorted(glob.glob(noce+'/noc_*.json')):
    n=os.path.basename(f)[4:14]
    if n>=since and '"feat"' in open(f).read():
        for x in glob.glob(W+'/j.*'): os.remove(x)
        a=subprocess.run(['php','-d','date.timezone=Europe/Warsaw',H+'/sen_na_zywo.php',D,csv,n,W+'/j'],capture_output=True,text=True); A=a.stdout.strip().split('\n')
        if a.stderr.strip() or 'Warning' in a.stdout: print(n,a.stderr[:300],a.stdout[:300])
        ts=[x.split()[0] for x in A if x[:1].isdigit()]
        if ts:
            B=subprocess.run([W+'/eq',csv,','.join(ts),W+'/j','zywo'],capture_output=True,text=True).stdout.strip().split('\n')
            for x,y in zip(A,B):
                p=y.split(' | '); y2=' | '.join(p[:2]); tot+=1; xa,xe=x.rsplit(' est ',1); ya,ye=y2.rsplit(' est ',1); k=' '.join(p[2].split()[:3]); linie[k]=linie.get(k,0)+1
                if xa.strip()!=ya.strip() or abs(int(xe)-int(ye))>1:
                    bad+=1
                    if bad<6: print(n,'\nPHP',x,'\nC++',y)
    shutil.copy(f,D+'/noce/')
print('chwil',tot,'roznic',bad); print('napisy na urzadzeniu:',sorted(linie.items(),key=lambda x:-x[1])[:14]); sys.exit(1 if bad else 0)
