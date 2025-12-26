import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';
import path from 'path';

export default defineConfig({
    plugins: [
        laravel({
            input: 'resources/js/app.jsx',
            refresh: true,
        }),
        react(),
    ],
    resolve: {
        alias: {
            '@': path.resolve(__dirname, 'resources/js'),
        },
    },
    base: '/', // Base path for routes
    build: {
        manifest: true,
        outDir: 'public/build',
        assetsDir: 'assets',
    },
    // Exclude docs folder from being watched during development
    server: {
        watch: {
            ignored: ['**/docs/**'],
        },
    },
});
