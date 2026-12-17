#!/usr/bin/env bash
#
# Provisiona o container do AlfaMatriz no alfa-server (Proxmox).
#
# Uso:
#   deploy/provisionar.sh [--host alfa-server] [--vmid 115] [--ip 10.0.3.115]
#   deploy/provisionar.sh --local          # já estou dentro do host Proxmox
#
# Cria o LXC alfamatriz (Debian 12), instala PHP 8.2 + Nginx + MariaDB +
# Tailscale e publica o painel na internet via Tailscale Funnel (porta 443).
#
# IDEMPOTENTE de propósito: rodar de novo sobre um servidor já provisionado
# não recria o container nem apaga o banco — só confere que está tudo no
# lugar. É o que permite usar este script para consertar um ambiente torto
# sem medo de perder dados.

set -euo pipefail

HOST="alfa-server"
VMID="115"
IP="10.0.3.115"
GATEWAY="10.0.3.1"
NOME="alfamatriz"
BANCO="alfamatriz"
APP_DIR="/var/www/alfamatriz"
TEMPLATE="local:vztmpl/debian-12-standard_12.12-1_amd64.tar.zst"
ARMAZENAMENTO="dados"
LOCAL=0

AMBIENTE="producao"
MEMORIA=2048
SWAP=2048

while [[ $# -gt 0 ]]; do
    case "$1" in
        --host) HOST="$2"; shift 2 ;;
        --vmid) VMID="$2"; shift 2 ;;
        --ip) IP="$2"; shift 2 ;;
        --ambiente) AMBIENTE="$2"; shift 2 ;;
        --local) LOCAL=1; shift ;;
        *) echo "provisionar.sh: argumento desconhecido: $1" >&2; exit 1 ;;
    esac
done

# O staging é o mesmo sistema com outro endereço e sem porta pública: vive só
# no tailnet, sem domínio da empresa e sem túnel Cloudflare. É o padrão dos
# stagings dos outros sistemas da casa.
case "$AMBIENTE" in
    producao) ;;
    staging)
        [[ "$VMID" == "115" ]] && VMID="116"
        [[ "$IP" == "10.0.3.115" ]] && IP="10.0.3.116"
        NOME="alfamatriz-staging"
        # O host tem 11 GB e já opera com ~8 GB em uso. A produção deste mesmo
        # software consome 331 MB, então 1 GB de teto é folga real — e evita
        # repetir o overcommit de 4 GB dos containers Java.
        MEMORIA=1024
        SWAP=1024
        ;;
    *) echo "provisionar.sh: ambiente inválido \"$AMBIENTE\" (use producao ou staging)" >&2; exit 1 ;;
esac

info() { echo "==> $*"; }
falhar() { echo "provisionar.sh: $*" >&2; exit 1; }

# Roda um comando no host Proxmox (por SSH, ou direto com --local).
no_host() {
    if [[ "$LOCAL" -eq 1 ]]; then
        bash -c "$1"
    else
        ssh -o BatchMode=yes "$HOST" "$1"
    fi
}

# Roda um comando dentro do container.
no_container() {
    no_host "pct exec $VMID -- bash -lc $(printf '%q' "$1")"
}

# Leva um arquivo do deploy/ daqui para dentro do container.
#
# Existe para o caso em que o clone do servidor está numa versão ANTERIOR à
# deste script — converter um servidor para azul/verde é exatamente isso: a
# versão no ar ainda não conhece o `publicar.sh` nem o conversor. Sem esta
# saída, converter o mecanismo de publicação exigiria publicar código novo
# antes, prendendo uma decisão na outra sem necessidade.
enviar_para_container() { # $1=arquivo do deploy/  $2=destino dentro do container
    local origem_local="$(dirname "$0")/$1"

    [[ -f "$origem_local" ]] || return 1

    if [[ "$LOCAL" -eq 1 ]]; then
        cp "$origem_local" "/tmp/$1" || return 1
    else
        scp -q -o BatchMode=yes "$origem_local" "$HOST:/tmp/$1" || return 1
    fi

    no_host "pct push $VMID /tmp/$1 $2"
}

# ---------------------------------------------------------------- container

if no_host "pct config $VMID >/dev/null 2>&1"; then
    info "container $VMID já existe — mantendo (nada é recriado, banco intacto)"
