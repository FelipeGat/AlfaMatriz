# Diagnóstico focado de A — e1057

Data: 16/11/2026, America/Sao_Paulo. Base b2e0a96695f95518ff1c77af6a8410d92ef3d7ac; diff local herdado de e1043 e da tentativa interrompida e1044–e1049. Sem alteração da spec, commit, push ou produção.

## Retomada e proveniência

Ao retomar, e1049 ainda executava em segundo plano, apesar do encerramento da sessão anterior. Não foi iniciada execução concorrente nem editado seu harness. Os relatórios e1044/e1046/e1047 são históricos e alguns são incompletos: não constituem aprovação. O código herdado já configura cliente confidencial de recurso com clientId igual à URI do recurso e usa sua própria credencial para introspecção. A prova controlada desta hipótese e a reprodução nova devem ser verificadas nos artefatos e1057, sem ler estado, chaves, env ou backups.

## Causa candidata e fundamento oficial

O código oficial da tag 26.8.2, AccessTokenIntrospectionProvider.verifyAudience, exige que authenticatedClient.clientId pertença ao aud original quando presente; usa o aud transformado apenas como fallback, sem unir os dois conjuntos. Se não pertence, retorna active=false e registra invalid_token. Portanto cockpit-chatgpt, que é o cliente solicitante, não serve automaticamente como cliente de introspecção de um token com aud igual à URI MCP. Não usar as opções de compatibilidade que desligam a checagem. A solução candidata mantém a checagem: registrar servidor de recursos confidencial, clientId igual à URI canônica, resource_url igual à URI e mapper Included Client Audience no cliente solicitante. Credencial OAuth do ChatGPT, credencial de introspecção e Bearers internos permanecem separados.

Fonte reaberta nesta rodada: https://raw.githubusercontent.com/keycloak/keycloak/26.8.2/services/src/main/java/org/keycloak/protocol/oidc/AccessTokenIntrospectionProvider.java (verifyAudience e introspectionChecks).
Configuração resource_url/Included Client Audience: https://www.keycloak.org/securing-apps/mcp-authz-server . A função continua experimental e sujeita a mudanças incompatíveis.

## Veredito de estágio: protocolo versus política local

Fontes reabertas em 16/11/2026:
- https://www.rfc-editor.org/rfc/rfc8707.html , §§2, 2.1 e 2.2.
- https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization , Resource Parameter Implementation e Token Handling.

MCP exige resource no authorize e no token e validação do destinatário pelo servidor de recursos. Não impõe um MUST de recusa de recurso desconhecido já no authorize. RFC 8707 §2.1 recomenda rejeitar a autorização quando o servidor não aceita o recurso; §2 permite invalid_target em autorização ou token e §2.2 deixa os recursos aceitos sob política do AS. A recusa no token impede emissão de access token utilizável e satisfaz a barreira final de emissão, mas não comprova a recomendação de recusa antecipada. Não declarar conformidade integral com toda a RFC só com essa observação.

Os cinco critérios A_authorize_outro/barra_final/host_maiusculo/porta_padrao/porta_diferente exigem estágio antecipado adicional: permanecem visíveis e não serão silenciosamente convertidos em aprovação. Acrescentar resultados separados para a barreira final no token. O FR-A8 exige validação de resource no provedor, sem nomear explicitamente o estágio; o aceite da diferença observada depende da revisão independente, preservando seu texto. Maiúsculas no host têm ainda recomendação MCP de aceitação por interoperabilidade, portanto rejeitá-las não deve ser descrito como obrigação normativa. Barra/porta são política de correspondência da URI testada, não regra universal de equivalência. Resource ausente segue política efetivamente observada, sem presumir invalid_target.

## Hostname/TLS e intervenção

Consulta DNS local nesta rodada: cockpit.alfasolucoes.cloud e auth-cockpit.alfasolucoes.cloud retornaram EAI_NONAME. Isso mostra ausência de resolução utilizável desta máquina, não prova estado do painel Cloudflare. Não há cloudflared/tailscale instalados aqui nem ferramenta conectada que administre esta zona. O ingresso do repositório é um modelo; não foi verificado o túnel operante.

