#!/bin/bash
# Compile l'aperçu des écrans sur PC (Linux, SDL2) et produit des images
# dans tools/preview/out/. Usage : LGFX=<chemin LovyanGFX> SDL_INC=<en-têtes SDL2> ./build.sh
set -e
cd "$(dirname "$0")"
L=${LGFX:-/root/Arduino/libraries/LovyanGFX}/src
SDL_INC=${SDL_INC:-/usr/include}
mkdir -p out obj
SRCS="$(ls $L/lgfx/v1/*.cpp $L/lgfx/v1/misc/*.cpp $L/lgfx/v1/platforms/sdl/*.cpp) $L/lgfx/v1/panel/Panel_Device.cpp $L/lgfx/v1/panel/Panel_FrameBufferBase.cpp $L/lgfx/utility/*.c $L/lgfx/Fonts/efont/*.c $L/lgfx/Fonts/IPA/*.c"
OBJS=""
for f in $SRCS; do
  o=obj/$(echo $f | md5sum | cut -c1-12).o
  [ -f $o ] || g++ -x c++ -std=c++17 -O1 -w -DLGFX_SDL -I$L -I$SDL_INC -c $f -o $o
  OBJS="$OBJS $o"
done
g++ -std=c++17 -O1 -Wall -DLGFX_SDL -I$L -I$SDL_INC -I../../include \
    preview.cpp ../../src/ui_draw.cpp $OBJS -o preview -l:libSDL2-2.0.so.0 -lpthread
./preview
