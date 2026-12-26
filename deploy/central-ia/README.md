# Runner da Central de IA

Programa que roda na máquina de cada pessoa e executa os agentes (Claude Code,
Codex/GPT, Copilot) **com o login de IA dela**, nos **projetos dela**. O
AlfaMatriz guarda a conversa e os pedidos; o runner busca, executa e devolve.
Nenhuma credencial de IA vai para o AlfaMatriz.

## Instalar (Linux, Windows com WSL, Mac) — pela tela

Desde 14/10/2026 (T-374) ninguém instala à mão nem roda nada no servidor:

1. Ter o perfil **Central de IA** na tela de usuários do AlfaMatriz.
2. Na máquina: Tailscale ligado, Node 18+, `git`, e os agentes logados como a pessoa usa no dia a dia
   (`claude`, `codex`, `copilot`). O runner também acha o Claude e o Codex dentro das extensões do VS Code
   (`~/.vscode-server/extensions` na WSL, `~/.vscode/extensions` no Mac e no Linux de mesa).
3. Central de IA → Ajustes → Telegram: criar o SEU bot da conversa no @BotFather, colar o token e tocar em
   Começar nele. Criar também um **segundo** bot, o do código de confirmação, e tocar em Começar nele: o token
   desse vai só para a máquina, colado no terminal na instalação (T-374, com a regra da T-368 de que o token do
   bot do código nunca passa pelo servidor).
4. Ajustes → **Minhas máquinas → Gerar comando de instalação**, e colar no terminal (no Windows, no Ubuntu
   do WSL):

   ```bash
   curl -fsSL https://<alfamatriz>/central-ia/instalar.sh | CENTRAL_IA_CODIGO=<código> bash
   ```

   O código vai no ambiente, e não como argumento, para não aparecer no `ps` de outros usuários da máquina
   (o `bash -s -- <código>` antigo continua aceito). O script inteiro fica numa função chamada só na última
   linha: download cortado no meio não executa nada.

O `instalar.sh` (servido pelo AlfaMatriz com o endereço dele dentro):

- confere sistema, Node, git e se a máquina alcança o AlfaMatriz (sem a tailnet, diz para ligar o Tailscale);
- baixa os módulos do runner para `~/.local/share/alfa/` (fora de qualquer repositório: trocar de branch num
  checkout não troca o programa que está rodando);
- troca o código (uso único, 15 min) pelo token ANTES de perguntar qualquer coisa — máquina nova com o nome
  de outra máquina da mesma pessoa ganha um sufixo (`MacBook-Pro-2`), em vez de desconectar a outra —,
  pergunta a pasta dos projetos e grava
  `~/.config/alfa/central-ia-runner.env` (0600), mantendo o que já houver nele. O segredo da confirmação
  nasce ali e nunca sai da máquina; o chat do Telegram vem do servidor nessa hora, uma vez só;
- pede o token do bot do código sem eco no terminal (ou o lê de `CENTRAL_IA_TELEGRAM_TOKEN_CONFIRMACAO`),
  confere no Telegram (`getMe`) e recusa o bot da conversa no lugar dele — com ou sem código, porque o @ do
  bot da conversa fica gravado (`CENTRAL_IA_TELEGRAM_BOT_CONVERSA`) na conexão. Uma instalação antiga que
  mandava o código pelo bot da conversa perde esse token e passa a recusar modificar arquivos até ganhar o
  bot do código. A chave antiga `CENTRAL_IA_TELEGRAM_TOKEN` sai do arquivo; vira bot do código só se for
  outro bot que não o da conversa. Tudo isso ANTES de ligar o serviço: o runner que sobe já acha o token
  (e relê o arquivo antes de cada batida e de cada confirmação);
- liga o serviço: `systemd --user` no Linux (com `linger`), `launchd` no Mac
  (`~/Library/LaunchAgents/br.com.alfa.central-ia-runner.plist`, log em `~/Library/Logs/central-ia-runner.log`).
  Com o node do nvm (ou fnm, volta, asdf), o serviço guarda o caminho da versão: trocou a versão, rode o
  comando de atualizar;
