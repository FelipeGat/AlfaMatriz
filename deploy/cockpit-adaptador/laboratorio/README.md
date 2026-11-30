# Laboratório do adaptador Cockpit (e1010)

Prova, contra um Keycloak **real**, o que os testes simulados não provam: política de acesso do cliente
dedicado, `iniciar.mjs` por HTTPS com certificado validado, introspecção antes de cada consulta interna,
revogação, DNS/rebinding por UDP real, varredura de segredos e backup/restauração do IdP.

Isto é **evidência de laboratório**. Não substitui o hostname de implantação com certificado publicamente
confiável nem o cliente ChatGPT (ver "O que o laboratório não prova").

## Como roda

```
deploy/cockpit-adaptador/laboratorio/executar.sh          # LAB=/tmp/algum-lugar para escolher a pasta efêmera
```

Precisa de Docker, `openssl` e das imagens `quay.io/keycloak/keycloak:26.4.7` e `node:22`. Leva ~10 min
(o Keycloak em modo produção se reconstrói a cada contêiner novo, e há esperas de TOTP entre logins).

- Rede Docker **interna** (`--internal`, 11.77.0.0/24): sem saída para a internet. A faixa 11.x não é
  privada, então passa na regra "só IP global" do transporte sem afrouxá-la.
- CA e certificados EC P-256 de 1 dia, gerados na hora. A confiança na CA vale **só** no contêiner do
  harness (`NODE_EXTRA_CA_CERTS`); o laboratório prova que um processo sem essa variável recusa o IdP.
- Senhas, segredos de cliente, Bearers internos, TOTP e senha do admin nascem em `openssl rand`/`randomBytes`,
  ficam em `$LAB` (modo 700, fora do repositório) e nunca são impressos nem gravados nos relatórios.
- O harness é `lab.mjs` (+ `kc.mjs`, `dns.mjs`). Nada aqui lê ou copia os scripts antigos de
  `../validacao-keycloak/`.

## O que cada fase faz

1. **preparar** — cria o realm `cockpit`, o papel `cockpit-acesso`, os escopos `cockpit.matriz.ler` e
   `cockpit.gestor.ler`, o fluxo de login **dedicado** (senha → nega quem não tem o papel → OTP obrigatório),
   o cliente `cockpit-chatgpt` (PKCE S256, sem direct grant, mapper de `aud`) preso a esse fluxo, um cliente de
   controle sem o fluxo, e três usuários: `felipe` (papel + TOTP matriculado pelo fluxo real), `semmfa` (papel,
   sem MFA) e `outro` (sem papel).
2. **verificar antes** — todas as provas abaixo.
3. **backup** do banco do Keycloak → o contêiner e o volume são **destruídos** → restauração num volume novo.
4. **verificar depois** — as mesmas provas, só possíveis se o realm, os usuários, o TOTP e os segredos de
   cliente vieram do backup.

## Provas (ids em `relatorio-antes.json` e `relatorio-depois.json`)

