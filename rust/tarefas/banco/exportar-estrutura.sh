#!/bin/sh
# Gera a estrutura do banco (sem dado nenhum) a partir das migrações do Laravel.
#
# As migrações continuam sendo a única definição das tabelas: o Rust testa contra o
# que elas criam, e não contra uma cópia escrita à mão. Rode de novo quando uma
# migração mexer nas tabelas de tarefas:
#   testar-local --mysql alfa-teste/php:8.2 'sh rust/tarefas/banco/exportar-estrutura.sh'
# e copie a saída (o caminho aparece no fim) para rust/tarefas/banco/estrutura.sql.
set -e
cd "$(dirname "$0")/../../.."
composer install -q --no-interaction --no-progress
[ -f .env ] || cp .env.example .env
php artisan key:generate --force -q
php artisan migrate --force -q
php -r '
$p = new PDO("mysql:host=".getenv("DB_HOST").";port=".getenv("DB_PORT").";dbname=".getenv("DB_DATABASE"), getenv("DB_USERNAME"), getenv("DB_PASSWORD"));
$t = ["revendas","users","sistemas","precos_atacado","tarefas","tarefa_eventos","tarefa_comentarios","tarefa_itens","tarefa_anexos","tarefa_relatorios_teste","tarefa_entregas",
  "tarefa_referencias_git","notificacoes","auditorias","sessions","perfis","permissoes","perfil_user","perfil_permissao",
  "chat_leituras","chat_participantes","compromissos","compromisso_participantes","suporte_atendimentos","documento_pastas","documento_pasta_acessos","clientes","cliente_emails","cliente_telefones","cliente_sistema","modulos","cliente_modulo","origens_externas","contas_financeiras","cobrancas","cobranca_anexos","movimentacoes_financeiras","centros_custo","categorias","subcategorias","contas","fornecedores","contas_fixas_pagar","contas_pagar","conta_pagar_anexos","cliente_contratos","faturamento_snapshot","leads","lead_comentarios","lead_anexos","monitor_alertas","monitor_eventos",
  "vigia_erros","vigia_erros_horas","vigia_ignorados","atualizacoes","atualizacao_tarefa","secretario_reunioes","secretario_reuniao_participantes"];
$s = "-- Gerado por exportar-estrutura.sh a partir das migrações. Não edite.\nSET FOREIGN_KEY_CHECKS=0;\n";
foreach ($t as $n) { $s .= $p->query("SHOW CREATE TABLE `$n`")->fetch(PDO::FETCH_NUM)[1].";\n"; }
file_put_contents("rust/tarefas/banco/estrutura.sql", preg_replace("/ AUTO_INCREMENT=\d+/", "", $s)."SET FOREIGN_KEY_CHECKS=1;\n");
'
echo "pronto: $(wc -l < rust/tarefas/banco/estrutura.sql) linhas em rust/tarefas/banco/estrutura.sql"
