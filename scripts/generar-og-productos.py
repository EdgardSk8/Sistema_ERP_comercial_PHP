# -*- coding: utf-8 -*-
"""Genera las imágenes OG (1:1, fondo blanco) de productos y promociones.

- Producto sin promoción: su foto centrada sobre un lienzo blanco de 1200x1200.
- Producto con promoción: la imagen de la promoción, también en 1200x1200.

Escribe además el manifiesto `website-supabase/assets/data/og-productos.json`, que la
Cloudflare Function usa para decirle a WhatsApp/Facebook qué imagen mostrar.

Uso:  python scripts/generar-og-productos.py
"""
from __future__ import annotations

import json
import urllib.request
from datetime import date, datetime
from pathlib import Path

from PIL import Image, ImageChops

RAIZ = Path(__file__).resolve().parent.parent
SITIO = RAIZ / "website-supabase"
SALIDA = SITIO / "imagenes" / "og"
MANIFIESTO = SITIO / "assets" / "data" / "og-productos.json"

SUPABASE_URL = "https://tnzuicefxwowpbjtjdnx.supabase.co"
SUPABASE_KEY = "sb_publishable_JzRHC4by1DK9QzUKiFWbwQ_CIqS8z7q"

LIENZO = 1200
MARGEN_PRODUCTO = 80
CALIDAD = 84


def rpc(nombre: str):
    peticion = urllib.request.Request(
        f"{SUPABASE_URL}/rest/v1/rpc/{nombre}",
        data=b"{}",
        headers={
            "apikey": SUPABASE_KEY,
            "Authorization": f"Bearer {SUPABASE_KEY}",
            "Content-Type": "application/json",
            "Accept": "application/json",
        },
        method="POST",
    )

    with urllib.request.urlopen(peticion, timeout=30) as respuesta:
        return json.loads(respuesta.read().decode("utf-8"))


def nombre_archivo(ruta: str) -> str:
    return str(ruta or "").split("/")[-1]


def tallo(ruta: str) -> str:
    return Path(nombre_archivo(ruta)).stem


def buscar_imagen(nombre: str) -> Path | None:
    if not nombre:
        return None

    original = SITIO / "imagenes" / "productosvariaciones" / nombre
    if original.exists():
        return original

    grande = original.with_name(f"{original.stem}-960{original.suffix}")
    return grande if grande.exists() else None


def recortar_fondo(foto: Image.Image) -> Image.Image:
    """Quita el marco blanco de la foto para que el producto ocupe más espacio."""
    fondo = Image.new("RGB", foto.size, (255, 255, 255))
    caja = ImageChops.difference(foto, fondo).getbbox()

    return foto.crop(caja) if caja and caja[2] > caja[0] and caja[3] > caja[1] else foto


def producto_oga(imagen: Path, destino: Path) -> None:
    with Image.open(imagen) as foto:
        foto = recortar_fondo(foto.convert("RGB"))
        lado = LIENZO - MARGEN_PRODUCTO * 2
        foto.thumbnail((lado, lado), Image.LANCZOS)

        lienzo = Image.new("RGB", (LIENZO, LIENZO), "white")
        lienzo.paste(foto, ((LIENZO - foto.width) // 2, (LIENZO - foto.height) // 2))
        lienzo.save(destino, "JPEG", quality=CALIDAD, optimize=True, progressive=True)


def promo_oga(imagen: Path, destino: Path) -> None:
    with Image.open(imagen) as arte:
        arte = arte.convert("RGB")
        lienzo = Image.new("RGB", (LIENZO, LIENZO), "white")

        escala = min(LIENZO / arte.width, LIENZO / arte.height)
        ancho = max(1, round(arte.width * escala))
        alto = max(1, round(arte.height * escala))
        arte = arte.resize((ancho, alto), Image.LANCZOS)

        lienzo.paste(arte, ((LIENZO - ancho) // 2, (LIENZO - alto) // 2))
        lienzo.save(destino, "JPEG", quality=CALIDAD, optimize=True, progressive=True)


def promocion_activa(promocion: dict, hoy: date) -> bool:
    try:
        inicio = datetime.strptime(str(promocion.get("fecha_inicio"))[:10], "%Y-%m-%d").date()
        fin = datetime.strptime(str(promocion.get("fecha_fin"))[:10], "%Y-%m-%d").date()
    except (TypeError, ValueError):
        return True

    return inicio <= hoy <= fin


def main() -> None:
    SALIDA.mkdir(parents=True, exist_ok=True)

    productos = rpc("web_productos")
    promociones = rpc("web_promociones")
    hoy = date.today()

    manifest = {"generado": datetime.now().isoformat(timespec="seconds"), "imagenes": {}, "promos": {}}

    generadas = 0
    omitidas = 0

    # 1) Una versión OG por cada foto de producto (portada y cada color).
    fotos = {}
    for producto in productos:
        for ruta in [producto.get("imagen")] + [color.get("imagen") for color in producto.get("colores") or []]:
            if ruta:
                fotos.setdefault(tallo(ruta), ruta)

    for clave, ruta in sorted(fotos.items()):
        origen = buscar_imagen(nombre_archivo(ruta))
        if not origen:
            print(f"  ! falta la foto {ruta}")
            omitidas += 1
            continue

        destino = SALIDA / f"{clave}.jpg"
        producto_oga(origen, destino)
        manifest["imagenes"][clave] = f"/imagenes/og/{destino.name}"
        generadas += 1

    # 2) Una versión OG por promoción activa con imagen.
    for promocion in promociones:
        imagen = promocion.get("imagen")
        if not imagen or not promocion_activa(promocion, hoy):
            continue

        origen = SITIO / "imagenes" / "promociones" / nombre_archivo(imagen)
        if not origen.exists():
            print(f"  ! falta la promo {imagen}")
            omitidas += 1
            continue

        destino = SALIDA / f"promo-{int(promocion['id_producto'])}.jpg"
        promo_oga(origen, destino)
        manifest["promos"][str(int(promocion["id_producto"]))] = f"/imagenes/og/{destino.name}"
        generadas += 1

    MANIFIESTO.parent.mkdir(parents=True, exist_ok=True)
    MANIFIESTO.write_text(json.dumps(manifest, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")

    peso = sum(archivo.stat().st_size for archivo in SALIDA.glob("*.jpg")) / 1024

    print(f"imágenes OG: {generadas} · omitidas: {omitidas} · {peso:.0f} KB en total")
    print(f"manifiesto: {MANIFIESTO.relative_to(RAIZ)}")


if __name__ == "__main__":
    main()
