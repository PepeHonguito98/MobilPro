/// <reference types="vite/client" />
import { createInertiaApp } from "@inertiajs/react";
import { vigilarEntorno } from "@/lib/entorno";

vigilarEntorno();

createInertiaApp({
    title: (title) => `MobilPro - ${title}`,
    pages: {
        path: "./pages",
        extension: ".tsx",
    },
});
