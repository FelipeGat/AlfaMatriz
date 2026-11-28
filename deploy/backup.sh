#!/usr/bin/env bash
#
# Cópia diária do AlfaMatriz — banco e anexos —, rodada pelo cron do container.
#
# Uso:
#   deploy/backup.sh [--dir CAMINHO] [--anexos CAMINHO] [--reter N] [--sem-dump]
#                    [--drive] [--env ARQUIVO] [--remoto DESTINO]
#   deploy/backup.sh --conferir-drive [--env ARQUIVO] [--remoto DESTINO]
#
# --dir CAMINHO     onde guardar as cópias (padrão: /var/backups/alfamatriz)
# --anexos CAMINHO  a pasta de anexos a copiar
#                   (padrão: /var/www/alfamatriz/compartilhado/anexos)
# --reter N         quantas cópias manter, de cada tipo (padrão: 7)
# --sem-dump        só aplica a retenção, sem falar com o banco. Existe para o
#                   teste conferir a retenção de verdade, num diretório
#                   temporário, sem precisar de um MariaDB.
# --drive           depois da cópia local, envia ao Google Drive (rclone) e avisa
#                   no Telegram. É opt-in porque o vigia de tags também chama
#                   este script antes de cada migração, e ali não faz sentido
#                   mandar aviso nem subir arquivo. Sem o --env ou sem o rclone,
#                   faz só a cópia local, como sempre fez.
# --env ARQUIVO     TELEGRAM_BOT_TOKEN e TELEGRAM_CHAT_ID, um por linha
#                   (padrão: /root/.alfamatriz-backup.env, chmod 600)
# --remoto DESTINO  pasta do Drive no rclone (padrão: "gdrive:AlfaMatriz Backups")
# --conferir-drive  não faz backup: só confere se a pasta de hoje chegou ao
#                   Drive e avisa no Telegram se não chegou (cron das 08:00 BRT)
#
# O painel guarda faturamento e financeiro reais: sem isto, uma falha de
# disco leva o negócio junto.
#
# Os anexos vêm junto porque o banco guarda só o CAMINHO do arquivo, nunca o
# conteúdo: restaurar apenas o dump devolve a linha da cobrança e não o PDF, e
# a tela passa a responder "arquivo não encontrado" para um anexo que o sistema
# jura existir. O vzdump do Proxmox cobre o container inteiro todo dia, mas
# recuperar um anexo por ele significa restaurar a máquina toda — caro demais
# para o caso comum, que é um arquivo apagado por engano.

set -euo pipefail

DIR="/var/backups/alfamatriz"
ANEXOS="/var/www/alfamatriz/compartilhado/anexos"
RETER=7
BANCO="${DB_DATABASE:-alfamatriz}"
USUARIO="${DB_USERNAME:-alfamatriz}"
COM_DUMP=1
DRIVE=0
CONFERIR=0
ENV_ARQ="/root/.alfamatriz-backup.env"
REMOTO="gdrive:AlfaMatriz Backups"
ETAPA="início"

while [[ $# -gt 0 ]]; do
    case "$1" in
        --dir) DIR="$2"; shift 2 ;;
        --anexos) ANEXOS="$2"; shift 2 ;;
        --reter) RETER="$2"; shift 2 ;;
        --sem-dump) COM_DUMP=0; shift ;;
        --drive) DRIVE=1; shift ;;
        --conferir-drive) CONFERIR=1; shift ;;
        --env) ENV_ARQ="$2"; shift 2 ;;
        --remoto) REMOTO="$2"; shift 2 ;;
        *) echo "backup.sh: argumento desconhecido: $1" >&2; exit 1 ;;
    esac
done

HOJE="$(date +%Y-%m-%d)"

# ---------------------------------------------------------------- Telegram
#
# O token vem de um arquivo à parte (chmod 600), nunca do script nem do
# ambiente do cron. Lido linha a linha, e não com `source`: o arquivo é só
# dado, e não deve poder rodar comando.
TELEGRAM_BOT_TOKEN=""
TELEGRAM_CHAT_ID=""
if [[ -f "$ENV_ARQ" ]]; then
    while IFS='=' read -r CHAVE VALOR; do
        case "$CHAVE" in
            TELEGRAM_BOT_TOKEN) TELEGRAM_BOT_TOKEN="$VALOR" ;;
            TELEGRAM_CHAT_ID) TELEGRAM_CHAT_ID="$VALOR" ;;
        esac
    done < "$ENV_ARQ"
