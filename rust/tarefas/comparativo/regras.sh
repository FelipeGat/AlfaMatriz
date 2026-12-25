#!/bin/bash
# A mesma ação no PHP e no Rust, cada um no seu banco; depois de cada uma, os dois bancos
# têm de estar iguais, linha por linha. O login é o do AlfaMatriz, com o cookie de verdade.
#   testar-local --mysql alfa-teste/php:8.2 'bash rust/tarefas/comparativo/regras.sh'
# Precisa do programa em Rust já compilado (target/debug, que o `cargo test` deixa pronto).
set -euo pipefail
cd "$(dirname "$0")/../../.."
AQUI=$PWD/rust/tarefas
LOG=/var/log/regras; mkdir -p "$LOG"
falhou() { echo "falhou: $1"; tail -30 "$LOG/$1"; exit 1; }
# O AlfaMonitor de mentira: o que o de verdade respondia, gravado. Os dois leem dele.
cat > "$LOG/monitor.php" <<'P'
<?php $c = substr(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), strlen('/api/v1/')); $q = $_GET;
$a = match (true) { $c === 'acesso' => 'acesso-AlfaGym', $c === 'incidentes' => 'incidentes-'.$q['estado'], $c === 'relatorio' => 'relatorio-7d', default => strtr($c, ['clientes/' => 'cliente-', 'servidores/' => 'servidor-', ':' => '-']) };
$f = "/srv/app/tests/Fixtures/alfamonitor/$a.json"; header('Content-Type: application/json');
is_file($f) ? readfile($f) : http_response_code(404);
P
composer install -q --no-interaction --no-progress > "$LOG/composer" 2>&1 || falhou composer
mkdir -p /srv/app /srv/anexos-rust
tar -c --exclude=./node_modules --exclude=./.git --exclude=./rust . | tar -x -C /srv/app
cd /srv/app
cp .env.example .env
sed -i 's/^APP_ENV=.*/APP_ENV=staging/; s/^APP_DEBUG=.*/APP_DEBUG=true/; s#^APP_URL=.*#APP_URL=http://127.0.0.1:8001#' .env
printf 'ALFAMONITOR_URL=https://monitor.exemplo\nALFAMONITOR_API_URL=http://127.0.0.1:8003\nALFAMONITOR_API_TOKEN=segredo\n' >> .env
mkdir -p storage/framework/{cache/data,sessions,views} storage/logs bootstrap/cache storage/app/public public/build
# As telas do PHP pedem o manifesto do Vite, que aqui não interessa.
cat > "$LOG/manifesto.php" <<'P'
<?php $m = []; foreach (['resources/css/app.css', 'resources/js/app.js'] as $a) { $m[$a] = ['file' => 'x', 'src' => $a, 'isEntry' => true]; }
file_put_contents('public/build/manifest.json', json_encode($m));
P
[ -f public/build/manifest.json ] || php "$LOG/manifesto.php"
export ADMIN_EMAIL=ana@teste.local ADMIN_PASSWORD; ADMIN_PASSWORD=$(head -c 12 /dev/urandom | od -An -tx1 | tr -d ' \n')
php -r '(new PDO("mysql:host=".getenv("DB_HOST").";port=".getenv("DB_PORT"), getenv("DB_USERNAME"), getenv("DB_PASSWORD")))->exec("CREATE DATABASE rust CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");'
php artisan key:generate --force -q; php artisan package:discover -q
( php artisan migrate --force && php artisan db:seed --force ) > "$LOG/php" 2>&1 || falhou php
# O segundo banco copia a estrutura do primeiro, com as mesmas chaves: migrar de novo levaria o dobro.
cat > "$LOG/copia.php" <<'P'
<?php $p = new PDO('mysql:host='.getenv('DB_HOST').';port='.getenv('DB_PORT'), getenv('DB_USERNAME'), getenv('DB_PASSWORD'));
$p->exec('USE rust'); $p->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($p->query("SHOW FULL TABLES FROM teste WHERE Table_type='BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN) as $t) {
    $p->exec($p->query("SHOW CREATE TABLE teste.`$t`")->fetch(PDO::FETCH_NUM)[1]);
}
P
php "$LOG/copia.php" > "$LOG/rust" 2>&1 || falhou rust
echo "bancos prontos em ${SECONDS}s"
( cd public && PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8001 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php ) > "$LOG/servidor-php" 2>&1 &
( PHP_CLI_SERVER_WORKERS=2 php -S 127.0.0.1:8003 "$LOG/monitor.php" ) > "$LOG/servidor-monitor" 2>&1 &
APP_KEY=$(sed -n 's/^APP_KEY=//p' .env)
( cd /srv; env APP_KEY="$APP_KEY" APP_NAME=AlfaMatriz APP_URL=http://127.0.0.1:8001 SESSION_LIFETIME=40 DB_DATABASE=rust \
  FILESYSTEM_PUBLIC_ROOT=/srv/anexos-rust ALFAMONITOR_URL=https://monitor.exemplo ALFAMONITOR_API_URL=http://127.0.0.1:8003 ALFAMONITOR_API_TOKEN=segredo QUADRO_PORTA=8140 "$AQUI/target/debug/tarefas" ) > "$LOG/servidor-rust" 2>&1 &
sleep 2
php "$AQUI/comparativo/regras.php" || { echo "--- rust"; tail -20 "$LOG/servidor-rust"; exit 1; }
