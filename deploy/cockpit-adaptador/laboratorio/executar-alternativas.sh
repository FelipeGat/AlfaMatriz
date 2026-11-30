#!/usr/bin/env bash
# Laboratório do adaptador Cockpit: Keycloak real + DNS real + iniciar.mjs, tudo numa rede Docker interna (sem saída para a internet).
# Segredos nascem aqui (openssl rand) e vivem em $LAB, fora do repositório (modo 700). Nada disso é impresso.
# CA e certificados são descartáveis e só o processo do laboratório os confia (NODE_EXTRA_CA_CERTS no container do harness).
set -euo pipefail
AQUI="$(cd "$(dirname "$0")" && pwd)"; REPO="$(cd "$AQUI/../../.." && pwd)"
LAB="${LAB:-/tmp/cockpit-lab-$$}"; REDE=cockpit-e1043-net; KC=cockpit-e1043-kc; VOL=cockpit-e1043-data
KC_IMG="${KC_IMG:-quay.io/keycloak/keycloak:26.4.7}"; NODE_IMG="node:22"
ALTERNATIVA="${ALTERNATIVA:-B}"
umask 077; mkdir -p "$LAB"/{certs,estado,saida,backup}
limpar() { docker rm -f "$KC" >/dev/null 2>&1 || true; docker network rm "$REDE" >/dev/null 2>&1 || true; docker volume rm "$VOL" >/dev/null 2>&1 || true; }
trap limpar EXIT; limpar

# --- certificados descartáveis (EC P-256, 1 dia)
cd "$LAB/certs"
nova_ca() { openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -keyout "$1.key" -out "$1.pem" -days 1 -subj "/CN=$1" -addext basicConstraints=critical,CA:TRUE -addext keyUsage=critical,keyCertSign 2>/dev/null; }
emitir() { # nome  SANs  ca
  openssl req -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -keyout "$1.key" -out "$1.csr" -subj "/CN=$1" 2>/dev/null
  printf 'subjectAltName=%s\nextendedKeyUsage=serverAuth\nbasicConstraints=CA:FALSE\n' "$2" > "$1.ext"
  openssl x509 -req -in "$1.csr" -CA "$3.pem" -CAkey "$3.key" -CAcreateserial -out "$1.pem" -days 1 -extfile "$1.ext" 2>/dev/null
}
nova_ca ca; nova_ca ca-estranha
emitir kc 'DNS:kc.cockpit.test,DNS:flip.cockpit.test' ca
emitir upstream 'DNS:matriz.cockpit.test,DNS:gestor.cockpit.test' ca
emitir estranha 'DNS:estranha.cockpit.test' ca-estranha
chmod 644 *.pem *.key; cd "$AQUI"

# --- segredos efêmeros
SENHA_ADMIN="$(openssl rand -base64 24 | tr -d '/+=')"
printf 'KC_BOOTSTRAP_ADMIN_USERNAME=lab-admin\nKC_BOOTSTRAP_ADMIN_PASSWORD=%s\nADMIN_USER=lab-admin\nADMIN_PASS=%s\n' "$SENHA_ADMIN" "$SENHA_ADMIN" > "$LAB/env"
printf 'nameserver 11.77.0.3\noptions timeout:1 attempts:2\n' > "$LAB/resolv.conf"; chmod 644 "$LAB/resolv.conf"
chmod 777 "$LAB/estado" "$LAB/saida"

docker network create --internal --subnet 11.77.0.0/24 "$REDE" >/dev/null
docker volume create "$VOL" >/dev/null

subir_kc() {
  docker run -d --name "$KC" --network "$REDE" --ip 11.77.0.2 --security-opt no-new-privileges --cap-drop ALL --memory 1500m \
    --env-file "$LAB/env" -v "$VOL":/opt/keycloak/data -v "$LAB/certs":/certs:ro "$KC_IMG" start ${KC_FEATURES:+--features="$KC_FEATURES"} \
    --hostname=https://kc.cockpit.test --http-enabled=false --https-port=443 \
    --https-certificate-file=/certs/kc.pem --https-certificate-key-file=/certs/kc.key >/dev/null
}
lab() {
  docker run --rm --network "$REDE" --ip 11.77.0.3 --user 1000:1000 --cap-drop ALL --security-opt no-new-privileges --read-only --tmpfs /tmp:rw,size=64m --memory 512m \
    -v "$REPO":/app:ro -v "$LAB/certs":/certs:ro -v "$LAB/estado":/estado -v "$LAB/saida":/saida -v "$LAB/resolv.conf":/etc/resolv.conf:ro \
    --env-file "$LAB/env" -e ALTERNATIVA="$ALTERNATIVA" -e IP_KC=11.77.0.2 -e IP_RUN=11.77.0.3 -e NODE_EXTRA_CA_CERTS=/certs/ca.pem \
    -w /app/deploy/cockpit-adaptador/laboratorio "$NODE_IMG" node lab.mjs "$@"
}

echo "== Keycloak ($KC_IMG)";
sha256sum "$AQUI/lab.mjs" "$AQUI/kc.mjs" "$AQUI/executar-alternativas.sh" > "$LAB/saida/codigo-inicial.sha256"
docker image inspect "$KC_IMG" --format '{{json .RepoDigests}}' > "$LAB/saida/digests.json"
 docker image inspect "$KC_IMG" --format '{{.Id}}' > "$LAB/saida/imagem-keycloak.txt"
subir_kc
echo "== preparar (realm, fluxo dedicado, usuários, TOTP real)"; lab preparar
echo "== verificar: antes do backup"; lab "${MODO_LAB:-alternativas}" antes 2> "$LAB/saida/log-antes.txt" || ANTES=$?; cat "$LAB/saida/log-antes.txt"
docker logs "$KC" > "$LAB/saida/kc-antes.log" 2>&1 || true
lab varrer antes 2>&1 | tail -1 || VARR_ANTES=1

echo "== backup do banco do Keycloak, destruição e restauração em volume novo"
docker stop "$KC" >/dev/null
docker run --rm --user 0 -v "$VOL":/d:ro -v "$LAB/backup":/b "$NODE_IMG" tar czf /b/kc.tgz -C /d .
docker rm "$KC" >/dev/null; docker volume rm "$VOL" >/dev/null; docker volume create "$VOL" >/dev/null
docker run --rm --user 0 -v "$VOL":/d -v "$LAB/backup":/b:ro "$NODE_IMG" sh -c 'tar xzf /b/kc.tgz -C /d && chown -R 1000:1000 /d'
subir_kc
echo "== verificar: depois da restauração"; lab "${MODO_LAB:-alternativas}" depois 2> "$LAB/saida/log-depois.txt" || DEPOIS=$?; cat "$LAB/saida/log-depois.txt"
docker logs "$KC" > "$LAB/saida/kc-depois.log" 2>&1 || true
lab varrer depois 2>&1 | tail -1 || VARR_DEPOIS=1

sha256sum "$AQUI/lab.mjs" "$AQUI/kc.mjs" "$AQUI/executar-alternativas.sh" > "$LAB/saida/codigo-final.sha256"
echo "Resultados em $LAB/saida; nenhum relatório histórico foi sobrescrito"
exit $(( ${ANTES:-0} + ${DEPOIS:-0} + ${VARR_ANTES:-0} + ${VARR_DEPOIS:-0} ))
