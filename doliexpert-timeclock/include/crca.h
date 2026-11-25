#pragma once
//
// CRC_A (ISO/IEC 14443-3, annexe B), calcule en logiciel.
// Sert de reference pour le test fonctionnel du RC522 (V2.3) : on demande au
// coprocesseur de la puce de calculer le CRC d'un motif connu, et on compare.
// Une puce figee ne repond pas ou rend une valeur fausse, meme quand ses
// registres de version et d'antenne se lisent normalement.
//
#include <stdint.h>
#include <stddef.h>

// Retourne le CRC, octet de poids faible en premier (ordre du RC522 :
// CRCResultRegL puis CRCResultRegH).
inline uint16_t crcA(const uint8_t* data, size_t len) {
  uint16_t crc = 0x6363;                 // valeur initiale ISO 14443 type A
  for (size_t i = 0; i < len; i++) {
    uint8_t ch = data[i] ^ (uint8_t)(crc & 0xFF);
    ch ^= (uint8_t)(ch << 4);
    crc = (uint16_t)((crc >> 8) ^ ((uint16_t)ch << 8) ^ ((uint16_t)ch << 3) ^ (ch >> 4));
  }
  return crc;
}
