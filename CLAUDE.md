# Instruções de implementação — AlfaMatriz redesign

> **Copie este arquivo para a RAIZ do repositório `AlfaMatriz` antes de começar.** Só o `CLAUDE.md` da raiz
> do diretório de trabalho entra no contexto no início da sessão; dentro da pasta do handoff ele é um arquivo
> comum, que só é lido se alguém apontar. O repositório não tem `CLAUDE.md` hoje.
>
> Estado do repositório conferido em 12/08/2026. Se fizer meses que este pacote está parado, **confira o que
> já existe antes de criar** — parte do plano abaixo já foi implementada entre o desenho e a entrega.

Este pacote é um **handoff de design** para ser implementado no repositório `AlfaMatriz` (Laravel + Blade +
Alpine + Tailwind). Leia este arquivo inteiro antes de escrever qualquer código.

## Ordem de leitura

1. **`README.md`** deste pacote — é a especificação. Tem tokens, tipografia, as 14 telas e as armadilhas.
2. **`TAREFAS-SPEC.md`** — valores exatos da tela de Tarefas (a mais densa). Leia antes de implementá-la.
3. **`AlfaMatriz Sistema.dc.html`** — o design final navegável das 14 telas + login. Abra no navegador.
4. **`AlfaMatriz Tarefas.dc.html`** — o quadro de tarefas interativo de ponta a ponta. Abra e **clique em
   Simular**: ele roda o ciclo de pergunta/resposta passo a passo. É a referência de comportamento.
5. **`AlfaMatriz Atual.dc.html`** — como o sistema é HOJE. Serve só para comparar; não implemente a partir dele.

Os `.dc.html` são protótipos React de página única. **Não porte o código deles.** Eles descrevem
comportamento, espaçamento e cor; a implementação é Blade + Alpine, seguindo os padrões que já existem no
repositório.

## Regras invioláveis

1. **Não invente valores.** Toda cor, espaçamento, raio e tamanho de fonte está no README ou no
   `tailwind.config.js` do repositório. Se precisar de um valor que não está em nenhum dos dois, pare e
   pergunte — não escolha por conta própria.
2. **Não porte a ARQUITETURA dos protótipos — mas LEIA os estilos deles.** Não traga React nem a estrutura de
   componentes; no repositório é Blade + Alpine, com os componentes que já existem (`x-nav-icon`,
   `x-stat-card`, `x-bar-chart`). Mas os `.dc.html` têm todo estilo inline em px e hex literais: **eles são a
   especificação dimensional.** Abra num editor, ache o texto do elemento, leia o `style=` ao lado. Nada
   precisa ser medido em screenshot nem adivinhado.
3. **Ícones:** continue usando `resources/views/components/nav-icon.blade.php`. Se faltar um ícone, adicione
   ao componente (família Heroicons outline, `stroke-width` 1.6–1.8). Não desenhe SVG solto na view.
4. **Tire `em_testes` e `ajustes_necessarios` do FLUXO, não do vocabulário.** Os dois saem das transições
   possíveis, mas tarefas encerradas continuam com esses status no histórico. O repositório já tem o padrão
   para isso: **`Tarefa::ETAPAS_APOSENTADAS`** (`app/Models/Tarefa.php`), criado quando `bloqueada` saiu,
   justamente para o histórico não passar a exibir a chave crua no lugar do nome da etapa. **Acrescente os
   dois lá** — não apague os rótulos. Hoje eles aparecem em 14 arquivos, 10 deles de teste.
5. **Comentários no código:** o repositório documenta o *porquê* das decisões, não o *o quê*. Siga esse
   padrão — as justificativas estão no README, use-as.
6. **A tela chama-se Agenda, não Calendário** — rota, menu, título e testes. A terceira visão dentro dela
   chama-se **Lista**; "Agenda" dentro da Agenda confunde.
7. **Nota é privada, sem exceção de admin.** Toda consulta escopada em `auth()->id()`. Admin ver nota de
   membro mata o recurso na primeira vez que alguém descobre. (Tela ainda NÃO implementada — §18.)
8. **Não rode `db:seed` em produção.** O deploy roda só `migrate --force`; dado que precisa valer em
   produção vai em migração, como o próprio repositório já faz.

## Plano de implementação

Faça em fases, nesta ordem, com a suíte passando ao fim de cada uma (`php artisan test`). **Não comece a
fase seguinte com a anterior vermelha** — é o mesmo portão que o `deploy/deploy-staging-alfamatriz.sh` aplica.

