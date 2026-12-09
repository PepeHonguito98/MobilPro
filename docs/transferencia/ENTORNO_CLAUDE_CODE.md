# Entorno de Claude Code para MobilPro

Datos relevados el 2026-12-07. **[V]** marca lo verificado ese día; **[A]** marca los antecedentes que vienen de la memoria (`memoria/entorno-herramientas-claude.md`).

Respaldo de la configuración original [A]: `C:\Users\Usuario\Desktop\MobilPro-respaldos\claude-config-20261206\`.

## 1. Qué se transfiere y qué no

| Capa | Dónde vive | ¿Viaja por Git? |
|---|---|---|
| Código, migraciones, pruebas y `docs/` | Repositorio | Sí, pero solo lo commiteado. **Este paquete todavía no está commiteado.** |
| Configuración de Claude del proyecto (`.claude/`, `CLAUDE.md`, `AGENTS.md`, `.mcp.json`) | Raíz del repo | **No.** Están en `.gitignore` [V]. Hoy solo existe `.claude/launch.json`. |
| `graphify-out/` y `.serena/` | Raíz del repo | **No.** Están en `.git/info/exclude` [V]. Se regeneran. |
| Configuración local de Claude Code | `C:\Users\Usuario\.claude\settings.json` y `C:\Users\Usuario\.claude.json` | No |
| Memoria del proyecto | `C:\Users\Usuario\.claude\projects\c--Users-Usuario-Desktop-MobilPro\memory\` | No. Hay una copia en `docs/transferencia/memoria/`. |
| Transcripciones anteriores | El mismo directorio, archivos `*.jsonl` | No. Los extractos clave están en `docs/transferencia/fuentes/`. |
| Skills globales | `C:\Users\Usuario\.claude\skills\` | No |
| Plugins | `C:\Users\Usuario\.claude\plugins\` | No |
| Herramientas de línea de comandos (rtk, uv, graphify, serena, agent-browser) | PATH del sistema | No |
| Extensiones de VS Code | Perfil de VS Code | No |

**Si la nueva sesión corre en la misma PC y con el mismo usuario de Windows**, aunque sea con otra cuenta de Claude, todo lo local sigue presente [H: verificar con los comandos de la §3]. **Si corre en otra PC**, hay que reinstalar todo lo que la tabla marca con «No».

## 2. Herramientas

| Herramienta | Versión | Para qué sirve | Cómo verificarla | Cómo activarla | ¿Autenticación? | ¿Reinstalar en otra PC? | ¿Imprescindible? |
|---|---|---|---|---|---|---|---|
| **Claude Code** (extensión de VS Code) | `anthropic.claude-code` 2.1.337 [V]. La CLI `claude` no está en PATH [V]. | Agente | Lista de extensiones de VS Code | Ya instalada | Sí: cuenta de Claude | Sí | **Sí** |
| **RTK** | 1.3.0 [V] | Condensa la salida de los comandos Bash. Con `rtk bypass <cmd>` se obtiene la salida completa. | `rtk --version` | Hook `PreToolUse: rtk hook claude` en `settings.json` [V], más `~/.claude/RTK.md` referenciado desde `~/.claude/CLAUDE.md` [V] | No. La telemetría está apagada [A]. | Sí, con `winget` [A] | No, es para ahorrar tokens. No cubre PowerShell, Read ni Grep. |
| **Context Mode** | 2.2.7 [V] | Herramientas `ctx_execute`, `ctx_search` y `ctx_doctor`. Evita que la salida grande entre al contexto. | `/context-mode:ctx-doctor` | Plugin `context-mode@context-mode` habilitado [V], marketplace `mksglu/context-mode` [V] | No | Sí: `/plugin install` desde ese marketplace | Recomendado |
| **Caveman** | 5.1.0 [V] | Estilo de respuesta comprimido y skills genéricas | `type %APPDATA%\caveman\config.json` → `"defaultMode": "manual"` [V] | **Debe quedar desactivado.** Solo se activa si el usuario lo pide. | No | Opcional: marketplace `JuliusBrussee/caveman` | **No.** El plugin está habilitado pero inactivo. Sus skills (migration, safe-refactor…) pueden dispararse solas, así que no hay que seguirlas por encima de las reglas del proyecto. |
| **Graphify** | 0.9.127 (`uv tool`, paquete `graphifyy`) [V] | Grafo de código local en `graphify-out/` | `graphify --version` | Skill `~/.claude/skills/graphify`. Para regenerar el grafo: `$env:GRAPHIFY_BACKEND='none'; graphify update .` [A] | No, funciona sin conexión | Sí: `uv tool install graphifyy` [H: confirmar el nombre del paquete] | No. Sirve para tener una vista general. No ve las llamadas estáticas de PHP. |
| **Serena** | 2.1.0 (`uv tool`, `serena-agent`) [V] | MCP local con LSP (Intelephense para PHP, TypeScript): referencias exactas y ediciones simbólicas | `serena --version` o `uv tool list` | MCP `serena` del proyecto, configurado en `~/.claude.json` así: `serena.exe start-mcp-server --context claude-code --project …` [V]. Al empezar, llamar a `initial_instructions`. | No | Sí: `uv tool install serena-agent` y luego volver a registrar el MCP | Recomendado |
| **Agent Browser** | CLI 0.45.0 [V], con Chrome for Testing 158 [A] | Revisión visual y pruebas de interfaz | `agent-browser --version`, `agent-browser skills get core` | Skill stub `~/.claude/skills/agent-browser` | No | Sí: `npm i -g agent-browser`, después `agent-browser install` | **Sí para R11**, que necesita verificación visual |
| **Frontend Design** | skill local | Guía de diseño de interfaz | `~/.claude/skills/frontend-design/SKILL.md` | Skill | No | Sí, copiando la carpeta | Útil para R11 |
| **Anti UI Slop** | skill local, sin el MCP pago de UIZZE [A] | Control de calidad de interfaz | `~/.claude/skills/anti-ui-slop/SKILL.md` | Skill | No (la parte de UIZZE sí, pero no se usa) | Sí, copiando la carpeta | Opcional |
| **Find Skill** | skill local, adaptada para usar `python` [A] | Buscar skills | `~/.claude/skills/find-skill` | Skill | No | Sí, copiando la carpeta (es la versión adaptada) | No. **No instalar** lo que encuentre sin confirmación del usuario. |
| **pricing-strategy** | skill local (phuryn/pm-skills) | Estrategia de precios | carpeta en skills | Skill | No | Opcional | No |
| **MCP claude-artifacts y Claude Docs** | servicio de la cuenta | Publicar páginas y documentos | Aparecen en la lista de herramientas | Dependen de la cuenta de Claude | Sí: la cuenta | No se instalan | No. **No publicar** código ni datos del proyecto sin pedido. |
| **MCP claude-vscode** | integrado en la extensión | Diagnósticos del IDE | `getDiagnostics` | Automático | No | No | No |
| **GitHub CLI (`gh`)** | **no instalado** [V] | Pull requests | `gh --version` | — | Sí | Solo si el usuario lo autoriza | No |

Herramientas del proyecto [V]: PHP 8.5.13, Composer 2.11.3, Node 26.14.0, npm 11.21.3, PostgreSQL 18.7 y Git 2.56.1. El usuario de Git configurado es `PepeHonguito98`.

## 3. Verificación rápida en la nueva sesión

```powershell
git -C C:\Users\Usuario\Desktop\MobilPro status -sb
php -v; php artisan --version; node -v; psql --version
rtk --version; agent-browser --version; graphify --version; uv tool list
Get-Content $env:APPDATA\caveman\config.json         # debe decir "manual"
Get-ChildItem $HOME\.claude\skills
Get-ChildItem $HOME\.claude\plugins\cache
```

Dentro de Claude Code:

1. Ejecutar `/context-mode:ctx-doctor`.
2. Confirmar que existe la herramienta `mcp__serena__initial_instructions`.
3. Revisar la lista de skills disponibles.

## 4. Extensiones de VS Code relevantes [V]

- `anthropic.claude-code` 2.1.337
- `bmewburn.vscode-intelephense-client` 1.18.5
- `laravel.vscode-laravel` 2.0.1
- `bradlc.vscode-tailwindcss` 0.16.0
- `esbenp.prettier-vscode` 12.4.0
- `usernamehw.errorlens` 3.30.0
- `amiralizadeh9480.laravel-extra-intellisense` 0.7.4
- `onecentlin.laravel-blade` 1.38.0

El resto (temas, snippets, .NET, Python, Unity) no es relevante para MobilPro.

## 5. Ajustes prácticos

- **Abrir MobilPro para revisarlo sin escribir en la base** [A]: `SESSION_DRIVER=array CACHE_STORE=array`. Para el simulador, conectar a la demo con `DB_DATABASE=mobilpro_demo` y llamar a `ModoDemo::entrar()`. Las revisiones anteriores usaron un script `front.php` en el directorio temporal de la sesión, que **no se conserva**. Hay que recrearlo si hace falta, siguiendo `memoria/etapa-responsabilidades-plan.md`.
- **Agent Browser** solo con datos de prueba y sin enviar formularios comerciales sobre la real.
- **Al terminar una revisión visual**, borrar `public/hot`.
- **Forma de trabajo con las herramientas** [A]: Graphify para la vista general, Serena para las referencias exactas y Context Mode para la salida grande.
