# Feature Specification: Pedro responde dúvida de uso com passo a passo e vídeo

**Feature**: `pedro-tutoriais-em-video`
**Created**: 26/12/2026
**Status**: Em implementação (FASES 1 e 2 no ar na v2026.12.26; o pedido da equipe, FR-023, com commit em 26/12/2026 e fora do ar até o runner da máquina ser reinstalado), clarificada em 26/12/2026 (cinco respostas do Felipe). Pedido do Felipe em 24/12/2026 pela
Central (chat Pedro(IA)), com o roteiro anexo "fazer o Pedro responder dúvidas com instrução por escrito + vídeo
tutorial". Plano em `plan.md` (26/12/2026); código das FASES 1 e 2 sem commit.

O Pedro é o assistente do suporte no WhatsApp (`docs/specs/suporte-pedro-whatsapp`). Hoje ele orienta só por
texto, com a base de cada sistema. Esta spec trata de **dúvida de uso de um sistema da Alfa** ("como eu cadastro
um aluno novo?"): o Pedro responde com o passo a passo por escrito e, logo depois, manda o vídeo tutorial que
mostra o mesmo caminho. O jeito de escrever continua o de `pedro-comunicacao`.

## Contexto e evidência

**O pedido (24/12/2026):** "analise e implemente no pedro a forma dele entender o questionamento do cliente e
responder a contento [...] ele tenha a resposta escrito de como fazer e enviar um video demonstrativo, ex:
cliente entra em contato perguntando: como cadastrar um novo aluno: o Pedro vai entender quem é o cliente,
responder por escrito como e enviar o video demonstrativo."

**Os vídeos (pasta lida em 26/12/2026, pelo espelho do OneDrive no Windows desta máquina):**
`GRUPO DELTA/ALFA TECNOLOGIA/TECNICO/VIDEOS TUTORIAIS`.

| Sistema | Catálogo | Aprovado | Rascunho | Aguardando versão do app |
|---|---|---|---|---|
| AlfaGym | `AlfaGym/Treinamento/catalogo.json`, atualizado em 26/12/2026 (09:13), 116 tutoriais | 114 | 1 | 1 |
| AlfaJornada | `AlfaJornada/Treinamento/catalogo.json`, 3 tutoriais | 0 | 3 | 0 |

- Cada tutorial tem pasta própria com `tutorial-whatsapp.mp4`, `conhecimento.md`, `roteiro.txt`, `legenda.srt`,
  `thumbnail.jpg` e `metadata.json`. Os 116 `tutorial-whatsapp.mp4` do AlfaGym existem; o maior tem 964.471 bytes e
  os 116 somam 66,5 MB.
- O catálogo traz, por tutorial: `id`, `modulo`, `titulo`, `pergunta_do_cliente`, `palavras_chave`, `status` e
  `ultima_validacao`. O `conhecimento.md` traz intenção do cliente, perguntas parecidas, pré-requisitos, passo a
  passo, erros comuns e "quando passar para uma pessoa".
- No AlfaGym, o módulo "App do aluno" tem 16 aprovados e 1 aguardando versão do app; os demais módulos são para a
  equipe da academia.
- Todos os vídeos usam dados fictícios ("Academia Exemplo", campo `dados` do `metadata.json`).
- **O exemplo do pedido é rascunho:** "Cadastrar um novo aluno" é o `GYM-004`, com status `rascunho`
  ("aguardando validação do padrão audiovisual", no `conhecimento.md`). A regra 1 do roteiro só enviava vídeo
  `aprovado`; o Felipe decidiu em 26/12/2026 que rascunho também sai com texto e vídeo (FR-005). O roteiro, na
  pasta do OneDrive, ainda diz o contrário.
- **Não há catálogo de AlfaControl.** Em 26/12/2026 a pasta tem AlfaGym, AlfaJornada e AlfaHealth (este sem
  catálogo). Dúvida de AlfaControl segue o atendimento normal, com chamado (FR-021).

**O que existe hoje (código conferido em 26/12/2026, worktree `alfamatriz-felipe-central-ia`, commit `2f22c52`):**

- O Pedro só manda texto: `CanalWhatsApp::enviar` envia `type: text`, e pelo Gestor o pedido `enviar` aceita só
  `texto` (até 4.000 caracteres, `EnviarTextoRequest` do Gestor).
- O Gestor já sabe enviar vídeo à Meta: `WhatsAppCloudService::enviarMidia` faz o upload e manda `image`, `audio`,
  `document` ou `video`. Só não existe o caminho do Matriz até ele.
- O Pedro sabe os sistemas ativos do cliente (`cliente.sistemas`, com o pivô `ativo`) só quando a conversa é de
  um número do cadastro. Quem só disse o nome não recebe nada do cadastro ("Quem só disse o nome não fica sabendo o
  que o cliente tem", `Contexto::prompt`).
- A conversa do Matriz é uma por telefone. O atendimento de agora já é delimitado
  (`SuporteConversa::mensagensDoAtendimento`, `fimDoAtendimentoAnterior`).
- O servidor de produção não enxerga a pasta do OneDrive; esta máquina (WSL do Felipe, onde roda o runner do
  Pedro) enxerga. A IA do Pedro já é a do runner dessa conta (`config/services.php`, comentário de
  `suporte_gestor`): com esta máquina desligada, o Pedro já não responde, com ou sem vídeo.
- O número 4042-4157 e o token da Meta estão no Gestor: o Matriz envia por ele (`CanalWhatsApp::viaGestor`). O
  Matriz também tem o modo direto com a Meta, hoje desligado (`whatsapp_suporte.token`).
- **Decisão de 26/12/2026:** o Gestor deixa de fazer atendimento a cliente; só o Pedro atende, pelo Matriz. Os
  chamados continuam no Gestor.

## Clarifications

### Session 2026-12-26

- Q: Quem recebe o tutorial, e de onde vem o sistema? → A: Cliente identificado; sistema e dúvida confirmados.
  (Felipe: "precisa tomar muito cuidado para entender EXATAMENTE o que o cliente quer". Exemplo: a VixCard tem
  AlfaJornada e AlfaControl, e a mesma pessoa escreve sobre os dois. Também: ver se já há chamado aberto no
  Gestor; não havendo, abrir e dar seguimento; havendo, informar o cliente e continuar nele.)
- Q: Tutorial em `rascunho` dá só o texto, ou fica de fora? → A: Texto e vídeo.
- Q: Onde ficam os vídeos? → A: No OneDrive; buscados a cada dúvida. (Felipe: "não ficam guardados no Matriz
  para não encher memória"; "Gestor não vai mais fazer atendimento a cliente, somente o Pedro através do Matriz".)
- Q: Enquanto o número 4042-4157 e o token da Meta estão no Gestor, por onde o vídeo chega ao WhatsApp? → A: O
  Gestor só como passagem: uma rota nova que envia o vídeo sem guardar e sem atender (opção recomendada, escolhida
  pelo Felipe em 26/12/2026). Tirar o número do Gestor fica para uma frente própria.
- Q: Como a equipe pega um vídeo? → A: Pedindo ao Pedro. (Felipe, 26/12/2026: "preciso que tanto o Rossini quanto o
  Alexandre, quanto o Wallas, sempre que precisar de um vídeo eles possam pedir ao Pedro e ele entender o que eles
  querem e enviar". Ele aprovou a proposta da mesma data: sem identificação de cliente nem chamado; rascunho e
  "aguardando versão do app" também saem, com o status avisado; pedido de lista dá códigos e títulos; o mesmo vídeo
  pode sair de novo; na dúvida, o Pedro lista os códigos e pergunta.) Os três números foram passados pelo Felipe na
  mesma resposta; quem reconhece a pessoa é a lista de acesso interno (`AcessoInterno`), e não o código.

## User Scenarios & Testing

### User Story 1 - Dúvida de uso coberta por tutorial (Priority: P1)

A recepcionista de uma academia cliente do AlfaGym escreve "como eu registro o pagamento de uma mensalidade?". O
Pedro entende que é dúvida de uso do AlfaGym, responde com o passo a passo curto e numerado e, na mensagem
seguinte, manda o vídeo que mostra o mesmo caminho.

**Why this priority**: é o pedido. Resolve sozinho a dúvida mais comum, sem ocupar o Alexandre.

**Independent Test**: com um tutorial aprovado e um cliente fictício identificado com AlfaGym ativo, mandar a
pergunta do catálogo e conferir texto numerado mais vídeo, nessa ordem, na mesma conversa, e o chamado no Gestor.

**Acceptance Scenarios**:

1. **Given** cliente identificado com AlfaGym ativo e o tutorial da pergunta `aprovado` ou `rascunho`, **When**
   ele pergunta como fazer, **Then** o Pedro responde com o passo a passo numerado tirado do conhecimento do
   tutorial e, em seguida, envia o vídeo desse tutorial.
2. **Given** o mesmo cliente, **When** ele pergunta com outras palavras ("onde dou baixa na mensalidade?"),
   **Then** o Pedro chega ao mesmo tutorial pelas perguntas parecidas e palavras-chave.
3. **Given** o tutorial tem um "Importante" que explica a dúvida provável (o botão se chama "Novo Lead"),
   **When** o Pedro responde, **Then** o texto traz esse aviso.
4. **Given** o vídeo já foi enviado neste atendimento, **When** o cliente pergunta a mesma coisa de novo,
   **Then** o Pedro responde por texto e não reenvia o vídeo, a não ser que o cliente peça o vídeo.
5. **Given** a pergunta é sobre o app do aluno, **When** o Pedro escolhe o tutorial, **Then** ele escolhe do
   módulo "App do aluno"; pergunta da equipe da academia não recebe tutorial desse módulo.
6. **Given** o cliente não tem chamado aberto do assunto, **When** pergunta como fazer, **Then** o Pedro abre o
   chamado no Gestor e passa o número ao cliente só depois de o Gestor confirmar a gravação.
7. **Given** o cliente já tem chamado aberto do mesmo assunto, **When** pergunta de novo, **Then** o Pedro diz que
   o chamado nº N já existe e continua nele, sem abrir outro.

---

### User Story 2 - Sem tutorial certo, nada de vídeo errado (Priority: P1)

O cliente pergunta algo que nenhum tutorial em uso cobre, algo ambíguo, ou de um sistema que ele não tem. O
Pedro pergunta antes ou segue o atendimento normal, e nunca manda vídeo que não responde à dúvida.

**Why this priority**: vídeo errado é pior que nenhum vídeo: confunde o cliente e desacredita o Pedro.

**Independent Test**: perguntas sem tutorial, ambíguas e de outro sistema, conferindo que nenhum vídeo sai.

**Acceptance Scenarios**:

1. **Given** a dúvida só tem tutorial em `aguardando_versao_do_app`, **When** o cliente pergunta, **Then**
   nenhum vídeo é enviado.
2. **Given** a pergunta serve a dois tutoriais ("como cadastro?"), **When** o Pedro não sabe qual, **Then** ele
   faz uma pergunta curta antes e não envia vídeo nessa resposta.
3. **Given** o cliente tem AlfaJornada e pergunta algo que só tem tutorial do AlfaGym, **When** o Pedro responde,
   **Then** não envia vídeo de outro sistema.
4. **Given** o cliente diz que seguiu o passo a passo e não resolveu, **When** o Pedro responde, **Then** segue o
   atendimento normal (registra e passa à equipe pelas regras atuais), e o resumo diz qual tutorial já foi
   enviado.
5. **Given** a mensagem relata erro ou defeito, e não dúvida de caminho, **When** o Pedro responde, **Then** trata
   como defeito, pelas regras atuais.
6. **Given** o cliente tem dois sistemas ativos (a VixCard tem AlfaJornada e AlfaControl), **When** a mensagem
   não deixa claro de qual sistema é a dúvida, **Then** o Pedro pergunta qual antes e não envia texto de
   tutorial nem vídeo nessa resposta.
7. **Given** a pessoa ainda não foi identificada, **When** ela faz uma dúvida de uso, **Then** o Pedro identifica
   o cliente pelas regras atuais antes de qualquer tutorial.

---

### User Story 3 - A equipe sabe o que foi enviado e se resolveu (Priority: P2)

O Felipe e o Alexandre veem, por conversa e por tutorial, que vídeo o Pedro mandou, quando, se o envio chegou e
se o cliente disse que resolveu.

**Why this priority**: sem o registro não dá para saber se os vídeos ajudam nem quais tutoriais faltam.

**Independent Test**: depois de um envio, conferir o registro e, na conversa, a mensagem de vídeo com o título do
tutorial; depois da resposta do cliente, conferir o desfecho.

**Acceptance Scenarios**:

1. **Given** o Pedro enviou um vídeo, **When** alguém da equipe abre a conversa, **Then** vê a mensagem de vídeo
   com o título e o código do tutorial.
2. **Given** o cliente respondeu "deu certo", **When** o registro é lido, **Then** o envio aparece como "resolveu".
3. **Given** o cliente não respondeu até o fim do atendimento, **When** o registro é lido, **Then** o envio aparece
   como "sem retorno".
4. **Given** a Meta recusou o vídeo, **When** o registro é lido, **Then** o envio aparece como falha, com o motivo.

---

### User Story 4 - Catálogo lido na hora, e a casa pode pedir o vídeo (Priority: P3)

O Pedro lê o catálogo e o vídeo da pasta do OneDrive no momento da dúvida: tutorial novo ou com status mudado vale
na pergunta seguinte, e o Matriz não guarda cópia dos vídeos. Alguém da casa, do número interno, pede ao Pedro o
vídeo de um tutorial para conferir ou repassar.

**Why this priority**: o catálogo muda toda semana; ler na hora evita cópia desatualizada e memória ocupada no
servidor. O pedido pela casa é como se testa sem cliente real.

**Independent Test**: mudar o status de um tutorial no catálogo e conferir que a pergunta seguinte já respeita a
mudança; do número interno, pedir "me manda o vídeo de como entregar o recibo", "manda o GYM-M13" e "quais vídeos
temos de mensalidade?".

**Acceptance Scenarios**:

1. **Given** um tutorial entrou no catálogo, **When** chega a pergunta seguinte, **Then** o Pedro já pode
   enviá-lo.
2. **Given** um tutorial passou a `aguardando_versao_do_app` ou saiu do catálogo, **When** chega a pergunta
   seguinte, **Then** o Pedro já não o envia.
3. **Given** alguém da casa pede o vídeo de um tutorial, **When** o Pedro responde, **Then** manda o passo a passo
   e o vídeo na conversa dessa pessoa, sem abrir chamado.
4. **Given** a pasta do OneDrive não está ao alcance, **When** o cliente pergunta, **Then** o Pedro segue o
   atendimento normal, com chamado, e não promete vídeo.
5. **Given** o Rossini pede "manda o GYM-M13", em `aguardando_versao_do_app`, **When** o Pedro responde, **Then** o
   texto diz que ele aguarda a versão do app e o vídeo sai.
6. **Given** o Wallas pergunta "quais vídeos temos de mensalidade?", **When** o Pedro responde, **Then** lista os
   códigos e títulos que vieram e não manda vídeo.
7. **Given** o Alexandre pede "o vídeo de cadastro" e há mais de um candidato, **When** o Pedro responde, **Then**
   lista de 2 a 3 códigos com o título e pergunta qual, sem mandar vídeo.
8. **Given** o vídeo do GYM-004 já saiu para o Alexandre hoje, **When** ele pede de novo, **Then** o vídeo sai de
   novo.

---

### Edge Cases

- **Duas dúvidas na mesma mensagem:** o Pedro responde à primeira com texto e vídeo, e oferece a segunda; no
  máximo um vídeo por resposta.
- **Cliente pede o vídeo de novo:** reenvia, e o registro marca que foi a pedido.
- **Pergunta por áudio:** vale a transcrição que o Pedro já recebe; o resto é igual.
- **Tutorial que sai do catálogo ou passa a `aguardando_versao_do_app` entre a escolha e o envio:** o vídeo não
  sai; o texto já enviado basta, e o registro marca "não enviado: tutorial fora de uso".
- **Cliente com dois sistemas** (a VixCard, com AlfaJornada e AlfaControl): sem a mensagem dizer qual, o Pedro
  pergunta antes (FR-003).
- **Sistema sem catálogo** (AlfaControl em 26/12/2026): atendimento normal pela base do sistema, com chamado.
- **Já existe chamado aberto do assunto:** o Pedro informa o número e continua nele, sem abrir outro (FR-021).
- **O Gestor não confirma o chamado** (fora do ar, recusa): o texto e o vídeo saem, mas o Pedro não diz número
  nem "registrei"; a falha segue as regras atuais de registro.
- **Falha no envio do vídeo:** o cliente recebe uma frase curta dizendo que o vídeo não pôde ser enviado agora, e
  a falha fica registrada. O Pedro não tenta de novo sozinho.
- **Mesmo pedido de envio repetido** (a máquina reenvia depois de cair): o vídeo não sai duas vezes.
- **Perfil sem a função:** o tutorial diz que o Professor não vê o botão; quando o cliente diz que não acha o
  botão, o Pedro usa os "Erros comuns" e, se não bastar, passa à equipe.
- **Cliente que só disse o nome:** se o cadastro não disser o sistema, vale o que ele disser; na dúvida, o Pedro
  pergunta (FR-003).
- **Número da casa:** recebe tutorial só quando pede (User Story 4, FR-023), nunca no meio de um pedido
  operacional.
- **A pessoa da equipe não está na lista de acesso interno:** para o Pedro ela é cliente, e valem as regras de
  cliente (identificação e chamado). Quem acerta a lista é quem administra o Pedro, na tela do Pedro.
- **Leitura do catálogo e envio sem custo novo:** usam a pasta do OneDrive já sincronizada nesta máquina e o canal
  atual do WhatsApp; nenhum serviço pago novo nem credencial nova no Git (FR-020).

## Requirements

### Functional Requirements

- **FR-001**: O Pedro MUST distinguir a dúvida de COMO USAR um sistema da Alfa de defeito, pedido comercial e
  pedido financeiro; só a dúvida de uso recebe tutorial.
- **FR-002**: O Pedro MUST escolher o tutorial pelo sentido da pergunta, comparado com a pergunta do cliente, as
  perguntas parecidas, as palavras-chave, o título e o módulo do tutorial. O módulo "App do aluno" só serve a
  pergunta sobre o app do aluno.
- **FR-003**: Só cliente identificado (pelo número do cadastro ou pela identificação atual do Pedro) recebe
  tutorial, e só do sistema de que a dúvida é. O sistema vem do cadastro do cliente; quando o cadastro não diz, ou
  o cliente tem mais de um sistema, vale o que a pessoa disser. Se a mensagem não deixar claro o sistema ou a
  dúvida, o Pedro MUST perguntar antes e MUST NOT mandar texto de tutorial nem vídeo nessa resposta.
- **FR-004**: O texto MUST ser o passo a passo curto e numerado, só com passos, telas e botões que estão no
  conhecimento ou no roteiro do tutorial; o Pedro MUST NOT inventar passo. Quando o tutorial tem "Importante",
  o texto o traz.
- **FR-005**: Depois do texto, o Pedro MUST enviar o vídeo do tutorial escolhido na mesma conversa, com o
  tutorial em `aprovado` ou `rascunho` (decisão de 26/12/2026: rascunho também sai com texto e vídeo).
- **FR-006**: Tutorial em `aguardando_versao_do_app` MUST NOT dar texto nem vídeo ao cliente: mostra uma versão do
  app que ele ainda não tem. (Não perguntado em 26/12/2026; mantido da versão anterior.) A equipe é a exceção
  (FR-023).
- **FR-007**: Na dúvida entre tutoriais, ou quando a pergunta não bate claramente com nenhum, o Pedro MUST fazer
  uma pergunta curta antes e MUST NOT enviar vídeo nessa resposta.
- **FR-008**: Sem tutorial que responda, o Pedro MUST seguir o atendimento normal, sem vídeo.
- **FR-009**: O Pedro MUST NOT reenviar o mesmo vídeo no mesmo atendimento, a não ser que o cliente peça.
- **FR-010**: Quando o cliente diz que não resolveu, o Pedro MUST seguir o atendimento normal (registro e
  passagem pelas regras atuais), e o resumo para a equipe MUST dizer qual tutorial já foi enviado.
- **FR-011**: Cada envio MUST ficar registrado com: tutorial, conversa, atendimento, quando, se foi a pedido, o
  resultado do envio (enviado, falhou, não enviado) com o motivo, e o desfecho (resolveu, não resolveu, sem
  retorno).
- **FR-012**: O desfecho MUST sair da resposta seguinte do cliente; sem resposta até o fim do atendimento, fica
  "sem retorno".
- **FR-013**: A mensagem de vídeo MUST aparecer na conversa, para a equipe, com o código e o título do tutorial.
- **FR-014**: Se o vídeo não puder ser enviado, o cliente MUST receber uma frase curta dizendo isso, e o texto do
  passo a passo MUST NOT afirmar que o vídeo já foi enviado.
- **FR-015**: Um mesmo pedido de envio repetido MUST NOT gerar dois vídeos.
- **FR-016**: O pedido do Pedro à IA MUST levar no máximo 5 tutoriais candidatos por mensagem, só do sistema do
  cliente e só os que podem ser usados, escolhidos pela proximidade com as mensagens recentes; nunca o catálogo
  inteiro.
- **FR-017**: O catálogo, o conhecimento e o vídeo MUST ser lidos da pasta do OneDrive no momento da dúvida. O
  Matriz MUST NOT guardar cópia dos vídeos. Sem a pasta ao alcance, o Pedro MUST seguir o atendimento normal e
  MUST NOT prometer vídeo.
- **FR-018**: Tutorial novo ou com status mudado no catálogo MUST valer na pergunta seguinte, sem atualização
  programada.
- **FR-019**: Alguém da casa MUST poder pedir ao Pedro o vídeo de um tutorial, e recebê-lo na própria conversa, sem
  chamado. O detalhe está no FR-023.
- **FR-020**: A leitura do catálogo e o envio MUST NOT exigir serviço pago novo nem credencial nova no Git.
- **FR-021**: Toda dúvida de uso de cliente identificado MUST ter chamado no Gestor. O Pedro MUST conferir se já
  há chamado aberto do mesmo assunto: havendo, informa o número ao cliente e continua nele; não havendo, abre e
  dá seguimento. O número MUST sair só depois de o Gestor confirmar a gravação, e o chamado MUST registrar qual
  tutorial foi enviado. Vale também para dúvida sem tutorial.
- **FR-022**: O vídeo MUST chegar à Meta pelo Gestor, usado só como passagem: uma rota nova da integração com o
  Matriz que recebe o vídeo, envia à Meta pelo número 4042-4157 e não guarda o arquivo nem atende a conversa. Nem o
  Matriz nem o Gestor guardam cópia do vídeo (decisão de 26/12/2026).

- **FR-023**: Quem está na lista de acesso interno (o Alexandre, o Rossini e o Wallas, pedido de 26/12/2026, e
  quem mais estiver nela) MUST poder pedir um vídeo ao Pedro a qualquer momento, pela descrição ("me manda o vídeo
  de cadastrar aluno") ou pelo código ("manda o GYM-004"), sem identificar cliente e sem abrir chamado. Para a
  equipe:
  - saem também os tutoriais em `rascunho` e em `aguardando_versao_do_app`, e o texto MUST dizer o status de quem
    não está `aprovado` ("rascunho, ainda não aprovado"; "aguardando a versão do app");
  - o "App do aluno" vale para qualquer pergunta, sem precisar falar do app;
  - o mesmo vídeo MAY sair de novo no mesmo atendimento, mas nunca com outro do mesmo código a caminho;
  - pedido de lista ("quais vídeos temos de mensalidade?") MUST dar códigos e títulos, sem mandar vídeo;
  - com mais de um candidato e sem pedido claro, o Pedro MUST listar de 2 a 3 códigos com o título e perguntar
    qual, sem escolher sozinho;
  - quando o vídeo não sai, a frase MUST dizer o código e o motivo, e que o arquivo está na pasta do OneDrive;
  - o envio MUST ficar marcado como da equipe no registro, para não entrar na conta do que resolve para o cliente
    (SC-006).
  A escolha considera só as últimas mensagens da pessoa: a conversa da equipe quase nunca se encerra, e o que foi
  pedido dias antes puxaria outro tutorial.

> Decisões de infraestrutura: leitura na hora, sem cópia no Matriz (FR-017, FR-018); idempotência do envio
> (FR-015); o Gestor como passagem do vídeo até a Meta (FR-022). Como o vídeo sai desta máquina está em `plan.md`.

### Key Entities

- **Tutorial**: um vídeo do catálogo. Sistema, código, módulo, título, pergunta do cliente, palavras-chave,
  status, data da última validação, o conhecimento (passo a passo, importante, erros comuns, quando passar a uma
  pessoa) e o vídeo para WhatsApp. Lido da pasta do OneDrive a cada dúvida; o Matriz não guarda cópia.
- **Envio de tutorial**: um vídeo mandado numa conversa. Tutorial, conversa, atendimento, chamado do Gestor,
  quando, se foi a pedido, resultado do envio com o motivo, e desfecho.

## Success Criteria

### Measurable Outcomes

- **SC-001**: Num ensaio de 20 perguntas de clientes fictícios (10 com tutorial em uso, 5 sem tutorial, 5
  ambíguas), o Pedro envia o vídeo certo em pelo menos 9 das 10, nenhum vídeo nas 5 sem tutorial, e pergunta antes
  em pelo menos 4 das 5 ambíguas.
- **SC-002**: Zero vídeos enviados de tutorial em `aguardando_versao_do_app` ou de outro sistema, conferido no
  registro de envios.
- **SC-003**: Numa amostra de 10 respostas, todos os passos do texto conferem com o conhecimento do tutorial.
- **SC-004**: O vídeo chega ao cliente em até 2 minutos depois do texto em 95% dos envios.
- **SC-005**: Um tutorial novo ou com status mudado no catálogo vale já na pergunta seguinte.
- **SC-006**: O registro dá, por tutorial, quantos envios resolveram, não resolveram e ficaram sem retorno.

## Delta Requirements

**Skip**: capacidade nova; o corpus `docs/specs/current/` não existe neste repositório — Claude, 2026-12-26