fi

# Texto simples, sem parse_mode. No log fica só o "ok" da resposta: a URL da
# API leva o token, e o curl a imprimiria no erro. O endereço vai por stdin
# (-K -) para o token também não aparecer na lista de processos.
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
    return 0
}

# Tempo desde o início do script (SECONDS é do próprio bash), como o AlfaControl: "66m 33s".
duracao() {
    echo "$((SECONDS / 60))m $((SECONDS % 60))s"
}

data_atras() {
    date -d "$1 days ago" +%Y-%m-%d 2>/dev/null || date -v-"$1"d +%Y-%m-%d
}

# ------------------------------------------------------------------ Drive
MOTIVO_DRIVE=""

# Conferência das 08:00 BRT. O backup roda às 00:17 BRT e já avisa o que deu
# certo; esta é a rede por baixo, para o caso de o próprio cron não ter rodado.
conferir_drive() {
    local ARQS
    if ! command -v rclone >/dev/null 2>&1; then
        notificar "⚠️ Backup AlfaMatriz: não consegui conferir o Google Drive
🔧 rclone ausente no CT 115
📅 $HOJE"
        return 0
    fi

    ARQS="$(rclone lsf --files-only "$REMOTO/$HOJE" 2>/dev/null || true)"
    if grep -q "^alfamatriz-$HOJE\.sql\.gz$" <<<"$ARQS" && grep -q "^alfamatriz-anexos-$HOJE\.tar\.gz$" <<<"$ARQS"; then
        echo "conferência: a pasta $HOJE está completa no Drive"
    else
        echo "conferência: a pasta $HOJE NÃO está completa no Drive"
        notificar "⚠️ Backup AlfaMatriz INCOMPLETO no Google Drive
☁️ A pasta de $HOJE não tem o banco e os anexos
📄 Veja /var/log/alfamatriz-backup.log no CT 115
📅 $HOJE"
    fi
}

if [[ "$CONFERIR" -eq 1 ]]; then
    if [[ ! -f "$ENV_ARQ" ]]; then
        echo "backup.sh: $ENV_ARQ não existe — nada a conferir." >&2
        exit 1
    fi
    conferir_drive
    exit 0
fi

if [[ "$DRIVE" -eq 1 && ! -f "$ENV_ARQ" ]]; then
    echo "    AVISO: $ENV_ARQ não existe — só a cópia local, sem Drive nem aviso."
    DRIVE=0
fi

# Qualquer saída com erro avisa no Telegram dizendo EM QUE ETAPA parou. O erro
# do Drive não passa por aqui: ele não derruba a rodada (ver mais abaixo).
ao_sair() {
    local COD=$?
    if [[ "$COD" -ne 0 && "$DRIVE" -eq 1 ]]; then
        notificar "❌ Backup AlfaMatriz FALHOU
🔧 Etapa: $ETAPA
📄 Veja /var/log/alfamatriz-backup.log no CT 115
📅 $HOJE | ⏱ $(duracao)"
    fi
}
trap ao_sair EXIT

# Faz espaço ANTES de enviar: a cota do Drive é pequena, e enviar primeiro
# deixaria a cópia nova morrer por falta de lugar onde a antiga ainda ocupa.
# Apaga de vez (sem lixeira, que também conta na cota) as pastas fora da
# janela de $RETER dias e as incompletas — envio interrompido que deixou só
# metade e que, restaurada, enganaria.
faxinar_drive() {
    local LISTA NOME CORTE ARQS
    CORTE="$(data_atras $((RETER - 1)))"
    LISTA="$(rclone lsf --dirs-only "$REMOTO")" || return 1

    while IFS= read -r NOME; do
        NOME="${NOME%/}"
        [[ "$NOME" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]] || continue

        if [[ "$NOME" < "$CORTE" ]]; then
            echo "    Drive: removendo $NOME (fora dos $RETER dias)"
            rclone purge --drive-use-trash=false "$REMOTO/$NOME" || return 1
        elif [[ "$NOME" != "$HOJE" ]]; then
            ARQS="$(rclone lsf --files-only "$REMOTO/$NOME")" || return 1
            if ! grep -q "^alfamatriz-$NOME\.sql\.gz$" <<<"$ARQS" || ! grep -q "^alfamatriz-anexos-$NOME\.tar\.gz$" <<<"$ARQS"; then
                echo "    Drive: removendo $NOME (pasta incompleta)"
                rclone purge --drive-use-trash=false "$REMOTO/$NOME" || return 1
            fi
        fi
    done <<<"$LISTA"
}

