"""Extrae filas de producto del PDF por posición de columnas. Uso: python -P pdf_extraer.py pdf salida.json"""
import sys, json, re, pdfplumber

PAGINAS = {  # página -> categoría (según el título de la hoja impreso en la página)
    1: 'glass', 2: 'glass', 3: 'bateria', 4: 'bateria',
    18: 'subplaca', 19: 'subplaca', 20: 'subplaca', 21: 'tapa', 22: 'tapa',
}
TITULOS = {'glass': 'LISTA DE GLASS', 'bateria': 'LISTA BATERIAS', 'subplaca': 'LISTA DE PLACAS DE CARGA', 'tapa': 'LISTA DE TAPAS'}

def columnas(ws):
    """Centros de columna a partir de la fila de cabecera (top ~68-73)."""
    cab = sorted([w for w in ws if 66 <= w['top'] <= 75], key=lambda w: w['x0'])
    def busca(txt, desde=0):
        for w in cab:
            if w['text'] == txt and w['x0'] >= desde:
                return w
        return None
    col = {}
    m = busca('MARCA'); col['nombre_x1'] = busca('PRECIO')['x0'] - 5
    pares = [('precio', 'PRECIO', None), ('stock', 'STOCK', None), ('cantidad', 'CANTIDAD', None),
             ('en_camino', 'CAMINO', None), ('coste_usdt', '$USDT', None), ('ars', '$ARS', None),
             ('mercado', 'MERCADO', None), ('ganancia', 'GANANCIA', None), ('cantidad_min', 'Min', None)]
    centros = {}
    for clave, txt, _ in pares:
        w = busca(txt)
        if w is None:
            continue
        if clave == 'en_camino':
            en = busca('EN'); centros[clave] = (en['x0'] + w['x1']) / 2
        elif clave == 'coste_usdt':
            co = busca('COSTE'); centros[clave] = (co['x0'] + w['x1']) / 2
        elif clave == 'cantidad_min':
            ca = busca('Cantidad'); centros[clave] = (ca['x0'] + w['x1']) / 2
        elif clave == 'ars':
            # "$ARS + IMP" o "$ARS"
            fin = busca('IMP') or w; centros[clave] = (w['x0'] + fin['x1']) / 2
        else:
            centros[clave] = (w['x0'] + w['x1']) / 2
    # referencias: todo lo que está entre Cantidad Min y CÓDIGO
    cod = busca('CÓDIGO')
    col['codigo_x0'] = cod['x0'] - 16
    refs = [w for w in cab if w['text'] in ('REFERENCIA', 'REF.')]
    for i, w in enumerate(refs):
        centros[f'ref{i}'] = w['x0'] + 20
    col['centros'] = centros
    return col

def fila_vacia(ps):
    return not ps

def main():
    pdf = pdfplumber.open(sys.argv[1])
    filas = []
    marca_cat = {}
    for pn, cat in PAGINAS.items():
        p = pdf.pages[pn - 1]
        texto = p.extract_text() or ''
        assert TITULOS[cat] in texto.splitlines()[0], (pn, texto.splitlines()[0])
        ws = p.extract_words(keep_blank_chars=False, use_text_flow=False)
        col = columnas(ws)
        cuerpo = [w for w in ws if w['top'] > 76]
        # agrupar por renglón
        ren = []
        for w in sorted(cuerpo, key=lambda w: (w['top'], w['x0'])):
            if ren and abs(ren[-1][0] - w['top']) <= 1.5:
                ren[-1][1].append(w)
            else:
                ren.append([w['top'], [w]])
        marca = marca_cat.get(cat)
        for top, palabras in ren:
            nombre = [w for w in palabras if w['x1'] <= col['nombre_x1']]
            resto = [w for w in palabras if w['x1'] > col['nombre_x1']]
            if not nombre:
                # encabezado de marca: palabra(s) centradas, sin nombre de producto
                txt = ' '.join(w['text'] for w in palabras)
                if all(not w['text'].startswith('$') for w in palabras) and len(palabras) <= 2:
                    marca = txt.strip(); marca_cat[cat] = marca
                    continue
            celdas = {}
            codigo = []
            for w in resto:
                if w['x0'] >= col['codigo_x0']:
                    codigo.append(w['text']); continue
                cx = (w['x0'] + w['x1']) / 2
                clave = min(col['centros'], key=lambda k: abs(col['centros'][k] - cx))
                celdas.setdefault(clave, []).append(w['text'])
            # CÓDIGO: tomar también la última palabra visible y su x1 para detectar recorte
            cod_ws = [w for w in resto if w['x0'] >= col['codigo_x0']]
            recortado = bool(cod_ws) and max(w['x1'] for w in cod_ws) > p.width - 33
            filas.append({
                'pagina': pn, 'categoria': cat, 'marca_seccion': marca,
                'modelo': ' '.join(w['text'] for w in nombre).strip(),
                'celdas': {k: ' '.join(v) for k, v in celdas.items()},
                'codigo': ' '.join(codigo), 'codigo_recortado': recortado,
                'top': round(top, 1),
            })
    json.dump(filas, open(sys.argv[2], 'w', encoding='utf-8'), ensure_ascii=False, indent=1)
    print('filas', len(filas))

main()
