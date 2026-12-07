<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Etapa 16A: los tests de etapas anteriores prueban funcionalidad, no permisos:
        // un usuario sin rol se trata como admin_programador (solo en los tests; en la
        // aplicación config('permisos.rol_implicito') es null). Los tests de permisos
        // llaman a sinRolImplicito() para trabajar con la denegación real.
        config(['permisos.rol_implicito' => 'admin_programador']);
    }

    protected function sinRolImplicito(): static
    {
        config(['permisos.rol_implicito' => null]);

        return $this;
    }
}
