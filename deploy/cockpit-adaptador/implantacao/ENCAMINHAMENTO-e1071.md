# Fechamento de preparação — 17/11/2026

Não é autorização de implantação. Não criar VM nem aplicar modelos.

## Evidência nova

SSH `ssh -o BatchMode=yes -o ConnectTimeout=6 alfa-server 'pvesh get /nodes/alfa-server/status --output-format json'` interrompido por `Host key verification failed`, antes da autenticação. O alias efetivo é alfa-server, porta 22, usuário duque_de_caxias. Não foi contornada a verificação da identidade do host, não foram lidas chaves/arquivos de autenticação nem tentados usuários privilegiados por suposição. Nenhuma ferramenta administrativa de Proxmox/Cloudflare foi encontrada entre as ferramentas disponíveis. Capacidade, VMID e rede continuam não confirmados.

GET sem credenciais da API candidata da Matriz: cliente Python padrão recebeu HTTP 403, `Server: cloudflare`, corpo `error code: 1010`, Ray `a5bf94b32b1d28e7-GIG`. Mesmo URL, com User-Agent descritivo `AlfaCockpit-Diagnostico/1.0` e Accept JSON, recebeu HTTP 401 JSON com `Unauthenticated`, Ray `a5bf959b8cb4184a-GIG`. A recusa observada é da borda por assinatura do cliente; não comprova bloqueio da API para o adaptador Node nem acesso autenticado. Não alterar WAF globalmente. Referência oficial reaberta: https://developers.cloudflare.com/support/troubleshooting/http-status-codes/cloudflare-1xxx-errors/error-1010/ . Validar o cliente Node real no host futuro; credenciais somente pelo canal seguro. Não falsificar User-Agent de navegador.

## Solução restrita de introspecção (implementação local candidata)

Opção COCKPIT_INTROSPECCAO_LOOPBACK=1, desligada por padrão. Mantém issuer público e URL exata derivada do issuer: POST /realms/cockpit/protocol/openid-connect/token/introspect. Somente essa URL é conectada a 127.0.0.1:443, sem consulta DNS. Não permite IP privado arbitrário, outro host, query, outro método ou outro caminho. O operador não informa uma URL livre de exceção. O transporte continua validando cadeia TLS, hostname/SNI, peer exato, limites, timeout e ausência de redirect. JWKS/discovery continuam com DNS global e rejeição de respostas mistas/privadas. Credencial de cliente de recurso e validação de audiência permanecem obrigatórias.

É necessário um proxy TLS no MESMO namespace de rede do processo Node; certificado confiável para auth-cockpit.alfasolucoes.cloud, não apenas certificado de origem Cloudflare sem cadeia confiável para Node. Não desligar TLS nem instalar confiança global para viabilizar a exceção. A opção não foi homologada com Keycloak/TLS real nesta rodada. Testes simulados passaram; revisão independente e prova real continuam como portões. Não reutilizar a aprovação do laboratório anterior para esse caminho novo.

Topologia proposta: VM cockpit; Node nativo e proxy nativo, mesmo namespace da VM. Node 127.0.0.1:8787; listener HTTPS privado do proxy 127.0.0.1:443; Keycloak dedicado com publicação exclusivamente loopback 127.0.0.1:8443; banco dedicado em rede privada dos containers, sem porta publicada. Conector cloudflared nativo na mesma VM aponta a outro listener do proxy em 127.0.0.1:8080. Se conector ou Node rodarem em container separado, loopback NÃO alcança o host: revisar explicitamente a topologia antes de aplicar.

Listener 8080: apenas as rotas públicas/métodos do LEIA-ME, EXCLUINDO introspecção. Listener TLS 443: somente POST na introspecção exata; demais rotas recusadas. Proxy encaminha a Keycloak 8443 com verificação de certificado e SNI apropriado. Administração por canal privado separado, fora desses listeners. Certificados, arquivos de segredo e token do túnel ficam fora do Git. Porta 8080 não é exposta na LAN. Não há configuração nginx aplicável porque certificados de origem, identidade e destino efetivos ainda não foram confirmados.

## Inventário: roteiro único para o administrador

