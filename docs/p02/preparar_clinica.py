"""Logos de La Clínica del Celular a partir de la imagen de referencia (fondo azul, sin modificarla).
Uso: python -P preparar_clinica.py <imagen.jpeg> <destino>"""
import sys, json
from pathlib import Path
from PIL import Image

src = Image.open(sys.argv[1]).convert('RGB'); dst = Path(sys.argv[2]); dst.mkdir(parents=True, exist_ok=True)
px = src.load(); w, h = src.size
# Fondo: promedio del borde.
borde = [px[x, y] for x in range(0, w, 7) for y in (2, h - 3)] + [px[x, y] for y in range(0, h, 7) for x in (2, w - 3)]
fondo = tuple(round(sum(c[i] for c in borde) / len(borde)) for i in range(3))
naranjas = [px[x, y] for y in range(0, h, 2) for x in range(0, w, 2) if px[x, y][0] > 200 and px[x, y][1] < 120 and px[x, y][2] < 50]
naranja = tuple(round(sum(c[i] for c in naranjas) / len(naranjas)) for i in range(3))
blanco = (255, 255, 255)

def alfa(c):
    # Cuánto se aparta del fondo (0 = fondo, 1 = tinta plena), por el canal más alejado.
    d = max(abs(c[i] - fondo[i]) / max(1, abs(t - fondo[i])) for i, t in ((0, 255), (1, 255), (2, 255)))
    return max(0.0, min(1.0, (d - 0.08) / 0.55))

cols = []
for x in range(w):
    cols.append(any(alfa(px[x, y]) > 0.5 for y in range(0, h, 2)))
xs = [x for x, v in enumerate(cols) if v]
filas = [y for y in range(h) if any(alfa(px[x, y]) > 0.5 for x in range(0, w, 2))]
x0, x1, y0, y1 = xs[0], xs[-1], filas[0], filas[-1]
# Separación entre el isotipo y el texto: la columna vacía más larga dentro del logo.
huecos, ini = [], None
for x in range(x0, x1 + 1):
    if not cols[x] and ini is None: ini = x
    if cols[x] and ini is not None: huecos.append((x - ini, ini, x)); ini = None
_, hx0, hx1 = max(huecos)

def recorte(xa, xb, tinta_texto, texto_desde):
    m = round((y1 - y0) * 0.06)
    out = Image.new('RGBA', (xb - xa + 2 * m, y1 - y0 + 2 * m), (0, 0, 0, 0)); o = out.load()
    for y in range(y0, y1 + 1):
        for x in range(xa, xb + 1):
            c = px[x, y]; a = alfa(c)
            if a <= 0: continue
            es_naranja = c[0] > c[2] + 60
            tinta = naranja if es_naranja else (tinta_texto if x >= texto_desde else blanco)
            o[x - xa + m, y - y0 + m] = (*tinta, round(a * 255))
    return out

hexa = lambda c: '#%02x%02x%02x' % c
texto_oscuro = fondo
piezas = {
    'horizontal-claro': recorte(x0, x1, texto_oscuro, hx1),   # texto azul: para fondo claro y comprobantes
    'horizontal-oscuro': recorte(x0, x1, blanco, hx1),        # texto blanco: para fondo oscuro (como la referencia)
    'iso': recorte(x0, hx0, blanco, w),                       # solo el símbolo naranja
}
for nombre, im in piezas.items():
    im.save(dst / f'{nombre}.png', optimize=True)
print(json.dumps({'fondo': hexa(fondo), 'naranja': hexa(naranja), 'logo': [x0, y0, x1, y1], 'separacion': [hx0, hx1],
                  'tamanos': {k: v.size for k, v in piezas.items()}}))