Intervenção necessária na etapa operacional: acesso ao painel Cloudflare da zona alfasolucoes.cloud e ao host de implantação para definir os destinos reais, criar os dois hostnames no túnel/ingresso e aplicar allowlist. Não enviar credenciais no chat. Destinos/portas ainda precisam de confirmação no host; não inventar IP ou porta. O diagnóstico e1034 contém a proposta de rotas OAuth/MCP, incluindo login-actions/resources, token/refresh, discovery/JWKS, introspecção e logout condicionado ao uso; administração permanece privada. Após provisionar, validar DNS público, certificado com cadeia pública, 401/desafio de /mcp, metadata/discovery e fluxo MFA. TLS da Matriz e CA local do laboratório não aprovam TLS do Cockpit. Não é necessário mexer na conta ChatGPT agora.

## Comparação e retorno

A exige upgrade para 26.8.2 por digest, função experimental, cliente de recurso/introspecção e regressão de login, refresh, MFA, revogação e restauração. B mantém 26.4.7 e menor alteração de software, mas ignora resource e requer mudança explícita do FR-A8; seus testes de audiência não são conformidade com o requisito atual. Não há estimativa monetária ou dimensionamento medidos.

Retorno: guardar imagem/digest 26.4.7 e backup consistente do banco anterior; parar candidata, restaurar esse banco em volume separado e iniciar a imagem anterior. Nunca abrir banco migrado pela nova versão com a versão antiga. A restauração de laboratório na mesma versão não prova downgrade de banco.

## Limites

Varredura limitada às saídas/logs declarados pelo harness. Respostas OAuth brutas, tráfego e disco/banco do IdP ficam fora; material sintético e backups permanecem fora do Git. Fontes financeiras seguem indisponíveis sem total zero. Link da atividade, tarefas 1.1/1.7/4.4, TLS público e consulta real no ChatGPT permanecem pendentes.

## Revisão normativa independente nesta rodada

Revisor Codex em processo separado reabriu RFC, MCP e código oficial 26.8.2: aprovado o veredito de barreira final, com ressalvas de estágio e URI. Solicitou também cruzar authorize=outro/token=correto e authorize=correto/token=outro para conferir vínculo ao grant original; esses casos foram incluídos no plano da prova focada. É revisão normativa, não reprodução do laboratório.

## Evidência intermediária acompanhada

A execução e1049 já estava ativa ao iniciar esta rodada. A metade antes do backup registrou 44 verificações, cinco falhas exclusivamente nos critérios de estágio A_authorize_*. Controle nominal com dois GETs, precondições de outro token e varredura delimitada passaram. Essa evidência é intermediária; a restauração ainda precisa terminar antes do fechamento. Artefatos sanitizados em laboratorio/e1057/A-completa-e1049. Nenhum log bruto, estado, env, chave ou backup foi copiado.

## Retomada e1058 — 17/11/2026

Após o reinício, conferidos `git status`, `git diff --stat` e instruções do projeto no worktree `alfamatriz-felipe-central-ia`. HEAD permanece b2e0a96695f95518ff1c77af6a8410d92ef3d7ac. As alterações herdadas foram preservadas; `spec.md` está sem diff e seu SHA-256 é c267ce341b759b41b2cf3a64d779364788ea4b6e93045cf0cb64b2b108dbe15a. Nenhuma publicação ou commit nesta retomada.

A evidência histórica e1049 está completa: relatórios antes e depois registram 44 verificações com as mesmas cinco falhas `A_authorize_*`. Isso substitui apenas a observação de execução intermediária acima; não é uma reprodução nesta retomada. Seu hash de `lab.mjs` difere do harness atual, que contém os controles causais e os casos cruzados. Não atribuir os novos controles ao resultado histórico.

Fontes oficiais reabertas em 17/11/2026: código `AccessTokenIntrospectionProvider.java` na tag 26.8.2 (`verifyAudience`, linhas 295–323), guia MCP do Keycloak, RFC 8707 §§2–2.2 e autorização MCP 2026-07-28. O código verifica o clientId autenticado na audiência original, usando a transformada somente se a original for nula; sem correspondência, registra `invalid_token`. Não ativar as opções de compatibilidade que pulam essa verificação.

Precisão normativa: a recomendação de rejeitar recurso inaceitável no authorize em RFC 8707 §2.1 usa `should` minúsculo. A seção 2 define `invalid_target` para respostas de autorização **ou** token. Os cinco critérios locais exigem recusa antecipada; a recusa no token não os transforma em aprovados. O MCP exige envio nos dois endpoints e validação de destinatário, sem estabelecer esse estágio antecipado como MUST. Aceitar maiúsculas em esquema/host é um SHOULD do MCP; sua recusa não pode ser vendida como requisito de conformidade. Uma conclusão de conformidade integral continua dependendo da revisão, inclusive dos casos cruzados de vínculo ao grant.

