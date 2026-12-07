# Etapa 2 — Login con diseño TailAdmin (React + Inertia)

## Qué hace

- `/` lleva al login si no hay sesión y al panel si la hay.
- El login es una página React con el mismo estilo que el panel. Reemplaza la vista Blade anterior, que se borró: `resources/views/auth/login.blade.php`.

## Archivos

| Archivo | Función |
|---|---|
| `app/Http/Controllers/Auth/LoginController.php` | `index()` muestra `Login/Login`. `store()` valida, inicia sesión y redirige a `/panel`. Si falla, vuelve con `flash.error`. |
| `app/Http/Middleware/HandleInertiaRequests.php` | Comparte con todas las páginas los mensajes `flash.success` y `flash.error` de la sesión. |
| `resources/js/pages/Login/Login.tsx` | Formulario con `useForm` de Inertia: email, contraseña, "Recordarme", errores por campo y mensajes flash. |
| `tests/Feature/LoginPageTest.php` | Muestra la página, valida campos y redirige al panel. |
| `tests/Feature/LoginUserTest.php` | Credenciales correctas e incorrectas y redirección a `route('panel')`. |

## Recorrido de un inicio de sesión

```
Login.tsx  post(route('login.store'))
   → LoginController::store()   valida email y contraseña
       ├─ OK    → redirect('/panel')
       └─ error → back()->with('error', '…')   → Login.tsx muestra flash.error
```

## Tests

`php artisan test` necesita las extensiones `pdo_sqlite` y `sqlite3` habilitadas en `php.ini`. Ya están habilitadas, y hay un respaldo del `php.ini` original.
