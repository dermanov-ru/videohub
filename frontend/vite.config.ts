import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';
import { fileURLToPath, URL } from 'node:url';

export default defineConfig({
  plugins: [vue()],
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./src', import.meta.url)),
    },
  },
  server: {
    port: 5173,
    strictPort: true,
    proxy: {
      '/api': { target: 'http://127.0.0.1:8080', changeOrigin: true },
      '/storage': { target: 'http://127.0.0.1:8080', changeOrigin: true },
      '/upload_register.php': { target: 'http://127.0.0.1:8080', changeOrigin: true },
      '/view.php': { target: 'http://127.0.0.1:8080', changeOrigin: true },
      '/status.php': { target: 'http://127.0.0.1:8080', changeOrigin: true },
      '/health.php': { target: 'http://127.0.0.1:8080', changeOrigin: true },
    },
  },
  build: {
    outDir: '../public',
    emptyOutDir: false,
    assetsDir: 'vite',
  },
});
