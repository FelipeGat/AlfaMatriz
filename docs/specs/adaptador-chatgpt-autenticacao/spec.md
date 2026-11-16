# Spec: autenticação do adaptador Cockpit (ChatGPT → adaptador → APIs internas)

Status: revisão 3, corrigida em 16/11/2026 após parecer da revisão 2; revisão independente desta versão aprovada para implementação local em e995. Código dos clientes internos iniciado após aprovação; interoperabilidade e publicação não aprovadas. Frente nova, aberta pelo pedido e990.

## Fontes oficiais (reabertas em 16/11/2026, segunda leitura)
- https://developers.openai.com/plugins/build/auth
- https://developers.openai.com/api/docs/guides/custom-mcp-server

Reabertura direta das páginas oficiais em 16/11/2026 nesta revisão; seções de resource, issuer, escopos e desafio MCP conferidas. Requisitos devem ser reconferidos contra o provedor real antes de publicar. Não é evidência de configuração da conta.

Requisitos (leitura de 16/11/2026):
1. Espera-se um fluxo OAuth 2.1 conforme a autorização do MCP. O ChatGPT usa PKCE com `S256`; metadata do servidor de autorização sem `S256` em `code_challenge_methods_supported` torna o MCP não suportado.
2. O MCP publica protected-resource metadata e responde 401 com `WWW-Authenticate` apontando para ela.
3. **Identificação do cliente OAuth, três formas:** CIMD (preferida, quando o servidor suporta e o criador escolhe), DCR (`registration_endpoint`) ou **cliente OAuth predefinido** (credenciais estáticas de cliente informadas na configuração; métodos comuns `none`, `client_secret_post`, `client_secret_basic`).
4. **Provedor:** pode-se usar servidor de autorização próprio, mas a página "recomenda fortemente" um provedor de identidade estabelecido (discovery, CIMD/DCR, eco de `resource` no token).
5. **`iss` (RFC 9207):** `authorization_response_iss_parameter_supported: true` só se o servidor devolver `iss` em TODA resposta de autorização, sucesso e erro, idêntico ao `issuer` do metadata; ChatGPT rejeita se faltar ou divergir. Servidores que cumprem isso usam o callback estável `https://chatgpt.com/connector_platform_oauth_redirect`; os demais, `https://chatgpt.com/connector/oauth/{callback_id}`. Copiar a URI exata da página de gerenciamento para a allowlist.
6. `resource` vai no authorize e no token; o token o leva em `aud`.
7. Por requisição, tratar o token como não confiável: assinatura/issuer (JWKS), `exp`, `nbf`, `aud` e escopos; falha → 401 com `WWW-Authenticate`. `securitySchemes` por ferramenta declara os escopos necessários.
8. Transporte: SSE ou streaming HTTP. O ChatGPT respeita `readOnlyHint`; ferramenta sem ele é tratada como escrita e pede confirmação.
9. Tunnel: a UI oferece "Tunnel" (Secure MCP Tunnel) no lugar da URL. Funcionamento e disponibilidade na conta: não verificados (T-1).

### Credencial de cliente OAuth × chave fixa de acesso ao MCP
- **Credencial estática de cliente OAuth** (client_id/secret do cliente predefinido): identifica o ChatGPT perante o servidor de autorização. Permitida, **não dá acesso ao MCP**: o acesso exige o fluxo authorization code + PKCE com login do Felipe e token com `aud`/escopos.
- **Chave fixa / API key / token estático no cabeçalho do MCP**: a página não prevê; proibida (FR-A6). Isso invalida o procedimento de `conexao-chatgpt.md` para o conector MCP; ele vale só para GPT com Actions.

