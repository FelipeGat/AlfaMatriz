# Tasks: apelido de cliente

- [x] T1 Conferir `docs/constitution.md` e o middleware das telas de admin do suporte; registrar a escolha no plan.
- [x] T2 Migração `suporte_cliente_apelidos` + modelo + teste da migração (SQLite e, se possível, MariaDB).
- [x] T3 `DiretorioGestor`: `apelidos()` e `indice()`; testes: acha "Solar dos Ipês", "Ipês" exato, "Palmeiras"; "Ipês" não traz cadastro parecido; mesmo apelido em dois clientes recusado.
- [x] T4 `Contexto.php`: linha do complemento (commit parcial) + teste do texto do pedido.
- [x] T5 `Pedro::pedirNoGestor`: complemento no texto do atendimento + teste; duplicata T-478 inalterada.
- [x] T6 Tela de admin (CRUD) + rotas + testes de permissão e validação.
- [x] T7 Comando `suporte:apelido` + cadastro inicial (id lido pela ponte somente leitura).
- [x] T8 Documentar em `identificacao.md` e no roteiro `validacao-em-producao.md`; ensaio com o modelo real; suíte completa.

T1: guarda da tela = `permissao:suporte,editar` na rota + `AcessoInterno::administra` no controller (mesma régua da lista de acesso interno). T7: o cadastro dos três apelidos em produção ainda não foi feito (falta o id do Parque das Castanheiras, pela ponte somente leitura). T8: ensaio com o modelo real não feito.
