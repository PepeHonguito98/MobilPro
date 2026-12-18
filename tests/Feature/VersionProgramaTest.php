<?php

/** La versión del programa (config/version.php) llega a todas las páginas del panel para el menú del usuario. */
test('el panel comparte la versión del programa', function () {
    $this->sinRolImplicito();
    config(['version.numero' => '0.1.7', 'version.etapa' => 'beta']);

    $this->actingAs(e17Usuario('vendedor'))->get(route('panel'))->assertOk()
        ->assertInertia(fn ($p) => $p->where('version', ['numero' => '0.1.7', 'etapa' => 'beta']));
});
