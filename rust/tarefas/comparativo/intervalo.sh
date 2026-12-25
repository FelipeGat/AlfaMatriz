#!/usr/bin/env bash
# "há 2 meses", "33 minutos": a tela faz a conta sozinha, e tem de dar o mesmo texto do Carbon.
# Usa os pares que o regras.sh gravou. Roda no node:24, da raiz do repositório.
set -euo pipefail
d=$(mktemp -d); s=rust/tarefas/tela/src
cp $s/texto.ts "$d/texto.ts"
sed "s#'../texto'#'./texto.ts'#" $s/monitor/formato.ts > "$d/formato.ts"
cat > "$d/ver.mjs" <<'J'
import { readFileSync } from 'node:fs';
import { intervalo } from './formato.ts';
const { pares } = JSON.parse(readFileSync(process.argv[2]));
const ruins = pares.filter(([a, b, php]) => intervalo(a, b) !== php);
console.log(`${pares.length} intervalos, ${ruins.length} diferentes`);
for (const [a, b, php] of ruins.slice(0, 10)) console.log(a, b, 'PHP', php, '| tela', intervalo(a, b));
process.exit(ruins.length || !pares.length ? 1 : 0);
J
node --experimental-transform-types "$d/ver.mjs" rust/tarefas/target/monitor-do-php.json
