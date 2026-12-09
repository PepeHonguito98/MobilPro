"""Clasifica las filas extraídas del PDF en importables / revisión. Uso: python -P clasificar.py filas_pdf.json salida_dir"""
import sys, json, re, csv, collections, os

filas = json.load(open(sys.argv[1], encoding='utf-8'))
out = sys.argv[2]
NOMBRE_CAT = {'glass': 'Hojas de glass', 'bateria': 'Baterías', 'subplaca': 'Subplacas', 'tapa': 'Tapas'}
MARCA_ID = {'SAMSUNG': 17, 'MOTOROLA': 9, 'XIAOMI': 21, 'REDMI': 16, 'POCO': 14, 'HUAWEI': 6,
            'LG': 8, 'TCL': 18, 'OPPO': 13, 'IPHONE': 2}  # IPHONE -> APPLE, como en los 489
COLORES = ['GRIS OSCURO', 'BLANCO', 'NEGRO', 'AZUL', 'ROSA', 'ROJO', 'VERDE', 'GRIS', 'AMARILLO',
           'DORADO', 'PLATEADO', 'GRAFITO', 'TITANIO', 'VIOLETA']
RE_PRECIO = re.compile(r'^\$(\d{1,3}(?:\.\d{3})*)$')
RE_CANT = re.compile(r'^(\d+)(?: \[(\d+)\])?$')

def precio(txt):
    m = RE_PRECIO.match(txt or '')
    return int(m.group(1).replace('.', '')) if m else None

def estado_ok(estado, n):
    return {'Sin stock': n == 0, 'Pocas unidades': 1 <= n <= 5, 'Disponible': n >= 6}.get(estado)

def color(modelo):
    for c in COLORES:
        if modelo.endswith(' ' + c):
            return None if c == 'NEGRO' else c.title()
    return None

claves = collections.Counter((f['categoria'], f['marca_seccion'], f['modelo'].upper()) for f in filas)
importables, revision, observaciones = [], [], []
for f in filas:
    c = f['celdas']
    prod = f"{f['marca_seccion']} {f['modelo']}"
    base = {'Producto': prod, 'Categoría': NOMBRE_CAT[f['categoria']], 'Página del PDF': f['pagina']}
    problemas = []
    p = precio(c.get('precio'))
    if not c.get('precio'):
        problemas.append(('Precio faltante', 'PRECIO vacío'))
    elif p is None:
        problemas.append(('Formato de precio inconsistente', f"PRECIO = {c.get('precio')} (coma en lugar de punto; el resto de la hoja usa punto de miles)"))
    m = RE_CANT.match(c.get('cantidad') or '')
    if not m:
        problemas.append(('Cantidad faltante', f"CANTIDAD vacía; STOCK = {c.get('stock')}"))
    else:
        n = int(m.group(1))
        ok = estado_ok(c.get('stock'), n)
        if ok is not True:
            problemas.append(('Estado de stock inconsistente', f"STOCK = {c.get('stock')} con CANTIDAD = {n}"))
    if p is not None and c.get('mercado') and precio(c.get('mercado')) != p:
        problemas.append(('Precio inconsistente', f"PRECIO = {c.get('precio')} distinto de MERCADO = {c.get('mercado')}"))
    if c.get('en_camino') and not re.fullmatch(r'\d+', c['en_camino']):
        problemas.append(('En camino ilegible', f"EN CAMINO = {c['en_camino']}"))
    if c.get('cantidad_min') and not re.fullmatch(r'\d+', c['cantidad_min']):
        problemas.append(('Cantidad mínima ilegible', f"Cantidad Min = {c['cantidad_min']}"))
    for r in re.findall(r'REVISAR:?[^|]*', f['codigo']):
        r = r.strip()
        if r != 'REVISAR: JM sin confirmar':  # esa marca refiere solo al precio de referencia de JM
            problemas.append(('Marcado para revisar en el PDF', r))
    if f['marca_seccion'] not in MARCA_ID:
        problemas.append(('Marca no identificada', f"sección = {f['marca_seccion']}"))
    if claves[(f['categoria'], f['marca_seccion'], f['modelo'].upper())] > 1:
        problemas.append(('Duplicado dentro del PDF', 'mismo nombre dos veces en la misma lista'))
    if problemas:
        for motivo, dato in problemas:
            revision.append({**base, 'Motivo de revisión': motivo, 'Dato faltante o inconsistente': dato})
        continue
    nota = m.group(2)
    if nota:
        observaciones.append({**base, 'Observación': f'CANTIDAD con nota [{nota}] (lista anterior sin cantidad cargada); se importa la cantidad actual {m.group(1)}'})
    importables.append({
        'categoria': f['categoria'], 'marca': f['marca_seccion'], 'marca_id': MARCA_ID[f['marca_seccion']],
        'modelo': f['modelo'], 'descripcion': f['codigo'] or None, 'precio_venta': p,
        'stock': int(m.group(1)), 'stock_minimo': int(c.get('cantidad_min') or 0), 'en_camino': int(c.get('en_camino') or 0),
        'color': color(f['modelo']), 'calidad': 'ORIGINAL' if re.search(r'\bORIGINAL\b', f['modelo']) else None,
        'pagina': f['pagina'],
    })

os.makedirs(out, exist_ok=True)
json.dump(importables, open(os.path.join(out, 'importables.json'), 'w', encoding='utf-8'), ensure_ascii=False, indent=1)
with open(os.path.join(out, 'revision.csv'), 'w', encoding='utf-8-sig', newline='') as fh:
    w = csv.DictWriter(fh, ['Producto', 'Categoría', 'Página del PDF', 'Motivo de revisión', 'Dato faltante o inconsistente'], delimiter=';')
    w.writeheader(); w.writerows(revision)
json.dump(observaciones, open(os.path.join(out, 'observaciones.json'), 'w', encoding='utf-8'), ensure_ascii=False, indent=1)
print('importables', len(importables), collections.Counter(x['categoria'] for x in importables))
print('revision filas', len(revision), 'productos', len({(r['Producto'], r['Categoría']) for r in revision}))
for r in revision: print(' ', r['Página del PDF'], r['Categoría'], '|', r['Producto'], '|', r['Motivo de revisión'], '|', r['Dato faltante o inconsistente'])
print('observaciones', len(observaciones))
print('colores', collections.Counter(x['color'] for x in importables), 'calidad', collections.Counter(x['calidad'] for x in importables))
print('stock_minimo', [(x['modelo'], x['stock_minimo']) for x in importables if x['stock_minimo']], 'en_camino', sum(x['en_camino'] for x in importables))