Nova execução sequencial, volume/realm novos, CA confiada só no processo de laboratório, APIs fictícias e rede Docker interna:

```bash
LAB=/tmp/cockpit-lab-e1058 ALTERNATIVA=A \
KC_IMG=quay.io/keycloak/keycloak@sha256:c68e286cacd87b942ac1939a0a1481461109d6acd3a57dc496969a319a76bbf0 \
KC_FEATURES=resource-indicators \
bash deploy/cockpit-adaptador/laboratorio/executar-alternativas.sh
```

O harness atual mantém os cinco critérios antecipados e acrescenta `A_barreira_final_token_*`, o contraste do mesmo JWT entre os dois clientes de introspecção e as duas divergências authorize/token. Nenhuma asserção foi relaxada nesta retomada. Resultado novo será registrado abaixo quando a restauração terminar.

Verificações independentes já terminadas nesta retomada: 37/37 testes Node; `git diff --check` limpo. DNS local dos dois candidatos retorna `ENOTFOUND`; `cloudflared` e `tailscale` não estão no PATH e não foi encontrada ferramenta conectada para administrar a zona. A ação operacional exata continua sendo disponibilizar acesso autorizado ao painel Cloudflare e ao host escolhido, confirmar origem/porta dos dois serviços e aplicar os hostnames/allowlist propostos. Não enviar segredos pelo chat. Não foi aberta tarefa no quadro nem requisitada mudança de produção.

Revisão estática/normativa independente e1058: confirmou a coerência da causa e da separação de estágios, sem executar o laboratório. Ressalva: os casos cruzados com apenas um mapper permitido demonstram recusa na configuração restrita, mas não isolam vínculo ao grant frente a dois recursos permitidos. Não alegar essa prova mais forte sem controles A→A/B→B e negativas A→B/B→A com ambos autorizáveis exclusivamente no realm descartável.

Risco upstream reconferido em 17/11/2026: issue https://github.com/keycloak/keycloak/issues/53261 e PR https://github.com/keycloak/keycloak/pull/53642 continuam abertos. O relato trata do refresh offline e não constitui reprodução do defeito na imagem desta rodada. O laboratório mantém `offline_access` não concedido; não presumir compatibilidade do cliente ChatGPT real com essa política. Não há preço, capacidade de memória de produção ou custo de manutenção medidos.

### Resultado novo: A completa e1058

Execução concluída, código de saída 2: 56 verificações antes e 56 depois da destruição/restauração, cinco falhas em cada metade. São exatamente `A_authorize_outro`, `A_authorize_barra_final`, `A_authorize_host_maiusculo`, `A_authorize_porta_padrao` e `A_authorize_porta_diferente`. As cinco barreiras finais adicionais no token passaram (`400 invalid_target`, sem access token). Essas falhas permanecem falhas do critério antecipado, sem reclassificação silenciosa.

**Causa comprovada nesta execução:** para o mesmo JWT e a mesma sessão existente, introspecção com `cockpit-chatgpt` fora do `aud` retorna inativa; com o cliente recurso, clientId igual à URI canônica presente no `aud`, retorna ativa com a identidade esperada. A audiência continua única. Isso reproduz o comportamento que gerava o `invalid_token` original e isola a correção de configuração, sem desabilitar a checagem de audiência nem ampliar o token. `iniciar.mjs` usa a credencial do cliente recurso para introspecção; login/troca usam o cliente OAuth dedicado. Código produtivo do adaptador não foi alterado nesta retomada.

O token nominal foi aceito pelo adaptador, com dois GETs fictícios de controle. O token real de outro recurso teve assinatura/identidade/tempos, escopos, sessão ativa e audiência única própria verificados separadamente; o adaptador respondeu 401 e fez zero GET. Todos esses controles passaram nas duas metades. Refresh nominal, rotação/reuso, recusas de recurso diferente/malformado e ausência com política padrão passaram; offline não foi concedido.

As duas varreduras delimitadas passaram. Copiados para `deploy/cockpit-adaptador/laboratorio/e1058/A-completa` somente relatórios, varreduras, hashes e identificadores públicos da imagem, após conferir `ok` e igualdade de hashes inicial/final. Não foram copiados logs brutos, estado, ambiente, certificados, chaves ou backup. Os hashes desta bateria correspondem ao harness **antes** do acréscimo focado descrito a seguir; cada conjunto mantém sua própria proveniência.

### Ensaio complementar do vínculo ao grant

