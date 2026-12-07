<?php

/**
 * Etapa 16A: roles y permisos reales.
 *
 * Valores fijos en el código (no en .env ni en la base) a propósito: nadie puede
 * cambiarlos desde la aplicación. El catálogo de capacidades y la matriz de roles viven
 * en App\Support\Permisos\Permisos.
 */
return [

    /*
     * Superadministradores protegidos ("Admin programador" principal), por id de
     * usuario. Para serlo hace falta estar en esta lista Y tener el rol
     * admin_programador en usuario_roles. No se les puede quitar el rol, desactivar ni
     * cerrar la sesión desde la aplicación. El id 1 es la cuenta de Pablo Alejandro
     * Mansilla Ferro (verificada el 05/12/2026 por id, nombre y email).
     */
    'superadministradores' => [1],

    /*
     * Solo para los tests: rol que se supone cuando un usuario no tiene rol asignado.
     * En la aplicación es siempre null (sin rol = sin permisos). tests/Pest.php lo
     * pone en admin_programador para que los tests de etapas anteriores sigan probando
     * la funcionalidad; los tests de permisos lo vuelven a null.
     */
    'rol_implicito' => null,

];
