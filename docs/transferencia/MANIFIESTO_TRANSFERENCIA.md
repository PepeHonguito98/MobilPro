# Manifiesto de transferencia

Paquete preparado el 2026-12-07 en la rama `fix/vite-lan-access`, sobre el commit `9c1b25a`.

Para prepararlo **no** se modificó código funcional, no se ejecutaron migraciones y no se hizo commit ni push.

## Archivos

| Archivo | Contenido |
|---|---|
| `MANIFIESTO_TRANSFERENCIA.md` | Este índice: qué falta y qué configurar afuera |
| `CONTEXTO_GENERAL.md` | Identidad, stack, arquitectura, bases real y demo, módulos y estado, historia, decisiones técnicas, sistema de simulación y comandos |
| `ENTORNO_CLAUDE_CODE.md` | Herramientas con versión, uso, verificación, activación, autenticación, si hay que reinstalarlas y si son imprescindibles. Incluye qué viaja por Git y qué no. |
| `SKILLS_NECESARIAS.md` | Skills útiles para R11/R12, cómo recuperarlas y por qué no se incluyeron copias |
| `PLAN_CIERRE_R11_R12.md` | Fuente del alcance, estado real, trabajo pendiente, archivos, dependencias, pruebas y criterios de cierre de R11 y de R12 |
| `INSTRUCCIONES_NUEVA_SESION.md` | Prompt de inicio para copiar y pegar, orden de lectura, reglas y primeras acciones |
| `fuentes/01-brief-auditoria-simulador.md` | Pedido original del «simulador integral». Es la vara de R12. |
| `fuentes/02-informe-auditoria-y-plan-R0-R11.md` | Auditoría inicial más el plan aprobado (sección H, con la definición de R11). Describe el estado **anterior** a R0. |
| `fuentes/03-prompt-bloque1-con-lista-R0-R12.md` | Prompt del usuario donde aparece «R12: auditoría final» |
| `fuentes/04-prompt-bloque4-R9-R10.md` | Modelo del formato de pedido e informe que espera el usuario |
| `memoria/*.md` (20 archivos) | Copia de la memoria de Claude del proyecto al 2026-12-07: decisiones por etapa, trampas y procedimientos |

Los archivos de `fuentes/` son extractos textuales de la transcripción `f4252be5-fc34-404c-8c89-5eff6823dc16.jsonl`, guardada en `C:\Users\Usuario\.claude\projects\c--Users-Usuario-Desktop-MobilPro\`. Solo se les quitaron las etiquetas de texto pegado.

## Lo que necesita configuración externa (no viaja en el paquete)

- **`.env`**: credenciales de PostgreSQL y `APP_KEY`. Si es otra PC, el usuario lo copia por un canal privado. **No está en el paquete ni debe estar.**
- **Bases** `mobilpro` y `mobilpro_demo` (y las copias `_r0` y `_copia`): solo existen en el PostgreSQL local. Para otra PC hay que restaurarlas desde `C:\Users\Usuario\Desktop\MobilPro-respaldos\`, con autorización.
- **Herramientas locales:** RTK, uv con Graphify y Serena, agent-browser, los plugins Context Mode y Caveman, y las skills de `~/.claude/skills`. Ver `ENTORNO_CLAUDE_CODE.md`.
- **MCP Serena:** se registra por proyecto en `~/.claude.json`.
- **Cuenta de Claude:** la autenticación de la extensión.
- **GitHub:** `gh` no está instalado. Para hacer push hace falta la autenticación del usuario.
- **Este paquete no está commiteado.** Para que llegue a otra PC por Git, el usuario tiene que autorizar el commit. Si no, hay que copiarlo a mano.

## Lo que no se pudo recuperar o verificar

- **No hay una definición formal de R12.** Solo existe el nombre «auditoría final». Su alcance en el plan es una interpretación [H].
- **No hay definición de las pestañas de R11** más allá de la lista del plan y la §12 del brief. El diseño concreto queda a cargo de la nueva sesión.
- **Estado de `origin`:** no se comprobó si `9c1b25a` está subido (no se hizo `fetch`).
- **Suite completa:** no se volvió a correr en esta sesión. El último resultado conocido es 626/626, del 2026-12-07.
- **Revisión visual de R9–R10:** nunca se hizo.
- **Scripts auxiliares** (`front.php` de la revisión visual, `huella_real.php` de las huellas md5): estaban en directorios temporales de sesión y **no se conservan**. Hay que recrearlos. La lógica está descrita en `memoria/etapa-responsabilidades-plan.md` y `memoria/modo-oscuro-sesiones-decisiones.md`.
- **Herramientas sin versión verificable:** la CLI de Claude Code no está en PATH (se verificó la extensión, 2.1.337). La versión de Chrome for Testing es la que dice la memoria.

## Notas de privacidad

- Se revisó el paquete: no contiene contraseñas, tokens, `APP_KEY` ni el email del usuario.
- `memoria/` contiene nombres de pila de personas del local y decisiones internas. **Si el repositorio es público, revisarla antes de commitearla**, o mantener `docs/transferencia/memoria/` fuera del commit.
