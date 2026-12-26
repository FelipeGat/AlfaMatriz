#!/bin/bash
# As duas provas no navegador, com o programa já compilado:
#   testar-local --mysql mcr.microsoft.com/playwright:v1.66.1-noble 'bash rust/tarefas/tela/testes/rodar.sh'
set -uo pipefail
cd "$(dirname "$0")/../.."
P=$PWD/target/${PROGRAMA:-debug}/tarefas
rm -rf target/prova; mkdir -p target/prova/tela/testes target/prova/banco
cp tela/testes/*.mjs target/prova/tela/testes/; cp banco/estrutura.sql target/prova/banco/
cp tela/testes/monitor-do-php.json target/prova/tela/testes/; cp -r ../../tests/Fixtures/alfamonitor target/prova/
cd target/prova/tela/testes
npm init -y > /dev/null && npm i --no-audit --no-fund playwright@1.66.1 mysql2@3 > /dev/null || exit 1
# Cada uma tem as suas portas: rodam ao mesmo tempo.
for i in 0 1 2 3; do PARTE=$i/4 node ponta.mjs "$P" ../../prints > ponta-$i.log 2>&1 & done
node navegador.mjs "$P" ../../prints > demo.log 2>&1 &
wait
grep -hv 'no ar em' ponta-*.log demo.log
! grep -q FALHOU ponta-*.log demo.log && [ "$(cat ponta-*.log demo.log | grep -c '^passou')" -ge "${TOTAL:-64}" ]
