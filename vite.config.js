import { defineConfig, loadEnv } from 'vite';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';
import path from 'path';

// Get base path from environment variable, default to '/'
// This reads from .env file or process.env, and must match Laravel's BASE_PATH config
const basePath = process.env.BASE_PATH || loadEnv('', process.cwd(), '').BASE_PATH || '/';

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
    base: basePath, // Base path for routes - must match Laravel's BASE_PATH config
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
