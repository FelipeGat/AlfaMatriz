# Implementation Plan: Pedro responde dúvida de uso com passo a passo e vídeo

**Feature**: `pedro-tutoriais-em-video` | **Date**: 26/12/2026 | **Spec**: [spec.md](spec.md)

## Summary

Quando um cliente identificado pergunta como usar um sistema da Alfa, o Pedro responde com o passo a passo do
tutorial e, em seguida, manda o vídeo. A máquina do Felipe, onde o Pedro já roda, lê o catálogo e o vídeo na pasta
do OneDrive a cada pedido; o Matriz decide e registra; o Gestor é só a passagem até a Meta, por uma rota nova que
envia o vídeo sem guardar (FR-022, decisão de 26/12/2026). Nenhum dos três guarda cópia do vídeo.

```text
cliente ──WhatsApp──> Gestor ──repasse──> Matriz (Pedro::reservar: prompt com ⟦TUTORIAIS⟧ + o que escolher)
                                              │
                    runner (máquina do Felipe) ┘ lê catalogo.json + conhecimento.md no OneDrive, monta a seção,
                                              │ roda a IA e devolve texto + lista oferecida
                                              ▼
                                   Matriz (Pedro::concluir): texto sai pelo Gestor; envio de tutorial "pendente"
                                              │
                    runner ── suporte/tutoriais ──> reserva; relê o catálogo; manda o mp4 ──> Matriz
                                              │ repassa na mesma requisição (sem gravar)
                                              ▼
                                   Gestor POST …/enviar-video ──> WhatsAppCloudService::enviarMidia ──> Meta
```

## Technical Context

**Language/Version**: PHP 8.2 (imagem `central-alfamatriz-php82` da suíte isolada), Laravel; Node.js no runner
(`deploy/central-ia/*.mjs`, ESM).
**Primary Dependencies**: as que já existem — `Http` do Laravel (integração com o Gestor), Sanctum (rotas do
runner), `fetch`/`FormData` do Node (`apiArquivo` do runner). Nenhuma dependência nova.
**Storage**: MariaDB em produção, SQLite na suíte isolada; uma tabela nova (`suporte_tutorial_envios`). Vídeo não é
gravado em lugar nenhum. Catálogo lido do OneDrive espelhado em `/mnt/c` nesta máquina.
**Testing**: PHPUnit pelo `python3 tools/central-ia/run-tests.py --central-root ~/projetos/central-agentes`
(SQLite, sem rede, `.env` mascarado); `node tools/central-ia/test-suporte.mjs` para o runner; Pest no Gestor
(`tests/Integracao/WhatsappPedroTest.php`); ensaio com o modelo real (Sonnet) com dados fictícios.
**Target Platform**: Matriz e Gestor em produção; runner no WSL do Felipe, instalado em `~/.local/share/alfa/`.
**Project Type**: web-service (dois Laravel) + processo longo (runner).
**Performance Goals**: vídeo em até 2 min depois do texto em 95% dos envios (SC-004); a leitura do catálogo não pode
atrasar a resposta do Pedro além de 10 s.
**Constraints**: o Gestor manda o menu se o Pedro passar de 2 min (comentário em `suporte.mjs:97`); resposta
ao cliente até 1.500 caracteres (`Contexto::ler`); vídeo até 16 MB (`IntegracaoMatriz::MIDIA_MAXIMA`); corpo até 12 MB
no Matriz (`php-alfamatriz.ini`) e 20 MB no Gestor (`php.ini`); janela de 24 h da Meta.
**Scale/Scope**: 119 tutoriais em 26/12/2026 (116 AlfaGym, 3 AlfaJornada), maior vídeo 964.471 bytes; de 1 a 6
conversas por dia no 4042-4157 nos dias analisados em dezembro (chat Pedro(IA), leituras de 07/12 a 18/12).

## Constitution Check

*GATE: Deve passar antes do Phase 0. Re-checar após Phase 1.*

### AlfaMatriz (`docs/constitution.md` 1.0.0)

