# FR-A8 e preparação HTTPS — e1034, 16/11/2026

## Estado e evidência
Correções revisadas commitadas isoladamente em b2e0a96695f95518ff1c77af6a8410d92ef3d7ac, sobre 17b2236, branch Felipe, sem push. Oito arquivos: laboratorio/{README.md,kc.mjs,lab.mjs,log-antes.txt,log-depois.txt,relatorio-antes.json,relatorio-depois.json} e spec.md. A pasta validacao-keycloak não entrou no commit nem foi aberta.
Nesta execução: 37 testes Node aprovados; git diff --check aprovado. Laboratório NÃO reproduzido. Relatórios preservados registram 92/92 antes e depois, em 16/11/2026 às 18:00 e 18:04 UTC. Isso comprova a execução registrada, não a solução proposta abaixo.

## Fontes oficiais (reconferidas em 16/11/2026 nesta revisão, via WebFetch; o texto passa por resumo automático da página, então as citações literais curtas valem, o resto é paráfrase)
- OpenAI: https://developers.openai.com/plugins/build/auth — seção Echo the resource parameter throughout the OAuth flow: cliente envia nos dois endpoints; configurar o authorization server para vincular o valor ao token; rejeitar audiência/escopos incorretos.
- MCP vigente: https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization — Resource Parameter Implementation: MUST do cliente, inclusive quando o AS não suporta; Token Handling: MUST do resource server validar destinatário.
- RFC 8707: https://www.rfc-editor.org/rfc/rfc8707.html — seção 2: uso MAY pelo cliente no OAuth genérico, URI absoluta sem fragmento; restrição de audiência SHOULD; pode mapear URI para audiência mais geral. Seções 2.1/2.2: recurso do grant e política do token/refresh; invalid_target para recurso inválido/inaceitável. Não transformar SHOULD em MUST universal.
- Keycloak: https://www.keycloak.org/securing-apps/mcp-authz-server — suporte experimental com --features=resource-indicators; resource_url no cliente recurso e Audience mapper apontando para esse cliente. O recurso do token deve corresponder ao da autorização; destino desconhecido gera invalid_target. O guia também descreve alternativa por escopos/mappers quando a função está desligada, que NÃO demonstra validação de resource.
- Relato aberto upstream: https://github.com/keycloak/keycloak/issues/53261 — refresh offline pode ignorar resource e ampliar aud na 26.7.4. É relato upstream, não reprodução desta execução nem prova sobre toda versão posterior.

## Diagnóstico normativo
O MUST textual do MCP para enviar resource recai no cliente; a validação da audiência recai no adaptador. A especificação MCP não obriga que aud seja cópia literal em toda implementação; RFC 8707 admite mapeamento. A orientação de integração da OpenAI pede a vinculação pelo AS. Nosso FR-A8 acrescenta um portão explícito de validação negativa no provedor real. Exigir recusa de recurso desconhecido/malformado no IdP é mais estrito que declarar só o MUST do cliente, mas não há base para removê-lo silenciosamente no fluxo contratado.
Logo: audiência fixa protege a fronteira receptora, porém não demonstra processamento de resource no IdP nem resolve FR-A8. A configuração 26.4.7 registrada permanece reprovada nesse portão. Não se propõe alterar a spec nem aprovar publicação por compensação.

Reconferência desta revisão: (a) Keycloak — a página diz "experimental feature", flag `resource-indicators`; com a função ligada e `resource` na requisição, o valor precisa estar cadastrado como resource URI do cliente recurso, senão `invalid_target`; o `aud` contém só esse valor; o `resource` do token precisa coincidir com o do authorize. A página NÃO informa a versão em que a função entrou nem descreve refresh; sem a função, o Keycloak não reconhece `resource` e a alternativa é `scope` + Audience mapper. (b) Issue #53261 — aberta; afeta 26.7.4 e um nightly de 28/09/2026; refresh com `offline_access` ignora `resource`, alarga `aud` e aceita `resource` diferente (o refresh comum devolve `invalid_target`); PR #53642 aberto em 07/10/2026, sem versão de correção. (c) RFC 8707 — `resource` MUST ser URI absoluta, MUST NOT ter fragmento, query SHOULD NOT; múltiplos valores permitidos; ausência: servidor pode usar default ou exigir; recurso inválido/desconhecido/malformado pode produzir `invalid_target`; ausência segue a política efetivamente testada (default ou recusa), sem presumir erro; refresh pode ser limitado ao grant original. Itens 26.8 e "ingresso já documentado" do rascunho anterior foram retirados (ver abaixo).

