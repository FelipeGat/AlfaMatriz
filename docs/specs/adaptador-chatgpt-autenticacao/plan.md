# Plan: adaptador Cockpit autenticado (revisão 3 — 16/11/2026)

Constitution Check: somente leitura de negócio; sem segredos no Git/log/chat; identidade por issuer + sub; revisão documental antes de código; QA de segurança antes de publicação. Esta revisão ainda não está aprovada. Nenhuma etapa marcada completa por relato de outra versão.

## Ordem e dependências
1. T-0: revisão independente de spec/plan/tasks R3, incluindo decisões Keycloak/Node/HTTPS. Resolver achados antes de T-2; não renovar autorização já existente.
2. T-1a: registrar fontes oficiais e requisitos conferidos em 16/11/2026; reconferir capacidades efetivas do provedor, sem presumir suporte por documentação genérica.
3. T-1c: inventário não secreto de hospedagem e recursos; fixar versão suportada/imagem por digest, dependências Node e banco dedicado. Nenhuma leitura de env, chaves, arquivos de autenticação ou scripts com senhas. Não executar workloads pesados concorrentes no runner.
4. T-2: adaptador em `deploy/cockpit-adaptador/`, Streamable HTTP e quatro ferramentas somente leitura, descriptors com escopos alternativos, metadata do recurso e desafio MCP/HTTP completos.
5. T-3: adaptador resource server; Keycloak é authorization server. Validar assinatura/tempos/issuer/audiência, par permitido e escopos; introspecção por chamada sem cache positivo, bloqueio local persistente. SDK não decide autorização de negócio. Configuração real somente por provisionamento seguro, sem exibição de segredos.
6. T-4: clientes internos GET com Bearers segregados, catálogos fixos de rotas, sem redirect; escopo ausente impede chamada e gera cobertura sem_escopo. Resultado parcial com uma fonte. Financeiro mantém indisponibilidades recebidas, sem inferir cobertura por janela.
7. T-4b: transporte de discovery/JWKS/introspecção com HTTPS, allowlist, A/AAAA, rejeição de DNS misto, IP fixado na conexão e peer/SNI conferidos; limites e testes conforme FR-A9. CIMD/DCR desativados, sem busca de URL recebida.
8. T-5: CA1–CA12 com relógio/IdP/APIs simulados, contadores de chamadas, dados fictícios e varredura redigida de vazamento. Sem afirmação de interoperabilidade real.
9. T-5b: realm Keycloak real descartável, sem APIs reais; testar todos os pontos da seção de validação real da spec. Medir revogação antes do exp (máximo 30 s) e recursos; falha bloqueia publicação. Separar evidências simuladas, provedor real e ChatGPT real.
10. T-6: QA independente final do código, testes integrais, descriptors, configuração não secreta e evidências reais. Corrigir e repetir verificações afetadas.
11. T-7: preparar pacote isolado e publicar apenas com QA aprovado dentro da autorização existente. Não alterar /mcp do quadro nem fontes financeiras pendentes.

## Operação e responsabilidades
Keycloak: emissão, assinatura/JWKS, PKCE, refresh/sessões e revogação; operador: patches, backup/restauração e MFA. Adaptador: autorização exclusiva do par permitido, introspecção, bloqueio persistente, validação dos destinos e não exposição de tokens. Incidente: bloquear identidade localmente primeiro, confirmar próxima chamada recusada, revogar sessões/famílias no IdP. Testar sobrevivência do bloqueio ao reinício.

## Parte dependente da conta (apenas quando os campos estiverem prontos)
T-8 entrega nome, URL HTTPS MCP real, tipo OAuth, client_id não secreto, local seguro para inserir client_secret, dois escopos, issuer, audiência e callback exato mostrado na UI. Não preencher valores por suposição. ChatGPT web → Plugins → + → Add custom MCP server → URL → OAuth → copiar callback para allowlist exata do IdP → criar/instalar → selecionar plugin pelo @. Disponibilidade da conta permanece não verificada; solicitar intervenção somente nessa etapa.

T-9: consulta real CF1 às duas fontes com origem, atualização, cobertura e links; financeiro declaradamente indisponível é aceito. Link da atividade continua entrega incompleta até implementação e teste. WhatsApp só depois da demonstração.

## Inventário não secreto observado em e995 (16/11/2026)
- Worktree Matriz: HEAD `85c6363`; apenas o diretório desta spec estava não rastreado antes da edição.
- Runtime observado: Node `v22.23.3`, Docker Engine `29.5.3`.
- Não há imagem Keycloak no inventário local de imagens; isso não prova ausência de uma instalação remota.
- Worktree Gestor: HEAD `4f32e577`, com alterações de outras frentes preservadas. Resource `AtividadeCentralResource::campos` contém tipo, quando, numero, origem_id e origem, sem link. Lacuna reconfirmada por leitura nesta execução.
- Nenhuma configuração de produção foi lida; não houve confirmação de cobertura financeira ou conexão do ChatGPT.

## Ajuste de transporte privado e1071 — candidato local

Pedido de 17/11 autoriza resolver a incompatibilidade sem abrir destinos privados genericamente. Manter issuer/URL canônicos; permitir opt-in somente para POST no endpoint exato de introspecção derivado do issuer, conexão fixa 127.0.0.1:443 no proxy do mesmo namespace. TLS/SNI, peer, timeout, limite, audiência e credencial de recurso preservados. Discovery/JWKS e outros destinos mantêm regra global/DNS misto. Não habilitar na implantação até QA e teste real do novo caminho. Não altera os critérios FR-A8 nem reclassifica relatórios anteriores. Operação: implantação/ENCAMINHAMENTO-e1071.md.
