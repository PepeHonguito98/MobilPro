import inertia from "@inertiajs/vite";
import { wayfinder } from "@laravel/vite-plugin-wayfinder";
import babel from "@rolldown/plugin-babel";
import tailwindcss from "@tailwindcss/vite";
import react, { reactCompilerPreset } from "@vitejs/plugin-react";
import laravel from "laravel-vite-plugin";
import { bunny } from "laravel-vite-plugin/fonts";
import { networkInterfaces } from "node:os";
import { defineConfig, lazyPlugins, loadEnv } from "vite-plus";

/**
 * Dirección con la que los otros equipos de la red local llegan al servidor de Vite.
 * Se configura con VITE_HMR_HOST en .env (por ejemplo VITE_HMR_HOST=192.168.1.60).
 * Si no está, se usa la primera IPv4 privada de esta PC; si no hay red, localhost.
 */
function hostRedLocal(): string {
    const env = loadEnv(process.env.NODE_ENV ?? "development", process.cwd(), "");
    if (env.VITE_HMR_HOST) {
        return env.VITE_HMR_HOST;
    }
    for (const lista of Object.values(networkInterfaces())) {
        for (const red of lista ?? []) {
            if (
                red.family === "IPv4" &&
                !red.internal &&
                /^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/.test(red.address)
            ) {
                return red.address;
            }
        }
    }
    return "localhost";
}

const hmrHost = hostRedLocal();
const escapar = (texto: string) => texto.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");

export default defineConfig({
    plugins: lazyPlugins(() => [
        laravel({
            input: [
                "resources/css/app.css",
                "resources/css/admin.css",
                "resources/js/app.tsx",
                "resources/js/inertia.tsx",
            ],
            refresh: true,
            fonts: [
                bunny("Instrument Sans", {
                    weights: [400, 500, 600],
                }),
            ],
        }),
        inertia({ ssr: "resources/js/inertia.tsx" }),
        react(),
        babel({
            presets: [reactCompilerPreset()],
        }),
        tailwindcss(),
        wayfinder({
            formVariants: true,
        }),
    ]),
    server: {
        host: "0.0.0.0",
        // Escuchar en 0.0.0.0 no es una dirección que el navegador pueda usar:
        // laravel-vite-plugin la copia a public/hot y @vite genera
        // http://0.0.0.0:5173/... Publicamos la IP de la PC en la red local
        // (VITE_HMR_HOST o la detectada; ver hostRedLocal arriba).
        hmr: {
            host: hmrHost,
        },
        // Permitir que la página servida por Laravel (localhost o la IP
        // local, puerto 8000) cargue los módulos JS desde Vite (CORS).
        cors: {
            origin: [
                /^https?:\/\/(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/,
                new RegExp(`^https?://${escapar(hmrHost)}(:\\d+)?$`),
            ],
        },
        watch: {
            ignored: [
                "**/.agents/**",
                "**/.claude/**",
                "**/.cursor/**",
                "**/.junie/**",
                "**/vendor/**",
            ],
        },
    },
    lint: {
        ignorePatterns: [
            "vendor/**",
            "node_modules/**",
            "public/**",
            "bootstrap/ssr/**",
            "tailwind.config.js",
            "resources/js/actions/**",
            "resources/js/components/ui/*",
            "resources/js/routes/**",
            "resources/js/wayfinder/**",
        ],
        options: {
            denyWarnings: true,
            typeAware: true,
        },
    },
    fmt: {
        printWidth: 80,
        tabWidth: 4,
        singleQuote: true,
        semi: true,
        singleAttributePerLine: false,
        htmlWhitespaceSensitivity: "css",
        ignorePatterns: [
            ".github/**",
            "composer.json",
            "resources/js/components/ui/*",
            "resources/views/mail/*",
        ],
        sortTailwindcss: {
            functions: ["clsx", "cn", "cva"],
            stylesheet: "resources/css/app.css",
        },
    },
});