enviar_ao_drive() {
    local ARQUIVO NOME TAM NO_DRIVE ENVIADOS=0

    if ! command -v rclone >/dev/null 2>&1; then
        MOTIVO_DRIVE="rclone não está instalado no CT 115"
        return 1
    fi

    ETAPA="faxina do Drive"
    rclone mkdir "$REMOTO" || { MOTIVO_DRIVE="não consegui abrir a pasta do Drive"; return 1; }
    faxinar_drive || { MOTIVO_DRIVE="falhou a faxina do Drive"; return 1; }

    ETAPA="envio ao Drive"
    for ARQUIVO in "$DIR/alfamatriz-$HOJE.sql.gz" "$DIR/alfamatriz-anexos-$HOJE.tar.gz"; do
        [[ -f "$ARQUIVO" ]] || continue
        NOME="$(basename "$ARQUIVO")"
        TAM="$(wc -c < "$ARQUIVO" | tr -d ' ')"

        echo "==> enviando $NOME ao Drive"
        rclone copy "$ARQUIVO" "$REMOTO/$HOJE/" || { MOTIVO_DRIVE="falhou o envio de $NOME"; return 1; }

        # Conferir o tamanho lá: `copy` com exit 0 não prova que o arquivo
        # inteiro chegou.
        NO_DRIVE="$(rclone lsf --files-only --format sp "$REMOTO/$HOJE")" || { MOTIVO_DRIVE="não consegui conferir $NOME no Drive"; return 1; }
        if ! grep -qxF "$TAM;$NOME" <<<"$NO_DRIVE"; then
            MOTIVO_DRIVE="o tamanho de $NOME no Drive não bate com o local"
            return 1
        fi
        ENVIADOS=$((ENVIADOS + 1))
    done

    if [[ "$ENVIADOS" -eq 0 ]]; then
        MOTIVO_DRIVE="não havia arquivo do dia para enviar"
        return 1
    fi
}

mkdir -p "$DIR"

if [[ "$COM_DUMP" -eq 1 ]]; then
    SENHA=""
    if [[ -f /root/.alfamatriz-db-pass ]]; then
        SENHA="$(cat /root/.alfamatriz-db-pass)"
    fi

    ARQUIVO="$DIR/alfamatriz-$HOJE.sql.gz"
    ETAPA="dump do banco"

    echo "==> gerando $ARQUIVO"
    if [[ -n "$SENHA" ]]; then
        mariadb-dump --single-transaction --quick -u "$USUARIO" -p"$SENHA" "$BANCO" | gzip -9 > "$ARQUIVO"
    else
        mariadb-dump --single-transaction --quick "$BANCO" | gzip -9 > "$ARQUIVO"
    fi

    # Dump vazio é pior que dump nenhum: dá falsa sensação de proteção.
    if [[ ! -s "$ARQUIVO" ]]; then
        rm -f "$ARQUIVO"
        echo "backup.sh: o dump saiu vazio — cópia descartada." >&2
        exit 1
    fi
fi

