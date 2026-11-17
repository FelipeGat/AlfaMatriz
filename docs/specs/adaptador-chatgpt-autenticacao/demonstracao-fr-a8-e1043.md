# Demonstração isolada FR-A8 — e1043

Data: 16/11/2026. Execuções finais: B às 16:18 e 16:27, A às 16:37 e 16:45 (America/Sao_Paulo; horários completos UTC nos JSON). Sem dado real, produção, commit, push ou publicação. Spec, plan e tasks preservados.

## Conclusão

B foi demonstrada nos critérios de audiência, antes e depois de destruir/restaurar o volume. NÃO atende ao FR-A8 atual: o IdP continua ignorando resource. A tem suporte nativo real identificado, mas NÃO foi demonstrada como configuração compatível completa: a introspecção recusou o token nominal, houve diferenças de estágio de recusa e a sessão do token de outro recurso não apareceu ativa. Não aprovar A nem converter B em conformidade sem decisão normativa e revisão independente.

| Critério | A | B |
|---|---|---|
| Keycloak | 26.8.2, resource-indicators habilitado | 26.4.7, função desligada |
| Resultado final antes / depois | 44 verificações, 7 falhas / mesmas 7 | 43/43 / 43/43 |
| Recurso correto | JWT com audiência única e tools/list aceito; chamada interna falha | audiência única e chamada com dois GETs |
| Outro resource / malformado no token | invalid_target | ignorado; audiência única do Cockpit |
| Authorize | malformado/fragmento/query recusados; outro recurso e 4 variantes chegam a código e só são recusados no token | valores únicos ignorados, mantendo audiência única |
| Múltiplos/duplicados | invalid_request nos casos testados | invalid_request; sem emissão nesses casos |
| Refresh | correto/ausente preservam audiência URI; outro/malformado recusados; rotação e reuso passam | audiência única inclusive com outro/malformado/ausente; rotação e reuso passam |
| Sem resource no fluxo | default aud = cockpit-resource | default aud = URI do Cockpit |
| Token real de outro recurso, com todas as precondições | não demonstrado: introspecção não ativa | demonstrado: assinatura/tempo, issuer+sub, escopos e sessão válidos; 401 e zero GET |
| Varredura declarada | passou antes/depois | passou antes/depois |
| Manutenção / impacto | atualização de versão, recurso experimental, configuração adicional e regressão completa ainda necessária | mantém versão; requer configuração estrita do cliente e emenda explícita do FR-A8 |

Recomendação: preservar FR-A8 enquanto a revisão independente confere os resultados e diagnostica a introspecção de A. B é alternativa técnica comprovada de audiência, com menor mudança de software, mas sua adoção exige decisão expressa do dono e revisão da spec. Não decidir pela quantidade de testes verdes. Não se demonstrou equivalência entre B e validação de resource.

## Versões, configuração e commits

Base de código: b2e0a96695f95518ff1c77af6a8410d92ef3d7ac, sobre 17b2236, branch Felipe. Demonstração em alterações locais, sem commit novo. Node observado: v22.23.3. Imagens reais:

- B: quay.io/keycloak/keycloak:26.4.7, digest sha256:9409c59bdfb65dbffa20b11e6f18b8abb9281d480c7ca402f51ed3d5977e6007.
- A: quay.io/keycloak/keycloak@sha256:c68e286cacd87b942ac1939a0a1481461109d6acd3a57dc496969a319a76bbf0, versão 26.8.2 confirmada pelo binário. A imagem 26.4.7 recusou build --features=resource-indicators com saída 2; a 26.8.2 compilou a função, saída 0, anunciada experimental.

Ambas usam realm descartável, MFA real, cliente dedicado, PKCE S256, mapper de sub e scopes de leitura existentes. Removeu-se SOMENTE no cliente descartável o scope padrão roles, que traz o mapper automático audience-resolve; a configuração inicial não passava em audiência única. Offline_access removido dos scopes opcionais; o pedido foi recusado com invalid_scope na autorização, não concedido. Não se testou refresh offline.

B: mapper customizado fixo para https://adaptador.cockpit.test/mcp. A: cliente recurso cockpit-resource com resource_url para essa URI e mapper Included Client Audience apontando para cockpit-resource. Na prova negativa cria-se outro cliente APENAS no laboratório, com outra audiência, mesma conta e scopes; ele é removido após a prova. Nada disso altera o IdP de produção.

## Falhas de A e limites de interpretação

As mesmas sete falhas ocorreram antes e depois da restauração:

- A_controle_positivo_dois_gets: o JWT passa e tools/list retorna ferramentas, mas a chamada nominal não realiza os dois GETs. Consulta suplementar aos eventos do IdP encontrou INTROSPECT_TOKEN_ERROR / invalid_token. A causa da incompatibilidade de introspecção NÃO foi determinada; não atribuir a ambiente nem presumir defeito do produto.
- A_authorize_outro, A_authorize_barra_final, A_authorize_host_maiusculo, A_authorize_porta_padrao e A_authorize_porta_diferente: o teste exige recusa no authorize; houve código, seguido de HTTP 400 / invalid_target no token. Isso não comprova emissão de token utilizável para outro destino. A pertinência dessa exigência de estágio deve ser conferida pelo revisor contra protocolo e política local, sem mudar silenciosamente o critério.
- A_outro_token_sessao_ativa: a introspecção não confirmou sessão ativa para o token de outro recurso. Assim, a recusa ponta a ponta NÃO fica isolada por audiência em A.

A linha recusa_isolada_por_audiencia do harness verifica o contraste LOCAL do verificador JWT (mesmo token com configuração de audiência diferente). Ela não substitui as demais precondições. comparacao.json agrega assinatura/identidade/tempo, scopes, sessão ativa, audiência isolada e 401/zero GET; esse conjunto é false em A e true em B. Não usar uma linha local positiva para aprovar o conjunto.

## Evidências e reexecução

Artefatos sanitizados: deploy/cockpit-adaptador/laboratorio/e1043/{A,B}/, com relatórios, varreduras, logs do harness, digests e hashes dos três arquivos executados. comparacao.json reúne os resultados e as precondições da prova negativa. inspecionar-eventos.mjs é a sonda suplementar: só publica contagens por tipo/código de erro, nunca eventos completos ou tokens. node-final.txt registra 37 testes aprovados.

Os hashes iniciais e finais são iguais dentro de CADA execução final. Relatórios históricos de 92 verificações não foram sobrescritos nem contados como testes desta rodada. A restauração destruiu o volume e recriou o banco por backup na mesma versão de cada alternativa.

Comandos efetivamente usados, a partir da raiz do worktree:

```bash
ALTERNATIVA=B LAB=/tmp/cockpit-e1043-B4 deploy/cockpit-adaptador/laboratorio/executar-alternativas.sh
ALTERNATIVA=A KC_IMG=quay.io/keycloak/keycloak@sha256:c68e286cacd87b942ac1939a0a1481461109d6acd3a57dc496969a319a76bbf0 KC_FEATURES=resource-indicators LAB=/tmp/cockpit-e1043-A deploy/cockpit-adaptador/laboratorio/executar-alternativas.sh
node --test deploy/cockpit-adaptador/test/*.test.mjs
```

Usar diretórios LAB NOVOS ao repetir. Os nomes de rede/container/volume do runner são fixos e dedicados; rodar UMA alternativa por vez. O script destrói seus próprios recursos Docker ao terminar, preservando o material efêmero em LAB. Nunca alterar scripts enquanto executam. A retorna saída 2 por uma rodada falha antes e outra depois; B retorna 0.

Tentativas preliminares NÃO aprovadas: B inicial falhou na audiência única; B2 teve expectativas excessivas sobre recusa de parâmetros repetidos e offline_access e foi interrompida antes da restauração por edição do runner em execução; B3 parou na conferência de caminho relativo do script, antes do IdP. Corrigidos esses problemas, B4 rodou integralmente com código congelado. Não somar essas tentativas ao resultado final.

## Escopo da varredura

Antes da sanitização: saídas originais do adaptador, respostas HTTP/MCP, notas do harness; depois da rodada: logs do harness e Keycloak, relatórios e as contagens suplementares de introspecção em A. Controles positivos de detecção e texto limpo passaram. Valores dinâmicos conhecidos são verificados em memória; a varredura posterior usa os valores-base preservados no estado sintético e padrões. Não declarar cobertura integral de todo segredo transitório nos logs do IdP.

FORA DO ESCOPO: respostas OAuth brutas (tokens/códigos em memória), tráfego bruto e disco/banco do IdP. Backups, CA/chaves, estado e arquivo de ambiente sintéticos NÃO entraram no pacote. As quatro varreduras finais passaram somente nesse escopo.

## Retorno, custo e pendências

A nunca abriu o banco de B: volumes novos e backups separados. O backup da 26.4.7 permanece em /tmp/cockpit-e1043-B4/backup; a restauração na própria 26.4.7 passou. Retorno planejado: parar a candidata, voltar ao digest 26.4.7 e restaurar SOMENTE seu backup/volume anterior. Nunca abrir banco migrado pela 26.8.2 na 26.4.7. Não houve ensaio adicional de mudança de versão sobre banco real nem retorno após implantação; não foi implantado nada.

