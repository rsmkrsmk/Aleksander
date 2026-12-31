// porownanie snu: C++ (stats.cpp) vs PHP (Domain) na tych samych danych
#include "store.h"
#include "stats.h"
#include "app_config.h"
#include <cstdio>
#include <cstdlib>
#include <cstring>
#include <string>
#include <fstream>
#include <sstream>
static std::string rd(const char*f){std::ifstream i(f);std::stringstream s;s<<i.rdbuf();return s.str();}
#include "cam_glue.h"   // z cam_glue.py
int main(int c,char**v){ setenv("TZ",TIMEZONE_RULE,1);tzset(); std::string a=rd(v[1]); std::string cj=c>3?rd(v[3]):""; parseCamSleep(cj.c_str());
 const bool zywo=c>4;   // odpowiedz strony osobno dla kazdej chwili: <plik>.<czas> (noc na zywo, 5.8.0)
 Store*s=storeParse((const uint8_t*)a.data(),a.size());
 for(const char*p=strtok(v[2],",");p;p=strtok(nullptr,",")){ time_t now=atol(p); static UiModel m; m=UiModel(); SleepState sl; StatsInput in; in.store=s;in.now=now;in.timeOk=true;in.wifiOk=true;in.cam=&camSleep;
  UiLive lv; CamSleepNight ln; if(zywo){ cj=rd((std::string(v[3])+"."+p).c_str()); parseCamSleep(cj.c_str()); parseLive(cj.c_str()); if(hostCamLive(lv,ln)) camAddLive(camSleep,ln,now); in.live=&lv; }
  statsCompute(in,m,true,&sl); printf("%ld %d %ld %ld %d |",(long)now,sl.sleeping,(long)(sl.sleeping?sl.sleepStart:0),(long)sl.lastWake,(sl.sleeping||sl.lastWake)?sl.estimated:0); for(int i=0;i<5;++i) printf(" %d/%d",m.days[i].sleepDayMin,m.days[i].sleepNightMin); printf(" est %d | %s | %s\n",m.sleepTodayEst,m.napLine,m.lastBottleEntry); } }