- **no Windows (WSL), sem systemd** (decisão do dono, 16/10/2026): o WSL desliga o Ubuntu com o último
  terminal fechado (o `linger` não segura), e no WSLg o `systemctl --user` nem responde. Quem faz o papel do
  serviço é o `~/.local/share/alfa/central-ia-wsl.sh`, que roda o runner e o religa 10 s depois de ele sair
  (um só, pela trava `central-ia-wsl.trava`; o pid do runner fica em `central-ia-runner.pid`, e o ambiente
  em `central-ia-wsl.env`, relido a cada subida). Quem o abre é o `central-ia-wsl.vbs`, na pasta
  Inicialização do Windows da pessoa (`%APPDATA%\Microsoft\Windows\Start Menu\Programs\Startup`, sem
  administrador; autorizado pelo dono em 16/10/2026): um `wsl.exe` escondido, aberto pelo WMI, que mantém o
  Ubuntu ligado. O instalador grava os dois e roda o `.vbs` na hora. Log em
  `~/.local/share/alfa/central-ia-runner.log`. A instalação de antes, pelo systemd, sai sozinha (sem cortar
  pedido em andamento). Para desligar: apagar o `.vbs` e `wsl --terminate <distro>`;
- prepara a imagem Docker que converte PDF e vídeo, se houver Docker (`--sem-anexos` pula);
- manda uma mensagem de teste pelo bot do código.

**Atualizar:** o mesmo comando sem o código (`curl -fsSL https://<alfamatriz>/central-ia/instalar.sh | bash`).
Ele baixa o runner de novo e reinicia o serviço só quando estiver ocioso (`atualizar-quando-ocioso.sh`): o
script deixa o arquivo `central-ia-reiniciar`, e o próprio runner sai antes de pedir trabalho (o runner
que sabe fazer isso grava o pid em `central-ia-conhece-reinicio` e nunca é morto de fora; o de versões
anteriores é reiniciado quando fica livre). No Mac, se o plist mudou, o runner só PAUSA (para de pedir
trabalho e avisa em `central-ia-pausado`) e o script descarrega e carrega o serviço — o `kickstart` não
relê o plist. Se a recarga falhar, o log diz o comando para ligar à mão. A saída do script vai para o log do
runner no Mac e para `~/.local/share/alfa/central-ia-atualizar.log` no Linux; dois comandos de atualizar
rodados juntos esperam um pelo outro. Conectar de novo com código troca o token no arquivo; o runner em
execução passa a usá-lo no primeiro 401, sem perder o pedido que estava rodando, e a máquina que estava
desconectada (esperando até 10 min entre tentativas) volta em segundos.
Testes: `node tools/central-ia/test-reinicio.mjs`, `node tools/central-ia/test-instalador.mjs` e
`node tools/central-ia/test-releitura.mjs`.

**Desconectar:** Ajustes → Minhas máquinas → Desconectar (o token deixa de valer na hora).

Opções da configuração, todas da máquina e nenhuma vinda do servidor:

```bash
ALFAMATRIZ_URL=…                       # gravado pelo instalador
ALFAMATRIZ_RUNNER_TOKEN=…              # gravado pelo instalador
CENTRAL_IA_PROJETOS=~/projetos         # a pasta dos projetos (o instalador pergunta)
CENTRAL_IA_MAQUINA=notebook-ana        # nome na tela (padrão: o hostname)
# Decidido AQUI, não no servidor (ver "Inviolável" abaixo):
CENTRAL_IA_ACESSO_MAXIMO=restrito      # ou total
CENTRAL_IA_CONFIRMAR=inicio            # mínimo: nunca, deploy, inicio, implementar, sempre
CENTRAL_IA_ANALISE=leitura             # ou total: a IA decide o que consultar; o rastro fica na auditoria
CENTRAL_IA_CODEX_TOTAL=sim             # opcional: o Codex também com acesso total fora de deploy (rede, pontes
                                       # de produção). Sem isso ele fica no workspace-write, sem rede (T-368).
                                       # O deploy continua pedindo o código no Telegram.
CENTRAL_IA_IGNORAR=videos,orcamentos   # subpastas que não são projeto (pasta vazia já é ignorada)
CENTRAL_IA_SEGREDO_CONFIRMACAO=…       # 64 hex, gerado pelo instalador
CENTRAL_IA_TELEGRAM_TOKEN_CONFIRMACAO=… # o SEU bot do código; só esta máquina tem o token
CENTRAL_IA_TELEGRAM_CHAT_ID=…
CENTRAL_IA_TELEGRAM_BOT_CONVERSA=…      # só o @ do bot da conversa, para o instalador recusá-lo
# Opcionais (T-374: nada disso tem mais padrão de uma máquina específica):
CENTRAL_IA_MEMORIA=…                   # o MEMORY.md que vai aos agentes quando a pessoa liga "memória" nos
                                       # Ajustes; sem valor, o do Claude para a pasta de projetos; `nenhuma` desliga
CENTRAL_IA_AGENDA="programa|script"    # agenda pessoal: chamado com `list --inicio AAAA-MM-DD --dias N`,
                                       # uma linha por evento. Sem ele, a agenda é a do AlfaMatriz
CENTRAL_IA_RETRATO=…/retrato.json      # fase e atividade de um painel de andamento, se a pessoa usa um
CENTRAL_IA_TUTORIAIS=…/VIDEOS TUTORIAIS # só na máquina do Pedro, sem aspas mesmo com espaço: a pasta do OneDrive com
                                       # <Sistema>/Treinamento/catalogo.json e os tutorial-whatsapp.mp4
                                       # (docs/specs/pedro-tutoriais-em-video). Lida a cada dúvida de uso, sem cópia;
                                       # sem ela, o Pedro responde por texto e não promete vídeo
```