else
    info "criando container $VMID ($NOME) em $IP"
    no_host "pct create $VMID $TEMPLATE \
        --hostname $NOME \
        --cores 2 --memory $MEMORIA --swap $SWAP \
        --rootfs $ARMAZENAMENTO:16 \
        --net0 name=eth0,bridge=vmbr0,gw=$GATEWAY,ip=$IP/24,type=veth \
        --nameserver '1.1.1.1 8.8.8.8' \
        --features nesting=1,keyctl=1 \
        --unprivileged 1 \
        --onboot 1 \
        --start 0"
fi

# O Tailscale precisa de /dev/net/tun dentro do container — mesmo padrão dos
# outros containers do alfa-server. Aplicado sempre: é barato conferir.
info "garantindo acesso ao /dev/net/tun (necessário para o Tailscale)"
no_host "grep -q 'dev/net/tun' /etc/pve/lxc/$VMID.conf || { \
    echo 'lxc.cgroup2.devices.allow: c 10:200 rwm' >> /etc/pve/lxc/$VMID.conf; \
    echo 'lxc.mount.entry: /dev/net/tun dev/net/tun none bind,create=file' >> /etc/pve/lxc/$VMID.conf; }"

if no_host "pct status $VMID | grep -q running"; then
    info "container já está rodando"
else
    info "iniciando container"
    no_host "pct start $VMID"
    sleep 10
fi

# ------------------------------------------------------------------- pilha

# php8.2-sqlite3 não é opcional: a suíte roda em SQLite em memória
# (phpunit.xml), e é ela o portão que aprova o deploy do staging. Sem esse
# pacote, todo deploy é reprovado por "teste falhando" que não tem nada a ver
# com o código.
info "instalando a pilha (apt é idempotente: pacote já instalado não reinstala)"
no_container "export DEBIAN_FRONTEND=noninteractive && apt-get update -qq && \
    apt-get install -y -qq \
        nginx mariadb-server \
        php8.2-fpm php8.2-cli php8.2-mysql php8.2-mbstring php8.2-xml \
        php8.2-curl php8.2-zip php8.2-gd php8.2-bcmath php8.2-intl \
        php8.2-sqlite3 \
        git unzip curl ca-certificates gnupg cron"

info "instalando Node.js 20 (para compilar o front-end)"
no_container "command -v node >/dev/null 2>&1 || { \
    curl -fsSL https://deb.nodesource.com/setup_20.x | bash - && \
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq nodejs; }"

info "instalando Composer"
no_container "command -v composer >/dev/null 2>&1 || { \
    curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php && \
    php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer && \
    rm -f /tmp/composer-setup.php; }"

info "instalando Tailscale"
no_container "command -v tailscale >/dev/null 2>&1 || { \
    curl -fsSL https://tailscale.com/install.sh | sh; }"

# -------------------------------------------------------------------- banco

info "garantindo banco e usuário do MariaDB (não recria nem apaga o que existe)"
no_container "systemctl enable --now mariadb"
no_container "mariadb -e \"CREATE DATABASE IF NOT EXISTS $BANCO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\""
no_container "test -f $APP_DIR/.env && grep -q '^DB_PASSWORD=' $APP_DIR/.env || true"

# A senha do banco vem do .env já existente quando houver; senão, é gerada uma
# vez e gravada. Rodar de novo NÃO troca a senha de um banco em uso.
no_container "if [ -f /root/.alfamatriz-db-pass ]; then \
        SENHA=\$(cat /root/.alfamatriz-db-pass); \
    else \
        SENHA=\$(head -c 32 /dev/urandom | base64 | tr -d '/+=' | head -c 24); \
        printf '%s' \"\$SENHA\" > /root/.alfamatriz-db-pass; chmod 600 /root/.alfamatriz-db-pass; \
    fi; \
    mariadb -e \"CREATE USER IF NOT EXISTS '$BANCO'@'localhost' IDENTIFIED BY '\$SENHA';\"; \
    mariadb -e \"ALTER USER '$BANCO'@'localhost' IDENTIFIED BY '\$SENHA';\"; \
    mariadb -e \"GRANT ALL PRIVILEGES ON $BANCO.* TO '$BANCO'@'localhost'; FLUSH PRIVILEGES;\""

