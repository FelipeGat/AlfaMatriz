# Tarefas AlfaMatriz + Gestor - Pedro responde dúvida de uso com passo a passo e vídeo

Escopo: o Pedro reconhece a dúvida de uso de um cliente identificado, responde com o passo a passo do tutorial e manda
o vídeo lido na hora da pasta do OneDrive; o Matriz registra cada envio; o Gestor passa o vídeo à Meta sem guardar.
Fonte: [spec.md](spec.md), [plan.md](plan.md), [research.md](research.md), [data-model.md](data-model.md),
[contracts/](contracts/), [quickstart.md](quickstart.md). Criado em 26/12/2026.

**Duas travas de ordem (Constitution Check do plano):**
- FASE 4 só começa com a #763 commitada: `Pedro.php` e `Contexto.php` têm as alterações dela sem commit.
  Exceção: o pedido da equipe (4.4) foi feito por cima da #763 ainda sem commit, com o "pode implementar" do Felipe
  em 26/12/2026. Por isso o commit da #763 vem ANTES do desta frente, e o desta leva só o que mudou depois dela.
- FASE 3 só começa com `routes/api.php` do Gestor commitado pela frente `central-notificacoes-cliente`.

**Legenda de status:**
- `[ ]` Pendente
- `[~]` Em andamento
- `[x]` Concluido
- `[!]` Bloqueado

**Legenda de criticidade:**
- `[C]` Critico - Impacto financeiro direto ou bloqueante
- `[A]` Alto - Funcionalidade essencial
- `[M]` Medio - Necessario mas sem urgencia imediata

---

## FASE 1 - Base no Matriz (sem arquivos da #763)

### 1.1 Migração e modelo do envio `[A]`

Ref: data-model.md §SuporteTutorialEnvio; spec FR-011

- [x] 1.1.1 Criar a migração `suporte_tutorial_envios` com os campos, as chaves estrangeiras e os três índices do data-model, e `down()` que só apaga a tabela
- [x] 1.1.2 Criar `App\Models\SuporteTutorialEnvio` com `$fillable`, casts de data e booleano e as relações com conversa, pedido, abertura e mensagem
- [x] 1.1.3 Teste: a migração sobe e desce na suíte isolada (SQLite) sem tocar outra tabela
- [x] 1.1.4 Conferir a migração no MariaDB local (`alfamatriz-dev`, porta 3311), subindo e descendo — feito num MariaDB 10.11 descartável (a mesma imagem do `alfamatriz-dev-db`), e não no banco local, que é cópia da produção: todas as migrações, `rollback --step=1` (122 tabelas, a nova some) e de novo (123), em 26/12/2026

### 1.2 Quem recebe e como a escolha vira envio `[A]`

Ref: spec FR-003, FR-009, FR-016, FR-019, FR-021; research Decision 4, 8

- [x] 1.2.1 Criar `App\Services\Suporte\TutoriaisDoPedro::paraOPedido`: devolve `tutoriais` (sistemas, consulta, contexto) para `PELO_NOME`, `CADASTRO` e `INTERNO`, e nada para `DESCONHECIDO`
- [x] 1.2.2 Montar a `consulta` com as mensagens de entrada do atendimento de agora (`mensagensDoAtendimento`), as mais recentes primeiro, com a transcrição no lugar do áudio, até 2.000 caracteres
- [x] 1.2.3 `aceitar`: só grava envio se o código está na lista oferecida, a ação é `responder` ou `abrir_atendimento` (casa: `responder`) e o texto saiu
- [x] 1.2.4 `aceitar`: não grava outro envio do mesmo código no atendimento de agora, a não ser com `reenviar_video`, que marca `a_pedido`
- [x] 1.2.5 `linhaDoChamado`: devolve "Tutorial indicado: <código> — <título> (passo a passo e vídeo pelo WhatsApp)." para a descrição do chamado
- [x] 1.2.6 `desfecho`: grava `resolveu` ou `nao_resolveu` no último envio `enviado` sem desfecho da conversa, e calcula "sem retorno" e "aguardando" pela `SuporteAvaliacao` posterior
- [x] 1.2.7 Testes: cada nível de identificação, código fora da lista, ação não permitida, reenvio com e sem pedido, desfecho e "sem retorno" calculado

