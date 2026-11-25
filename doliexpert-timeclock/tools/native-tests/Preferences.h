// Stub de test natif : emule la NVS ESP32 en memoire.
#pragma once
#include <map>
#include <string>
#include <cstdint>
#include <cstring>
class Preferences {
  std::map<std::string,std::string>* s; std::map<std::string,uint32_t>* u; bool open=false;
  static std::map<std::string,std::string> S; static std::map<std::string,uint32_t> U;
public:
  bool begin(const char*, bool=false){ s=&S; u=&U; open=true; return true; }
  bool isKey(const char* k){ return S.count(k)||U.count(k); }
  size_t putString(const char* k, const char* v){ S[k]=v?v:""; return strlen(v?v:""); }
  size_t getString(const char* k, char* out, size_t max){
    auto it=S.find(k); if(it==S.end()){ if(max) out[0]='\0'; return 0; }
    size_t n=0; while(n+1<max && n<it->second.size()){ out[n]=it->second[n]; n++; }
    out[n]='\0'; return n;
  }
  size_t putUInt(const char* k, uint32_t v){ U[k]=v; return 4; }
  uint32_t getUInt(const char* k, uint32_t def){ auto it=U.find(k); return it==U.end()?def:it->second; }
  // Blobs (boite noire V2.3) : stockes comme chaines binaires
  size_t putBytes(const char* k, const void* v, size_t n){ S[std::string("b:")+k]=std::string((const char*)v,n); return n; }
  size_t getBytesLength(const char* k){ auto it=S.find(std::string("b:")+k); return it==S.end()?0:it->second.size(); }
  size_t getBytes(const char* k, void* out, size_t max){
    auto it=S.find(std::string("b:")+k); if(it==S.end()) return 0;
    size_t n=it->second.size()<max?it->second.size():max; memcpy(out,it->second.data(),n); return n;
  }
  bool clear(){ S.clear(); U.clear(); return true; }
  void end(){ open=false; }
  static void wipe(){ S.clear(); U.clear(); }
};
