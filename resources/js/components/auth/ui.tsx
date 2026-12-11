/**
 * Piezas compartidas de las pantallas de cuenta (registro, verificación de email,
 * recuperación y restablecimiento de contraseña). Mismo diseño que "Iniciar sesión"
 * (Login/Login.tsx): formulario a la izquierda y columna de marca a la derecha en
 * pantallas grandes; en celulares queda solo el formulario.
 *
 * El logo de Ajustes → Apariencia se sirve solo con sesión iniciada, por eso acá se usa
 * la marca predeterminada de MobilPro (la misma del menú lateral).
 */
import { Head, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { InputHTMLAttributes, ReactNode } from 'react';

export const inputClase =
    'h-11 w-full rounded-lg border bg-transparent px-4 py-2.5 text-sm text-gray-800 shadow-theme-xs placeholder:text-gray-400 focus:ring-3 focus:outline-hidden';
export const inputNormal = 'border-gray-300 focus:border-brand-300 focus:ring-brand-500/10';
export const inputConError = 'border-red-300 focus:border-red-300 focus:ring-red-500/10';

export const botonPrincipal =
    'flex w-full items-center justify-center rounded-lg bg-brand-500 px-4 py-3 text-sm font-medium text-white shadow-theme-xs transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-60';

export function MarcaMobilPro() {
    return (
        <span className="flex items-center gap-2">
            <span className="flex size-8 items-center justify-center rounded-lg bg-brand-500 font-bold text-white">M</span>
            <span className="text-xl font-semibold text-secundario">MobilPro</span>
        </span>
    );
}

type PantallaProps = {
    titulo: string;
    subtitulo?: ReactNode;
    children: ReactNode;
    pie?: ReactNode;
};

export function PantallaAuth({ titulo, subtitulo, children, pie }: PantallaProps) {
    const { flash } = usePage().props;

    return (
        <div className="relative flex min-h-screen w-full flex-col bg-white lg:flex-row">
            <Head title={titulo} />

            <main className="flex w-full flex-1 flex-col p-6 sm:p-0 lg:w-1/2">
                <div className="mx-auto flex w-full max-w-md flex-1 flex-col justify-center py-10">
                    <div className="mb-8">
                        <MarcaMobilPro />
                    </div>
                    <div className="mb-5 sm:mb-8">
                        <h1 className="mb-2 text-2xl font-semibold text-gray-800 sm:text-3xl">{titulo}</h1>
                        {subtitulo && <p className="text-sm text-gray-500">{subtitulo}</p>}
                    </div>

                    {flash.success && (
                        <div role="status" className="mb-5 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-700">
                            {flash.success}
                        </div>
                    )}
                    {flash.error && (
                        <div role="alert" className="mb-5 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                            {flash.error}
                        </div>
                    )}

                    {children}

                    {pie && <div className="mt-5 text-center text-sm text-gray-700 sm:text-start">{pie}</div>}
                </div>
            </main>

            <ColumnaMarca />
        </div>
    );
}

/** Columna de marca (solo en pantallas grandes), igual a la de "Iniciar sesión". */
function ColumnaMarca() {
    return (
        <div className="relative hidden w-full items-center justify-center overflow-hidden bg-brand-950 lg:flex lg:w-1/2">
            <div
                aria-hidden="true"
                className="absolute inset-0 opacity-20"
                style={{
                    backgroundImage:
                        'linear-gradient(to right, rgba(255,255,255,0.15) 1px, transparent 1px), linear-gradient(to bottom, rgba(255,255,255,0.15) 1px, transparent 1px)',
                    backgroundSize: '48px 48px',
                    maskImage: 'radial-gradient(ellipse at center, black 30%, transparent 75%)',
                }}
            />
            <div className="relative flex max-w-xs flex-col items-center text-center">
                <span className="mb-4 text-4xl font-semibold text-white">MobilPro</span>
                <p className="text-gray-400">Panel administrativo para la gestión de inventario y stock.</p>
            </div>
        </div>
    );
}

type CampoProps = Omit<InputHTMLAttributes<HTMLInputElement>, 'onChange' | 'value'> & {
    id: string;
    etiqueta: string;
    valor: string;
    onCambio: (v: string) => void;
    error?: string;
    ayuda?: ReactNode;
};

/** Campo de texto con etiqueta, indicador de obligatorio y error del servidor. */
export function Campo({ id, etiqueta, valor, onCambio, error, ayuda, required, ...resto }: CampoProps) {
    return (
        <div>
            <Etiqueta id={id} texto={etiqueta} obligatorio={required} />
            <input
                id={id}
                name={id}
                value={valor}
                onChange={(e) => onCambio(e.target.value)}
                aria-invalid={error ? true : undefined}
                aria-describedby={error ? `${id}-error` : ayuda ? `${id}-ayuda` : undefined}
                aria-required={required || undefined}
                className={`${inputClase} ${error ? inputConError : inputNormal}`}
                {...resto}
            />
            <Mensaje id={id} error={error} ayuda={ayuda} />
        </div>
    );
}

/** Campo de contraseña con botón para mostrarla u ocultarla. */
export function CampoContrasena({ id, etiqueta, valor, onCambio, error, ayuda, required, ...resto }: CampoProps) {
    const [ver, setVer] = useState(false);

    return (
        <div>
            <Etiqueta id={id} texto={etiqueta} obligatorio={required} />
            <div className="relative">
                <input
                    id={id}
                    name={id}
                    type={ver ? 'text' : 'password'}
                    value={valor}
                    onChange={(e) => onCambio(e.target.value)}
                    aria-invalid={error ? true : undefined}
                    aria-describedby={error ? `${id}-error` : ayuda ? `${id}-ayuda` : undefined}
                    aria-required={required || undefined}
                    className={`${inputClase} pr-11 ${error ? inputConError : inputNormal}`}
                    {...resto}
                />
                <button
                    type="button"
                    onClick={() => setVer(!ver)}
                    aria-label={ver ? 'Ocultar contraseña' : 'Mostrar contraseña'}
                    aria-pressed={ver}
                    aria-controls={id}
                    className="absolute top-1/2 right-4 -translate-y-1/2 text-gray-500 hover:text-gray-700"
                >
                    {ver ? <IconoOjo /> : <IconoOjoTachado />}
                </button>
            </div>
            <Mensaje id={id} error={error} ayuda={ayuda} />
        </div>
    );
}

function Etiqueta({ id, texto, obligatorio }: { id: string; texto: string; obligatorio?: boolean }) {
    return (
        <label htmlFor={id} className="mb-1.5 block text-sm font-medium text-gray-700">
            {texto}{' '}
            {obligatorio && (
                <span className="text-red-500" aria-hidden="true">
                    *
                </span>
            )}
        </label>
    );
}

function Mensaje({ id, error, ayuda }: { id: string; error?: string; ayuda?: ReactNode }) {
    if (error) {
        return (
            <p id={`${id}-error`} className="mt-1.5 text-xs text-red-500">
                {error}
            </p>
        );
    }
    return ayuda ? (
        <div id={`${id}-ayuda`} className="mt-1.5 text-xs text-gray-500">
            {ayuda}
        </div>
    ) : null;
}

export function IconoOjo() {
    return (
        <svg width="20" height="20" viewBox="0 0 20 20" fill="none" aria-hidden="true">
            <path
                fillRule="evenodd"
                clipRule="evenodd"
                d="M10.0002 13.8619C7.23361 13.8619 4.86803 12.1372 3.92328 9.70241C4.86804 7.26761 7.23361 5.54297 10.0002 5.54297C12.7667 5.54297 15.1323 7.26762 16.0771 9.70243C15.1323 12.1372 12.7667 13.8619 10.0002 13.8619ZM10.0002 4.04297C6.48191 4.04297 3.49489 6.30917 2.4155 9.4593C2.3615 9.61687 2.3615 9.78794 2.41549 9.94552C3.49488 13.0957 6.48191 15.3619 10.0002 15.3619C13.5184 15.3619 16.5055 13.0957 17.5849 9.94555C17.6389 9.78797 17.6389 9.6169 17.5849 9.45932C16.5055 6.30919 13.5184 4.04297 10.0002 4.04297ZM9.99151 7.84413C8.96527 7.84413 8.13333 8.67606 8.13333 9.70231C8.13333 10.7286 8.96527 11.5605 9.99151 11.5605H10.0064C11.0326 11.5605 11.8646 10.7286 11.8646 9.70231C11.8646 8.67606 11.0326 7.84413 10.0064 7.84413H9.99151Z"
                fill="currentColor"
            />
        </svg>
    );
}

export function IconoOjoTachado() {
    return (
        <svg width="20" height="20" viewBox="0 0 20 20" fill="none" aria-hidden="true">
            <path
                fillRule="evenodd"
                clipRule="evenodd"
                d="M4.63803 3.57709C4.34513 3.2842 3.87026 3.2842 3.57737 3.57709C3.28447 3.86999 3.28447 4.34486 3.57737 4.63775L4.85323 5.91362C3.74609 6.84199 2.89363 8.06395 2.4155 9.45936C2.3615 9.61694 2.3615 9.78801 2.41549 9.94558C3.49488 13.0957 6.48191 15.3619 10.0002 15.3619C11.255 15.3619 12.4422 15.0737 13.4994 14.5598L15.3625 16.4229C15.6554 16.7158 16.1302 16.7158 16.4231 16.4229C16.716 16.13 16.716 15.6551 16.4231 15.3622L4.63803 3.57709ZM12.3608 13.4212L10.4475 11.5079C10.3061 11.5423 10.1584 11.5606 10.0064 11.5606H9.99151C8.96527 11.5606 8.13333 10.7286 8.13333 9.70237C8.13333 9.5461 8.15262 9.39434 8.18895 9.24933L5.91885 6.97923C5.03505 7.69015 4.34057 8.62704 3.92328 9.70247C4.86803 12.1373 7.23361 13.8619 10.0002 13.8619C10.8326 13.8619 11.6287 13.7058 12.3608 13.4212ZM16.0771 9.70249C15.7843 10.4569 15.3552 11.1432 14.8199 11.7311L15.8813 12.7925C16.6329 11.9813 17.2187 11.0143 17.5849 9.94561C17.6389 9.78803 17.6389 9.61696 17.5849 9.45938C16.5055 6.30925 13.5184 4.04303 10.0002 4.04303C9.13525 4.04303 8.30244 4.17999 7.52218 4.43338L8.75139 5.66259C9.1556 5.58413 9.57311 5.54303 10.0002 5.54303C12.7667 5.54303 15.1323 7.26768 16.0771 9.70249Z"
                fill="currentColor"
            />
        </svg>
    );
}
