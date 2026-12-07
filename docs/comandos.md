# Comandos propios (`php artisan …`)

Todos están en `app/Console/Commands/`. Laravel los registra solo, y se los ve con `php artisan list inventario` o `php artisan list catalogo`.

## Inventario

| Comando | Escribe en la base | Qué hace |
|---|---|---|
| `inventario:integridad [--guardar]` | No | Compara la huella SHA-256 de los datos originales de los artículos con la guardada. Con `--guardar` actualiza la referencia. |
| `inventario:proponer-compatibilidades` | No | Genera `migracion/propuesta-compatibilidades.csv` para revisar. |
| `inventario:revisar-compatibilidades [archivo]` | No | Revisa la propuesta contra el catálogo y genera `propuesta-compatibilidades-revisada.csv`, pendientes, proveedores, adicionales e informe. Ver [etapa-7-revision-compatibilidades.md](etapa-7-revision-compatibilidades.md). |
| `inventario:aplicar-compatibilidades [--dry-run]` | Sí | Aplica las filas `auto` del CSV: compatibilidades, marco, color y calidad. Con el archivo revisado usa sus `dispositivo_ids` y no crea dispositivos. |

## Catálogo de dispositivos

| Comando | Escribe en la base | Qué hace |
|---|---|---|
| `catalogo:descargar [--ca-bundle=RUTA]` | No | Descarga Google Play y Wikipedia a `catalogo-dispositivos/original/`. PHP no tiene certificados raíz propios, así que usa los de Git para Windows. Nunca desactiva la verificación SSL. |
| `catalogo:normalizar` | No | Verifica los SHA-256 de los originales y genera los CSV del catálogo. |
| `catalogo:comparar-inventario` | No | Compara los 489 artículos con el catálogo y separa seguras, probables y no encontradas. |
| `catalogo:importar --dry-run` | No | Simulación completa, con reportes en `catalogo-dispositivos/simulacion/`. |
| `catalogo:importar --confirmar --respaldo=RUTA` | Sí | Importación real. Ver [etapa-4-catalogo-dispositivos.md](etapa-4-catalogo-dispositivos.md). |
| `catalogo:revertir N [--dry-run] [--confirmar --respaldo=RUTA]` | Sí, sin `--dry-run` | Deshace el lote N. |
| `catalogo:descargar-anios [--ca-bundle=RUTA]` | No | Descarga de Wikipedia las fichas de teléfonos con su fecha de lanzamiento (unos 10 minutos, con pausas por los límites de la API). |
| `catalogo:anios --dry-run` | No | Calcula el año de cada dispositivo y deja reportes en `catalogo-dispositivos/anios/`. |
| `catalogo:anios --confirmar --respaldo=RUTA` | Sí (solo columnas de año) | Guarda los años, con auditoría antes y después. Ver [etapa-5-anio-lanzamiento.md](etapa-5-anio-lanzamiento.md). |
| `inventario:migrar-compatibilidades --dry-run` | No | Simula la migración de los modelos escritos en los artículos a relaciones con el catálogo, con reportes en `migracion/etapa8/simulacion/`. Ver [etapa-8-inventario-relacional.md](etapa-8-inventario-relacional.md). |
| `inventario:migrar-compatibilidades --confirmar --respaldo=RUTA` | Sí | Aplica la migración en un lote trazable (marca_id, modelo principal, compatibles, dispositivos nuevos aprobados). |
| `inventario:revertir-compatibilidades LOTE [--confirmar]` | Sí, con `--confirmar` | Deshace un lote: quita sus relaciones, restaura atributos y borra lo que creó si nadie lo usa. |
| `equipos:importar --dry-run` | No | Simula la carga inicial de equipos para la venta desde `equipos/lista-propietario.csv`, con reportes en `equipos/carga-inicial/simulacion/`. Ver [etapa-10-equipos-venta.md](etapa-10-equipos-venta.md). |
| `equipos:importar --confirmar --respaldo=RUTA` | Sí | Carga los equipos con el stock sin cargar. No crea modelos ni marcas, unifica los repetidos y marca a revisar lo incompleto. |
| `inventario:sincronizar-activos [--dry-run]` | Sí, sin `--dry-run` (solo `activo`) | Deja activos solo los dispositivos usados por algún módulo y desactiva el resto. Ver [etapa-7-revision-compatibilidades.md](etapa-7-revision-compatibilidades.md). |
| `db:seed --class=ClientesYOrdenesDemoSeeder` | No (se niega) | Desde la etapa 13 no escribe en la base real ni en producción. La demo se carga con `demo:preparar` + `demo:cargar`. Ver [etapa-13-interfaz-demo-simulador.md](etapa-13-interfaz-demo-simulador.md). |
| `demo:retirar --dry-run` | No | Muestra qué datos de demostración se borrarían. |
| `demo:retirar --confirmar` | Sí | Borra solo lo registrado en `datos_demo`; conserva lo que tenga movimientos. |
| `demo:preparar [--reiniciar]` | Solo la base demo (`mobilpro_demo`) | Crea la base de demostración si falta, la migra y copia de la real **solo** datos de referencia (catálogo, inventario con su stock, equipos, proveedores, tipos de trabajo). La real solo se lee. Ver [etapa-13-interfaz-demo-simulador.md](etapa-13-interfaz-demo-simulador.md). |
| `demo:cargar` | Solo la base demo | Carga 100 clientes, 20 órdenes y 20 ventas de demostración. Idempotente; bloqueado en producción. |
| `demo:fotos [--forzar] [--ca-bundle=RUTA]` | No (solo archivos) | Baja las fotos ilustrativas de la demo desde Wikimedia Commons (miniaturas de 480 px) a `storage/app/private/demo-fotos`, que no va a Git. La lista con autor y licencia está en `database/data/etapa-14/fotos-demo.json`. Si PHP no tiene certificados raíz configurados, usa los de Git for Windows o los de `--ca-bundle`. Ver [etapa-14-operacion-en-vivo.md](etapa-14-operacion-en-vivo.md). |
| `demo:verificar` | No | Compara conteos entre la base real y la demo (la real no debe cambiar). |
| `demo:eliminar --confirmar` | Borra la base demo entera | Desactiva la simulación de todos los usuarios y elimina `mobilpro_demo`. La base real no se toca. |

## Respaldo de PostgreSQL (PowerShell)

```powershell
$env:PGPASSWORD = (Select-String -Path .env -Pattern '^DB_PASSWORD=(.*)$').Matches[0].Groups[1].Value
& "C:\Program Files\PostgreSQL\18\bin\pg_dump.exe" -h 127.0.0.1 -U postgres -d mobilpro -Fc `
  -f "C:\Users\Usuario\Desktop\MobilPro-respaldos\mobilpro-AAAAMMDD-HHMM.dump"
Remove-Item Env:PGPASSWORD

# Verificar que se puede leer (no restaura nada):
& "C:\Program Files\PostgreSQL\18\bin\pg_restore.exe" --list "C:\Users\Usuario\Desktop\MobilPro-respaldos\mobilpro-AAAAMMDD-HHMM.dump"
```

## Tests

```
php artisan test                          # todo (SQLite en memoria, no toca PostgreSQL)
php artisan test --filter=Catalogo        # solo el catálogo
php artisan test --filter=ArticuloInventario
```

> En la suite hay 2 tests viejos que fallan, ambos en `Budgets/DashboardTest` y anteriores a este trabajo. Piden la ruta `/dashboard/dashboard`, que nunca existió: la ruta real es `/dashboard`.