## Requisito do protocolo × exigência da nossa spec
- Protocolo (MCP): o cliente MUST enviar `resource` nos dois endpoints; o servidor de recursos MUST validar que o token foi emitido para ele. Nada no MCP manda o IdP rejeitar `resource` desconhecido; isso é o `invalid_target` da RFC 8707, e a RFC trata a restrição de audiência como SHOULD.
- OpenAI: pede configurar o AS para vincular o valor ao token e rejeitar audiência/escopo incorreto.
- Nossa spec (FR-A8): exige validação negativa de `resource` no IdP real. É mais estrita que o protocolo.
- Laboratório 26.4.7 (registrado, não reproduzido aqui): `resource` ignorado no authorize e no token, valor malformado aceito, `aud` sempre vindo do mapper. FR-A8 reprovado nessa configuração.

## Alternativa A — manter o FR-A8 (validar `resource` no IdP)
- Como: ligar `resource-indicators` numa versão a identificar (a doc não informa desde qual; o suporte na 26.4.7 não foi conferido e não se presume). Cliente recurso com `resource_url` = URI canônica do MCP; Audience mapper por Included Client Audience.
- Custo: troca de imagem (nova tag + digest), possíveis migrações de banco, reexecução completa do laboratório (hoje 92 verificações) e do backup/restauração; função experimental que pode mudar entre versões.
- Riscos: (1) bug #53261 em 26.7.4 no refresh offline, sem correção publicada; só se aplica se o fluxo usar `offline_access`, que não deve ser habilitado sem prova; (2) regressão em MFA/PKCE/mapper de `sub`; (3) experimental em produção.
- Retorno: antes de tocar em qualquer coisa, backup do realm e do volume (procedimento já validado no laboratório); manter a imagem 26.4.7 e o volume anterior intactos, subir a nova versão em volume NOVO e realm descartável; reverter = voltar a tag/digest 26.4.7 com o volume anterior. Banco migrado por versão nova não deve ser reaberto pela antiga: por isso volume separado, nunca atualização in-loco.
- Critério de bloqueio: se o refresh não preservar o recurso, ou só funcionar com offline_access defeituoso, não publicar.

## Alternativa B — reformular o FR-A8 (garantia de audiência; NÃO equivale a validar `resource`)
- Texto proposto: "O IdP dedicado só emite tokens cuja audiência seja exclusivamente o MCP do Cockpit (cliente dedicado, Audience mapper fixo, nenhum outro cliente-recurso no realm). O adaptador recusa com 401, sem consultar APIs internas, qualquer token cuja audiência não seja a sua. O IdP não é exigido a rejeitar `resource` desconhecido; essa lacuna é aceita e registrada."
- Prova separada dos dois componentes: (IdP) com `resource` diferente/malformado no authorize e no token, inclusive refresh, o `aud` do token continua sendo só o do Cockpit e nenhum outro cliente-recurso existe para ser alvo; (adaptador) token real de OUTRO recurso → 401 e zero chamadas internas.
- Teste do token de outro recurso sem mexer na produção: no realm descartável do laboratório, criar um segundo cliente com Audience mapper para um recurso fictício e emitir um token real por ele (mesmo issuer e chave); apresentar ao adaptador de laboratório. O realm de produção não é alterado. Se o IdP dedicado não puder emitir esse token por desenho, a prova é a do laboratório, declarada como tal.
- Limite: não atende ao FR-A8 como escrito; só vira aceitável por decisão do dono + revisão independente. Spec não alterada.

