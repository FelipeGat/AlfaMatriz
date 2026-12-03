# Feature Specification: Envio iniciado pela equipe (WhatsApp, só por modelo aprovado)

**Feature**: `envio-iniciado-pela-equipe`
**Created**: 03/12/2026
**Status**: Rascunho para `/cstk:clarify`. Nenhum código escrito.

Pedido do Felipe em 03/12/2026: o número de suporte não está em nenhum telefone, só no Matriz e no Gestor.
O Alexandre hoje só responde a quem escreve primeiro e precisa **começar** conversas: pelo Matriz quando for
suporte, pelo Gestor quando for demanda administrativa.

## Contexto — o que existe (lido no código em 03/12/2026)

**Matriz (Suporte)**
- `CanalWhatsApp::enviar` recusa o envio quando `SuporteConversa::janelaAberta()` é falso (24 h desde a última
  mensagem do cliente). O comentário diz "o suporte nunca inicia conversa".
- Dois caminhos de envio: direto na Graph API (`type: text`) ou `enviarPeloGestor` (quando `viaGestor()`).
- Não há envio por modelo, listagem de modelos nem rota de conversa nova. `SuporteConversa` exige telefone e
  nasce da mensagem de entrada.

**Gestor (administrativo)**
- `WhatsAppCloudService::enviarTemplate`, `enviarModeloComResultado` e `templatesAprovados` existem.
- Rota `whatsapp.template` (`WhatsappController::enviarTemplate`) só funciona **dentro de conversa existente**
  com a janela **fechada**; recusa com a janela aberta e recusa conversa `atendidaNoMatriz()`.
- Não foi achada rota para abrir conversa com número que nunca falou conosco (busca por palavra-chave: confirmar
  no `/cstk:plan`).

## Requirements

- **FR-001 — Só modelo aprovado.** Mensagem iniciada por nós sai exclusivamente como modelo (template)
  aprovado pela Meta, listado pela própria Meta. Texto livre continua proibido fora da janela.
- **FR-002 — Matriz, "Nova conversa".** Na tela do Suporte, ação para quem tem `suporte,editar`: escolher o
  cliente (cadastro) ou digitar o número, escolher modelo, preencher variáveis, ver a prévia e enviar.
- **FR-003 — Conversa criada.** O envio cria (ou reabre) a `SuporteConversa` do número, com a mensagem
  registrada, autor e hora. Quando o cliente responder, a conversa segue o fluxo normal (Pedro/humano).
- **FR-004 — Janela aberta.** Se a janela do número já está aberta, a ação recusa e manda usar a mensagem livre
  (mesma regra do Gestor: modelo é cobrado e a Meta pesa a qualidade).
- **FR-005 — Gestor, administrativo.** Abrir conversa por modelo com número novo para o setor administrativo,
  pelo `WhatsAppCloudService` existente, com a mesma validação (modelo na lista de aprovados). Conversa de
  suporte continua exclusiva do Matriz (`atendidaNoMatriz`): o Gestor não envia por esse caminho para setor suporte.
- **FR-006 — Proteção do número.** Registro de **quem** enviou, **qual modelo** e **para quem**. Número que
  pediu para parar (ou marcado sem consentimento) é recusado. Limite de envios iniciados por dia, configurável,
  para não derrubar a qualidade do número.
- **FR-007 — Falha visível.** Recusa da Meta (modelo reprovado, número sem WhatsApp, janela de qualidade)
  aparece na tela com o motivo; nada de conversa "enviada" que não saiu.
- **FR-008 — Auditoria.** Envio iniciado aparece no histórico da conversa como "iniciada por <pessoa>, modelo X".

## Fora do escopo

- Envio em massa, campanha, lembrete automático e cobrança (são frentes próprias e as mais arriscadas para a Meta).
- Criar ou submeter modelos à Meta: isso é feito no WhatsApp Manager.
- Texto livre fora da janela.

## Perguntas para o `/cstk:clarify`

