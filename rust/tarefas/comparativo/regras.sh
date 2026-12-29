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
# Os sistemas da Alfa de mentira, pelo contrato /api/matriz/v1. O nome do cliente e o plano escolhem a resposta,
# e cada pedido fica anotado: o que o PHP mandou e o que o Rust mandou têm de ser iguais.
cat > "$LOG/contrato.php" <<'P'
<?php $c = substr(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), strlen('/api/matriz/v1')); $d = json_decode(file_get_contents('php://input'), true) ?: [];
header('Content-Type: application/json');
$chave = $_SERVER['HTTP_X_MATRIZ_KEY'] ?? '';
file_put_contents('/var/log/regras/contrato.txt', json_encode([str_contains($_SERVER['HTTP_USER_AGENT'] ?? '', 'Guzzle') ? 'php' : 'rust', $_SERVER['REQUEST_METHOD'], $c, $chave, $d])."\n", FILE_APPEND | LOCK_EX);
$fim = function (int $s, array $r) { http_response_code($s); exit(json_encode($r)); };
$certo = fn (array $dados) => $fim(200, ['contrato' => '1.0', 'dados' => $dados]);
if ($chave !== 'chave-de-teste') { $fim(401, ['erro' => ['mensagem' => 'Chave inválida.']]); }
$nome = $d['nome'] ?? $d['nome_revenda'] ?? '';
if (str_contains($nome, 'Recusado')) { $fim(409, ['erro' => ['mensagem' => 'Este CNPJ já tem cadastro.']]); }
if (str_contains($nome, 'Quebrado')) { http_response_code(500); exit('<h1>erro</h1>'); }
if (str_contains($nome, 'Torto')) { $fim(200, ['contrato' => '9.9', 'dados' => ['id_externo' => 'x']]); }
if ($c === '/clientes') { $certo(['id_externo' => 'cli-'.md5($nome), 'status' => 'pendente']); }
if ($c === '/revendas') { $certo(['id_externo' => crc32($nome), 'nome' => $nome]); }
$anual = ($d['tipo'] ?? '') === 'anual';
if ($c === '/licencas') { $certo(['id_externo' => 'lic 1/'.substr($d['cliente_id_externo'], 0, 8), 'status' => 'ativo', 'plano' => $d['tipo'], 'inicio_em' => '2026-01-10', 'fim_em' => $anual ? '2099-01-09' : '2099-02-09']); }
// Renovar por ano espera a vez da que está em vigor; por mês vale já.
if (str_ends_with($c, '/renovar')) { $certo(['id_externo' => 'nova', 'status' => 'ativo', 'plano' => $d['tipo'], 'inicio_em' => $anual ? '2099-03-01' : '2026-02-01', 'fim_em' => $anual ? '2100-02-28' : '2099-04-30']); }
if (str_ends_with($c, '/desbloquear')) { $certo(['status' => 'ativo']); }
if (str_ends_with($c, '/bloquear')) { $certo(['status' => 'bloqueado']); }
$fim(404, []);
P
# O Mercado Pago de mentira: nenhum boleto sai daqui. Quem está em pagamentos.json responde o que o teste escolheu.
cat > "$LOG/mercadopago.php" <<'P'
<?php $c = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH); $d = json_decode(file_get_contents('php://input'), true);
header('Content-Type: application/json');
file_put_contents('/var/log/regras/mp.txt', json_encode([str_contains($_SERVER['HTTP_USER_AGENT'] ?? '', 'Guzzle') ? 'php' : 'rust', [$_SERVER['REQUEST_METHOD'], $c, $_SERVER['HTTP_AUTHORIZATION'] ?? '', $_SERVER['HTTP_X_IDEMPOTENCY_KEY'] ?? '', $d]])."\n", FILE_APPEND | LOCK_EX);
if ($_SERVER['REQUEST_METHOD'] === 'GET') { $id = basename($c); $p = json_decode(@file_get_contents('/var/log/regras/pagamentos.json') ?: '[]', true); exit(json_encode($p[$id] ?? ['id' => (int) $id, 'status' => 'pending', 'status_detail' => 'pending_waiting_payment'])); }
if ($d['transaction_amount'] == 66.66) { http_response_code(400); exit('{"message":"bad","cause":[{"description":"<b>CEP</b> não encontrado"}]}'); }
$id = 70000 + (int) preg_replace('/\D/', '', $d['external_reference']);
http_response_code(201); echo json_encode(['id' => $id, 'status' => 'pending', 'status_detail' => 'pending_waiting_payment', 'date_of_expiration' => $d['date_of_expiration'], 'barcode' => ['content' => '237'.$id], 'transaction_details' => ['external_resource_url' => "https://exemplo.invalid/$id", 'digitable_line' => "23790.$id"]]);
P
composer install -q --no-interaction --no-progress > "$LOG/composer" 2>&1 || falhou composer
mkdir -p /srv/app /srv/anexos-rust
tar -c --exclude=./node_modules --exclude=./.git --exclude=./rust . | tar -x -C /srv/app
cd /srv/app
cp .env.example .env
sed -i 's/^APP_ENV=.*/APP_ENV=staging/; s/^APP_DEBUG=.*/APP_DEBUG=true/; s#^APP_URL=.*#APP_URL=http://127.0.0.1:8001#' .env
printf 'ALFAMONITOR_URL=https://monitor.exemplo\nALFAMONITOR_API_URL=http://127.0.0.1:8003\nALFAMONITOR_API_TOKEN=segredo\nMERCADOPAGO_ACCESS_TOKEN=segredo\n' >> .env
grep -q 'https://api.mercadopago.com' app/Services/MercadoPago/MercadoPago.php || falhou mercadopago
sed -i 's#https://api.mercadopago.com#http://127.0.0.1:8005#' app/Services/MercadoPago/MercadoPago.php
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
( PHP_CLI_SERVER_WORKERS=2 php -S 127.0.0.1:8004 "$LOG/contrato.php" ) > "$LOG/servidor-contrato" 2>&1 &
( PHP_CLI_SERVER_WORKERS=2 php -S 127.0.0.1:8005 "$LOG/mercadopago.php" ) > "$LOG/servidor-mercadopago" 2>&1 &
APP_KEY=$(sed -n 's/^APP_KEY=//p' .env)
( cd /srv; env APP_KEY="$APP_KEY" APP_NAME=AlfaMatriz APP_URL=http://127.0.0.1:8001 SESSION_LIFETIME=40 DB_DATABASE=rust \
  FILESYSTEM_PUBLIC_ROOT=/srv/anexos-rust ALFAMONITOR_URL=https://monitor.exemplo ALFAMONITOR_API_URL=http://127.0.0.1:8003 ALFAMONITOR_API_TOKEN=segredo MERCADOPAGO_ACCESS_TOKEN=segredo MERCADOPAGO_URL=http://127.0.0.1:8005 QUADRO_PORTA=8140 "$AQUI/target/debug/tarefas" ) > "$LOG/servidor-rust" 2>&1 &
sleep 2
APP_KEY="$APP_KEY" php "$AQUI/comparativo/regras.php" || { echo "--- rust"; tail -20 "$LOG/servidor-rust"; exit 1; }
