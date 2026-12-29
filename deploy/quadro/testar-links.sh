#!/usr/bin/env bash
# Confere os desvios do nginx com um sistema de mentira: quem abre a tela nova, quem fica na antiga.
#   testar-local nginx:1.29-trixie 'bash deploy/quadro/testar-links.sh'
set -euo pipefail
cd "$(dirname "$0")"
mkdir -p /etc/nginx/snippets
cp quadro-proxy.inc /etc/nginx/snippets/
corpo=$(mktemp)
# 8140 é o serviço: o cookie `r` diz o que ele responde na porta de cada tela. 80 é o site, com o PHP de mentira.
cat > /etc/nginx/conf.d/default.conf <<EOF
map \$uri \$porta { ~^/api/(?<qual>[a-z]+)/porta\$ \$qual; default ""; }
server {
    listen 8140;
    location / {
        if (\$cookie_r = 401) { return 401; }
        if (\$cookie_r = 403) { return 403; }
        if (\$cookie_r = 500) { return 500; }
        set \$x "\$cookie_so:\$porta";
        if (\$x ~ "^(revendas:clientes|clientes:revendas)\$") { return 403; }
        return 200 "novo \$request_uri";
    }
}
server {
    listen 80;
    root /nada;
    location / { try_files \$uri \$uri/ /index.php?\$query_string; }
    include $PWD/nginx-quadro.conf;
    include $PWD/nginx-menu.conf;
    location ~ \.php\$ { return 200 "php \$request_method \$request_uri"; }
}
EOF
nginx -t 2>&1 | tail -1
# Solto da saída: preso a ela, quem lê o resultado esperaria o nginx para sempre.
nginx >/dev/null 2>&1
trap 'nginx -s stop 2>/dev/null' EXIT
falhas=0
ve() { # nome, esperado, argumentos do curl…
    local nome=$1 quer=$2 veio; shift 2
    veio=$(curl -s -m 5 -o "$corpo" -w '%{http_code} %{redirect_url}' "$@")
    veio="${veio//http:\/\/127.0.0.1/}"; [[ $veio == 200* ]] && veio="$(cat "$corpo")"
    [[ $veio == "$quer" ]] && echo "ok     $nome" || { echo "FALHOU $nome: queria «$quer», veio «$veio»"; falhas=1; }
}
S=http://127.0.0.1
ve 'revendas'                 '302 /quadro/revendas' $S/revendas
ve 'revendas com busca'       '302 /quadro/revendas?busca=sul' "$S/revendas?busca=sul"
ve 'nova revenda'             '302 /quadro/revendas' $S/revendas/create
ve 'ficha da revenda'         '302 /quadro/revendas?ver=7' $S/revendas/7/edit
ve 'clientes'                 '302 /quadro/revendas?aba=clientes' $S/clientes
ve 'clientes de um sistema'   '302 /quadro/revendas?aba=clientes&sistema=3' "$S/clientes?sistema=3"
ve 'novo cliente'             '302 /quadro/revendas?aba=clientes' $S/clientes/create
ve 'ficha do cliente'         '302 /quadro/revendas?aba=clientes&cliente=5' $S/clientes/5/edit
for l in revendas clientes; do
    ve "$l: cadastrar é do PHP" "php POST /$l" -X POST $S/$l
    ve "$l: gravar é do PHP"    "php POST /$l/5" -X POST $S/$l/5
    ve "$l: outro subcaminho"   "php GET /$l/5/outra" $S/$l/5/outra
    for r in 401 403 500; do ve "$l com $r fica no PHP" "php GET /$l?busca=a" -b "r=$r" "$S/$l?busca=a"; done
