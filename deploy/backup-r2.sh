#!/usr/bin/env bash
#
# Segunda cópia externa do AlfaMatriz: restic no Cloudflare R2, rodada pelo
# cron do PRÓPRIO container de produção (CT 115). Não substitui o backup.sh
# (local + Google Drive), que continua como está: é a cópia que sobra se o
# Drive falhar, se a conta do Google for perdida ou se o servidor inteiro sumir.
#
# Uso:
#   deploy/backup-r2.sh                um backup (o que o cron chama)
#   deploy/backup-r2.sh --medir        só mede o que iria, sem enviar nada
#   deploy/backup-r2.sh --iniciar      cria o repositório no R2 (uma vez só)
#   deploy/backup-r2.sh --instantaneos lista as cópias que estão lá
#
# Configuração (fora do git, só do root, chmod 600):
#   /root/.alfamatriz-r2.env        AWS_ACCESS_KEY_ID, AWS_SECRET_ACCESS_KEY e
#                                   RESTIC_REPOSITORY, um NOME=valor por linha
#   /root/.alfamatriz-restic-pass   a senha do repositório (cópia também no
#                                   chaveiro do Mac, serviço restic-alfamatriz).
#                                   Sem ela, o que está no R2 é lixo cifrado.
#   /root/.alfamatriz-backup.env    o mesmo Telegram do backup.sh, para o alerta
#
# O que entra em cada cópia:
#   - o dump do banco SEM compactar: o restic corta o arquivo em pedaços e só
#     envia os que mudaram. Um .sql.gz muda inteiro a cada dia e iria inteiro
#     todo dia; o .sql cru manda só a diferença.
#   - compartilhado/ (anexos, arquivos da Central de IA e o .env)
#   - storage/app/private das DUAS versões (azul e verde): o disco `local` grava
#     dentro da versão, e o que foi gravado na que saiu do ar continua lá.
#
# Retenção 7 diárias, 4 semanais, 3 mensais. Aos domingos, o restic relê 5% dos
# dados do R2 para provar que a cópia ainda abre. Falha avisa no grupo do
# Telegram no máximo uma vez por dia — o aviso existe para alguém agir, e dez
# avisos iguais ensinam a ignorar.
#
# O bucket é dividido com os outros sistemas e tem cota gratuita: o --medir
# existe para olhar o tamanho ANTES do primeiro envio.

set -euo pipefail

RAIZ="/var/www/alfamatriz"
TRABALHO="/var/backups/alfamatriz/r2"
CONF="/root/.alfamatriz-r2.env"
SENHA_RESTIC="/root/.alfamatriz-restic-pass"
TELEGRAM_ENV="/root/.alfamatriz-backup.env"
SENHA_BANCO="/root/.alfamatriz-db-pass"
BANCO="${DB_DATABASE:-alfamatriz}"
USUARIO="${DB_USERNAME:-alfamatriz}"
HOST_RESTIC="alfamatriz-producao"
MODO="backup"
ETAPA="início"

while [[ $# -gt 0 ]]; do
    case "$1" in
        --medir) MODO="medir"; shift ;;
        --iniciar) MODO="iniciar"; shift ;;
        --instantaneos) MODO="instantaneos"; shift ;;
        --raiz) RAIZ="$2"; shift 2 ;;
        --conf) CONF="$2"; shift 2 ;;
        *) echo "backup-r2.sh: argumento desconhecido: $1" >&2; exit 1 ;;
    esac
done

HOJE="$(date +%Y-%m-%d)"

# Lido linha a linha, e não com `source`: o arquivo é dado, não deve poder
# rodar comando. Só as chaves conhecidas entram no ambiente.
ler_conf() {
    local CHAVE VALOR
    [[ -f "$1" ]] || return 0
    while IFS='=' read -r CHAVE VALOR; do
        case "$CHAVE" in
            AWS_ACCESS_KEY_ID|AWS_SECRET_ACCESS_KEY|RESTIC_REPOSITORY) export "$CHAVE=$VALOR" ;;
            TELEGRAM_BOT_TOKEN) TELEGRAM_BOT_TOKEN="$VALOR" ;;
            TELEGRAM_CHAT_ID) TELEGRAM_CHAT_ID="$VALOR" ;;
        esac
    done < "$1"
}

TELEGRAM_BOT_TOKEN=""
TELEGRAM_CHAT_ID=""
ler_conf "$TELEGRAM_ENV"

# Igual ao backup.sh: texto simples, token fora da linha de comando e do log.
notificar() {
    [[ -n "$TELEGRAM_BOT_TOKEN" && -n "$TELEGRAM_CHAT_ID" ]] || return 0
    command -v curl >/dev/null 2>&1 || return 0
    local RESPOSTA
    RESPOSTA="$(printf 'url = "https://api.telegram.org/bot%s/sendMessage"\n' "$TELEGRAM_BOT_TOKEN" \
        | curl -sS --max-time 20 -K - \
            --data-urlencode "chat_id=$TELEGRAM_CHAT_ID" \
            --data-urlencode "text=$1" 2>/dev/null || true)"
    case "$RESPOSTA" in
        *'"ok":true'*) echo "    telegram: ok=true" ;;
        *) echo "    telegram: ok=false" ;;
    esac
}