No Proxmox web → alfa-server → Shell, executar `bash` com o conteúdo de `inventario-proxmox.sh` (arquivo do pacote). Pode copiá-lo como texto; não baixar nem executar script remoto não revisado. O script consulta apenas campos selecionados e não imprime stderr de comandos que falharem. Ele não altera inventário ou rede. `proximo_vmid` é disponibilidade momentânea, não reserva. A saída contém endereços da rede, sem credenciais; compartilhar somente pelo canal interno.

Complementos manuais no mesmo levantamento:
1. Proxmox → nó → System → Certificates: validar identidade do host por canal administrativo confiável antes de instalar confiança SSH. A fingerprint SSH deve ser obtida no console com `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub`; NÃO copiar chave privada. Informar meio/usuário autorizado de administração, sem senha.
2. Roteador → DHCP/Reservas: reserva disponível, prefixo, gateway e VLAN; contrato do provedor para saber se a saída é fixa. Não inferir fixidez de IP observado.
3. Cloudflare → Zero Trust → Networks → Tunnels: nome/UUID, conector/máquina e destinos. DNS: registros candidatos. Não exportar configuração completa, token, environment ou comando de instalação do túnel.
4. Cloudflare → Security → Events: buscar os Ray IDs acima para confirmar produto/regra responsável. Se necessário, decidir ajuste restrito ao cliente/caminho, sem desativação global. O 401 com User-Agent descritivo já dispensa mudança para essa sondagem específica.
5. Proxmox → Datacenter → Storage/Backup: destino externo efetivo e disponibilidade. Registrar nome do responsável pela restauração e substituto; não presumir que Felipe assumiu a operação.

## Configuração a decidir após saída do inventário

| Campo | Estado / proposta |
|---|---|
| Nó | alfa-server, documentado; capacidade administrativa não confirmada |
| VM/nome | cockpit, proposta; VMID não confirmado |
| CPU/RAM/disco | não confirmado; dimensionar após capacidade e ensaio, sem número inventado |
| Storage | não confirmado; escolher ativo com capacidade e política adequadas |
| Bridge/VLAN/IP/gateway | não confirmado; usar reserva aprovada, sem alterar rede existente |
| Banco | instância exclusiva cockpit_keycloak; engine/patch/digest dependem de homologação |
| Adaptador/identidade | usuário cockpit, nativo; 127.0.0.1:8787; IP de saída ainda não confirmado |
| Keycloak | 26.8.2 e digest do LEIA-ME; dedicado, sem upgrade de instância compartilhada |
| Matriz | https://matriz.alfasolucoes.cloud; 401 nesta máquina com cliente descritivo |
| Gestor | https://gestor.alfa.solucoesgrupo.com; candidato do dono, sem nova consulta nesta rodada |
| Backup | proposta aprovada como diretriz: diário cifrado fora da VM, 7 diários/4 semanais e cópia pré-upgrade |
| Destino/responsável | não confirmado; escolher após inventário, antes de dados reais |

Homologar restauração em ambiente isolado, incluindo banco dedicado escolhido, imagem compatível, MFA, audiência, vínculo do código, refresh, revogação e introspecção privada antes das APIs reais. RPO/RTO ainda não medidos. Retorno de versão sempre restaura imagem E banco anteriores juntos. Função experimental pode interromper login/renovação; em regressão de segurança suspender Cockpit. B não é fallback automático: exige decisão explícita sobre spec.

Pendências preservadas: financeiro indisponível (não zero), link da atividade e tarefas 1.1/1.7/4.4. Varredura histórica não cobre OAuth bruto, tráfego ou disco do IdP. Não houve limpeza, criação de VM, alteração de rede, push ou produção.

## Certificado do proxy privado — opções para decisão (e1073)

A via de emissão para auth-cockpit.alfasolucoes.cloud ainda não está definida. Não habilitar a opção de loopback antes de escolher e homologar uma destas propostas:

