# Respaldo y verificación de la base real antes de migrar

Procedimiento para ejecutar **antes** de aplicar la migración de la etapa 0 en `mobilpro`.
Lo corre el propietario en PowerShell (las credenciales las lee su propio terminal; el
asistente no las ve). Sigue el método ya documentado en [../comandos.md](../comandos.md).

Migración a aplicar: `2026_12_23_100000_etapa0_consolidacion_contable.php` (solo agrega dos
columnas nulas y una tabla; no toca datos).

## 1. Respaldo

```powershell
cd C:\Users\Usuario\Desktop\MobilPro
$pg      = 'C:\Program Files\PostgreSQL\18\bin'
$carpeta = 'C:\Users\Usuario\Desktop\MobilPro-respaldos'
$ahora   = Get-Date -Format 'yyyyMMdd-HHmm'
$dump    = "$carpeta\mobilpro-$ahora-antes-etapa0.dump"

$env:PGPASSWORD = (Select-String -Path .env -Pattern '^DB_PASSWORD=(.*)$').Matches[0].Groups[1].Value
& "$pg\pg_dump.exe" -h 127.0.0.1 -U postgres -d mobilpro -Fc -f $dump
if ($LASTEXITCODE -ne 0) { throw 'pg_dump falló: no seguir' }
```

## 2. SHA256 y copia

```powershell
$hash = (Get-FileHash $dump -Algorithm SHA256).Hash
"$hash  $(Split-Path $dump -Leaf)" | Set-Content "$dump.sha256" -Encoding ascii
"{0}  {1:N0} bytes" -f $hash, (Get-Item $dump).Length

# Copia en otro disco o carpeta y comprobación de que es idéntica:
Copy-Item $dump, "$dump.sha256" -Destination '<OTRA_CARPETA_O_DISCO>'
(Get-FileHash '<OTRA_CARPETA_O_DISCO>\mobilpro-...-antes-etapa0.dump' -Algorithm SHA256).Hash -eq $hash   # tiene que dar True
```

## 3. El archivo se puede leer

```powershell
& "$pg\pg_restore.exe" --list $dump | Measure-Object -Line     # cantidad de entradas; no tiene que dar error
```

## 4. Restauración de prueba (la real no se toca)

```powershell
& "$pg\createdb.exe" -h 127.0.0.1 -U postgres mobilpro_verif_etapa0
& "$pg\pg_restore.exe" -h 127.0.0.1 -U postgres -d mobilpro_verif_etapa0 --no-owner $dump
```

Comparar la real con la restaurada (conteos y sumas de las tablas que importan). Con la
aplicación sin uso, tienen que coincidir línea por línea:

```powershell
$q = @"
select 'asientos', count(*), coalesce(sum(total),0) from asientos
union all select 'asiento_lineas', count(*), coalesce(sum(debe),0) from asiento_lineas
union all select 'caja_movimientos', count(*), coalesce(sum(importe),0) from caja_movimientos
union all select 'ventas', count(*), coalesce(sum(total),0) from ventas
union all select 'orden_entregas', count(*), coalesce(sum(importe_final),0) from orden_entregas
union all select 'cliente_movimientos', count(*), coalesce(sum(importe),0) from cliente_movimientos
union all select 'ordenes_reparacion', count(*), 0 from ordenes_reparacion
union all select 'clientes', count(*), 0 from clientes
union all select 'users', count(*), 0 from users
union all select 'articulos_inventario', count(*), coalesce(sum(stock),0) from articulos_inventario
union all select 'migrations', count(*), 0 from migrations
order by 1
"@
foreach ($b in 'mobilpro','mobilpro_verif_etapa0') {
  & "$pg\psql.exe" -h 127.0.0.1 -U postgres -d $b -t -A -F '|' -c $q | Set-Content "$carpeta\conteo-$b-$ahora.txt"
}
Compare-Object (Get-Content "$carpeta\conteo-mobilpro-$ahora.txt") (Get-Content "$carpeta\conteo-mobilpro_verif_etapa0-$ahora.txt")   # sin salida = iguales
```

## 5. Ensayo de la migración sobre la copia restaurada

Primero comprobar que los comandos apuntan a la copia y no a la real (si no dice
`mobilpro_verif_etapa0`, **no seguir**):

```powershell
$env:DB_DATABASE = 'mobilpro_verif_etapa0'
php artisan tinker --execute 'echo DB::connection()->getDatabaseName();'

php artisan migrate --path=database/migrations/2026_12_23_100000_etapa0_consolidacion_contable.php --pretend
php artisan migrate --path=database/migrations/2026_12_23_100000_etapa0_consolidacion_contable.php --force
php artisan contabilidad:verificar
Remove-Item Env:DB_DATABASE
```

Resultado esperado: 28 asientos que cuadran, controles de caja y proveedores en «Coinciden»
y la única diferencia sin explicar de la conciliación de cuenta corriente (ya conocida).
**Siempre con `--path`**: hay migraciones del simulador pendientes en la real a propósito.

## 6. Migración de la real (solo con autorización expresa)

1. Confirmar que los pasos 1 a 5 salieron bien y avisar al asistente con el SHA256.
2. Sin usuarios trabajando: `php artisan down`.
3. `php artisan migrate:status` y revisar que solo falta esta migración de contabilidad (las del simulador siguen pendientes a propósito).
4. `php artisan migrate --path=database/migrations/2026_12_23_100000_etapa0_consolidacion_contable.php --force`
5. `php artisan contabilidad:verificar` y repetir la consulta del paso 4 contra `mobilpro`: los conteos tienen que ser iguales a los de antes (la migración no cambia filas).
6. `php artisan up`.

## 7. Si algo sale mal

- La migración es aditiva: `php artisan migrate:rollback --path=...` la deshace (el `down()` borra las dos columnas y la tabla, todas vacías).
- Restaurar el respaldo sobre `mobilpro` borra datos: **solo con autorización expresa** y después de verificar el SHA256.
- `mobilpro_verif_etapa0` se conserva hasta el cierre de la etapa. Borrarla necesita autorización.