# ----------------------------------------------------- conversão azul/verde
#
# ANTES do Nginx, e a ordem não é arbitrária: a configuração nova serve
# `$APP_DIR/atual/public`, que só passa a existir aqui. Recarregando o Nginx
# primeiro, o site responderia 404 durante toda a conversão — meio minuto de
# indisponibilidade num passo que existe justamente para acabar com a janela de
# erro das publicações.

# Instalação antiga (um diretório só, publicado por cima de si mesmo) vira
# azul/verde aqui. O script é idempotente: numa instalação já convertida ele
# sai sem fazer nada, e num servidor onde a aplicação ainda nem foi clonada
# nem chega a ser chamado.
info "convertendo a instalação para azul/verde, se ainda não estiver"

# O conversor sai daqui, e não do clone do servidor: a versão que está no ar
# quando se converte é, por definição, uma que ainda não o contém.
CONVERSOR="$APP_DIR/deploy/converter-para-azul-verde.sh"
if ! no_container "test -f '$CONVERSOR'" 2>/dev/null; then
    enviar_para_container converter-para-azul-verde.sh /tmp/converter-para-azul-verde.sh \
        && CONVERSOR=/tmp/converter-para-azul-verde.sh
fi

no_container "if [ -d $APP_DIR/.git ] && [ -f $CONVERSOR ]; then \
        bash $CONVERSOR --dir $APP_DIR || \
            echo '    AVISO: a conversão não concluiu — confira antes de publicar.'; \
    else \
        echo '    aplicação ainda não clonada aqui: a conversão roda no próximo provisionamento.'; \
    fi"

# ---------------------------------------------------------------------- php

# Os limites de upload do PHP.
#
# O CONTEÚDO e o porquê moram em `deploy/php-alfamatriz.ini`, empurrado daqui
# como o `nginx-alfamatriz.conf` — um arquivo versionado, e não texto embutido
# no script. Assim há um lugar só para conferir o que o servidor tem, e aplicar
# à mão numa máquina já provisionada é empurrar o MESMO arquivo, sem chance de
# o servidor e o repositório divergirem numa vírgula.
#
# Em `conf.d`, e não edição do `php.ini`: um `.ini` solto sobrevive ao
# `apt upgrade` do pacote do PHP, e reprovisionar reescreve o mesmo arquivo em
# vez de acrescentar linha repetida a cada volta.
#
# Nos dois SAPIs: o `fpm` é quem atende o upload, e o `cli` existe para o
# `artisan` do deploy enxergar os mesmos limites que a aplicação.
info "instalando limites de upload do PHP (12M por arquivo, 16M por envio)"
if [[ "$LOCAL" -eq 1 ]]; then
    cp "$(dirname "$0")/php-alfamatriz.ini" /tmp/php-alfamatriz.ini
else
    scp -o BatchMode=yes "$(dirname "$0")/php-alfamatriz.ini" "$HOST:/tmp/php-alfamatriz.ini"
fi
no_container "mkdir -p /etc/php/8.2/fpm/conf.d /etc/php/8.2/cli/conf.d"
no_host "pct push $VMID /tmp/php-alfamatriz.ini /etc/php/8.2/fpm/conf.d/99-alfamatriz.ini"
no_host "pct push $VMID /tmp/php-alfamatriz.ini /etc/php/8.2/cli/conf.d/99-alfamatriz.ini"
no_container "systemctl reload php8.2-fpm"

# A unit do pacote não tem Restart=: se a subida estourar o tempo (aconteceu
# em 03/09/2026, com o host reiniciando os 14 containers de uma vez), o
# php-fpm fica morto até alguém entrar à mão, com nginx e banco de pé. O
# porquê dos valores está no próprio arquivo. `daemon-reload` basta: o
# override vale na próxima subida e não mexe no serviço que está no ar.
info "instalando override do systemd para o php-fpm (folga na subida + retentativa)"
if [[ "$LOCAL" -eq 1 ]]; then
    cp "$(dirname "$0")/php8.2-fpm-override.conf" /tmp/php8.2-fpm-override.conf
else
    scp -o BatchMode=yes "$(dirname "$0")/php8.2-fpm-override.conf" "$HOST:/tmp/php8.2-fpm-override.conf"
fi
no_container "mkdir -p /etc/systemd/system/php8.2-fpm.service.d"
no_host "pct push $VMID /tmp/php8.2-fpm-override.conf /etc/systemd/system/php8.2-fpm.service.d/override.conf"
no_container "systemctl daemon-reload"

