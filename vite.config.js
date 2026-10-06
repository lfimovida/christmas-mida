import { defineConfig, loadEnv } from 'vite';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';
import path from 'path';

// Get base path from environment variable, default to '/'
// This reads from .env file or process.env, and must match Laravel's BASE_PATH config
const appBasePath = process.env.BASE_PATH || loadEnv('', process.cwd(), '').BASE_PATH || '/';

// Vite base path must include /build/ because assets are served from /build/assets/
// This ensures dynamic imports in built JS files reference /build/assets/... correctly
const viteBasePath = appBasePath === '/' ? '/build/' : `${appBasePath.replace(/\/$/, '')}/build/`;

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
    base: viteBasePath, // Base path for Vite assets - must be /build/ to match asset location
    build: {
        // LF-100263: 'true' escreve em build/.vite/manifest.json; o Laravel le build/manifest.json
        manifest: 'manifest.json',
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
