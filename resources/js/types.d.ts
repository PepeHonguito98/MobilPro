import "@inertiajs/core";

declare module "@inertiajs/core" {
    interface PageProps {
        flash: {
            success?: string | null;
            error?: string | null;
        };
        user: {
            user: {
                id: number;
                name: string;
                email: string;
            };
        } | null;
    }
}
