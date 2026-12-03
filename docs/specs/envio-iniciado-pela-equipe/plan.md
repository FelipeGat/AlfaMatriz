# Plan — Envio iniciado pela equipe (modelo aprovado)

Spec: `spec.md` (clarify fechado em 03/12/2026). Rascunho do plano; não implementado.

## Decisões herdadas do clarify
- Só modelo aprovado pela Meta (FR-001). Consentimento registrado e obrigatório. 20 conversas iniciadas/dia, configurável.
- Matriz: qualquer pessoa com `suporte,editar`. Gestor: só Felipe e Jucilene (lista fixa), só cliente cadastrado.
- Nenhum modelo existe hoje: o código pode ser feito e testado antes, mas só vale em produção com ao menos um aprovado.

## Fatos lidos no código (03/12/2026)
- Matriz: `CanalWhatsApp::enviar` recusa fora da janela e só envia `type: text`. `pedirAoGestor` exige `gestor_conversa_id` — não serve para conversa nova.
- Gestor: `WhatsappApiController::enviarTemplate` (e `templatesAprovados`, cache 10 min) já valida o modelo contra a lista da Meta, preenche as variáveis e grava a mensagem, mas só para conversa existente e fora do suporte. Rotas `integracao/matriz/whatsapp/conversas/{conversa}/…` em `routes/api.php:38`.
- Não confirmado: se produção usa `viaGestor()` (depende do `.env`). O plano cobre os dois ramos; a pessoa confirma qual está ativo.

## Matriz (Suporte)
1. **Migração** (só acrescenta): em `suporte_conversas`, `consentimento_em` e `consentimento_origem`; em `suporte_mensagens`, `modelo` (nome) e reutilizar `autor_id` para "iniciada por". Config `suporte.limite_iniciadas_dia` (padrão 20).
2. **`CanalWhatsApp::iniciarPorModelo(telefone, modelo, variaveis, autor)`**:
   - recusa sem consentimento, acima do limite do dia, ou com janela já aberta (FR-004);
   - ramo direto: `type: template` na Graph API; ramo `viaGestor()`: ação nova `iniciar-modelo` no contrato Matriz→Gestor (não depende de conversa existente);
   - cria ou reabre a `SuporteConversa`, grava a mensagem já preenchida, status e erro visível (FR-003, FR-007, FR-008).
3. **Listagem de modelos aprovados** (cache curto), vinda da Meta/Gestor, nunca digitada.
4. **Tela**: ação "Nova conversa" em `suporte/conversas.blade.php` — cliente do cadastro ou número, modelo, variáveis, prévia, enviar. Rota `POST suporte/whatsapp/nova` com `permissao:suporte,editar`.
5. **Consentimento**: campo no cadastro/na própria ação (data e origem), sem o qual a tela recusa.
6. **Testes**: sem consentimento, limite 20/dia, janela aberta, número sem WhatsApp (falha visível), autoria, nos dois ramos.

## Gestor (administrativo)
1. Rota e tela para abrir conversa por modelo com cliente **cadastrado** (sem avulso), liberada só para Felipe e Jucilene por lista fixa.
2. Criar contato/conversa de setor administrativo e reaproveitar `WhatsAppCloudService::enviarTemplate`; recusar setor suporte (`atendidaNoMatriz`).
3. Mesmos limite e registro de quem enviou.

## Constitution Check (completo, 03/12/2026)
Li `docs/constitution.md` inteira (v1.0.0). Resultado:
- **I a IV (Central, runner, segredos):** sem conflito. A feature não toca dado da Central; token e `phone_number_id` da Meta ficam só no `.env` e fora de log e mensagem de erro.
- **V (prova executável):** migração só aditiva, com `down()`, rodando em SQLite na suíte isolada; a conferência em MariaDB fica na tarefa 1.3.5. Toda regra nova leva teste, e a suíte completa roda antes de qualquer commit.
- **VI (rastro):** o envio grava `autor_id` e `modelo` na mensagem (quem iniciou e com qual modelo).
- **VII (autorização explícita):** commit, tag e deploy ficam na fase 5 e só com pedido da pessoa. Nada foi commitado. Trabalho na branch `Felipe`; sem `db:seed` em produção.
- **VIII (veracidade):** as regras da Meta (consentimento, categoria, qualidade) seguem sem fonte oficial lida e não entram como fato até a tarefa 1.2.2. O texto do modelo é proposta; nome e idioma só valem depois de aprovados.
- **Ambiente:** a tela usará só tokens e `x-nav-icon` existentes.

Veredito: **sem violação**. Pendência: a fonte oficial da Meta (1.2.2).

## Estado da execução (03/12/2026)
Fase 1: feita a migração `2026_12_03_100000_suporte_envio_iniciado_pela_equipe` (colunas `consentimento_em`, `consentimento_origem` e `modelo`), os models e o limite diário em `services.whatsapp_suporte.limite_iniciadas_dia` (não existe `config/suporte.php`). Em aberto: caminho de envio em produção, modelos na Meta e a prova de migrar/reverter em MariaDB.

## Riscos e pré-requisitos
- Modelos a redigir e submeter no WhatsApp Manager (categoria utilidade); prazo é da Meta.
- Regras da Meta sobre consentimento e qualidade são conhecimento geral, a conferir na documentação oficial.
- Lista fixa do Gestor (Felipe, Jucilene) exige identificar as contas; não assumido aqui.
- Publicar só com suíte completa verde e autorização explícita.