Depois de concluir A completa, acrescentadas quatro asserções apenas em `focoDiagnostico`: com os dois mappers autorizáveis no realm descartável, A→A e B→B devem emitir com audiência única própria; A→B e B→A devem recusar com `400 invalid_target`, sem token. Esse acréscimo resolve a ressalva estática sobre confusão entre lista permitida e vínculo ao grant se seus resultados passarem; não altera as cinco asserções antecipadas nem a spec.

```bash
LAB=/tmp/cockpit-lab-e1058-binding ALTERNATIVA=A MODO_LAB=diagnostico-a \
KC_IMG=quay.io/keycloak/keycloak@sha256:c68e286cacd87b942ac1939a0a1481461109d6acd3a57dc496969a319a76bbf0 \
KC_FEATURES=resource-indicators \
bash deploy/cockpit-adaptador/laboratorio/executar-alternativas.sh
```

Sintaxe validada por `node --check deploy/cockpit-adaptador/laboratorio/lab.mjs`. Ensaio novo em execução sequencial; não confundir seu escopo focado com repetição integral da matriz de URI/refresh.

### Fechamento da retomada e1058

Ensaio complementar concluído com saída 0: **33/33 antes e 33/33 depois da destruição/restauração**, duas varreduras delimitadas aprovadas. Os quatro `A_binding_dois_recursos_*` passaram em ambas as metades: cada recurso permitido emite para si, mas trocar o recurso entre autorização e token dá `400 invalid_target`, sem token. Mantiveram-se ativos os controles causais e a prova negativa por audiência com todas as precondições válidas. Artefatos sanitizados em `laboratorio/e1058/A-binding`; comparação consolidada e hashes dos artefatos em `e1058/{comparacao.json,manifesto.sha256.json}`. Cada execução teve hashes inicial/final iguais; não confundir hashes entre completa e focada, pois o acréscimo de binding foi feito entre elas.

**Conclusão:** A é tecnicamente viável na configuração de laboratório corrigida, no fluxo code e refresh online exercitados. A causa da introspecção foi comprovada e a correção não relaxa as proteções. Não há aprovação integral do FR-A8/publicação: os cinco critérios de estágio continuam falhos e a recomendação MCP de aceitar maiúsculas precisa ser considerada na revisão de interoperabilidade. O diagnóstico de barreira final tem revisão estática/normativa independente; a reprodução independente das duas execuções novas foi encaminhada, não realizada por aquele revisor nesta rodada.

**Comparação/recomendação:** preferir avaliar A corrigida em QA independente antes da decisão normativa, preservando a spec. A demanda upgrade/digest, cliente recurso dedicado e credencial própria de introspecção, regressão e acompanhamento da função experimental; offline permanece não concedido. B mantém 26.4.7 e menor mudança, mas ignora resource e só pode ser escolhida mediante alteração explícita da spec. B não foi reexecutada nesta retomada. Dimensionamento, custo monetário e compatibilidade real do ChatGPT não foram medidos.

**Manifesto do trabalho desta retomada:** acréscimo focado em `laboratorio/lab.mjs`, orientação correspondente em `laboratorio/README.md`, continuidade neste diagnóstico e na comparação e1043 e novos relatórios/hash/manifesto em `laboratorio/e1058`. Alterações herdadas em `kc.mjs`, runner, e1043/e1057 e diagnóstico e1034 preservadas. Sem novo commit, push, IdP substituído ou publicação; spec intacta. Materiais sintéticos e backups permanecem somente em `/tmp/cockpit-lab-e1058` e `/tmp/cockpit-lab-e1058-binding`, fora do pacote de revisão.

**Como reproduzir:** em checkout separado de b2e0a96, sobrepor apenas os arquivos sanitizados do harness atual (`lab.mjs`, `kc.mjs`, `executar-alternativas.sh`) e documentação; executar os dois comandos acima, um por vez e com LABs novos. Esperado: bateria completa mantém cinco falhas antecipadas visíveis; focada passa todos os controles. Conferir relatórios antes/depois, varreduras, digest e hashes; nenhuma leitura de `validacao-keycloak`, ambiente, chaves, estado ou backups pelo revisor. O harness gera e consome suas próprias credenciais sintéticas. Não usar APIs ou identidades reais.

Conferência independente final e1058: sem divergências materiais no código/relatórios; confirmou 56/5 e 33/0 nas respectivas metades, quatro varreduras, 17 entradas do manifesto e hashes/digest. A ressalva específica de binding está fechada pelas evidências apresentadas, sujeita à reprodução. Esse revisor não executou Docker; não é reprodução independente nem aprovação de publicação.

## Veredito normativo e critérios revisados (17/11/2026, e1061)