## Duas fronteiras
### A. ChatGPT → adaptador (OAuth 2.1, code + PKCE S256)
- FR-A1 **Identidade exclusiva:** no modo escolhido, o issuer é o issuer exato do realm Keycloak, nunca a URL do adaptador. A identidade autorizada é o par exato `(issuer, sub)` configurado no servidor, sem fallback por nome ou e-mail e sem aceitar issuer enviado pelo cliente. O adaptador recusa qualquer outro par antes de consultar fontes. O IdP restringe o cliente ao usuário Felipe e exige MFA; a checagem independente no adaptador continua obrigatória. Configuração ausente ou vazia recusa tudo. O sub real só será obtido no provisionamento autorizado, sem reproduzi-lo no chat.
- FR-A2 Escopos separados: `cockpit.matriz.ler`, `cockpit.gestor.ler`. Sem escopo de escrita.
- FR-A3 Access token 15 min; refresh com rotação e detecção de reutilização (reuso revoga a família); revogação possível; `aud` = URL canônica do adaptador; código de autorização uso único, vida ≤ 60 s, preso a `client_id`, `redirect_uri` e `code_challenge`.
- FR-A4 Toda ferramenta tem `readOnlyHint: true` E isso é verdade no servidor: o adaptador só emite GET às APIs; não existe código de escrita.
- FR-A5 Recusa registrada sem segredo: quem (sub ou "desconhecido"), quando, motivo.
- FR-A6 Sem chave fixa "para facilitar".
- FR-A7 **Issuer e audiência distintos:** protected-resource metadata publica `resource` igual à audiência HTTPS canônica do adaptador e `authorization_servers` contendo apenas o issuer do realm. Discovery, JWT e introspecção devem concordar com o issuer configurado. O IdP é responsável por authorize/token, PKCE S256, códigos de uso único, refresh rotativo, assinatura, JWKS e `iss` nas respostas de autorização. Só anunciar suporte RFC 9207 depois de testar sucesso e erro reais. Copiar o callback efetivamente exibido pelo ChatGPT, sem curinga. Não substituir o issuer do IdP pelo resource do adaptador.
- FR-A8 **Cliente escolhido:** cliente OAuth predefinido no Keycloak, com authorization code + PKCE S256; DCR e CIMD desabilitados nesta entrega. A credencial de cliente identifica o ChatGPT no IdP e não autoriza acesso direto ao MCP. Validação obrigatória do parâmetro `resource` e da audiência do token no provedor real; um mapper estático sem teste negativo para outro resource não comprova conformidade.
- FR-A9 **SSRF e DNS:** discovery/JWKS/introspecção somente de destinos HTTPS explicitamente aprovados, sem URL derivada de token, `jku`, `x5u` ou entrada da ferramenta. CIMD não é buscado pelo adaptador. Se for introduzido depois, exige nova revisão e a mesma política. Resolver A e AAAA; recusar o destino inteiro se qualquer resposta for não global, incluindo RFC1918, CGNAT/tailnet, loopback, link-local, IPv6 ULA/link-local/loopback, IPv4 mapeado em IPv6 e metadata. Recusar literal IP, userinfo, porta não aprovada e redirect. Fixar um IP validado na conexão, preservando SNI e validação do certificado pelo hostname; conferir peer conectado. Não resolver novamente dentro do cliente HTTP. Revalidar cada nova conexão/retry, inclusive após expiração do DNS. DNS misto ou mudança para IP privado deve falhar sem conexão ao IP proibido.
- FR-A9a Limites propostos da política: timeout total 5 s, resposta de metadata/JWKS até 256 KiB e TTL de JWKS até 5 min; `kid` desconhecido permite uma atualização limitada, sem aceitar algoritmo arbitrário. Indisponibilidade ou limite excedido recusa autenticação; nunca degrada para aceitar token sem verificação.
- FR-A10 **Revogação antes do exp:** validar JWT e consultar introspecção autenticada do IdP antes de cada chamada de ferramenta, sem cache positivo de `active`; `active != true`, timeout ou erro impedem qualquer chamada interna. JWT válido sozinho nunca basta. O adaptador mantém também bloqueio local persistente do par `(issuer, sub)` e versão de autorização, consultados em cada invocação. Procedimento de incidente: bloquear identidade no adaptador primeiro, depois revogar sessão/família no IdP. Bloqueio local confirmado deve impedir a próxima invocação, inclusive JWT ainda válido; em múltiplas instâncias exigir armazenamento consistente, sem cache local de autorização. Orçamento máximo proposto para propagação de revogação no IdP: 30 s, medido com token ainda válido e sondagem contínua. Se o provedor real não cumprir, publicação bloqueada; não afirmar que introspecção garante revogação imediata sem essa prova. Requisições já enviadas não são desfeitas; revalidar o bloqueio antes de cada GET interno e interromper os ainda não enviados.
- FR-A11 **Responsabilidades:** Keycloak assina/emite e rotaciona chaves, códigos, refresh e sessões; operador aplica patches, backup, restauração e política de MFA/refresh. Adaptador valida assinatura por algoritmo permitido, issuer, audiência, tempo, par permitido, escopos, introspecção e bloqueio local. Rotação deve aceitar chaves antigas apenas para tokens ainda válidos e não revogados; falha de JWKS/introspecção é fechada. Testar rotação e revogação reais, incluindo reuso de refresh e bloqueio após reinício do adaptador.