# -------------------------------------------------------------------- nginx

info "instalando configuração do Nginx"
if [[ "$LOCAL" -eq 1 ]]; then
    cp "$(dirname "$0")/nginx-alfamatriz.conf" /tmp/nginx-alfamatriz.conf
    no_host "pct push $VMID /tmp/nginx-alfamatriz.conf /etc/nginx/sites-available/alfamatriz"
else
    scp -o BatchMode=yes "$(dirname "$0")/nginx-alfamatriz.conf" "$HOST:/tmp/nginx-alfamatriz.conf"
    no_host "pct push $VMID /tmp/nginx-alfamatriz.conf /etc/nginx/sites-available/alfamatriz"
fi

# O nginx serve o symlink `atual`, nunca uma pasta de versão — é essa
# indireção que faz a publicação azul/verde trocar de versão sem recarregar
# nada.
#
# Os `mkdir` e os symlinks daqui são para o servidor RECÉM-CRIADO, onde a
# conversão acima não teve o que converter: sem eles o `nginx -t` reclamaria de
# caminho ausente e o provisionamento pararia antes da primeira publicação. Num
# servidor convertido, tudo isto já existe e nada é sobrescrito.
no_container "ln -sf /etc/nginx/sites-available/alfamatriz /etc/nginx/sites-enabled/alfamatriz && \
    rm -f /etc/nginx/sites-enabled/default && \
    mkdir -p $APP_DIR/versoes/azul/public $APP_DIR/versoes/verde/public \
             $APP_DIR/compartilhado/anexos"

no_container "test -L $APP_DIR/atual || ln -sfn $APP_DIR/versoes/azul $APP_DIR/atual; \
    test -L $APP_DIR/preparo || ln -sfn $APP_DIR/versoes/verde $APP_DIR/preparo; \
    nginx -t && systemctl reload nginx"

# --------------------------------------------------------- painel AlfaDeploy

# O painel (LXC 110) descobre o estado de cada sistema por um único SSH como
# root, com a chave dedicada /root/.ssh/alfadeploy. Sem essa chave autorizada
# aqui, o probe falha e o painel mostra o sistema como desconectado — mesmo
# com o container de pé e o site respondendo. Foi exatamente o que aconteceu
# no primeiro provisionamento do staging, porque este passo não existia.
#
# Só no staging: o painel monitora o LXC 116 e nada mais. A produção guarda o
# financeiro da Alfa e não ganha uma chave de acesso que ninguém usa — mesmo
# critério que mantém o Funnel desligado logo abaixo.
if [[ "$AMBIENTE" == "staging" ]]; then
    CHAVE_PAINEL="ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIIvf2pPREFM9n1PO8/HLdyZtaSE0trZMnORRhG82xmZm alfadeploy@deploy"
    info "autorizando a chave do painel AlfaDeploy no root"
    no_container "mkdir -p /root/.ssh; chmod 700 /root/.ssh; \
        touch /root/.ssh/authorized_keys; chmod 600 /root/.ssh/authorized_keys; \
        grep -qF '$CHAVE_PAINEL' /root/.ssh/authorized_keys || \
            echo '$CHAVE_PAINEL' >> /root/.ssh/authorized_keys"
fi

# ------------------------------------------------------- exposição pública

# Quem publica o painel na internet é o túnel Cloudflare, em
# matriz.alfasolucoes.cloud. O Tailscale fica só como acesso de emergência
# DENTRO do tailnet — o Funnel (que expõe o .ts.net na internet) permanece
# desligado de propósito: duas portas públicas para os mesmos dados
# financeiros é uma a mais do que o necessário.
info "mantendo o Tailscale como acesso interno (sem Funnel)"
no_container "tailscale status >/dev/null 2>&1 || \
    echo 'AVISO: o container ainda não está no tailnet. Rode dentro dele: tailscale up --hostname=$NOME'"
# ATENÇÃO à ordem: `tailscale funnel off` apaga a configuração INTEIRA, não só
# a parte pública — inclusive o `serve`. Por isso o serve é (re)criado DEPOIS
# do funnel off, senão o acesso de emergência pelo tailnet some junto.
no_container "if tailscale status >/dev/null 2>&1; then \
        tailscale funnel --https=443 off >/dev/null 2>&1 || true; \
        tailscale serve --bg --https=443 http://127.0.0.1:80 >/dev/null 2>&1 || true; \
    fi"

