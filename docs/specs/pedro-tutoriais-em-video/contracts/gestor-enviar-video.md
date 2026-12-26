# Contrato: enviar vídeo — Matriz → Gestor

**Feature**: `pedro-tutoriais-em-video` | **Data**: 26/12/2026

`[PROPOSTA — a validar na implementação]`. A rota não existe. Tudo o que é "como o `enviar`" foi tirado do contrato
real em `gestor/docs/specs/whatsapp-pedro/contracts/integracao-matriz.md` §2 e do código
(`IntegracaoMatrizWhatsappController::enviar`, `IntegracaoMatriz::enviar` e `::reservar`,
`WhatsAppCloudService::enviarMidia`), conferidos em 26/12/2026. Ao implementar, esta seção vira o §9 daquele contrato.

## Enviar vídeo

**Method**: `POST /api/integracao/matriz/whatsapp/conversas/{conversa_id}/enviar-video`
**Auth**: `Authorization: Bearer <segredo da integração>` (middleware `AutenticaIntegracaoMatriz`, o mesmo das
outras portas) + `throttle:120,1`, no mesmo grupo de `enviar`, `entregar` e `suporte` (`routes/api.php`).
**Corpo**: `multipart/form-data`.

### Request

| Field | Type | Required | Validation |
|-------|------|----------|------------|
| video | file | yes | `mimetypes:video/mp4`, até 16 MB (`IntegracaoMatriz::MIDIA_MAXIMA`) |
| legenda | string | no | até 200 caracteres; vai como `caption` do vídeo |
| autor | string | yes | até 120 (`Pedro (assistente)`) |
| chave | string | yes | até 64; idempotência, como no `enviar` (`tut-{id do envio}`) |

### Response (200)

| Field | Type | Description |
|-------|------|-------------|
| wamid | string | Id da mensagem na Meta |
| mensagem_id | int | A linha em `whatsapp_mensagens` |

A mesma `chave` repetida devolve a mesma mensagem, sem reenviar (como o `enviar`).

### Error Responses

| Status | Corpo | Quando |
|--------|-------|--------|
| 401 | `{"motivo": "credencial"}` | Segredo errado (middleware existente) |
| 404 | `{"motivo": "conversa_inexistente"}` | Conversa fechada, inexistente ou de número sem o Pedro (`responder` do controller existente) |
| 409 | `{"motivo": "…"}`, com `conversa_com_setor`, `tempo_limite_passou`, `janela_fechada`, `em_andamento` ou `chave_de_outra_conversa` | As mesmas recusas do `enviar`, menos `resposta_superada` |
| 422 | erros de validação | Sem vídeo, tipo diferente de mp4, acima de 16 MB, campos fora do limite |
| 502 | `{"motivo": "meta_recusou"}` | `enviarMidia` devolveu `null` (upload ou envio recusado pela Meta) |

### Regras

- **Mesmo portão do texto**: a decisão passa pelo `IntegracaoMatriz::reservar` (conversa relida com trava, com o
  Pedro, janela de 24 h aberta, chave única), sob a mesma trava nomeada `wa_conversa_{id}`. Sem `em_resposta_a`: o
  vídeo segue o texto que já passou por essa conferência.
- **Passagem, sem guardar**: o vídeo vai à Meta pelo caminho do arquivo temporário da requisição
  (`UploadedFile::getRealPath()`), sem `store()`. A linha de `whatsapp_mensagens` fica com `tipo = video`,
  `texto` = legenda, `midia_path` nulo, `autor_externo` e `matriz_chave`, `status` `pending` → `sent` ou `failed`.
- **Sem atender**: não muda setor, atendente, `primeira_resposta_em` (o Pedro não é resposta humana) nem situação
  da conversa; só `ultima_msg_em`, como o `enviar` faz.
- **Registro da recusa**: como as outras portas, no log com motivo, id da conversa e tamanho do corpo, sem o vídeo
  e sem a legenda.
- **App (Constituição IV do Gestor)**: não se aplica. É porta da integração com o Matriz, não tela; o app não a usa.