done
ve 'só vê clientes: revendas'  'php GET /revendas' -b so=clientes $S/revendas
ve 'só vê clientes: clientes'  '302 /quadro/revendas?aba=clientes' -b so=clientes $S/clientes
ve 'só vê revendas: clientes'  'php GET /clientes/5/edit' -b so=revendas $S/clientes/5/edit
ve 'a tela nova'               'novo /revendas?aba=clientes' "$S/quadro/revendas?aba=clientes"
ve 'produtos'                 '302 /quadro/produtos' $S/produtos
ve 'sistemas internos'        '302 /quadro/produtos?aba=internos' "$S/produtos?aba=internos"
ve 'novo produto'             '302 /quadro/produtos' $S/sistemas/create
ve 'novo sistema interno'     '302 /quadro/produtos?aba=internos' "$S/sistemas/create?natureza=interno"
ve 'ficha do produto'         '302 /quadro/produtos?ver=4' $S/sistemas/4/edit
ve 'produtos: cadastrar é do PHP' 'php POST /sistemas' -X POST $S/sistemas
ve 'produtos: gravar é do PHP'    'php POST /sistemas/4' -X POST $S/sistemas/4
ve 'produtos: preço é do PHP'     'php POST /sistemas/4/precos' -X POST $S/sistemas/4/precos
for r in 401 403 500; do ve "produtos com $r fica no PHP" 'php GET /produtos?aba=internos' -b "r=$r" "$S/produtos?aba=internos"; done
ve 'faturamento'              '302 /quadro/faturamento' $S/faturamento
ve 'faturamento de um mês'    '302 /quadro/faturamento?competencia=2026-11' "$S/faturamento?competencia=2026-11"
ve 'faturamento: a planilha antiga é do PHP' 'php GET /faturamento?exportar=csv' "$S/faturamento?exportar=csv"
ve 'faturamento: gerar é do PHP'  'php POST /faturamento/gerar' -X POST $S/faturamento/gerar
for r in 401 403 500; do ve "faturamento com $r fica no PHP" 'php GET /faturamento?competencia=2026-11' -b "r=$r" "$S/faturamento?competencia=2026-11"; done
ve 'receitas'                 '302 /quadro/receitas' $S/cobrancas
ve 'receitas de um cliente'   '302 /quadro/receitas?cliente=5' "$S/cobrancas?cliente=5"
ve 'receitas: o link do painel antigo' '302 /quadro/receitas?status=pendente' "$S/cobrancas?status=pendente"
ve 'uma receita'              '302 /quadro/receitas?ver=16' $S/cobrancas/16
ve 'editar uma receita'       '302 /quadro/receitas?ver=16' "$S/cobrancas/16/edit?volta=1"
ve 'nova receita'             '302 /quadro/receitas' $S/cobrancas/create
ve 'receitas: lançar é do PHP'  'php POST /cobrancas' -X POST $S/cobrancas
ve 'receitas: baixa é do PHP'   'php POST /cobrancas/16/baixar' -X POST $S/cobrancas/16/baixar
ve 'receitas: gravar é do PHP'  'php POST /cobrancas/16' -X POST $S/cobrancas/16
ve 'receitas: anexo é do PHP'   'php GET /cobrancas/anexos/3/download' $S/cobrancas/anexos/3/download
for r in 401 403 500; do ve "receitas com $r fica no PHP" 'php GET /cobrancas/16' -b "r=$r" $S/cobrancas/16; done
ve 'despesas'                 '302 /quadro/despesas' $S/contas-pagar
ve 'despesas: o link do painel antigo' '302 /quadro/despesas?status=em_aberto' "$S/contas-pagar?status=em_aberto"
ve 'editar uma despesa'       '302 /quadro/despesas?ver=16' "$S/contas-pagar/16/edit?volta=1"
ve 'nova despesa'             '302 /quadro/despesas' $S/contas-pagar/create
ve 'as que se repetem'        '302 /quadro/despesas?visao=recorrentes' $S/contas-fixas-pagar
ve 'nova que se repete'       '302 /quadro/despesas?visao=recorrentes' $S/contas-fixas-pagar/create
ve 'editar a que se repete'   '302 /quadro/despesas?visao=recorrentes&fixa=4' $S/contas-fixas-pagar/4/edit
ve 'despesas: lançar é do PHP'  'php POST /contas-pagar' -X POST $S/contas-pagar
ve 'despesas: baixa é do PHP'   'php POST /contas-pagar/16/baixar' -X POST $S/contas-pagar/16/baixar
ve 'despesas: gravar é do PHP'  'php POST /contas-pagar/16' -X POST $S/contas-pagar/16
ve 'despesas: anexo é do PHP'   'php GET /contas-pagar/anexos/3/download' $S/contas-pagar/anexos/3/download
ve 'despesas: gerar o mês é do PHP' 'php POST /contas-fixas-pagar/gerar' -X POST $S/contas-fixas-pagar/gerar
ve 'despesas: pausar é do PHP'  'php POST /contas-fixas-pagar/4/pausar' -X POST $S/contas-fixas-pagar/4/pausar
ve 'caixa'                    '302 /quadro/caixa' $S/contas-financeiras
ve 'nova conta'               '302 /quadro/caixa' $S/contas-financeiras/create
ve 'editar uma conta'         '302 /quadro/caixa?ver=4' $S/contas-financeiras/4/edit
ve 'extrato de uma conta'     '302 /quadro/caixa?mes=todos&conta=4' "$S/contas-financeiras/4/extrato?page=2"
ve 'caixa: cadastrar é do PHP' 'php POST /contas-financeiras' -X POST $S/contas-financeiras
ve 'caixa: gravar é do PHP'   'php POST /contas-financeiras/4' -X POST $S/contas-financeiras/4
for r in 401 403 500; do ve "caixa com $r fica no PHP" 'php GET /contas-financeiras/4/extrato' -b "r=$r" $S/contas-financeiras/4/extrato; done
ve 'cobrança de revendas'     '302 /quadro/cobranca-revendas' $S/financeiro/cobranca-revendas
ve 'cobrança de uma revenda'  '302 /quadro/cobranca-revendas?revenda=4' "$S/financeiro/cobranca-revendas?revenda=4"
ve 'cobrança: gravar é do PHP' 'php POST /financeiro/cobranca-revendas/4' -X POST $S/financeiro/cobranca-revendas/4
ve 'cobrança: emitir é do PHP' 'php POST /financeiro/cobranca-revendas/cobrancas/9/emitir' -X POST $S/financeiro/cobranca-revendas/cobrancas/9/emitir
for r in 401 403 500; do ve "cobrança com $r fica no PHP" 'php GET /financeiro/cobranca-revendas' -b "r=$r" "$S/financeiro/cobranca-revendas"; done
for l in contas-pagar contas-fixas-pagar; do for r in 401 403 500; do ve "$l com $r fica no PHP" "php GET /$l/16/edit" -b "r=$r" $S/$l/16/edit; done; done
ve 'projetos'                 '302 /quadro/projetos' $S/vixcard/projetos
ve 'projetos: a pasta antiga' '302 /quadro/projetos' "$S/vixcard/projetos?pasta=alfa"
for r in 401 403 500; do ve "projetos com $r fica no PHP" 'php GET /vixcard/projetos?pasta=alfa' -b "r=$r" "$S/vixcard/projetos?pasta=alfa"; done
ve 'funil'                     '302 /quadro/funil' $S/leads
ve 'agenda'                    '302 /quadro/agenda?d=1' "$S/agenda?d=1"
ve 'monitor'                   '302 /quadro/monitor?ver=incidentes' $S/monitor/incidentes
ve 'manutenção'                '302 /quadro/manutencao' $S/manutencao
ve 'tarefa'                    '302 /quadro/?tarefa=9' "$S/tarefas?tarefa=9"
# O serviço fora do ar.
sed -i 's/listen 8140/listen 8999/' /etc/nginx/conf.d/default.conf; nginx -s reload 2>/dev/null; sleep 1
ve 'fora do ar: endereço antigo' 'php GET /clientes?sistema=3' "$S/clientes?sistema=3"
ve 'fora do ar: endereço novo'   '302 /revendas?aba=clientes' "$S/quadro/revendas?aba=clientes"
[[ $falhas == 0 ]] && echo 'todos os desvios certos'; exit $falhas