### 1.3 Repasse do vídeo ao Gestor e resultado `[A]`

Ref: contracts/gestor-enviar-video.md; contracts/runner-tutoriais.md §4; spec FR-005, FR-013, FR-014, FR-015, FR-022

- [x] 1.3.1 `CanalWhatsApp::enviarVideo`: POST multipart ao `enviar-video` do Gestor com o arquivo da requisição, `legenda`, `autor` e `chave = tut-{id}`; sem o Gestor, recusa com "sem o Gestor"
- [x] 1.3.2 Traduzir as recusas pelo `motivoDoGestor` existente, e `tempo_limite_passou`/`conversa_com_setor` passam a conversa ao Gestor como no `enviarPeloGestor`
- [x] 1.3.3 `TutoriaisDoPedro::registrarResultado`: relê o envio com trava, só `reservado` passa; sucesso cria a `SuporteMensagem` `tipo = tutorial` com o `wamid` e marca `enviado`
- [x] 1.3.4 Recusa ou `nao_enviado`: grava situação e motivo e manda ao cliente a frase curta do FR-014 (constante nova, no jeito do Pedro), quando a janela permite
- [x] 1.3.5 Garantir que o arquivo não é gravado: nenhum `store()`, e teste que compara `storage/` antes e depois
- [x] 1.3.6 Testes com `Http::fake`: sucesso, 502 `meta_recusou`, 409 `janela_fechada`, sem Gestor, e o corpo multipart com os nomes do contrato

### 1.4 Rotas do runner para os envios `[A]`

Ref: contracts/runner-tutoriais.md §3 e §4

- [x] 1.4.1 `POST suporte/tutoriais` em `routes/central-ia.php` e `SuportePedroRunnerController::tutoriais`: reserva até 3 pendentes com `lockForUpdate` e grava máquina e `reservado_em`
- [x] 1.4.2 `POST suporte/tutoriais/{envio}` e `tutorialFeito`: aceita `arquivo` (mp4, até 12 MB: o `upload_max_filesize` do Matriz em produção) ou `nao_enviado` (até 255), e chama `registrarResultado`
- [x] 1.4.3 As duas rotas passam por `maquina()` e `exigirConta()`, como as de aberturas
- [x] 1.4.4 Testes: conta que não atende (403), máquina de outra conta (404), envio já tratado (404, sem chamada ao Gestor), arquivo acima do limite ou sem os dois campos (422)

### 1.5 Prazos dos envios `[A]`

Ref: research Decision 5; spec edge cases "falha no envio" e "pedido repetido"

- [x] 1.5.1 `TutoriaisDoPedro::vencidos`: pendente sem máquina além de `suporte_pedro.reserva_segundos` vira `nao_enviado` com a frase curta ao cliente
- [x] 1.5.2 Reservado sem resultado além de `suporte_pedro.gravacao_sem_retorno_minutos` vira `falhou` "sem retorno da máquina", sem frase ao cliente
- [x] 1.5.3 Chamar `vencidos` no comando `suporte:pedro` (`app/Console/Commands/SuportePedro.php`)
- [x] 1.5.4 Testes com `Carbon::setTestNow` para os dois prazos e para o envio dentro do prazo, que não muda

---

## FASE 2 - Runner: catálogo, pedido e envio

### 2.1 Leitura do catálogo e escolha dos candidatos `[A]`

Ref: research Decision 2, 3; data-model §Tutorial; spec FR-002, FR-006, FR-016, FR-017, FR-018

- [x] 2.1.1 Criar `deploy/central-ia/tutoriais.mjs` com `lerCatalogos(raiz)`: lê `<Sistema>/Treinamento/catalogo.json` de cada subpasta que tiver, ignora entrada sem `id`, `titulo`, `status` ou `pasta`, e fica só com `aprovado` e `rascunho`
- [x] 2.1.2 Pontuação sem acento e em minúsculas sobre palavras-chave, pergunta do cliente, título e módulo; "App do aluno" só pontua quando o texto fala do app
- [x] 2.1.3 Segunda peneira: lê o `conhecimento.md` dos 10 melhores, soma as "Perguntas parecidas" e devolve até 5 com nota acima de zero, filtrados pelos sistemas quando vierem
- [x] 2.1.4 `secao(candidatos)`: monta `## TUTORIAIS EM VÍDEO` com código, sistema, módulo, título e as seções Importante, Passo a passo, Erros comuns e Quando passar para uma pessoa
- [x] 2.1.5 Prazo de 10 s para a leitura inteira; passado, ou sem a pasta, devolve a seção "nenhum disponível agora: não prometa vídeo" e lista vazia
- [x] 2.1.6 Testes com pasta fictícia em `tmpdir()` (`tools/central-ia/test-tutoriais.mjs`): o `aguardando_versao_do_app` nunca aparece, o do app só com "app", no máximo 5, filtro de sistema, pasta ausente e leitura lenta

