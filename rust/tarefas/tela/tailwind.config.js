// As cores, letras e medidas são as do AlfaMatriz, importadas de lá, e não copiadas:
// mudou no sistema, muda aqui.
import doSistema from '../../../tailwind.config.js';

export default { ...doSistema, content: ['./index.html', './src/**/*.{svelte,ts}'] };
