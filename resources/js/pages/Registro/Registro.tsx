/**
 * Página "Crear cuenta" (/auth/register). La renderiza RegisterController::index() y envía a
 * route('register.store').
 *
 * La cuenta nace sin rol (sin permisos): después de confirmar el email, la persona entra al
 * panel y ve el aviso de que un administrador tiene que darle acceso. Nadie puede elegir su
 * rol desde acá. Las reglas de contraseña son las de ReglasContrasena (servidor).
 */
import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { route } from 'ziggy-js';
import { Campo, CampoContrasena, PantallaAuth, botonPrincipal } from '@/components/auth/ui';

const AYUDA = 'Al menos 8 caracteres, con mayúscula, minúscula, número y símbolo.';

export default function Registro() {
    const { data, setData, post, processing, errors, clearErrors } = useForm({
        name: '',
        email: '',
        password: '',
        password_confirmation: '',
    });

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        if (!processing) {
            post(route('register.store'), {
                // Por seguridad, las contraseñas no quedan escritas si algo falla.
                onError: () => setData((d) => ({ ...d, password: '', password_confirmation: '' })),
            });
        }
    };

    return (
        <PantallaAuth
            titulo="Crear cuenta"
            subtitulo="Completá tus datos. Un administrador del negocio te va a dar acceso a las secciones que correspondan."
            pie={
                <>
                    ¿Ya tenés cuenta?{' '}
                    <Link href={route('login')} className="text-brand-500 hover:text-brand-600">
                        Iniciar sesión
                    </Link>
                </>
            }
        >
            <form onSubmit={enviar} className="space-y-5" noValidate>
                <Campo
                    id="name"
                    etiqueta="Nombre y apellido"
                    required
                    autoComplete="name"
                    autoFocus
                    valor={data.name}
                    onCambio={(v) => {
                        setData('name', v);
                        clearErrors('name');
                    }}
                    error={errors.name}
                />
                <Campo
                    id="email"
                    etiqueta="Email"
                    type="email"
                    required
                    autoComplete="email"
                    placeholder="tu@email.com"
                    valor={data.email}
                    onCambio={(v) => {
                        setData('email', v);
                        clearErrors('email');
                    }}
                    error={errors.email}
                />
                <CampoContrasena
                    id="password"
                    etiqueta="Contraseña"
                    required
                    autoComplete="new-password"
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
                    {processing ? 'Creando la cuenta…' : 'Crear cuenta'}
                </button>
            </form>
        </PantallaAuth>
    );
}
