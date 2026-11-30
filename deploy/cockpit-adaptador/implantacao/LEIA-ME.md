# Implantação candidata — e1068, 17/11/2026

Status: preparação local; NÃO aplicar nem iniciar em produção. Documentação de operação da spec R3/T-1c/T-7, sem mudança de comportamento. Base revisada: 2773cb0. Arquivos .example não são configuração instalada.

## Decisão operacional recomendada

Recomendo A como candidata condicionada à aceitação explícita do risco experimental e à homologação pública. Fixar Keycloak **26.8.2**, imagem `quay.io/keycloak/keycloak@sha256:c68e286cacd87b942ac1939a0a1481461109d6acd3a57dc496969a319a76bbf0`, função `resource-indicators`. Digest é o usado pelas evidências e1061/e1063; não representa consulta nova ao registro nem recomendação de atualização geral. Não habilitar offline_access nesta entrega. Compatibilidade do ChatGPT com isso continua pendente. A política estrita de URI pode recusar clientes que mudem caixa do host, barra final ou porta padrão.

Riscos: função experimental pode mudar entre versões; regressão de login/MFA, PKCE, refresh, audiência, vínculo ao código, introspecção e revogação a cada atualização; dimensionamento/custo não medidos. Não há avaliação nova de vulnerabilidades da imagem. B exige alteração explícita da spec e ignora resource, portanto não é substituição automática.

Recuperação: antes de qualquer upgrade, guardar digest da imagem anterior, configuração não secreta e backup consistente do banco anterior, cifrado fora do Git. Parar a candidata; restaurar o banco anterior em volume separado e subir a imagem anterior correspondente (26.4.7 quando essa for a base). Nunca abrir banco migrado com imagem antiga. A restauração na mesma versão foi testada; esse retorno entre versões NÃO foi ensaiado. Não publicar antes de definir responsável, retenção e ensaio de recuperação.

## Inventário: confirmado versus proposto

Confirmado pelo código: iniciar.mjs escuta 127.0.0.1; porta vem de COCKPIT_PORTA; exige HTTPS no issuer e nas APIs; introspecção usa o issuer + /protocol/openid-connect/token/introspect. Transporte do IdP exige IP global e certificado válido; não aceita origem privada por simples troca de variável. APIs usam GET e rotas catalogadas. Não há runtime/container de implantação entregue anteriormente.

Documentado no README da Matriz: alfa-server, LXC alfamatriz VMID 115 Debian 12. Isso NÃO confirma hospedagem do Cockpit nem capacidade disponível.

Proposta concreta para aprovação: host dedicado ao Cockpit, identidade do host ainda DESCONHECIDA; adaptador nativo Node em `/opt/cockpit`, usuário cockpit, origem `http://127.0.0.1:8787`; proxy local para os dois hostnames; Keycloak em origem HTTPS loopback porta 8443 com certificado verificado pelo proxy. Porta do proxy, runtime Node fixado, banco dedicado/versão, volume, recursos, certificado de origem e método de backup ainda DESCONHECIDOS. 8787/8443 são escolhas propostas, não portas verificadas nem abertas. Não reaproveitar banco/realm de outros consumidores.

Hostnames propostos: cockpit.alfasolucoes.cloud e auth-cockpit.alfasolucoes.cloud. Provisionamento não confirmado nesta rodada. DNS: dois CNAMEs para o túnel escolhido, UUID ainda desconhecido. Preservar ingressos atuais e a regra final de recusa. O modelo existente deploy/cloudflared-alfamatriz.yml é referência, não prova do túnel atual.

## Contrato exato de ingresso proposto

Realm proposto: cockpit. Caminhos abaixo são allowlist candidata derivada do código/harness; validar login completo no ingresso antes de publicar. Não afirmar captura exaustiva do navegador real.