Instalação à mão (sem a tela) continua possível: `php artisan alfa:central-ia-token <email> --nome=<maquina>`
no servidor, o arquivo acima escrito à mão e os módulos copiados para `~/.local/share/alfa/` (o `runner.mjs`
com o nome `central-ia-runner.mjs`); `central-ia-runner.service` é o modelo da unidade do systemd.

## Inviolável pelo servidor (12/10/2026)

Dono: "o runner faz tudo o que o servidor manda — isso não pode ocorrer". Agora:

- **Analisar é só leitura, imposto pela ferramenta** (`politica.mjs`), seja qual for
  o acesso que o servidor pedir. Nem na leitura o Claude lê `~/.ssh`, `~/.config/alfa`,
  `~/.aws`, credenciais das IAs e `.env`. O Codex só leitura não bloqueia leitura por
  caminho; pedido de análise que cita credenciais é recusado nele.
- **Implementar exige o seu código**:
  - A máquina calcula o código com o `CENTRAL_IA_SEGREDO_CONFIRMACAO`, preso ao pedido
    exato (agente, projeto, pasta, acesso, instrução), e manda os dois direto ao seu
    Telegram (`confirmacao.mjs`).
  - Você digita o código na Central ou com `/confirmar <código>` no Telegram.
  - Três erros ou 15 minutos sem código: o pedido é recusado e nada muda.
  - O servidor nunca vê o segredo nem o código esperado: não consegue forjar a
    confirmação nem trocar o pedido.
- **Teto local**: o acesso efetivo é o menor entre o pedido e `CENTRAL_IA_ACESSO_MAXIMO`.
  Toda pasta vinda do servidor (worktree, sessão) passa por `realpath` e tem de ficar
  dentro de `CENTRAL_IA_PROJETOS`.
- **Auditoria local**: `~/.local/share/alfa/central-ia-auditoria.log` (0600) registra
  cada leitura, execução que a regra deixou rodar sem código (`sem_confirmacao`, com a
  regra e o acesso — T-374: antes saía como "leitura"), pedido de confirmação, código
  errado, aceite, recusa e expiração. O código em si nunca é gravado.
- Sem segredo ou sem Telegram configurado, implementar é recusado.
- **Análise com acesso total (opcional, `CENTRAL_IA_ANALISE=total`)**: decisão do dono em 12/10/2026,
  "quem tem que analisar o que consulta e altera é a própria IA". O preço é que uma análise forjada no
  servidor também roda sem código. **Desde 14/10/2026 (T-368)** ela só vale se o servidor também pedir
  acesso total, e nem com acesso total publica (push, ssh, `gh`) fora de pedido de deploy. Com ou sem ela:
  - antes de toda análise, o runner roda `git fetch --all`, então o agente vê o remoto atualizado mesmo sem rede;
  - toda execução manda a **auditoria** (`auditoria.mjs`): o que o agente consultou e executou (eventos da
    CLI; o Copilot não informa) e o que mudou no git (arquivos e commits, medidos antes e depois);
  - a auditoria aparece no Contexto da tarefa ("Quem viu o quê e quem alterou o quê");
  - análise que alterou arquivo gera aviso no log.
- Teste: `node tools/central-ia/test-confirmacao.mjs`.

## O que ele faz em cada modo

| | Analisar | Implementar |
|---|---|---|
| Onde | pasta do projeto (ou a worktree da tarefa, se ela já tem uma) | worktree DA TAREFA em `<pasta de projetos>/.central-ia/worktrees/<projeto>-t<n>`, branch `central-ia/t<n>` |
| Claude | só leitura (Read, Grep, Glob, web e comandos de leitura: git log/status/diff, ls, cat, docker ps/logs) | `restrito`: edita e roda comandos, exceto git push/commit/reset/checkout/merge/rebase, rm -rf, sudo, docker, ssh. `total` (teto local + confirmação): sem restrição |
| Codex | sandbox `read-only` | sandbox `workspace-write` (só a worktree) |
| Copilot | sem escrita e sem shell | tudo, exceto os mesmos comandos negados |

