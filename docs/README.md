# Documentación de MobilPro

| Documento | Qué cubre |
|---|---|
| [etapa-1-layout-admin.md](etapa-1-layout-admin.md) | Panel administrativo: sidebar, header y layout con TailAdmin + Inertia. |
| [etapa-2-login.md](etapa-2-login.md) | Login como página principal, con diseño TailAdmin en React, y sus tests. |
| [etapa-3-inventario.md](etapa-3-inventario.md) | Inventario: compatibilidades, proveedores, nombre dinámico, edición con regreso al listado y migración de los 489 artículos. |
| [etapa-4-catalogo-dispositivos.md](etapa-4-catalogo-dispositivos.md) | Catálogo de dispositivos: fuentes públicas, normalización, importación con trazabilidad y reversión. |
| [etapa-5-anio-lanzamiento.md](etapa-5-anio-lanzamiento.md) | Año de lanzamiento de cada dispositivo (Wikipedia), filtro "Año de lanzamiento desde" y auditoría. |
| [etapa-6-listado-modulos.md](etapa-6-listado-modulos.md) | Calendario de años, nombre de módulos desde el catálogo, columna "Modelos técnicos", columnas visibles y dispositivos usados siempre activos (regla reemplazada en la etapa 7). |
| [etapa-7-revision-compatibilidades.md](etapa-7-revision-compatibilidades.md) | Revisión de la propuesta de compatibilidades, regla de dispositivos activos (activo = usado por un módulo), "Ocultar modelos sin fecha" y orden por año. |
| [etapa-8-inventario-relacional.md](etapa-8-inventario-relacional.md) | Inventario relacional: marca y modelo principal desde el catálogo, alta confirmada de marcas y modelos, compatibles de varias marcas, búsqueda por cualquier compatible, Todos/Activos/Inactivos y migración de los modelos escritos (lote 6). |
| [etapa-9-dispositivos-responsive.md](etapa-9-dispositivos-responsive.md) | Dispositivos: vista compacta (punto de stock comercial, modelo y precio «A definir») y extendida (tabla técnica), configuración de tabla y vista por usuario, y la propuesta del inventario comercial de equipos (sin implementar). |
| [etapa-10-equipos-venta.md](etapa-10-equipos-venta.md) | Inventario comercial de equipos (equipos_venta): variantes, stock sin cargar ≠ 0, vista compacta/extendida, carga inicial desde la lista del propietario y prioridad de búsqueda del catálogo. |
| [etapa-11-clientes.md](etapa-11-clientes.md) | Clientes: ficha, varios contactos con acciones directas (llamar, WhatsApp…), datos de facturación opcionales y cuenta corriente como libro de movimientos (saldo calculado, reversiones, historial inmutable). |
| [etapa-12-ordenes-ventas.md](etapa-12-ordenes-ventas.md) | Órdenes de reparación (numeración segura, 12 estados con historial, cotizaciones por versión, repuestos con stock, control de calidad, entrega y comprobantes), ventas (punto de venta con descuento autorizado, pagos combinados, anulación y devolución parcial), movimientos de inventario y datos de demostración. |
| [etapa-13-interfaz-demo-simulador.md](etapa-13-interfaz-demo-simulador.md) | Formularios con secciones plegables, acceso al dispositivo (PIN, patrón y contraseña cifrados), panel de órdenes con cuatro indicadores y tipos de trabajo, base de demostración separada, modo simulación, logos y colores, y grupo Ajustes en el menú lateral. |
| [etapa-14-operacion-en-vivo.md](etapa-14-operacion-en-vivo.md) | Simulador con controles, escenarios y reinicio limpio; usuarios conectados (presencia real); centro de operaciones con eventos y alertas; menú reorganizado; inventario unificado con fotos ilustrativas de demo; filtros plegables; página de Análisis; roles; correcciones (IP de Vite, 404 en ids no numéricos, auditoría de credenciales). |
| [etapa-15-recepcion-rapida.md](etapa-15-recepcion-rapida.md) | Alta de órdenes rápida: tipo y modelo vinculados con variante 4G/5G y código técnico, precio fijo/aproximado/máximo, elementos recibidos y ¿enciende? obligatorios, tipos de trabajo agrupados, entrega según horarios del negocio, vista previa con número reservado, recepción múltiple, imagen para WhatsApp, clientes mayoristas y corrección del «No se pudo guardar» (token CSRF vencido). |
| [comandos.md](comandos.md) | Resumen de todos los comandos `php artisan` propios, con ejemplos. |

## Reglas que respeta todo el código

- **Los datos originales de los 489 artículos están protegidos.** Marca, modelo, descripción, precio, stock, mínimo, en camino y activo tienen una huella SHA-256 (`inventario:integridad`). Todo proceso masivo la compara antes y después y, si cambia, deshace todo.
- **Nada masivo se escribe sin simular antes.** Cada comando que escribe en la base tiene `--dry-run`.
- **No se inventan datos.** Lo dudoso se reporta y queda para revisión manual, en lugar de elegir una versión arbitrariamente.
- **Respaldo antes de escribir.** La importación del catálogo exige un `pg_dump` reciente y verificado.
- **Tests.** `php artisan test` corre sobre SQLite en memoria y nunca toca PostgreSQL.
