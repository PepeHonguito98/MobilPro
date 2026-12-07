<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Datos de facturación de un cliente (todos opcionales). Solo preparan futuras
 * funciones: todavía no se emiten facturas ni hay integración con ARCA.
 */
class ClienteDatosFiscales extends Model
{
    protected $table = 'cliente_datos_fiscales';

    public const TIPOS_IDENTIFICACION = ['DNI' => 'DNI', 'CUIT' => 'CUIT', 'CUIL' => 'CUIL', 'OTRO' => 'Otro'];

    public const CONDICIONES_IVA = [
        'consumidor_final' => 'Consumidor final',
        'responsable_inscripto' => 'Responsable inscripto',
        'monotributista' => 'Monotributista',
        'exento' => 'Exento',
        'no_responsable' => 'No responsable',
        'no_categorizado' => 'Sujeto no categorizado',
    ];

    /** Campos del formulario (todos opcionales). */
    public const CAMPOS = [
        'tipo_identificacion', 'numero_identificacion', 'razon_social', 'nombre_fiscal', 'domicilio_fiscal',
        'localidad', 'provincia', 'codigo_postal', 'pais', 'condicion_iva', 'email_facturacion',
    ];

    protected $fillable = self::CAMPOS;

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }
}