| Princípio | Status | Notas |
|-----------|--------|-------|
| I. Privacidade por conta | PASS | Rotas do runner escopadas pela conta e pela máquina (`maquina()`, `exigirConta()`); envio sem id de usuário no parâmetro. A tela do registro fica nas abas do Suporte, com a permissão que já têm. |
| II. Cada pessoa com as suas IAs e a sua máquina | PASS | A IA e a leitura do OneDrive rodam no runner da conta do Pedro; nenhuma credencial de IA nova. |
| III. Um sistema só | PASS | Tabela no banco do Matriz; nenhuma aplicação nova; nenhum `schedule:run` local (os prazos rodam no `suporte:pedro`, já agendado em `routes/console.php:159`). |
| IV. Segredos fora de código, log e prompt | PASS | O segredo da integração continua só em `services.suporte_gestor.token`; o runner não ganha credencial; nenhum log com vídeo, legenda ou telefone. |
| V. Prova executável | PASS (planejado) | Teste para cada regra; migração aditiva com `down()`, MariaDB e SQLite; runner só conta como entregue depois de reinstalado e observado num envio real. |
| VI. Acesso total com rastro | PASS | Cada envio fica registrado com resultado e motivo; commit, push e deploy só com pedido. |
| VII. Autorização explícita | PASS | Teste em produção, publicação do Matriz e do Gestor e reinstalação do runner pedem autorização pontual. Trabalho na branch `Felipe`. |
| VIII. Veracidade de Dados | PASS | Contratos existentes extraídos do código (ver research); os novos marcados `[PROPOSTA]`; números de tamanho e tempo medidos em 26/12/2026. |
| Fluxo: não mexer em arquivo não commitado de outro agente | **BLOQUEIO DE ORDEM** | `Pedro.php`, `Contexto.php`, `Horario.php`, `Transferencia.php` têm a #763 sem commit. As tarefas que tocam `Pedro.php` e `Contexto.php` só começam depois do commit da #763. O resto (tabela, serviço novo, rotas, runner, Gestor) não depende disso. |

### Gestor (`gestor/docs/constitution.md`)

| Princípio | Status | Notas |
|-----------|--------|-------|
| III. Quem escreve não aprova | PASS (planejado) | A mudança no Gestor passa pelo QA do Copilot com o escopo em `.qa-diff-pedro-tutoriais.md`, até `APROVADO`. |
| IV. Paridade desktop ↔ app | PASS | `App: não se aplica` — porta da integração, sem tela. |
| V. Autorização para git e ambiente | PASS | Nada de commit, branch ou deploy sem autorização. |
| VI. Camadas e fronteiras | PASS | A regra mora no `IntegracaoMatriz` (como o `enviar`); o controller só acha a conversa e traduz a recusa. |
| Árvore com outra frente | **BLOQUEIO DE ORDEM** | `routes/api.php` tem alterações sem commit da `central-notificacoes-cliente`. A rota nova espera esse commit. |

**Resultado**: nenhum FAIL em MUST. Os dois bloqueios são de ordem de execução, e viram dependências no `tasks.md`.

## Project Structure

### Documentation (this feature)

```text
docs/specs/pedro-tutoriais-em-video/
├── spec.md
├── plan.md                       # este arquivo
├── research.md                   # 9 decisões, com fontes
├── data-model.md                 # suporte_tutorial_envios + campos novos do bloco
├── quickstart.md                 # cenários automáticos, roundtrip, ensaio e produção
└── contracts/
    ├── runner-tutoriais.md       # runner ↔ Matriz (2 rotas alteradas, 2 novas)
    └── gestor-enviar-video.md    # Matriz → Gestor (rota nova; vira o §9 do contrato do Gestor)
```

### Source Code

**AlfaMatriz** (worktree `alfamatriz-felipe-central-ia`):

```text
database/migrations/2026_12_xx_xxxxxx_suporte_tutorial_envios.php   # novo
app/Models/SuporteTutorialEnvio.php                                  # novo
app/Services/Suporte/TutoriaisDoPedro.php                            # novo: quem recebe, regras do prompt,
                                                                     #   aceitar a escolha, resultado, prazos,
                                                                     #   desfecho e relatório
app/Services/Suporte/CanalWhatsApp.php                               # + enviarVideo (repasse ao Gestor)
app/Services/Suporte/Contexto.php                                    # [após #763] marcador, regras, campos do bloco
app/Services/Suporte/Pedro.php                                       # [após #763] reservar e concluir chamam o serviço
app/Http/Controllers/SuportePedroRunnerController.php                # resposta aceita a lista; 2 métodos novos
routes/central-ia.php                                                # suporte/tutoriais e suporte/tutoriais/{envio}
app/Console/Commands/SuportePedro.php                                # chama TutoriaisDoPedro::vencidos
resources/views/suporte/pedro.blade.php                              # bloco "Tutoriais em vídeo" (SC-006), x-tabela
tests/Feature/Suporte/PedroTutoriaisTest.php                         # novo
deploy/central-ia/tutoriais.mjs                                      # novo: ler catálogos, escolher, montar seção
deploy/central-ia/suporte.mjs                                        # atenderSuporte preenche o marcador;
                                                                     #   enviarTutoriais
deploy/central-ia/runner.mjs                                         # CENTRAL_IA_TUTORIAIS e a volta dos envios
deploy/central-ia/README.md                                          # a variável nova
tools/central-ia/test-suporte.mjs                                    # casos do runner
docs/specs/suporte-pedro-whatsapp/validacao-em-producao.md           # roteiro do teste pelo número interno
```

**Gestor** (`~/projetos/gestor`):

