import inertia from '@inertiajs/vite';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { defineConfig } from 'vite';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.tsx'],
            refresh: true,
        }),
        react(),
        inertia(),
        tailwindcss(),
    ],
    server: {
        // IPv4: CSP tidak menerima alamat IPv6 seperti http://[::1]:5173, jadi CSS dev diblokir.
        host: '0.0.0.0',
        hmr: {
            host: '192.168.1.15'
        },

        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