Fontes lidas em texto bruto (não em resumo): RFC 8707 (rfc-editor.org/rfc/rfc8707.txt), MCP Authorization rev. 2026-07-28 e `AccessTokenIntrospectionProvider.java` da tag 26.8.2.

- **Recusa só no token atende ao protocolo?** Sim. RFC 8707 §2: `invalid_target` vale "in response to an authorization request or access token request". §2.1 diz apenas "it should reject" no authorize. O MCP exige que o cliente envie `resource` nas duas requisições e que o servidor valide a audiência; não exige recusa no authorize.
- **Recusa antecipada:** política adicional da nossa spec, não requisito externo. Justificativa para não exigi-la: o resultado de segurança é o mesmo (nenhum access token emitido para o recurso recusado).
- **Vínculo recurso↔código:** a RFC §2.1 diz que o recurso vale para "the full authorization grant", sem exigir o vínculo. O Keycloak 26.8.2 o aplica (4 `A_binding_dois_recursos_*`, trocas cruzadas recusadas). É comportamento do IdP comprovado em laboratório, não exigência normativa.
- **URI:** host/caminho/porta diferentes e fragmento/malformado são outro recurso ou inválidos. Host em maiúsculas e barra final: o MCP só diz SHOULD aceitar/usar a forma canônica; `:443` as fontes lidas não tratam. **Política desta versão: estrita**, as três variantes são recusadas. Isso pode recusar clientes que enviem essas formas; não se declara equivalência.
- **Introspecção:** `verifyAudience()` exige o cliente que introspecta na audiência do token. Usa-se a credencial do cliente de recurso; os dois atalhos que dispensam a checagem não são usados.

**Critério alterado (aprovado pelo dono em 17/11/2026):** para `outro`, `barra_final`, `host_maiusculo`, `porta_padrao`, `porta_diferente`, o antigo `A_authorize_<nome>` (recusa no authorize) passa a `A_recusa_sem_token_<nome>`: `invalid_target` no authorize OU no token, sem access token emitido. Os relatórios e1043/e1058/e1060 permanecem como **falhas contra o critério antigo**; não são reclassificados.

**Resultado e1061** (laboratório novo, Keycloak 26.8.2 por digest, `resource-indicators`, volume novo, destruição e restauração): 51 verificações antes e 51 depois, 0 falhas; os cinco casos recusados no token (400 `invalid_target`, `access_token=não`). Varreduras delimitadas ok nas duas metades (mesmas exclusões: respostas OAuth brutas, tráfego, disco do IdP). Artefatos em `deploy/cockpit-adaptador/laboratorio/e1061/A-completa-revisada`. Hashes: lab.mjs acabdf91…, kc.mjs ba28703f…, executar-alternativas.sh 45bddccf…. Produzido por mim nesta rodada; ainda sem reprodução independente. Restauração na mesma versão: o retorno à 26.4.7 exige restaurar imagem e banco anteriores juntos, nunca abrir banco migrado na versão antiga. Função experimental: manutenção a cada upgrade do Keycloak e issue #53261 (refresh offline) aberta segundo o diagnóstico anterior.

## Encaminhamento de DNS/TLS (proposta; nada provisionado ou verificado)

| Item | Proposta |
|---|---|
| Hosts | `cockpit.alfasolucoes.cloud` (adaptador) e `auth-cockpit.alfasolucoes.cloud` (Keycloak) |
| DNS | registros públicos (CNAME do túnel Cloudflare ou A/AAAA); só uma família já basta |
| TLS | certificado publicamente confiável na borda; independente do TLS da Matriz |
| Adaptador, público | `POST /mcp`; `GET /.well-known/oauth-protected-resource` |
| IdP, público (a confirmar no laboratório) | `GET /realms/<realm>/.well-known/openid-configuration`; `GET/POST .../protocol/openid-connect/auth`, `/token`, `/certs`; `/login-actions/*`; `/resources/*`; logout só se medido |
| Introspecção | `POST .../token/introspect` é adaptador→IdP: preferir origem interna; hoje a spec usa o issuer público autenticado; tornar interna exige mudança de spec |
| Bloqueado | `/admin`, `/realms/master`, console |
| Origens/portas | a confirmar com quem administra o host de implantação |

**Ação que depende de você:** acesso ao Cloudflare (criar os dois hostnames e o túnel/ingresso) e ao host de implantação (origens e portas). Critério de aceite: resolução pública, TLS sem CA local, 401 com `WWW-Authenticate` em `/mcp`, discovery com o issuer correto, rotas de admin recusadas.
