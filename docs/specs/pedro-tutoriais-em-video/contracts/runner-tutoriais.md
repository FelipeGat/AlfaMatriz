# Contrato: tutoriais entre o runner e o Matriz

**Feature**: `pedro-tutoriais-em-video` | **Data**: 26/12/2026

As rotas existentes foram conferidas em `routes/central-ia.php` e `SuportePedroRunnerController` em 26/12/2026.
§3 e §4 e o lado do runner de §1 e §2 estão implementados (FASES 1 e 2, 26/12/2026, sem commit nem publicação) e
testados em `tests/Feature/Suporte/PedroTutoriaisTest.php`, `tools/central-ia/test-tutoriais.mjs` e
`tools/central-ia/test-suporte.mjs`. O lado do Matriz de §1 e §2 (`Pedro::reservar`, `resposta`) está implementado
para a equipe (FR-023, 26/12/2026, sem commit): só o pedido com `contexto = casa` leva o campo por ora. O do
cliente continua `[PROPOSTA]`, da FASE 4.

Correções da implementação: o código aceita `GYM-M01` (os 17 do app do aluno no catálogo de 26/12/2026 têm letra);
o vídeo vai até 12 MB, o `upload_max_filesize = 12M` do Matriz em produção (`deploy/php-alfamatriz.ini`), e não 16.

Todas ficam no grupo `api/central-ia/runner` (`auth:sanctum`, `abilities:central-ia-runner`,
`throttle:120,1,central-ia-runner`), recebem `maquina` (runner da própria conta, `SuportePedroRunnerController::maquina`)
e só atendem a conta do Pedro (`exigirConta`: `services.suporte_pedro.conta`).

## 1. Próximo pedido — `POST suporte/proxima` (existente; campo novo na resposta)

A resposta 200 de hoje (`Pedro::reservar`: `id`, `agente`, `modelo`, `prompt`, `imagens`, `audios`, `videos`) ganha:

| Field | Type | Quando | Descrição |
|-------|------|--------|-----------|
| tutoriais | object ou ausente | Conversa identificada (`PELO_NOME`, `CADASTRO`) ou da casa (`INTERNO`); ausente com `DESCONHECIDO` | O que o runner precisa para escolher |
| tutoriais.sistemas | list<string> ou null | Lista só com `CADASTRO` (sistemas ativos do cliente); `null` nos outros | Filtro de sistema (FR-003, FR-016) |
| tutoriais.consulta | string (até 2.000) | Sempre que `tutoriais` vai | As mensagens de entrada do atendimento de agora, as mais recentes primeiro, com transcrição no lugar do áudio |
| tutoriais.contexto | `cliente` ou `casa` | Sempre que `tutoriais` vai | Casa só recebe quando pede (FR-019, FR-023). O runner repassa à escolha; valor desconhecido vale como `cliente`, o mais restrito |
| tutoriais.consulta (casa) | string | `contexto = casa` | Só as 4 últimas mensagens de entrada (`TutoriaisDoPedro::CONSULTA_DA_CASA`): a conversa da equipe quase nunca se encerra |

O `prompt` traz o marcador `⟦TUTORIAIS⟧` na posição da seção. Sem o campo `tutoriais`, o prompt não traz o marcador.

### O que o runner faz com isso

- Sem `CENTRAL_IA_TUTORIAIS`, sem a pasta, ou leitura acima de 10 s: troca o marcador por
  `## TUTORIAIS EM VÍDEO\n- (nenhum disponível agora: não prometa vídeo)` e devolve lista vazia.
- Com candidatos: troca por `## TUTORIAIS EM VÍDEO` com até 5 itens, cada um com código, sistema, módulo, título e
  as seções "Importante", "Passo a passo", "Erros comuns" e "Quando passar para uma pessoa" do `conhecimento.md`.
- Sem candidato com nota: `## TUTORIAIS EM VÍDEO\n- (nenhum serve a esta mensagem)`.
- `contexto = casa` (FR-023): lê também `aguardando_versao_do_app` (`DA_CASA`), não restringe o "App do aluno", e
  cada item ganha ` · Status: <status>` na linha do sistema. Para os dois contextos, o código citado na consulta
  ("GYM-004", "gym 004", "GYM004") passa à frente (`CITADO`).

## 2. Resposta — `POST suporte/{pedido}/resposta` (existente; campo novo no corpo)

Corpo de hoje: `texto`, `erro`, `transcricoes`. Ganha:

