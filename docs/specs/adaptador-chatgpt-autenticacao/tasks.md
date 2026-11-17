# Tasks: adaptador Cockpit autenticado (revisão 3 — 16/11/2026)

## Documentação e preparação independente da conta
- [x] T-0 Revisão independente R3 aprovada para implementação local em e995 (16/11/2026), com validação real como portão de publicação. Não é aprovação do código nem da interoperabilidade.
- [x] T-1a Reabrir fontes oficiais em 16/11/2026 e conferir resource/issuer, PKCE, securitySchemes e desafio MCP. Não comprova configuração do provedor real.
- [ ] T-1c Inventariar hospedagem/recursos sem segredos; fixar versão suportada e digest do Keycloak, banco dedicado e versões Node/SDK; registrar manutenção e dimensionamento sem inventar preço.

## Implementação (depende de T-0 aprovado)
- [ ] T-2 Esqueleto Streamable HTTP, ferramentas somente leitura, protected-resource metadata, escopos alternativos nos descriptors e _meta.securitySchemes quando necessário.
- [ ] T-3 JWT e introspecção por chamada: issuer do IdP separado de resource/aud; par issuer+sub exclusivo; configuração ausente recusa; bloqueio local persistente; falha do IdP recusa.
- [ ] T-3b Configurar realm/cliente predefinido, MFA, PKCE S256, allowlist exata e política de refresh/revogação em ambiente descartável. Não escrever OAuth próprio ou habilitar DCR/CIMD.
- [ ] T-4 Clientes internos GET segregados, destinos fixos sem redirect; nenhuma chamada à fonte sem escopo; resultado parcial e cobertura sem_escopo.
- [ ] T-4b Transporte seguro para metadata/JWKS/introspecção: IPv4/IPv6/mapeados, DNS misto, rebinding, IP fixado e peer/SNI; timeout/tamanho/TTL e rotação de JWKS.
- [ ] T-5 CA1–CA12 simulados, incluindo desafio HTTP e MCP, escopos alternativos, zero chamadas indevidas, revogação com JWT válido, reinício e varredura de vazamento.
- [ ] T-5b Validação REAL com realm descartável: discovery/resource/aud/PKCE/callback/iss, outra identidade, MFA, código único, refresh/reuso, revogação até 30 s e rotação de assinatura; relatório sem segredos. Não substituir por mocks.
- [ ] T-6 QA independente do código e evidências simuladas/reais; achados resolvidos antes de publicação.
- [ ] T-7 Pacote isolado e publicação após T-6, preservando financeiro sem cobertura indisponível.

## Dependem da conta do dono (não bloqueiam T-1c a T-6)
- [ ] T-8 Entregar campos reais e passo a passo seguro; conferir recurso Add custom MCP server na conta, copiar callback exato e instalar plugin. Nunca pedir credencial no chat.
- [ ] T-9 Consulta real às duas fontes (CF1); somente depois iniciar WhatsApp separado do Pedro e somente leitura.

## Outras frentes e limites preservados
- Link da atividade do Gestor: NÃO entregue; bloqueia links de atividade em CF1. Pode avançar independentemente da conta, com rota permitida e teste de autorização, mas não faz parte desta revisão documental.
- Corte financeiro e id da Alfa: cobertura real não comprovada; fontes afetadas continuam indisponíveis. ID cadastral ou janela de 90 dias não comprovam cobertura.
- Tarefas 1.1 e 1.7 de Acompanhamentos: pendentes na documentação recebida; conferir estado atual antes de alterar status. Bloqueiam prova de não regressão de alertas e QA da seção cobrancas.
- Tarefas 4.3 e 4.4: financeiro confiável da Matriz permanece pendente; não habilitar por ausência de dados ou converter null em zero.

