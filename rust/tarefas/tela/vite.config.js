import { readFileSync } from 'node:fs';
import { svelte, vitePreprocess } from '@sveltejs/vite-plugin-svelte';
import { defineConfig } from 'vite';

/** Os desenhos do menu e dos avisos são os do AlfaMatriz, lidos de lá: ícone novo lá aparece aqui. */
const icones = {
    name: 'icones-do-alfamatriz',
    resolveId: (id) => (id === 'virtual:icones' ? '\0icones' : undefined),
    load(id) {
        if (id !== '\0icones') return;
        const blade = readFileSync(new URL('../../../resources/views/components/nav-icon.blade.php', import.meta.url), 'utf8');
        const achados = Object.fromEntries([...blade.matchAll(/^\s+'([a-z0-9-]+)' => '([^']+)'/gm)].map((m) => [m[1], m[2]]));
        if (!achados.tag || !achados.bell) throw new Error('não achei os ícones em nav-icon.blade.php');
        return `export default ${JSON.stringify(achados)}`;
    },
};

// Caminho relativo: a tela pode morar em `/quadro/` do AlfaMatriz ou na raiz de um endereço só dela.
export default defineConfig({
    base: './',
    plugins: [icones, svelte({ preprocess: vitePreprocess() })],
    build: { target: 'es2022' },
});