| Grupo | O que prova |
|---|---|
| Política | PKCE obrigatório; callback não registrado recusado; senha errada e OTP errado sem código; **outra conta (senha certa, sem o papel) negada no IdP**; **conta com o papel mas sem MFA para no cadastro do TOTP e não obtém código nem pulando a etapa**; outros clientes não são afetados; direct grant desligado |
| Tokens | `iss` na resposta de autorização; `sub` presente (mapper); `aud` = resource; escopos pedidos; 900 s; código reutilizado e PKCE errado recusados; refresh rotaciona e o antigo é recusado |
| Adaptador | `iniciar.mjs` não sobe sem configuração, com issuer `http://`, com IdP indisponível ou sem Bearer interno; sobe com o IdP real por HTTPS; 401 com desafio; assinatura inválida; `aud` errada; outro `sub` do mesmo issuer → 403 sem consulta; bloqueio local (inclusive arquivo corrompido) lido a cada chamada |
| Introspecção | uma ao validar a sessão e uma imediatamente antes de **cada** GET interno, contadas pelos eventos `INTROSPECT_TOKEN` do próprio Keycloak e comparadas com a hora dos GETs |
| Escopos | só um escopo → resultado parcial e zero GET à outra fonte; nenhum escopo → `isError` + `_meta["mcp/www_authenticate"]` e zero GET |
| Revogação | logout administrativo; tempo até a recusa (`medida_revogacao_ms`, orçamento 30 s); o JWT segue válido pela assinatura; zero GET interno depois |
| DNS/TLS reais | DNS misto, IPv6 ULA e de documentação recusados; **uma** resolução A por requisição e conexão ao IP validado; rebinding para 10.x na 2ª resolução recusado; certificado com nome errado e CA desconhecida recusados |
| Segredos | nenhum segredo sintético (senhas, TOTP, segredos de cliente, Bearers internos, tokens, códigos, refresh) nem padrão JWT/`Bearer` no log do adaptador, nas respostas HTTP e no próprio relatório |

## O que o laboratório não prova

- **Hostname de implantação com certificado publicamente confiável.** Aqui a CA é local. É uma segunda
  evidência, separada, a fazer antes de conectar o ChatGPT.
- **IPv6 global real.** Só a recusa de IPv6 não-global foi exercitada com DNS real; a aceitação está nos testes
  simulados.
- **Cliente ChatGPT**: callback exato, `tools/list` autenticado, desafios MCP e escopos parciais vistos pelo
  cliente real. Depende da conta.
- **MFA obrigatório para toda a conta do Keycloak de produção**: aqui ele vale para o cliente dedicado (fluxo
  próprio), que é o escopo pedido; outros clientes do mesmo IdP não são tocados.
- Disponibilidade, dimensionamento e custo do Keycloak em produção.

## Achados reais sobre o Keycloak 26.4.7 (para a spec)

- O token só traz `sub` se o escopo `basic` (mapper de `sub`) estiver nos escopos do cliente; no realm criado
  por REST ele vem por padrão.
- O Keycloak ignora o parâmetro `resource`; a `aud` sai do mapper do cliente. A defesa de audiência é do adaptador.
- Importar credencial OTP por `realm.json` não validou (registro da evidência e1000, não reproduzido aqui); o TOTP é matriculado pelo fluxo `CONFIGURE_TOTP`.
  A chave HMAC são os bytes do campo `totpSecret` (a versão base32 é só para o app autenticador).
- O Keycloak recusa reuso de OTP e exige contador **maior** que o último usado (aceita um à frente).
- O JWT continua válido pela assinatura depois do logout; só a introspecção recusa. Daí a introspecção a cada chamada.
- Reusar um código de autorização revoga o token já emitido com ele (RFC 6749 §4.1.2): `reuso_de_codigo_revoga_o_que_foi_emitido`. O reuso de refresh token rotacionado derruba o refresh vigente da mesma sessão (`reuso_revoga_a_familia`). Por isso o laboratório usa uma sessão nova para o adaptador.
- `executar.sh` cria o contêiner do Keycloak em modo `start` (produção), que reconstrói a imagem a cada
  contêiner novo: o início leva alguns minutos, inclusive depois da restauração.

## Escopo da varredura de segredos (e1012)
Varridos: log do adaptador (todas as instâncias), respostas HTTP do adaptador, notas do harness antes da sanitização, relatório serializado (dentro do `lab.mjs`), e — pelo modo `varrer`, depois de cada rodada — o log do harness, o log do Keycloak (`docker logs`) e os relatórios. Procura valores sintéticos conhecidos (senhas, segredos de cliente, Bearers internos, chave do TOTP, senha do admin) e padrões (JWT, `Bearer`, `code=`, `client_secret=`/`password=`/`refresh_token=`). Tokens e códigos não são persistidos, então são cobertos pelos padrões. Controles de detecção plantam um segredo, um JWT, um Bearer e um `code=` e exigem o alarme; texto limpo não pode disparar. Não cobre tráfego de rede bruto nem o disco do Keycloak.

