#!/usr/bin/env bash
# Instala ou atualiza o quadro de tarefas em Rust num container do AlfaMatriz.
#   deploy/quadro/instalar.sh <115|116> <binario>     instala e confere; se falhar, volta sozinho
#   deploy/quadro/instalar.sh <115|116> --voltar      volta para o binário anterior
#   deploy/quadro/instalar.sh <115|116> --menu liga   o menu, o sino e os links de tarefa, da Agenda, do Funil, de Revendas e clientes, de Produtos, do Faturamento, de Receitas, de Despesas, do Caixa, da Cobrança de revendas, de Projetos, do Monitor e da Manutenção abrem as telas novas (desliga: as antigas)
# 115 é a produção; 116, o staging. Instalar não mexe no menu, e nada aqui mexe no banco.
set -euo pipefail
CT=${1:?container}; O_QUE=${2:?binário ou --voltar}
[[ $CT == 115 || $CT == 116 ]] || { echo "container desconhecido: $CT"; exit 1; }
AQUI=$(cd "$(dirname "$0")" && pwd)
HOST=${HOST_PROXMOX:-alfa-server}
no() { ssh -o BatchMode=yes "$HOST" "pct exec $CT -- bash -s" <<<"$1"; }
envia() { ssh -o BatchMode=yes "$HOST" "pct exec $CT -- sh -c 'cat > $2'" < "$1"; }
SAUDE='for i in $(seq 20); do curl -fsS -m 2 http://127.0.0.1:8140/saude >/dev/null 2>&1 && exit 0; sleep 0.5; done; exit 1'

if [[ $O_QUE == --voltar ]]; then
    no "cd /opt/tarefas-rust && test -f tarefas.anterior && cp -p tarefas.anterior tarefas.novo && mv tarefas.novo tarefas && systemctl restart tarefas-rust"
    no "$SAUDE" && echo "voltou para o anterior"; exit
fi

if [[ $O_QUE == --menu ]]; then
    MENU=/etc/nginx/snippets/quadro-menu.conf
    case ${3:-} in
        liga)
            no "curl -fsS -m 5 http://127.0.0.1/quadro/saude >/dev/null" || { echo "o quadro não responde: menu não trocado"; exit 1; }
            # Recusado pelo nginx, volta ao que estava ligado (ou a nada, se era a primeira vez).
            no "rm -f /opt/tarefas-rust/menu-antes; test ! -f $MENU || cp -p $MENU /opt/tarefas-rust/menu-antes"
            envia "$AQUI/nginx-menu.conf" $MENU
            no "nginx -t 2>/opt/tarefas-rust/nginx.log && systemctl reload nginx || {
                cat /opt/tarefas-rust/nginx.log; rm -f $MENU
                test ! -f /opt/tarefas-rust/menu-antes || cp -p /opt/tarefas-rust/menu-antes $MENU; exit 1; }"
            echo "o menu e os links do container $CT abrem o quadro, a Agenda, o Funil, Revendas e clientes, Produtos, o Faturamento, Receitas, Despesas, o Caixa, a Cobrança de revendas, Projetos, o Monitor e a Manutenção novos" ;;
        desliga)
            no "rm -f $MENU && nginx -t 2>/dev/null && systemctl reload nginx"
            echo "o menu e os links do container $CT voltaram às telas antigas" ;;
        *) echo "use --menu liga ou --menu desliga"; exit 1 ;;
    esac
    exit
fi

no "mkdir -p /opt/tarefas-rust"
envia "$O_QUE" /opt/tarefas-rust/tarefas.novo
MEU=$(shasum -a 256 "$O_QUE" | cut -d' ' -f1)
[[ $(no "sha256sum /opt/tarefas-rust/tarefas.novo | cut -d' ' -f1") == "$MEU" ]] || { echo "o binário chegou diferente"; exit 1; }
envia "$AQUI/tarefas-rust.service" /etc/systemd/system/tarefas-rust.service
no "cd /opt/tarefas-rust && chmod 755 tarefas.novo && { test ! -f tarefas || cp -p tarefas tarefas.anterior; } && mv tarefas.novo tarefas &&
    systemctl daemon-reload && systemctl enable -q tarefas-rust && systemctl restart tarefas-rust"
if ! no "$SAUDE"; then
    no "journalctl -u tarefas-rust -n 15 --no-pager -o cat"
    no "cd /opt/tarefas-rust && if test -f tarefas.anterior; then cp -p tarefas.anterior tarefas && systemctl restart tarefas-rust; else systemctl disable -q --now tarefas-rust; fi"
    echo "FALHOU: o serviço não respondeu; voltei ao que estava"; exit 1
fi

# Só depois de o serviço responder é que o endereço passa a existir.
envia "$AQUI/quadro-proxy.inc" /etc/nginx/snippets/quadro-proxy.inc
envia "$AQUI/nginx-quadro.conf" /etc/nginx/snippets/quadro.conf
no "F=/etc/nginx/sites-available/alfamatriz
    cp -p \$F /opt/tarefas-rust/nginx-antes
    grep -q 'snippets/quadro\*' \$F || sed -i '0,/^    client_max_body_size/s||    include snippets/quadro*.conf;\\n\\n    client_max_body_size|' \$F
    if nginx -t 2>/opt/tarefas-rust/nginx.log; then systemctl reload nginx
    else cat /opt/tarefas-rust/nginx.log; cp -p /opt/tarefas-rust/nginx-antes \$F; exit 1; fi"
sleep 1
no "curl -fsS -m 5 http://127.0.0.1/quadro/saude" && echo " — no ar em /quadro/ do container $CT"
