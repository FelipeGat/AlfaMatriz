#!/bin/bash
# Confere os tipos e monta a tela:  testar-local node:24-trixie-slim 'bash rust/tarefas/tela/testar.sh'
set -euo pipefail
cd "$(dirname "$0")"
npm ci --ignore-scripts --no-audit --no-fund > /dev/null
npm run conferir 2>&1 | grep -A3 -E 'Error|Warn|found' | cut -c1-260 || true
npm run build 2>&1 | tail -3