### 2.2 Pedido e resposta com tutoriais `[A]`

Ref: contracts/runner-tutoriais.md §1 e §2

- [x] 2.2.1 `atenderSuporte`: com `job.tutoriais` e a pasta configurada, troca `⟦TUTORIAIS⟧` pela seção e manda `tutoriais` (sistema, código, título, status) no corpo da resposta
- [x] 2.2.2 Sem `job.tutoriais`, o prompt e a resposta seguem como hoje, byte a byte
- [x] 2.2.3 Testes em `tools/central-ia/test-suporte.mjs`: marcador trocado, lista no corpo, sem pasta, sem o campo no pedido

### 2.3 Envio dos vídeos pela máquina `[A]`

Ref: contracts/runner-tutoriais.md §3 e §4; research Decision 5; spec FR-005, FR-015 e edge case "tutorial sai do catálogo"

- [x] 2.3.1 `enviarTutoriais(raiz, maquina, { api, apiArquivo, log })` em `suporte.mjs`: busca os pendentes e relê o catálogo de cada um (ainda em uso? arquivo existe? até 12 MB?)
- [x] 2.3.2 Manda o `tutorial-whatsapp.mp4` pelo `apiArquivo` (campo `arquivo`) ou o `nao_enviado` com o motivo do contrato, um envio por vez, sem nova tentativa
- [x] 2.3.3 `runner.mjs`: `tutoriais: v('CENTRAL_IA_TUTORIAIS')` na config; volta de envio a cada 10 s, e já na rodada seguinte quando a resposta trouxe `tutorial: true`
- [x] 2.3.4 Testes: fora de uso não lê o mp4, arquivo ausente, grande demais, e um envio com o corpo multipart certo
- [x] 2.3.5 Documentar `CENTRAL_IA_TUTORIAIS` em `deploy/central-ia/README.md` (caminho da pasta `VIDEOS TUTORIAIS`, opcional)
- [x] 2.3.6 `tutoriais.mjs` em `Maquinas::ARQUIVOS`: sem isso o instalador não leva o módulo e o `suporte.mjs` instalado quebra ao importar (achado na implementação; o `MaquinasTest` confere)

---

## FASE 3 - Gestor: passagem do vídeo

### 3.1 Pré-requisitos no Gestor `[A]`

Ref: plan.md Constitution Check (Gestor); research "Dependências e bloqueios"

- [ ] 3.1.1 Conferir `git status` do Gestor: `routes/api.php` commitado pela `central-notificacoes-cliente`, e `IntegracaoMatriz.php`, o controller e `WhatsappPedroTest.php` sem alteração de outra sessão
- [ ] 3.1.2 Pedir ao Felipe a autorização da branch `feature/*` do Gestor, como manda o fluxo dele (Constituição V do Gestor)
- [ ] 3.1.3 Preparar o banco de teste (`./scripts/preparar-banco-teste.sh`) e rodar `WhatsappPedroTest` antes de mexer, para ter a linha de base

### 3.2 Rota, request e regra `[A]`

Ref: contracts/gestor-enviar-video.md

