# Feature Specification: entrada do JARVIS na Central de IA

**Feature**: `central-ia-jarvis`
**Created**: 2026-12-27
**Pedido**: Felipe, 27/12/2026 ("Pode criar"). O JARVIS é a central pessoal dele. Ele quer dizer "dê andamento na obra 014, 60%" ao JARVIS e o chat de assunto que já sabe fazer isso executar, sem ensinar tudo de novo.

## Regras

- **FR-001** Três rotas em `/api/jarvis/central`: listar os assuntos liberados, entregar um pedido e ver a situação dele. Mais nada.
- **FR-002** Token próprio, com a capacidade única `central-ia:pedir`. O do MCP, o da API Executiva e o do runner não abrem esta porta, e este não abre aquelas.
- **FR-003** Só a conta de `central_ia.jarvis.conta`, pelo dono do token, com a permissão de acionar agentes. Nenhuma rota aceita `user_id`.
- **FR-004** Só os assuntos de `central_ia.jarvis.assuntos`. Começa pelo 11, Relatório avanço de obra. Lista vazia: nenhum.
- **FR-005** O pedido entra por `AgentesService::pedir`, com a mesma cota, fila, roteador, POPs e memória da tela. A IA, o modo e o nível são sempre automáticos: a porta não os escolhe.
- **FR-006** `client_id` repetido devolve o mesmo pedido, sem criar outro.
- **FR-007** O código de confirmação é da pessoa. Texto de 6 dígitos é recusado, não há rota que confirme, e a situação só diz que a máquina espera o código.
- **FR-008** Comando (`/claude …`, `/confirmar …`) e anexo não entram por aqui.
- **FR-009** A situação segue a corrente do pedido: troca de IA, escalada, passagem entre agentes, pausa e retomada. Só termina quando nada da corrente está na fila nem rodando.
- **FR-010** Volta a resposta do agente e, se houver, a dúvida com as opções. O dossiê, os POPs, a instrução e o roteamento não saem.
- **FR-011** A resposta a uma dúvida diz de qual pedido ela é. Se a dúvida já não está aberta, é recusada: não vira pedido novo sem contexto.
- **FR-012** O canal exclusivo (web ou Telegram) vale para a conversa da pessoa. O pedido do JARVIS entra nos dois casos e não troca o canal.
- **FR-013** Entrega e recusa ficam na auditoria, sem o texto. A consulta de situação, feita a cada minuto, não é registrada quando dá certo.
- **FR-014** Nenhuma porta pública nem mudança de rede: vale onde o sistema já é exposto.