if [[ "$AMBIENTE" == "staging" ]]; then
    info "staging: sem túnel Cloudflare e sem porta pública (vive só no tailnet)"
else

info "instalando o túnel Cloudflare (domínio da empresa)"
no_container "command -v cloudflared >/dev/null 2>&1 || { \
    curl -fsSL https://pkg.cloudflare.com/cloudflare-main.gpg -o /usr/share/keyrings/cloudflare-main.gpg && \
    echo 'deb [signed-by=/usr/share/keyrings/cloudflare-main.gpg] https://pkg.cloudflare.com/cloudflared bookworm main' > /etc/apt/sources.list.d/cloudflared.list && \
    DEBIAN_FRONTEND=noninteractive apt-get update -qq && \
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq cloudflared; }"

# O túnel em si depende de credencial da Cloudflare (passo manual do dono):
# `cloudflared tunnel login` e `cloudflared tunnel create alfamatriz`.
# Havendo credencial, o serviço é garantido aqui — sem ela, o script avisa e
# segue, em vez de falhar um provisionamento que no resto está correto.
# O pacote do cloudflared NÃO cria a unidade do systemd: quem cria é
# `cloudflared service install`, a partir do /etc/cloudflared/config.yml.
no_container "if [ -f /etc/cloudflared/config.yml ]; then \
        systemctl list-unit-files cloudflared.service >/dev/null 2>&1 || cloudflared service install >/dev/null 2>&1 || true; \
        systemctl enable --now cloudflared >/dev/null 2>&1 || true; \
        systemctl is-active cloudflared >/dev/null 2>&1 && echo '    túnel ativo' || echo '    AVISO: cloudflared instalado mas não ativo'; \
    else \
        echo '    AVISO: /etc/cloudflared/config.yml ainda não existe — crie o túnel antes (cloudflared tunnel login).'; \
    fi"

fi  # fim do bloco exclusivo de produção

# ------------------------------------------------- scripts operacionais

# O cron não executa os scripts do repositório: ele chama /usr/local/bin. Eram
# cópias feitas à mão, e nada as mantinha em dia — uma etapa acrescentada ao
# vigia de tags ficou inerte em produção, publicada no repositório e ausente do
# arquivo que roda. Não dá erro: o deploy passa, só não faz o que o código diz.
#
# Instalar daqui fecha isso, e sem tirar a leitura do repositório como fonte:
# o que vale continua sendo deploy/, este passo só o espelha.
#
# Quando o clone do servidor está numa versão ANTERIOR à do script — é o caso
# ao converter um servidor para azul/verde, onde a versão no ar ainda não
# conhece o `publicar.sh` novo —, o arquivo é enviado daqui. Sem essa saída, a
# conversão exigiria publicar uma versão nova antes, e as duas decisões
# (converter o mecanismo, publicar código) ficariam presas uma na outra sem
# necessidade.
instalar_script() {
    local origem="$APP_DIR/deploy/$1"
    local destino="/usr/local/bin/$2"

    # Clone do servidor mais antigo que este script: manda o arquivo daqui,
    # para /tmp — nunca para dentro do clone, que ficaria com arquivo
    # não rastreado e passaria a acusar adaptação local que não existe.
    if ! no_container "test -f '$origem'" 2>/dev/null; then
        if enviar_para_container "$1" "/tmp/$1"; then
            no_container "install -m 755 '/tmp/$1' '$destino.novo' && \
                mv -f '$destino.novo' '$destino' && rm -f '/tmp/$1' && \
                echo '    $2 instalado (enviado daqui: o clone do servidor ainda não o tem)'"
            return 0
        fi

        no_container "echo '    AVISO: $origem não existe no servidor nem aqui.'"
        return 0
    fi

    # Escreve num temporário e renomeia: `rename` é atômico e preserva o inode
    # antigo para quem já estiver executando. Sobrescrever direto arriscaria
    # corromper o vigia no meio de uma rodada — ele roda a cada 5 minutos, e o
    # bash lê o script sob demanda, não de uma vez.
    no_container "if [ -f '$origem' ]; then \
            install -m 755 '$origem' '$destino.novo' && mv -f '$destino.novo' '$destino' && echo '    $2 instalado'; \
        else \
            echo '    AVISO: $origem ainda não existe — rode deploy/publicar.sh e provisione de novo.'; \
        fi"
}

