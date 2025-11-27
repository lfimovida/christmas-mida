import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';

export default defineConfig({
    plugins: [
        laravel({
            input: 'resources/js/app.jsx',
            refresh: true,
        }),
        react(),
    ],
    base: '/app/public/build/', // Set the base path for deployment
    // Exclude docs folder from being watched during development
    server: {
        watch: {
            ignored: ['**/docs/**'],
        },
    },
});