### Matriz ferramenta × escopo × fonte
| Ferramenta | Escopo exigido | Fonte consultada |
|---|---|---|
| `o_que_depende_de_mim` | `cockpit.matriz.ler` e/ou `cockpit.gestor.ler` | cada parte só consulta a fonte cujo escopo o token tem |
| `destrava_equipe` | idem | idem |
| `melhora_caixa` | idem | Gestor financeiro (indisponível até corte e id da Alfa) e Matriz |
| `estado_das_fontes` | qualquer um dos dois | só metadados de cobertura |

- FR-A9b **Escopo ausente impede a consulta àquela fonte:** nenhuma chamada interna é feita; a fonte entra em `cobertura` como `sem_escopo`. Teste com contador de chamadas nos servidores simulados.

### Desafio MCP e escopos alternativos
Todas as quatro ferramentas publicam `securitySchemes` OAuth, com alternativas de um escopo por esquema: `[{type: "oauth2", scopes: ["cockpit.matriz.ler"]}, {type: "oauth2", scopes: ["cockpit.gestor.ler"]}]`. Não usar um único esquema com ambos os escopos obrigatórios; não declarar `noauth`. Publicar também no `_meta.securitySchemes` quando exigido pelo SDK/compatibilidade e testar a equivalência. A interpretação das alternativas deve ser validada no cliente real antes da publicação.

Sem token válido: HTTP 401 com `WWW-Authenticate` e metadata do recurso. Em invocação MCP autenticada sem nenhum escopo aceito: resultado `isError: true`, sem dados das fontes, com `_meta["mcp/www_authenticate"]` contendo desafio Bearer, `resource_metadata`, `error="insufficient_scope"` e descrição fixa sem segredo. Token inválido usa `invalid_token`. Nenhuma fonte é consultada nesses casos. Com pelo menos um escopo aceito: sucesso parcial, consulta só as fontes autorizadas e marca a outra `sem_escopo`, sem forçar novo login. Esse comportamento vale também para `estado_das_fontes`; nenhuma ferramenta divulga dados de negócio anonimamente.

### B. Adaptador → APIs internas (Bearer segregado, só leitura)
- FR-B1 Um Bearer por fonte: Matriz (`/api/executivo`, ability de leitura) e Gestor (`executiva/v1`, módulos de leitura). Nunca um token comum.
- FR-B2 **Destinos fixos:** URLs base vêm do ambiente, nunca de entrada do ChatGPT; só os caminhos GET catalogados.
- FR-B2b **Sem redirect com Bearer:** o cliente interno não segue redirects; 3xx é erro. Nunca envia o Bearer a outro host.
- FR-B3 Esses Bearers, os tokens OAuth, códigos de autorização e refresh tokens não aparecem em resposta, log, erro, cobertura nem rastro.
- FR-B4 Escopo global do Gestor (`cockpit:escopo_global`) só com autorização escrita do dono; sem ele, repassa o `fora_do_escopo`.
- FR-B5 Falha de uma fonte não derruba a outra; `cobertura` declara a lacuna.
- FR-B6 O adaptador não consulta banco de nenhum sistema nem altera as APIs.

## Decisões técnicas desta revisão (pedido e995)
- D1: **Keycloak separado do adaptador**, self-hosted em container, cliente predefinido e realm dedicado. Escolha técnica, não afirmação de instalação existente. Evidência local: Docker disponível e documentação de Node em `deploy/agente/README.md`; a busca restrita a docs/deploy não encontrou IdP instalado documentado. O modelo evita implementar OAuth próprio e não exige uma nova assinatura SaaS; não há estimativa verificada de custo de infraestrutura, suporte ou operação. Acrescenta banco persistente dedicado, patches, backups e monitoramento, cujo dimensionamento deve ser medido. Não colocar esse processo pesado no runner sem avaliar recursos. IdP gerenciado reduziria manutenção, mas não há conta/contrato documentados nem preço consultado que sustentem escolhê-lo agora.
- D2: preparar HTTPS público restrito aos endpoints de autenticação e MCP, mantendo APIs internas privadas. Hostnames, certificados e destino de hospedagem só entram após inventário não secreto; não inventar URLs nem abrir `/mcp` do quadro. Tunnel é alternativa se a hospedagem não for viável, sujeita a validação própria.
- D3: Node.js em `deploy/cockpit-adaptador/`, aproveitando o padrão `.mjs` de `deploy/agente`. Dependências e versões devem ser fixadas antes da implementação.
- Não há OAuth próprio como fallback automático. Incompatibilidade de `resource`, revogação ou callback no Keycloak bloqueia publicação e exige revisão da decisão.