### Fase 1 — Banco (a mais arriscada)

**Metade já está no repositório.** Confira antes de criar qualquer coisa:

| # | Item | Estado |
|---|---|---|
| 1 | `bloqueada` vira marca + backfill | **Feito** — `2026_08_11_140000_bloqueio_vira_marca_na_tarefa.php` |
| 2 | `retorno_de`, `retorno_motivo` | **Feito** — `2026_08_12_100000_retorno_vira_marca_na_tarefa.php` |
| 3 | `em_revisao`, `em_staging`, `pronta_producao` | **Feito** — `2026_08_12_110000_etapas_de_revisao_staging_e_producao.php` (a fila de tag saiu depois, em `2026_08_20_090000`) |
| 4 | Conversa (`rodadas`, interlocutor, pergunta) | **Feito** — `2026_08_12_120000_conversa_de_pergunta_na_tarefa.php` |
| 5 | `nao_definida` em `PRIORIDADES` | **Feito** — `2026_08_11_150000_adicionar_prioridade_a_definir.php` |
| 6 | `ordem` em `tarefas` | **Feito** — `2026_08_12_090000_ordem_manual_da_tarefa_na_coluna.php` |
| 7 | `versao_producao` em `tarefas` | **Feito** — `2026_08_12_130000_versao_de_producao_na_tarefa.php` |
| 8 | `prazo` (date, nullable) em `tarefas` | **Feito** — `2026_09_18_090000_prazo_da_tarefa.php` |
| 9 | `notas` | **Falta** — §18, a única tela do pacote ainda não implementada |
| 10 | `compromissos` + `compromisso_participantes` | **Feito** — `2026_09_18_091000_criar_compromissos.php` |
| — | `tarefa_itens` (checklist) | **Feito** — `2026_08_11_160000_criar_itens_de_tarefa.php` |

Escrever um segundo backfill em cima de dado já migrado é o pior erro possível aqui. **Rode
`grep -r` pelos identificadores antes de criar a migração.**

**Estado em 18/09/2026: só a 9 (`notas`, §18) continua faltando.** Os itens 2, 3, 4 e 7 entraram entre
agosto e setembro; a Agenda (8 e 10) entrou em 18/09/2026. O que segue abaixo é o registro de como cada um
foi feito — útil para espelhar, não para refazer. **Rode `grep -r` pelos identificadores antes de criar
qualquer migração.**

- **2.** `retorno_de`, `retorno_motivo`. Tarefas em `ajustes_necessarios` vão para `em_desenvolvimento` com
  `retorno_de` = `de_status` do último evento. Espelhe a migração do bloqueio (item 1): ela já resolveu
  exatamente esse problema, inclusive reabrindo o evento anterior.
- **3.** Status novos e migração de quem está em `em_testes` → `em_revisao` (destino honesto sem informação
  extra).
- **4.** `rodadas`, `interlocutor_id`, `pergunta_de_id`, `pergunta_para_id`, `pergunta_em` em `tarefas`;
  `pergunta` (bool) em `tarefa_comentarios`.
- **7.** `versao_producao` (string) em `tarefas`.

**Checkpoint:** migrar e reverter numa cópia do banco, conferindo que nenhuma tarefa perdeu a etapa.

### Fase 2 — Domínio

- `app/Services/FluxoTarefaService.php` — **já existe; é edição, não criação.** Substitua os dois mapas de
  `FLUXOS` pelos do README §16.1. As arestas de `bloqueada` já saíram; saem agora as de
  `ajustes_necessarios`, e entram `em_revisao` / `em_staging` / `pronta_producao`.
- `app/Models/Tarefa.php` — marcas de bloqueio/retorno/pergunta, `rodadas`, escopos.
- `app/Http/Controllers/TarefaController.php` — `corDaEtapa` para os status novos; endpoints de perguntar,
  responder, destravar, reordenar.
- Autorização: perfis Admin/Membro (README §16.4). O repositório já tem `PerfilPermissaoSeeder` e
  capacidades — siga esse padrão, não crie um sistema paralelo.

**Checkpoint:** testes de fluxo cobrindo cada transição válida e cada recusa, mais a regra de que rodada só
incrementa quando a bola estava com quem pergunta.

### Fase 3 — Telas

