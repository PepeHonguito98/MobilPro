/**
 * Página "Recuperar contraseña" (/auth/forgot-password).
 *
 * Envía a route('password.email') (ForgotPasswordController::store), que valida con
 * ForgotPasswordRequest y manda el enlace de restablecimiento por correo.
 */
import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { route } from 'ziggy-js';
import { Campo, PantallaAuth, botonPrincipal } from '@/components/auth/ui';

export default function OlvideContrasena() {
    const { data, setData, post, processing, errors, clearErrors } = useForm({ email: '' });

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        if (!processing) {
            post(route('password.email'));
        }
    };

    return (
        <PantallaAuth
            titulo="Recuperar contraseña"
            subtitulo="Ingresá el email de tu cuenta y te enviamos un enlace para crear una contraseña nueva."
            pie={
                <Link href={route('login')} className="text-brand-500 hover:text-brand-600">
                    Volver a iniciar sesión
                </Link>
            }
        >
            <form onSubmit={enviar} className="space-y-5" noValidate>
                <Campo
                    id="email"
                    etiqueta="Email"
                    type="email"
                    required
                    autoComplete="email"
                    autoFocus
                    placeholder="tu@email.com"
                    valor={data.email}
                    onCambio={(v) => {
                        setData('email', v);
                        clearErrors('email');
                    }}
                    error={errors.email}
                />
                <button type="submit" disabled={processing} className={botonPrincipal}>
                    {processing ? 'Enviando…' : 'Enviar enlace'}
                </button>
            </form>
        </PantallaAuth>
    );
}