| Field | Type | Required | Validation |
|-------|------|----------|------------|
| tutoriais | list | no | até 5 itens |
| tutoriais.*.sistema | string | yes | até 40 |
| tutoriais.*.codigo | string | yes | `^[A-Z]{2,5}-[A-Z0-9]{3}$` (`TutoriaisDoPedro::CODIGO`) |
| tutoriais.*.titulo | string | yes | até 160 |
| tutoriais.*.status | string | yes | `aprovado`, `rascunho` ou `aguardando_versao_do_app` (`TutoriaisDoPedro::STATUS_DA_CASA`); quem decide se o status vale para a conversa é o `aceitar` |

O `Pedro::concluir` recebe a lista e só aceita o `tutorial` do bloco que estiver nela (FR-016). A lista não é gravada:
o que fica é o envio.

Resposta 200 de hoje (`{"ok": true}`) ganha `"tutorial": true` quando a resposta gerou envio pendente, para o
runner buscar já (SC-004).

## 3. Envios pendentes — `POST suporte/tutoriais` (nova)

### Request

| Field | Type | Required | Validation |
|-------|------|----------|------------|
| maquina | string | yes | runner da conta |

### Response (200)

Reserva até 3 envios `pendente` (ordem de `id`, com `lockForUpdate`, como `aberturas`) e os devolve:

| Field | Type | Description |
|-------|------|-------------|
| envios | list | |
| envios.*.id | int | Id do envio |
| envios.*.sistema | string | "AlfaGym" |
| envios.*.codigo | string | "GYM-004" |
| envios.*.titulo | string | Título gravado na escolha |
| envios.*.casa | bool | Pedido da equipe (`da_casa`, FR-023): o runner aceita também `aguardando_versao_do_app` ao reler o catálogo. Sem o campo, vale a regra do cliente |

### Error Responses

| Status | Descrição |
|--------|-----------|
| 403 | Conta que não atende o suporte, ou conta inativa |
| 404 | Máquina que não é desta conta |

## 4. Resultado de um envio — `POST suporte/tutoriais/{envio}` (nova)

`multipart/form-data` quando há vídeo (`apiArquivo` do runner, campo `arquivo`); JSON quando não há.

### Request

| Field | Type | Required | Validation |
|-------|------|----------|------------|
| maquina | string | yes | runner da conta |
| arquivo | file | um dos dois, nunca os dois | `mimetypes:video/mp4`, até 12 MB (`TutoriaisDoPedro::ARQUIVO_MAXIMO_KB`) |
| nao_enviado | string | um dos dois | até 255: `fora de uso no catálogo`, `arquivo ausente`, `arquivo grande demais`, `pasta fora do alcance` |

### Response (200)

| Field | Type | Description |
|-------|------|-------------|
| ok | bool | `true` quando chegou à Meta |
| situacao | string | `enviado`, `falhou` ou `nao_enviado` |

### Error Responses

| Status | Descrição |
|--------|-----------|
| 404 | Envio que não está `reservado` (já tratado, vencido ou inexistente): nada é enviado (FR-015) |
| 403 / 404 | Conta ou máquina, como nas outras rotas |
| 422 | Sem `arquivo` nem `nao_enviado`, os dois juntos, ou arquivo inválido |

### O que o Matriz faz

1. Relê o envio com trava; só `reservado` passa. Conversa que já está com uma pessoa ou com o Gestor: `nao_enviado`
   ("a conversa saiu do Pedro antes do vídeo"), sem chamar o Gestor e sem frase.
2. Com `nao_enviado`: grava a situação e o motivo, e manda ao cliente a frase curta do FR-014.
3. Com `arquivo`: `CanalWhatsApp::enviarVideo` repassa ao Gestor (contrato `gestor-enviar-video.md`) com
   `chave = tut-{id}` e legenda `Vídeo: <título>`. Sem o Gestor (`viaGestor()` falso), `nao_enviado` com
   "sem o Gestor".
4. Sucesso: cria a `SuporteMensagem` `tipo = tutorial` com o `wamid`, e o envio fica `enviado`. Recusa: `falhou`
   com o motivo (`CanalWhatsApp::motivoDoGestor`) e a frase curta ao cliente, quando a janela ainda permite.
   Janela fechada aqui não chega a chamar o Gestor. `tempo_limite_passou` e `conversa_com_setor` passam a conversa
   ao Gestor, como no texto.
5. O arquivo da requisição não é gravado: o PHP o apaga ao fim da requisição.