| Host | Método | Caminho | Destino proposto |
|---|---|---|---|
| cockpit | POST | /mcp | 127.0.0.1:8787 |
| cockpit | GET | /.well-known/oauth-protected-resource | 127.0.0.1:8787 |
| auth-cockpit | GET | /realms/cockpit/.well-known/openid-configuration | origem Keycloak 8443 |
| auth-cockpit | GET | /realms/cockpit/protocol/openid-connect/auth | mesma origem |
| auth-cockpit | POST | /realms/cockpit/protocol/openid-connect/token | mesma origem; inclui refresh |
| auth-cockpit | GET | /realms/cockpit/protocol/openid-connect/certs | mesma origem |
| auth-cockpit | GET, POST | /realms/cockpit/login-actions/* | mesma origem; senha e MFA |
| auth-cockpit | GET | /resources/* | mesma origem; CSS/JS do login |
| auth-cockpit | POST | /realms/cockpit/protocol/openid-connect/token/introspect | mesma origem; RESTRITO ao adaptador |

Tudo o mais negado, especialmente /admin, /realms/master e console/account. Logout público não incluído; logout administrativo do ensaio ocorre por canal privado, não pelo ingresso público. Se cliente real precisar de end_session_endpoint, levantar método/caminho e revisar allowlist antes de liberar.

**Trecho histórico superado pela atualização e1071 abaixo e pelo ENCAMINHAMENTO-e1071.md; não aplicar a exigência de saída pública fixa a essa candidata privada.** O texto seguinte registra a alternativa anterior, sem a exceção revisada de loopback.

Introspecção (alternativa histórica): negar ao público por regra exata ANTES das regras de prefixo. Para manter o transporte atual sem mudança de código, usar mesmo hostname HTTPS global e restringir essa rota ao IP público de saída fixo do adaptador na borda/proxy, além da autenticação de cliente de recurso. IP de saída ainda DESCONHECIDO; se não houver identidade de rede estável, implantação bloqueada até solução revisada. Cloudflare Access com cabeçalhos adicionais não é suportado pelo cliente atual. Roteamento por DNS privado/loopback também não serve sem revisão do transporte. Não desativar checagem de audiência nem ampliar aud para contornar.

## Lista única de ações do administrador (não executadas)

1. Escolher e informar host dedicado/VMID, capacidade e acesso operacional; confirmar Node compatível com os testes Node 22, caminho do binário, proxy, portas propostas, banco dedicado e backup. Fixar runtime e banco antes da aplicação. Não enviar segredos ao chat.
2. Instalar candidato 2773cb0 mais correção documental em /opt/cockpit; criar usuário sem login, /var/lib/cockpit privado e bloqueios.json com []; preencher adapter.env fora do Git, modo 0600. Confirmar URLs-base das APIs e Bearers somente leitura por canal seguro. Não copiar arquivos de autenticação para o repositório. Unidade de serviço é modelo, não deve ser iniciada ainda.
3. Provisionar Keycloak pelo digest acima com banco dedicado, realm/cliente dedicados e fluxo do harness revisado: Felipe por issuer+sub no adaptador, papel exclusivo e MFA obrigatório no cliente; basic/sub, PKCE S256, callback exato, refresh rotativo, offline não concedido. Cliente de recurso com clientId/resource_url = URI canônica e audiência única; credencial dele na introspecção. Admin só por canal privado. Não importar realm do laboratório com usuários sintéticos nem copiar backups sintéticos.
4. No Cloudflare, criar DNS/túnel para os dois hostnames e aplicar a tabela de rotas no proxy/edge; confirmar UUID, destinos reais, certificado de origem e IP de saída para restringir introspecção. Preservar rotas existentes; não publicar administração. Não adicionar política interativa de Access às rotas OAuth que impeça o cliente ChatGPT.
5. Registrar os valores confirmados e a aceitação operacional do experimental; ensaiar recuperação imagem+banco compatíveis. Solicitar liberação explícita para implantação/publicação. Preparação destes arquivos não é autorização de aplicação.
6. Após liberação e implantação: verificar DNS público utilizável, cadeia pública dos DOIS hosts sem CA local, metadata/resource/issuer canônicos, 401 e WWW-Authenticate em POST /mcp sem token, discovery/JWKS, admin negado e introspecção inacessível ao público. Fazer login/MFA e revogação com identidade autorizada por canal seguro, conferindo introspecção antes dos GETs e zero consulta sem autorização. Registrar resultados novos separados dos de laboratório. Só então entregar URL real e callback do ChatGPT.

## Critérios e limites

Não há URL disponível confirmada. URL candidata de conexão: https://cockpit.alfasolucoes.cloud/mcp. Não configurar a conta antes da aprovação operacional/TLS. Financeiro continua indisponível, nunca zero; link da atividade e tarefas 1.1/1.7/4.4 permanecem pendentes. Varredura não cobre respostas OAuth brutas, tráfego nem disco do IdP. Temporários preservados.

Verificação desta rodada: somente documentação/modelos e diff; não repetir baterias Node/Keycloak por essa mudança. Serviço e modelos NÃO executados nem homologados no servidor. Não há manifesto executável completo de Keycloak/banco/ingresso porque host, banco, identidade de rede e TLS de origem não foram confirmados; preencher esses dados antes de gerar configuração aplicável, evitando defaults inseguros.

## Atualização e1071 — 17/11/2026

O encaminhamento vigente está em `ENCAMINHAMENTO-e1071.md`, com roteiro `inventario-proxmox.sh` e modelos sanitizados. Ele substitui a exigência de saída pública fixa para introspecção pela candidata privada opt-in: POST no endpoint exato, IP 127.0.0.1:443, SNI e certificado do issuer público, proxy no mesmo namespace do Node. Listener público 127.0.0.1:8080 para cloudflared nega introspecção; listener TLS privado 443 aceita somente essa rota. Alteração local de runtime ainda depende de QA e prova real; não confundir com laboratório 2773cb0 aprovado. A opção não está habilitada nem instalada. Host, storage, rede, destino de backup e responsável continuam não confirmados.
