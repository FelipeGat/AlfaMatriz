# Feature Specification: Alertas do Suporte WhatsApp no Telegram

**Feature**: `suporte-alertas-telegram`
**Created**: 30/11/2026
**Status**: Implementado em 30/11/2026 (`AlertasDoSuporte`), sem commit nem deploy. Decisões do Felipe na seção "Clarificações".

Pedido do Felipe em 30/11/2026, na véspera de o WhatsApp do Matriz virar o canal oficial do suporte técnico:
ser avisado no Telegram quando (1) o cliente está há mais de 1 hora sem resposta, (2) o cliente pediu um
humano, (3) há mais de 3 conversas na fila, (4) um cliente de ontem ficou sem resposta (ex.: escreveu até
17:00 e ninguém respondeu).

## Contexto — o que já existe (lido no código em 30/11/2026)

- `Transferencia::lembrarFila` (roda via `suporte:pedro`, a cada minuto) já cobra a conversa em
  `situacao = 'humano'` com `fila_desde`: sino + Telegram (`AvisoNoTelegram`, grupo de alertas do `.env`) +
  WhatsApp do responsável, a cada 15 min na 1ª hora e depois de hora em hora, **só no horário da equipe**
  (`Horario::aberto()`), por conversa de `humano`. Aviso de "prazo do WhatsApp acabou" depois de 24 h.
- `SuporteConversasController::atrasada` (15 min, `ESPERA_MINUTOS`) marca "esperando" na tela, para qualquer
  situação que não seja `gestor`, inclusive conversa **com o Pedro**.
- `IndicadoresDoDia` já conta `na_fila` e `esperando`.
- Não existe hoje: aviso por **limiar de quantidade** (item 3), aviso de **conversa de ontem** (item 4), nem
  aviso de **1 hora** para conversa que ainda está com o Pedro.

## Requirements

- **FR-001 — 1 hora sem resposta.** Conversa em que o cliente falou por último há mais de 60 min, em qualquer
  situação exceto `gestor`, com a janela do WhatsApp aberta. Um aviso por conversa e por espera (marca de
  dedupe nova, zerada quando o cliente volta a escrever), sem repetir a cada rodada.
- **FR-002 — Pediu humano.** Aviso imediato na transição para `humano` com motivo "cliente pediu um atendente"
  (`Transferencia`, linha 99–100). Hoje só há lembrete 15 min depois.
- **FR-003 — Fila acima de 3.** Mais de 3 conversas com `situacao = 'humano'` e `fila_desde` ao mesmo tempo.
  Avisa ao cruzar o limiar (4ª entrar) e de novo só se a fila esvaziar abaixo do limiar e voltar a cruzar.
- **FR-004 — Sem resposta de ontem.** Conversa cuja última mensagem do cliente foi no dia anterior e que
  continua sem resposta de pessoa nem do Pedro. Resumo único por dia, na abertura do horário da equipe,
  listando cliente e hora da última mensagem.
- **FR-005 — Canal.** Telegram do grupo de alertas já configurado (`AvisoNoTelegram`); sem configuração, só
  registra no log, como hoje. Texto com nome do cliente (não o telefone inteiro) e link para a conversa.
- **FR-006 — Horário.** Avisos 1, 2 e 3 só no horário da equipe, como o lembrete atual; o que ocorreu fora vai
  no resumo da abertura (FR-004), para não acordar ninguém.
- **FR-007 — Sem duplicar.** Conversa de `humano` já coberta pelo lembrete atual não recebe também o aviso de
  1 hora como mensagem separada: o aviso entra como um item a mais na mesma rodada.

## Clarificações (Felipe, 30/11/2026)

1. Canal: o grupo de alertas do `.env`, "para todos verem".
2. Fora do horário: só a resposta automática ao cliente e um resumo na abertura do dia. Nada à noite nem no fim de semana.
3. Fila "mais de 3": conta quem pediu uma pessoa **e** quem espera o Pedro (mais de 15 min).
4. O limite de 1 hora vale também para conversa com o Pedro — principalmente ela.

Consequências: FR-002 já existia (`Transferencia::avisarPassagem` manda ao grupo na hora da passagem); passou a calar fora do horário e a conversa entra no resumo. O resumo da abertura alcança até 72 h (a sexta à noite aparece na segunda). Marca de dedupe do aviso de 1 hora: `suporte_conversas.alerta_hora_em`; estado da fila e do resumo no cache.

## Perguntas respondidas (histórico)

1. Os avisos vão para o **grupo de alertas do `.env`** (visível a quem estiver nele) ou para o **seu Telegram
   pessoal** (bot da Central)? O pedido diz "no meu telegram".
2. O horário da equipe fica como regra (nada fora dele, tudo no resumo da manhã), ou aviso de 1 hora e de
   "pediu humano" devem sair também à noite e no fim de semana?
3. "Mais de 3 na fila" conta só quem pediu humano (`fila_desde`), ou também conversas com o Pedro esperando
   mais de 15 min?
4. O limiar de 60 min vale para conversa **com o Pedro** também, ou só com humano/na fila?

## Success Criteria

- Cada uma das quatro condições tem teste em `tests/Feature/Suporte/` com a hora fixada, cobrindo: dispara,
  não repete, zera quando o cliente é respondido, respeita o horário.
- Nenhum aviso novo duplica o lembrete atual da mesma conversa na mesma rodada.
