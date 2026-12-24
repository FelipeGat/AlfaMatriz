# Quadro de tarefas em Rust

A aba Tarefas do AlfaMatriz, saindo do PHP por etapas. **O quadro inteiro já funciona aqui**: criar, mover,
editar, conversar, anexar, arquivar, histórico. Usa o mesmo banco, a mesma pasta de anexos e o mesmo login do
AlfaMatriz; os dois podem ficar no ar juntos. Ainda não está publicado, e a Agenda, a Central de IA, o Suporte
e o `/mcp` continuam gravando tarefa pelo PHP.

- `src/dominio.rs`, `src/regras.rs`: etapas, limite, ordem, para onde cada tarefa pode ir.
- `src/acoes.rs`, `src/conversa.rs`: tudo o que grava, com as regras do `TarefaService` e do `ChatDaTarefa`.
- `src/registro.rs`: grava como o Laravel (datas, auditoria).
- `src/sessao.rs`: lê o cookie e a sessão do Laravel. O login continua sendo do PHP.
- `src/banco.rs`, `src/detalhe.rs`: leituras. O Laravel grava hora de São Paulo sem fuso; a conversão mora aqui.
- `src/ao_vivo.rs`: avisa cada tela aberta só do que mudou, venha a mudança daqui ou do PHP.
- `src/moldura.rs`: o menu lateral e o sino, com as portas e as permissões de `layouts/navigation.blade.php`.
  As outras telas continuam no PHP: o menu leva até elas. Item novo lá precisa entrar aqui também; se esquecer,
  `comparativo/regras.php` acusa.
- `src/demo.rs`: tarefas fictícias, no volume da produção.
- `tela/`: Svelte, com as cores, as medidas, a marca e os ícones do AlfaMatriz, lidos de lá ao compilar. Compilada, vai dentro do programa.

## Rodar

Sem banco, `tarefas` sobe a demonstração em `127.0.0.1:8140`. Com o `.env` do AlfaMatriz no ambiente, sobe o
quadro de verdade (`DB_*`, `APP_KEY`, `APP_URL`, `APP_NAME`, `SESSION_*`, `FILESYSTEM_PUBLIC_ROOT`).

| Variável | Para quê |
|---|---|
| `QUADRO_PORTA`, `QUADRO_ENDERECO` | onde atender |
| `QUADRO_DEMO` | demonstração mesmo com banco no ambiente |
| `QUADRO_PIOR_CASO` | textos e números feitos para quebrar a tela |

O cookie de login vale por endereço, sem olhar a porta: o quadro precisa atender no mesmo nome do AlfaMatriz.

## Compilar e testar

Nesta ordem, da raiz do repositório (a tela vai dentro do programa):

```
testar-local node:24-trixie-slim 'bash rust/tarefas/tela/testar.sh'
testar-local --mysql rust:1.99.1-slim-trixie 'cd rust/tarefas && cargo test'
testar-local --mysql mcr.microsoft.com/playwright:v1.66.1-noble 'bash rust/tarefas/tela/testes/rodar.sh'
testar-local --mysql alfa-teste/php:8.2 'bash rust/tarefas/comparativo/regras.sh'
testar-local alfa-teste/php:8.2 'bash rust/tarefas/comparativo/mariadb.sh'
```

Os dois últimos fazem cada ação no PHP e no Rust e comparam os bancos linha por linha, em MySQL e em MariaDB
(o do staging e da produção). Regra nova no PHP: acrescente o passo em `comparativo/regras.php`.

`banco/estrutura.sql` sai das migrações do Laravel, por `banco/exportar-estrutura.sh`. Migração nova em tarefas: gere de novo.

## No servidor

`deploy/quadro/instalar.sh <115|116> <binário>` instala em `/quadro/`, dentro do endereço do sistema
(115 é a produção; 116, o staging), e volta sozinho se o serviço não responder; `--voltar` põe o
binário anterior. Com o serviço fora do ar, `/quadro/` leva ao quadro em PHP. Não mexe no menu.
