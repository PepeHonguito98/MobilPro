/**
 * Gráfico de línea del saldo por día (SVG propio, sin librerías). Área rellena, tres líneas guía con montos abreviados,
 * fechas abajo y el valor del día al pasar el mouse o tocar.
 */
import { useState } from 'react';
import { moneda } from '@/types/clientes';

type Punto = { fecha: string; saldo: string };

const ANCHO = 640;
const ALTO = 220;
const IZQ = 56;
const ABAJO = 24;

const corto = (v: number) => {
    const a = Math.abs(v);
    const t = a >= 1e6 ? `${(a / 1e6).toFixed(a >= 1e7 ? 0 : 1)}M` : a >= 1e3 ? `${Math.round(a / 1e3)}k` : `${Math.round(a)}`;
    return `${v < 0 ? '-' : ''}${t.replace('.', ',')}`;
};
const diaMes = (iso: string) => `${Number(iso.slice(8, 10))}/${Number(iso.slice(5, 7))}`;

export default function GraficoLinea({ puntos, color = '#3b82f6' }: { puntos: Punto[]; color?: string }) {
    const [activo, setActivo] = useState<number | null>(null);
    if (puntos.length === 0) {
        return <p className="py-10 text-center text-sm text-gray-500">Sin datos en el período.</p>;
    }
    const valores = puntos.map((p) => Number(p.saldo));
    let min = Math.min(...valores);
    let max = Math.max(...valores);
    if (min === max) {
        min -= Math.abs(min) * 0.1 || 1;
        max += Math.abs(max) * 0.1 || 1;
    }
    const margen = (max - min) * 0.1;
    min -= margen;
    max += margen;
    const ancho = ANCHO - IZQ - 8;
    const alto = ALTO - ABAJO - 8;
    const x = (i: number) => IZQ + (puntos.length === 1 ? ancho / 2 : (i / (puntos.length - 1)) * ancho);
    const y = (v: number) => 8 + (1 - (v - min) / (max - min)) * alto;
    const linea = puntos.map((p, i) => `${i === 0 ? 'M' : 'L'}${x(i).toFixed(1)},${y(Number(p.saldo)).toFixed(1)}`).join(' ');
    const area = `${linea} L${x(puntos.length - 1).toFixed(1)},${8 + alto} L${x(0).toFixed(1)},${8 + alto} Z`;
    const guias = [0, 0.5, 1].map((f) => min + (max - min) * f);
    const etiquetas = [0, Math.floor((puntos.length - 1) / 3), Math.floor(((puntos.length - 1) * 2) / 3), puntos.length - 1].filter((v, i, a) => a.indexOf(v) === i);
    const sel = activo !== null ? puntos[activo] : null;

    return (
        <div className="relative">
            {sel && (
                <div className="pointer-events-none absolute top-0 right-0 rounded-lg bg-gray-900/85 px-2 py-1 text-xs text-white">
                    {diaMes(sel.fecha)}: <span className="font-semibold tabular-nums">{moneda(sel.saldo)}</span>
                </div>
            )}
            <svg
                viewBox={`0 0 ${ANCHO} ${ALTO}`}
                className="h-56 w-full touch-none"
                role="img"
                aria-label={`Saldo por día: de ${moneda(puntos[0].saldo)} a ${moneda(puntos[puntos.length - 1].saldo)}`}
                onPointerLeave={() => setActivo(null)}
                onPointerMove={(e) => {
                    const r = e.currentTarget.getBoundingClientRect();
                    const px = ((e.clientX - r.left) / r.width) * ANCHO;
                    const i = Math.round(((px - IZQ) / ancho) * (puntos.length - 1));
                    setActivo(Math.min(Math.max(i, 0), puntos.length - 1));
                }}
            >
                <defs>
                    <linearGradient id="relleno-saldo" x1="0" x2="0" y1="0" y2="1">
                        <stop offset="0%" stopColor={color} stopOpacity="0.35" />
                        <stop offset="100%" stopColor={color} stopOpacity="0.02" />
                    </linearGradient>
                </defs>
                {guias.map((g) => (
                    <g key={g}>
                        <line x1={IZQ} x2={ANCHO - 8} y1={y(g)} y2={y(g)} stroke="currentColor" className="text-gray-300" strokeDasharray="4 4" />
                        <text x={IZQ - 6} y={y(g) + 4} textAnchor="end" className="fill-gray-500 text-[11px]">
                            {corto(g)}
                        </text>
                    </g>
                ))}
                <path d={area} fill="url(#relleno-saldo)" />
                <path d={linea} fill="none" stroke={color} strokeWidth="2.5" strokeLinejoin="round" strokeLinecap="round" />
                {etiquetas.map((i) => (
                    <text key={i} x={x(i)} y={ALTO - 6} textAnchor="middle" className="fill-gray-500 text-[11px]">
                        {diaMes(puntos[i].fecha)}
                    </text>
                ))}
                {activo !== null && (
                    <g>
                        <line x1={x(activo)} x2={x(activo)} y1={8} y2={8 + alto} stroke={color} strokeOpacity="0.4" />
                        <circle cx={x(activo)} cy={y(Number(puntos[activo].saldo))} r="4.5" fill={color} stroke="white" strokeWidth="2" />
                    </g>
                )}
            </svg>
        </div>
    );
}