## Comparação e recomendação (planejamento anterior à demonstração e1043)
| Critério | A (validar no IdP) | B (reformular) |
|---|---|---|
| Atende ao FR-A8 atual | só se a matriz passar | não |
| Alinhamento com a orientação da OpenAI | maior | parcial |
| Custo/risco | troca de versão, função experimental, bug aberto no refresh offline | nenhum novo software |
| Evidência hoje | nenhuma (nada demonstrado) | 26.4.7 já mostra `aud` fixo; faltam os testes de `resource` divergente e do token real de outro recurso |
| Retorno | volume e imagem separados | n/a |
Recomendação: demonstrar A em laboratório (versão a identificar, volume novo, offline_access desligado) em paralelo ao B, cuja prova ainda está por fazer (hoje só o `aud` fixo na 26.4.7 está registrado; faltam `resource` divergente, refresh e token real de outro recurso); decidir pelo resultado. Se A passar a matriz, mantém-se o FR-A8; se falhar ou exigir o caminho do bug, o dono decide sobre B. A demonstração isolada foi autorizada após a revisão documental; resultados novos serão registrados em demonstracao-fr-a8-e1043.md, sem alterar a spec.

## Matriz obrigatória (resultados esperados por alternativa)
Itens comuns às duas: token REAL de outro recurso (emitido pelo IdP de laboratório, não forjado) com identidade, escopos e sessão VÁLIDOS, para que a única causa da recusa seja a audiência: o adaptador responde 401 e faz zero chamadas internas. Repetir após backup/restauração. Plano de retorno ensaiado (26.4.7 + volume anterior, laboratório base reexecutado).

| # | Caso | Esperado em A (valida resource no IdP) | Esperado em B (audiência exclusiva) |
|---|---|---|---|
| 1 | Recurso correto no authorize e no token | código e token válidos, `aud` = só o MCP do Cockpit, adaptador aceita | idem |
| 2 | Recurso desconhecido ou malformado, em cada endpoint separadamente | `invalid_target`, sem código/token utilizável; `iss` conferido onde aplicável | `resource` pode ser ignorado, MAS o `aud` do access token do cliente Cockpit continua sendo UM único valor, o do Cockpit, sem valores extras; nenhum outro cliente-recurso existe como alvo |
| 3 | Divergência authorize×token, parâmetros duplicados, múltiplos recursos | sem ampliação de `aud`; divergência recusada | `aud` único inalterado (nunca ampliado) |
| 4 | Canonicalização (barra final, maiúsculas no host, porta explícita/padrão, fragmento, query) | forma canônica única definida; variantes não canônicas recusadas ou normalizadas, fragmento (MUST NOT na RFC 8707) recusado | `aud` idêntico em todas as variantes; sem exigência de recusa |
| 5 | Refresh normal | recurso preservado; troca/malformado recusados; `aud` não ampliado; rotação e reuso preservados | `aud` do novo access token continua único e igual; rotação e reuso preservados |
| 6 | Refresh offline | só se algum dia habilitado; com #53261 aberto, bloquear publicação | `offline_access` desligado; provar que o escopo não é concedido |
| 7 | Ausência de `resource` | política local documentada (default ou recusa) | política documentada; `aud` único |

Delimitação de B: "audiência exclusiva" vale para os ACCESS TOKENS DO CLIENTE DEDICADO DO COCKPIT. Outros clientes do mesmo IdP, se existirem, ficam fora da garantia e fora do escopo.
Isolamento da recusa: no caso do token de outro recurso, identidade (`issuer`+`sub`), escopos e sessão (introspecção ativa) são válidos; assim a recusa só pode ser atribuída à audiência.
Nenhum item havia sido executado na revisão documental. A execução posterior está em demonstracao-fr-a8-e1043.md.

## Infraestrutura: o que existe e o que falta
- Existe um MODELO local de ingresso (`deploy/cloudflared-alfamatriz.yml`) e há ingresso público na Matriz: o CLAUDE.md (linha ~227) registra que `matriz.alfasolucoes.cloud/mcp` responde pela internet (401 sem token) e o README documenta Cloudflare. O modelo local não prova, por si, ingresso operante; o estado operacional atual do túnel NÃO foi verificado aqui. A frase anterior "produção só pela tailnet" estava desatualizada e foi retirada.
- Os hostnames do Cockpit têm provisionamento não confirmado: cockpit.alfasolucoes.cloud e auth-cockpit.alfasolucoes.cloud (candidatos, sem resolução DNS na consulta local, que não prova ausência em todos os resolvedores). Isso exige verificação própria por quem administra.
- TLS da Matriz (matriz.alfasolucoes.cloud, TLS 1.3, cadeia pública válida até 01/01/2027 09:38:35 GMT) é só controle: não prova nada sobre o Cockpit. O TLS do Cockpit precisa ser validado no hostname dele.
- Esta máquina não tem cloudflared, tailscale nem ferramenta de DNS/Cloudflare conectada; isso não prova falta de acesso remoto de quem administra.