- [ ] 3.2.1 Criar `App\Http\Requests\IntegracaoMatriz\EnviarVideoRequest` (vídeo mp4 até 16 MB, legenda até 200, autor até 120, chave até 64), com o registro de recusa do `EnviarTextoRequest`
- [ ] 3.2.2 `IntegracaoMatriz::reservar` passa a aceitar o tipo da mensagem (texto como padrão), sem mudar o comportamento do `enviar`
- [ ] 3.2.3 `IntegracaoMatriz::enviarVideo`: mesma trava e mesma reserva do `enviar`, sem `em_resposta_a`; `enviarMidia(…, 'video', getRealPath(), legenda)`; `sent` com o wamid ou `failed`; só `ultima_msg_em` na conversa
- [ ] 3.2.4 `IntegracaoMatrizWhatsappController::enviarVideo` pelo `responder` existente, e a rota `enviar-video` no grupo das conversas em `routes/api.php`
- [ ] 3.2.5 Testes Pest em `tests/Integracao/WhatsappPedroTest.php`: 401, 404, 409 de janela e de setor, 422, 200 com a linha `tipo = video` e `midia_path` nulo, chave repetida sem segunda chamada, nada em `storage/app/public/whatsapp`

### 3.3 Contrato e QA independente `[A]`

Ref: gestor/docs/constitution.md III; memória "QA do Gestor precisa do diff em arquivo"

- [ ] 3.3.1 Acrescentar o §9 "Enviar vídeo" em `docs/specs/whatsapp-pedro/contracts/integracao-matriz.md` a partir de `contracts/gestor-enviar-video.md`, tirando a marca de proposta
- [ ] 3.3.2 Rodar a suíte do Gestor e registrar o número real de testes
- [ ] 3.3.3 Gerar `.qa-diff-pedro-tutoriais.md` com o diff e o escopo, e delegar o QA ao Copilot
- [ ] 3.3.4 Corrigir e repetir o QA até `APROVADO`; ressalva aceita vai com a razão no commit, com a seção `App: não se aplica`

---

## FASE 4 - Pedido à IA e decisão no Pedro (depois da #763)

### 4.1 Pré-requisito: #763 commitada `[A]`

Ref: docs/constitution.md "Fluxo de Desenvolvimento"; tarefa #763 do quadro

- [ ] 4.1.1 Conferir no `git status` do worktree que `Pedro.php`, `Contexto.php`, `Horario.php` e `Transferencia.php` não têm alteração sem commit
- [ ] 4.1.2 Conferir que o teste de risco fora do horário da #763 passa no commit dela (falhava em 26/12/2026, `/tmp/e2044-suporte.log`)
- [ ] 4.1.3 Rodar o filtro `Tests\Feature\Suporte` como linha de base antes de mexer

### 4.2 Pedido à IA `[A]`

Ref: spec FR-001 a FR-008, FR-010, FR-019; contracts/runner-tutoriais.md §1; research Decision 7

- [ ] 4.2.1 `Contexto`: constante `TUTORIAIS = '⟦TUTORIAIS⟧'` no prompt do cliente, só quando o pedido leva `tutoriais`
- [ ] 4.2.2 Regras: dúvida de uso e não defeito; só código da lista; passo a passo sem inventar e com o Importante; o vídeo vai em seguida, sem dizer que já foi; dois sistemas ou dúvida vaga: perguntar antes; App do aluno; não reenviar; escrever no jeito do Pedro sem copiar os "Textos para o Pedro"
- [x] 4.2.3 `promptInterno`: a seção e a regra para a casa pedir o vídeo de um tutorial (FR-019), sem chamado — `Contexto::TUTORIAIS_DA_CASA` e o marcador depois dos DADOS (26/12/2026)
- [~] 4.2.4 Bloco: `tutorial`, `reenviar_video` e `desfecho_tutorial` no exemplo do JSON e no `Contexto::ler` (código só `TutoriaisDoPedro::CODIGO`, `^[A-Z]{2,5}-[A-Z0-9]{3}$`: aceita o `GYM-M01` do app do aluno)
- [x] 4.2.5 `Contexto::mensagens`: a mensagem `tipo = tutorial` aparece no histórico como "[vídeo do tutorial X] título"
- [ ] 4.2.6 Testes: marcador e regras só com conversa identificada ou da casa; `ler` com código válido, inválido e ausente; histórico com o vídeo enviado

### 4.3 Decisão no Pedro `[A]`

Ref: spec FR-005, FR-009, FR-010, FR-012, FR-016, FR-021; quickstart cenários 1 a 4 e 9

