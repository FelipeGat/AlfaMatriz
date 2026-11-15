# Fechamento e1006 — 16/11/2026

## Evidência desta execução

- Estado inicial: diretórios `deploy/cockpit-adaptador/` e `docs/specs/adaptador-chatgpt-autenticacao/` não rastreados na branch Felipe. Preservados os arquivos anteriores.
- Acrescentado `test/rebinding.test.mjs`: resolução pública na primeira chamada e privada na segunda, socket fixado ao IP validado, ausência de reutilização de agente, SNI e verificação de certificado exigidos; certificado não autorizado e peer divergente recusados com erro sanitizado.
- `node --test deploy/cockpit-adaptador/test/*.test.mjs`: 37 testes passaram, nenhuma falha.
- Estes dois testes novos usam sockets e resolução simulados. NÃO comprovam TLS real, rebinding em rede real nem ausência de segredos nos logs do processo completo.
- Não foram lidos `auth.mjs`, `iniciar.mjs`, o realm ou os scripts do harness existente. A restrição expressa sobre arquivos de autenticação e scripts com senhas permanece válida.

## Portão de publicação do servidor

Permanece aberto até existir prova reproduzível e QA independente de:

1. Fluxo dedicado do cliente Cockpit que recuse outra identidade no IdP e conta autorizada sem MFA configurado. O MFA já matriculado não comprova essa política. Não alterar fluxo de outros clientes.
2. Processo real de `iniciar.mjs` conectado ao Keycloak por HTTPS com certificado válido, introspecção antes de cada consulta interna e recusa sem chamada interna depois da revogação.
3. DNS misto/IPv6/rebinding e certificado/peer em integração real, sem permitir loopback ou CA insegura no transporte de produção.
4. Varredura de stdout/stderr e respostas contra valores sintéticos mantidos em memória; não salvar esses valores no relatório, no código ou em snapshot.
5. Backup e restauração isolados do IdP, seguidos de repetição das políticas de acesso e revogação. Backup com credenciais ou chaves fica fora do Git, com proteção própria.
6. Harness sanitizado novo e revisável: código e configuração de política sem senha/token/chave; geração e consumo de segredos efêmeros somente em memória ou arquivos protegidos fora do pacote. Não copiar nem abrir os scripts proibidos para extrair configuração.
7. Manifesto nominal, diff e commit isolado depois das provas e revisão; nenhum arquivo de credenciais, export de realm com chaves, token, código OAuth ou backup no pacote.

## Portão dependente do ChatGPT

Separado da publicação técnica do servidor: callback exato fornecido pela conta, login OAuth real, desafios MCP e escopos parciais no cliente, primeira consulta autenticada às duas fontes. Ainda não há URL validada nesta execução; não solicitar intervenção na conta antes disso.

## Achados anteriores, não reproduzidos aqui

A evidência e1000 registra necessidade de mapper de `sub`, audiência fixa pelo mapper (Keycloak ignorou `resource`) e revogação dependente da introspecção, pois a assinatura do JWT permaneceu válida. A revisão deve conferir as asserções no harness sanitizado; o relatório anterior sozinho não basta.

## Entrega parcial

Link da atividade permanece incompleto e impede afirmar cobertura de links nessa seção. Corte financeiro, identificação da Alfa e cobertura financeira permanecem pendentes; fontes afetadas indisponíveis, sem substituir ausência por zero. Tarefas 1.1, 1.7 e 4.4 continuam pendentes conforme o registro recebido, sem nova verificação nesta execução. Nenhum commit ou publicação realizado nesta rodada.

## Rodada de 16/11 (continuação)
- Reconferido: 37 testes Node passam (simulados). Spec atualizada com os achados reais (mapper de `sub`, `aud` fixo, revogação por introspecção).
- Itens 1 a 7 do portão de publicação seguem ABERTOS: exigem harness novo (CA e certificado local confiável só no processo de teste, política de MFA/usuário único no cliente dedicado, backup/restauração), ainda não escrito. Sem commit.

## Rodada e1010 (16/11/2026): harness sanitizado e prova real

- Novo `laboratorio/` (`executar.sh`, `lab.mjs`, `kc.mjs`, `dns.mjs`, README): segredos gerados em tempo de execução, Keycloak 26.4.7 real, `iniciar.mjs` por HTTPS com validação de certificado, DNS por UDP real, rede Docker interna. Os scripts antigos de `validacao-keycloak/` NÃO foram abertos nem copiados e ficam fora do commit.
- Resultado: `relatorio-antes.json` e `relatorio-depois.json` com 68 verificações cada e 0 falhas; o segundo conjunto roda depois de destruir contêiner e volume do Keycloak e restaurar o backup (o realm, os usuários, o TOTP e os segredos de cliente só existem no backup). `node --test deploy/cockpit-adaptador/test/*.test.mjs`: 37 passaram.
- Portão de publicação do servidor, itens 1 a 7: 1 (política exclusiva + MFA no cliente dedicado), 2 (`iniciar.mjs` + HTTPS + introspecção antes das consultas), 3 (DNS/rebinding/certificado reais), 4 (varredura), 5 (backup/restauração) e 6 (harness sanitizado) têm evidência de laboratório. O 7 (manifesto, commit isolado) segue o commit desta rodada. **Ainda falta o QA independente** do pacote com o harness novo.
- Antes de conectar o ChatGPT: validar o hostname de implantação com certificado publicamente confiável (evidência separada desta). Não confundir as duas.
- Efeito colateral a registrar: `validacao-keycloak/{subir.sh,validar.mjs,realm.json}` seguem não rastreados; os scripts, segundo a instrução recebida, têm senhas. Não os commitar; rotacionar/apagar quando o dono decidir.