Fontes Keycloak consultadas diretamente em 16/11/2026:
- https://www.keycloak.org/securing-apps/oidc-layers (discovery, JWKS, introspecção, revogação).
- https://www.keycloak.org/server/containers (implantação em container e banco).
Essas fontes não comprovam a interoperabilidade do realm concreto com ChatGPT. Versão/imagem por digest, recursos e configuração serão escolhidos e registrados em T-1c; nunca usar `latest` em produção.

## Fora de escopo
Escrita de negócio, WhatsApp, abertura do `/mcp` do quadro, habilitação de financeiro sem cobertura comprovada.

## Critérios de aceite (verificações LOCAIS, com APIs e IdP simulados)
- CA1 Sem token → 401 com `WWW-Authenticate` e metadata válidos.
- CA2 Recusa, um teste por caso: assinatura inválida; `iss` errado; `aud` errado; `exp` vencido; `nbf` futuro; nenhum escopo aceito; `sub` de outra identidade; mesmo sub com issuer diferente; configuração de identidade ausente.
- CA3 PKCE: sem `S256`, `plain` e verifier incorreto são recusados.
- CA4 Callback divergente da allowlist recusado; `iss` presente em respostas de sucesso e erro (se anunciado).
- CA5 Código de autorização reutilizado recusado; refresh rotaciona, reuso do antigo revoga a família; revogação invalida o token.
- CA6 Escopos isolados: só `matriz` → nenhuma chamada ao Gestor, e vice-versa (contador).
- CA7 Falha parcial: uma fonte fora → a outra responde e `cobertura` declara a lacuna.
- CA8 Varredura de vazamento: Bearers internos, tokens OAuth, códigos e refresh tokens não aparecem em resposta, log nem erro.
- CA9 SSRF (IPv4/IPv6, IPv4 mapeado, DNS misto público/privado, troca entre resolução e conexão, retries e peer divergente): URLs de CIMD/JWKS para IP privado, loopback, tailnet, metadata de nuvem e redirects são recusadas. Redirect 3xx de API interna não recebe o Bearer.
- CA10 Nenhum método diferente de GET chega às APIs internas.

- CA11 Verificar descriptors e `_meta.securitySchemes`, desafio HTTP e desafio MCP completo; nenhum escopo aceito não chama APIs, um escopo só retorna parcial e não chama a outra fonte. Não basta verificar um header isolado.
- CA12 JWT ainda válido após revogação: introspecção negativa/indisponível e bloqueio local impedem GET; sem cache positivo, inclusive após reinício. Medir orçamento de 30 s no provedor real; testes simulados usam relógio controlado e não provam esse orçamento operacional.

## Validação obrigatória com Keycloak REAL (antes da publicação)
Usar realm descartável, contas e segredos sintéticos, sem APIs reais. Registrar versão/digest e relatório redigido, sem tokens/códigos. Executar discovery, PKCE, callback exato, `iss` sucesso/erro se anunciado, `resource` correto e incorreto, audiência, escopos isolados, outra conta, MFA, uso único de código, rotação/reuso de refresh, revogação antes de exp, tempo de propagação e rotação de assinatura. Verificar capacidade e backup/restauração. Se houver incompatibilidade, corrigir configuração ou revisar escolha; não aprovar por mock. Esta etapa independe da conta ChatGPT; CF1 continua separado e requer o cliente real.

## Critério final, dependente da conta (separado das verificações locais)
- CF1 Consulta real pelo ChatGPT às duas fontes, com origem, atualização, cobertura e links. **Financeiro pode constar como declaradamente indisponível**; não se exige habilitá-lo sem cobertura comprovada. Link da atividade do Gestor segue requisito pendente.

## Achados da validação com Keycloak 26.4.7 real (e1000, 16/11/2026)
- **Mapper de `sub`:** sem o escopo `basic` com o mapper de `sub`, o token sai sem `sub` e a identidade `(issuer, sub)` nunca casa. O realm de produção precisa dele.
- **Audiência fixa pelo mapper:** o Keycloak ignorou o parâmetro `resource`; o `aud` vem do mapper. A defesa de audiência é a do adaptador (aud == resource), e FR-A8 não pode ser dado como cumprido pelo IdP.
- **Revogação depende da introspecção:** após o logout administrativo, a assinatura do JWT continuou válida; só a introspecção a cada chamada (sem cache positivo) o inativou (30 a 109 ms em 3 rodadas, meta de 30 s). Não se pode confiar só em `exp`.
- **Ainda NÃO provado:** MFA obrigatório para todos e restrição exclusiva ao Felipe no IdP (o IdP emitiu token para conta sem MFA), TLS real, rebinding real, `iniciar.mjs` contra o Keycloak, backup/restauração, cliente ChatGPT.

