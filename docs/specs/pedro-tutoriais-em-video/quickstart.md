# Quickstart: cenários de teste

**Feature**: `pedro-tutoriais-em-video` | **Data**: 26/12/2026

Dados sempre fictícios: cliente "Academia Exemplo", solicitante "Joana", telefones `55279999000xx`. Nenhum nome real
de cliente, morador ou contato, nem em comentário.

## Automáticos

### 1. Dúvida coberta por tutorial (US1, FR-005, FR-013)

1. Cliente fictício do cadastro com AlfaGym ativo escreve "como cadastro um aluno novo?".
2. `suporte/proxima` devolve `tutoriais.sistemas = ["AlfaGym"]` e o prompt com `⟦TUTORIAIS⟧`.
3. A resposta traz `tutoriais = [{GYM-004, rascunho}, …]` e o bloco com `"tutorial": "GYM-004"`.
4. **Expected**: o texto sai primeiro; nasce um envio `pendente` com `status_no_catalogo = rascunho`; a resposta da
   rota diz `"tutorial": true`.
5. `suporte/tutoriais` reserva o envio; `suporte/tutoriais/{id}` com um mp4 fictício, e o Gestor falso devolve
   `wamid`.
6. **Expected**: envio `enviado`, `SuporteMensagem` `tipo = tutorial` com "[vídeo do tutorial GYM-004]", e nenhum
   arquivo novo em `storage/` (conferir a listagem antes e depois).

### 2. Código inventado ou fora da lista (US2, FR-016)

1. Mesma conversa; a resposta traz `tutoriais = [{GYM-101}]` e o bloco com `"tutorial": "GYM-004"`.
2. **Expected**: o texto sai, nenhum envio é gravado.

### 3. Não identificado (US2 cenário 7, FR-003)

1. Número fora do cadastro, sem identificação.
2. **Expected**: `suporte/proxima` sem o campo `tutoriais` e sem o marcador; bloco com `tutorial` não gera envio.

### 4. Mesmo vídeo no mesmo atendimento (US1 cenário 4, FR-009)

1. Já existe envio `enviado` do GYM-004 depois do último encerramento.
2. Bloco com `"tutorial": "GYM-004"` e `reenviar_video` falso. **Expected**: nenhum envio novo.
3. Com `reenviar_video: true`. **Expected**: envio novo com `a_pedido = true`.

### 5. Resultado repetido (FR-015)

1. Envio `enviado`; a máquina manda o resultado de novo.
2. **Expected**: 404, o Gestor falso não recebe segunda chamada.

### 6. Falha no Gestor (FR-014, edge case)

1. O Gestor falso devolve 502 `meta_recusou`.
2. **Expected**: envio `falhou` com o motivo; o cliente recebe a frase curta; o texto original não diz que o vídeo
   foi enviado.

### 7. Fora de uso entre a escolha e o envio (edge case)

1. A máquina devolve `nao_enviado: fora de uso no catálogo`.
2. **Expected**: envio `nao_enviado`, frase curta ao cliente, nenhuma chamada ao Gestor.

### 8. Prazos (Decision 5)

1. Envio `pendente` criado há mais que `reserva_segundos`. **Expected**: `nao_enviado`, frase curta.
2. Envio `reservado` há mais de 10 min. **Expected**: `falhou` "sem retorno da máquina", sem frase.

### 9. Desfecho (US3, FR-012)

1. Envio `enviado`; o bloco seguinte traz `desfecho_tutorial: resolveu`. **Expected**: `desfecho = resolveu`.
2. Outro envio sem desfecho e uma `SuporteAvaliacao` depois dele. **Expected**: relatório mostra "sem retorno".

### 10. Gestor: rota nova (contrato `gestor-enviar-video.md`)

1. Sem segredo: 401. Conversa fechada: 404. Janela fechada: 409 `janela_fechada`. Setor comercial: 409
   `conversa_com_setor`.
2. Com tudo certo e o `WhatsAppCloudService` falso: 200 com `wamid`; `whatsapp_mensagens` com `tipo = video`,
   `midia_path` nulo e `matriz_chave`; nada em `storage/app/public/whatsapp`.
3. Mesma `chave` de novo: o mesmo `wamid`, uma chamada só ao serviço falso.

### 11. Runner (`tools/central-ia/test-suporte.mjs`)

1. Pasta fictícia com `AlfaGym/Treinamento/catalogo.json` (um `aprovado`, um `rascunho`, um
   `aguardando_versao_do_app`, um do "App do aluno") e `conhecimento.md`.
2. **Expected**: o `aguardando_versao_do_app` nunca aparece; o do app só com "app" no texto; no máximo 5; o marcador
   some; a lista oferecida vai na resposta.
3. Sem a pasta: marcador trocado por "(nenhum disponível agora: não prometa vídeo)" e lista vazia.
4. Envio de tutorial fora de uso na releitura: `nao_enviado`, sem ler o mp4.

## Roundtrip End-to-End (borda runner ↔ Matriz ↔ Gestor)

Sem mock no meio: valida o formato real dos dois lados.

1. Local (8096, `alfamatriz-dev`): runner apontado para o Matriz local, `CENTRAL_IA_TUTORIAIS` numa cópia fictícia da
   pasta, Gestor local com a rota nova e `WhatsAppCloudService` sem rede (o contêiner `app` bloqueia hosts de
   produção).
2. Mandar o webhook fictício de "como cadastro um aluno novo?" de um cliente fictício do cadastro.
3. Capturar os corpos reais de `suporte/proxima`, `suporte/{pedido}/resposta`, `suporte/tutoriais`,
   `suporte/tutoriais/{id}` e do `enviar-video` do Gestor.
4. **Expected**: cada corpo bate campo a campo com `contracts/runner-tutoriais.md` e `contracts/gestor-enviar-video.md`
   (nomes em snake_case, tipos, limites); nenhum arquivo de vídeo fica em disco nos dois sistemas.

## Ensaio com o modelo real (SC-001, SC-003)

1. Gerar os pedidos com `Contexto::prompt` num teste temporário (dados fictícios), com a seção de tutoriais montada
   pelo runner sobre a pasta real (só leitura).
2. Rodar o binário `claude` com `-p --output-format json --no-session-persistence --model sonnet` e sem ferramentas,
   como o POP do Pedro.
3. 20 perguntas: 10 com tutorial em uso, 5 sem tutorial, 5 ambíguas (inclui a VixCard com dois sistemas).
4. **Expected**: vídeo certo em ≥ 9 das 10; nenhum `tutorial` nas 5 sem; pergunta antes em ≥ 4 das 5 ambíguas;
   numa amostra de 10, todos os passos do texto conferem com o `conhecimento.md`. Conferir a `acao` e o `tutorial`
   devolvidos, não só o texto.
5. Apagar o teste temporário.

## Em produção (só com autorização do Felipe)

1. Do número interno: "me manda o vídeo de como entregar o recibo" (FR-019). **Expected**: passo a passo e vídeo na
   conversa da pessoa, sem chamado.
2. Conferir o envio no registro e a mensagem `tipo = tutorial` na tela de Conversas.
3. Teste de cliente só com número de teste e cadastro de teste: ele abre chamado real no Gestor, que deve ser
   encerrado depois.
