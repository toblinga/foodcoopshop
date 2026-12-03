#!/usr/bin/env bash
#
# Kopiert die Vektor-Zeichnungen der Startseiten-Bloecke (config/home-block-drawings/*.svg)
# neben die hochgeladenen Block-Bilder (webroot/files/images/blocks).
# templates/Pages/home.php zeigt dann statt des PNG/JPG die gleichnamige SVG (Linien in Textfarbe).
#
# Die Dateinamen enthalten die Block-ID (z. B. 7-block.svg gehoert zu Block 7). Kopiert wird nur,
# wenn es fuer diese ID bereits ein Block-Bild gibt.
#
# Aufruf aus dem Hauptordner der Installation:
#   bash devtools/install-home-block-drawings.sh            Vorschau, aendert nichts
#   bash devtools/install-home-block-drawings.sh --apply    SVGs kopieren
#   bash devtools/install-home-block-drawings.sh --remove   SVGs wieder entfernen (zurueck zu den Bildern)
#
# Danach: bin/cake cache clear_all

set -euo pipefail

SRC_DIR="config/home-block-drawings"
DST_DIR="webroot/files/images/blocks"
MODE="${1:-}"

if [ ! -d "$SRC_DIR" ] || [ ! -d "$DST_DIR" ]; then
    echo "Bitte im Hauptordner der FoodCoopShop-Installation aufrufen ($SRC_DIR und $DST_DIR muessen existieren)." >&2
    exit 1
fi

case "$MODE" in
    ""|--apply|--remove) ;;
    *) echo "Unbekannte Option: $MODE (erlaubt: --apply, --remove)" >&2; exit 1 ;;
esac

[ -z "$MODE" ] && echo "VORSCHAU - es wird nichts geaendert (mit --apply ausfuehren)"

count=0
for svg in "$SRC_DIR"/*-block.svg; do
    name="$(basename "$svg")"
    base="${name%.svg}"
    target="$DST_DIR/$name"

    if [ "$MODE" = "--remove" ]; then
        if [ -f "$target" ]; then
            rm -f "$target"
            echo "entfernt:   $target"
            count=$((count + 1))
        fi
        continue
    fi

    image="$(ls "$DST_DIR/$base".png "$DST_DIR/$base".jpg "$DST_DIR/$base".jpeg "$DST_DIR/$base".webp 2>/dev/null | head -n 1 || true)"
    if [ -z "$image" ]; then
        echo "uebersprungen: $name (kein Block-Bild $base.* vorhanden)"
        continue
    fi

    if [ -f "$target" ] && cmp -s "$svg" "$target"; then
        echo "unveraendert: $target"
        continue
    fi

    if [ "$MODE" = "--apply" ]; then
        cp "$svg" "$target"
        chmod 644 "$target"
        echo "kopiert:    $target  (zu $(basename "$image"))"
    else
        echo "wuerde kopieren: $name  (zu $(basename "$image"))"
    fi
    count=$((count + 1))
done

echo "Fertig: $count Datei(en)."
[ -n "$MODE" ] && echo "Jetzt noch: bin/cake cache clear_all"
exit 0