- [~] 4.3.1 `Pedro::reservar`: acrescenta `tutoriais` com `TutoriaisDoPedro::paraOPedido` — por ora só com `contexto = casa`
- [x] 4.3.2 `SuportePedroRunnerController::resposta`: valida `tutoriais` (até 5, campos do contrato) e repassa ao `concluir`; devolve `tutorial: true` quando nasceu envio
- [~] 4.3.3 `Pedro::concluir`: depois de o texto sair, chama `aceitar` e `desfecho`; a abertura pedida na mesma resposta leva a linha do tutorial na descrição e o `abertura_id` no envio
- [x] 4.3.4 Casa: o envio nasce sem chamado; cliente não identificado: nunca nasce envio, mesmo com `tutorial` no bloco
- [ ] 4.3.5 Testes de ponta com o Gestor falso: cenários 1, 2, 3, 4 e 9 do quickstart, com nomes fictícios
- [ ] 4.3.6 Provar que os testes novos falham no código anterior (arquivo antigo por cima, rodar, restaurar conferindo o md5) e plantar um defeito por regra

### 4.4 Pedido da equipe `[A]`

Ref: spec FR-023, User Story 4 cenários 3 e 5 a 8; pedido do Felipe em 26/12/2026 (Alexandre, Rossini e Wallas)

- [x] 4.4.1 Migração `2026_12_26_120000_envio_de_tutorial_da_casa` (`da_casa`, só a coluna no `down()`) e o campo no modelo
- [x] 4.4.2 `aceitar`: a equipe recebe também `aguardando_versao_do_app`, todo envio dela é a pedido e pode repetir, nunca com outro do mesmo código a caminho
- [x] 4.4.3 `paraOPedido`: a consulta da equipe só com as 4 últimas mensagens (`CONSULTA_DA_CASA`)
- [x] 4.4.4 Falha para a equipe: a frase diz o código, o motivo e a pasta (`NAO_ENVIADO_A_CASA`), também no prazo vencido
- [x] 4.4.5 Runner: `DA_CASA`, "App do aluno" sem restrição, código citado à frente (`CITADO`), status na seção; o envio da casa aceita o que espera a versão do app (`envios.*.casa`)
- [x] 4.4.6 `AcessoInterno::oQueFaz`: o vídeo tutorial entra no que o Pedro faz pela equipe, para todo perfil
- [x] 4.4.7 Testes: 9 em `PedroTutoriaisTest` e os casos da equipe em `test-tutoriais.mjs` e `test-suporte.mjs`; os novos falham no código anterior e cada regra tem um defeito plantado que eles pegam
- [x] 4.4.8 Ensaio com o modelo real nos pedidos da equipe (pelo código, pela descrição, lista, ambíguo, sem tutorial), conferindo `tutorial` e `acao` — 26/12/2026, Sonnet, catálogo real do OneDrive (só leitura), dados fictícios: 13 de 14 respostas no 1º ensaio (7 pedidos, 2 rodadas); o "cadastrar um aluno novo" perguntou entre o GYM-004 e o JOR-001 uma vez, a regra passou a dizer que parecido de outro sistema não torna o pedido ambíguo, e no 2º ensaio (3 pedidos, 3 rodadas) os 9 de cadastro saíram certos (3 aluno → GYM-004, 3 colaborador → JOR-001, 3 "o vídeo de cadastro" perguntaram). Nenhuma resposta disse que o vídeo já tinha ido
- [~] 4.4.9 Conferir na tela do Pedro que Alexandre, Rossini e Wallas estão na lista de acesso interno, com os números passados pelo Felipe em 26/12/2026 (quem administra o Pedro; o número não vai ao Git) — 26/12/2026, só na cópia local de 21/10/2026, porque a produção não é legível pela Central: o Wallas está com o número passado; o Alexandre está com outro número, o fixo, e o celular passado não está; o Rossini não está. Falta acertar na tela do Pedro em produção

---

## FASE 5 - Registro na tela

### 5.1 Envios por tutorial na aba do Pedro `[M]`

Ref: spec User Story 3, FR-011, FR-013, SC-006

- [ ] 5.1.1 Consulta agregada por tutorial: enviados, resolveu, não resolveu, sem retorno, aguardando e falhas, com o motivo mais recente; os envios `da_casa` ficam fora (FR-023, SC-006)
- [ ] 5.1.2 Bloco "Tutoriais em vídeo" em `resources/views/suporte/pedro.blade.php` com `x-tabela` e os tokens do redesign
- [ ] 5.1.3 Conferir que a mensagem `tipo = tutorial` aparece como texto em Conversas, sem player
- [ ] 5.1.4 Testes de feature: contagens com envios fictícios e acesso só de quem já vê a aba do Suporte
- [ ] 5.1.5 Conferir a tela no tema claro e no escuro, no 8096