Custo financeiro e dimensionamento não medidos. A acrescenta esforço de upgrade, regressão e manutenção de função experimental; B reduz a troca de software, mas exige manter audiência única (inclusive novos mappers/scopes) e aceitar documentalmente a ausência de validação de resource. Isso é impacto técnico, não preço estimado.

Próximo passo: QA independente do diff e evidências, com atenção às sete falhas de A e à composição das precondições. Nenhuma decisão normativa solicitada antes desse parecer. Hostnames continuam com provisionamento não confirmado; TLS público do Cockpit e ChatGPT não testados. O TLS da Matriz não comprova o do Cockpit.

Link da atividade, tarefas 1.1/1.7/4.4 e cobertura financeira continuam pendentes. Financeiro sem cobertura permanece indisponível, nunca zero. Nenhuma fonte financeira foi consultada.

Fontes oficiais abertas em 16/11/2026: [downloads do Keycloak](https://www.keycloak.org/downloads) (26.8.2) e [integração MCP](https://www.keycloak.org/securing-apps/mcp-authz-server) (resource-indicators experimental). Evidência da versão/configuração vem também dos binários e das execuções reais acima. Não se renovou nesta rodada o parecer normativo OpenAI/MCP/RFC do diagnóstico anterior.

## Atualização do diagnóstico — e1058, 17/11/2026

Os resultados acima são históricos e não foram sobrescritos. A falha de introspecção nominal foi reproduzida e isolada na retomada e1058: o cliente OAuth solicitante não está na audiência; o cliente recurso confidencial com clientId igual à URI canônica está. Com o MESMO JWT/sessão, a primeira introspecção é inativa e a segunda ativa, mantendo audiência única. A correção de configuração preserva a checagem de audiência e separa credencial OAuth, introspecção e Bearers internos.

A nova bateria completa em 26.8.2 por digest registrou **56 verificações com cinco falhas antes e depois da restauração**. As falhas são apenas os cinco critérios locais de recusa já no authorize. As cinco barreiras finais separadas (`400 invalid_target`, sem token), token nominal com dois GETs de controle, refresh, precondições do token real de outro recurso e sua recusa com 401/zero GET passaram nas duas metades. Varreduras delimitadas aprovadas. Evidências novas em `laboratorio/e1058/A-completa`; relatório e comandos em `diagnostico-a-e1057.md`.

**Comparação atualizada:** A é tecnicamente viável para emissão validada por resource, introspecção nominal e recusa por audiência nesta configuração de laboratório. Isso retira o impedimento técnico original de introspecção; NÃO aprova publicação, conformidade integral ou o critério de recusa antecipada. Sua adoção exige manutenção da 26.8.2, clientes de recurso/introspecção, regressão a cada atualização e acompanhamento da função experimental. B continua com evidência histórica 43/43 nas duas metades (não reproduzida em e1058), menor troca de software, mas ignora resource e exige alteração explícita do FR-A8. Custo financeiro e dimensionamento não foram medidos.

**Recomendação:** submeter a configuração corrigida de A e o veredito normativo de estágio à reprodução/revisão independentes antes da decisão. A recusa no token satisfaz a barreira final de emissão testada; os cinco critérios antecipados permanecem falhos. A RFC permite erro nos dois endpoints e recomenda recusa antecipada; MCP não estabelece esse estágio como MUST e recomenda aceitar maiúsculas no esquema/host. Não transformar essas distinções em alteração silenciosa da spec. O ensaio adicional com dois recursos permitidos é registrado separadamente no diagnóstico e1057/e1058.

Retorno continua exigindo **imagem anterior junto do banco anterior restaurado em volume separado**, sem abrir banco migrado na versão antiga. Hostnames do Cockpit seguem sem resolução local utilizável em 17/11; acesso ao painel Cloudflare e ao host de implantação é a intervenção operacional necessária. Não há TLS público do Cockpit nem consulta real no ChatGPT demonstrados.

Fechamento complementar: modo focado `diagnostico-a` passou **33/33 antes e 33/33 depois**, incluindo A→A/B→B positivos com dois recursos permitidos e A→B/B→A recusados. As duas varreduras delimitadas passaram. Isso fecha a ressalva específica de binding no fluxo code testado, sem estender a prova a offline ou produção. Manifesto consolidado em `laboratorio/e1058/comparacao.json`; reprodução independente permanece o próximo portão.
