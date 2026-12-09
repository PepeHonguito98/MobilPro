"""Prepara los logos oficiales de Mobil Xpress para MobilPro (P02).

Lee (sin modificar) la carpeta de archivos finales y escribe SVG recortados en la carpeta destino.
Uso: python -P preparar_marca.py <carpeta_archivos_finales> <destino>
"""
import json
import re
import sys
from pathlib import Path

from PIL import Image

origen = Path(sys.argv[1])
destino = Path(sys.argv[2])
svg_dir = origen / 'Svg (editables)'
png_dir = origen / 'Png (sin fondo)'

# forma: (prefijo svg, prefijo png, {variante: número svg}, png color, png círculo azul)
FORMAS = {
    'principal': ('Principal', 'Logo-Principal', {'color': 1, 'negro': 2, 'circulo-negro': 3, 'circulo-azul': 4}),
    'horizontal-1': ('Horizontal1', 'Horizontal-1', {'color': 1, 'negro': 3, 'circulo-negro': 4, 'circulo-azul': 5}),
    'horizontal-2': ('Horizontal2', 'Horizontal-2', {'color': 2, 'negro': 1, 'circulo-negro': 3, 'circulo-azul': 4}),
    'vertical': ('Vertical', 'Vertical', {'color': 1, 'negro': 3, 'circulo-negro': 4, 'circulo-azul': 5}),
    'iso': ('Iso', 'Iso', {'color': 3, 'negro': 5, 'circulo-negro': 4, 'circulo-azul': 1}),
}
PROHIBIDO = re.compile(r'<script|on[a-z]+\s*=|href|<foreignObject|<image|url\(', re.I)


def bbox_alpha(ruta):
    im = Image.open(ruta).convert('RGBA')
    return im.size, im.getchannel('A').point(lambda a: 255 if a > 8 else 0).getbbox()


def bbox_sin_circulo(ruta, fondo):
    """Contenido dentro del círculo: píxeles opacos que se alejan del color del círculo."""
    im = Image.open(ruta).convert('RGBA')
    px = im.load()
    w, h = im.size
    mascara = Image.new('L', im.size, 0)
    m = mascara.load()
    for y in range(h):
        for x in range(w):
            r, g, b, a = px[x, y]
            if a > 200 and abs(r - fondo[0]) + abs(g - fondo[1]) + abs(b - fondo[2]) > 90:
                m[x, y] = 255
    return im.size, mascara.getbbox()


def caja(vb_w, vb_h, size, bb):
    sx, sy = vb_w / size[0], vb_h / size[1]
    x0, y0, x1, y1 = bb[0] * sx, bb[1] * sy, bb[2] * sx, bb[3] * sy
    margen = max(x1 - x0, y1 - y0) * 0.03
    return [round(x0 - margen, 2), round(y0 - margen, 2), round(x1 - x0 + 2 * margen, 2), round(y1 - y0 + 2 * margen, 2)]


def leer_svg(nombre):
    texto = (svg_dir / nombre).read_text(encoding='utf-8')
    if PROHIBIDO.search(texto):
        raise SystemExit(f'Contenido no permitido en {nombre}')
    vb = [float(v) for v in re.search(r'viewBox="([^"]+)"', texto).group(1).split()]
    return texto, vb


def con_viewbox(texto, vb):
    return re.sub(r'viewBox="[^"]+"', 'viewBox="' + ' '.join(f'{v:g}' for v in vb) + '"', texto, count=1)


destino.mkdir(parents=True, exist_ok=True)
manifiesto = {}
for forma, (svg_pre, png_pre, nums) in FORMAS.items():
    salida = {}
    # Color y negro (fondo transparente): recorte por la transparencia del PNG color.
    size, bb = bbox_alpha(png_dir / f'{png_pre} (1).png')
    for variante in ('color', 'negro'):
        texto, vb = leer_svg(f'{svg_pre} ({nums[variante]}).svg')
        nueva = caja(vb[2], vb[3], size, bb)
        salida[variante] = (con_viewbox(texto, nueva), nueva)
    # Círculos: se conservan enteros.
    for variante in ('circulo-azul', 'circulo-negro'):
        texto, vb = leer_svg(f'{svg_pre} ({nums[variante]}).svg')
        salida[variante] = (texto, vb)
    # Derivadas: sin el círculo, recortadas al contenido (PNG 3 = círculo azul #0c0a60).
    size, bb = bbox_sin_circulo(png_dir / f'{png_pre} (3).png', (12, 10, 96))
    for variante, base in (('color-oscuro', 'circulo-azul'), ('blanco', 'circulo-negro')):
        texto, vb = leer_svg(f'{svg_pre} ({nums[base]}).svg')
        sin, n = re.subn(r'<circle[^>]*/>', '', texto)
        if n != 1:
            raise SystemExit(f'{forma}/{base}: se esperaba un círculo, hay {n}')
        nueva = caja(vb[2], vb[3], size, bb)
        salida[variante] = (con_viewbox(sin, nueva), nueva)
    manifiesto[forma] = {}
    for variante, (texto, vb) in salida.items():
        (destino / f'{forma}-{variante}.svg').write_text(texto, encoding='utf-8')
        manifiesto[forma][variante] = {'proporcion': round(vb[2] / vb[3], 4)}
print(json.dumps(manifiesto, indent=1))