---

## FASE 6 - Prova antes de publicar

### 6.1 Suíte e roundtrip `[A]`

Ref: docs/constitution.md V; quickstart "Roundtrip End-to-End"

- [ ] 6.1.1 Suíte isolada inteira num worktree temporário destacado do commit, com `.env` vazio; registrar o número real de testes
- [ ] 6.1.2 `node tools/central-ia/test-suporte.mjs` verde
- [ ] 6.1.3 Roundtrip local (Matriz 8096, Gestor local, runner com cópia fictícia da pasta): capturar os corpos reais e conferir campo a campo com os dois contratos
- [ ] 6.1.4 Conferir que nenhum arquivo de vídeo ficou em disco no Matriz nem no Gestor depois do roundtrip

### 6.2 Ensaio com o modelo real `[A]`

Ref: spec SC-001, SC-003; quickstart "Ensaio com o modelo real"; POP do Pedro

- [ ] 6.2.1 Montar as 20 perguntas fictícias (10 com tutorial, 5 sem, 5 ambíguas, incluindo cliente com dois sistemas) e gerar os pedidos num teste temporário
- [ ] 6.2.2 Rodar 2 a 3 rodadas com o binário `claude --model sonnet`, sem ferramentas, conferindo `acao` e `tutorial` devolvidos
- [ ] 6.2.3 Conferir em 10 respostas que todos os passos batem com o `conhecimento.md` e que o texto cabe em 1.500 caracteres
- [ ] 6.2.4 Abaixo da meta: ajustar pontuação ou regra e repetir; no fim, apagar o teste temporário

### 6.3 Documentação `[M]`

Ref: research "Dependências e bloqueios"; spec FR-005

- [ ] 6.3.1 Propor ao Felipe o texto novo da regra 1 do roteiro na pasta do OneDrive (rascunho também sai) e só gravar com o "sim" dele
- [ ] 6.3.2 Roteiro do teste pelo número interno em `docs/specs/suporte-pedro-whatsapp/validacao-em-producao.md`
- [ ] 6.3.3 Citar esta feature em `docs/specs/suporte-pedro-whatsapp/spec.md` onde ela descreve o que o Pedro manda

---

## FASE 7 - Publicação (só com autorização do Felipe)

### 7.1 Gestor no ar `[A]`

Ref: research Decision 9; memória "Permissões em modo auto" (gestor-publicar-main.sh)

- [ ] 7.1.1 Commit autorizado no Gestor, com QA `APROVADO` e a seção `App:`
- [ ] 7.1.2 Publicar pelo fluxo do Gestor com autorização pontual
- [ ] 7.1.3 Conferir que `enviar-video` responde 401 sem o segredo

### 7.2 Runner instalado `[A]`

Ref: docs/constitution.md V ("processo longo só conta depois de reiniciado e observado")

- [ ] 7.2.1 Pôr `CENTRAL_IA_TUTORIAIS` na configuração do runner desta máquina, sem abrir nem imprimir o arquivo de token
- [ ] 7.2.2 Antes do instalador: comparar o servido com o instalado e ver quantos pedidos estão em curso
- [ ] 7.2.3 Rodar o instalador com a fila ociosa e conferir no log a primeira leitura do catálogo

### 7.3 Matriz no ar `[A]`

Ref: memória "Quem publica o Matriz é o worktree alfamatriz-felipe-central-ia"

- [ ] 7.3.1 Commit autorizado e separado das outras frentes, com a marca da tarefa do quadro
- [ ] 7.3.2 `matriz-publicar.sh --conferir` e a publicação autorizada; conferir a migração em produção e o `/healthz`
- [ ] 7.3.3 Conferir que `suporte/tutoriais` responde 200 vazio à máquina

### 7.4 Teste em produção `[A]`

Ref: quickstart "Em produção"; spec User Story 4

