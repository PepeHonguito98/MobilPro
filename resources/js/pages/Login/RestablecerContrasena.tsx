/**
 * Página "Nueva contraseña" (/auth/reset-password/{token}), el enlace del correo de
 * recuperación. Envía a route('password.update') (ResetPasswordController::store) con el
 * token y el email que trae el enlace.
 *
 * Etapa 16A: también es la pantalla donde una cuenta creada por administración elige su
 * primera contraseña (invitación: cambian los textos). Las reglas son las mismas que en
 * cualquier otra vía (ReglasContrasena).
 */
import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { route } from 'ziggy-js';
import { CampoContrasena, PantallaAuth, botonPrincipal } from '@/components/auth/ui';

const AYUDA = 'Al menos 8 caracteres, con mayúscula, minúscula, número y símbolo.';

export default function RestablecerContrasena({ token, email, invitacion = false }: { token: string; email: string | null; invitacion?: boolean }) {
    const { data, setData, post, processing, errors, clearErrors } = useForm({
        token,
        email: email ?? '',
        password: '',
        password_confirmation: '',
    });

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        if (!processing) {
            post(route('password.update'), {
                onError: () => setData((d) => ({ ...d, password: '', password_confirmation: '' })),
            });
        }
    };

    // Errores del enlace (token vencido o email que no corresponde): no tienen campo propio.
    const errorEnlace = errors.token ?? errors.email;

    return (
        <PantallaAuth
            titulo={invitacion ? 'Elegí tu contraseña' : 'Nueva contraseña'}
            subtitulo={
                email ? (
                    <>
                        {invitacion ? 'Elegí la contraseña de tu cuenta ' : 'Elegí una contraseña nueva para '}
                        <strong className="font-medium break-words text-gray-700">{email}</strong>.
                    </>
                ) : invitacion ? (
                    'Elegí la contraseña de tu cuenta.'
                ) : (
                    'Elegí una contraseña nueva para tu cuenta.'
                )
            }
            pie={
                <Link href={route('login')} className="text-brand-500 hover:text-brand-600">
                    Volver a iniciar sesión
                </Link>
            }
        >
            {errorEnlace && (
                <div role="alert" className="mb-5 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                    {errorEnlace}{' '}
                    <Link href={route('password.request')} className="font-medium underline">
                        Pedir un enlace nuevo
                    </Link>
                </div>
            )}

            <form onSubmit={enviar} className="space-y-5" noValidate>
                <CampoContrasena
                    id="password"
                    etiqueta="Contraseña nueva"
                    required
                    autoComplete="new-password"
                    autoFocus
                    valor={data.password}
                    onCambio={(v) => {
                        setData('password', v);
                        clearErrors('password');
                    }}
                    error={errors.password}
                    ayuda={AYUDA}
                />
                <CampoContrasena
                    id="password_confirmation"
                    etiqueta="Repetir contraseña"
                    required
                    autoComplete="new-password"
                    valor={data.password_confirmation}
                    onCambio={(v) => setData('password_confirmation', v)}
                    error={errors.password_confirmation}
                />
                <button type="submit" disabled={processing} className={botonPrincipal}>
                    {processing ? 'Guardando…' : 'Guardar contraseña'}
                </button>
            </form>
        </PantallaAuth>
    );
}
