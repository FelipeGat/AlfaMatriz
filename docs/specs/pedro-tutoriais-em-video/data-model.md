# Data Model: Pedro responde dúvida de uso com passo a passo e vídeo

**Feature**: `pedro-tutoriais-em-video` | **Data**: 26/12/2026 | **Plano**: [plan.md](plan.md)

Uma tabela nova no Matriz. Nenhuma tabela nova no Gestor. O Tutorial não é tabela: é lido da pasta do OneDrive a cada
pedido (FR-017).

## Entity: Tutorial (não persistido)

Lido pelo runner de `<CENTRAL_IA_TUTORIAIS>/<Sistema>/Treinamento/catalogo.json` e da pasta de cada tutorial. Campos
conferidos no `catalogo.json` do AlfaGym (atualizado em 25/12/2026) e no `GYM-004/conhecimento.md`.

| Campo | Origem | Uso |
|-------|--------|-----|
| sistema | `catalogo.json` → `sistema` ("AlfaGym", "AlfaJornada") | Filtro pelo sistema do cliente |
| codigo | `tutoriais[].id` ("GYM-004") | O que a IA devolve; chave do envio |
| modulo | `tutoriais[].modulo` | "App do aluno" só para pergunta do app (FR-002) |
| titulo | `tutoriais[].titulo` | Pontuação, legenda, registro |
| pergunta_do_cliente | `tutoriais[].pergunta_do_cliente` | Pontuação |
| palavras_chave | `tutoriais[].palavras_chave` | Pontuação |
| status | `tutoriais[].status`: `aprovado`, `rascunho`, `aguardando_versao_do_app` | Usável = `aprovado` ou `rascunho` (FR-005, FR-006) |
| pasta | `tutoriais[].pasta` | Pasta do tutorial, relativa a `Treinamento/` |
| perguntas parecidas | `conhecimento.md`, seção "Perguntas parecidas" | Segunda peneira |
| importante, passo a passo, erros comuns, quando passar a uma pessoa | `conhecimento.md`, seções de mesmo nome | Vão ao prompt (FR-004, FR-010) |
| vídeo | `<pasta>/tutorial-whatsapp.mp4` | Enviado (FR-005) |

**Regra de uso**: só `aprovado` ou `rascunho`, com o `tutorial-whatsapp.mp4` presente e com até 12 MB (o
`upload_max_filesize = 12M` do Matriz em produção, `deploy/php-alfamatriz.ini`, abaixo dos 16 MB do
`IntegracaoMatriz::MIDIA_MAXIMA` do Gestor). Os maiores medidos em 26/12/2026: 964.471 bytes (AlfaGym) e 750.097
bytes (AlfaJornada).

## Entity: SuporteTutorialEnvio (tabela `suporte_tutorial_envios`, nova)

Um vídeo que o Pedro decidiu mandar numa conversa (FR-011).

| Campo | Tipo | Constraints | Descrição |
|-------|------|-------------|-----------|
| id | bigint | PK | Também compõe a chave de idempotência no Gestor (`tut-{id}`) |
| conversa_id | bigint | FK `suporte_conversas`, cascade | A conversa |
| pedido_id | bigint | FK `suporte_pedidos`, null on delete, nullable | A resposta do Pedro que escolheu o tutorial |
| abertura_id | bigint | FK `suporte_gestor_aberturas`, null on delete, nullable | O chamado pedido na mesma resposta (FR-021), quando houver |
| sistema | string(40) | not null | "AlfaGym" |
| codigo | string(20) | not null | "GYM-004" |
| titulo | string(160) | not null | Título do catálogo na hora da escolha |
| status_no_catalogo | string(30) | not null | `aprovado` ou `rascunho`, na hora da escolha; para a equipe, também `aguardando_versao_do_app` (FR-023) |
| a_pedido | boolean | default false | O cliente pediu o vídeo de novo (FR-009, edge case); todo envio da equipe é a pedido |
| da_casa | boolean | default false | Pedido de alguém da lista de acesso interno (FR-023). Fica fora da conta do que resolve para o cliente (SC-006) e diz à máquina que o "aguardando versão do app" também sai. Migração `2026_12_26_120000_envio_de_tutorial_da_casa`, 26/12/2026 |
| situacao | string(20) | not null, default `pendente` | Ver transições |
| motivo | string(255) | nullable | Por que falhou ou não foi enviado |
| maquina | string(64) | nullable | Runner que reservou |
| reservado_em | timestamp | nullable | |
| enviado_em | timestamp | nullable | Quando o Gestor confirmou |
| mensagem_id | bigint | FK `suporte_mensagens`, null on delete, nullable | A mensagem `tipo = tutorial` na conversa (FR-013) |
| desfecho | string(20) | nullable | `resolveu` ou `nao_resolveu` (FR-012) |
| desfecho_em | timestamp | nullable | |
| created_at, updated_at | timestamps | | |