## Achados do laboratório sanitizado e1010 (16/11/2026, Keycloak 26.4.7, `deploy/cockpit-adaptador/laboratorio/`)
Reproduzíveis por `laboratorio/executar.sh`; resultado em `relatorio-antes.json` e `relatorio-depois.json` (68 verificações cada, 0 falhas, sendo o segundo conjunto depois de destruir o contêiner e o volume do IdP e restaurar o backup). Digest da imagem em `imagem-keycloak.txt`. Evidência de **laboratório**: CA local confiada só no processo do harness, rede Docker interna.
- **Política do cliente dedicado:** o Keycloak aceita um fluxo de login próprio preso ao cliente (senha → `conditional-user-role` negado + `deny-access` → OTP obrigatório). Conta sem o papel, com senha correta, é negada no IdP sem código; conta com o papel e sem MFA para no cadastro do TOTP e não obtém código nem pulando a etapa; outro cliente do mesmo realm não é afetado; direct grant desligado.
- **TOTP:** a chave HMAC são os bytes do campo `totpSecret`; o Keycloak recusa reuso e exige contador maior que o último usado (aceita um à frente). Importar credencial OTP por `realm.json` não validou (evidência e1000).
- **Código e refresh:** reusar um código revoga o token já emitido com ele (RFC 6749 §4.1.2); reusar refresh rotacionado derruba o refresh vigente da sessão. Quem testa precisa de sessão nova depois desses casos.
- **Introspecção:** o adaptador introspecta uma vez ao validar a sessão e **uma vez antes de cada GET interno** (3 eventos `INTROSPECT_TOKEN` para 2 GETs), confirmado pelos eventos do próprio Keycloak e pela hora dos GETs. A revogação por logout administrativo foi recusada em 147–170 ms (orçamento: 30 s) e o JWT seguia válido pela assinatura.
- **DNS/TLS reais:** DNS misto, IPv6 ULA e de documentação recusados; uma resolução A por requisição com conexão ao IP validado; troca para 10.x na segunda resolução recusada; certificado com nome errado e CA desconhecida recusados; processo sem a CA do laboratório recusa o IdP.
- **Segredos:** nenhum segredo sintético nem padrão JWT/Bearer no log do adaptador, nas respostas HTTP e nos relatórios.
- **Ainda NÃO provado:** hostname de implantação com certificado publicamente confiável (segunda evidência, a fazer antes de conectar a conta), IPv6 global real, MFA para outros clientes do IdP de produção (fora do escopo: só o cliente dedicado), dimensionamento/custo, e o cliente ChatGPT (callback exato, desafios MCP e escopos parciais no cliente real).

## Portão FR-A8 — situação em 16/11/2026 (e1012)
- **Não cumprido pelo IdP; cumprido apenas pelo adaptador.** O laboratório (e1024: `observacao_idp_ignora_resource_no_authorize`, `..._no_token` e `observacao_idp_aceita_resource_malformado`) envia `resource` de outro adaptador no authorize e no token, e um valor malformado no token; o Keycloak 26.4.7 emite o token com o `aud` do mapper e aceita o malformado (HTTP 200), sem validar nem aplicar o parâmetro. Nenhuma configuração compatível foi encontrada nesta rodada e nada foi relaxado; a decisão segue do dono. Portanto a parte "validação do parâmetro `resource` no provedor" **não é atendida**.
- **Atendido:** a defesa de audiência do adaptador (`aud == resource`), com teste negativo real (`audiencia_errada_recusada`, instância com outro resource rejeita o token).
- **Decisão que permanece em aberto (do dono):** aceitar essa defesa só no adaptador como compensação documentada, ou trocar de IdP/configuração que honre `resource`. Até lá a publicação não declara conformidade com FR-A8.
- **Também provado no e1012:** PKCE `plain` recusado; `iss` nas respostas de erro conforme o anúncio do IdP; rotação real de chave de assinatura (kid novo, JWKS relido, assinatura cruzada recusada); tentativas de contornar o cadastro de MFA acompanhadas até o desfecho, com controle positivo.
