# Skills para cerrar R11 y R12

Ubicación: `C:\Users\Usuario\.claude\skills\` [V, 2026-12-07]. Hay seis carpetas de skills más `synced/`, que pesa 12 MB y la gestiona la cuenta, no se copia.

| Skill | Utilidad para R11/R12 | Dependencias | Instalación o recuperación | Prioridad |
|---|---|---|---|---|
| `agent-browser` | **Verificación visual de R11** y pruebas de interfaz de R12: navegar el Centro sobre la demo, hacer capturas y recorrer las pestañas. Es un stub: el contenido real se obtiene con `agent-browser skills get core`. | CLI `agent-browser` 0.45.0 con su Chrome for Testing | `npm i -g agent-browser`, después `agent-browser install`. El stub se recupera desde la propia CLI. | **Alta** |
| `frontend-design` | Reorganizar el Centro en pestañas **sin romper** la estética TailAdmin existente. Seguir el sistema visual actual, no inventar uno nuevo. | Ninguna | Copiar la carpeta desde la PC original (24 KB) o reinstalarla desde su origen. | Media |
| `anti-ui-slop` | Revisión final de la interfaz: estados vacíos, carga y error en cada pestaña | Funciona sin el MCP pago de UIZZE | Copiar la carpeta (59 KB) | Baja |
| `graphify` | Orientarse en el código: ¿quién usa `Centro.tsx`? ¿Qué servicios toca cada sección? | `graphify` 0.9.127 (`uv`), Python 3.13 | `uv tool install graphifyy`, copiar la carpeta de la skill y regenerar `graphify-out/` | Media |
| `find-skill` | Ninguna. Solo sirve si falta algo. **No instalar** nada de lo que encuentre sin confirmación. | `python` (copia adaptada) | Copiar la carpeta adaptada (409 KB) | Baja |
| `pricing-strategy` | Ninguna | — | — | No hace falta |

## Skills de plugins

- **Context Mode** (`context-mode:ctx-doctor` y otras): plugin 2.2.7. Recomendado para no saturar el contexto con salidas de pruebas o rutas.
- **Caveman** (`caveman:*`): plugin 5.1.0, **inactivo por decisión del usuario**. Sus skills de flujo (`migration`, `safe-refactor`, `surgical-patch`, `verify-and-stop`…) pueden aparecer como disponibles: no deben reemplazar las reglas del proyecto. `caveman` (el estilo de respuesta) no se activa.

## Skills incluidas en Claude Code (no hace falta instalarlas)

- `code-review`: para revisar el diff de R11 antes de cerrar.
- `security-review`: para revisar R12 en la parte de aislamiento.
- `run`: para levantar la app.
- `simplify`.

## MCP necesario

- **Serena** (proyecto): referencias exactas en PHP y TypeScript. Ver `ENTORNO_CLAUDE_CODE.md`.

## Por qué no hay carpeta de skills portables

No se copiaron skills de terceros dentro del repo, por dos motivos:

1. El repositorio está en GitHub y redistribuir skills de terceros puede chocar con sus licencias.
2. En la misma PC siguen instaladas.

Si la nueva sesión corre en otra PC, hay que copiar a mano `C:\Users\Usuario\.claude\skills\{agent-browser,frontend-design,anti-ui-slop,graphify,find-skill}` en la carpeta equivalente. Ninguna de esas carpetas contiene secretos [H: se revisaron solo los nombres y tamaños; leerlas antes de copiarlas a otro lugar].
