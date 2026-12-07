<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * orden_pagos.token: de 40 a 100 caracteres. El token de un envío puede llevar prefijo
 * («recepcion:» + reserva de 40) y sufijo de pago combinado («:1», «:2»…), y no entraba.
 * Solo cambia la longitud: el índice único y los registros existentes quedan igual.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orden_pagos', function (Blueprint $t) {
            $t->string('token', 100)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Volver a 40 solo si ningún token lo supera (no se recortan datos).
        if (DB::table('orden_pagos')->whereRaw('length(token) > 40')->exists()) {
            throw new RuntimeException('Hay tokens de más de 40 caracteres en orden_pagos: no se reduce la columna para no perder datos.');
        }
        Schema::table('orden_pagos', function (Blueprint $t) {
            $t->string('token', 40)->nullable()->change();
        });
    }
};
