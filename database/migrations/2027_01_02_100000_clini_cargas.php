<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Clini, etapa 1: cargas de stock que la IA lee de un texto o un PDF y una persona revisa y confirma. Aditiva: solo
 * crea tablas.
 *
 * Los usuarios van sin FK: en la demo viven en la base real. Los artículos también: un borrador no impide borrarlos.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Cada llamada a la IA, haya servido o no: es lo que se paga.
        Schema::create('clini_usos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('modelo', 120);
            $table->unsignedInteger('tokens_entrada')->default(0);
            $table->unsignedInteger('tokens_salida')->default(0);
            $table->decimal('costo_usd', 12, 6)->default(0)->comment('Estimado con los precios de config/clini.php');
            $table->boolean('resultado_ok');
            $table->timestamp('created_at')->index();
        });

        Schema::create('clini_cargas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('estado', 12)->default('borrador')->index(); // borrador | confirmada | descartada | revertida
            $table->text('texto')->nullable();
            $table->string('archivo_ruta')->nullable();
            $table->string('archivo_nombre')->nullable();
            $table->string('proveedor_leido', 120)->nullable();
            $table->string('comprobante_leido', 60)->nullable();
            $table->string('aviso', 500)->nullable();
            $table->string('destino', 10)->nullable(); // compra | ingreso
            $table->unsignedBigInteger('proveedor_id')->nullable();
            $table->unsignedBigInteger('compra_id')->nullable()->comment('proveedor_movimientos (sin FK)');
            $table->unsignedBigInteger('confirmada_por')->nullable();
            $table->timestamp('confirmada_at')->nullable();
            $table->unsignedBigInteger('revertida_por')->nullable();
            $table->timestamp('revertida_at')->nullable();
            $table->string('motivo_reversion', 500)->nullable();
            $table->timestamps();
        });

        // Última tabla que crea la migración: es la que mira App\Support\Esquema\Clini.
        Schema::create('clini_renglones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('carga_id')->constrained('clini_cargas')->cascadeOnDelete();
            $table->unsignedSmallInteger('orden')->default(0);
            $table->json('leido')->nullable()->comment('Lo que devolvió la IA; null si el renglón se agregó a mano');
            $table->string('coincidencia', 12)->default('nuevo'); // encontrado | dudoso | nuevo
            $table->json('candidatos')->nullable();
            $table->unsignedBigInteger('articulo_inventario_id')->nullable()->index();
            $table->unsignedInteger('cantidad')->nullable();
            $table->decimal('costo', 14, 2)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clini_renglones');
        Schema::dropIfExists('clini_cargas');
        Schema::dropIfExists('clini_usos');
    }
};
