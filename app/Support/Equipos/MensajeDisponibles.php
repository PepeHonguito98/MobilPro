<?php

namespace App\Support\Equipos;

use App\Models\EquipoVenta;
use App\Support\Ajustes\Negocio;
use App\Support\Clientes\Dinero;

/**
 * I3: mensaje para copiar o mandar por WhatsApp con los equipos que hay para vender (stock mayor a 0), agrupados por
 * marca, con su variante y su precio de venta. Solo datos cargados: lo que no está informado no se escribe.
 */
final class MensajeDisponibles
{
    public static function texto(): string
    {
        $equipos = EquipoVenta::query()
            ->select('equipos_venta.*')
            ->with(['dispositivo:id,marca_id,modelo', 'dispositivo.marca:id,nombre'])
            ->join('dispositivos', 'dispositivos.id', '=', 'equipos_venta.dispositivo_id')
            ->join('marcas', 'marcas.id', '=', 'dispositivos.marca_id')
            ->where('equipos_venta.stock', '>', 0)
            ->orderBy('marcas.nombre')->orderBy('dispositivos.modelo')
            ->orderBy('equipos_venta.almacenamiento_gb')->orderBy('equipos_venta.ram_gb')->orderBy('equipos_venta.id')
            ->get();

        $lineas = ['📱 *Equipos disponibles*'.(Negocio::nombreComercial() !== '' ? ' · '.Negocio::nombreComercial() : ''), now()->format('d/m/Y')];
        if ($equipos->isEmpty()) {
            return implode("\n", [...$lineas, '', 'Por ahora no hay equipos disponibles.']);
        }

        foreach ($equipos->groupBy(fn (EquipoVenta $e) => $e->dispositivo->marca->nombre) as $marca => $deLaMarca) {
            $lineas[] = '';
            $lineas[] = "*{$marca}*";
            foreach ($deLaMarca as $e) {
                $lineas[] = '• '.self::renglon($e);
            }
        }

        return implode("\n", $lineas);
    }

    /** «Galaxy A15 · 128 GB · 4 GB RAM · Usado (batería 87 %) — $ 250.000» (solo lo informado). */
    private static function renglon(EquipoVenta $e): string
    {
        $condicion = $e->condicion ? ucfirst($e->condicion) : null;
        if ($condicion !== null && $e->condicion === 'usado' && $e->bateria_porcentaje) {
            $condicion .= " (batería {$e->bateria_porcentaje} %)";
        }
        $partes = array_filter([
            // La marca ya está en el título del grupo.
            $e->dispositivo->modelo,
            $e->almacenamiento_gb ? self::capacidad($e->almacenamiento_gb) : null,
            $e->ram_gb ? "{$e->ram_gb} GB RAM" : null,
            $condicion,
        ]);
        $precio = $e->getRawOriginal('precio_venta');

        return implode(' · ', $partes).' — '.($precio === null ? 'consultar precio' : Dinero::formatear(Dinero::normalizar((string) $precio)));
    }

    private static function capacidad(int $gb): string
    {
        return $gb >= 1024 && $gb % 1024 === 0 ? ($gb / 1024).' TB' : "{$gb} GB";
    }
}
