import { svelte, vitePreprocess } from '@sveltejs/vite-plugin-svelte';
import { defineConfig } from 'vite';

// Caminho relativo: a tela pode morar em `/quadro/` do AlfaMatriz ou na raiz de um endereço só dela.
export default defineConfig({
    base: './',
    plugins: [svelte({ preprocess: vitePreprocess() })],
    build: { target: 'es2022' },
});
