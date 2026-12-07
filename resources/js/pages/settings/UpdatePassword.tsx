/**
 * Cambiar contraseña (/settings/password). Etapa 13: dentro del panel (AdminLayout),
 * en el grupo "Ajustes". El mecanismo es el de siempre (UpdatePasswordController:
 * contraseña actual, mínimo 8 caracteres y confirmación).
 */
import type { FormEvent } from "react";
import { useState } from "react";
import { route } from "ziggy-js";
import { useForm } from "@inertiajs/react";
import {
    AvisoExito,
    Campo,
    botonPrimario,
    inputClase,
} from "@/components/clientes/ui";
import Seccion from "@/components/ui/Seccion";
import AdminLayout from "@/layouts/AdminLayout";

export default function UpdatePassword() {
    const [ver, setVer] = useState(false);
    const { data, setData, put, processing, errors, reset } = useForm({
        current_password: "",
        password: "",
        password_confirmation: "",
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        put(route("settings.password.update"), {
            preserveScroll: true,
            onFinish: () => reset(),
        });
    };

    const tipo = ver ? "text" : "password";
    const noCoincide =
        data.password_confirmation !== "" &&
        data.password !== data.password_confirmation;

    return (
        <AdminLayout title="Cambiar contraseña">
            <AvisoExito />
            <form onSubmit={submit} className="mx-auto max-w-2xl">
                <Seccion
                    titulo="Cambiar contraseña"
                    ayuda="Por seguridad, primero confirmá la contraseña actual."
                    obligatoria
                    conError={Boolean(errors.current_password || errors.password)}
                >
                    <div className="space-y-4">
                        <Campo
                            label="Contraseña actual"
                            error={errors.current_password}
                        >
                            <input
                                type={tipo}
                                autoComplete="current-password"
                                value={data.current_password}
                                onChange={(e) =>
                                    setData("current_password", e.target.value)
                                }
                                className={inputClase}
                            />
                        </Campo>
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <Campo
                                label="Nueva contraseña"
                                ayuda="Mínimo 8 caracteres."
                                error={errors.password}
                            >
                                <input
                                    type={tipo}
                                    autoComplete="new-password"
                                    value={data.password}
                                    onChange={(e) =>
                                        setData("password", e.target.value)
                                    }
                                    className={inputClase}
                                />
                            </Campo>
                            <Campo
                                label="Repetir la nueva"
                                error={
                                    noCoincide
                                        ? "Las contraseñas no coinciden."
                                        : undefined
                                }
                            >
                                <input
                                    type={tipo}
                                    autoComplete="new-password"
                                    value={data.password_confirmation}
                                    onChange={(e) =>
                                        setData(
                                            "password_confirmation",
                                            e.target.value,
                                        )
                                    }
                                    className={inputClase}
                                />
                            </Campo>
                        </div>
                        <label className="flex items-center gap-2 text-sm text-gray-700">
                            <input
                                type="checkbox"
                                checked={ver}
                                onChange={(e) => setVer(e.target.checked)}
                                className="size-4 rounded"
                            />
                            Mostrar contraseñas
                        </label>
                    </div>
                    <div className="mt-4 flex justify-end">
                        <button
                            type="submit"
                            disabled={
                                processing ||
                                data.current_password === "" ||
                                data.password.length < 8 ||
                                noCoincide
                            }
                            className={botonPrimario}
                        >
                            {processing ? "Guardando…" : "Cambiar contraseña"}
                        </button>
                    </div>
                </Seccion>
            </form>
        </AdminLayout>
    );
}