- **ACME DNS-01:** emitir certificado publicamente confiável para o hostname exato, com token DNS restrito à zona e às permissões mínimas necessárias ao desafio. Guardar o token fora do Git, limitar acesso ao emissor e definir renovação automática, monitoramento de validade e recarga do proxy. DNS-01 dispensa abrir HTTP público para o desafio. Provedor ACME, emissor, local dos arquivos e responsável não confirmados.
- **CA privada:** emitir certificado com SAN do hostname exato e cadeia válida; confiar na CA somente no processo Node do adaptador por NODE_EXTRA_CA_CERTS na unidade do serviço. O arquivo deve conter apenas os certificados públicos da CA, fora do Git de implantação; chave da CA protegida separadamente. Não instalar confiança global nem usar NODE_TLS_REJECT_UNAUTHORIZED=0. Essa confiança adicional vale para o processo inteiro, não só para a introspecção: usar CA dedicada e restrita ao Cockpit, mantendo allowlist, pinagem, SNI e validação de peer. Emissor, distribuição, renovação e responsável não confirmados.

As duas opções precisam de renovação e teste de expiração/cadeia/hostname. O TLS entre proxy e Keycloak também exige cadeia confiável e SNI validado; a escolha acima não resolve automaticamente esse segundo trecho. Certificado Cloudflare Origin CA isoladamente não é confiança pública padrão do Node. Nada foi emitido, instalado ou presumido. TLS público dos dois hostnames permanece um portão separado; confiança privada no Node não o comprova.

## Decisão: ACME DNS-01 preferencial (e1076, 17/11/2026)

Decisão do dono em 17/11/2026: **ACME DNS-01 é a via preferencial**; a CA privada fica como alternativa, só por decisão explícita. A introspecção privada continua desligada até a homologação real. Nada foi emitido nem instalado.

### Viabilidade no provedor DNS

Confirmado por consulta DNS pública em 17/11/2026, sem credencial:

- a zona `alfasolucoes.cloud` é servida pela Cloudflare (NS `benedict.ns.cloudflare.com` e `ashley.ns.cloudflare.com`);
- não há registro CAA no ápice da zona — nenhuma restrição publicada sobre qual CA pode emitir;
- `cockpit.alfasolucoes.cloud` e `auth-cockpit.alfasolucoes.cloud` não resolvem; provisionamento não confirmado.

Não confirmado, e depende do acesso do dono à conta Cloudflare:

- que a conta permite criar token de API restrito à zona (Painel → My Profile → API Tokens → Create Token → modelo "Edit zone DNS", Zone Resources = só `alfasolucoes.cloud`);
- que não há CAA nem política em outro nível que bloqueie a CA escolhida na hora da emissão.

DNS-01 não exige que o hostname já resolva nem abre HTTP público: o desafio é um TXT em `_acme-challenge.auth-cockpit.alfasolucoes.cloud`.

Limite conhecido: o token da Cloudflare é restrito por zona, não por registro — quem o tem altera qualquer registro de `alfasolucoes.cloud`. Mitigações, a decidir: guardar o token só na VM do Cockpit, em arquivo `0600` do usuário do emissor, fora do Git; ou delegar `_acme-challenge.auth-cockpit` por CNAME a uma zona dedicada, de modo que o token não alcance a zona principal.

Proposta inicial aceita pelo dono em 17/11/2026 (e1078): a configuração simples — token restrito à zona, guardado **somente no componente que executa o ACME**, em arquivo `0600` do usuário do emissor, fora do Git e dos logs. Guardar na VM reduz a exposição (menos lugares onde o token existe), mas **não reduz a permissão**: o token continua podendo alterar a zona `alfasolucoes.cloud` inteira. A delegação por CNAME fica como endurecimento posterior, se o risco deixar de ser aceito.

### Proposta de emissão e renovação (não aplicada)

- Emissor na própria VM do Cockpit, cliente ACME e CA **a escolher** (não homologados). Certificado só para o SAN `auth-cockpit.alfasolucoes.cloud`, sem curinga.
- Ensaiar primeiro no ambiente de staging da CA, para não gastar limite de emissão.
- Renovação automática por timer do cliente ACME, com gancho que recarrega o proxy. O processo Node não reinicia: ele valida a cadeia a cada conexão, pelas raízes públicas padrão, sem `NODE_EXTRA_CA_CERTS`.
- Monitorar a validade (alerta com folga de dias, valor a definir) e a última renovação bem-sucedida. Prazo de validade e janela de renovação dependem da CA: conferir na emissão, não presumir.
- Provar na homologação: emissão, renovação forçada com recarga do proxy, e introspecção funcionando depois da troca do certificado.

