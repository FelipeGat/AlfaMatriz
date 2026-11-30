# Testes do adaptador Cockpit

```
node --test deploy/cockpit-adaptador/test/*.test.mjs
```

Sem rede, sem credenciais e sem IdP: resolução, socket e fontes são simulados. Estes testes não provam
Keycloak, proxy, certificado nem cliente ChatGPT reais — essas provas são do laboratório
(`../laboratorio/`) e da homologação.

## Dependência de `unshare` e namespace de usuário

Um teste foge da simulação: **`HTTPS real: IPs globais sem rota recusam sem uncaughtException`**
(`transporte.test.mjs`). Ele abre conexão de verdade para um IP global dentro de um namespace de rede
vazio, para provar que o transporte recusa em vez de derrubar o processo (defeito `ENETUNREACH` do e1072).
Para isso ele roda `unshare -r -n`, que exige:

- o comando `unshare` (pacote `util-linux`);
- namespace de usuário sem privilégio liberado no host.

Conferir antes de rodar a suíte:

```
unshare -r -n true && echo "unshare ok"
```

Onde costuma falhar: contêiner sem `CAP_SYS_ADMIN` ou com seccomp padrão, `kernel.unprivileged_userns_clone=0`
(Debian antigo), `user.max_user_namespaces=0`, e AppArmor restringindo namespace sem privilégio
(`kernel.apparmor_restrict_unprivileged_userns=1`, Ubuntu 24.04+). macOS não tem `unshare`.

O próprio teste faz essa verificação prévia. Se ela falhar, ele **não passa nem reprova: sai como
`skipped`**, com a mensagem `PENDENTE: regressão do IP sem rota não executada — <motivo>`.

## Como ler o resultado

- `# skipped 0` — as 40 verificações rodaram.
- `# skipped 1` — 39 rodaram e a regressão do IP sem rota está **pendente**. O relato deve dizer
  "39 aprovadas, 1 pendente", e não "40 de 40". A pendência só fecha rodando a suíte num host que
  passe na verificação prévia acima; a aprovação do e1074 (`6664450`) vale para o código de então,
  não para mudanças posteriores em `transporte.mjs`.

Não contornar a falta de `unshare` rodando a suíte como root nem desligando o teste.
