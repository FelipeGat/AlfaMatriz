# Research: Pedro responde dúvida de uso com passo a passo e vídeo

**Feature**: `pedro-tutoriais-em-video` | **Data**: 26/12/2026 | **Spec**: [spec.md](spec.md)

Fontes conferidas nesta data: worktree `alfamatriz-felipe-central-ia` (HEAD `2f22c52`, com as alterações sem commit
da #763), checkout `gestor` (HEAD `2c94bf6f`, com alterações sem commit de outras frentes) e a pasta
`VIDEOS TUTORIAIS` pelo espelho do OneDrive em `/mnt/c`.

## Decision 1: o vídeo passa pelo Matriz e pelo Gestor, sem ficar em nenhum dos dois

**Decision**: a máquina do Felipe (runner, que enxerga o OneDrive) manda o `tutorial-whatsapp.mp4` ao Matriz numa
rota do runner; o Matriz repassa, na mesma requisição, a uma rota nova do Gestor
(`POST /api/integracao/matriz/whatsapp/conversas/{conversa}/enviar-video`); o Gestor chama o
`WhatsAppCloudService::enviarMidia` com o arquivo temporário da requisição. O PHP apaga o temporário ao fim de cada
requisição; nenhum dos dois grava o vídeo em disco nem em banco.

**Rationale**:
- Decisão do Felipe em 26/12/2026 (FR-022): Gestor só como passagem.
- O token da Meta e o número 4042-4157 estão no Gestor; o Matriz já fala com ele pela integração
  (`CanalWhatsApp::pedirAoGestor`, segredo `services.suporte_gestor.token`). O runner não tem credencial do Gestor
  e continua sem ter: uma credencial a menos nesta máquina (FR-020).
- `enviarMidia` já aceita `video` e um caminho local (`WhatsAppCloudService.php:65`), e faz o upload à Meta
  (`uploadMidia`). Falta só a porta.
- O Matriz continua sendo quem registra a mensagem na conversa (FR-013) e quem decide se o envio vale.
- Limites de corpo conferidos: Matriz em produção `client_max_body_size 20M` (`deploy/nginx-alfamatriz.conf:31`),
  `upload_max_filesize = 12M` (`deploy/php-alfamatriz.ini:20`); Gestor `client_max_body_size 20M`
  (`nginx/nginx.conf:29`), `upload_max_filesize = 20M` (`php/php.ini:4`). O maior `tutorial-whatsapp.mp4` tem
  964.471 bytes (AlfaGym; AlfaJornada: 750.097), medido em 26/12/2026.

**Alternatives considered**:
- *Runner direto ao Gestor pela ponte* (`run_prod.py`, como `gravarNoGestor`): rejeitada. A ponte roda um script por
  vez (`naPonte`), o vídeo iria em base64 dentro do script, e o envio sairia por fora do portão da integração
  (conversa com o Pedro, janela de 24 h, chave).
- *Runner direto ao Gestor por HTTP*: rejeitada. Exige pôr o segredo da integração nesta máquina, e o Matriz
  deixaria de ver o envio para registrar.
- *Matriz direto à Meta com o mesmo token* (opção c): não escolhida pelo Felipe.
- *Gestor busca o vídeo por URL no Matriz*: exige o Matriz guardar o arquivo, contra o FR-017.

## Decision 2: o catálogo é lido pelo runner, a cada pedido, e entra no prompt por um marcador

**Decision**: o Matriz põe o marcador `⟦TUTORIAIS⟧` no prompt e manda no pedido (`suporte/proxima`) o que o runner
precisa para escolher: os sistemas do cliente (ou `null`) e o texto das mensagens recentes. O runner lê os
`catalogo.json` da pasta configurada em `CENTRAL_IA_TUTORIAIS`, escolhe até 5 candidatos, lê o `conhecimento.md`
deles e troca o marcador pela seção `## TUTORIAIS EM VÍDEO`. Na resposta (`suporte/{pedido}/resposta`) o runner
devolve a lista oferecida, e o Matriz só aceita um código dessa lista.

**Rationale**:
- É o mesmo caminho dos áudios e vídeos do cliente: o Matriz marca (`⟦AUDIO:id⟧`, `⟦VIDEO:id⟧`,
  `Contexto::AUDIO`), o runner preenche (`suporte.mjs:111-119`).
- O servidor não enxerga o OneDrive; o runner enxerga. Ler na hora atende FR-017 e FR-018 sem cópia.
- O Matriz guarda a autoridade: quem decide se o tutorial vale é o `Pedro::concluir`, com a lista que o runner
  ofereceu (FR-016: a IA só escolhe da lista).
- Medido em 26/12/2026: a PRIMEIRA leitura do `catalogo.json` mais 10 `conhecimento.md` levou 6,75 s pelo `/mnt/c`;
  a seguinte, 0,05 s. Por isso a leitura tem prazo próprio (10 s): passado, o pedido sai sem tutoriais, e o Pedro
  segue o atendimento normal, sem prometer vídeo (FR-017).

**Alternatives considered**:
- *Runner manda o catálogo ao Matriz de tempos em tempos* (como o retrato do Gestor): rejeitada. É cópia no Matriz,
  e mudança no catálogo só valeria no ciclo seguinte (contra FR-018).
- *Catálogo inteiro no prompt*: rejeitada pelo FR-016 (116 tutoriais no AlfaGym).

## Decision 3: pré-seleção por palavras, escolha final pela IA

**Decision**: o runner pontua cada tutorial usável contra o texto recente, sem acento e em minúsculas: palavras-chave,
`pergunta_do_cliente`, `titulo` e `modulo` do catálogo. Fica com os 10 melhores, lê o `conhecimento.md` deles,
soma as "Perguntas parecidas" e devolve os 5 melhores com nota acima de zero. A IA escolhe pelo sentido entre esses
5, ou pergunta (FR-002, FR-007).

**Rationale**: ler 116 `conhecimento.md` a frio custaria segundos que o pedido não tem; o catálogo já traz campos
para a primeira peneira (`palavras_chave`, `pergunta_do_cliente`, conferidos no `catalogo.json` do AlfaGym).
O módulo "App do aluno" só entra quando o texto fala do app (FR-002, User Story 1 cenário 5).

**Risco**: palavra parecida pode deixar o tutorial certo fora dos 5. O ensaio do SC-001 (20 perguntas) mede isso
antes de publicar; se faltar, a correção é na pontuação, sem mudar contrato.

## Decision 4: quem recebe e de que sistema

**Decision**: o Matriz só manda o pedido de tutoriais quando a conversa está identificada
(`Identificacao::nivel` diferente de `DESCONHECIDO`) ou é da casa (`INTERNO`). Os sistemas vão quando a conversa é
do número do cadastro (`CADASTRO`), os ativos do `cliente.sistemas`; quem se identificou só pelo nome vai com
`sistemas: null`, e o runner oferece de todos os catálogos, com a regra no prompt: tutorial só do sistema que a
pessoa disse; na dúvida, perguntar (FR-003).

**Rationale**: é a regra que já existe para os sistemas no prompt (`Contexto::prompt`: "Quem só disse o nome não
fica sabendo o que o cliente tem"). Oferecer candidatos de todos os catálogos não revela o que o cliente tem.

## Decision 5: o vídeo vai depois do texto, num envio próprio e idempotente

**Decision**: `Pedro::concluir`, depois de o texto sair, grava um `SuporteTutorialEnvio` pendente. O runner busca os
pendentes (`suporte/tutoriais`, como `suporte/gestor/aberturas`), relê o catálogo (o tutorial ainda está em uso? o
arquivo existe?) e manda o vídeo, ou o motivo de não mandar. A chave da integração no Gestor é `tut-{id do envio}`.

**Rationale**:
- Texto antes do vídeo (FR-005), e o vídeo nunca sai se o texto falhou.
- O padrão "o Matriz deixa, a máquina faz e devolve" já é o das aberturas, da agenda, dos orçamentos e dos contatos
  (`suporte.mjs:301-364`), com teste em `tools/central-ia/test-suporte.mjs`.
- Idempotência (FR-015) em duas camadas: o Matriz só aceita o resultado de envio `reservado`, e o Gestor devolve a
  mesma mensagem para a mesma `chave` (`IntegracaoMatriz::enviar`, coluna `matriz_chave`, única).
- Edge case "tutorial sai do catálogo entre a escolha e o envio": a releitura no runner dá `nao_enviado`.
- O runner chama a busca logo depois de responder um pedido com tutorial (como já faz com a gravação:
  `runner.mjs:1201`), para o SC-004 (vídeo em até 2 min).
- Sem nova tentativa automática (edge case da spec). Dois prazos, os mesmos das aberturas no Gestor
  (`Pedro::vencidos` e `Pedro::semRetornoDoGestor`, chamados pelo comando `SuportePedro`):
  - pendente que nenhuma máquina pegou em `suporte_pedro.reserva_segundos` (120 s se não configurado) vira
    `nao_enviado`, e o cliente recebe a frase curta do FR-014;
  - reservado sem resultado em `suporte_pedro.gravacao_sem_retorno_minutos` (10 min) vira `falhou`
    ("sem retorno da máquina"), SEM frase ao cliente: o vídeo pode ter saído antes de a máquina cair.

  A verificação mora num serviço novo (`TutoriaisDoPedro::vencidos`), e não no `Pedro::vencidos`, porque o
  `Pedro.php` tem alterações sem commit da #763.

## Decision 6: o desfecho sai da IA, e "sem retorno" é calculado

**Decision**: o bloco do Pedro ganha `desfecho_tutorial` (`resolveu`, `nao_resolveu` ou `null`), preenchido quando a
mensagem do cliente responde ao vídeo enviado. "Sem retorno" não é gravado: é o envio `enviado` sem desfecho cujo
atendimento já encerrou (há `SuporteAvaliacao` da conversa depois do envio, a mesma marca de
`SuporteConversa::fimDoAtendimentoAnterior`).

**Rationale**: a IA já lê a conversa inteira; uma regra fixa de palavras erraria "deu certo, mas…". Calcular o "sem
retorno" evita uma rotina agendada só para isso.

## Decision 7: a mensagem de vídeo na conversa do Matriz é texto

**Decision**: o envio vira `SuporteMensagem` com `direcao = pedro`, `tipo = tutorial` e texto
`[vídeo do tutorial GYM-004] Cadastrar um novo aluno`, com o `wamid` que o Gestor devolver.

**Rationale**: não há cópia do vídeo para tocar na tela; a tela (`suporte/conversas.blade.php:232`) só toca
`image|audio|video`, e qualquer outro tipo cai no texto. O mesmo texto entra no histórico do prompt, e é assim que o
Pedro sabe que já mandou o vídeo neste atendimento (FR-009).

## Decision 8: o chamado registra o tutorial indicado

**Decision**: quando a resposta traz tutorial e abre ou junta atendimento (FR-021), a descrição mandada ao Gestor
termina com `Tutorial indicado: <código> — <título> (passo a passo e vídeo pelo WhatsApp).` O resultado do envio
fica no registro do Matriz (FR-011).

**Rationale**: a abertura vai à máquina antes de o vídeo sair, e um segundo andamento só para dizer "o vídeo saiu"
dobraria as gravações pela ponte. Se o vídeo falhar, o registro do Matriz mostra o motivo.

## Decision 9: ordem de publicação

**Decision**: primeiro o Gestor (rota nova, inerte sem chamada), depois o runner (ignora pedido sem o campo novo),
por último o Matriz (que passa a mandar o marcador e a gravar envios).

**Rationale**: em qualquer ordem errada nada quebra, mas nada sai: Matriz sem runner novo deixa o marcador sem
seção e a lista oferecida vazia, e o Matriz recusa todo código; Matriz sem Gestor novo recebe 404 e grava `falhou`.

## Dependências e bloqueios conferidos

- `app/Services/Suporte/Pedro.php`, `Contexto.php`, `Horario.php` e `Transferencia.php` têm alterações sem commit da
  #763 (com o Rossini). A constituição proíbe mexer em arquivo não commitado de outra frente, e a regra "o número
  só depois de o Gestor confirmar" (FR-021) vem dela. A implementação nesses arquivos começa depois do commit da
  #763.
- No Gestor, `routes/api.php` tem alterações sem commit da frente `central-notificacoes-cliente`. A rota nova vai
  nesse arquivo: a tarefa do Gestor espera esse commit, ou um acordo com a outra sessão.
- A regra 1 do roteiro, na pasta do OneDrive, ainda diz "só aprovado"; a spec manda enviar rascunho também (FR-005).
  Atualizar o roteiro é tarefa de documentação, fora do código.
- `conhecimento.md` traz "Textos para o Pedro" com expressão informal ("Vou te mostrar"), contra o `Contexto::HUMANO`
  ("te" proibido). O prompt manda usar o passo a passo e escrever no jeito do Pedro, sem copiar esses textos.