### Recomendação de cliente, autoridade e alertas (e1078 — proposta, não homologada)

Recomendação técnica para decisão do dono. Nada instalado nem emitido; as características abaixo são do conhecimento de quem recomenda e **não foram reconferidas nas fontes oficiais nesta rodada** — conferir na instalação.

- **Cliente: certbot com o plugin `dns-cloudflare`**, pelos pacotes da distribuição da VM (`certbot` e `python3-certbot-dns-cloudflare` no Debian). Motivo: é empacotado e atualizado pelo sistema, já traz o timer de renovação do systemd e aceita gancho de recarga (`--deploy-hook`), sem binário avulso para manter. Versão do pacote a registrar na instalação.
- **Autoridade: Let's Encrypt**, ensaiando antes no ambiente de staging dela (`--test-cert`). É a autoridade padrão do certbot e suas raízes estão no conjunto que o Node confia por padrão — o que dispensa `NODE_EXTRA_CA_CERTS`.
- **Token:** arquivo de credenciais do plugin, `0600` de root, fora do Git; nunca na linha de comando, em variável de unidade do systemd nem em log. Conferir na homologação que o log do certbot não o registra.
- **Renovação:** o timer do pacote, com `--deploy-hook` recarregando o proxy. Não fixar dias à mão: deixar o cliente renovar na janela padrão dele (em torno do último terço da validade).
- **Alertas** (verificação diária, pelo canal de alertas já usado pela casa), definidos pelo que resta de validade, e não pela data de emissão:
  - **aviso** com 20 dias ou menos — significa que a renovação automática já deveria ter acontecido e não aconteceu;
  - **crítico** com 7 dias ou menos;
  - **aviso imediato** quando a execução do timer de renovação termina em falha.
- Os limiares pressupõem a validade de 90 dias. A validade efetiva é a do certificado emitido (`notAfter`): **conferir na emissão**; se a autoridade passar a emitir prazos menores, reescalar os limiares na mesma proporção.
- A autoridade não deve ser tratada como fonte de aviso de vencimento: o monitoramento é nosso.
- Em aberto: qual proxy da VM recebe o certificado (define o comando do gancho de recarga) e por onde sai o alerta.

### Recuperação

- O certificado e a chave são reemitíveis: não entram no backup como segredo a preservar. Recuperar a VM = reinstalar o emissor, repor o token DNS e emitir de novo.
- Token DNS vazado ou perdido: revogar no painel da Cloudflare, criar outro e reemitir; se houver suspeita de uso, revogar também o certificado na CA.
- Renovação falhando até o vencimento: a introspecção passa a falhar na validação TLS, e o adaptador **recusa todas as consultas** (falha fechada). Não contornar com `NODE_TLS_REJECT_UNAUTHORIZED=0` nem confiança global; corrigir a emissão ou, por decisão explícita, passar à CA privada.
- O trecho proxy → Keycloak (8443) continua exigindo cadeia e SNI próprios; o certificado ACME do listener 443 não o cobre.

## Como rodar o inventário (e1076)

O roteiro é `deploy/cockpit-adaptador/implantacao/inventario-proxmox.sh` (branch `Felipe`, a partir de `7b6eb1e`; ainda sem push). Só lê (`pvesh get` e `ip -j route show`), filtra os campos e não imprime erro bruto. No painel do Proxmox: Datacenter → nó → **Shell**, como root:

1. `cat > /root/inventario-proxmox.sh` — colar o conteúdo do arquivo e encerrar com Ctrl+D;
2. `bash /root/inventario-proxmox.sh | tee /root/inventario-cockpit.json`;
3. devolver a saída. Ela traz nomes de VMs, armazenamentos e endereços da rede interna, sem senhas nem tokens — conferir antes de colar.

O nome do nó sai do `hostname` da máquina. Se alguma linha vier `não confirmado`, o comando correspondente falhou ali; a linha diz qual. Não é coberto por este roteiro e segue manual: reserva de IP no roteador, comprovação de IP fixo de saída, túnel/UUID/conector na Cloudflare e o responsável pela restauração.
