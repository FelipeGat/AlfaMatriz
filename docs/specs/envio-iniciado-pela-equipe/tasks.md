# Tarefas AlfaMatriz - Envio iniciado pela equipe

Escopo: envio de mensagem iniciada pela equipe, só por modelo (template) aprovado pela Meta. Matriz (Suporte, qualquer pessoa com `suporte,editar`) e Gestor (administrativo, só Felipe e Jucilene, só cliente cadastrado). Origem: `spec.md` e `plan.md` (clarify fechado e plano aprovado em 03/12/2026).

**Legenda de status:**
- `[ ]` Pendente
- `[~]` Em andamento
- `[x]` Concluido
- `[!]` Bloqueado

**Legenda de criticidade:**
- `[C]` Critico - Impacto financeiro direto ou bloqueante
- `[A]` Alto - Funcionalidade essencial
- `[M]` Medio - Necessario mas sem urgencia imediata

---

## FASE 1 - Fundacao e pre-requisitos

### 1.1 Fechar o Constitution Check e o caminho de envio `[A]`

Ref: plan.md "Constitution Check (parcial)" e "Fatos lidos no codigo"

- [x] 1.1.1 Ler `docs/constitution.md` inteira e conferir os principios VII (autorizacao explicita) e VIII (veracidade de dados) contra o plano
- [x] 1.1.2 Registrar no `plan.md` o resultado do Constitution Check completo
- [ ] 1.1.3 Pedir a Felipe a confirmacao de qual caminho o suporte usa em producao (direto na Meta ou `viaGestor()`), sem ler o `.env`
- [ ] 1.1.4 Registrar no `plan.md` o ramo confirmado e o que fica coberto so por teste

### 1.2 Modelos aprovados na Meta (pre-requisito externo) `[C]`

Ref: spec.md FR-001, "Respostas da pessoa (03/12/2026)"

- [ ] 1.2.1 Redigir o texto de ao menos um modelo de utilidade, com variaveis numeradas, para Felipe submeter no WhatsApp Manager
- [ ] 1.2.2 Conferir na documentacao oficial da Meta as regras de categoria, consentimento e qualidade do numero, e anotar a fonte na spec
- [ ] 1.2.3 Registrar o nome e o idioma do modelo aprovado para uso nos testes e na primeira operacao real
- [ ] 1.2.4 Marcar na spec que sem modelo aprovado nada sai em producao

### 1.3 Migracao aditiva `[C]`

Ref: plan.md "Matriz (Suporte)" item 1

- [x] 1.3.1 Rodar `grep -r` pelos identificadores (`consentimento_em`, `modelo`, `limite_iniciadas_dia`) antes de criar qualquer migracao
- [x] 1.3.2 Criar migracao so aditiva: `consentimento_em` e `consentimento_origem` em `suporte_conversas`, `modelo` em `suporte_mensagens`
- [x] 1.3.3 Acrescentar o limite de iniciadas por dia (padrao 20) na configuracao (`services.whatsapp_suporte.limite_iniciadas_dia`; nao existe `config/suporte.php`)
- [x] 1.3.4 Atualizar os models (`SuporteConversa`, mensagem) com os campos e casts
- [ ] 1.3.5 Migrar e reverter numa copia do banco e conferir que nenhuma conversa perdeu dado (so SQLite coberto pela suite; falta MariaDB)
- [x] 1.3.6 Teste de migracao: colunas existem e conversas antigas seguem validas

---

## FASE 2 - Matriz: dominio do envio por modelo

### 2.1 Listagem de modelos aprovados `[A]`

Ref: spec.md FR-001; plan.md "Matriz (Suporte)" item 3

- [ ] 2.1.1 Definir a fonte da lista conforme o ramo confirmado (Graph API direta ou Gestor `templatesAprovados`)
- [ ] 2.1.2 Implementar a busca com cache curto e so modelos aprovados, nunca texto digitado
- [ ] 2.1.3 Expor nome, idioma, corpo e numero de variaveis de cada modelo
- [ ] 2.1.4 Tratar falha da fonte devolvendo erro visivel, sem lista vazia silenciosa
- [ ] 2.1.5 Testes: so aprovados entram, cache respeitado, falha da fonte aparece