- Nenhum agente faz commit nem push. A resposta de implementar traz a branch e
  os arquivos alterados; revisar e integrar é com a pessoa.
- A tarefa tem uma worktree só: outro agente que assuma continua nela, com o
  dossiê da tarefa no prompt. A sessão interna do agente só é retomada pelo
  MESMO agente na mesma pasta.
- Na batida (30 s) o runner manda o estado de cada projeto: branch, pendências,
  último commit, sessões de agente abertas na pasta (`/proc` no Linux e na WSL;
  `ps` e `lsof` no Mac) e fase/ritmo do `CENTRAL_IA_RETRATO`, se configurado.
- Sessões do VS Code: só as abertas dentro da pasta de projetos têm título e
  começo do pedido enviados (para a pessoa reconhecer o chat). As de outras pastas
  ficam na máquina; delas só sai a contagem de tokens.
- Até 2 execuções ao mesmo tempo (`CENTRAL_IA_PARALELO`); 15 minutos de teto (`CENTRAL_IA_TIMEOUT_MINUTOS`,
  60 para implementar) — no `.env` do AlfaMatriz.
- **Não há teto diário por padrão.** Quem limita é a assinatura de IA de cada pessoa. Os limites de pedidos
  por dia (por IA e no total) são dados pela tela: a pessoa nos Ajustes dela e o administrador para cada
  conta; vale o menor. Conta nova que não é admin nasce bloqueada até um admin liberar. O teto
  `CENTRAL_IA_LIMITE_DIARIO` (20) do `.env` só vale com `CENTRAL_IA_LIMITE_DIARIO_ATIVO=true`, desligado
  por padrão desde 11/10/2026.
- Ritmo da consulta por pedido novo (T-374): a cada 3 s até 5 min depois do último trabalho da máquina,
  a cada 10 s quando ela está parada (~8,6 mil consultas por dia em vez de ~29 mil). Máquina desconectada
  na tela (401/403) ou servidor fora de alcance: avisa uma vez no log e espaça até 10 min / 2 min, voltando
  ao normal sozinha quando o acesso volta (`politica.mjs`: `acompanharAcesso`, `ritmoDaConsulta`).
- Os hooks e instruções de cada agente (`~/.claude`, `CLAUDE.md` do projeto…)
  valem normalmente: o agente roda como a pessoa rodaria.

Limpar uma worktree já revisada: `git -C <pasta de projetos>/<projeto> worktree remove <caminho>`.

### O quadro do AlfaMatriz (T-472)

O agente abre, lê, move e comenta tarefas (e mexe na agenda) **em nome de quem fez o pedido**, pelo
servidor MCP `quadro`, sem nada configurado na máquina:

- A cada pedido, o AlfaMatriz emite um token do `/mcp` (habilidade `mcp`) para a conta de quem pediu, que
  vence no teto da execução + 25 min e é apagado quando ela termina, de qualquer jeito. A Atividade
  registra qual pedido o emitiu; o token não aparece em log, auditoria nem resposta.