# Os anexos saem DEPOIS do banco, de propósito. Entre uma cópia e outra alguém
# pode anexar um arquivo, e uma das pontas vai ficar mais nova que a outra:
# nesta ordem sobra arquivo sem linha no banco, que não incomoda ninguém; na
# ordem inversa faltaria arquivo para uma linha que existe — que é justamente o
# "arquivo não encontrado" que esta cópia veio evitar.
#
# Pasta ausente avisa mas não derruba a rodada: o dump do banco já está pronto
# neste ponto, e perdê-lo por causa dos anexos seria trocar a proteção maior
# pela menor. Em compensação o aviso vai para o log do cron, onde é visível.
ETAPA="cópia dos anexos"
if [[ -d "$ANEXOS" ]]; then
    COPIA_ANEXOS="$DIR/alfamatriz-anexos-$HOJE.tar.gz"

    echo "==> gerando $COPIA_ANEXOS"
    # `-C "$ANEXOS" .` guarda os caminhos relativos à própria pasta de anexos,
    # para a restauração poder apontar o destino sem depender de onde a cópia
    # foi feita. O `.` também leva os arquivos ocultos, como o .gitignore que
    # mora lá.
    tar -czf "$COPIA_ANEXOS" -C "$ANEXOS" .

    if [[ ! -s "$COPIA_ANEXOS" ]]; then
        rm -f "$COPIA_ANEXOS"
        echo "backup.sh: a cópia dos anexos saiu vazia — descartada." >&2
        exit 1
    fi
else
    echo "    AVISO: $ANEXOS não existe — os anexos NÃO foram copiados."
fi

# Retenção: mantém as N cópias mais recentes de cada tipo e apaga o resto.
# Sem `mapfile`: ele não existe no bash 3.x, e este script também roda no
# macOS durante os testes.
#
# Os dois tipos são podados pela mesma régua e no mesmo dia, para que cada
# dump encontre os anexos da mesma data ao ser restaurado. Contar os dois
# juntos deixaria a série mais curta sumindo antes da outra.
aplicar_retencao() {
    local PADRAO="$1"
    local COPIAS=()
    local COPIA

    while IFS= read -r COPIA; do
        [[ -n "$COPIA" ]] && COPIAS+=("$COPIA")
    done < <(ls -1t $PADRAO 2>/dev/null || true)

    if [[ "${#COPIAS[@]}" -gt "$RETER" ]]; then
        for (( i=RETER; i<${#COPIAS[@]}; i++ )); do
            echo "    removendo ${COPIAS[$i]}"
            rm -f "${COPIAS[$i]}"
        done
    fi
}

ETAPA="retenção local"
echo "==> aplicando retenção (mantendo $RETER cópias de cada tipo)"
aplicar_retencao "$DIR/alfamatriz-*.sql.gz"
aplicar_retencao "$DIR/alfamatriz-anexos-*.tar.gz"

contar() {
    ls -1 $1 2>/dev/null | wc -l | tr -d ' '
}

echo "backup.sh: concluído — $(contar "$DIR/alfamatriz-*.sql.gz") cópia(s) do banco e $(contar "$DIR/alfamatriz-anexos-*.tar.gz") dos anexos em $DIR"

# O Drive fica por último e NÃO derruba a rodada: a cópia local já está feita,
# e o que a falha do Drive muda é o aviso (⚠️ SEM CÓPIA EXTERNA), não o exit.
if [[ "$DRIVE" -eq 1 ]]; then
    TAMANHO_BANCO="$(du -h "$DIR/alfamatriz-$HOJE.sql.gz" 2>/dev/null | cut -f1 || true)"
    TAMANHO_ANEXOS="$(du -h "$DIR/alfamatriz-anexos-$HOJE.tar.gz" 2>/dev/null | cut -f1 || true)"

    if enviar_ao_drive; then
        COPIAS_NO_DRIVE="$(rclone lsf --dirs-only "$REMOTO" 2>/dev/null | wc -l | tr -d ' ' || true)"
        notificar "✅ Backup AlfaMatriz concluído
📦 Banco: ${TAMANHO_BANCO:-?} | Anexos: ${TAMANHO_ANEXOS:-?}
☁️ Local + Google Drive ($COPIAS_NO_DRIVE cópia(s))
📅 $HOJE | ⏱ $(duracao)"
    else
        echo "backup.sh: AVISO — sem cópia externa: $MOTIVO_DRIVE"
        notificar "⚠️ Backup AlfaMatriz SEM CÓPIA EXTERNA
📦 Banco: ${TAMANHO_BANCO:-?} | Anexos: ${TAMANHO_ANEXOS:-?}
💾 Só local — o Google Drive falhou (etapa: $ETAPA; $MOTIVO_DRIVE)
📅 $HOJE | ⏱ $(duracao)"
    fi
fi