1. **Quais modelos aprovados existem hoje** para o número de suporte? Sem pelo menos um modelo de utilidade
   (ex.: "Olá {{1}}, aqui é da Alfa Tecnologia sobre {{2}}"), nada sai. Quem cria e aprova?
2. **Consentimento:** basta o cliente constar no cadastro, ou deve haver um registro (data/origem) antes do
   primeiro envio? Recomendação: registro simples no cadastro, obrigatório.
3. **Limite diário** de conversas iniciadas: qual valor? Recomendação: começar baixo (ex.: 20/dia), configurável.
4. **Quem pode iniciar:** só o Alexandre e o Felipe, ou qualquer pessoa com `suporte,editar`?
5. **Qual caminho o suporte usa em produção:** direto na Meta ou `viaGestor()`? Define onde o envio por modelo vai.
6. **Gestor:** o número de destino administrativo vem sempre de cliente cadastrado, ou pode ser avulso?

## Achados da conferência de 03/12/2026 (antes do `/cstk:plan`)

- **Gestor sem rota de conversa nova (confirmado):** o grupo `whatsapp.*` de `routes/web.php` tem só index, badge,
  enviar, fechar, assumir, liberar, transferir, template e admin; todas pedem `{conversaId}` existente. A única
  criação de conversa é `MenuBot::novaConversa`, privada, disparada por mensagem de entrada. FR-005 exige
  construir rota, tela e a criação de contato/conversa.
- **Caminho do suporte em produção (não confirmado):** `CanalWhatsApp::viaGestor()` depende de
  `services.suporte_gestor.url` e `.token` no `.env` de produção, que não é lido daqui. Pelo comentário do código
  o número 4042-4157 é do Gestor, então o provável é `viaGestor()`; a pessoa confirma ou o plano verifica.
  Consequência: o envio por modelo no Matriz precisa de uma ação nova no contrato Matriz→Gestor
  (`pedirAoGestor`) além do ramo direto na Graph API.

## Respostas da pessoa (03/12/2026)

- **Modelos (P1):** não existe nenhum. Têm de ser criados do zero e submetidos à Meta no WhatsApp Manager.
  Sem modelo aprovado nada sai, então a criação dos modelos é pré-requisito de qualquer envio real. A
  implementação pode ser feita e testada antes, mas só vale em produção com ao menos um modelo aprovado.
- **Quem inicia (P4):** no Matriz (Suporte), qualquer pessoa com acesso ao Matriz (`suporte,editar`). No Gestor
  (administrativo), apenas Felipe e Jucilene (lista fixa, não por perfil).
- **Ainda em aberto:** P2 (consentimento), P3 (limite diário), P5 (caminho em produção) e P6 (destino avulso).
  Recomendações mantidas: consentimento registrado e obrigatório; 20/dia configurável; P5 e P6 o plano verifica.
- **Consequência do P4:** como qualquer pessoa do Matriz inicia, o limite diário e o registro de quem enviou
  (auditoria) passam a ser a principal proteção do número.

## Decisões do clarify (03/12/2026) — fecha P2, P3 e P6

- **Consentimento (P2):** registro obrigatório (data e origem) no cadastro antes do primeiro envio; sem registro,
  a ação recusa (FR-006).
- **Limite diário (P3):** 20 conversas iniciadas por dia, configurável, contado por número de suporte.
- **Destino no Gestor (P6):** só cliente cadastrado; número avulso não é aceito no administrativo.
- **Ainda para o `/cstk:plan` verificar:** P5 (caminho direto na Meta ou `viaGestor()` em produção).
- **Pré-requisito externo:** nenhum modelo aprovado existe; sem ao menos um, nada sai em produção.

## Riscos

- Mensagem iniciada por nós é o que mais pesa na qualidade do número (denúncia e bloqueio derrubam a
  classificação). Regra da Meta aqui é conhecimento geral, **a conferir** na documentação oficial antes do plano.
- Modelo sem consentimento viola a política da Meta e pode custar o número.