### 2.2 `CanalWhatsApp::iniciarPorModelo` `[C]`

Ref: spec.md FR-001, FR-003, FR-004, FR-006, FR-007, FR-008

- [x] 2.2.1 Recusar sem consentimento registrado, com mensagem clara
- [x] 2.2.2 Recusar acima do limite diario de iniciadas e contar por dia local
- [x] 2.2.3 Recusar com a janela de 24 h ja aberta e orientar a usar mensagem livre
- [ ] 2.2.4 Recusar numero marcado como pediu para parar
- [x] 2.2.5 Ramo direto: enviar `type: template` na Graph API com as variaveis
- [ ] 2.2.6 Ramo `viaGestor()`: acao nova `iniciar-modelo` no contrato Matriz→Gestor que nao depende de conversa existente
- [x] 2.2.7 Criar ou reabrir a `SuporteConversa`, gravar a mensagem ja preenchida com autor, hora e modelo
- [x] 2.2.8 Surfar o erro da Meta (reprovado, sem WhatsApp, qualidade) sem registrar conversa como enviada
- [~] 2.2.9 Testes: sem consentimento, limite, janela aberta, recusa da Meta e autoria, só no ramo direto (falta o ramo Gestor e número sem WhatsApp)

### 2.3 Registro de consentimento `[C]`

Ref: spec.md FR-006, "Decisoes do clarify"

- [ ] 2.3.1 Definir onde o consentimento e registrado (cadastro do cliente ou na propria acao), com data e origem
- [ ] 2.3.2 Implementar o registro e a leitura em `SuporteConversa`
- [x] 2.3.3 Impedir o envio quando nao houver registro
- [ ] 2.3.4 Testes: com e sem consentimento, e consentimento retirado

---

## FASE 3 - Matriz: tela "Nova conversa"

### 3.1 Rota, permissao e controller `[A]`

Ref: plan.md "Matriz (Suporte)" item 4

- [ ] 3.1.1 Criar `POST suporte/whatsapp/nova` com `permissao:suporte,editar`
- [ ] 3.1.2 Validar telefone, modelo e variaveis no controller e delegar a regra ao servico
- [ ] 3.1.3 Devolver o motivo da recusa na tela
- [ ] 3.1.4 Testes: sem permissao, validacao e sucesso

### 3.2 Interface em `suporte/conversas.blade.php` `[A]`

Ref: spec.md FR-002, FR-007, FR-008; design/README.md

- [ ] 3.2.1 Conferir no `design/README.md` e no `tailwind.config.js` os valores visuais antes de escrever a view
- [ ] 3.2.2 Acao "Nova conversa": cliente do cadastro ou numero, modelo, variaveis e previa
- [ ] 3.2.3 Mostrar a mensagem "iniciada por <pessoa>, modelo X" no historico da conversa
- [ ] 3.2.4 Usar `x-nav-icon` para novos icones, sem SVG solto
- [ ] 3.2.5 Rodar o roteiro `tests/Mobile/iphone16.mjs` e conferir que a tela cabe em 393 px
- [ ] 3.2.6 Testes de feature da tela: renderiza para quem pode e esconde de quem nao pode

---

## FASE 4 - Gestor: conversa administrativa por modelo

### 4.1 Contrato Matriz→Gestor `[A]`

Ref: plan.md "Gestor (administrativo)"; spec.md FR-005

- [ ] 4.1.1 Ler `WhatsappApiController::enviarTemplate` e `routes/api.php` do Gestor e confirmar o que reaproveitar
- [ ] 4.1.2 Criar a rota `iniciar-modelo` na API de integracao, recusando setor suporte (`atendidaNoMatriz`)
- [ ] 4.1.3 Criar contato e conversa quando nao existirem, sem aceitar numero avulso
- [ ] 4.1.4 Testes no Gestor: modelo fora da lista, setor suporte, cliente nao cadastrado