Comece por `resources/views/tarefas/` (a tela que mais mudou) — e para essa leia **`TAREFAS-SPEC.md`**, que
tem os valores exatos de coluna, card, tarjas e rodapé, mais a lista de estados a conferir um por um. Depois
as 13 restantes na ordem do README.

**A Agenda (§19) entrou em 18/09/2026** — `resources/views/agenda/`, `AgendaController`,
`CompromissoController`, `AgendaService` e `tests/Feature/Agenda/`. Três notas para quem mexer nela:

- Ela mora em **Desenvolvimento**, logo abaixo de Tarefas, e **não** no grupo “Pessoal” que o §19
  previa — decisão do dono do produto em 18/09/2026. O grupo Pessoal não existe; quando as Notas (§18)
  entrarem, o lugar delas é decisão em aberto. O recurso de permissão segue próprio (`agenda`, e não
  `tarefas`).

- **Lembretes e sino ao vivo entraram em 18/09/2026** (pedido do dono depois da Agenda no ar): dois comandos
  agendados — `agenda:lembrar-compromissos` (a cada 5 min, ~30 min antes; dedup por
  `compromissos.lembrete_enviado_em`, que zera ao remarcar) e `agenda:lembrar-prazos` (`dailyAt('08:00')`,
  agrupado por responsável). Dependem do `schedule:run` do cron do host (já ativo). O sino ganhou poll leve
  (`notificacoes.resumo`/`lista`), pulso e card flutuante que fica até fechar — tudo no `shell` (`app.js`) e
  em `layouts/notificacoes.blade.php`. A lista do painel virou o partial `layouts/_notificacoes-lista`, usado
  pela tela E pelo endpoint, para a linha não divergir.
- A armadilha do `color-scheme` nos `input[type=date|time]` **já estava resolvida**: o `app.css` declara
  `color-scheme` no `:root` e no `.theme-light`, e os ícones nativos acompanham o tema sozinhos. Não repita
  a declaração no elemento — cópia local é o que deixa de virar quando o tema vira.
- Toda consulta por faixa de data usa `whereDate`, e não `whereBetween` com as datas cruas: o cast `date`
  grava `Y-m-d H:i:s`, que o MySQL trunca na coluna DATE e o SQLite **não**. Comparar texto com texto acerta
  em produção e erra nos testes — é a mesma escolha que o `CentroControleController` já fazia.

**Falta a tela de Notas (§18)**, que veio no mesmo pacote de design.
O layout (`layouts/app.blade.php`, `layouts/navigation.blade.php`) muda em conjunto: sidebar expansível,
tema claro/escuro, sino.

**Checkpoint por tela:** compare lado a lado com o `.dc.html` correspondente, no tema claro e no escuro.

## O que costuma dar errado

O README tem 23 armadilhas já encontradas na fase de design — **leia a seção "Armadilhas já encontradas"
antes de escrever CSS**. As quatro que mais se repetiram:

- `nowrap` sem `overflow:hidden` pinta por cima do vizinho em vez de cortar
- `flex-shrink:1` nos dois lados reparte o problema; quem precisa sobreviver leva `flex:0 0 auto`
- `position:sticky` cria contexto de empilhamento e enterra overlays
- texto de ajuda ou aparece inteiro ou não aparece — nunca pela metade

## Antes de mandar para staging

- **Semeie dados envelhecidos** (`tarefa_eventos.entrou_em` retroativo) e volume realista. Com seed novo
  nada está velho, e o teste não exercita envelhecimento nem estouro de WIP — que é o que o redesign mais
  mudou.
