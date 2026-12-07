<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 12 — Órdenes de reparación. Solo tablas nuevas.
 *
 * La orden pertenece a un cliente (clientes) y, si el modelo está en el catálogo, a un
 * dispositivo (dispositivos). Los datos de la UNIDAD recibida (color, IMEI, serie…) viven
 * en la orden. cliente_snapshot y equipo_snapshot guardan cómo eran los datos al recibir
 * el equipo, para los comprobantes históricos (la relación real sigue siendo el id).
 *
 * No se relaciona con equipos_venta (equipos comerciales en stock).
 * Los pagos y cargos van a cliente_movimientos (origen = la orden); los repuestos
 * usados, a inventario_movimientos (origen = orden_repuestos).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ordenes_reparacion', function (Blueprint $table) {
            $table->id();
            $table->string('numero', 20)->unique(); // OR-2026-000001 (numeradores)
            $table->foreignId('cliente_id')->constrained('clientes')->restrictOnDelete();
            $table->foreignId('dispositivo_id')->nullable()->constrained('dispositivos')->restrictOnDelete();
            // Modelo que no está en el catálogo: texto libre + pedido de incorporación (el catálogo no se toca).
            $table->string('equipo_no_catalogado', 150)->nullable();
            $table->string('solicitud_catalogo', 12)->nullable(); // pendiente | resuelta

            // Unidad física recibida.
            $table->string('tipo_dispositivo', 20)->default('celular');
            $table->string('color', 60)->nullable();
            $table->string('imei1', 20)->nullable();
            $table->string('imei2', 20)->nullable();
            $table->string('serie', 60)->nullable();
            $table->string('identificacion_adicional', 100)->nullable();
            $table->string('estado_encendido', 20)->default('no_probado');
            $table->text('observaciones_identificacion')->nullable();
            // Acceso al equipo: nunca se guardan contraseñas, PIN ni patrones.
            $table->string('desbloqueo', 30)->default('no_informado');

            // Recepción.
            $table->dateTime('fecha_ingreso');
            $table->foreignId('recibido_por')->constrained('users')->restrictOnDelete();
            $table->text('falla_declarada'); // lo que dice el cliente (no se modifica)
            $table->string('falla_desde', 100)->nullable();
            $table->text('antecedentes')->nullable(); // golpes, humedad, reparaciones anteriores
            $table->text('estado_general')->nullable();
            $table->text('observaciones_recepcion')->nullable();
            $table->date('fecha_estimada')->nullable();
            $table->string('medio_comunicacion', 20)->nullable();
            $table->json('danos')->nullable(); // daños físicos marcados al ingreso
            $table->text('danos_observaciones')->nullable();
            $table->text('checklist_observaciones')->nullable();
            // Autorización previa (ej.: "si cuesta menos de $X, reparar sin consultar").
            $table->decimal('autorizacion_previa_importe', 14, 2)->nullable();
            $table->string('autorizacion_previa_detalle', 255)->nullable();

            // Estado y responsables.
            $table->string('estado', 30)->index();
            $table->foreignId('tecnico_id')->nullable()->constrained('users')->restrictOnDelete();

            // Reparación.
            $table->text('reparacion_trabajo')->nullable();
            $table->dateTime('reparacion_inicio')->nullable();
            $table->dateTime('reparacion_fin')->nullable();
            $table->unsignedInteger('reparacion_minutos')->nullable();
            $table->text('reparacion_observaciones')->nullable();
            $table->foreignId('reparacion_tecnico_id')->nullable()->constrained('users')->restrictOnDelete();

            // Fotografía de los datos al recibir (comprobantes históricos).
            $table->json('cliente_snapshot');
            $table->json('equipo_snapshot');
            $table->timestamps();

            $table->index('fecha_ingreso');
            $table->index('cliente_id');
            $table->index('imei1');
            $table->index('imei2');
            $table->index('serie');
        });

        Schema::create('orden_estados_historial', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orden_id')->constrained('ordenes_reparacion')->cascadeOnDelete();
            $table->string('estado_anterior', 30)->nullable();
            $table->string('estado_nuevo', 30);
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->text('observacion')->nullable();
            $table->boolean('excepcion')->default(false); // salto administrativo justificado
            $table->timestamps();
        });

        Schema::create('orden_checklist', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orden_id')->constrained('ordenes_reparacion')->cascadeOnDelete();
            $table->string('item', 40);
            $table->string('resultado', 15); // funciona | falla | no_probado | no_aplica
            $table->string('observacion', 255)->nullable();
            $table->unique(['orden_id', 'item']);
        });

        Schema::create('orden_accesorios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orden_id')->constrained('ordenes_reparacion')->cascadeOnDelete();
            $table->string('nombre', 80);
            $table->unsignedSmallInteger('cantidad')->default(1);
            $table->string('observacion', 255)->nullable();
        });

        // Cada actualización del diagnóstico es una versión nueva (la última es la vigente).
        Schema::create('orden_diagnosticos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orden_id')->constrained('ordenes_reparacion')->cascadeOnDelete();
            $table->text('diagnostico');
            $table->text('falla_encontrada')->nullable();
            $table->text('causa_probable')->nullable();
            $table->text('mediciones')->nullable();
            $table->text('procedimiento')->nullable();
            $table->text('repuestos_necesarios')->nullable();
            $table->text('observaciones')->nullable();
            $table->foreignId('tecnico_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('orden_cotizaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orden_id')->constrained('ordenes_reparacion')->cascadeOnDelete();
            $table->unsignedSmallInteger('version');
            $table->foreignId('reemplaza_id')->nullable()->constrained('orden_cotizaciones'); // NO ACTION: se controla al final (borrado en cascada de la orden)
            $table->string('estado', 20); // borrador | enviada | pendiente | aprobada | rechazada | reemplazada
            $table->date('fecha');
            $table->date('vencimiento')->nullable();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete(); // quién cotizó
            $table->text('observaciones')->nullable();
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->decimal('descuento', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);
            $table->decimal('sena', 14, 2)->default(0); // seña solicitada
            // Cargo en la cuenta corriente al aprobarse (uno solo por cotización).
            $table->foreignId('cargo_movimiento_id')->nullable()->unique()->constrained('cliente_movimientos')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['orden_id', 'version']);
        });

        Schema::create('orden_cotizacion_detalles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cotizacion_id')->constrained('orden_cotizaciones')->cascadeOnDelete();
            $table->string('tipo', 20); // mano_obra | repuesto | insumo | servicio | otro
            $table->string('descripcion', 200);
            $table->decimal('cantidad', 10, 2);
            $table->decimal('precio_unitario', 14, 2);
            $table->decimal('subtotal', 14, 2);
        });

        Schema::create('orden_autorizaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cotizacion_id')->unique()->constrained('orden_cotizaciones')->cascadeOnDelete();
            $table->string('decision', 10); // aprobada | rechazada
            $table->dateTime('fecha');
            $table->string('medio', 20); // presencial | whatsapp | telefono | email | otro
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->decimal('importe_autorizado', 14, 2)->nullable();
            $table->text('observaciones')->nullable();
            $table->timestamps();
        });

        Schema::create('orden_repuestos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orden_id')->constrained('ordenes_reparacion')->cascadeOnDelete();
            $table->foreignId('articulo_inventario_id')->nullable()->constrained('articulos_inventario')->restrictOnDelete();
            $table->string('descripcion', 255); // nombre al momento de usarlo
            $table->unsignedInteger('cantidad');
            $table->decimal('precio_unitario', 14, 2)->nullable(); // precio de venta de referencia en ese momento
            $table->string('estado', 12)->default('usado'); // usado | devuelto
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('devuelto_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('devuelto_at')->nullable();
            $table->string('motivo_devolucion', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('orden_pruebas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orden_id')->constrained('ordenes_reparacion')->cascadeOnDelete();
            // Entrada del historial a «En control de calidad» a la que pertenece la prueba (cada vuelta a control es una ronda nueva).
            $table->foreignId('historial_id')->nullable()->constrained('orden_estados_historial'); // NO ACTION, como reemplaza_id
            $table->string('prueba', 120);
            $table->string('resultado', 12); // ok | falla | no_probado
            $table->string('observacion', 255)->nullable();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->dateTime('fecha');
            $table->timestamps();
        });

        Schema::create('orden_adjuntos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orden_id')->constrained('ordenes_reparacion')->cascadeOnDelete();
            $table->string('ruta', 255); // disco privado (storage/app/private)
            $table->string('nombre_original', 255);
            $table->string('mime', 100);
            $table->unsignedInteger('tamano');
            $table->string('etapa', 20)->default('ingreso');
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('orden_entregas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orden_id')->unique()->constrained('ordenes_reparacion')->cascadeOnDelete();
            $table->dateTime('fecha');
            $table->foreignId('entregado_por')->constrained('users')->restrictOnDelete();
            $table->string('retirado_por', 150);
            $table->string('retirado_documento', 30)->nullable();
            $table->text('estado_final');
            $table->text('trabajos_realizados')->nullable();
            $table->decimal('importe_final', 14, 2);
            $table->decimal('importe_pagado', 14, 2);
            $table->decimal('saldo_pendiente', 14, 2);
            $table->unsignedSmallInteger('garantia_dias')->nullable();
            $table->text('garantia_alcance')->nullable();
            $table->text('observaciones')->nullable();
            $table->boolean('conformidad')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['orden_entregas', 'orden_adjuntos', 'orden_pruebas', 'orden_repuestos', 'orden_autorizaciones', 'orden_cotizacion_detalles',
            'orden_cotizaciones', 'orden_diagnosticos', 'orden_accesorios', 'orden_checklist', 'orden_estados_historial', 'ordenes_reparacion'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
    }
};
