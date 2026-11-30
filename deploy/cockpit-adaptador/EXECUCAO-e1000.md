# Execução e1000 — 16/11/2026

Implementação local, sem commit/publicação. Preservados os arquivos não rastreados anteriores.

- `transporte.mjs`: HTTPS com catálogo exato, sem redirects, resolução A/AAAA por conexão, recusa integral de DNS misto, IP fixado no lookup do socket, SNI/certificado e conferência do peer. Timeout total de 5 s com cancelamento, teto 256 KiB; erros sanitizados. JWKS TTL 5 min e atualização de kid desconhecido limitada a uma por segundo; introspecção sem cache positivo.
- `iniciar.mjs`: configuração obrigatória validada antes de escutar; discovery precisa concordar com issuer e endpoints exatos do realm. Escuta apenas loopback. Não carrega arquivo .env nem imprime configuração/segredos.
- Variáveis requeridas (apenas nomes): COCKPIT_ISSUER, COCKPIT_RESOURCE, COCKPIT_SUB, COCKPIT_BLOQUEIOS (caminho absoluto), COCKPIT_PORTA, COCKPIT_CLIENT_ID, COCKPIT_CLIENT_SECRET, COCKPIT_MATRIZ_URL, COCKPIT_MATRIZ_BEARER, COCKPIT_GESTOR_URL, COCKPIT_GESTOR_BEARER. Provisionamento de produção não executado.
- Teste de identidade corrigido: JWT assinado com mesmo sub e outro issuer, sob configuração válida, recebe 401 e não consulta fontes.
- `node --test deploy/cockpit-adaptador/test/*.test.mjs`: 34 testes passaram. Os testes do transporte usam resolução/socket simulados; não comprovam IdP real nem TLS real.
- Imagem obtida: `quay.io/keycloak/keycloak:26.4.7`, digest `sha256:9409c59bdfb65dbffa20b11e6f18b8abb9281d480c7ca402f51ed3d5977e6007`. `--version` executado em container sem rede: Keycloak 26.4.7, JVM 21.0.9. Isso não atesta política de suporte, configuração do realm nem interoperabilidade.

## Portões ainda abertos

Realm descartável não provisionado; códigos, PKCE, callback, MFA, resource negativo, refresh/reuso, rotação e revogação real até 30 s NÃO executados. Varredura completa de códigos/refresh reais também pendente. Não há bloqueio de acesso demonstrado ao Keycloak: a imagem foi obtida; trata-se de trabalho ainda não realizado.

QA independente do transporte/entrada solicitado nesta execução. T-4b permanece aberta até achados e provas restantes. Nenhuma consulta real ao ChatGPT ou APIs. Não há URL pronta para configurar na conta; intervenção do Felipe ainda não necessária. Financeiro, link da atividade e demais pendências anteriores preservados.

## QA parcial e correção
Revisor independente executou 34 testes e identificou atualização JWKS sem limitação em falha/concorrência. Corrigido com promessa compartilhada e instante registrado antes da tentativa; teste de regressão adicionado. Total após correção: 35 testes locais passaram. Docker sem rede: 34 passaram antes desse último ajuste. Ainda faltam TLS real, timeout e mudança DNS em provas de integração, além do realm real. Publicação não aprovada.

## Validação com Keycloak real (16/11/2026) — `validacao-keycloak/`
Keycloak 26.4.7 (digest acima) em container descartável, só 127.0.0.1, dados sintéticos, sem credencial real. `subir.sh` + `node validar.mjs`; relatório redigido em `relatorio.json` (sem tokens/códigos; varredura de 42 valores sensíveis). 22 verificações passaram. Comprovado no IdP real: PKCE S256 obrigatório, `iss` na resposta de autorização, código de uso único, verifier errado recusado, callback divergente recusado, escopos isolados, MFA (TOTP) matriculado pelo fluxo real, refresh rotativo com reuso revogando a família, rotação de chave (token antigo continua válido, novo usa kid novo), `verificarJwt` do adaptador com JWKS real, introspecção real.
- **Revogação:** após logout administrativo, introspecção ficou `active=false` em 109/32/30 ms (3 rodadas), orçamento 30 s cumprido. O JWT seguia válido pela assinatura: confirma que a introspecção a cada chamada é indispensável.
- **Achados de configuração:** (1) o realm precisa do escopo `basic` com mapper `sub`; sem ele o access token sai SEM `sub` e a identidade `(issuer, sub)` nunca casa (também produziria `undefined===undefined` em comparações frouxas). (2) Keycloak IGNORA o parâmetro `resource`: `aud` vem do mapper fixo, então a única defesa de audiência é a do adaptador (já existe). (3) A importação de credencial OTP por realm.json não validou; o TOTP foi matriculado pelo fluxo CONFIGURE_TOTP. (4) O IdP emitiu token à conta sem MFA: restringir o cliente ao usuário do Felipe e tornar MFA obrigatório são ajustes do realm de produção, ainda não feitos nem provados (o adaptador recusa a outra conta por `sub`).
- **NÃO provado:** TLS real e hostname do adaptador contra o Keycloak (aqui é http em loopback; o transporte exige HTTPS global e só tem prova simulada), rebinding de DNS, o cliente ChatGPT, desafios MCP no cliente real, refresh/códigos com o ChatGPT, backup/restauração do Keycloak, restrição a uma só conta.
