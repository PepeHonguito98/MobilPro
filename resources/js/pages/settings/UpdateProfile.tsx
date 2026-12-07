/**
 * Mi perfil (/settings/profile). Etapa 13: se muestra dentro del panel (AdminLayout),
 * en el grupo "Ajustes" del menú lateral. El guardado es el de siempre
 * (UpdateProfileController + UpdateProfileRequest).
 */
import type { FormEvent } from "react";
import { route } from "ziggy-js";
import { useForm, usePage } from "@inertiajs/react";
import {
    AvisoExito,
    Campo,
    botonPrimario,
    inputClase,
} from "@/components/clientes/ui";
import Seccion from "@/components/ui/Seccion";
import AdminLayout from "@/layouts/AdminLayout";

export default function UpdateProfile() {
    const { user } = usePage().props;

    const { data, setData, put, processing, errors, isDirty } = useForm({
        name: user?.user.name ?? "",
        email: user?.user.email ?? "",
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        put(route("settings.profile.update"), { preserveScroll: true });
    };

    return (
        <AdminLayout title="Mi perfil">
            <AvisoExito />
            <form onSubmit={submit} className="mx-auto max-w-2xl">
                <Seccion
                    titulo="Mis datos"
                    ayuda="Tu nombre se ve en las órdenes, ventas y registros que cargás."
                    obligatoria
                    conError={Boolean(errors.name || errors.email)}
                >
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <Campo label="Nombre" error={errors.name}>
                            <input
                                type="text"
                                autoComplete="name"
                                value={data.name}
                                onChange={(e) => setData("name", e.target.value)}
                                className={inputClase}
                            />
                        </Campo>
                        <Campo label="Email" error={errors.email}>
                            <input
                                type="email"
                                autoComplete="email"
                                value={data.email}
                                onChange={(e) => setData("email", e.target.value)}
                                className={inputClase}
                            />
                        </Campo>
                    </div>
                    <div className="mt-4 flex justify-end">
                        <button
                            type="submit"
                            disabled={processing || !isDirty}
                            className={botonPrimario}
                        >
                            {processing ? "Guardando…" : "Guardar cambios"}
                        </button>
                    </div>
                </Seccion>
            </form>
        </AdminLayout>
    );
}