# Um aviso por dia: a marca guarda a data do último. Se o cron falhar de novo
# no mesmo dia (rodada manual, nova tentativa), o log registra e o grupo não.
MARCA_ALERTA="/var/backups/alfamatriz/.r2-ultimo-alerta"
alertar_falha() {
    if [[ "$(cat "$MARCA_ALERTA" 2>/dev/null || true)" == "$HOJE" ]]; then
        echo "    alerta de hoje já enviado — não repito"
        return 0
    fi
    notificar "❌ Backup AlfaMatriz no R2 FALHOU
🔧 Etapa: $ETAPA
📄 Veja /var/log/alfamatriz-backup-r2.log no CT 115
💾 O backup do Google Drive é outro e segue valendo
📅 $HOJE"
    echo "$HOJE" > "$MARCA_ALERTA" 2>/dev/null || true
}

ao_sair() {
    local COD=$?
    rm -f "$TRABALHO/alfamatriz.sql" 2>/dev/null || true
    if [[ "$COD" -ne 0 && "$MODO" == "backup" ]]; then
        echo "backup-r2.sh: FALHOU na etapa: $ETAPA (código $COD)"
        alertar_falha
    fi
}
trap ao_sair EXIT

# Só os caminhos que existem: uma versão ausente (servidor recém-convertido)
# não pode derrubar a cópia do resto.
caminhos() {
    local C
    for C in "$RAIZ/compartilhado" \
             "$RAIZ/versoes/azul/storage/app/private" \
             "$RAIZ/versoes/verde/storage/app/private"; do
        [[ -e "$C" ]] && echo "$C"
    done
    return 0
}

# O dump cru vai para um arquivo, e não direto do pipe para o restic: com o
# pipe, um mariadb-dump que morre no meio ainda deixaria um instantâneo
# "bem-sucedido" com meio banco. No arquivo dá para conferir a última linha.
gerar_dump() {
    local SENHA=""
    ETAPA="dump do banco"
    mkdir -p "$TRABALHO"
    chmod 700 "$TRABALHO"
    [[ -f "$SENHA_BANCO" ]] && SENHA="$(cat "$SENHA_BANCO")"

    echo "==> dump do banco (sem compactar)"
    if [[ -n "$SENHA" ]]; then
        MYSQL_PWD="$SENHA" mariadb-dump --single-transaction --quick --routines --triggers \
            -u "$USUARIO" "$BANCO" > "$TRABALHO/alfamatriz.sql"
    else
        mariadb-dump --single-transaction --quick --routines --triggers \
            "$BANCO" > "$TRABALHO/alfamatriz.sql"
    fi

    # O mariadb-dump só escreve esta linha quando chega ao fim.
    if ! tail -n 1 "$TRABALHO/alfamatriz.sql" | grep -q '^-- Dump completed'; then
        echo "backup-r2.sh: o dump não terminou — cópia descartada." >&2
        return 1
    fi
}

exigir_conf() {
    ETAPA="configuração"
    command -v restic >/dev/null 2>&1 || { echo "backup-r2.sh: restic não instalado (apt install restic)" >&2; return 1; }
    [[ -f "$CONF" ]] || { echo "backup-r2.sh: falta $CONF" >&2; return 1; }
    [[ -s "$SENHA_RESTIC" ]] || { echo "backup-r2.sh: falta $SENHA_RESTIC" >&2; return 1; }
    ler_conf "$CONF"
    [[ -n "${AWS_ACCESS_KEY_ID:-}" && -n "${AWS_SECRET_ACCESS_KEY:-}" && -n "${RESTIC_REPOSITORY:-}" ]] \
        || { echo "backup-r2.sh: $CONF incompleto" >&2; return 1; }
    export RESTIC_PASSWORD_FILE="$SENHA_RESTIC"
}

case "$MODO" in
    medir)
        gerar_dump
        echo "==> tamanho do que iria (antes da compressão e da deduplicação do restic)"
        # shellcheck disable=SC2046
        du -shc "$TRABALHO/alfamatriz.sql" $(caminhos)
        exit 0
        ;;
    iniciar)
        exigir_conf
        ETAPA="criar o repositório"
        # Não é automático no backup de propósito: se a senha ou o endereço
        # estiverem errados, o backup deve FALHAR, e não criar um segundo
        # repositório vazio ao lado do bom.
        restic init
        exit 0
        ;;
    instantaneos)
        exigir_conf
        restic snapshots --host "$HOST_RESTIC"
        exit 0
        ;;
esac

# Duas rodadas ao mesmo tempo (cron + manual) brigariam pelo dump.
exec 9>/run/alfamatriz-backup-r2.lock
if ! flock -n 9; then
    echo "backup-r2.sh: outra rodada já está em curso — saindo."
    MODO="ocupado"
    exit 0
fi

echo "=== $(date '+%Y-%m-%d %H:%M:%S') backup no R2"
exigir_conf

# Lock esquecido por uma rodada morta (queda do host) travaria todas as
# seguintes; o `unlock` sem --remove-all só apaga os que já venceram.
ETAPA="destravar o repositório"
restic unlock

gerar_dump

ETAPA="envio ao R2"
echo "==> restic backup"
# shellcheck disable=SC2046
restic backup --host "$HOST_RESTIC" --tag diario "$TRABALHO/alfamatriz.sql" $(caminhos)
rm -f "$TRABALHO/alfamatriz.sql"

ETAPA="retenção"
echo "==> restic forget --prune"
restic forget --host "$HOST_RESTIC" --keep-daily 7 --keep-weekly 4 --keep-monthly 3 --prune

if [[ "$(date +%u)" == "7" ]]; then
    ETAPA="conferência semanal (check 5%)"
    echo "==> restic check --read-data-subset=5%"
    restic check --read-data-subset=5%
fi

echo "backup-r2.sh: concluído em $((SECONDS / 60))m $((SECONDS % 60))s"