## Evidência de execução e995
- T-4 iniciada após aprovação documental: `deploy/cockpit-adaptador/fontes.mjs` e `test/fontes.test.mjs`. Clientes internos isolados, sem servidor MCP ou JWT; dependem de autorização validada e callback de bloqueio obrigatório. Não expor diretamente como ferramenta.
- Nove testes passaram em Node local e no container `node:22-alpine` com rede desativada, filesystem somente leitura e dados sintéticos. Cobrem escopos isolados/ausentes, GET fixo, catálogo de rotas, segregação de credenciais, redirects, bloqueio, erros de transporte e erro sanitizado da porta de autorização.
- T-4 permanece aberta: falta integração com resource server, validação de resposta/limites, paginação e demais rotas da composição executiva. Não há chamada real nem prova de CA1–CA12 completos.
- Não houve commit, push, publicação, leitura de segredos ou consulta financeira nesta execução.
- QA independente do código parcial T-4: aprovado no escopo dos dois arquivos, após sanitizar erro do callback e exigir true explícito. Revisor reexecutou 9 testes Node. Não aprova MCP/JWT/introspecção/conexão real.

## Evidência de execução e995 — rodada 2 (16/11/2026)
- T-2 e T-3 implementadas em código local (sem commit): `deploy/cockpit-adaptador/auth.mjs` (JWT RS256 por JWKS, issuer, aud=resource, exp/nbf, par issuer+sub, bloqueio persistente em arquivo sem cache, introspecção por invocação) e `servidor.mjs` (protected-resource metadata, 401 com WWW-Authenticate, desafio MCP `_meta["mcp/www_authenticate"]`, descriptors com `securitySchemes` e `readOnlyHint`, 4 ferramentas).
- 28 testes Node passaram (9 de fontes + 19 do servidor) cobrindo CA1, CA2 (parcial), CA6, CA7, CA8, CA10, CA11, CA12 (simulados, relógio controlado).
- NÃO feito: T-1c, T-3b, T-4b (transporte SSRF/IP fixado — introspecção e JWKS reais ainda sem cliente HTTP), CA3–CA5 e CA9 (dependem do IdP/transporte), T-5b (Keycloak real), T-6 (QA independente do código novo). Não há entrada que ligue `escutar` a config/ambiente. Nada publicado.

## Evidência e1000 — 16/11/2026
- T-4b iniciada em `deploy/cockpit-adaptador/transporte.mjs`; entrada em `iniciar.mjs`, com configuração obrigatória antes de escutar. Testes locais totais: 34 passaram, incluindo DNS misto, IPv6, peer divergente, limites, redirects e mesmo sub/outro issuer.
- Imagem Keycloak real obtida e versão executada sem rede; digest e limitações em `deploy/cockpit-adaptador/EXECUCAO-e1000.md`. T-1c parcial; T-3b/T-5b não executadas. Não tratar testes simulados como validação real.
- QA independente solicitado para transporte/entrada. Nenhum commit ou deploy.

## e1071 — fechamento de inventário e transporte privado
- [x] Preparar roteiro administrativo somente leitura com campos selecionados, sem imprimir credenciais.
- [x] Isolar o 403 observado: Cloudflare 1010 com Python padrão; mesma rota com User-Agent descritivo retorna 401 JSON de autenticação, sem alteração de proteção.
- [x] Implementar candidata opt-in de introspecção fixa em loopback com TLS ativo; adicionar regressões para método/URL exatos, peer e preservação dos bloqueios privados nos demais destinos. 39 testes Node passaram (simulados) em e1071; 40 depois da regressão do lookup (e1073).
- [x] Revisão independente e teste TLS real do caminho privado (e1072 e e1074, 17/11/2026): 40 testes Node e 10 provas HTTPS em loopback com CA sintética; o lookup síncrono que derrubava o processo em IP sem rota foi corrigido com `process.nextTick`, e a regressão falha contra o transporte da base. Aprovado só no escopo de código e laboratório; a opção segue desligada.
- [ ] Homologar o caminho privado com Keycloak, proxy e certificado reais e a introspecção negada no ingresso público; decidir a emissão do certificado do proxy (ACME DNS-01 ou CA privada só no processo Node).
- [ ] Obter inventário via console Proxmox: SSH parou em verificação de chave de host; capacidade/storage/rede não confirmados.
- [ ] Definir destino e responsável de backup; homologar recuperação com banco dedicado escolhido antes de dados reais.