- **Concorrência já está resolvida** (`TarefaController` recebe `de_status` e recusa com "Alguém já moveu
  esta tarefa" — ver `tests/Feature/TarefasDesenvolvimento/OrdemEConcorrenciaTest.php`). Ao adicionar as
  transições novas, mantenha esse contrato: é fácil esquecer o `de_status` num endpoint novo.

## Quando parar e perguntar

- Um valor visual que não está no README nem no `tailwind.config.js`
- Uma transição de fluxo que o README não descreve
- Qualquer coisa que exija apagar dado de produção
- Divergência entre o README e os protótipos — **o README vence**, mas avise

---

**Redesign visual em andamento.** Antes de mexer em views ou no fluxo de tarefas, leia nesta ordem:

- `design/README.md` — a especificação: tokens, tipografia, as 14 telas e as 23 armadilhas
- `design/TAREFAS-SPEC.md` — os valores exatos da tela de Tarefas (coluna, card, tarjas, rodapé)
- `design/AlfaMatriz Tarefas.dc.html` — **abra num editor e leia os `style=` inline.** Eles são a
  especificação dimensional: ache o texto do elemento e o estilo ao lado é a medida dele. Nada aqui
  precisa ser adivinhado nem medido em screenshot.

---

## Servidor MCP — o agente dentro do sistema

Desde 28/09/2026 o AlfaMatriz expõe o quadro e a agenda como ferramentas MCP (`laravel/mcp`,
`app/Mcp/`, registro em `routes/ai.php`). É a fase 1 da integração do agente, pedida pelo dono do
produto nessa data: "abre uma tarefa", "marca reunião" ditos ao Claude viram tarefa e compromisso
AQUI, com a regra daqui. As fases seguintes — agente num LXC do Proxmox trabalhando nas tarefas,
comando pelo Telegram, tag de produção só depois de ele autorizar — ainda não existem.

- **Toda ferramenta espelha uma rota da tela**, com o mesmo par recurso/ação do middleware
  `permissao:` (`Ferramenta::$permissao`). O que a rota recusa, a ferramenta recusa com a mesma
  frase. Por isso a regra que as duas compartilham mora em serviço — `TarefaService::criar` e
  `AgendaService::marcar` saíram dos controllers para isso — e **nunca na ferramenta**. Ferramenta
  nova que precise de regra que só existe no controller: extraia primeiro.
- **O agente age em nome de uma pessoa**, decisão do dono em 28/09/2026 (a recomendação era um
  usuário próprio, para auditoria; ele preferiu o nome dele). A identidade vem do ambiente do
  processo (`MCP_USUARIO`), lida em `AlfaMatrizServer::boot` com as mesmas portas da tela: conta
  desativada e escopo de revenda não entram. Não é `config()`: cache de config congelaria o nome.
- **Duas portas.** Local, stdio: `php artisan mcp:start alfamatriz` (`.mcp.json`, e o
  `MCP_USUARIO` vem do `.env`). No ar, HTTP: `POST /mcp` com token portador (Sanctum,
  `auth:sanctum` + `abilities:mcp` + `throttle`), **autorizada pelo dono em 30/09/2026** depois
  de o classificador recusar a primeira tentativa como "persistência não autorizada" — com a
  autorização dele por escrito, passou. O token sai de `php artisan alfa:mcp-token <email>`
  (`--revogar` apaga), aparece uma vez, e o `.mcp.json` o lê de `ALFAMATRIZ_MCP_TOKEN` /
  `_STAGING`. Produção e staging só atendem pela tailnet (`alfamatriz.tail0939dd.ts.net` e
  `alfamatriz-staging.…`), então `/mcp` não existe para a internet. A rota é registrada pelo
  pacote fora do grupo `web`: sem sessão nem CSRF, de propósito. O SSH até o LXC foi descartado.
- **`de` é obrigatório em `mover_tarefa`**, ao contrário da rota, onde é opcional: o agente sempre
  acabou de ler a tarefa, e é o contrato de concorrência do quadro valendo para ele também.
- **Vinte e quatro ferramentas em 02/10/2026** (vinte e duas em 01/10), e o quadro inteiro passa pela porta: às nove iniciais
  somaram-se `ver_anexo`, as três da agenda que faltavam (`ver_compromisso`, `remarcar_compromisso`,
  `desmarcar_compromisso`) e as oito do quadro (`editar_tarefa`, `bloquear_tarefa`,
  `destravar_tarefa`, `registrar_veredito`, `excluir_tarefa`, `adicionar_itens`, `atualizar_item`,
  `remover_item`). A 22ª, `marcar_duplicada` (#205), cancela a tarefa com vínculo para a original;
  `criar_tarefa` também avisa as parecidas em curso, exige o `tipo` (sem padrão, como a tela) e
  aceita o relato do tipo `bug` — quem e quando; o que aconteceu vai no resumo (#204).
  Editar e remarcar são PARCIAIS: só o que muda, e o conjunto passa pelas regras do
  formulário. `excluir_tarefa` exige o título exato como confirmação. A 23ª e a 24ª,
  `arquivar_tarefa` e `desarquivar_tarefa` (#208), passam pelo `ArquivoDeTarefas`, como a tela. O servidor lista todas numa
  página só (`defaultPaginationLength = 50`): o padrão do pacote é 15, e cliente que não segue o
  cursor não veria as últimas. Sem porta, de propósito: anexar arquivo e reordenar o checklist.
- **A Central de IA usa o quadro por token POR PEDIDO (T-472, 21/10/2026).** O agente da Central
  dava 401 no `/mcp`: o token vinha de uma variável que o runner não tem, e só a máquina do dono
  tinha o servidor configurado. Agora `TokenDoQuadro` emite, na entrega do pedido, um token `mcp`
  em nome de QUEM PEDIU (nunca um token único: tudo sairia assinado por uma pessoa só), que vence
  no teto + 25 min e é apagado quando a execução sai de "executando" (`CentralIaExecucao::booted`).
  Só para quem administra a Central ou foi liberado (`quadro` na política, desligado por padrão);
  pedido sem ferramentas nunca. O runner monta o servidor `quadro` (ver `deploy/central-ia/README.md`).
  Achado no caminho: `matriz.alfasolucoes.cloud/mcp` responde pela internet (401 sem token) — o "só
  pela tailnet" acima já não descreve a produção.
- **Agenda pessoal e e-mails pela porta (26/12/2026, pedido do Felipe para o JARVIS).** Três ferramentas
  a mais: `ver_minha_agenda` (Google, Secretário e Matriz, com título), `criar_evento_google` e
  `ver_meus_emails` (só metadados). Agem na conta de quem emitiu o token, que é o que fica registrado.
  Exigem a capacidade `secretario` ALÉM de `mcp` (`FerramentaPessoal`): só sai com
  `alfa:mcp-token <email> --pessoal`, vale 90 dias, e quem não a tem nem vê as três na lista (continuam 24).
  Criar evento são sempre duas chamadas, proposta e confirmação, pelo mesmo `Propostas::confirmar` da tela;
  depois o `EventoPeloAgente` relê o evento no Google antes de dizer que está lá. A proposta do agente
  (`origem = agente`) não é confirmada pelo "sim" do Telegram. Conta lida pela máquina só lê.
- **O tipo "Bug" (#204) nasceu "Defeito"** e foi renomeado no mesmo dia — chave `bug`, convertida
  pela migração `2026_10_02_090000`. As colunas do relato continuam `defeito_*` de propósito (nome de
  coluna ninguém vê, e renomear quebra a cor antiga na troca azul/verde). **Pendente:** remover
  `defeito_esperado` e `defeito_ocorrido` de `tarefas` numa publicação POSTERIOR à que levou o
  "Bug" — o código já não as usa, mas a migração roda antes da troca, e a cor da v2026.10.01.2
  ainda grava nelas: tirá-las na mesma publicação derrubaria a criação de bug durante a janela.
- **Arquivo (#208, 02/10/2026).** Arquivar é MARCA, como o bloqueio (decisão do dono): a tarefa
  guarda etapa e responsável, sai do quadro e volta para o mesmo lugar. Só triagem arquiva e
  desarquiva; motivo obrigatório (`Tarefa::MOTIVOS_DE_ARQUIVAMENTO` — "duplicada" fica com a #205).
  O comentário de QUEM ABRIU desarquiva sozinho (`TarefaComentario::booted`, que pega os cinco
  caminhos que comentam). O filtro é o escopo EXPLÍCITO `foraDoArquivo()`, e não global, de
  propósito: as parecidas (#205) precisam ver as arquivadas, e um escopo global quebraria quem chega
  à tarefa pelo comentário, anexo ou item. Consulta nova de trabalho em curso: lembre do escopo. A
  aba Arquivadas é o próprio quadro com `?situacao=arquivadas`; o chip "p/ arquivar" (só triagem) é
  `scopeCandidatasAoArquivo` — 30 dias parada, 15 se travada ou esperando resposta. Sugere, nunca
  arquiva sozinho.
- **Entrega para a revisão (#210, 02/10/2026).** De Em andamento para Em revisão, a tarefa de
  Desenvolvimento ou Bug leva a ENTREGA: o que foi feito e como testar (obrigatórios) e PR/commits
  (opcional). Quem cobra é o motor (`FluxoTarefaService::assertExigenciasAtendidas`), para valer igual
  na tela, no `mover_tarefa` (parâmetros `o_que_foi_feito`, `como_testar`, `pr_commits`) e no
  movimento livre. É registro por passagem, em `tarefa_entregas` (`TarefaEntrega`, presa ao evento
  da chegada), e não colunas: voltou para correção e subiu de novo, nasce a 2ª, e a 1ª fica.
  `Tarefa::entregaAtual()` é a que vale nos portões — a mais recente, se nenhuma volta à bancada
  veio depois. Sem backfill: quem já estava nos portões não tem entrega. O modal a mostra no topo
  (`_entrega`), o histórico lista todas, a busca acha o texto e o `ver_tarefa` a traz.
- **O GitHub alimenta o quadro (#211, 02/10/2026).** Commit ou PR que cita **`T-N`** (ou `t-N`,
  com fronteira de palavra) liga-se à tarefa N — decisão do dono: `#N` NÃO, porque nos repositórios
  `#N` já é PR/issue do GitHub. A porta é `POST /github/webhook` (`routes/github.php`, fora do grupo
  `web`: sem sessão nem CSRF), que só aceita corpo assinado (`X-Hub-Signature-256`, HMAC com
  `GITHUB_WEBHOOK_SECRET`; sem segredo, recusa tudo). Trata `ping`, `push` (só branch; um registro
  por tarefa+sha, então merge e reentrega não duplicam) e `pull_request` (aberto/mesclado/fechado,
  um por tarefa+repo+número). Mora em `tarefa_referencias_git` (`TarefaReferenciaGit`), e não em
  comentário. Abrir PR NÃO move a tarefa: só avisa o responsável pelo sino, se ela está em Em
  andamento. Tarefa encerrada, apagada ou inexistente é ignorada sem erro. O modal mostra a seção
  "Código" (`_codigo`), o `ver_tarefa` lista as referências, e o painel de envio à revisão busca
  `tarefas.pr-commits` ao abrir e pré-preenche o "PR e commits" com o que chegou desde a última
  entrega (`Tarefa::sugestaoDePrCommits`). **Pendente, do dono:** expor SÓ esta rota à internet
  (produção e staging só atendem pela tailnet; há o modelo `deploy/cloudflared-alfamatriz.yml`),
  pôr o segredo no `.env` de produção e configurar o webhook (eventos `push` e `pull_request`,
  JSON, o mesmo segredo) em cada repositório — FelipeGat/* (AlfaGym, AlfaControl, …),
  rossini06/AlfaSchool e rossini06/alfa-deploy. Até lá, nada chega e nada quebra.
- **Vigia de logs (#219, 03/10/2026).** Nasceu do Wellhub (#191), que passou semanas como WARN
  no log. Cada servidor roda `deploy/vigia-logs/enviar-erros.sh` no cron (README ao lado) e manda
  os erros novos para `POST /api/vigia/erros` (`routes/vigia.php`, fora do grupo `web` como o
  GitHub), com o token DO SISTEMA (`alfa:vigia-token <sistema>`, só o hash em
  `sistemas.vigia_token_hash`). A regra mora em `App\Services\Vigia\VigiaDeLogs`: agrupa por
  assinatura (`AssinaturaDeErro`: números, ids, datas fora; classe + primeiro quadro da
  aplicação dentro), erro novo vira Bug pelo `TarefaService::criar` em nome da conta "Vigia de
  logs" (criada por migração, desativada, sem perfil), repetido comenta no máximo 1×/dia,
  voltou depois de encerrada abre tarefa nova, pico (10× a média de 24h, mínimo 20) avisa no
  máximo a cada 6h. `alfa:vigia-ignorar` cuida da lista do que só conta. O Telegram sai do
  `.env` (`TELEGRAM_BOT_TOKEN`, `TELEGRAM_CHAT_ID_ALERTAS`); sem eles, só registra no log.
- **Tinker em produção: com HOME gravável (T-396, 20/10/2026).** Rode
  `sudo -u www-data env HOME=/tmp php artisan tinker`. O HOME do www-data é `/var/www`, onde ele
  não escreve; o psysh tenta criar `~/.config/psysh` para o histórico, falha, e o
  `ErrorException` cai no `laravel.log` — o vigia leu como defeito do app e abriu a T-396. O
  padrão está na lista do `alfa:vigia-ignorar`, mas o certo é não gerar o erro.
- **Tela de Manutenção (#224, #225, 03/10/2026).** Deixou de ser "Em breve" e tem recurso de
  permissão próprio, `manutencao` (régua da Agenda: quem edita tarefas; o perfil de exibição não).
  Três abas: **Erros** (o que o vigia agrupou, por sistema; o Ignorar da tela e o
  `alfa:vigia-ignorar` passam pelo mesmo `IgnoradosDoVigia`, que acerta a marca `ignorado` na
  hora), **Atualizações** (o changelog do Telegram guardado em `atualizacoes`, com versão e
  tarefas) e **Programadas** (compromissos da Agenda na categoria `deploy`, que ganharam
  `sistema_id` — no modal, só nessa categoria — e caem no sistema da tarefa vinculada se não
  tiverem um). O changelog entra pelo `publicar-changelog.sh`, que depois do Telegram faz
  `POST /api/atualizacoes` (`routes/atualizacoes.php`, fora do grupo `web`) com um token
  Sanctum pessoal de capacidade `changelog` e mais nenhuma (`alfa:changelog-token <email>`),
  guardado no chaveiro do Mac (`--guardar-registro`). Sistema e data saem do cabeçalho do
  changelog; o mesmo texto registrado de novo não duplica, só acrescenta versão e tarefas.
  Com `--versao=vX`, as tarefas são os `T-N` dos commits entre a tag anterior e essa — no
  repositório do SISTEMA: changelog de outro sistema leva `--repo=~/dev/<pasta>` ou
  `--tarefas="N N"` (que vence o git). Sem os dois, o git daqui só vale para cabeçalho do
  AlfaMatriz; o de outro registra sem tarefas e avisa (#252: uma tag de mesmo nome aqui daria as
  tarefas erradas).
  `--importar deploy/changelog/*.txt` registra os antigos sem enviar nada.
- **Alertas do AlfaMonitor (#394, fase 1, 17/10/2026).** O monitoramento passa a ser visto no
  Matriz, sem rede, sonda, câmeras e DVR (decisão do dono). O AlfaMonitor continua independente e
  continua sendo QUEM AVISA: aqui só se mostra — nada de tarefa, sino ou Telegram por cima, senão o
  mesmo alerta toca duas vezes. A porta é `POST /api/monitor/eventos` (`routes/monitor.php`, fora do
  grupo `web`), com o cabeçalho `X-AlfaMonitor-Token` (`<id>|<segredo>` de `alfa:monitor-token
  <sistema>`, só o hash em `sistemas.monitor_token_hash`, na linha do sistema que MANDA). O contrato
  v1 foi combinado com a Central AlfaMonitor: `event_id` único (UNIQUE em `monitor_eventos`: o
  monitor reenvia por ~8h40 o que não recebeu 2xx), `occurred_at` decide a ordem (o `at` é a hora do
  ENVIO e muda a cada tentativa), `derived` é lembrete e não queda nova, `v` diferente de 1 e kind
  fora de `MonitorAlerta::KINDS` voltam 202 e são descartados (erro faria o monitor insistir à toa).
  O estado mora em `monitor_alertas`, por (kind, entity); a regra, em `AlertasDoMonitor`: evento
  mais velho que o estado só entra no histórico, "voltou" sem queda é aceito e marcado, e a queda
  atrasada que chega depois da volta encaixa sem reabrir. A vitrine é a aba Monitor da Manutenção
  (recurso `manutencao`); o histórico guarda 90 dias (`model:prune`). **Reconciliação (#399):** o
  monitor desiste depois de ~8h40, então a cada hora `alfa:monitor-reconciliar`
  (`ReconciliacaoDoMonitor`) pede `GET /api/v1/notificacoes?depois_de=<event_id>` e passa cada uma
  pelo mesmo `AlertasDoMonitor::receber` (as regras de validação são `AlertasDoMonitor::regras()`,
  as mesmas do webhook). O cursor é o `event_id` do monitor, no cache (`forever`); perdido, volta a
  zero e confere os 7 dias que o monitor guarda, sem duplicar (UNIQUE do `event_id`). Fora mais de
  7 dias, o que passou não existe mais lá. As listas paginadas das telas recomeçam se o `total`
  muda entre as páginas (`ListaMudouDuranteABusca`, até 3 vezes). Ainda não feito: logs (#228).
- Teste em `tests/Feature/Mcp/` com `AlfaMatrizServer::actingAs($u)->tool(...)`. Fumaça de
  verdade: mandar JSON-RPC pelo stdin do `mcp:start` — foi assim que se conferiu o caminho inteiro.
- **A fase 2 é a ponte do Telegram**, em `deploy/agente/` (`ponte-telegram.mjs`, README com a
  instalação), bot `@alfamatriz_agente_bot`. **Roda no Mac mini desde 01/10/2026**, num usuário do
  macOS separado (`agente`, sem a chave SSH do Proxmox nem o chaveiro de quem trabalha na máquina),
  como LaunchDaemon `br.com.alfa.agente`; ambiente em `~agente/alfa-agente/`. Começou no LXC `dev`
  (108), que ficou preparado e desligado: o disco do Proxmox saturou (RAID1 com um disco só) e o
  mesmo pedido levava o dobro. O Telegram aceita um ouvinte por bot — nunca os dois ligados. Áudio
  é transcrito na máquina (`transcrever.py`, Whisper local). Só age por mensagem de quem está na
  lista, um pedido por vez, e a tag continua sendo gesto da pessoa (`/publicar`). O classificador do auto mode recusou gravar o script cinco vezes,
  com autorização escrita e sem o `--dangerously-skip-permissions`; só passou fora do auto mode.
  Se precisar mexer nele, saia do auto mode antes (Shift+Tab) em vez de insistir.

---

## Publicar o changelog

O procedimento vale para todos os sistemas Alfa. O formato é HTML do Telegram com `<b>`/`<i>`, primeira linha
`<b>📋 AlfaMatriz — Changelog DD/MM/AAAA</b>`, emojis por seção, assinatura no fim, e divisão em
partes autocontidas acima de ~4096 caracteres.

**O token mora no chaveiro do macOS** (`alfa-telegram-bot` / `changelog`) desde 21/08/2026, e o
`chat_id` está no próprio script. Não duplique o token aqui. Para saber de onde ele está saindo — e
se ainda funciona — rode `deploy/publicar-changelog.sh --fonte`; para movê-lo de outra fonte para o
chaveiro, `--guardar`.

Ele já morou só no `CLAUDE.md` do AlfaControl, que é ignorado pelo git: um `git rm` em 17/07/2026 o
levou junto e a publicação parou de funcionar sem avisar ninguém — só se descobriu em 21/08, no dia
em que alguém tentou publicar. O script o leu como último recurso até 05/10/2026 (#252), quando
essa fonte saiu de vez.

Procurar neste repo, nos servidores ou nos containers **não acha nada**: o `.spec` lista o envio como
trabalho futuro, e os únicos Telegram que aparecem na infra são canais de alerta de backup e de LGPD,
de outros sistemas.

- **Só Telegram.** O `CLAUDE.md` do AlfaControl manda mandar para o Discord em seguida — aqui não.
  Decisão do dono do produto em 12/08/2026: não enviar e não oferecer.
- **Só depois de o texto ser aprovado**, como o próprio AlfaControl já manda.
- **Use `deploy/publicar-changelog.sh`. Não remonte o `curl`.** Escreva a mensagem em
  `deploy/changelog/AAAA-MM-DD-assunto.txt` — HTML do Telegram, partes separadas por uma linha com
  apenas `---` — e rode `deploy/publicar-changelog.sh --conferir <arquivo>` para ver sem enviar, ou
  sem o `--conferir` para enviar. O script já confere o limite de 4096 ANTES de mandar qualquer
  parte, confere `"ok":true` no corpo da resposta, e busca o token em três lugares na ordem
  (`$ALFA_TELEGRAM_TOKEN`, chaveiro, `~/.config/alfa/telegram.env`), dizendo em voz
  alta qual deles usou. Remontar o `curl` significa reescolher o chat, reescrever a checagem de erro e
  redescobrir o limite — três coisas que só se erram uma vez em produção.
- **Ele também registra no AlfaMatriz** (#225): depois do envio, o mesmo texto vai para a aba
  Atualizações da tela de Manutenção. Passe `--versao=<tag>` quando a tag já existir (senão,
  registre depois com `--so-registrar --versao=<tag> <arquivo>` — não duplica). Falha no registro
  não desfaz o envio: o script avisa e diz o comando para registrar depois.
- **O envio sai direto daqui.** Esta seção já mandou pedir `! bash <script>` ao dono do produto,
  dizendo que o classificador recusava. Em 13/08/2026 o envio saiu sem recusa nenhuma, e a orientação
  antiga custava uma volta inteira: eu entregava o comando e ele rodava o que eu podia rodar. Se a
  recusa aparecer um dia, o `! bash deploy/publicar-changelog.sh <arquivo>` continua valendo como
  saída — mas tente primeiro.