- [ ] 7.4.1 Do número interno, pedir o vídeo de um tutorial aprovado e conferir passo a passo, vídeo, registro e a mensagem na tela
- [ ] 7.4.2 Com número e cadastro de teste, fazer uma dúvida de uso e conferir o chamado com a linha do tutorial; encerrar o chamado depois
- [ ] 7.4.3 Relatar ao Felipe o resultado, com o que não foi verificado

---

## Matriz de Dependencias

```mermaid
flowchart TD
    F1[Fase 1 - Base no Matriz]
    F2[Fase 2 - Runner]
    F3[Fase 3 - Gestor: passagem do vídeo]
    F4[Fase 4 - Pedido à IA e decisão]
    F5[Fase 5 - Registro na tela]
    F6[Fase 6 - Prova]
    F7[Fase 7 - Publicação]
    T763{{#763 commitada}}
    NOTIF{{routes/api.php do Gestor commitado}}

    F1 --> F2
    F1 --> F4
    T763 --> F4
    NOTIF --> F3
    F1 --> F5
    F2 --> F6
    F3 --> F6
    F4 --> F6
    F5 --> F6
    F6 --> F7
```

A FASE 2 e a FASE 3 podem correr em paralelo depois da FASE 1; a FASE 3 depende só da trava do Gestor, porque o
Matriz testa contra o Gestor falso.

## Resumo Quantitativo

| Fase | Tarefas | Subtarefas | Criticidade |
|------|---------|------------|-------------|
| 1 - Base no Matriz | 5 | 25 | A |
| 2 - Runner | 3 | 15 | A |
| 3 - Gestor: passagem do vídeo | 3 | 12 | A |
| 4 - Pedido à IA e decisão | 4 | 24 | A |
| 5 - Registro na tela | 1 | 5 | M |
| 6 - Prova | 3 | 11 | A, M |
| 7 - Publicação | 4 | 12 | A |
| **Total** | **23** | **104** | - |

## Escopo Coberto

| Item | Descricao | Fase |
|------|-----------|------|
| FR-001, FR-002, FR-004, FR-007, FR-008 | Dúvida de uso, escolha pelo sentido, passo a passo sem inventar, perguntar na dúvida, sem tutorial segue o normal | 2, 4 |
| FR-003 | Só cliente identificado, do sistema da dúvida | 1, 4 |
| FR-005, FR-006 | Texto e vídeo para aprovado e rascunho; nunca aguardando versão do app | 2, 4 |
| FR-009, FR-010 | Não reenviar no atendimento; não resolveu segue o normal com o tutorial no resumo | 1, 4 |
| FR-011, FR-012, FR-013 | Registro do envio, desfecho e a mensagem na conversa | 1, 4, 5 |
| FR-014, FR-015 | Frase curta na falha; resultado repetido não manda dois | 1, 2, 3 |
| FR-016, FR-017, FR-018 | No máximo 5 candidatos; leitura na hora do OneDrive; mudança vale na pergunta seguinte | 2 |
| FR-019, FR-023 | A equipe pede o vídeo, sem chamado, também o que espera a versão do app | 4, 7 |
| FR-020 | Sem serviço pago nem credencial nova no Git | 2, 7 |
| FR-021 | Chamado em toda dúvida de uso, com o tutorial indicado | 4 |
| FR-022 | Gestor só como passagem, sem guardar o vídeo | 1, 3 |
| SC-001 a SC-006 | Ensaio, registro, tempo e relatório por tutorial | 5, 6, 7 |

## Escopo Excluido

| Item | Descricao | Motivo |
|------|-----------|--------|
| Tirar o número do Gestor | Ligar o modo direto do Matriz com a Meta e mudar o menu do financeiro e do comercial | Frente própria (decisão de 26/12/2026) |
| Catálogo do AlfaControl e do AlfaHealth | Vídeos desses sistemas | Não existem em 26/12/2026; dúvida deles segue o atendimento normal (FR-021) |
| Reenvio automático | Tentar de novo um vídeo que falhou | A spec manda não tentar sozinho (edge case) |
| Tocar o vídeo na tela do Matriz | Player na conversa | Sem cópia guardada (FR-017) |
| Tutorial em `aguardando_versao_do_app` | Texto ou vídeo | FR-006 |
| Andamento no Gestor dizendo que o vídeo saiu | Segunda gravação pela ponte | research Decision 8: o resultado fica no Matriz |