info "instalando os scripts operacionais em /usr/local/bin"
instalar_script backup.sh alfamatriz-backup.sh
# A volta de versão precisa estar à mão numa hora ruim: quem entra no container
# durante um incidente não deveria ter de lembrar o caminho do repositório.
instalar_script voltar.sh alfamatriz-voltar.sh
# O motor da publicação também é instalado, como ÚLTIMO recurso do vigia: num
# servidor recém-convertido, a versão que está no ar é anterior ao azul/verde e
# o `deploy/publicar.sh` do clone ainda não existe. Assim que a primeira versão
# nova entrar, o vigia volta a preferir o do clone — que é sempre igual ao
# código publicado, e não uma cópia que envelhece em silêncio.
instalar_script publicar.sh alfamatriz-publicar.sh

if [[ "$AMBIENTE" != "staging" ]]; then
    # Só produção: o staging é movido pelo vigia da main, que roda no host.
    instalar_script deploy-tag-watcher-alfamatriz.sh deploy-tag-watcher-alfamatriz.sh

    info "agendando o vigia de tags (aplica cada v* nova em produção)"
    no_container "(crontab -l 2>/dev/null | grep -q deploy-tag-watcher-alfamatriz || \
        (crontab -l 2>/dev/null; echo '*/5 * * * * /usr/local/bin/deploy-tag-watcher-alfamatriz.sh >/dev/null 2>&1') | crontab -)"
fi

# ------------------------------------------------------------------- backup

info "agendando o backup diário do banco e dos anexos"
no_container "mkdir -p /var/backups/alfamatriz"
no_container "test -f /usr/local/bin/alfamatriz-backup.sh && \
    (crontab -l 2>/dev/null | grep -q -- 'alfamatriz-backup.sh --drive' || \
     (crontab -l 2>/dev/null | grep -v alfamatriz-backup; \
      echo '17 3 * * * /usr/local/bin/alfamatriz-backup.sh --drive >> /var/log/alfamatriz-backup.log 2>&1'; \
      echo '0 11 * * * /usr/local/bin/alfamatriz-backup.sh --conferir-drive >> /var/log/alfamatriz-backup.log 2>&1') | crontab -) || \
    echo 'AVISO: /usr/local/bin/alfamatriz-backup.sh ainda não foi enviado — o cron será criado quando ele existir.'"

# A segunda cópia externa (restic no R2) é só da produção: o staging não guarda
# nada que não esteja lá. O cron só nasce quando a chave e a senha já estão no
# container — elas não vêm do git, e sem elas o script só acusaria falha.
if [[ "$AMBIENTE" != "staging" ]]; then
    instalar_script backup-r2.sh alfamatriz-backup-r2.sh
    info "agendando o backup no R2 (restic)"
    no_container "if test -f /root/.alfamatriz-r2.env && test -f /root/.alfamatriz-restic-pass && command -v restic >/dev/null; then \
            crontab -l 2>/dev/null | grep -q alfamatriz-backup-r2.sh || \
            (crontab -l 2>/dev/null; echo '45 3 * * * /usr/local/bin/alfamatriz-backup-r2.sh >> /var/log/alfamatriz-backup-r2.log 2>&1') | crontab -; \
        else \
            echo 'AVISO: sem restic, /root/.alfamatriz-r2.env ou /root/.alfamatriz-restic-pass — backup no R2 não agendado (ver deploy/backup-r2.sh).'; \
        fi"
fi

# ------------------------------------------------------- agendador do Laravel