## Encaminhamento operacional (a abrir como tarefa para quem administra DNS/Cloudflare; não aberta)
| Hostname proposto | Destino (origem dedicada, a informar) | Rotas públicas (método; a confirmar no laboratório) | Privado |
|---|---|---|---|
| cockpit.alfasolucoes.cloud | processo do adaptador (iniciar.mjs), porta a informar | `POST /mcp`; `GET /.well-known/oauth-protected-resource` | qualquer outra rota |
| auth-cockpit.alfasolucoes.cloud | Keycloak dedicado, porta a informar | `GET /realms/<realm>/.well-known/*` (discovery); `GET` e `POST` `/realms/<realm>/protocol/openid-connect/auth`; `POST .../token` (código e refresh); `GET .../certs`; `POST .../token/introspect` (chamada pelo adaptador, autenticada por credencial de cliente; método e caminho a confirmar); `GET` e `POST` `/realms/<realm>/login-actions/*`; `GET /resources/*`; logout (`.../logout`) SÓ se o laboratório mostrar que o fluxo o usa; `login-status-iframe*` só se o login provar que precisa | `/admin/*`, realm `master`, `/metrics`, `/health`, registro dinâmico de clientes (DCR), demais endpoints |
Política de bloqueio: tudo que não está na coluna pública é negado na borda por padrão (allowlist de caminho e método); a administração do IdP permanece privada.
Observações: (1) o conjunto exato de rotas, métodos e destinos efetivos está ainda A CONFIRMAR no laboratório, medindo quais caminhos o login com MFA, o cadastro de TOTP, o refresh, a introspecção e o logout realmente usam; (2) como o adaptador exige HTTPS com IP global, a introspecção passa pelo hostname público: fica exposta mas autenticada, a menos que o adaptador ganhe rota interna (mudança de spec, não feita); (3) sem login adicional do proxy (Access) em metadata e OAuth; (4) /mcp do quadro do Matriz nunca é redirecionado.
Aceite: resolução pública utilizável (A ou AAAA, sem exigir as duas famílias simultaneamente); TLS com SAN e cadeia pública sem CA local; metadata do adaptador com resource e issuer exatos; 401 com desafio em `/mcp`; discovery do issuer acessível; `/admin` do IdP inacessível de fora (teste negativo); origem e certificado sobrevivem a reinício.

## Limites e pendências
Varredura preserva escopo registrado: logs do adaptador, respostas do adaptador, notas brutas anteriores à sanitização, logs do harness/Keycloak e relatórios. Fora: respostas OAuth brutas, tráfego e disco/banco do IdP. Não houve nova varredura integral nesta execução.
Link da atividade e tarefas 1.1/1.7/4.4 continuam pendentes. Financeiro sem cobertura permanece indisponível, nunca zero. Sem consulta a fontes financeiras ou teste no ChatGPT.

## Continuidade e1043 (16/11/2026)
Redações corrigidas: provisionamento dos hostnames não confirmado; ausência de resource segue política medida, sem presumir invalid_target. A imagem 26.4.7 recusou `build --features=resource-indicators` (código 2, função desconhecida). A 26.8.2 foi identificada na página oficial de downloads, obtida e confirmou a função experimental no build (código 0); isso ainda não comprova o fluxo OAuth. Demonstrações A/B em execução isolada, com resultados em `demonstracao-fr-a8-e1043.md`. Spec e produção preservadas.

Resultado da continuidade: B 43/43 antes e depois; A 44 verificações com 7 falhas em cada rodada. Ver demonstracao-fr-a8-e1043.md e laboratorio/e1043/comparacao.json. Isso não altera FR-A8 nem autoriza publicação.