**Índices**: (`situacao`, `id`) para a fila da máquina; (`conversa_id`, `codigo`) para o "já enviado neste
atendimento" (FR-009); (`codigo`, `situacao`) para o relatório por tutorial (SC-006).

**Migração**: aditiva, com `down()` que só apaga a tabela (a da `da_casa`, que só apaga a coluna); roda em MariaDB e em SQLite (Constituição V). Nenhum dado
de produção é alterado.

### State transitions

```text
pendente ──(máquina reserva)──> reservado ──(Gestor confirma)──> enviado ──(cliente responde)──> desfecho preenchido
   │                               │
   │                               ├──(Gestor/Meta recusa)──> falhou      (frase curta ao cliente, FR-014)
   │                               ├──(máquina: fora de uso / sem arquivo)──> nao_enviado (frase curta ao cliente)
   │                               ├──(conversa já com uma pessoa ou no Gestor)──> nao_enviado (sem frase)
   │                               └──(10 min sem resultado)──> falhou "sem retorno da máquina" (sem frase)
   └──(120 s sem máquina)──> nao_enviado "nenhuma máquina pegou o envio" (frase curta ao cliente)
```

- O resultado só é aceito de envio `reservado` (FR-015). Segunda chamada com o mesmo id: 404, nada é enviado.
- Janela de 24 h fechada (aqui ou no Gestor): `falhou`, sem tentar a frase, que também seria recusada.
- O mesmo código não ganha envio novo no atendimento, nem depois de `falhou` ou `nao_enviado`: só com
  `reenviar_video` (o cliente pediu), e nunca com outro ainda `pendente` ou `reservado` (FR-009; a spec manda não
  tentar de novo sozinho).
- **"Sem retorno"** é calculado, não gravado: `situacao = enviado`, `desfecho` nulo e uma `SuporteAvaliacao` da
  conversa criada depois de `enviado_em` (mesma marca de `SuporteConversa::fimDoAtendimentoAnterior`). Sem
  avaliação posterior, o desfecho está "aguardando".

### Relationships

- `SuporteConversa` 1—N `SuporteTutorialEnvio`
- `SuportePedido` 1—N `SuporteTutorialEnvio` (na prática, 0 ou 1)
- `SuporteGestorAbertura` 1—N `SuporteTutorialEnvio` (0 ou 1)
- `SuporteTutorialEnvio` 1—0..1 `SuporteMensagem`

## Entity: SuporteMensagem (existente, sem migração)

Novo valor de `tipo`: `tutorial` (a coluna é texto livre, até 20 caracteres, como `image`, `audio`, `video`).

| Campo | Valor no envio de tutorial |
|-------|----------------------------|
| direcao | `pedro` |
| tipo | `tutorial` |
| texto | `[vídeo do tutorial GYM-004] Cadastrar um novo aluno` |
| wamid | o que o Gestor devolver |
| status | `enviada` |

A tela da conversa mostra `tipo = tutorial` como texto (não há cópia do vídeo para tocar), e o mesmo texto entra no
histórico do prompt (`Contexto::mensagens`).

## Bloco do Pedro (`<<<PEDRO … PEDRO>>>`, existente): campos novos

| Campo | Valores | Lido por |
|-------|---------|----------|
| tutorial | código de um item de `## TUTORIAIS EM VÍDEO`, ou `null` | `Contexto::ler` (só `TutoriaisDoPedro::CODIGO`, `^[A-Z]{2,5}-[A-Z0-9]{3}$`, em maiúsculas: "gym-004" vale como "GYM-004"); `Pedro::concluir` confere contra a lista oferecida. No pedido da equipe desde 26/12/2026 (FR-023) |
| reenviar_video | `true` só quando o cliente pediu o vídeo de novo | `Pedro::concluir` (FR-009) |
| desfecho_tutorial | `resolveu`, `nao_resolveu` ou `null` | `Pedro::concluir`: grava no último envio `enviado` sem desfecho da conversa |

## Gestor: `whatsapp_mensagens` (existente, sem migração)

A rota nova grava uma linha como o `enviar` de texto (`IntegracaoMatriz::reservar`), com `tipo = video`, `texto` =
legenda, `midia_path` nulo (nada guardado), `autor_externo = "Pedro (assistente)"`, `matriz_chave = tut-{id}` e
`status` `pending` → `sent` ou `failed`.
