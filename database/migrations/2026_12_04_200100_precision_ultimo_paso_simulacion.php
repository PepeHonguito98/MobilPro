<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 14: el simulador guarda la hora de su último paso con milisegundos.
 *
 * A velocidad x4 los pasos van cada 1,25 s y el servidor exige un mínimo de 0,75 s
 * entre uno y otro (así dos pestañas no duplican pasos). Con la hora redondeada al
 * segundo ese control fallaba. La tabla solo se usa en la base demo; en la real está
 * vacía, así que el cambio no toca datos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('simulacion_estado', function (Blueprint $table) {
            $table->timestamp('ultimo_paso_at', 3)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('simulacion_estado', function (Blueprint $table) {
            $table->timestamp('ultimo_paso_at')->nullable()->change();
        });
    }
};
