<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * K1: «Avisarle cuando haya nuevo ingreso». Un cliente queda anotado para que le avisen cuando entre algo: cualquier
 * mercadería o equipo (general), un artículo del inventario o un modelo de equipo. Cuando entra, pasa a «llegó» y el local
 * le avisa por WhatsApp; al marcarlo avisado se cierra.
 *
 * Tabla nueva, sin datos: no cambia nada de lo existente. Las cuentas (quién lo anotó o avisó) viven en la base real: sin
 * clave foránea.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('avisos_ingreso')) {
            return;
        }
        Schema::create('avisos_ingreso', function (Blueprint $t) {
            $t->id();
            $t->foreignId('cliente_id')->constrained('clientes')->cascadeOnDelete();
            $t->string('tipo', 10); // general | articulo | equipo
            $t->foreignId('articulo_inventario_id')->nullable()->constrained('articulos_inventario')->nullOnDelete();
            $t->foreignId('dispositivo_id')->nullable()->constrained('dispositivos')->nullOnDelete();
            $t->string('nota', 300)->nullable();
            $t->string('estado', 12)->default('esperando')->index(); // esperando | llego | avisado | cancelado
            $t->timestamp('llego_at')->nullable();
            $t->string('llego_detalle', 300)->nullable();
            $t->timestamp('avisado_at')->nullable();
            $t->unsignedBigInteger('avisado_por')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('avisos_ingreso');
    }
};
