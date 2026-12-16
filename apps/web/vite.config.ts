import { fileURLToPath, URL } from 'node:url'
import { resolve } from 'node:path'
import vue from '@vitejs/plugin-vue'
import vueDevTools from 'vite-plugin-vue-devtools'
import { defineConfig } from 'vitest/config'

// O SPA fala apenas com a API Laravel. Em desenvolvimento, /api é encaminhado ao `php artisan serve`.
export default defineConfig({
  devtools: { apply: 'serve' },
  plugins: [vueDevTools(), vue()],
  resolve: {
    alias: { '@': fileURLToPath(new URL('./src', import.meta.url)) },
  },
  server: {
    port: 5173,
    proxy: {
      '/api': { target: process.env.VITE_DEV_API_TARGET ?? 'http://127.0.0.1:8000', changeOrigin: false },
      // tempo real (ADR-0028): o WebSocket do Reverb passa pelo proxy de borda do Compose (/ws/app/*), que tira o prefixo.
      // Com a API fora do Compose (php artisan serve), aponte direto o Reverb: VITE_DEV_WS_TARGET=http://127.0.0.1:8080
      '/ws': process.env.VITE_DEV_WS_TARGET
        ? { target: process.env.VITE_DEV_WS_TARGET, changeOrigin: false, ws: true, rewrite: (path: string) => path.replace(/^\/ws/, '') }
        : { target: process.env.VITE_DEV_API_TARGET ?? 'http://127.0.0.1:8000', changeOrigin: false, ws: true },
    },
  },
  css: {
    preprocessorOptions: {
      // Bootstrap 5.3 ainda usa @import/funções globais do Sass (necessário para o Form.io).
      scss: { quietDeps: true, silenceDeprecations: ['import', 'global-builtin', 'color-functions', 'if-function'] },
    },
  },
  build: {
    chunkSizeWarningLimit: 4000,
    rollupOptions: {
      input: {
        main: resolve(fileURLToPath(new URL('.', import.meta.url)), 'index.html'),
        swagger: resolve(fileURLToPath(new URL('.', import.meta.url)), 'swagger.html'),
        redirect: resolve(fileURLToPath(new URL('.', import.meta.url)), 'redirect.html'),
      },
    },
  },
  test: {
    environment: 'jsdom',
    // montar o construtor do Form.io, o bpmn-js e telas do PrimeVue no jsdom leva de 5 a 11 s numa máquina carregada,
    // e quais testes passam de 5 s muda a cada rodada; o limite padrão de 5 s derrubava a suíte só por lentidão
    testTimeout: 30_000,
    hookTimeout: 30_000,
  },
})
