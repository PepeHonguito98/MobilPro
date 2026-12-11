/**
 * Página "Iniciar sesión" (/auth/login).
 *
 * La renderiza LoginController::index(). El diseño está basado en la
 * pantalla Sign In de TailAdmin (free-react-tailwind-admin-dashboard),
 * adaptado a Inertia: el formulario usa useForm() de Inertia y envía a
 * route('login.store'). Los errores de validación (SignInRequest) llegan
 * en `errors`, y el mensaje "El email o la contraseña no son correctos." en flash.error.
 */
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { route } from 'ziggy-js';
import { IconoOjo, IconoOjoTachado, inputClase, inputConError, inputNormal } from '@/components/auth/ui';

export default function Login() {
    const { flash } = usePage().props;
    const [verPassword, setVerPassword] = useState(false);

    const { data, setData, post, processing, errors } = useForm({
        email: '',
        password: '',
        remember: false,
    });

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        post(route('login.store'), {
            // Por seguridad, la contraseña no queda escrita si falla el login.
            onFinish: () => setData('password', ''),
        });
    };

    return (
        <div className="relative flex min-h-screen w-full flex-col bg-white lg:flex-row">
            <Head title="Iniciar sesión" />

            {/* Columna del formulario */}
            <div className="flex w-full flex-1 flex-col p-6 sm:p-0 lg:w-1/2">
                <div className="mx-auto flex w-full max-w-md flex-1 flex-col justify-center py-10">
                    <div className="mb-5 sm:mb-8">
                        <h1 className="mb-2 text-2xl font-semibold text-gray-800 sm:text-3xl">
                            Iniciar sesión
                        </h1>
                        <p className="text-sm text-gray-500">
                            Ingresá tu email y contraseña para entrar al panel.
                        </p>
                    </div>

                    {flash.success && (
                        <div className="mb-5 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-700">
                            {flash.success}
                        </div>
                    )}

                    {flash.error && (
                        <div className="mb-5 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                            {flash.error}
                        </div>
                    )}

                    <form onSubmit={enviar} className="space-y-5" noValidate>
                        {/* Email */}
                        <div>
                            <label
                                htmlFor="email"
                                className="mb-1.5 block text-sm font-medium text-gray-700"
                            >
                                Email <span className="text-red-500">*</span>
                            </label>
                            <input
                                id="email"
                                type="email"
                                name="email"
                                autoComplete="email"
                                autoFocus
                                placeholder="tu@email.com"
                                value={data.email}
                                onChange={(e) => setData('email', e.target.value)}
                                aria-invalid={errors.email ? true : undefined}
                                className={`${inputClase} ${errors.email ? inputConError : inputNormal}`}
                            />
                            {errors.email && (
                                <p className="mt-1.5 text-xs text-red-500">
                                    {errors.email}
                                </p>
                            )}
                        </div>

                        {/* Contraseña */}
                        <div>
                            <label
                                htmlFor="password"
                                className="mb-1.5 block text-sm font-medium text-gray-700"
                            >
                                Contraseña <span className="text-red-500">*</span>
                            </label>
                            <div className="relative">
                                <input
                                    id="password"
                                    type={verPassword ? 'text' : 'password'}
                                    name="password"
                                    autoComplete="current-password"
                                    placeholder="Ingresá tu contraseña"
                                    value={data.password}
                                    onChange={(e) =>
                                        setData('password', e.target.value)
                                    }
                                    aria-invalid={
                                        errors.password ? true : undefined
                                    }
                                    className={`${inputClase} pr-11 ${errors.password ? inputConError : inputNormal}`}
                                />
                                <button
                                    type="button"
                                    onClick={() => setVerPassword(!verPassword)}
                                    aria-label={
                                        verPassword
                                            ? 'Ocultar contraseña'
                                            : 'Mostrar contraseña'
                                    }
                                    className="absolute top-1/2 right-4 -translate-y-1/2 text-gray-500 hover:text-gray-700"
                                >
                                    {verPassword ? <IconoOjo /> : <IconoOjoTachado />}
                                </button>
                            </div>
                            {errors.password && (
                                <p className="mt-1.5 text-xs text-red-500">
                                    {errors.password}
                                </p>
                            )}
                        </div>

                        {/* Recordarme + olvidé mi contraseña */}
                        <div className="flex items-center justify-between">
                            <label className="flex cursor-pointer items-center gap-3 text-sm text-gray-700 select-none">
                                <input
                                    type="checkbox"
                                    name="remember"
                                    checked={data.remember}
                                    onChange={(e) =>
                                        setData('remember', e.target.checked)
                                    }
                                    className="size-4 rounded border-gray-300 accent-brand-500"
                                />
                                Mantener la sesión iniciada
                            </label>
                            <Link
                                href={route('password.request')}
                                className="text-sm text-brand-500 hover:text-brand-600"
                            >
                                ¿Olvidaste tu contraseña?
                            </Link>
                        </div>

                        <button
                            type="submit"
                            disabled={processing}
                            className="flex w-full items-center justify-center rounded-lg bg-brand-500 px-4 py-3 text-sm font-medium text-white shadow-theme-xs transition hover:bg-brand-600 disabled:opacity-60"
                        >
                            {processing ? 'Ingresando…' : 'Iniciar sesión'}
                        </button>
                    </form>

                    <p className="mt-5 text-center text-sm text-gray-700 sm:text-start">
                        ¿No tenés cuenta?{' '}
                        <Link
                            href={route('register')}
                            className="text-brand-500 hover:text-brand-600"
                        >
                            Registrate
                        </Link>
                    </p>
                </div>
            </div>

            {/* Columna de marca (solo en pantallas grandes) */}
            <div className="relative hidden w-full items-center justify-center overflow-hidden bg-brand-950 lg:flex lg:w-1/2">
                {/* Cuadrícula decorativa, como la de TailAdmin */}
                <div
                    aria-hidden="true"
                    className="absolute inset-0 opacity-20"
                    style={{
                        backgroundImage:
                            'linear-gradient(to right, rgba(255,255,255,0.15) 1px, transparent 1px), linear-gradient(to bottom, rgba(255,255,255,0.15) 1px, transparent 1px)',
                        backgroundSize: '48px 48px',
                        maskImage:
                            'radial-gradient(ellipse at center, black 30%, transparent 75%)',
                    }}
                />
                <div className="relative flex max-w-xs flex-col items-center text-center">
                    <span className="mb-4 text-4xl font-semibold text-white">
                        MobilPro
                    </span>
                    <p className="text-gray-400">
                        Panel administrativo para la gestión de inventario y
                        stock.
                    </p>
                </div>
            </div>
        </div>
    );
}