# Sem esta linha o `Schedule::` de routes/console.php é decoração: nem o retrato
# horário dos sistemas integrados nem o fechamento mensal de competência rodam.
# O executor é chamado a cada minuto e é o próprio Laravel quem decide o que
# está na hora — por isso um único cron cobre todos os agendamentos.
# `cd $APP_DIR/atual` e não `$APP_DIR`: com azul/verde a aplicação vive na
# versão publicada, e a raiz é só o clone de controle — que não tem vendor e
# faria o agendador falhar a cada minuto. O symlink é o endereço estável.
#
# ORDEM: remover a linha antiga PRIMEIRO, acrescentar a nova DEPOIS.
#
# Ao contrário, o servidor fica sem agendador nenhum, e sem nada acusar: a
# checagem de "já existe" casava com a linha antiga (as duas contêm
# "alfamatriz" e "schedule:run"), então a nova não era acrescentada — e em
# seguida a antiga era removida. Aconteceu na conversão do staging, e só
# apareceu porque a verificação lia o crontab depois. O fechamento mensal de
# competência e o retrato horário dos sistemas integrados teriam simplesmente
# parado de rodar.
info "agendando o executor de tarefas do Laravel (schedule:run)"

# O agendador roda como www-data, o mesmo dono do php-fpm — e não no crontab do
# root, como foi até a T-411 (18/10/2026). Como root, o primeiro registro do dia
# feito pelo agendador criava o laravel-AAAA-MM-DD.log como root:root 644, e a
# partir daí o php-fpm não conseguia mais escrever nele: o erro de tela daquele
# dia não ficava registrado em lugar nenhum, e o vigia de logs não o via.
# Aconteceu no staging em 18/10/2026, quando um comando horário falhou à
# meia-noite. Dar `permission` 0664 ao canal daily não resolveria: o arquivo
# nasceria root:root, e www-data não é do grupo root.
AGENDADOR="* * * * * cd $APP_DIR/atual && php artisan schedule:run >> /var/log/alfamatriz-schedule.log 2>&1"

# O log do agendador também passa ao www-data, ou o cron dele falharia ao abrir
# o arquivo antes mesmo de rodar o artisan.
no_container "touch /var/log/alfamatriz-schedule.log && chown www-data:www-data /var/log/alfamatriz-schedule.log"

# Tira do root QUALQUER linha do agendador — a da raiz (antes do azul/verde) e
# a do `atual` — antes de pôr a do www-data: com as duas ao mesmo tempo, cada
# comando agendado rodaria em dobro no mesmo minuto. O `|| true` cobre o
# crontab que ficaria vazio, onde o grep sai com 1.
no_container "crontab -l 2>/dev/null | grep -qF 'php artisan schedule:run' && \
    { { crontab -l 2>/dev/null | grep -vF 'php artisan schedule:run' || true; } | crontab -; } && \
    echo '    agendador removido do crontab do root (agora roda como www-data)' || true"

# A busca é pela linha exata: um padrão que casasse com qualquer forma não
# distinguiria "já está certo" de "está errado".
no_container "crontab -u www-data -l 2>/dev/null | grep -qxF '$AGENDADOR' || \
    { { crontab -u www-data -l 2>/dev/null | grep -vF 'php artisan schedule:run' || true; echo '$AGENDADOR'; } | crontab -u www-data -; }"

# Logs diários que o agendador já criou como root voltam ao www-data.
no_container "find $APP_DIR/versoes/*/storage/logs -name 'laravel-*.log' -user root -exec chown www-data:www-data {} + 2>/dev/null || true"

# Conferência, e não confiança: um agendador ausente não dá erro visível — ele
# só deixa de rodar, num log que ninguém abre.
no_container "crontab -u www-data -l 2>/dev/null | grep -qF 'schedule:run' && echo '    agendador no cron do www-data: ok' || \
    echo '    AVISO: o agendador NÃO ficou no cron do www-data — o fechamento de competência não vai rodar.'"
no_container "crontab -l 2>/dev/null | grep -qF 'schedule:run' && \
    echo '    AVISO: o crontab do root ainda tem o agendador — vai rodar em dobro e criar log como root.' || true"

info "provisionamento de $AMBIENTE concluído (LXC $VMID em $IP)"
echo
echo "próximos passos:"
echo "  1. se o container ainda não estiver no tailnet:"
echo "       pct exec $VMID -- tailscale up --hostname=$NOME"
echo "  2. o segredo é da instalação, não da versão: preencha"
echo "       $APP_DIR/compartilhado/.env"
echo "     (a senha do banco está em /root/.alfamatriz-db-pass dentro do container)"
echo "  3. deploy/publicar.sh --ref <tag>   (prepara a cópia de reserva e troca no fim)"
echo "  4. deploy/smoke.sh"
echo
echo "para voltar à versão anterior a qualquer momento: alfamatriz-voltar.sh"