### 4.2 Tela administrativa do Gestor `[A]`

Ref: spec.md FR-005, "Decisoes do clarify" P4 e P6

- [ ] 4.2.1 Identificar as contas de Felipe e Jucilene e definir a lista fixa
- [ ] 4.2.2 Criar rota e tela para abrir conversa por modelo com cliente cadastrado
- [ ] 4.2.3 Reaproveitar `WhatsAppCloudService::enviarTemplate` com a mesma validacao de modelo
- [ ] 4.2.4 Aplicar limite diario e registro de quem enviou
- [ ] 4.2.5 Testes: usuario fora da lista recebe negativa, e o limite vale
- [ ] 4.2.6 Suite do Gestor em checkout limpo, com MySQL descartavel, conforme o jeito de fazer da casa

---

## FASE 5 - Qualidade e publicacao

### 5.1 Verificacao final `[A]`

Ref: CLAUDE.md "Plano de implementacao"

- [ ] 5.1.1 Rodar `/cstk:analyze` entre spec, plan e tasks
- [ ] 5.1.2 Rodar a suite completa do Matriz e confirmar verde
- [ ] 5.1.3 Provar uma regressao nova contra o codigo anterior para confirmar que ela discrimina o defeito
- [ ] 5.1.4 Registrar na spec o que ficou como pendente e o que foi aprovado

### 5.2 Publicacao controlada `[C]`

Ref: Constitution (autorizacao explicita)

- [ ] 5.2.1 Pedir autorizacao explicita de Felipe para commit, tag e deploy
- [ ] 5.2.2 Publicar pelo `matriz-publicar.sh` so com a suite verde, e o Gestor pelo `gestor-publicar-main.sh --conferir` antes
- [ ] 5.2.3 Primeira operacao real: um envio de teste a numero interno, com modelo aprovado e consentimento
- [ ] 5.2.4 Redigir o changelog e publicar so apos aprovacao do texto

---

## Matriz de Dependencias

```mermaid
flowchart TD
    F1[Fase 1 - Fundacao e pre-requisitos]
    F2[Fase 2 - Matriz dominio]
    F3[Fase 3 - Matriz tela]
    F4[Fase 4 - Gestor administrativo]
    F5[Fase 5 - Qualidade e publicacao]

    F1 --> F2
    F2 --> F3
    F2 --> F4
    F3 --> F5
    F4 --> F5
```

## Resumo Quantitativo

| Fase | Tarefas | Subtarefas | Criticidade |
|------|---------|------------|-------------|
| 1 - Fundacao e pre-requisitos | 3 | 14 | C |
| 2 - Matriz dominio | 3 | 18 | C |
| 3 - Matriz tela | 2 | 10 | A |
| 4 - Gestor administrativo | 2 | 10 | A |
| 5 - Qualidade e publicacao | 2 | 8 | C |
| **Total** | **12** | **60** | - |

## Escopo Coberto

| Item | Descricao | Fase |
|------|-----------|------|
| FR-001 | So modelo aprovado pela Meta | 1, 2 |
| FR-002 | Acao "Nova conversa" no Matriz | 3 |
| FR-003 | Conversa criada ou reaberta | 2 |
| FR-004 | Recusa com janela aberta | 2 |
| FR-005 | Gestor administrativo por modelo | 4 |
| FR-006 | Consentimento, limite diario e registro de quem enviou | 1, 2, 4 |
| FR-007 | Falha visivel | 2, 3 |
| FR-008 | Auditoria no historico | 2, 3 |

## Escopo Excluido

| Item | Descricao | Motivo |
|------|-----------|--------|
| EX-1 | Envio em massa, campanha, lembrete e cobranca | Frentes proprias e as mais arriscadas para a qualidade do numero |
| EX-2 | Criar ou submeter modelos na Meta | Feito pelo Felipe no WhatsApp Manager; aqui so se redige o texto |
| EX-3 | Texto livre fora da janela | Proibido pela Meta e pela spec |
| EX-4 | Numero avulso no Gestor | Decisao do clarify: so cliente cadastrado |