## e1024
- Rotação: o token antigo só é aceito se a chave antiga segue no JWKS e a sessão segue ativa na introspecção; as duas condições são verificadas à parte e o adaptador deve responder 200 (antes aceitava 200 ou 401).
- MFA: as três tentativas de burla só passam se terminarem em `pede_cadastro_totp` ou `pede_senha`; `sem_desfecho` reprova.
- A varredura NÃO cobre as respostas brutas do endpoint OAuth do Keycloak (tokens e códigos que o harness usa e não persiste), o tráfego de rede nem o disco do IdP; isso consta em `fora_do_escopo_varredura` do relatório.

## Demonstração FR-A8 e1043

`executar-alternativas.sh` roda critérios separados em realm/volume descartáveis, sem sobrescrever os relatórios históricos. `ALTERNATIVA=B` usa 26.4.7; A usa `ALTERNATIVA=A`, `KC_IMG` fixado e `KC_FEATURES=resource-indicators`. Usar `LAB` novo e executar sequencialmente: os recursos Docker têm nomes fixos. Não editar os scripts durante a execução. Não copiar estado, chaves, ambiente ou backup para o repo.

Resultados e limites completos em `../../../docs/specs/adaptador-chatgpt-autenticacao/demonstracao-fr-a8-e1043.md` (a partir da raiz do repositório: `docs/specs/adaptador-chatgpt-autenticacao/demonstracao-fr-a8-e1043.md`). B passou 43/43 antes e depois; A teve 7 falhas em 44 nas duas rodadas. A não está aprovada; B não atende ao FR-A8 vigente. O conjunto de precondições da recusa de outro recurso está agregado em `e1043/comparacao.json`; uma verificação local de JWT não substitui a prova de sessão ativa.

## Diagnóstico focado de A — e1058

Continuidade e resultados: `docs/specs/adaptador-chatgpt-autenticacao/diagnostico-a-e1057.md`, a partir da raiz. Não sobrescrever os conjuntos e1043/e1057/e1058: cada um identifica seu próprio código por hashes.

Na 26.8.2, o cliente de introspecção precisa pertencer ao `aud` do token. No laboratório A, o cliente recurso confidencial tem `clientId` e `resource_url` iguais à URI canônica; o cliente OAuth usa Included Client Audience apontando para ele. A credencial usada por `iniciar.mjs` para introspecção é a do cliente recurso, distinta da credencial OAuth e dos Bearers internos. Não ativar as opções que pulam a checagem de audiência.

`MODO_LAB=diagnostico-a` executa os controles causais com o mesmo JWT e o ensaio de vínculo entre dois recursos autorizáveis: A→A/B→B positivos e A→B/B→A negativos. Essa permissão adicional existe só no realm descartável, não na configuração de implantação. O modo focado não repete a matriz completa de URI/refresh. Historicamente, e1058 manteve as cinco asserções antecipadas e registrou separadamente `A_barreira_final_token_*`; suas falhas continuam preservadas. No pacote atual (e1061, aprovado pelo dono em 17/11/2026), a execução normal usa `A_recusa_sem_token_*`: exige `invalid_target` no authorize ou no token e ausência de access token emitido. Barra final, host em maiúsculas e `:443` continuam recusados pela política estrita local. O QA e1063 reproduziu 51/51 antes e depois da restauração; isso aprova o laboratório com ressalvas documentais, sem liberar publicação.

Sempre usar LAB novo e executar sequencialmente. Copiar para revisão somente artefatos sanitizados após verificar as varreduras; não copiar ambiente, estado, certificados/chaves ou backup. Limites da varredura permanecem os declarados acima.
