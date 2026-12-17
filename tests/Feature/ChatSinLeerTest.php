<?php

/** Número de mensajes sin leer del «Chat Global» en el menú lateral: llega con el latido de presencia. */

use App\Models\ChatMensaje;
use App\Models\OrdenNota;
use App\Models\User;
use App\Support\Chat\ChatInterno;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->programador = e17Usuario('admin_programador');
    $this->vendedor = e17Usuario('vendedor');
    $this->tecnico = e17Usuario('tecnico');
});

function chatComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

function chatPendientes(User $u): int
{
    return chatComo($u)->postJson(route('panel.presencia.latido'), ['pestana' => 'pestana-chat-01', 'ruta' => '/panel'])->assertOk()->json('chat_sin_leer');
}

test('lo anterior no queda pendiente; después cuenta mensajes, avisos y notas de otros, y se borra al abrir', function () {
    ChatInterno::enviarGlobal($this->programador, 'De antes');
    $orden = e17Orden($this->programador);
    expect(chatPendientes($this->vendedor))->toBe(0)->and(chatPendientes($this->tecnico))->toBe(0)->and(chatPendientes($this->programador))->toBe(0);

    ChatInterno::enviarGlobal($this->programador, 'Hola');
    ChatInterno::enviarGlobal($this->programador, 'Cerramos a las 13', 'aviso');
    OrdenNota::create(['orden_id' => $orden->id, 'user_id' => $this->tecnico->id, 'texto' => 'Falta un tornillo', 'created_at' => now()]);

    // A cada uno, lo que escribieron los demás.
    expect(chatPendientes($this->vendedor))->toBe(3)->and(chatPendientes($this->tecnico))->toBe(2)->and(chatPendientes($this->programador))->toBe(1);

    chatComo($this->vendedor)->get(route('panel.chat'))->assertOk();
    expect(chatPendientes($this->vendedor))->toBe(0)->and(chatPendientes($this->tecnico))->toBe(2);
    ChatInterno::enviarGlobal($this->programador, 'Otro');
    expect(chatPendientes($this->vendedor))->toBe(1);
    // Con el chat abierto, la consulta periódica los da por leídos.
    chatComo($this->vendedor)->getJson(route('panel.chat.mensajes'))->assertOk();
    expect(chatPendientes($this->vendedor))->toBe(0);
});

test('no pisa las demás preferencias, aunque hayan cambiado después de cargar a la persona', function () {
    $viejo = $this->vendedor->fresh();
    $this->vendedor->forceFill(['preferencias' => ['modo' => 'simple']])->save();
    ChatInterno::enviarGlobal($this->programador, 'Hola');
    ChatInterno::marcarVisto($viejo);

    expect($this->vendedor->fresh()->preferencias)->toMatchArray(['modo' => 'simple', 'chat_visto' => ['produccion' => ['mensaje' => 1, 'nota' => 0]]]);
});

test('cada base lleva su cuenta, y si se rehace y los números retroceden se parte de cero', function () {
    $this->vendedor->forceFill(['preferencias' => ['chat_visto' => ['prueba' => ['mensaje' => 0, 'nota' => 0], 'produccion' => ['mensaje' => 900, 'nota' => 0]]]])->save();
    ChatInterno::enviarGlobal($this->programador, 'Hola');

    expect(chatPendientes($this->vendedor))->toBe(0)
        ->and($this->vendedor->fresh()->preferencias['chat_visto'])->toEqual(['prueba' => ['mensaje' => 0, 'nota' => 0], 'produccion' => ['mensaje' => ChatMensaje::max('id'), 'nota' => 0]]);
    ChatInterno::enviarGlobal($this->programador, 'Nuevo');
    expect(chatPendientes($this->vendedor))->toBe(1);
});

test('quien no ve órdenes no recibe el número', function () {
    $sinRol = User::factory()->create();
    ChatInterno::enviarGlobal($this->programador, 'Hola');
    expect(ChatInterno::sinLeer($sinRol))->toBe(0)->and($sinRol->fresh()->preferencias['chat_visto'] ?? null)->toBeNull();
});

test('en una base sin la tabla del chat, el latido sigue funcionando', function () {
    DB::getSchemaBuilder()->drop('chat_mensajes');
    (new ReflectionProperty(ChatInterno::class, 'cache'))->setValue(null, []);
    expect(chatPendientes($this->vendedor))->toBe(0);
    (new ReflectionProperty(ChatInterno::class, 'cache'))->setValue(null, []);
});
