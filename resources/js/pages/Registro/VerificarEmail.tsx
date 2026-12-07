/**
 * Página "Confirmá tu email" (/email/verify, ruta verification.notice).
 *
 * Es a donde llega una cuenta recién registrada (o sin verificar que intenta entrar al
 * panel). Permite reenviar el correo de verificación (verification.send, limitado por el
 * servidor a uno por minuto) y cerrar la sesión para usar otra cuenta.
 */
import { Link, useForm } from '@inertiajs/react';
import { MailCheck } from 'lucide-react';
import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import { route } from 'ziggy-js';
import { PantallaAuth, botonPrincipal } from '@/components/auth/ui';

const ESPERA = 60;
const CLAVE = 'mobilpro.verificacion.reenviado';

const segundosRestantes = () => {
    const ultimo = Number(sessionStorage.getItem(CLAVE) ?? 0);
    return Math.max(0, ESPERA - Math.floor((Date.now() - ultimo) / 1000));
};

export default function VerificarEmail({ email }: { email: string }) {
    const { post, processing } = useForm({});
    const [espera, setEspera] = useState(0);

    // El servidor admite un reenvío por minuto: el botón espera ese tiempo para no
    // terminar en un error "demasiados intentos".
    useEffect(() => {
        setEspera(segundosRestantes());
        const t = window.setInterval(() => setEspera(segundosRestantes()), 1000);
        return () => window.clearInterval(t);
    }, []);

    const reenviar = (e: FormEvent) => {
        e.preventDefault();
        if (processing || espera > 0) {
            return;
        }
        post(route('verification.send'), {
            preserveScroll: true,
            onSuccess: () => {
                sessionStorage.setItem(CLAVE, String(Date.now()));
                setEspera(ESPERA);
            },
        });
    };

    return (
        <PantallaAuth
            titulo="Confirmá tu email"
            pie={
                <>
                    ¿Te equivocaste de cuenta?{' '}
                    <Link href={route('logout.store')} method="post" as="button" className="text-brand-500 hover:text-brand-600">
                        Cerrar sesión
                    </Link>
                </>
            }
        >
            <div className="mb-6 flex gap-3 rounded-lg border border-brand-100 bg-brand-50 px-4 py-3 text-sm text-gray-700">
                <MailCheck className="mt-0.5 size-5 shrink-0 text-brand-500" aria-hidden="true" />
                <p>
                    Te enviamos un enlace de confirmación a <strong className="font-medium break-words text-gray-800">{email}</strong>. Abrilo para
                    activar tu cuenta. Si no lo ves, revisá la carpeta de correo no deseado.
                </p>
            </div>

            <form onSubmit={reenviar}>
                <button type="submit" disabled={processing || espera > 0} className={botonPrincipal}>
                    {processing ? 'Enviando…' : espera > 0 ? `Podés reenviarlo en ${espera} s` : 'Reenviar correo de verificación'}
                </button>
            </form>
        </PantallaAuth>
    );
}
