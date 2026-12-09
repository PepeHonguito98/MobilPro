# Instrucciones para la nueva sesión

## 1. Antes de abrir Claude Code (lo hace el usuario)

1. Abrir VS Code en `C:\Users\Usuario\Desktop\MobilPro`.
2. Comprobar que la rama es `fix/vite-lan-access`.
3. **Si es otra PC:**
   - Copiar la carpeta del proyecto completa, incluida `docs/transferencia/`, porque no está commiteada.
   - Instalar las herramientas de `ENTORNO_CLAUDE_CODE.md`.
   - Copiar `.env` por un canal privado. **Nunca por Git.**
4. Confirmar que PostgreSQL está corriendo y que existen las bases `mobilpro` y `mobilpro_demo`.

## 2. Prompt de inicio (copiar y pegar)

```text
MOBILPRO — CONTINUIDAD: CIERRE DE R11 Y R12 DEL SIMULADOR

MobilPro es un proyecto EXISTENTE (Laravel 13 + React/Inertia + PostgreSQL) en
C:\Users\Usuario\Desktop\MobilPro. No es un proyecto nuevo: no lo reinicies ni lo
reestructures.

Pasos obligatorios, en este orden:

1. Leé todos los documentos de docs/transferencia/ en este orden:
   MANIFIESTO_TRANSFERENCIA.md, CONTEXTO_GENERAL.md, ENTORNO_CLAUDE_CODE.md,
   SKILLS_NECESARIAS.md, PLAN_CIERRE_R11_R12.md. Después leé fuentes/ (01 a 04) y,
   de memoria/, por lo menos bloque1 a bloque4, r0-motor-decisiones,
   etapa-responsabilidades-plan y plan-estabilizacion-github.
2. Inspeccioná el estado real del repositorio. No asumas que lo documentado sigue igual.
3. Verificá la rama (debe ser fix/vite-lan-access) y el último commit (9c1b25a o
   posterior). Ejecutá git status y explicá cualquier diferencia.
4. Revisá las herramientas y skills disponibles (Context Mode, Serena, agent-browser,
   RTK, Graphify). Caveman debe seguir desactivado.
5. Identificá dependencias faltantes. No instales nada sin mi autorización.
6. Leé la documentación original de R11/R12: docs/transferencia/fuentes/ y la sección
   R11 del plan (fuentes/02, sección H).
7. Presentame un diagnóstico breve: estado real, diferencias con lo documentado,
   herramientas faltantes y riesgos.
8. Comenzá con la primera tarea pendiente de R11 (PLAN_CIERRE_R11_R12.md, «Trabajo
   pendiente», punto 1).
9. Continuá hasta cerrar R11 según sus criterios verificables. Entregá el informe y
   PEDIME AUTORIZACIÓN antes de empezar R12.
10. Con mi autorización, ejecutá R12 hasta cumplir sus criterios de cierre.

REGLAS DE SEGURIDAD
- No modificar .env. No modificar APP_KEY. No exponer credenciales, tokens ni secretos.
- No eliminar respaldos. No borrar archivos sin autorización.
- No alterar información comercial histórica.
- No copiar datos ficticios de la demo a producción.
- No modificar la base real (mobilpro) sin un backup verificado y mi autorización expresa.
- No ejecutar migraciones sobre producción sin autorización. Las migraciones
  2026_12_12 y 2026_12_13 del simulador quedan pendientes en la real A PROPÓSITO.
- Mantener aislado el entorno de simulación: todo en mobilpro_demo.
- No modificar las pruebas heredadas de CashTrackr sin mi autorización expresa.

FORMA DE TRABAJO
- Trabajar en etapas pequeñas. Pedir autorización antes de pasar a la etapa siguiente
  cuando corresponda.
- Usar PowerShell cuando sea apropiado (Windows).
- No inventar resultados de pruebas. No declarar nada terminado sin evidencia.
- Extender los servicios existentes del simulador en lugar de reescribirlos.
  Informes y espectador: solo lectura (leer(), nunca actual()).
- Toda tabla de configuración nueva va a ReinicioDemo::CONSERVAR. Toda FK a
  ordenes_reparacion se limpia en RetirarDemoCommand.
- Build: $env:RAYON_NUM_THREADS=1; npm run build. Borrar public/hot después de la
  revisión visual.

GITHUB
- No hacer commits ni pushes sin mi autorización expresa. No usar git push --force.
- No eliminar archivos accidentales sin autorización (hay uno sin seguimiento con el
  nombre "ersUsuarioDesktopMobilPro…": dejarlo).
- No cambiar de rama sin verificar el estado. No sobrescribir main.
- Conservar la rama fix/vite-lan-access como punto de continuidad.

El plan de estabilización (etapas 2 a 6) NO está autorizado: no lo empieces.
```

## 3. Orden de lectura (resumen)

1. `MANIFIESTO_TRANSFERENCIA.md`: qué hay en el paquete y qué falta.
2. `CONTEXTO_GENERAL.md`: proyecto, arquitectura, bases e historia.
3. `ENTORNO_CLAUDE_CODE.md` y `SKILLS_NECESARIAS.md`: herramientas.
4. `PLAN_CIERRE_R11_R12.md`: el trabajo a hacer.
5. `fuentes/`: definiciones originales, textuales.
6. `memoria/`: decisiones detalladas por etapa (copia de la memoria del 2026-12-07).

## 4. Primeras acciones concretas de la nueva sesión

```powershell
git status -sb; git log --oneline -5
php artisan migrate:status | Select-String Pending
php artisan migrate:status --database=demo | Select-String Pending
php artisan route:list --path=simulacion
php artisan test --filter="EtapaR0Motor|Bloque1Simulador|Bloque2Personal|Bloque3Negocio|Bloque4Informes"
```

Después:

1. Leer `resources/js/pages/Simulacion/Centro.tsx` y armar la matriz «ruta → control de la interfaz».
2. Proponer en el diagnóstico la decisión de URL que describe el punto 1 del plan.

## 5. Reglas de autorización resumidas

| Acción | ¿Requiere autorización? |
|---|---|
| Decisiones técnicas ordinarias dentro de R11 | No. Se documentan en el informe. |
| Pasar de R11 a R12 | **Sí** |
| Corregir dentro de R12 las brechas que encuentre la auditoría | **Sí** |
| Cualquier migración, cambio en la real, commit, push, borrado o instalación | **Sí** |
| P1, P2 y las etapas 2–6 del plan de estabilización | **Sí**, cada una por separado |