- Só recebe quem administra a Central ou quem um administrador liberou ("Os agentes podem usar o quadro
  de tarefas e a agenda", desligado por padrão). Pedido sem ferramentas (Secretário) nunca recebe.
- O endereço é o `ALFAMATRIZ_URL` da máquina + `/mcp`. Claude e Copilot leem o token de
  `central-ia-quadro.json` (600) na pasta temporária do pedido; o Codex, de `ALFAMATRIZ_MCP_TOKEN`, só no
  ambiente do processo dele. Nos modos leitura e restrito, o Claude ganha só `mcp__quadro`.
- O `ALFAMATRIZ_MCP_TOKEN` que a máquina tenha no ambiente NÃO passa ao agente: seria de outra pessoa ou
  de outro servidor. Sem liberação, o agente é avisado no prompt e diz isso, em vez de dar 401.

## O que é apagado sozinho (T-378)

Prazos aceitos pelo dono em 14/10/2026. Antes nada da Central era apagado.

**No servidor** — `php artisan central-ia:limpar`, todo dia às 03:30 (`routes/console.php`); prazos em
`config/central_ia.php` → `retencao`, mostrados nos Ajustes da Central:

| O quê | Prazo |
|---|---|
| Anexos e prévias (arquivo e registro) | 90 dias (`CENTRAL_IA_RETENCAO_ANEXOS_DIAS`) |
| Mensagens, pedidos aos agentes, eventos e entregas ao Telegram | 1 ano (`CENTRAL_IA_RETENCAO_HISTORICO_DIAS`) |

- Pedido pendente ou executando nunca sai, nem a mensagem dele. "Mais de N dias" é estrito: com N dias exatos fica.
- `--dry-run` mostra quanto apagaria sem apagar nada; a volta de verdade deixa a contagem no log do Laravel.
- Prazo abaixo de 7 dias é recusado (um `0` no `.env` apagaria tudo).

**Na máquina** — o runner, sozinho (`limpeza.mjs`; teste: `node tools/central-ia/test-limpeza.mjs`):

- **Log do runner** (no Mac, `~/Library/Logs/central-ia-runner.log`; no WSL,
  `~/.local/share/alfa/central-ia-runner.log`; no Linux é o journal, que tem limite próprio): passou de 10 MB, vira `.1` e o anterior vira `.2` — a cada 10 min. É copiado e
  esvaziado no lugar, porque o launchd o mantém aberto (em modo de acréscimo, conferido com `lsof`).
  Outro caminho: `CENTRAL_IA_LOG`.
- **Auditoria** (`~/.local/share/alfa/central-ia-auditoria.log`): mesmo limite e as mesmas duas cópias, 0600.
- **Worktree da tarefa**: uma vez por hora, só se a tarefa estiver **concluída ou arquivada** no AlfaMatriz
  (a batida traz a lista), não estiver rodando na máquina, não tiver **nenhuma alteração** (inclusive
  arquivo novo) e **nenhum commit fora da main** (`main`, `origin/main`, `master` ou `origin/master`).
  Os agentes não commitam: a worktree pode ser o único lugar do trabalho. Na dúvida — git que falha,
  main que não se acha — ela fica, e o log diz por quê. Remove com `git worktree remove` sem `--force`;
  a branch `central-ia/t<n>` fica, e reabrir a tarefa recria a pasta em cima dela.

## Anexos (tarefa 9)

O instalador baixa o `anexos.mjs` e constrói a imagem local quando há Docker (à mão:
`docker build -t alfamatriz-central-media:local deploy/central-ia/media`). No Mac, os anexos ficam em
`~/.local/share/alfa/tmp`, dentro do HOME, que é o que o Docker de lá (Colima) monta.
Ela contém Poppler e FFmpeg para PDFs e vídeos; o runner usa containers
transitórios sem rede e com limites de recursos. Teste independente:
`node tools/central-ia/test-anexos.mjs`.

Desde 17/10/2026 entram também texto (TXT, MD, CSV, TSV, JSON, LOG), que o runner lê direto, e
documentos (DOC/DOCX, XLS/XLSX, PPT/PPTX, ODT/ODS/ODP, RTF), que viram PDF numa segunda imagem,
`alfamatriz-central-office:local` (LibreOffice; à mão:
`docker build -t alfamatriz-central-office:local deploy/central-ia/office`). É separada para não refazer a
de PDF e vídeo de quem já a tem; o instalador constrói a que faltar. Sem ela, o pedido segue e o agente
recebe o caminho do original. Formatos com macro (docm, xlsm, pptm) o servidor recusa. Teste:
`node tools/central-ia/test-anexos-documentos.mjs`.

O download é autenticado pela conta do runner e confere SHA-256. PDFs têm
texto limitado e até oito páginas renderizadas; vídeos, até doze quadros,
sem transcrição de áudio. O contexto agregado tem limite de 60 mil caracteres.
Atualizar o runner somente quando não houver agentes em execução; reiniciar
durante uma tarefa interrompe o agente que está atendendo a pessoa.

Progresso por execução (tarefa 9): instalar também `progresso.mjs` ao lado do runner.
O runner envia enums e timestamps a cada 30 s; a Central publica avisos por execução a cada 90 s.
Não transmite texto bruto do agente nem comandos. Sem confirmação recente, informa ausência de confirmação,
mesmo que outra execução ou a máquina esteja online. O reinício deve aguardar os agentes filhos terminarem.


## Continuidade de provedores e consumidor exclusivo (11/10/2026)

Ver [tarefa 10](../../docs/central-ia/tarefa-10-continuidade-provedores.md) antes
de ativar: consumidor com named lock MariaDB por conexão, teto diário interno
opcional e recuperação limitada por provedor. Copiar o runner e reiniciar os
processos exige autorização controlada; não iniciar segundo consumidor e não
executar teste real de IA automaticamente. Não há migração adicional nesta entrega.