```text
routes/api.php                                                       # [após a outra frente] enviar-video
app/Http/Requests/IntegracaoMatriz/EnviarVideoRequest.php            # novo
app/Http/Controllers/Api/IntegracaoMatrizWhatsappController.php      # + enviarVideo
app/Services/WhatsApp/IntegracaoMatriz.php                           # + enviarVideo; reservar aceita o tipo
tests/Integracao/WhatsappPedroTest.php                               # casos da rota nova
docs/specs/whatsapp-pedro/contracts/integracao-matriz.md             # §9 Enviar vídeo
.qa-diff-pedro-tutoriais.md                                          # escopo do QA
```

**Structure Decision**: a regra nova mora num serviço próprio (`TutoriaisDoPedro`), e `Pedro.php`/`Contexto.php`
só ganham as chamadas. Isso reduz a mudança nos dois arquivos que a #763 está mexendo, e deixa o comportamento
testável sem passar pelo `Pedro::concluir` inteiro. No runner, a leitura do OneDrive fica num módulo próprio
(`tutoriais.mjs`), como `transcricao.mjs` e `documentos.mjs`.

## Fases de implementação (para o `/cstk:create-tasks`)

1. **Base no Matriz, sem tocar em arquivo da #763**: migração, modelo, `TutoriaisDoPedro` (aceitar, resultado,
   prazos, desfecho), `CanalWhatsApp::enviarVideo`, rotas e controller do runner, comando `SuportePedro`. Testes.
2. **Runner**: `tutoriais.mjs`, `atenderSuporte` com o marcador e a lista, `enviarTutoriais`, a volta no
   `runner.mjs`. Testes do runner.
3. **Gestor** (depois do commit da outra frente em `routes/api.php`): request, controller, `IntegracaoMatriz`,
   testes, contrato §9, QA.
4. **Pedido à IA e decisão** (depois do commit da #763): marcador e regras no `Contexto`, campos no `ler`,
   `Pedro::reservar` e `Pedro::concluir`; chamado com o tutorial indicado (FR-021). Testes.
5. **Registro na tela** (US3, P2): bloco no "Pedro: conhecimento" com os envios por tutorial.
6. **Prova**: suíte isolada inteira num worktree destacado do commit; roundtrip local; ensaio de 20 perguntas com o
   modelo real; atualizar a regra 1 do roteiro no OneDrive.
7. **Publicação** (só com autorização): Gestor → instalador do runner (com a pasta ociosa) → Matriz; teste pelo
   número interno.

## Convenções de Borda

| Camada | Case style | Validação | Fonte da verdade |
|--------|------------|-----------|------------------|
| Colunas do Matriz (MariaDB/SQLite) | snake_case | migração + `$fillable` | `database/migrations/*_suporte_tutorial_envios.php` |
| Runner ↔ Matriz (JSON e multipart) | snake_case (`tutoriais`, `nao_enviado`, `maquina`) | `$request->validate` no `SuportePedroRunnerController` | `contracts/runner-tutoriais.md` |
| Matriz → Gestor (multipart) | snake_case (`video`, `legenda`, `autor`, `chave`) | `EnviarVideoRequest` | `contracts/gestor-enviar-video.md` |
| Bloco da IA (`<<<PEDRO`) | snake_case (`tutorial`, `reenviar_video`, `desfecho_tutorial`) | `Contexto::ler` | `data-model.md` §Bloco do Pedro |
| Catálogo do OneDrive | snake_case do arquivo (`pergunta_do_cliente`, `palavras_chave`) | leitura defensiva no `tutoriais.mjs` (campo ausente = tutorial ignorado) | `catalogo.json` de cada sistema |
| Código do tutorial | `^[A-Z]{2,5}-[A-Z0-9]{3}$` (`GYM-004`, `JOR-001`, `GYM-M01`) | `TutoriaisDoPedro::CODIGO` e `tutoriais.mjs` (`CODIGO`); o `ler` da FASE 4 usa a mesma constante | `catalogo.json` → `tutoriais[].id` |
| Parâmetros de rota | `{envio}` numérico (`whereNumber`) | router | `routes/central-ia.php` |

**Mapper layer**: não há DTO; o Eloquent mapeia direto (`SuporteTutorialEnvio`). O runner monta os corpos à mão, como
nas rotas de hoje; o teste do runner confere os nomes.

## Riscos

- **Pré-seleção perde o tutorial certo** (Decision 3): medido no ensaio do SC-001 antes de publicar.
- **Primeira leitura lenta do OneDrive** (6,75 s medidos): prazo de 10 s; acima disso, sem tutorial naquele pedido.
- **Texto do tutorial maior que 1.500 caracteres** com o resto da resposta: o `ler` corta com "…". O prompt manda o
  passo a passo enxuto; o ensaio confere o tamanho.
- **Vídeo depois de o cliente escrever de novo**: o vídeo não confere `em_resposta_a`; ele sai mesmo assim, porque
  responde à dúvida já respondida por texto. Aceito.
- **Ordem de publicação** (Decision 9): Gestor, runner, Matriz.

## Complexity Tracking

Nenhuma violação de princípio MUST a justificar.
