<?php

// Ver regras.sh. Cada passo roda nos dois; diferença de resposta ou de banco é falha.
date_default_timezone_set('America/Sao_Paulo');
const PHP_ = 'http://127.0.0.1:8001';
const RUST = 'http://127.0.0.1:8140';
$db = new PDO('mysql:host='.getenv('DB_HOST').';port='.getenv('DB_PORT').';charset=utf8mb4', getenv('DB_USERNAME'), getenv('DB_PASSWORD'));
$db->exec("SET FOREIGN_KEY_CHECKS=0, sql_mode='NO_AUTO_VALUE_ON_ZERO'");
const COMPARA = ['tarefas', 'tarefa_eventos', 'tarefa_comentarios', 'tarefa_itens', 'tarefa_anexos', 'tarefa_relatorios_teste',
    'tarefa_entregas', 'notificacoes', 'auditorias', 'chat_leituras', 'chat_participantes', 'compromissos', 'compromisso_participantes',
    'vigia_erros', 'vigia_ignorados', 'leads', 'lead_comentarios', 'lead_anexos', 'clientes', 'cliente_emails', 'cliente_telefones', 'cliente_sistema',
    'revendas', 'origens_externas', 'sistemas', 'precos_atacado', 'cobrancas', 'faturamento_snapshot',
    'contas_financeiras', 'movimentacoes_financeiras', 'contas_pagar', 'contas_fixas_pagar'];
const COPIA = [...COMPARA, 'users', 'perfis', 'permissoes', 'perfil_user', 'perfil_permissao', 'tarefa_referencias_git',
    'suporte_atendimentos', 'cliente_contratos', 'modulos', 'cliente_modulo', 'monitor_alertas', 'monitor_eventos', 'documento_pastas', 'documento_pasta_acessos', 'sessions',
    'vigia_erros_horas', 'atualizacoes', 'atualizacao_tarefa', 'fornecedores', 'categorias', 'subcategorias', 'contas', 'centros_custo'];

function copiar(array $tabelas): void
{
    global $db, $desalinhado;
    $desalinhado = true;
    foreach ($tabelas as $t) {
        $db->exec("DELETE FROM rust.$t");
        $db->exec("INSERT INTO rust.$t SELECT * FROM teste.$t");
    }
}
/** Os números novos nascem iguais nos dois, mesmo depois de uma ação desfeita. */
function alinhar(): void
{
    global $db, $desalinhado;
    // São dezenas de ALTER: só depois do que pode ter gasto um número. As leituras da conversa gastam sempre.
    $quais = $desalinhado ? COMPARA : ['chat_leituras'];
    $desalinhado = false;
    foreach ($quais as $t) {
        foreach (['teste', 'rust'] as $b) {
            $db->exec("ALTER TABLE $b.$t AUTO_INCREMENT = 1");
        }
    }
}
function por(string $t, array $l): int
{
    global $db;
    $db->prepare("INSERT INTO teste.$t (".implode(',', array_keys($l)).') VALUES ('.implode(',', array_fill(0, count($l), '?')).')')->execute(array_values($l));

    return (int) $db->lastInsertId();
}
function um(string $sql)
{
    global $db;

    return $db->query($sql)->fetchColumn();
}

$lerSessao = null;
function normal($v, string $campo = '')
{
    if (is_array($v)) {
        // Campo ausente e campo nulo dizem o mesmo na auditoria.
        $v = array_filter($v, fn ($x) => ! (is_array($x) && array_key_exists('de', $x) && (($x['de'] === null && ($x['para'] ?? null) === null) || (normal($x['de']) === 'AGORA' && normal($x['para'] ?? null) === 'AGORA'))));
        ksort($v);

        return array_map(fn ($x) => normal($x), $v);
    }
    if (is_bool($v)) {
        return $v ? '1' : '0';
    }
    if ($v === null) {
        return null;
    }
    $v = (string) $v;
    // Agora é agora: segundos de diferença entre os dois não contam.
    if (preg_match('/^\d{4}-\d\d-\d\d[ T]\d\d:\d\d:\d\d/', $v) && abs(strtotime($v) - time()) < 300) {
        return 'AGORA';
    }

    // O nome sorteado de cada arquivo gravado.
    return preg_replace(['/[0-9a-f]{13,}_\d{10}/', '/\b[A-Za-z0-9]{40}(?=\.\w+$)/'], 'NOME', $v);
}
function abrir(string $fechado): string
{
    $p = json_decode(base64_decode($fechado), true);
    $k = base64_decode(substr(getenv('APP_KEY'), 7));

    return hash_equals(hash_hmac('sha256', $p['iv'].$p['value'], $k), $p['mac']) ? openssl_decrypt($p['value'], 'aes-256-cbc', $k, 0, base64_decode($p['iv'])) : 'não abre';
}
/** Dentro da cobrança, o PHP escreve os clientes na ordem do cadastro; aqui, por nome. */
function porNome(?array $itens): ?array
{
    foreach (array_keys($itens ?? []) as $k) {
        sort($itens[$k]['clientes']);
    }

    return $itens;
}
function linhas(string $banco): array
{
    global $db, $soEstas;
    $tudo = [];
    foreach ($soEstas ?? COMPARA as $t) {
        foreach ($db->query("SELECT * FROM $banco.$t ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $l) {
            foreach ($l as $c => $v) {
                // O PHP guarda a chave, cifrada, na auditoria. Aqui só fica que ela mudou.
                if ($t === 'auditorias' && $c === 'alteracoes') {
                    $v = preg_replace('/"eyJpdiI6[^"]+"/', '"(oculto)"', $v ?? 'null');
                }
                $j = in_array("$t.$c", ['auditorias.alteracoes', 'cobrancas.detalhamento', 'faturamento_snapshot.detalhe_modulos'], true) ? json_decode($v ?? 'null', true) : $v;
                if (isset($j['detalhamento']['para']) && is_string($j['detalhamento']['para'])) {
                    $j['detalhamento']['para'] = porNome(json_decode($j['detalhamento']['para'], true));
                    // O histórico de lá escreve 449.5; o daqui, 449.50.
                    $j['valor']['para'] = (float) $j['valor']['para'];
                }
                // De qual receita veio a entrada: o PHP pede para gravar e o modelo dele joga fora.
                if ($t === 'movimentacoes_financeiras' && str_starts_with($c, 'origem_')) {
                    unset($l[$c]);

                    continue;
                }
                if (is_array($j) && ($l['auditavel_type'] ?? '') === 'App\\Models\\MovimentacaoFinanceira') {
                    unset($j['origem_type'], $j['origem_id']);
                }
                // O histórico de lá escreve 10.1 e 0; o daqui, 10.10 e 0.00. O dinheiro é o mesmo.
                if (is_array($j) && in_array($l['auditavel_type'] ?? '', ['App\\Models\\Cobranca', 'App\\Models\\MovimentacaoFinanceira', 'App\\Models\\ContaPagar', 'App\\Models\\ContaFixaPagar', 'App\\Models\\PrecoAtacado'], true)) {
                    foreach (['valor', 'valor_pago', 'saldo_resultante', 'preco_base', 'valor_excedente_unidade'] as $x) {
                        foreach (['de', 'para'] as $lado) {
                            if (isset($j[$x][$lado])) {
                                $j[$x][$lado] = number_format((float) $j[$x][$lado], 2, '.', '');
                            }
                        }
                    }
                }
                if ("$t.$c" === 'cobrancas.detalhamento') {
                    $j = porNome($j);
                }
                if ($t === 'sistemas' && $c === 'token') {
                    // Cada gravação da chave sai diferente: vale o que ela abre.
                    $l[$c] = $v === null ? null : abrir($v);

                    continue;
                }
                $l[$c] = $c === 'duracao_segundos' && $v !== null ? intdiv((int) $v, 100) : normal($j, $c);
            }
            $tudo["$t#{$l['id']}"] = $l;
        }
    }

    return $tudo;
}
function linhasDe(string $tabela): array
{
    global $db;

    return $db->query("SELECT * FROM $tabela ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
}
function diferencas(array $a, array $b): array
{
    $d = [];
    foreach ($a + $b as $k => $_) {
        if (! isset($a[$k])) {
            $d[] = "$k só no Rust: ".json_encode($b[$k], JSON_UNESCAPED_UNICODE);
        } elseif (! isset($b[$k])) {
            $d[] = "$k só no PHP: ".json_encode($a[$k], JSON_UNESCAPED_UNICODE);
        } else {
            foreach ($a[$k] as $c => $v) {
                if ($v !== $b[$k][$c]) {
                    $d[] = "$k.$c  PHP=".json_encode($v, JSON_UNESCAPED_UNICODE).'  RUST='.json_encode($b[$k][$c], JSON_UNESCAPED_UNICODE);
                }
            }
        }
    }

    return $d;
}

function pedir(string $metodo, string $url, array $cab, $corpo = null): array
{
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_HTTPHEADER => $cab, CURLOPT_USERAGENT => 'Conferencia/1.0', CURLOPT_TIMEOUT => 30]);
    if ($corpo !== null) {
        curl_setopt($c, CURLOPT_POSTFIELDS, $corpo);
    }
    $r = curl_exec($c);
    $n = curl_getinfo($c, CURLINFO_HEADER_SIZE);

    return [curl_getinfo($c, CURLINFO_RESPONSE_CODE), substr($r, $n), substr($r, 0, $n)];
}
/** Entra pela tela de login do PHP e fica com o cookie que ela deu. */
function entrar(string $email, string $senha): array
{
    $pote = [];
    $guarda = function (string $cab) use (&$pote) {
        preg_match_all('/^set-cookie: ([^=]+)=([^;]*)/mi', $cab, $m, PREG_SET_ORDER);
        foreach ($m as $x) {
            $pote[$x[1]] = $x[2];
        }
    };
    $cookie = function () use (&$pote) {
        return 'Cookie: '.implode('; ', array_map(fn ($k, $v) => "$k=$v", array_keys($pote), $pote));
    };
    [, $html, $cab] = pedir('GET', PHP_.'/login', []);
    $guarda($cab);
    preg_match('/name="_token" value="([^"]+)"/', $html, $m);
    [$s, , $cab] = pedir('POST', PHP_.'/login', [$cookie()], http_build_query(['_token' => $m[1], 'email' => $email, 'password' => $senha]));
    $guarda($cab);
    [$s2, $html] = pedir('GET', PHP_.'/tarefas', [$cookie()]);
    if ($s !== 302 || ! preg_match('/name="csrf-token" content="([^"]+)"/', $html, $m)) {
        exit("login de $email não entrou ($s, $s2)\n".substr(strip_tags($html), 0, 600)."\n");
    }

    return ['cookie' => $cookie(), 'token' => $m[1]];
}

// ---- o cenário ------------------------------------------------------------------------------
$senha = bin2hex(random_bytes(8));
$ana = (int) um("SELECT id FROM teste.users WHERE email='ana@teste.local'");
$db->exec("UPDATE teste.users SET name='Ana', primeiro_acesso=0 WHERE id=$ana");
$membro = (int) um("SELECT id FROM teste.perfis WHERE slug='membro'");
$gente = ['ana' => $ana];
foreach (['bia' => 1, 'caio' => 1, 'davi' => 0] as $n => $ativo) {
    $gente[$n] = por('users', ['name' => ucfirst($n), 'email' => "$n@teste.local", 'password' => password_hash($senha, PASSWORD_BCRYPT), 'ativo' => $ativo, 'primeiro_acesso' => 0]);
    por('perfil_user', ['user_id' => $gente[$n], 'perfil_id' => $membro]);
}
// Um perfil que edita e não inclui: o PHP exige incluir para qualquer mensagem.
$tarefas = (int) um("SELECT id FROM teste.permissoes WHERE recurso='tarefas'");
$editor = por('perfis', ['nome' => 'Editor', 'slug' => 'editor']);
por('perfil_permissao', ['perfil_id' => $editor, 'permissao_id' => $tarefas, 'ler' => 1, 'incluir' => 0, 'editar' => 1, 'excluir' => 0]);
$gente['edu'] = por('users', ['name' => 'Edu', 'email' => 'edu@teste.local', 'password' => password_hash($senha, PASSWORD_BCRYPT), 'ativo' => 1, 'primeiro_acesso' => 0]);
por('perfil_user', ['user_id' => $gente['edu'], 'perfil_id' => $editor]);
// Para o menu: alguém que lê tudo e tem pasta de documentos, alguém só com o painel, e o telão.
$perfil = function (string $n, array $recursos, array $extra = []) use (&$gente, $senha, $db) {
    $p = por('perfis', ['nome' => $n, 'slug' => $n] + $extra);
    foreach ($db->query('SELECT id, recurso FROM teste.permissoes')->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $r) {
        if (! $recursos || in_array($r, $recursos, true)) {
            por('perfil_permissao', ['perfil_id' => $p, 'permissao_id' => $id, 'ler' => 1, 'incluir' => 0, 'editar' => 0, 'excluir' => 0]);
        }
    }
    $gente[$n] = por('users', ['name' => ucfirst($n), 'email' => "$n@teste.local", 'password' => password_hash($senha, PASSWORD_BCRYPT), 'ativo' => 1, 'primeiro_acesso' => 0]);
    por('perfil_user', ['user_id' => $gente[$n], 'perfil_id' => $p]);
};
$perfil('tudo', []);
$perfil('gestor', ['tarefas', 'dashboard', 'monitor']);
$perfil('telao', ['tarefas'], ['nao_expira_por_ociosidade' => 1]);
// Quem vende: mexe em tudo dos próprios leads, e não tem o painel financeiro.
$perfil('vendas', ['tarefas', 'leads', 'dashboard_comercial']);
$db->exec("UPDATE teste.perfil_permissao pp JOIN teste.perfis f ON f.id=pp.perfil_id JOIN teste.permissoes p ON p.id=pp.permissao_id SET incluir=1, editar=1, excluir=1 WHERE f.slug='vendas' AND p.recurso='leads'");
// Quem cuida das licenças sem mexer no cadastro.
$perfil('licencas', ['tarefas', 'clientes', 'revendas', 'licencas']);
$db->exec("UPDATE teste.perfil_permissao pp JOIN teste.perfis f ON f.id=pp.perfil_id JOIN teste.permissoes p ON p.id=pp.permissao_id SET incluir=1, editar=1 WHERE f.slug='licencas' AND p.recurso='licencas'");
$revenda = por('revendas', ['nome' => 'Revenda Sul', 'ativo' => 1]);
por('revendas', ['nome' => 'Revenda parada', 'ativo' => 0]);
$pasta = por('documento_pastas', ['user_id' => $ana, 'nome' => 'Contratos']);
por('documento_pasta_acessos', ['pasta_id' => $pasta, 'user_id' => $gente['tudo']]);
$db->exec('DELETE FROM teste.auditorias');
['bia' => $bia, 'caio' => $caio, 'davi' => $davi] = $gente;
$sis = (int) um('SELECT MIN(id) FROM teste.sistemas');
$compromisso = por('compromissos', ['titulo' => 'Reunião', 'descricao' => 'combinar', 'data' => '2027-01-05', 'hora' => '10:00', 'data_fim' => '2027-01-05', 'hora_fim' => '11:00', 'criado_por_id' => $ana]);

$login = ['ana' => entrar('ana@teste.local', getenv('ADMIN_PASSWORD')), 'bia' => entrar('bia@teste.local', $senha), 'caio' => entrar('caio@teste.local', $senha), 'edu' => entrar('edu@teste.local', $senha)];
foreach (['tudo', 'gestor', 'telao', 'vendas', 'licencas'] as $n) {
    $login[$n] = entrar("$n@teste.local", $senha);
}
$db->exec('DELETE FROM teste.auditorias');
copiar(COPIA);
$falhas = $passos = 0;
foreach ($login as $n => $l) {
    [$s, $corpo] = pedir('GET', RUST.'/api/quadro', [$l['cookie']]);
    $q = json_decode($corpo, true);
    $ok = $s === 200 && $q['eu']['id'] === $gente[$n] && $q['token'] === $l['token'] && $q['eu']['triar'] === ($n === 'ana');
    echo $ok ? "ok    login de $n vale no Rust\n" : 'FALHA login de '.$n.": $s ".substr($corpo, 0, 200)."\n";
    $falhas += ! $ok;
}

// ---- o menu ---------------------------------------------------------------------------------
function confere(string $nome, $php, $rust): void
{
    global $falhas;
    $ok = $php === $rust;
    $falhas += ! $ok;
    // De uma lista comprida, só as linhas que não batem.
    if (! $ok && is_array($php) && is_array($rust) && array_is_list($php) && count($php) === count($rust)) {
        $mudou = array_filter(array_keys($php), fn ($i) => $php[$i] !== $rust[$i]);
        [$php, $rust] = [array_intersect_key($php, array_flip($mudou)), array_intersect_key($rust, array_flip($mudou))];
    }
    echo ($ok ? 'ok    ' : 'FALHA ').$nome.($ok ? '' : "\n        PHP=".json_encode($php, JSON_UNESCAPED_UNICODE)."\n        RUST=".json_encode($rust, JSON_UNESCAPED_UNICODE))."\n";
}
function achar(string $html, string $xpath): array
{
    $d = new DOMDocument;
    @$d->loadHTML('<?xml encoding="utf-8">'.$html);

    return iterator_to_array((new DOMXPath($d))->query($xpath));
}
$caminho = fn (?string $u) => str_replace(PHP_, '', $u ?? '');
$limpo = fn ($n) => trim(preg_replace('/\s+/u', ' ', $n->textContent));
$desenhos = (function () {
    preg_match_all("/^\s+'([a-z0-9-]+)' => '([^']+)'/m", file_get_contents('/srv/app/resources/views/components/nav-icon.blade.php'), $m);

    return array_combine($m[1], $m[2]);
})();
$porta = fn ($a) => [$limpo($a), $caminho($a->getAttribute('href')), $a->getElementsByTagName('path')[0]->getAttribute('d')];
// O que mora aqui, no PHP é a página dele; a aba do celular abre a Agenda na lista.
$daqui = fn (array $i, string $visao = '') => [$i['rotulo'], $i['caminho'] ?? match ($i['tela'] ?? '') { 'agenda' => "/agenda$visao", 'caixa' => '/contas-financeiras', 'cobranca-revendas' => '/financeiro/cobranca-revendas', 'monitor' => '/monitor', 'manutencao' => '/manutencao', 'funil' => '/leads', 'revendas' => '/revendas', 'produtos' => '/produtos', 'faturamento' => '/faturamento', 'receitas' => '/cobrancas', 'despesas' => '/contas-pagar', 'projetos' => '/vixcard/projetos', default => '/tarefas' }, $desenhos[$i['icone']]];
foreach ($login as $n => $l) {
    $html = pedir('GET', PHP_.'/tarefas', [$l['cookie']])[1];
    $menu = json_decode(pedir('GET', RUST.'/api/quadro', [$l['cookie']])[1], true)['menu'];
    $php = [];
    foreach (achar($html, '//nav[@id="menu-principal"]/button') as $i => $g) {
        $php[$limpo($g)] = array_map($porta, achar($html, "//div[@id='menu-grupo-$i']/a"));
    }
    confere("menu de $n (".array_sum(array_map('count', $php)).' portas)', $php, array_combine(array_column($menu['grupos'], 'nome'), array_map(fn ($g) => array_map(fn ($i) => $daqui($i), $g['itens']), $menu['grupos'])));
    confere("abas do celular de $n", array_map($porta, achar($html, '//nav[@aria-label="Abas"]/a')), array_map(fn ($i) => $daqui($i, '?visao=lista'), $menu['abas']));
    confere("início, conta e rodapé do sino de $n", [
        $caminho(achar($html, '//aside//a')[0]->getAttribute('href')),
        $caminho(achar($html, '//a[@role="menuitem"]')[0]->getAttribute('href')),
        ($r = achar($html, '//div[@id="sino-lista"]/following-sibling::footer//a')) ? [explode(' · ', $limpo($r[0]))[0], $caminho($r[0]->getAttribute('href'))] : null,
        str_contains($html, 'window.__sino'),
    ], [$menu['inicio'] ?? '/tarefas', $menu['conta'], $menu['rodape'] ? [$menu['rodape']['rotulo'], $menu['rodape']['caminho']] : null, $menu['sino']]);
}

// ---- os passos ------------------------------------------------------------------------------
function passo(string $nome, string $quem, array $php, array $rust): void
{
    global $login, $falhas, $passos, $desalinhado, $lerSessao;
    $passos++;
    alinhar();
    $cab = [$login[$quem]['cookie'], 'X-CSRF-TOKEN: '.$login[$quem]['token'], 'Accept: application/json', 'X-Requested-With: XMLHttpRequest'];
    $enviar = function (string $base, array $p, bool $multi) use ($cab) {
        [$metodo, $url, $dados, $arquivos] = $p + [3 => []];
        if ($multi) {
            $corpo = $base === RUST ? ['dados' => json_encode((object) $dados)] : [];
            if ($base === PHP_) {
                foreach ($dados as $k => $v) {
                    foreach (is_array($v) ? $v : [null => $v] as $i => $x) {
                        $corpo[is_array($v) ? "{$k}[$i]" : $k] = $x === null ? '' : (is_bool($x) ? (int) $x : $x);
                    }
                }
            }
            foreach ($arquivos as $i => [$caminho, $como]) {
                $corpo[$base === RUST ? "anexos\0$i" : "anexos[$i]"] = new CURLFile($caminho, 'application/octet-stream', $como);
            }
            if ($base === RUST) { // campo repetido o curl do PHP não sabe mandar
                $b = 'x'.bin2hex(random_bytes(8));
                $t = "--$b\r\nContent-Disposition: form-data; name=\"dados\"\r\n\r\n{$corpo['dados']}\r\n";
                foreach ($arquivos as [$caminho, $como]) {
                    $t .= "--$b\r\nContent-Disposition: form-data; name=\"anexos\"; filename=\"$como\"\r\nContent-Type: application/octet-stream\r\n\r\n".file_get_contents($caminho)."\r\n";
                }

                return pedir($metodo, $base.$url, [...$cab, "Content-Type: multipart/form-data; boundary=$b"], "$t--$b--\r\n");
            }

            return pedir($metodo, $base.$url, $cab, $corpo ?: ['_' => '']);
        }

        return pedir($metodo, $base.$url, [...$cab, 'Content-Type: application/json'], json_encode((object) $dados));
    };
    $multi = isset($rust[3]);
    [$sp, $cp] = $enviar(PHP_, $php, $multi && ($php[3] ?? null) !== null);
    [$sr, $cr] = $enviar(RUST, $rust, $multi);
    $jp = json_decode($cp, true) ?? [];
    $jr = json_decode($cr, true) ?? [];
    $erros = array_merge(...array_values($jp['errors'] ?? [[]]));
    $html = (string) ($jp['aviso'] ?? '');
    $recusaPhp = $sp >= 400 || str_contains($html, '--crit');
    // O PHP que recusa voltando à página deixa o motivo na sessão.
    if ($sp === 302 && $lerSessao) {
        [$recusaPhp, $html] = $lerSessao($quem);
        $jp['erro'] = $html;
    }
    $html = preg_match('~flex-1">(.*?)</span>~s', $html, $m) ? html_entity_decode(trim($m[1]), ENT_QUOTES) : '';
    $frasePhp = $erros[0] ?? $jp['erro'] ?? ($html !== '' ? $html : ($jp['message'] ?? ''));
    $fraseRust = $jr['erro'] ?? $jr['aviso'] ?? '';
    $d = diferencas(linhas('teste'), linhas('rust'));
    if ($recusaPhp !== ($sr >= 400) || $sp >= 500 || $sr >= 500) {
        $d[] = "resposta  PHP=$sp «{$frasePhp}»  RUST=$sr «{$fraseRust}»";
    }
    $jeito = $recusaPhp ? 'recusou' : 'gravou ';
    $desalinhado = $desalinhado || $recusaPhp || $sr >= 400 || $rust[0] === 'DELETE';
    if ($d) {
        $falhas++;
        echo "FALHA $jeito $nome\n        ".implode("\n        ", array_map(fn ($x) => mb_substr($x, 0, 700), array_slice($d, 0, 12)))."\n";
        copiar(COMPARA);
    } else {
        $nota = $frasePhp === $fraseRust ? ($recusaPhp ? "   «{$fraseRust}»" : '') : "   [frase: PHP «{$frasePhp}» | Rust «{$fraseRust}»]";
        echo "ok    $jeito $nome$nota\n";
    }
}
$ultima = fn () => (int) um('SELECT MAX(id) FROM teste.tarefas');
$ultimoEm = fn (string $t) => (int) um("SELECT MAX(id) FROM teste.$t");

const NOMES = ['sistema' => 'sistema_id', 'responsavel' => 'responsavel_id', 'mae' => 'tarefa_pai_id', 'compromisso' => 'compromisso_id', 'etapa' => 'status'];
$traduz = function (array $d) {
    $s = [];
    foreach ($d as $k => $v) {
        $s[NOMES[$k] ?? $k] = $v;
    }

    return $s;
};
$criar = function (string $nome, string $quem, array $d, array $arq = []) use ($traduz, $ultima) {
    $p = $traduz($d);
    if (! isset($d['mae'])) {
        $p += ['pedido_por' => ''];
    }
    passo("criar: $nome", $quem, ['POST', '/tarefas', $p, $arq], ['POST', '/api/tarefas', $d, $arq]);

    return $ultima();
};
$mover = function (string $nome, string $quem, int $id, string $para, array $d = [], array $arq = []) {
    $de = $d['de'] ?? um("SELECT status FROM teste.tarefas WHERE id=$id");
    $p = ['status' => $para, 'de_status' => $de];
    foreach (['interlocutor' => 'interlocutor_id', 'versao' => 'versao_producao', 'aprovado' => 'relatorio_aprovado', 'notas' => 'relatorio_notas'] as $r => $x) {
        if (isset($d[$r])) {
            $p[$x] = $d[$r];
        }
    }
    $p += array_diff_key($d, array_flip(['interlocutor', 'versao', 'aprovado', 'notas', 'de']));
    passo("mover: $nome", $quem, ['POST', "/tarefas/$id/mover", $p, $arq], ['POST', "/api/tarefas/$id/mover", ['para' => $para, 'de' => $de] + $d, $arq]);
};
$editar = fn (string $nome, string $quem, int $id, array $d) => passo("editar: $nome", $quem, ['PUT', "/tarefas/$id", ['no_lugar' => 1] + $traduz($d)], ['PUT', "/api/tarefas/$id", $d]);
$simples = fn (string $nome, string $quem, string $m, string $php, array $dp, string $rust, array $dr, ?string $la = null) => passo($nome, $quem, [$m, $php, $dp], [$la ?? $m, $rust, $dr]);
$mensagem = fn (string $nome, string $quem, int $id, string $corpo, ?int $para = null) => passo("conversa: $nome", $quem, ['POST', "/chat/$id", ['corpo' => $corpo, 'pergunta_para_id' => $para]], ['POST', "/api/conversas/$id", ['texto' => $corpo, 'para' => $para]]);
$testar = fn (string $nome, string $quem, int $id, bool $ok, ?string $notas = null) => passo("veredito: $nome", $quem, ['POST', "/tarefas/$id/testar", ['aprovado' => $ok, 'notas' => $notas]], ['POST', "/api/tarefas/$id/veredito", ['aprovado' => $ok, 'nota' => $notas]]);
$bloquear = fn (string $nome, string $quem, int $id, ?string $motivo = null) => passo("bloquear: $nome", $quem, ['POST', "/tarefas/$id/bloquear", ['motivo' => $motivo]], ['POST', "/api/tarefas/$id/bloquear", ['motivo' => $motivo]]);

// O que várias telas usam.
$idDe = fn (string $slug) => (int) um("SELECT id FROM teste.sistemas WHERE slug='$slug'");
[$gym, $control, $home, $jornada] = array_map($idDe, ['alfagym', 'alfacontrol', 'alfahome', 'alfajornada']);
$doCliente = ['clientes', 'cliente_sistema', 'cliente_emails', 'cliente_telefones'];
$lerDaSessao = function (string $quem) use ($db, &$gente) {
    $t = base64_decode($db->query("SELECT payload FROM teste.sessions WHERE user_id={$gente[$quem]} ORDER BY last_activity DESC LIMIT 1")->fetchColumn());
    if (preg_match('/s:4:"erro";s:\d+:"(.*?)";/su', $t, $m) || preg_match('/s:\d+:"(?:integracao|licenca)";a:1:\{i:0;s:\d+:"(.*?)";\}/su', $t, $m)) {
        return [true, $m[1]];
    }

    return [str_contains($t, 's:6:"errors"'), preg_match('/s:6:"status";s:\d+:"(.*?)";/su', $t, $m) ? $m[1] : ''];
};
$tier = fn (int $s, ?int $r, string $n, string $base, ?int $inc, ?string $exc, ?int $lim, int $ordem, string $de = '2026-01-01', ?string $ate = null) => por('precos_atacado', ['sistema_id' => $s, 'revenda_id' => $r, 'nome' => $n, 'preco_base' => $base, 'unidades_inclusas' => $inc, 'valor_excedente_unidade' => $exc, 'limite_unidades' => $lim, 'ordem' => $ordem, 'vigencia_inicio' => $de, 'vigencia_fim' => $ate]);
if (getenv('SO') === 'faturamento') {
    goto faturamento;
}
if (getenv('SO') === 'projetos') {
    goto projetos;
}
if (getenv('SO') === 'receitas') {
    goto receitas;
}
if (getenv('SO') === 'despesas') {
    goto despesas;
}
if (getenv('SO') === 'caixa') {
    goto caixa;
}
if (getenv('SO') === 'boletos') {
    goto boletos;
}

// Arquivos de verdade.
$i = imagecreatetruecolor(1600, 900);
imagefilledrectangle($i, 0, 0, 800, 900, imagecolorallocate($i, 200, 40, 40));
imagepng($i, '/srv/grande.png');
imagepng(imagescale($i, 40, 30), '/srv/pequena.png');
file_put_contents('/srv/nota.txt', "linha\n");
file_put_contents('/srv/falso.png', '<?php echo 1;');
file_put_contents('/srv/doc.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");

$base = ['titulo' => 'Corrigir o recibo', 'resumo' => 'Sai sem o desconto', 'tipo' => 'desenvolvimento', 'sistema' => $sis, 'pedido_por' => 'Cliente X', 'combinado' => 'nao'];
$a = $criar('com responsável vai para o backlog', 'ana', $base + ['responsavel' => $bia, 'prioridade' => 'alta', 'prazo' => '2027-02-01', 'itens' => ['um', ' dois ', '']]);
$criar('clique dobrado', 'ana', $base + ['responsavel' => $bia, 'prioridade' => 'alta', 'prazo' => '2027-02-01', 'itens' => ['um']]);
$b = $criar('membro não escolhe prioridade nem responsável', 'bia', ['titulo' => 'Pedido da Bia', 'prioridade' => 'critica', 'responsavel' => $bia, 'prazo' => '2027-01-20'] + $base);
$bug = $criar('bug com relato', 'bia', ['titulo' => 'Erro no app', 'tipo' => 'bug', 'defeito_quem' => 'Academia Y', 'defeito_quando' => '2026-12-20T09:30', 'combinado' => 'sim', 'combinado_para' => '2027-01-10', 'prazo' => '2027-01-02'] + $base);
$criar('bug sem relato', 'ana', ['titulo' => 'Sem relato', 'tipo' => 'bug'] + $base);
$criar('sem título', 'ana', ['titulo' => ' '] + $base);
$criar('sem tipo', 'ana', ['titulo' => 'Sem tipo', 'tipo' => null] + $base);
$criar('sem sistema', 'ana', ['titulo' => 'Sem sistema', 'sistema' => null] + $base);
$criar('combinado sem data', 'ana', ['titulo' => 'Sem data', 'combinado' => 'sim'] + $base);
$criar('sem quem pediu', 'ana', ['titulo' => 'Sem quem', 'pedido_por' => ''] + $base);
$criar('sem descrição', 'ana', ['titulo' => 'Sem desc', 'resumo' => ''] + $base);
$criar('título grande demais', 'ana', ['titulo' => str_repeat('a', 256)] + $base);
$op = $criar('operacional sem sistema, da Agenda', 'ana', ['titulo' => 'Ligar para o cliente', 'tipo' => 'operacional', 'sistema' => null, 'responsavel' => $caio, 'compromisso' => $compromisso] + $base);
$filha = $criar('subtarefa', 'ana', ['titulo' => 'Parte 1', 'tipo' => 'desenvolvimento', 'mae' => $a, 'responsavel' => $caio, 'sistema' => $sis]);
$criar('subtarefa de subtarefa', 'ana', ['titulo' => 'Neta', 'tipo' => 'operacional', 'mae' => $filha]);
$criar('subtarefa de mãe que não existe', 'ana', ['titulo' => 'Órfã', 'tipo' => 'operacional', 'mae' => 99999]);
$criar('direto no Backlog, sem responsável', 'ana', ['titulo' => 'Rápida no backlog', 'etapa' => 'backlog'] + $base);
$criar('em Aberta, com responsável', 'ana', ['titulo' => 'Rápida em aberta', 'etapa' => 'aberta', 'responsavel' => $bia] + $base);
$criar('direto em revisão', 'ana', ['titulo' => 'Pula a fila', 'etapa' => 'em_revisao'] + $base);
$criar('membro não escolhe a etapa', 'bia', ['titulo' => 'Rápida da Bia', 'etapa' => 'backlog'] + $base);
$comFoto = $criar('com anexos', 'ana', ['titulo' => 'Com anexos', 'responsavel' => $bia] + $base, [['/srv/grande.png', 'Tela grande.png'], ['/srv/doc.pdf', 'contrato final.pdf']]);
$criar('anexo que mente o tipo', 'ana', ['titulo' => 'Anexo falso'] + $base, [['/srv/falso.png', 'falso.png']]);

$editar('título e resumo', 'ana', $a, ['titulo' => 'Corrigir o recibo já', 'resumo' => null]);
$editar('nada muda', 'ana', $a, ['titulo' => 'Corrigir o recibo já']);
$editar('sem título', 'ana', $a, ['titulo' => '']);
$editar('prazo e combinado', 'ana', $a, ['prazo' => '2027-03-01', 'combinado_para' => '2027-03-10', 'pedido_por' => 'Dona Z']);
$editar('tira prazo', 'ana', $a, ['prazo' => null, 'combinado_para' => null]);
$editar('triagem: direcionar tira da fila', 'ana', $b, ['responsavel' => $caio, 'prioridade' => 'media']);
$editar('trocar responsável', 'ana', $b, ['responsavel' => $bia]);
$editar('membro não mexe em prioridade alheia', 'caio', $b, ['prioridade' => 'critica', 'responsavel' => $caio, 'prazo' => '2027-05-05', 'titulo' => 'Pedido da Bia 2']);
$editar('dono muda o próprio prazo', 'bia', $b, ['prazo' => '2027-05-06']);
$editar('virar bug sem relato', 'ana', $a, ['tipo' => 'bug']);
$editar('bug: relato', 'ana', $bug, ['defeito_quem' => 'Aluno W', 'defeito_quando' => '2026-12-21T08:00']);
$editar('bug: apagar relato', 'ana', $bug, ['defeito_quem' => '']);
$editar('sistema que não existe', 'ana', $a, ['sistema' => 99999]);
$editar('tirar o responsável', 'ana', $op, ['responsavel' => null]);
$editar('devolver o responsável', 'ana', $op, ['responsavel' => $caio]);

$mover('membro não move o alheio', 'caio', $a, 'em_desenvolvimento');
$mover('dono começa', 'bia', $a, 'em_desenvolvimento');
$mover('com o quadro velho', 'bia', $a, 'em_revisao', ['de' => 'backlog']);
$mover('revisão sem entrega', 'bia', $a, 'em_revisao');
$entrega = ['o_que_foi_feito' => 'Refeito o cálculo', 'como_testar' => 'Emitir um recibo', 'pr_commits' => 'PR 12'];
$mover('pular para staging', 'bia', $a, 'em_staging', $entrega);
$mover('revisão com entrega e apontado', 'bia', $a, 'em_revisao', $entrega + ['interlocutor' => $caio]);
$mensagem('comentar', 'caio', $a, 'Olhando agora');
$mensagem('a mesma frase de novo', 'caio', $a, 'Olhando agora');
$mensagem('segunda mensagem junta o aviso', 'caio', $a, 'Já volto');
$mensagem('perguntar', 'caio', $a, 'E o desconto?', $bia);
$mensagem('complementar a pergunta', 'caio', $a, 'O de fim de ano', $bia);
$mensagem('responder', 'bia', $a, 'Também entra');
$mensagem('2ª rodada', 'caio', $a, 'E o de aniversário?', $bia);
$mensagem('responder perguntando a outro', 'bia', $a, 'Pergunta para Ana', $ana);
$mensagem('perguntar a si', 'bia', $a, 'eu?', $bia);
$mensagem('perguntar a conta desativada', 'ana', $a, 'oi', $davi);
$mensagem('vazia', 'ana', $a, '   ');
$mensagem('no limite', 'ana', $a, str_repeat('ç', 4000));
$mensagem('passou do limite', 'ana', $a, str_repeat('ç', 4001));
$editar('dá a tarefa a quem não inclui', 'ana', $bug, ['responsavel' => $gente['edu']]);
$mensagem('quem edita e não inclui', 'edu', $bug, 'posso comentar?');
$mensagem('quem edita e não inclui, perguntando', 'edu', $bug, 'pode?', $ana);
$editar('devolve à fila', 'ana', $bug, ['responsavel' => null]);
$mensagem('quem não participa', 'caio', $b, 'posso?');
$mensagem('triagem entra na conversa', 'ana', $b, 'Vou acompanhar');
$chamar = fn (string $n, string $q, int $id, int $p) => $simples("conversa: $n", $q, 'POST', "/chat/$id/participantes", ['user_id' => $p], "/api/conversas/$id/pessoas", ['pessoa' => $p]);
$chamar('chamar alguém', 'ana', $b, $caio);
$chamar('chamar de novo', 'ana', $b, $caio);
$chamar('chamar conta desativada', 'ana', $b, $davi);
$mensagem('agora participa', 'caio', $b, 'cheguei');
$c = $ultimoEm('tarefa_comentarios');
$simples('conversa: corrigir', 'caio', 'PUT', "/chat/mensagens/$c", ['corpo' => 'Cheguei!'], "/api/mensagens/$c", ['texto' => 'Cheguei!']);
$simples('conversa: corrigir a alheia', 'ana', 'PUT', "/chat/mensagens/$c", ['corpo' => 'x'], "/api/mensagens/$c", ['texto' => 'x']);
$simples('conversa: apagar a alheia', 'ana', 'DELETE', "/chat/mensagens/$c", [], "/api/mensagens/$c", []);
$simples('conversa: apagar', 'caio', 'DELETE', "/chat/mensagens/$c", [], "/api/mensagens/$c", []);
$mensagem('da Ana, para apagar', 'ana', $b, 'errei');
$c = $ultimoEm('tarefa_comentarios');
$simples('conversa: apagar a própria', 'ana', 'DELETE', "/chat/mensagens/$c", [], "/api/mensagens/$c", []);
$simples('conversa: abrir marca lido', 'bia', 'GET', "/chat/$a", [], "/api/conversas/$a", []);
$simples('conversa: a lista marca entregue', 'ana', 'GET', '/chat/resumo', [], '/api/conversas', []);
$simples('conversa: tudo lido', 'ana', 'POST', '/chat/lidas', [], '/api/conversas/lidas', []);

$mover('devolver sem motivo', 'ana', $a, 'em_desenvolvimento');
$mover('devolver com imagens', 'ana', $a, 'em_desenvolvimento', ['motivo' => 'Falta o rodapé'], [['/srv/pequena.png', 'erro.png'], ['/srv/grande.png', 'outra.png']]);
$mover('devolver com PDF', 'ana', $a, 'backlog', ['motivo' => 'x'], [['/srv/doc.pdf', 'a.pdf']]);
$mover('sobe de novo: 2ª entrega', 'bia', $a, 'em_revisao', ['interlocutor' => $ana] + $entrega);
$mover('staging', 'bia', $a, 'em_staging', ['interlocutor' => $caio]);
$testar('de outra pessoa', 'bia', $a, true);
$testar('reprovar sem dizer o quê', 'caio', $a, false);
$testar('reprovar', 'caio', $a, false, 'Quebrou no celular');
$mover('produção sem aprovação', 'bia', $a, 'em_producao', ['versao' => 'v1']);
$testar('aprovar', 'caio', $a, true, null);
$mover('produção sem versão', 'bia', $a, 'em_producao');
$mover('produção', 'bia', $a, 'em_producao', ['versao' => 'v2026.12.24', 'interlocutor' => $caio]);
$mover('dono não conclui desenvolvimento', 'bia', $a, 'concluida');
$mover('concluir sem validar', 'ana', $a, 'concluida');
$testar('aprovar produção', 'ana', $a, true, 'conferido');
$mover('concluir com subtarefa aberta', 'ana', $a, 'concluida');
$mover('cancelar sem motivo', 'ana', $filha, 'cancelada');
$mover('cancelar a filha', 'ana', $filha, 'cancelada', ['motivo' => 'Não precisa mais']);
$mover('concluir', 'ana', $a, 'concluida');
$mensagem('em encerrada', 'bia', $a, 'obrigado');
$bloquear('encerrada', 'ana', $a, 'x');
$mover('reabrir sem motivo', 'ana', $a, 'em_desenvolvimento');
$mover('reabrir', 'ana', $a, 'em_desenvolvimento', ['motivo' => 'Voltou o erro']);
$mover('reabrir a cancelada', 'ana', $filha, 'aberta');
$mover('voltar para a fila perde o responsável', 'ana', $a, 'aberta');
$mover('backlog sem responsável', 'ana', $a, 'backlog');

$mover('triagem salta para staging', 'ana', $bug, 'em_staging', ['interlocutor' => $ana]);
$mover('aprovar e subir num gesto', 'ana', $bug, 'em_producao', ['aprovado' => true, 'notas' => 'ok', 'versao' => 'v3']);
$mover('produção volta para staging', 'ana', $bug, 'em_staging', ['motivo' => 'Errado', 'interlocutor' => $bia]);
$mover('staging volta para revisão', 'ana', $bug, 'em_revisao', ['motivo' => 'Rever']);
$mover('operacional não tem portão', 'ana', $op, 'em_revisao', $entrega);
$mover('operacional começa', 'caio', $op, 'em_desenvolvimento');
$mover('operacional conclui', 'caio', $op, 'concluida');
$mover('mesma etapa', 'ana', $b, 'backlog');
$mover('etapa inventada', 'ana', $b, 'lua');

$bloquear('sem motivo', 'caio', $b);
$bloquear('trava', 'caio', $b, "Esperando o fornecedor\ncom duas linhas");
$bloquear('destrava', 'ana', $b);
$bloquear('trava de novo', 'bia', $b, 'x');
$mover('mover destrava', 'bia', $b, 'em_desenvolvimento');

$item = fn (string $n, string $q, string $m, string $php, string $rust, array $d) => $simples("checklist: $n", $q, $m, $php, $d, $rust, $d);
$item('novo', 'bia', 'POST', "/tarefas/$b/itens", "/api/tarefas/$b/itens", ['texto' => ' primeiro ']);
$i1 = $ultimoEm('tarefa_itens');
$item('segundo', 'bia', 'POST', "/tarefas/$b/itens", "/api/tarefas/$b/itens", ['texto' => 'segundo']);
$i2 = $ultimoEm('tarefa_itens');
$item('vazio', 'bia', 'POST', "/tarefas/$b/itens", "/api/tarefas/$b/itens", ['texto' => '']);
$item('marcar', 'bia', 'PUT', "/tarefas/itens/$i1", "/api/itens/$i1", ['feito' => true]);
$item('marcar de novo', 'bia', 'PUT', "/tarefas/itens/$i1", "/api/itens/$i1", ['feito' => true]);
$item('renomear', 'bia', 'PUT', "/tarefas/itens/$i1", "/api/itens/$i1", ['texto' => 'primeiro!']);
$item('ordenar', 'bia', 'POST', "/tarefas/$b/itens/ordenar", "/api/tarefas/$b/itens/ordenar", ['ordem' => [$i2, $i1, 9999]]);
$item('apagar', 'ana', 'DELETE', "/tarefas/itens/$i1", "/api/itens/$i1", []);

passo('anexo: um arquivo', 'bia', ['POST', "/tarefas/$b/anexos", [], [['/srv/nota.txt', 'nota.txt'], ['/srv/pequena.png', 'p.png']]], ['POST', "/api/tarefas/$b/anexos", [], [['/srv/nota.txt', 'nota.txt'], ['/srv/pequena.png', 'p.png']]]);
passo('anexo: nenhum', 'bia', ['POST', "/tarefas/$b/anexos", [], []], ['POST', "/api/tarefas/$b/anexos", [], []]);
$x = $ultimoEm('tarefa_anexos');
$simples('anexo: apagar o alheio', 'ana', 'DELETE', "/tarefas/anexos/$x", [], "/api/anexos/$x", []);
passo('anexo: da Ana', 'ana', ['POST', "/tarefas/$b/anexos", [], [['/srv/grande.png', 'g.png']]], ['POST', "/api/tarefas/$b/anexos", [], [['/srv/grande.png', 'g.png']]]);
$x = $ultimoEm('tarefa_anexos');
$simples('anexo: apagar', 'ana', 'DELETE', "/tarefas/anexos/$x", [], "/api/anexos/$x", []);

$posicionar = fn (string $n, string $q, array $ordem) => $simples("ordem: $n", $q, 'POST', '/tarefas/posicionar', ['status' => 'backlog', 'ordem' => $ordem], '/api/quadro/posicionar', ['etapa' => 'backlog', 'ordem' => $ordem]);
$posicionar('triagem arruma', 'ana', [$comFoto, $a, 9999]);
$posicionar('membro não arruma', 'bia', [$comFoto]);
$mover('para uma posição da coluna', 'ana', $b, 'backlog', ['ordem' => [$b, $comFoto]]);

$dup = $criar('para duplicar', 'bia', ['titulo' => 'Recibo errado'] + $base);
$duplicada = fn (string $n, string $q, int $id, string $o) => $simples("duplicada: $n", $q, 'POST', "/tarefas/$id/duplicada", ['original' => $o], "/api/tarefas/$id/duplicada", ['original' => $o]);
$duplicada('dela mesma', 'ana', $dup, "#$dup");
$duplicada('de número que não existe', 'ana', $dup, '#98765');
$duplicada('membro', 'bia', $dup, "#$b");
$duplicada('certa', 'ana', $dup, "#$b");
$duplicada('de uma duplicada', 'ana', $comFoto, "$dup");
$mover('reabrir a duplicada solta o vínculo', 'ana', $dup, 'aberta');

$arquivar = fn (string $n, string $q, int $id, ?string $m, ?string $nota = null) => $simples("arquivo: $n", $q, 'POST', "/tarefas/$id/arquivar", ['motivo' => $m, 'nota' => $nota], "/api/tarefas/$id/arquivar", ['motivo' => $m, 'nota' => $nota]);
$arquivar('membro', 'bia', $dup, 'depois');
$arquivar('sem motivo', 'ana', $dup, null);
$arquivar('guardar', 'ana', $dup, 'depois', 'Só em março');
$arquivar('guardar de novo', 'ana', $dup, 'depois');
$mover('arquivada', 'ana', $dup, 'cancelada', ['motivo' => 'x']);
$bloquear('arquivada', 'ana', $dup, 'x');
$simples('arquivo: tirar', 'ana', 'POST', "/tarefas/$dup/desarquivar", [], "/api/tarefas/$dup/desarquivar", []);
$simples('arquivo: tirar o que não está', 'ana', 'POST', "/tarefas/$dup/desarquivar", [], "/api/tarefas/$dup/desarquivar", []);
$arquivar('guardar esperando retorno', 'ana', $dup, 'sem_retorno');
$mensagem('arquivada fecha a conversa de quem não tria', 'bia', $dup, 'Voltei');
$arquivar('guardar a que a Ana abriu', 'ana', $filha, 'sem_retorno');
$mensagem('quem abriu responde e ela volta', 'ana', $filha, 'Voltei');

$excluir = fn (string $n, string $q, int $id) => $simples("excluir: $n", $q, 'DELETE', "/tarefas/$id", [], "/api/tarefas/$id", []);
$excluir('membro', 'bia', $comFoto);
$excluir('mãe com filha', 'ana', $a);
$excluir('com anexos', 'ana', $comFoto);
$excluir('a que não existe', 'ana', 99999);

// A Agenda. `$b` é da Bia; o Edu não vê a Agenda.
const NA_AGENDA = ['tarefa' => 'tarefa_id', 'sistema' => 'sistema_id', 'pessoas' => 'participantes'];
$paraOPhp = function (array $d) {
    $s = [];
    foreach ($d as $k => $v) {
        $s[NA_AGENDA[$k] ?? $k] = $v;
    }

    return $s;
};
$marcar = function (string $n, string $q, array $d) use ($paraOPhp, $ultimoEm) {
    passo("agenda: marcar $n", $q, ['POST', '/compromissos', $paraOPhp($d)], ['POST', '/api/agenda/compromissos', $d]);

    return $ultimoEm('compromissos');
};
$remarcar = fn (string $n, string $q, int $id, array $d) => passo("agenda: remarcar $n", $q, ['PUT', "/compromissos/$id", $paraOPhp($d)], ['PUT', "/api/agenda/compromissos/$id", $d]);
$desmarcar = fn (string $n, string $q, int $id) => $simples("agenda: desmarcar $n", $q, 'DELETE', "/compromissos/$id", [], "/api/agenda/compromissos/$id", []);
$reuniao = ['titulo' => 'Alinhar a entrega', 'descricao' => "pauta\nlink", 'categoria' => 'cliente', 'data' => '2027-01-31', 'hora' => '09:00', 'duracao_modo' => true, 'duracao_horas' => 1.5, 'pessoas' => [$bia, $caio]];
$c1 = $marcar('por duração', 'ana', $reuniao);
$c2 = $marcar('atravessando a meia-noite, com sistema', 'bia', ['titulo' => 'Virada', 'categoria' => 'deploy', 'sistema' => $sis, 'hora' => '23:30'] + $reuniao);
$marcar('o sistema só vale na manutenção', 'bia', ['titulo' => 'Sistema solto', 'sistema' => $sis] + $reuniao);
$c3 = $marcar('horário livre de três dias, ligado à tarefa', 'bia', ['titulo' => 'Implantação', 'duracao_modo' => false, 'data_fim' => '2027-02-02', 'hora_fim' => '18:00', 'tarefa' => $b] + $reuniao);
$marcar('a mesma pessoa duas vezes', 'bia', ['titulo' => 'Repetida', 'pessoas' => [$caio, $bia, $caio]] + $reuniao);
$marcar('sem ninguém', 'bia', ['titulo' => 'Sozinho', 'pessoas' => []] + $reuniao);
$marcar('só com o obrigatório', 'bia', ['titulo' => 'Mínimo', 'data' => '2027-03-01', 'hora' => '08:15']);
$marcar('sem detalhes e com espaços no título', 'bia', ['titulo' => '  Espaços  ', 'descricao' => '   '] + $reuniao);
foreach ([
    'sem título' => ['titulo' => ' '], 'com título grande demais' => ['titulo' => str_repeat('a', 256)], 'com detalhes grandes demais' => ['descricao' => str_repeat('a', 2001)],
    'em categoria que não existe' => ['categoria' => 'festa'], 'sem dia' => ['data' => null], 'sem hora' => ['hora' => null], 'com hora impossível' => ['hora' => '25:00'],
    'de menos de 15 minutos' => ['duracao_horas' => 0.2], 'de mais de um dia' => ['duracao_horas' => 24.5],
    'com término antes do início' => ['duracao_modo' => false, 'data_fim' => '2027-01-31', 'hora_fim' => '08:00'],
    'com término igual ao início' => ['duracao_modo' => false, 'data_fim' => '2027-01-31', 'hora_fim' => '09:00'],
    'com quem não existe' => ['pessoas' => [99999]], 'com tarefa que não existe' => ['tarefa' => 99999], 'com sistema que não existe' => ['categoria' => 'deploy', 'sistema' => 99999],
] as $n => $muda) {
    $marcar($n, 'bia', $muda + $reuniao);
}
$marcar('por quem não vê a Agenda', 'edu', $reuniao);
$marcar('por quem só lê', 'tudo', $reuniao);
$db->exec("UPDATE teste.compromissos SET lembrete_enviado_em='2027-01-01 10:00:00'");
copiar(COMPARA);
$remarcar('o título, sem mudar a hora', 'bia', $c2, ['titulo' => 'Virada do banco', 'categoria' => 'deploy', 'sistema' => $sis, 'hora' => '23:30'] + $reuniao);
$remarcar('a hora, que pede lembrete novo', 'bia', $c2, ['titulo' => 'Virada do banco', 'hora' => '22:00', 'pessoas' => [$ana, $bia]] + $reuniao);
$remarcar('o de outra pessoa', 'caio', $c3, $reuniao);
$remarcar('o de outra pessoa, por quem tria', 'ana', $c3, ['titulo' => 'Implantação do módulo', 'tarefa' => null] + $reuniao);
$remarcar('para um término impossível', 'ana', $c3, ['duracao_modo' => false, 'data_fim' => '2027-01-01', 'hora_fim' => '08:00'] + $reuniao);
$remarcar('por quem só lê', 'tudo', $c3, $reuniao);
$remarcar('o que não existe', 'ana', 99999, $reuniao);
$desmarcar('o de outra pessoa', 'caio', $c1);
$desmarcar('o próprio', 'ana', $c1);
$desmarcar('o de outra pessoa, por quem tria', 'ana', $c3);
$desmarcar('o que não existe', 'ana', $c1);
$reagendar = fn (string $n, string $q, int $id, ?string $para, ?string $de) => $simples("agenda: prazo $n", $q, 'POST', "/agenda/tarefas/$id/reagendar", ['prazo' => $para, 'de_prazo' => $de], "/api/agenda/tarefas/$id/prazo", ['prazo' => $para, 'de' => $de]);
$prazoDe = fn (int $id) => um("SELECT DATE(prazo) FROM teste.tarefas WHERE id=$id") ?: null;
$db->exec("UPDATE teste.tarefas SET responsavel_id=$bia WHERE id=$b");
$db->exec("UPDATE teste.tarefas SET responsavel_id=$bia, combinado_para='2027-01-10' WHERE id=$bug");
copiar(COMPARA);
$reagendar('pela responsável', 'bia', $b, '2027-02-10', $prazoDe($b));
$reagendar('por quem tria', 'ana', $b, '2027-02-11', $prazoDe($b));
$reagendar('por outra pessoa', 'caio', $b, '2027-02-12', $prazoDe($b));
$reagendar('de um dia que já mudou', 'bia', $b, '2027-02-12', '2026-01-01');
$reagendar('para dia nenhum', 'bia', $b, null, $prazoDe($b));
$reagendar('para depois do combinado', 'bia', $bug, '2027-01-20', $prazoDe($bug));
$reagendar('por quem só lê', 'tudo', $b, '2027-02-12', $prazoDe($b));

// O que a Agenda mostra: os mesmos compromissos, com as mesmas pessoas.
$html = pedir('GET', PHP_.'/agenda?visao=mes&em=2027-01-31', [$login['ana']['cookie']])[1];
$faixa = json_decode(pedir('GET', RUST.'/api/agenda?de=2026-12-27&ate=2027-02-06', [$login['ana']['cookie']])[1], true);
$ids = fn (string $b) => $db->query("SELECT id FROM $b.compromissos WHERE data<='2027-02-06' AND data_fim>='2026-12-27' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$da = array_column($faixa['compromissos'], null, 'id');
ksort($da);
confere('agenda: os mesmos compromissos no mês ('.count($da).')', array_map('intval', $ids('teste')), array_keys($da));
// O PHP põe a lista na página como JSON dentro de texto: cada barra vem dobrada.
$pagina = str_replace('\\\\', '\\', html_entity_decode($html));
$naTela = array_filter($da, fn ($c) => ! str_contains($pagina, trim(json_encode($c['titulo']), '"')));
confere('agenda: todos também na página do PHP', [], array_column($naTela, 'titulo'));
foreach (['edu' => 403, 'tudo' => 200] as $q => $esperado) {
    confere("agenda: $q lê", [pedir('GET', PHP_.'/agenda', [$login[$q]['cookie']])[0], $esperado], [pedir('GET', RUST.'/api/agenda?de=2027-01-01&ate=2027-01-31', [$login[$q]['cookie']])[0], $esperado]);
}

// O sino: a mesma lista, e dar por lido grava igual.
$sino = function (string $q) use ($login, $caminho, $limpo, $desenhos, $gente) {
    $cab = [$login[$q]['cookie'], 'X-CSRF-TOKEN: '.$login[$q]['token'], 'Accept: application/json'];
    $lido = um("SELECT MAX(id) FROM teste.notificacoes WHERE destinatario_id={$gente[$q]} AND lida_em IS NOT NULL");
    $rust = json_decode(pedir('POST', RUST."/api/avisos/$lido/lido", $cab, '')[1], true);
    $r = json_decode(pedir('GET', PHP_.'/notificacoes/resumo', $cab)[1], true);
    $php = [];
    foreach (achar(pedir('GET', PHP_.'/notificacoes/lista', $cab)[1], '//a') as $a) {
        $href = $caminho($a->getAttribute('href'));
        if (preg_match('~/(\d+)/abrir$~', $href, $m) && str_contains((string) um("SELECT rota FROM teste.notificacoes WHERE id=$m[1]"), '/tarefas')) {
            $href = 'tarefa '.um("SELECT tarefa_id FROM teste.notificacoes WHERE id=$m[1]");
        } elseif ($m && $q !== 'edu' && preg_match('~/agenda\?em=([\d-]+)~', (string) um("SELECT rota FROM teste.notificacoes WHERE id=$m[1]"), $d)) {
            $href = "dia $d[1]";
        }
        $s = $a->getElementsByTagName('span');
        preg_match('/--(crit|warn|brand)/', $s[0]->getAttribute('style'), $tom);
        // O fim da linha é o "há 3 min", que aqui não interessa.
        $meta = implode(' · ', array_slice(explode(' · ', $limpo($s[4])), 0, -1)) ?: null;
        $php[] = [$href, trim($s[3]->textContent), $meta, $tom[1], $a->getElementsByTagName('path')[0]->getAttribute('d'), $a->getElementsByTagName('button')->length === 0];
    }
    confere("sino de $q: ".count($php).' avisos, '.$r['nao_lidas'].' não lidos', [$r['nao_lidas'], $r['ultimo_id'], $r['ultimo_sonoro_id'], $php],
        [$rust['nao_lidos'], $rust['ultimo'], $rust['ultimo_sonoro'], array_map(fn ($a) => [$a['caminho'] ?? ($a['dia'] ? "dia {$a['dia']}" : "tarefa {$a['tarefa']}"), $a['titulo'], $a['meta'] === null ? null : preg_replace('/\s+/u', ' ', $a['meta']), $a['tom'], $desenhos[$a['icone']] ?? $desenhos['tag'], $a['lido']], $rust['avisos'])]);
};
$dela = fn (string $q) => (int) um("SELECT MAX(id) FROM teste.notificacoes WHERE destinatario_id={$gente[$q]} AND lida_em IS NULL");
foreach (['ana', 'bia', 'caio', 'edu'] as $q) {
    $n = $dela($q);
    $simples("sino: $q dá um por lido", $q, 'POST', "/notificacoes/$n/lida", [], "/api/avisos/$n/lido", []);
    $simples("sino: $q, o mesmo de novo", $q, 'POST', "/notificacoes/$n/lida", [], "/api/avisos/$n/lido", []);
    $sino($q);
}
$n = $dela('ana');
$simples('sino: o de outra pessoa', 'bia', 'POST', "/notificacoes/$n/lida", [], "/api/avisos/$n/lido", []);
$simples('sino: marcar todos', 'ana', 'POST', '/notificacoes/lidas', [], '/api/avisos/lidos', []);
$sino('ana');

$simples('som: desligar', 'bia', 'POST', '/notificacoes/som', ['ligado' => false], '/api/som', ['ligado' => false]);

// ---- o Monitor ------------------------------------------------------------------------------
// Alertas de todo tipo e idade, com queda, volta, lembrete e atraso, nos dois bancos.
mt_srand(7);
$db->exec("UPDATE teste.sistemas SET monitor_token_hash='x' ORDER BY id LIMIT 1");
$e = 0;
foreach (['monitor', 'metric', 'device', 'source', 'hostinger'] as $k => $kind) {
    for ($i = 0; $i < 14; $i++) {
        $ha = fn (int $h) => date('Y-m-d H:i:s', time() - $h * 3600 - 60);
        $sev = ['critical', 'warning', 'info'][mt_rand(0, 2)];
        $id = por('monitor_alertas', ['kind' => $kind, 'entity' => $kind === 'hostinger' ? ['venc:', 'vps:'][$i % 2].$i : "$kind:$i", 'title' => "Título $k-$i", 'entity_name' => [null, '', "Nome $k-$i"][$i % 3],
            'cliente' => $i % 4 ? "Cliente $i" : null, 'severity' => $sev, 'body' => $i % 5 ? "Detalhe $i" : ($i % 2 ? '' : null), 'link' => $i % 3 ? "/tela/$i" : null, 'aberto' => $i % 2,
            'caiu_em' => $i % 7 ? $ha(mt_rand(1, 3000)) : null, 'ultimo_aviso_em' => $i % 6 ? $ha($i) : null, 'created_at' => $ha(1), 'updated_at' => $ha(1)]);
        $queda = null;
        foreach ([0, 0, 1, 0, 1] as $n => $voltou) {
            $h = (int) (mt_rand(1, 60) ** 2 / 2) + (5 - $n);
            por('monitor_eventos', ['monitor_alerta_id' => $id, 'event_id' => ++$e, 'incident_id' => $voltou && $i % 3 ? $queda : null, 'severity' => $sev, 'resolved' => $voltou, 'derived' => (int) ($n === 1), 'title' => 'x',
                'body' => $n % 2 ? "Corpo $n" : null, 'ocorreu_em' => $ha($h), 'aplicado' => (int) ($n !== 3 || $i % 2), 'created_at' => $ha(1), 'updated_at' => $ha(1)]);
            $queda = $voltou ? $queda : $e;
        }
    }
}
copiar(['sistemas', 'monitor_alertas', 'monitor_eventos']);
$junto = fn (string $t) => preg_replace('/[\s·]+/u', '', $t);
$celulas = fn (DOMElement $t) => array_values(array_filter(array_map(fn ($tr) => array_map(fn ($td) => $junto($td->textContent), iterator_to_array($tr->getElementsByTagName('td'))), iterator_to_array($t->getElementsByTagName('tr'))), fn ($l) => count($l) > 1));
$quem = [$login['ana']['cookie']];
$nivel = ['critical' => 'Crítico', 'warning' => 'Atenção', 'info' => 'Info'];
$tipo = ['monitor' => 'Disponibilidade', 'metric' => 'Servidor', 'device' => 'Dispositivo de acesso', 'source' => 'Fonte de dispositivos', 'hostinger' => 'Hostinger'];
$d = fn (?int $t, string $f) => $t === null ? '—' : date($f, $t);
foreach (['', 'periodo=30', 'periodo=90&lembretes=1', 'periodo=90&lembretes=1&page=3', 'kind=hostinger&periodo=90', 'kind=nada&periodo=5', 'page=99'] as $q) {
    $html = pedir('GET', PHP_."/monitor/incidentes?origem=alertas&$q", $quem)[1];
    $r = json_decode(pedir('GET', RUST.'/api/monitor/alertas?'.str_replace('page', 'pagina', $q), $quem)[1], true);
    $oQue = fn (array $o) => $junto($o['nome'].$tipo[$o['kind']].$o['entity']);
    // "há 3 dias" quem escreve é a tela; aqui valem a hora da queda e a da volta.
    $semHa = fn (array $ls, int $c) => array_map(function ($l) use ($c) { $l[$c] = preg_replace('/(há|ficoufora).*$/u', '$1', $l[$c]); return $l; }, $ls);
    $t = achar($html, '//div[@id="monitor-conteudo"]//table');
    $abertos = array_map(fn ($a) => [$oQue($a['o_que']), $junto($a['cliente'] ?? '—'), $nivel[$a['gravidade']] ?? $a['gravidade'], $junto($a['detalhe'] ?? '—'), $junto($d($a['caiu_em'], 'd/m/Y H:i')).($a['caiu_em'] ? 'há' : ''), $junto($d($a['avisado_em'], 'd/m H:i'))], $r['abertos']);
    $eventos = array_map(fn ($x) => [$junto($d($x['em'], 'd/m/Y H:i')), $oQue($x['o_que']), ($x['lembrete'] ? 'Lembrete' : ($x['voltou'] ? 'Voltou' : 'Caiu')).($x['fora_de_ordem'] ? 'foradeordem' : '').($x['caiu_em'] ? 'ficoufora' : ($x['voltou'] && ! $x['lembrete'] ? 'semquedaregistrada' : '')),
        $nivel[$x['gravidade']] ?? $x['gravidade'], $junto($x['detalhe'] ?? '—')], $r['eventos']);
    confere("monitor: fora agora ($q), ".count($abertos), $semHa($celulas($t[0]), 4), $abertos);
    // Página que não existe: o PHP mostra uma lista vazia; a tela nova, a última.
    if ($q !== 'page=99') {
        confere("monitor: histórico ($q), ".count($eventos)." de {$r['total']}", $semHa($celulas($t[1]), 2), $eventos);
    }
    $kpis = array_map(fn ($n) => $junto($n->textContent), achar($html, '(//div[@id="monitor-conteudo"]//div[contains(@class, "grid gap-3")])[1]/*'));
    foreach (['fora', 'criticos', 'quedas_7d', 'voltas_24h'] as $n => $c) {
        confere("monitor: $c ($q)", 1, preg_match('/(?<!\d)'.$r[$c].'(?!\d)/', preg_replace('/em7dias|em24h/', '', $kpis[$n])));
    }
}
foreach (['ana', 'bia', 'caio', 'edu', 'tudo'] as $q) {
    $n = pedir('GET', PHP_.'/monitor/clientes', [$login[$q]['cookie']])[0];
    confere("monitor: $q lê ($n)", $n, pedir('GET', RUST.'/api/monitor/clientes', [$login[$q]['cookie']])[0]);
    $csv = fn (string $u) => pedir('GET', $u, [$login[$q]['cookie']])[0];
    confere("monitor: $q exporta", in_array($csv(PHP_.'/monitor/relatorios/exportar'), [403, 401]), in_array($csv(RUST.'/api/monitor/relatorio/exportar'), [403, 401]));
}
// As outras telas: o que o PHP escreve em cada tabela, e todo número da página. Quem confere é o navegador (`ponta.mjs`).
$telas = ['' => '', 'acesso?fonte=AlfaGym' => '?ver=acesso&fonte=AlfaGym', 'servidores/control-vps' => '?servidor=control-vps', 'clientes' => '?ver=clientes', 'clientes/AlfaGym:5' => '?cliente=AlfaGym:5',
    'incidentes' => '?ver=incidentes', 'incidentes?estado=historico&dias=7' => '?ver=incidentes&estado=historico&dias=7', 'incidentes?estado=historico&dias=7&visao=cliente' => '?ver=incidentes&estado=historico&dias=7&visao=cliente', 'relatorios?janela=7d' => '?ver=relatorios&janela=7d'];
$gabarito = [];
foreach ($telas as $url => $nova) {
    [$status, $html] = pedir('GET', PHP_."/monitor/$url", $quem);
    [$corpo] = achar($html, '//div[@id="monitor-conteudo"]') ?: exit("monitor/$url: $status\n");
    foreach (['svg', 'script', 'form', 'template'] as $fora) {
        while ($x = $corpo->getElementsByTagName($fora)->item(0)) { $x->parentNode->removeChild($x); }
    }
    $tabelas = array_values(array_filter(array_map($celulas, iterator_to_array($corpo->getElementsByTagName('table')))));
    preg_match_all('/\d[\d.,:\/%]*/', preg_replace('/há \d+ \p{L}+/u', '', $corpo->textContent), $m);
    $gabarito[$nova] = ['tabelas' => $tabelas, 'numeros' => array_values(array_unique(array_map(fn ($n) => rtrim($n, '.,:/'), $m[0])))];
}
// E o "há 2 meses" do Carbon, em pares de horas quaisquer.
require_once '/srv/app/vendor/autoload.php';
$pares = [];
for ($i = 0; $i < 3000; $i++) {
    $a = mt_rand(1577847600, 1798700000);
    $b = $a + (int) (10 ** (mt_rand(0, 820) / 100));
    $c = fn (int $t) => Carbon\Carbon::createFromTimestamp($t, 'America/Sao_Paulo')->locale('pt_BR');
    $pares[] = [$a, $b, $c($a)->diffForHumans($c($b), Carbon\CarbonInterface::DIFF_ABSOLUTE)];
}
@mkdir(__DIR__.'/../target', 0777, true);
file_put_contents(__DIR__.'/../target/monitor-do-php.json', json_encode(['telas' => $gabarito, 'pares' => $pares], JSON_UNESCAPED_UNICODE));
echo 'gabarito do Monitor: '.count($gabarito).' telas, '.array_sum(array_map(fn ($g) => array_sum(array_map('count', $g['tabelas'])), $gabarito))." linhas\n";

// ---- a Manutenção ---------------------------------------------------------------------------
$sistemas = $db->query('SELECT id, nome FROM teste.sistemas ORDER BY id LIMIT 4')->fetchAll(PDO::FETCH_KEY_PAIR);
[$s1, $s2, $s3, $s4] = array_keys($sistemas);
$db->exec("UPDATE teste.sistemas SET vigia_token_hash='x' WHERE id IN ($s1,$s2,$s4)");
$mensagens = ['Pedido 12 não encontrado', 'PEDIDO 99 NÃO ENCONTRADO', "SQLSTATE[42S22]: Unknown column 'x' in 'where clause'", 'cURL error 28: Operation timed out', '/var/log/', 'preço de R$ 1.500,00 (à vista)', "primeira linha\nsegunda linha", 'aaa bbb  ccc',
    'usuario@exemplo.com.br', '{n} itens a{2} no lote [abc]', 'tab	aqui', 'C:\\pasta\\arquivo', 'fim.', 'Ação concluída', '100% #hash ~til', ''.'x-y_z'];
$criadas = [];
mt_srand(11);
foreach (range(0, 47) as $i) {
    $m = $mensagens[$i % count($mensagens)];
    $ultima = time() - $i * 5000 - 90;
    $id = por('vigia_erros', ['sistema_id' => [$s1, $s2, $s1, $s3][$i % 4], 'ambiente' => $i % 5 ? 'producao' : 'staging', 'assinatura' => hash('sha256', "e$i"), 'padrao' => str_replace(['12', '99'], '{n}', $m), 'nivel' => 'ERROR',
        'excecao' => [null, 'App\\Erros\\Falhou', 'java.net.SocketTimeoutException'][$i % 3], 'mensagem' => $m, 'trecho' => $i % 6 ? "#0 /srv/vendor/a.php(1): x()\n#1 /srv/app/Pag$i.php(7): y()" : null,
        'primeira_vez' => date('Y-m-d H:i:s', $ultima - 900000), 'ultima_vez' => date('Y-m-d H:i:s', $ultima), 'total' => 1000 + $i * 777, 'tarefa_id' => $i % 3 ? 1 + $i : null, 'pico_avisado_em' => $i % 7 ? null : date('Y-m-d H:i:s', time() - $i * 30000 - 60),
        'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00']);
    foreach (array_unique([mt_rand(0, 23), mt_rand(24, 80), mt_rand(81, 140), mt_rand(170, 300)]) as $n => $h) {
        por('vigia_erros_horas', ['vigia_erro_id' => $id, 'hora' => date('Y-m-d H:00:00', time() - $h * 3600), 'total' => mt_rand(1, 15) * 4 + $n]); // sem empate: na hora mais cheia, cada lado desempata de um jeito
    }
}
foreach (range(0, 36) as $i) {
    $dia = date('Y-m-d', time() - $i * 86400 * 2);
    $a = por('atualizacoes', ['sistema_id' => [$s1, $s2, $s3][$i % 3], 'data' => $dia, 'versao' => $i % 4 ? "v$i" : null, 'titulo' => $i % 5 ? "Título $i & mais" : null, 'texto' => "<b>Sistema</b>\nTexto $i\n---\nParte dois", 'chave' => "k$i",
        'origem' => $i > 25 ? 'importado' : 'script', 'arquivo' => $i > 25 ? "a$i.txt" : null, 'registrado_por_id' => $i % 2 ? $ana : null, 'created_at' => ($i % 3 ? $dia : date('Y-m-d')).' 09:12:00']);
    foreach (range(1, $i % 5) as $t) {
        $i % 5 && por('atualizacao_tarefa', ['atualizacao_id' => $a, 'tarefa_id' => $t * 3]);
    }
}
$db->exec("UPDATE teste.tarefas SET versao_producao='v1', sistema_id=$s2 WHERE id IN (2,3,5)");
$db->exec("DELETE FROM teste.compromissos WHERE categoria='deploy'");
foreach ([[-1, -1, null, null], [-1, 1, $s1, null], [0, 2, null, 2], [3, 3, null, null], [2, 2, $s1, null], [9, 10, $s3, 5]] as $i => [$de, $ate, $s, $t]) {
    $c = por('compromissos', ['titulo' => "Janela $i", 'descricao' => $i % 2 ? 'parar o banco' : null, 'categoria' => 'deploy', 'data' => date('Y-m-d', time() + $de * 86400), 'hora' => '00:30', 'data_fim' => date('Y-m-d', time() + $ate * 86400), 'hora_fim' => '02:00', 'sistema_id' => $s, 'tarefa_id' => $t, 'criado_por_id' => $ana]);
    foreach ($i % 2 ? [$bia, $ana] : [] as $u) {
        por('compromisso_participantes', ['compromisso_id' => $c, 'user_id' => $u, 'data' => date('Y-m-d', time() + $de * 86400)]);
    }
}
copiar(['tarefas', 'sistemas', 'compromissos', 'compromisso_participantes', 'vigia_erros', 'vigia_erros_horas', 'vigia_ignorados', 'atualizacoes', 'atualizacao_tarefa']);

$ler = fn (string $onde, string $q = '') => json_decode(pedir('GET', RUST."/api/manutencao/$onde?$q", $quem)[1], true);
$ver = function (string $q) use ($quem) {
    // Os botões e o "há 3 dias" ficam de fora; as janelas de confirmação também.
    return preg_replace('~<(form|template|svg)\b.*?</\1>~s', '', pedir('GET', PHP_."/manutencao?$q", $quem)[1]);
};
$milhar = fn (int $n) => number_format($n, 0, ',', '.');
$selo = fn (array $t) => '#'.$t['id'].($t['excluida'] ? 'excluída' : $t['etapa']);
$erros = function (string $q) use ($ver, $ler, $junto, $celulas, $milhar, $selo) {
    $html = $ver($q);
    $r = $ler('erros', $q);
    $php = array_map(fn ($t) => array_map(fn ($l) => array_slice($l, 0, 6), $celulas($t)), achar($html, '//table'));
    $regras = array_pop($php);
    // "há 3 dias": quem escreve é a tela.
    $php = array_map(fn ($t) => array_map(function ($l) { $l[3] = substr($l[3], 0, 15); return $l; }, $t), $php);
    $rust = [];
    foreach ($r['sistemas'] as $s) {
        if (preg_match('/sistema=(\d+)/', $q, $m) && (int) $m[1] !== $s['id']) {
            continue;
        }
        $rust[] = array_values(array_map(fn ($e) => [
            $junto(strtok($e['mensagem'], "\n").($e['ambiente'] === 'staging' ? 'staging' : 'produção').($e['ignorado'] ? 'ignorado' : '').preg_replace('/^.*[\\\\.]/', '', $e['excecao'] ?? '')),
            $junto($milhar($e['total']).$milhar(array_sum($e['dias'])).'na semana'), $junto(date('d/m/Y H:i', $e['primeira_vez'])), $junto(date('d/m/Y H:i', $e['ultima_vez'])),
            $junto(($e['pico_em'] ? 'pico' : '').($e['hora_mais_cheia'] ? 'hora mais cheia: '.$e['hora_mais_cheia']['total'].' às '.date('d/m H\h', $e['hora_mais_cheia']['em']) : '')),
            $junto($e['tarefa'] ? $selo($e['tarefa']) : '—'),
        ], array_filter($r['erros'], fn ($e) => $e['sistema'] === $s['id'])));
    }
    // Sistema sem erro: lá, uma tabela com o aviso; aqui, uma linha para todos.
    confere("manutenção: erros ($q), ".count($r['erros']), array_merge(...$php), array_merge(...$rust));
    preg_match_all('~data-kpi-valor[^>]*>([^<]+)<~', $html, $k);
    confere("manutenção: números ($q)", $k[1], array_map($milhar, [$r['numeros']['vigiados'], $r['numeros']['vezes_24h'], $r['numeros']['picos'], $r['numeros']['ignorados']]));

    return [$regras, $r];
};
foreach (['', 'situacao=todos', 'situacao=ignorados', 'ambiente=staging', "sistema=$s2&situacao=todos", "sistema=$s4", 'situacao=nada&ambiente=nada&sistema=abc'] as $q) {
    $erros($q);
}
$umErro = fn (string $m, int $s) => (int) $db->query('SELECT id FROM teste.vigia_erros WHERE mensagem='.$db->quote($m)." AND sistema_id=$s ORDER BY id LIMIT 1")->fetchColumn();
$calar = fn (string $nome, string $q, int $id) => $simples("vigia: ignorar $nome", $q, 'POST', "/manutencao/erros/$id/ignorar", [], "/api/manutencao/erros/$id/ignorar", []);
$regra = fn (string $nome, string $q, ?string $p, ?int $s = null) => $simples("vigia: regra $nome", $q, 'POST', '/manutencao/ignorados', ['padrao' => $p, 'sistema_id' => $s], '/api/manutencao/ignorados', ['padrao' => $p, 'sistema' => $s]);
$tirar = fn (string $nome, string $q, int $id) => $simples("vigia: voltar a vigiar $nome", $q, 'DELETE', "/manutencao/ignorados/$id", [], "/api/manutencao/ignorados/$id", []);
$calar('um erro', 'ana', $umErro('Pedido 12 não encontrado', $s1));
$calar('o mesmo de novo', 'ana', $umErro('Pedido 12 não encontrado', $s1));
$calar('um que é um caminho', 'ana', $umErro('/var/log/', $s1));
$calar('sem poder editar', 'tudo', 1);
$calar('sem poder ver', 'edu', 1);
$calar('que não existe', 'ana', 99999);
$regra('de texto, com outra caixa e espaços', 'ana', '  AÇÃO concluída ');
$regra('repetida em minúsculas', 'ana', 'ação concluída');
$regra('repetida só num sistema', 'ana', 'ação concluída', $s1);
$regra('vazia', 'ana', '   ');
$regra('nula', 'ana', null);
// Acima de 200 e poucas o PHP dá erro 500: a frase não cabe na auditoria dele. Aqui ela é cortada.
$regra('de 200 letras', 'ana', str_repeat('é', 200));
$regra('de 501 letras', 'ana', str_repeat('é', 501));
$regra('em sistema que não existe', 'ana', 'x', 99999);
$regra('sem poder editar', 'tudo', 'x');
$regra('sem poder ver', 'edu', 'x');
$regra('pelo arquivo do rastro', 'ana', '/srv/app/Pag7.php');
foreach (['situacao=todos', 'situacao=ignorados', ''] as $q) {
    [$regras, $r] = $erros($q);
}
// A tela em PHP não lê o rastro ao contar, e diz 0 na regra que cala pelo arquivo.
confere('manutenção: a lista de regras', array_map(fn ($l) => array_slice($l, 0, 4), $regras), array_map(fn ($x) => [$junto($x['padrao']), $x['regex'] ? 'regex' : 'texto', $junto($x['sistema'] ? $sistemas[$x['sistema']] : 'Todos'), str_contains($x['padrao'], 'Pag7') ? '0' : (string) $x['calados']], $r['regras']));
foreach ($db->query('SELECT id FROM teste.vigia_ignorados ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $n => $id) {
    $n || $tirar('sem poder editar', 'tudo', $id);
    $tirar("a regra $id", 'ana', $id);
}
$tirar('a que não existe', 'ana', 99999);
// A expressão do PHP lida pelo Rust: cada uma entra sozinha, e os mesmos erros têm de se calar.
$expressoes = ['/pedido \d+ não/', '/^PEDIDO/', '/encontrado$/', '/linha$/', '/linha\Z/', '/^segunda/', '/(?m)^segunda/', '/primeira.*segunda/', '/(?s)primeira.*segunda/', '/a{2,}/', '/a{2}{3}/', '/a**/', '/{2}/', '/{n}/', '/a{,3}/', '/a{2\}/', '/\bab?c\b/', '/[[:digit:]]+%/',
    '/[^\w\s]{2}/', '/(a)\1\1/', '/(?<!x)-y/', '/x(?=-)/', '/(?:cURL|curl) error (?P<n>\d+)/', '/\p{Lu}çã/', '/R\$ [\d.]+,\d\d/', '/C:\\\\pasta/', '/\/var\/log/', '/[\/]var/', '/\h{2}/', '/\t/', '/\x41/', '/\Q[42S22]\E/', '/(?i)AÇÃO/', '/(?-i)AÇÃO/', '/#hash/', '/~til/',
    '/[a-/', '/(aberta/', '/fecha)/', '/a++b/', '/(?>a+)b/', '/^$/', '/./', '/[]a]b/', '/\w+@\w+\.com(?!\.br)/', '/a/b/', '/\R/', '/[\w-]+_z/', '/\d(?#nota) /', '/é|ã/', '/\K/', '/\G/', '/x*+/', '/[a&&b]/', '/[[a]/', '/\//', '/\e/', '/\cA/', '/[\b]/', '/\N/', '/\y/', '/\_z/'];
foreach (['/(?|a|b)c/', '/\X/', '/(?1)(a)/'] as $x) {
    $r = pedir('POST', RUST.'/api/manutencao/ignorados', [...$quem, 'X-CSRF-TOKEN: '.$login['ana']['token'], 'Content-Type: application/json'], json_encode(['padrao' => $x]));
    confere("vigia: $x, que só o PHP entende, é recusada com aviso", 422, $r[0]);
}
$soEstas = ['vigia_erros', 'vigia_ignorados']; // são dezenas: a auditoria delas já foi conferida acima
foreach ($expressoes as $x) {
    $antes = (int) um('SELECT COUNT(*) FROM teste.vigia_ignorados');
    $regra($x, 'ana', $x);
    if ((int) um('SELECT COUNT(*) FROM teste.vigia_ignorados') > $antes) {
        $db->exec('DELETE FROM teste.vigia_ignorados');
        $db->exec('UPDATE teste.vigia_erros SET ignorado=0');
        copiar(['vigia_ignorados', 'vigia_erros']);
    }
}
$soEstas = null;
foreach (['', 'pagina=2', 'pagina=3', "sistema=$s2"] as $q) {
    $r = $ler('atualizacoes', $q);
    $php = array_map(fn ($a) => $junto(explode('Fechar', str_replace('Ver changelog', 'Fechar', $a->textContent))[0]), achar($ver('aba=atualizacoes&'.str_replace('pagina', 'page', $q)), '//article'));
    $php = array_map(fn ($t) => preg_replace('/(Enviadoem|Publicadoem|Importadode).*$/u', '', $t), $php);
    confere("manutenção: atualizações ($q), ".count($r['lista'])." de {$r['total']}", $php, array_map(fn ($a) => $junto($sistemas[$a['sistema']].date('d/m/Y', strtotime($a['data'])).($a['hora'] ? "às{$a['hora']}" : '').$a['versao'].($a['importado'] ? 'importado' : '').$a['titulo'].implode('', array_map(fn ($t) => "#{$t['id']}", $a['tarefas']))), $r['lista']));
}
$r = $ler('programadas');
usort($r, fn ($a, $b) => [$a['sistema'] === null, $sistemas[$a['sistema']] ?? '', $a['inicio']] <=> [$b['sistema'] === null, $sistemas[$b['sistema']] ?? '', $b['inicio']]);
$semana = ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'];
confere('manutenção: programadas, '.count($r), array_merge(...array_map(fn ($t) => array_map(fn ($l) => array_merge([preg_replace('/(acontecendoagora|(?<!termina)em\d|daqui|há).*$/u', '', $l[0])], array_slice($l, 1, 3)), $celulas($t)), achar($ver('aba=programadas'), '//table'))),
    array_map(fn ($p) => [$semana[date('w', $p['inicio'])].','.date('d/m/YH:i', $p['inicio']).'–'.date('H:i', $p['fim']).(date('Ymd', $p['inicio']) === date('Ymd', $p['fim']) ? '' : '(terminaem'.date('d/m', $p['fim']).')'), $junto($p['titulo'].$p['descricao']), $p['tarefa'] ? "#{$p['tarefa']['id']}" : '—', $junto(implode(', ', $p['pessoas']) ?: '—')], $r));
foreach ($login as $q => $l) {
    $n = pedir('GET', PHP_.'/manutencao', [$l['cookie']])[0];
    foreach (['erros', 'atualizacoes', 'programadas'] as $o) {
        confere("manutenção: $q lê $o ($n)", $n, pedir('GET', RUST."/api/manutencao/$o", [$l['cookie']])[0]);
    }
}

// ---- o funil de vendas -----------------------------------------------------------------------
const CAMPOS_DO_LEAD = ['revenda' => 'revenda_id', 'sistema' => 'sistema_id', 'interesse' => 'tipo_interesse', 'valor' => 'valor_estimado'];
$doPhp = function (array $d) {
    $s = [];
    foreach ($d as $k => $v) {
        $s[CAMPOS_DO_LEAD[$k] ?? $k] = $k === 'valor' && $v !== null ? number_format($v / 100, 2, '.', '') : $v;
    }

    return $s;
};
$lead = ['nome' => 'Padaria do Bairro', 'interesse' => 'saas'];
$cheio = ['nome' => '  Mercado Exemplo ', 'cpf_cnpj' => '12.345.678/0001-90', 'email' => 'contato@exemplo.com', 'telefone' => '(27) 99999-0000', 'revenda' => $revenda,
    'sistema' => $sis, 'interesse' => 'saas', 'origem' => 'Indicação', 'valor' => 129990, 'observacoes' => "Veio da feira.\nQuer começar logo.", 'proximo_passo' => 'Ligar na segunda'];
$cadastrar = function (string $nome, string $q, array $d) use ($simples, $doPhp, $ultimoEm) {
    $simples("funil: cadastrar $nome", $q, 'POST', '/leads', $doPhp($d), '/api/funil', $d);

    return $ultimoEm('leads');
};
// Lá vai o formulário inteiro; aqui, só o que mudou.
$corrigir = fn (string $nome, string $q, int $id, array $antes, array $muda) => $simples("funil: corrigir $nome", $q, 'PUT', "/leads/$id", $doPhp($muda + $antes), "/api/funil/$id", $muda);
$andar = fn (string $nome, string $q, int $id, string $para, ?string $motivo = null) => $simples("funil: mover $nome", $q, 'POST', "/leads/$id/mover", ['estagio' => $para, 'motivo_perda' => $motivo],
    "/api/funil/$id/mover", ['de' => um("SELECT estagio FROM teste.leads WHERE id=$id") ?: 'lead', 'para' => $para, 'motivo' => $motivo]);
$anotar = fn (string $nome, string $q, int $id, ?string $t) => $simples("funil: comentar $nome", $q, 'POST', "/leads/$id/comentarios", ['texto' => $t], "/api/funil/$id/comentarios", ['texto' => $t]);
$guardar = fn (string $nome, string $q, int $id, array $arq) => passo("funil: anexar $nome", $q, ['POST', "/leads/$id/anexos", [], $arq], ['POST', "/api/funil/$id/anexos", [], $arq]);

$l1 = $cadastrar('com o mínimo', 'ana', $lead);
$l2 = $cadastrar('com tudo', 'ana', $cheio);
$l3 = $cadastrar('de quem vende', 'vendas', ['nome' => 'Loja da Esquina', 'interesse' => 'site', 'valor' => 5, 'email' => 'loja@exemplo.com', 'sistema' => $sis] + $lead);
$l4 = $cadastrar('com valor zero', 'ana', ['valor' => 0, 'origem' => 'Outra feira'] + $lead);
$l5 = $cadastrar('de 255 letras', 'ana', ['nome' => str_repeat('ã', 255), 'interesse' => 'outro']);
$cadastrar('sem nome', 'ana', ['nome' => '  '] + $lead);
$cadastrar('com nome de 256 letras', 'ana', ['nome' => str_repeat('a', 256)] + $lead);
$cadastrar('sem interesse', 'ana', ['nome' => 'X']);
$cadastrar('com interesse que não existe', 'ana', ['interesse' => 'x'] + $lead);
$cadastrar('com e-mail torto', 'ana', ['email' => 'contato'] + $lead);
$cadastrar('com valor negativo', 'ana', ['valor' => -1] + $lead);
$cadastrar('com documento comprido', 'ana', ['cpf_cnpj' => str_repeat('1', 19)] + $lead);
$cadastrar('com telefone comprido', 'ana', ['telefone' => str_repeat('1', 31)] + $lead);
$cadastrar('com revenda que não existe', 'ana', ['revenda' => 99999] + $lead);
$cadastrar('com sistema que não existe', 'ana', ['sistema' => 99999] + $lead);
$cadastrar('sem poder incluir', 'tudo', $lead);
$cadastrar('sem ver o funil', 'edu', $lead);
$corrigir('o nome', 'ana', $l1, $lead, ['nome' => 'Padaria Nova']);
$corrigir('sem mudar nada', 'ana', $l2, $cheio, ['nome' => 'Mercado Exemplo']);
$corrigir('esvaziando campos', 'ana', $l2, $cheio, ['valor' => null, 'origem' => null, 'proximo_passo' => ' ', 'revenda' => null]);
$corrigir('de volta', 'ana', $l2, $cheio, ['valor' => 129990, 'origem' => 'Site', 'proximo_passo' => 'Mandar a proposta', 'revenda' => $revenda]);
$corrigir('sem nome', 'ana', $l2, $cheio, ['nome' => '']);
$corrigir('lead dos outros', 'vendas', $l2, $cheio, ['nome' => 'Y']);
$corrigir('sem poder editar', 'tudo', $l2, $cheio, ['nome' => 'Y']);
$corrigir('o que não existe', 'ana', 99999, $cheio, ['nome' => 'Y']);
foreach (['qualificacao', 'proposta', 'contrato', 'implantacao', 'proposta'] as $e) {
    $andar("para $e", 'ana', $l2, $e);
}
$andar('para perdido sem motivo', 'ana', $l1, 'perdido');
$andar('para perdido com motivo que não existe', 'ana', $l1, 'perdido', 'x');
$andar('para perdido', 'ana', $l1, 'perdido', 'preco');
$andar('de perdido para lead', 'ana', $l1, 'lead');
$andar('para estágio que não existe', 'ana', $l1, 'x');
$andar('lead dos outros', 'vendas', $l1, 'proposta');
$andar('sem poder editar', 'tudo', $l1, 'proposta');
$andar('o que não existe', 'ana', 99999, 'proposta');
$anotar('uma ligação', 'ana', $l2, " Combinado para sexta.\nEle liga. ");
$anotar('vazio', 'ana', $l2, '  ');
$anotar('com 2000 letras', 'ana', $l2, str_repeat('é', 2000));
$anotar('com 2001 letras', 'ana', $l2, str_repeat('é', 2001));
$anotar('lead dos outros', 'vendas', $l2, 'x');
$anotar('sem poder editar', 'tudo', $l2, 'x');
$anotar('o próprio', 'vendas', $l3, 'Gostou do site.');
$guardar('foto e contrato', 'ana', $l2, [['/srv/pequena.png', 'fachada da loja.png'], ['/srv/doc.pdf', 'contrato.pdf']]);
$guardar('um texto', 'vendas', $l3, [['/srv/nota.txt', 'nota.txt']]);
$guardar('um que mente o tipo', 'ana', $l2, [['/srv/falso.png', 'falso.png']]);
$guardar('quatro de uma vez', 'ana', $l2, array_fill(0, 4, ['/srv/pequena.png', 'p.png']));
$guardar('em lead dos outros', 'vendas', $l2, [['/srv/pequena.png', 'p.png']]);
$guardar('sem poder editar', 'tudo', $l2, [['/srv/pequena.png', 'p.png']]);
$x = $ultimoEm('lead_anexos');
$soltar = fn (string $nome, string $q, int $id) => $simples("funil: tirar anexo $nome", $q, 'DELETE', "/lead-anexos/$id", [], "/api/funil/anexos/$id", []);
foreach (['ana', 'tudo', 'vendas', 'edu'] as $q) {
    foreach ([$x, $x - 1, 99999] as $id) {
        $p = pedir('GET', PHP_."/lead-anexos/$id", [$login[$q]['cookie']]);
        $r = pedir('GET', RUST."/api/funil/anexos/$id", [$login[$q]['cookie']]);
        // Recusado é recusado: aqui, o que a pessoa não vê é 404, sem dizer que existe.
        confere("funil: $q abre o anexo $id ({$p[0]})", [$p[0] === 200, $p[0] === 200 ? md5($p[1]) : ''], [$r[0] === 200, $r[0] === 200 ? md5($r[1]) : '']);
    }
}
$soltar('sem poder editar', 'tudo', $x);
$soltar('dos outros', 'vendas', $x - 1);
$soltar('', 'ana', $x);
$soltar('já tirado', 'ana', $x);

// O que cada um vê, estágio por estágio, e os números de cima.
$db->exec("UPDATE teste.leads SET estagio_atualizado_em=DATE_SUB(NOW(), INTERVAL 169 HOUR) WHERE id=$l4");
$db->exec("UPDATE teste.leads SET estagio_atualizado_em=DATE_SUB(NOW(), INTERVAL 361 HOUR) WHERE id=$l5");
$db->exec('UPDATE teste.leads SET created_at=DATE_SUB(created_at, INTERVAL 10000 - id MINUTE)'); // criados no mesmo segundo não têm ordem certa
copiar(['leads']);
$olhar = function (string $q) use ($login, $junto) {
    $html = pedir('GET', PHP_.'/leads', [$login[$q]['cookie']])[1];
    $r = json_decode(pedir('GET', RUST.'/api/funil', [$login[$q]['cookie']])[1], true);
    $php = $rust = [];
    $real = fn ($c) => 'R$'.number_format($c / 100, 0, ',', '.');
    foreach ($r['estagios'] as $e) {
        $meus = array_values(array_filter($r['leads'], fn ($l) => $l['estagio'] === $e['chave']));
        $rust[] = $junto($e['rotulo']).count($meus).$real(array_sum(array_column($meus, 'valor'))).'emjogo';
        foreach ($meus as $l) {
            $dias = intdiv(time() - $l['desde'], 86400);
            $rust[] = $l['id'].$junto($l['nome']).(in_array($e['chave'], ['cliente_ativo', 'perdido']) ? '' : "{$dias}d").$junto(array_column($r['interesses'], 1, 0)[$l['interesse']].($l['origem'] ? "·{$l['origem']}" : '')).$real($l['valor'] ?? 0).$junto($l['revenda_nome'] ?? 'Venda direta');
        }
    }
    foreach (achar($html, '//section[@data-estagio]') as $s) {
        $php[] = $junto($s->getElementsByTagName('header')[0]->textContent);
        foreach ($s->getElementsByTagName('article') as $a) {
            $x = new DOMXPath($a->ownerDocument);
            $php[] = $a->getAttribute('data-lead').$junto(implode('', array_map(fn ($n) => $n->textContent, iterator_to_array($x->query('./div[1] | ./p | ./div[2]/span', $a)))));
        }
    }
    confere("funil: o que $q vê, ".count($r['leads']).' leads', $php, $rust);
    $soma = fn (array $quais) => array_values(array_filter($r['leads'], fn ($l) => in_array($l['estagio'], $quais)));
    [$ganhos, $perdidos, $n] = [$soma(['cliente_ativo']), $soma(['perdido']), count($r['leads'])];
    $abertos = array_filter($r['leads'], fn ($l) => ! in_array($l['estagio'], ['cliente_ativo', 'perdido']));
    $dinheiro = fn ($c) => 'R$'.number_format($c / 100, 2, ',', '.');
    preg_match_all('~data-kpi-valor[^>]*>([^<]+)<~', $html, $k);
    confere("funil: números de $q", array_map($junto, $k[1]), [number_format($n ? count($ganhos) / $n * 100 : 0, 1, ',', '.').'%', $dinheiro(array_sum(array_column($abertos, 'valor'))),
        $dinheiro($ganhos ? array_sum(array_column($ganhos, 'valor')) / count($ganhos) : 0), count($abertos).'/'.count($perdidos)]);
};
$andar('para perdido, de novo', 'ana', $l1, 'perdido', 'sem_retorno');
foreach (['ana', 'tudo', 'vendas'] as $q) {
    $olhar($q);
}
$andar('para cliente, com tudo preenchido', 'ana', $l2, 'cliente_ativo');
$andar('para cliente, de quem vende', 'vendas', $l3, 'cliente_ativo');
$andar('para cliente, com o mínimo', 'ana', $l4, 'cliente_ativo');
// Lá, o lead que volta e fecha de novo vira um segundo cliente; aqui, segue o mesmo.
$andar('de cliente para proposta', 'ana', $l2, 'proposta');
$antes = (int) um('SELECT COUNT(*) FROM rust.clientes');
$r = pedir('POST', RUST."/api/funil/$l2/mover", [$login['ana']['cookie'], 'X-CSRF-TOKEN: '.$login['ana']['token'], 'Content-Type: application/json'], '{"de":"proposta","para":"cliente_ativo"}');
confere('funil: quem já é cliente não vira outro', [200, $antes], [$r[0], (int) um('SELECT COUNT(*) FROM rust.clientes')]);
copiar(COMPARA);
$r = pedir('POST', RUST."/api/funil/$l2/mover", [$login['ana']['cookie'], 'X-CSRF-TOKEN: '.$login['ana']['token'], 'Content-Type: application/json'], '{"de":"lead","para":"contrato"}');
confere('funil: lead que alguém já moveu é recusado', 422, $r[0]);
$apagar = fn (string $nome, string $q, int $id) => $simples("funil: excluir $nome", $q, 'DELETE', "/leads/$id", [], "/api/funil/$id", []);
$apagar('sem poder', 'tudo', $l5);
$apagar('dos outros', 'vendas', $l5);
$apagar('', 'ana', $l5);
$apagar('já excluído', 'ana', $l5);
$apagar('o próprio', 'vendas', $l3);
$anotar('em lead excluído', 'ana', $l5, 'x');
$olhar('ana');
foreach ($login as $q => $l) {
    $n = pedir('GET', PHP_.'/leads', [$l['cookie']])[0];
    confere("funil: $q lê o funil ($n)", [$n, $n === 200], [pedir('GET', RUST.'/api/funil', [$l['cookie']])[0], pedir('GET', RUST.'/api/funil/porta', [$l['cookie']])[0] < 300]);
}

// ---- revendas e clientes ----------------------------------------------------------------------
// A chave como o Laravel a guarda: o Rust tem de abrir o que ele fechou.
$fechar = function (string $t) {
    $k = base64_decode(substr(getenv('APP_KEY'), 7));
    $iv = random_bytes(16);
    $v = openssl_encrypt($t, 'aes-256-cbc', $k, 0, $iv);
    $i = base64_encode($iv);

    return base64_encode(json_encode(['iv' => $i, 'value' => $v, 'mac' => hash_hmac('sha256', $i.$v, $k), 'tag' => '']));
};
$db->prepare("UPDATE teste.sistemas SET base_url='http://127.0.0.1:8004/', token=? WHERE id IN ($gym, $control)")->execute([$fechar('chave-de-teste')]);
$db->prepare("UPDATE teste.sistemas SET base_url='http://127.0.0.1:8004', token=? WHERE id=$jornada")->execute([$fechar('chave-errada')]);
$vinda = por('users', ['name' => 'Rui', 'email' => 'rui@teste.local', 'password' => 'x', 'ativo' => 1, 'primeiro_acesso' => 0, 'revenda_id' => $revenda]);
// Sem chave estrangeira aqui: o que era dos clientes de antes cairia no colo do primeiro cliente novo.
foreach ($doCliente as $t) {
    $db->exec("DELETE FROM teste.$t");
}
copiar(['sistemas', 'users', ...$doCliente]);
@unlink('/var/log/regras/contrato.txt');
$lerSessao = $lerDaSessao;

$revendaPhp = function (array $d) {
    foreach (['contato' => 'contato_nome', 'email' => 'contato_email', 'telefone' => 'contato_telefone', 'desde' => 'data_cadastro'] as $a => $b) {
        if (array_key_exists($a, $d)) {
            $d[$b] = $d[$a];
            unset($d[$a]);
        }
    }

    return $d + ['ativo' => false];
};
$abrirRevenda = function (string $nome, string $q, array $d) use ($simples, $revendaPhp, $ultimoEm) {
    $simples("revenda: cadastrar $nome", $q, 'POST', '/revendas', $revendaPhp($d), '/api/revendas', $d);

    return $ultimoEm('revendas');
};
$mudarRevenda = fn (string $nome, string $q, int $id, array $antes, array $muda) => $simples("revenda: corrigir $nome", $q, 'PUT', "/revendas/$id", $revendaPhp($muda + $antes), "/api/revendas/$id", $muda);
$norte = ['nome' => 'Revenda Norte', 'cnpj' => '11.222.333/0001-81', 'contato' => 'Lia', 'email' => 'lia@norte.exemplo', 'telefone' => '(27) 3333-0000', 'desde' => '2025-03-01', 'ativo' => true];
$r1 = $abrirRevenda('com tudo', 'ana', $norte);
$r2 = $abrirRevenda('só com o nome', 'ana', ['nome' => '  Revenda Leste ', 'ativo' => true]);
$abrirRevenda('sem nome', 'ana', ['nome' => ' ', 'ativo' => true]);
$abrirRevenda('com nome de 256 letras', 'ana', ['nome' => str_repeat('a', 256), 'ativo' => true]);
$abrirRevenda('com e-mail torto', 'ana', ['nome' => 'X', 'email' => 'x', 'ativo' => true]);
$abrirRevenda('com CNPJ de outra', 'ana', ['nome' => 'X', 'cnpj' => $norte['cnpj'], 'ativo' => true]);
$abrirRevenda('com CNPJ comprido', 'ana', ['nome' => 'X', 'cnpj' => str_repeat('1', 19), 'ativo' => true]);
$abrirRevenda('com telefone comprido', 'ana', ['nome' => 'X', 'telefone' => str_repeat('1', 31), 'ativo' => true]);
$abrirRevenda('sem poder incluir', 'tudo', ['nome' => 'X', 'ativo' => true]);
$abrirRevenda('sem ver revendas', 'edu', ['nome' => 'X', 'ativo' => true]);
$mudarRevenda('o contato', 'ana', $r1, $norte, ['contato' => 'Léo', 'email' => null]);
$mudarRevenda('sem mudar nada', 'ana', $r1, ['contato' => 'Léo', 'email' => null] + $norte, ['nome' => 'Revenda Norte']);
$mudarRevenda('para inativa', 'ana', $r2, ['nome' => 'Revenda Leste', 'ativo' => true], ['ativo' => false]);
$mudarRevenda('sem nome', 'ana', $r1, $norte, ['nome' => '']);
$mudarRevenda('sem poder', 'licencas', $r1, $norte, ['nome' => 'Y']);
$mudarRevenda('a que não existe', 'ana', 99999, $norte, ['nome' => 'Y']);

// O acesso da revenda: cria lá, cria a conta aqui e guarda o número que veio de lá.
$contas = ['name', 'email', 'revenda_id', 'ativo', 'primeiro_acesso', 'deleted_at'];
$acesso = function (string $nome, string $q, int $id, array $a) use ($simples, $db, $contas) {
    foreach (['users', 'perfil_user'] as $t) {
        foreach (['teste', 'rust'] as $b) {
            $db->exec("ALTER TABLE $b.$t AUTO_INCREMENT = 1");
        }
    }
    $simples("revenda: dar acesso $nome", $q, 'POST', "/revendas/$id/provisionar", ['nome_admin' => $a['nome'] ?? null, 'email_admin' => $a['email'] ?? null, 'senha_admin' => $a['senha'] ?? null], "/api/revendas/$id/provisionar", $a);
    $ver = fn (string $b) => array_map(fn ($l) => [...array_map(fn ($v) => normal($v), $l), password_verify($a['senha'] ?? '', $l['password'])] , $db->query('SELECT u.id, '.implode(', ', array_map(fn ($c) => "u.$c", $contas)).", u.password, (SELECT GROUP_CONCAT(perfil_id ORDER BY perfil_id) FROM $b.perfil_user WHERE user_id=u.id) AS perfis FROM $b.users u ORDER BY u.id DESC LIMIT 1")->fetchAll(PDO::FETCH_ASSOC));
    $sem = fn (array $l) => array_map(function ($x) { unset($x['password']); return $x; }, $l);
    confere("revenda: a conta depois de dar acesso $nome", $sem($ver('teste')), $sem($ver('rust')));
    copiar(['users', 'perfil_user']);
};
$dona = ['nome' => 'Lia Norte', 'email' => 'lia@norte.exemplo', 'senha' => bin2hex(random_bytes(6))];
$acesso('sem senha', 'ana', $r1, ['senha' => 'curta'] + $dona);
$acesso('sem nome', 'ana', $r1, ['nome' => ''] + $dona);
$acesso('com e-mail torto', 'ana', $r1, ['email' => 'lia'] + $dona);
$acesso('sem poder', 'tudo', $r1, $dona);
$acesso('', 'ana', $r1, $dona);
$acesso('de novo', 'ana', $r1, ['email' => 'outra@norte.exemplo'] + $dona);
$r3 = $abrirRevenda('que o sistema recusa', 'ana', ['nome' => 'Recusado Ltda', 'ativo' => true]);
$acesso('recusado do outro lado', 'ana', $r3, ['email' => 'zeca@exemplo.com'] + $dona);
$acesso('a quem já tem conta dela', 'ana', $revenda, ['email' => 'rui@teste.local'] + $dona);

$NOMES = ['revenda' => 'revenda_id', 'fantasia' => 'nome_fantasia', 'documento' => 'cpf_cnpj', 'vence_dia' => 'dia_vencimento', 'desde' => 'data_cadastro'];
$clientePhp = function (array $d) use ($NOMES) {
    $s = [];
    foreach ($d as $k => $v) {
        match ($k) {
            'pessoa_fisica' => $s['tipo_pessoa'] = $v ? 'PF' : 'PJ',
            'contrato' => $s['tipo_cliente'] = $v ? 'CONTRATO' : 'AVULSO',
            'boleto' => $s['forma_pagamento_recebimento'] = $v ? 'boleto' : 'faturado',
            'valor' => $s['valor_mensal'] = $v === null ? null : number_format($v / 100, 2, '.', ''),
            default => $s[$NOMES[$k] ?? $k] = $v,
        };
    }

    return $s;
};
$mail = fn (string $e, bool $p = false, bool $f = false) => ['email' => $e, 'principal' => $p, 'financeiro' => $f];
$fone = fn (string $t, bool $p = false) => ['telefone' => $t, 'principal' => $p];
$avulso = ['revenda' => $r1, 'pessoa_fisica' => false, 'razao_social' => 'Academia Exemplo Ltda', 'fantasia' => null, 'documento' => null, 'contrato' => false, 'valor' => null, 'vence_dia' => null, 'boleto' => false, 'nota_fiscal' => false, 'ativo' => true, 'desde' => null, 'emails' => [], 'telefones' => [], 'sistemas' => []];
$novoCliente = function (string $nome, string $q, array $d) use ($simples, $clientePhp, $ultimoEm, $avulso) {
    $d += $avulso;
    $simples("cliente: cadastrar $nome", $q, 'POST', '/clientes', $clientePhp($d), '/api/clientes', $d);

    return $ultimoEm('clientes');
};
// O PHP regrava os contatos em todo salvar; aqui eles vão junto para os números baterem.
$mudarCliente = function (string $nome, string $q, int $id, array $antes, array $muda) use ($simples, $clientePhp, $avulso) {
    $d = $muda + $antes + $avulso;
    $simples("cliente: corrigir $nome", $q, 'PUT', "/clientes/$id", $clientePhp($d), "/api/clientes/$id", $muda + ['emails' => $d['emails'], 'telefones' => $d['telefones']]);
};
$completo = ['razao_social' => 'Mercado Exemplo SA', 'fantasia' => 'Mercado Exemplo', 'documento' => '12.345.678/0001-90', 'contrato' => true, 'valor' => 19990, 'vence_dia' => 10, 'boleto' => true, 'nota_fiscal' => true, 'desde' => '2025-06-01',
    'cep' => '29100-000', 'logradouro' => 'Rua das Flores', 'numero' => '10', 'complemento' => 'Sala 2', 'bairro' => 'Centro', 'cidade' => 'Vila Velha', 'uf' => 'ES', 'inscricao_estadual' => '123', 'inscricao_municipal' => '456', 'observacoes' => "Ligar cedo.\nPrefere e-mail.",
    'emails' => [$mail('compras@exemplo.com'), $mail('contas@exemplo.com', true, true)], 'telefones' => [$fone('(27) 99999-0000'), $fone('(27) 3333-0000')], 'sistemas' => [$control, $home]];
$c1 = $novoCliente('com o mínimo', 'ana', []);
$c2 = $novoCliente('com tudo', 'ana', $completo);
$c3 = $novoCliente('pessoa física', 'ana', ['pessoa_fisica' => true, 'nome' => ' João de Teste ', 'razao_social' => null, 'documento' => '12345678909', 'desde' => '2026-01-02']);
$quemEntra = ['nome' => 'Bruno', 'email' => 'bruno@exemplo.com', 'senha' => bin2hex(random_bytes(6))];
$c4 = $novoCliente('que nasce no AlfaGym', 'ana', ['razao_social' => 'Academia Nova', 'cidade' => 'Serra', 'uf' => 'ES', 'telefones' => [$fone('(27) 98888-0000')], 'sistemas' => [$gym, $home], 'admins' => [$gym => $quemEntra]]);
$novoCliente('sem quem entre no AlfaGym', 'ana', ['razao_social' => 'Sem Admin', 'sistemas' => [$gym]]);
$novoCliente('com senha curta', 'ana', ['razao_social' => 'Senha Curta', 'sistemas' => [$gym], 'admins' => [$gym => ['senha' => '123'] + $quemEntra]]);
$novoCliente('que o AlfaGym recusa', 'ana', ['razao_social' => 'Recusado', 'sistemas' => [$gym], 'admins' => [$gym => $quemEntra]]);
$novoCliente('com o AlfaGym quebrado', 'ana', ['razao_social' => 'Quebrado', 'sistemas' => [$gym], 'admins' => [$gym => $quemEntra]]);
$novoCliente('com resposta de outra versão', 'ana', ['razao_social' => 'Torto', 'sistemas' => [$gym], 'admins' => [$gym => $quemEntra]]);
$novoCliente('de revenda sem acesso', 'ana', ['revenda' => $r2, 'razao_social' => 'Sem Âncora', 'sistemas' => [$gym], 'admins' => [$gym => $quemEntra]]);
$novoCliente('sem revenda', 'ana', ['revenda' => null]);
$novoCliente('sem razão social', 'ana', ['razao_social' => ' ']);
$novoCliente('contrato sem valor', 'ana', ['contrato' => true, 'vence_dia' => 5]);
$novoCliente('contrato sem dia', 'ana', ['contrato' => true, 'valor' => 100]);
$novoCliente('contrato no dia 29', 'ana', ['contrato' => true, 'valor' => 100, 'vence_dia' => 29]);
$novoCliente('com valor negativo', 'ana', ['contrato' => true, 'valor' => -100, 'vence_dia' => 5]);
$novoCliente('com documento de outro', 'ana', ['documento' => '12345678000190']);
$novoCliente('com e-mail torto', 'ana', ['emails' => [$mail('torto')]]);
$novoCliente('com bairro comprido', 'ana', ['bairro' => str_repeat('a', 101)]);
$novoCliente('com UF de três letras', 'ana', ['uf' => 'ESP']);
$novoCliente('com telefone comprido', 'ana', ['telefones' => [$fone(str_repeat('1', 31))]]);
$novoCliente('sem poder incluir', 'licencas', []);
$novoCliente('sem ver clientes', 'edu', []);
$mudarCliente('a cidade e o e-mail', 'ana', $c2, $completo, ['cidade' => 'Vitória', 'emails' => [$mail('compras@exemplo.com', false, true)]]);
$c2de = ['cidade' => 'Vitória', 'emails' => [$mail('compras@exemplo.com', false, true)], 'documento' => '12345678000190'] + $completo;
$mudarCliente('sem mudar nada', 'ana', $c2, $c2de, ['numero' => '10']);
$mudarCliente('o nome fantasia', 'ana', $c2, $c2de, ['fantasia' => null]);
$mudarCliente('para avulso', 'ana', $c2, ['fantasia' => null] + $c2de, ['contrato' => false, 'valor' => null, 'vence_dia' => null]);
$mudarCliente('de volta a contrato', 'ana', $c2, ['fantasia' => null] + $c2de, ['contrato' => true, 'valor' => 25000, 'vence_dia' => 28]);
$mudarCliente('para inativo', 'ana', $c1, [], ['ativo' => false]);
$mudarCliente('a revenda', 'ana', $c1, ['ativo' => false], ['revenda' => $r2]);
$mudarCliente('para pessoa física', 'ana', $c1, ['ativo' => false, 'revenda' => $r2], ['pessoa_fisica' => true, 'nome' => 'Maria de Teste']);
$mudarCliente('para o documento de outro', 'ana', $c1, ['ativo' => false, 'revenda' => $r2, 'pessoa_fisica' => true, 'nome' => 'Maria de Teste'], ['documento' => '12345678909']);
$mudarCliente('sem poder editar', 'licencas', $c2, $c2de, ['cidade' => 'Y']);
$mudarCliente('o que não existe', 'ana', 99999, $c2de, ['cidade' => 'Y']);

// Usar e deixar de usar um sistema: lá é a ficha inteira, aqui é um gesto.
$usos = function (string $nome, string $q, int $id, array $como, array $ficam, int $s, bool $usa) use ($simples, $clientePhp, $avulso) {
    $simples("cliente: $nome", $q, 'PUT', "/clientes/$id", $clientePhp(['sistemas' => $ficam] + $como + $avulso), "/api/clientes/$id/sistemas/$s", ['usa' => $usa]);
};
$maria = ['ativo' => false, 'revenda' => $r2, 'pessoa_fisica' => true, 'nome' => 'Maria de Teste'];
$usos('passa a usar um sistema', 'ana', $c1, $maria, [$home], $home, true);
$usos('passa a usar outro', 'ana', $c1, $maria, [$home, $control], $control, true);
$usos('deixa de usar', 'ana', $c1, $maria, [$control], $home, false);
$usos('deixa de usar o que já não usa', 'ana', $c1, $maria, [$control], $home, false);
$usos('volta a usar', 'ana', $c1, $maria, [$control, $home], $home, true);
$usos('troca sistema sem poder', 'licencas', $c1, $maria, [], $home, false);

$licenca = function (string $nome, string $q, int $c, int $s, string $gesto, ?string $tipo = null, ?int $valor = null, ?string $obs = null) use ($simples) {
    $simples("licença: $gesto $nome", $q, 'POST', "/clientes/$c/sistemas/$s/licenca/$gesto", $tipo ? ['tipo' => $tipo, 'valor' => $valor === null ? null : number_format($valor / 100, 2, '.', ''), 'obs' => $obs] : [],
        "/api/clientes/$c/licencas/$s", ['gesto' => $gesto] + ($tipo ? ['anual' => $tipo === 'anual', 'valor' => $valor, 'obs' => $obs] : []));
};
$db->exec("UPDATE teste.clientes SET revenda_id=$revenda WHERE id=$c4");
copiar(['clientes']);
$licenca('de quem ainda espera', 'ana', $c4, $gym, 'renovar', 'mensal', 9900);
$licenca('sem poder', 'tudo', $c4, $gym, 'liberar', 'mensal', 9900);
$licenca('com valor negativo', 'ana', $c4, $gym, 'liberar', 'mensal', -1);
$licenca('com observação comprida', 'ana', $c4, $gym, 'liberar', 'mensal', 1, str_repeat('a', 501));
$licenca('por mês', 'licencas', $c4, $gym, 'liberar', 'mensal', 9990, 'Combinado por telefone');
$licenca('de novo', 'ana', $c4, $gym, 'liberar', 'mensal', 9900);
$licenca('por mês', 'ana', $c4, $gym, 'renovar', 'mensal');
$licenca('por ano, que fica na fila', 'licencas', $c4, $gym, 'renovar', 'anual', 99900);
$licenca('o acesso', 'licencas', $c4, $gym, 'bloquear');
$licenca('o acesso', 'ana', $c4, $gym, 'desbloquear');
$licenca('sem poder', 'tudo', $c4, $gym, 'bloquear');
$licenca('de quem não tem licença', 'ana', $c2, $control, 'bloquear');
$licenca('de sistema que a Matriz não gerencia', 'ana', $c2, $home, 'renovar', 'mensal');
$licenca('de quem não usa o sistema', 'ana', $c3, $gym, 'renovar', 'mensal');
$licenca('de cliente que não existe', 'ana', 99999, $gym, 'bloquear');
$db->exec("INSERT INTO teste.cliente_sistema (cliente_id,sistema_id,ativo,status_saas,licenca_id_externo) VALUES ($c3,$jornada,1,'ativo','77')");
copiar(['cliente_sistema']);
$licenca('com a chave recusada', 'ana', $c3, $jornada, 'bloquear');
$db->exec("UPDATE teste.sistemas SET token=NULL WHERE id=$jornada");
copiar(['sistemas']);
$licenca('de sistema sem chave', 'ana', $c3, $jornada, 'bloquear');

$pedidos = ['php' => [], 'rust' => []];
foreach (file('/var/log/regras/contrato.txt') as $l) {
    [$de, $m, $onde, $chave, $corpo] = json_decode($l, true);
    // O PHP manda o valor como o texto do formulário; o Rust, como número.
    if (isset($corpo['valor'])) {
        $corpo['valor'] = (float) $corpo['valor'];
    }
    ksort($corpo);
    $pedidos[$de][] = [$m, rawurldecode($onde), $chave, $corpo];
}
confere('contrato: os '.count($pedidos['php']).' pedidos aos outros sistemas', $pedidos['php'], $pedidos['rust']);
// O endereço errado não pode deixar nada gravado, nem a senha de ninguém pode ficar por aqui.
$guardado = json_encode($db->query('SELECT alteracoes FROM rust.auditorias')->fetchAll(PDO::FETCH_COLUMN));
confere('contrato: nenhuma senha na auditoria', false, str_contains($guardado, $dona['senha']) || str_contains($guardado, $quemEntra['senha']) || str_contains($guardado, '$2y$'));

// O que cada um lê: licenças em todos os estados, cobranças em todos os estados, e quem não usa nada.
$db->exec('DELETE FROM teste.cobrancas');
$mes = date('Y-m');
$passado = date('Y-m', strtotime('first day of last month'));
$cobrar = fn (?int $r, ?int $c, string $tipo, string $valor, string $comp, string $status, string $vence) => por('cobrancas', ['revenda_id' => $r, 'cliente_id' => $c, 'tipo' => $tipo, 'valor' => $valor, 'competencia' => $comp, 'status' => $status, 'data_vencimento' => $vence, 'descricao' => 'x']);
$ontem = date('Y-m-d', strtotime('-1 day'));
$cobrar($r1, $c2, 'direta', '500.00', $mes, 'pendente', date('Y-m-d', strtotime('-12 days')));
$cobrar($r1, $c2, 'direta', '450.00', $passado, 'pago', $ontem);
$cobrar($r1, null, 'locacao_sistema', '1000.55', $mes, 'pago', $ontem);
$cobrar($r1, null, 'avulsa', '77.00', $mes, 'pendente', $ontem);
$cobrar($r1, null, 'direta', '88.00', $mes, 'cancelado', $ontem);
$cobrar($revenda, $c4, 'direta', '120.00', $mes, 'pendente', date('Y-m-d'));
$cobrar($revenda, null, 'direta', '240.00', $passado, 'pago', $ontem);
$cobrar(null, $c3, 'direta', '60.00', $mes, 'pago', $ontem);
$db->exec('DELETE FROM teste.cliente_sistema');
$quando = fn (int $n) => date('Y-m-d', strtotime("$n days"));
foreach ([[$c2, $gym, 'ativo', $quando(-1), 1, 100], [$c2, $control, 'ativo', $quando(0), 1, 50.5], [$c2, $home, null, null, 1, null], [$c2, $jornada, 'bloqueado', $quando(90), 1, 30],
    [$c1, $gym, 'ativo', $quando(15), 1, 10], [$c1, $control, 'ativo', $quando(16), 1, 20], [$c3, $gym, 'pendente', null, 0, null], [$c3, $control, 'ativo', null, 0, 5], [$c4, $gym, 'ativo', null, 1, 70]] as [$c, $s, $st, $fim, $at, $v]) {
    por('cliente_sistema', ['cliente_id' => $c, 'sistema_id' => $s, 'status_saas' => $st, 'licenca_fim_em' => $fim, 'ativo' => $at, 'licenca_valor' => $v, 'plano' => $st ? 'mensal' : null]);
}
copiar(['cobrancas', 'cliente_sistema']);
$sistemaNome = $db->query('SELECT id, nome FROM teste.sistemas')->fetchAll(PDO::FETCH_KEY_PAIR);
$real = fn (?int $c) => 'R$'.number_format(($c ?? 0) / 100, 2, ',', '.');
$colunas = fn (DOMElement $tr) => array_map(fn ($td) => $junto($td->textContent), array_values(array_filter(iterator_to_array($tr->childNodes), fn ($n) => $n->nodeName === 'td')));
foreach (['ana', 'licencas'] as $q) {
    [$s, $corpo] = pedir('GET', RUST.'/api/carteira', [$login[$q]['cookie']]);
    $r = json_decode($corpo, true);
    $php = array_map(fn ($tr) => array_slice($colunas($tr), 0, 6), achar(pedir('GET', PHP_.'/revendas?ordem=nome', [$login[$q]['cookie']])[1], '//table//tbody/tr'));
    $rust = [];
    foreach ($r['revendas'] as $v) {
        $antes = $v['mensal_antes'];
        $delta = $antes > 0 ? ($v['mensal'] >= $antes ? '+' : '−').number_format(abs(($v['mensal'] - $antes) / $antes * 100), 1, ',', '.').'%vsmêsanterior' : '';
        $nomes = array_map(fn ($s) => $sistemaNome[$s], $v['sistemas']);
        $rust[$v['nome']] = [$junto($v['nome'].($v['cnpj'] ?? 'sem CNPJ')), $junto(($v['contato'] ?? '—').($v['email'] ?? $v['telefone'] ?? 'sem contato')), $v['clientes'].number_format($v['clientes'] / max($r['base'], 1) * 100).'%dabase',
            $real($v['mensal']).$delta, $nomes, ($v['ativo'] ? 'Ativa' : 'Inativa').($v['em_atraso'] ? $v['em_atraso'].'ematraso' : '')];
    }
    ksort($rust);
    // O PHP corta a lista de sistemas em três e não garante a ordem: basta cada nome estar lá.
    foreach (array_values($rust) as $i => $l) {
        $rust[$i] = $l;
        $rust[$i][4] = $php[$i][4] ?? '';
        foreach (array_slice($l[4], 0, count($l[4]) > 3 ? 0 : 3) as $n) {
            str_contains($php[$i][4] ?? '', $n) || $rust[$i][4] .= " falta $n";
        }
    }
    confere("carteira: as revendas que $q vê", $php, array_values(array_filter($rust, 'is_int', ARRAY_FILTER_USE_KEY)));

    $php = array_map(fn ($tr) => array_slice($colunas($tr), 1, 6), achar(pedir('GET', PHP_.'/clientes', [$login[$q]['cookie']])[1], '//table//tbody/tr'));
    $rotulos = ['suspensa' => 'suspensa', 'vencida' => 'vencida', 'vencendo' => 'vencendo', 'pendente' => 'pendente', 'ativa' => 'ativa'];
    $rust = [];
    foreach ($r['clientes'] as $c) {
        $usa = array_values(array_filter($c['sistemas'], fn ($u) => $u['ativo'] || $u['licenca'] === 'pendente'));
        $com = array_values(array_filter($usa, fn ($u) => $u['licenca'] !== 'sem_licenca'));
        $sem = array_values(array_filter($usa, fn ($u) => $u['licenca'] === 'sem_licenca'));
        $txt = $usa ? '' : 'nenhum';
        foreach (array_slice($com, 0, 2) as $u) {
            $txt .= $rotulos[$u['licenca']].$sistemaNome[$u['sistema']].$u['plano'].($u['fim'] ? 'até'.date('d/m/Y', strtotime($u['fim'])) : '');
        }
        $txt .= count($com) > 2 ? '+'.(count($com) - 2) : '';
        $txt .= implode('', array_map(fn ($u) => $sistemaNome[$u['sistema']], array_slice($sem, 0, 2)));
        $valores = array_filter(array_column($usa, 'valor'), fn ($v) => $v !== null);
        $rust[] = [$junto(($c['revenda_nome'] ?? 'Sem revenda').($c['cidade'] ? "{$c['cidade']}/{$c['uf']}" : 'sem praça')), $txt, ($valores ? $real(array_sum($valores)) : '—').(count($valores) > 1 ? count($valores).'sistemas' : ''),
            $real($c['valor']).($c['contrato'] ? "contratodia{$c['vence_dia']}" : 'avulso'), match ($c['pagamento']) { 'atrasado' => "Atrasado{$c['dias_de_atraso']}d", 'em_dia' => 'Emdia', default => 'Semcobrança' }, $c['ativo'] ? 'Ativo' : 'Inativo'];
    }
    confere("carteira: os clientes que $q vê", $php, $rust);
}
$tirar = fn (string $nome, string $q, string $qual, int $id) => $simples("$qual: remover $nome", $q, 'DELETE', "/{$qual}s/$id", [], "/api/{$qual}s/$id", []);
$tirar('sem poder', 'licencas', 'cliente', $c1);
$tirar('', 'ana', 'cliente', $c1);
$tirar('já removido', 'ana', 'cliente', $c1);
$tirar('sem poder', 'tudo', 'revenda', $r1);
$tirar('com clientes', 'ana', 'revenda', $r1);
$tirar('já removida', 'ana', 'revenda', $r1);
$novoCliente('com o documento de um removido', 'ana', ['razao_social' => 'Outro', 'revenda' => $revenda, 'documento' => '98765432000198']);
foreach ($login as $q => $l) {
    foreach (['revendas', 'clientes'] as $t) {
        $n = pedir('GET', PHP_."/$t", [$l['cookie']])[0];
        confere("carteira: $q abre $t ($n)", $n === 200, pedir('GET', RUST."/api/$t/porta", [$l['cookie']])[0] < 300);
    }
}

// ---- produtos -------------------------------------------------------------------------------
$perfil('catalogo', ['tarefas', 'sistemas']);
$login['catalogo'] = entrar('catalogo@teste.local', $senha);
$db->exec('DELETE FROM teste.auditorias');
foreach (['precos_atacado', 'cliente_modulo', 'modulos', ...$doCliente] as $t) {
    $db->exec("DELETE FROM teste.$t");
}
$db->exec("DELETE FROM teste.revendas WHERE nome <> 'Revenda Sul'");
$leste = por('revendas', ['nome' => 'Revenda Leste', 'ativo' => 1]);
$hoje = date('Y-m-d');
$dias = fn (int $n) => date('Y-m-d', strtotime("$n days"));
$tier($gym, null, 'Start', '99.90', 3, null, 3, 1);
$tier($gym, null, 'Growth', '249.00', 5, null, 5, 2);
$tier($gym, $leste, 'Por cliente', '0', 0, '33.33', null, 0);
$tier($control, null, 'Vencido', '10', null, null, null, 1, '2020-01-01', $dias(-1));
$tier($control, null, 'Até hoje', '80.00', 2, '19.95', null, 2, '2026-01-01', $hoje);
$tier($control, null, 'Futuro', '1', null, null, null, 0, $dias(1));
$tier($jornada, null, 'Start', '50', 1, null, 1, 1); // ninguém cabe
$tier($jornada, null, 'Start', '70', 4, null, 4, 0, '2026-02-01'); // o mesmo nome, antes na fila
$usos = [[$revenda, 4, $gym], [$leste, 3, $gym], [null, 2, $gym], [$revenda, 7, $control], [$leste, 1, $control], [$revenda, 9, $jornada], [$leste, 2, $jornada], [$revenda, 2, $home]];
$i = 0;
foreach ($usos as [$r, $n, $s]) {
    while ($n--) {
        $i++;
        $c = por('clientes', ['nome' => "C$i", 'revenda_id' => $r, 'ativo' => $i % 7 ? 1 : 0, 'deleted_at' => $i % 11 ? null : date('Y-m-d H:i:s')]);
        por('cliente_sistema', ['cliente_id' => $c, 'sistema_id' => $s, 'ativo' => $i % 5 ? 1 : 0]);
        if ($s === $control) {
            $m ??= [por('modulos', ['sistema_id' => $control, 'codigo' => 'a', 'nome' => 'A']), por('modulos', ['sistema_id' => $control, 'codigo' => 'b', 'nome' => 'B']), por('modulos', ['sistema_id' => $control, 'codigo' => 'c', 'nome' => 'C'])];
            por('cliente_modulo', ['cliente_id' => $c, 'modulo_id' => $m[$i % 2], 'status' => $i % 4 ? 'ativo' : 'cancelado', 'valor_mensal' => 10.55 + $i, 'data_inicio' => $i % 3 ? '2026-01-01' : $dias(40), 'data_fim' => $i % 6 ? null : '2026-02-01']);
        }
    }
}
copiar([...COPIA, ...COMPARA]);
$verProdutos = function (string $quando) use ($login, $junto) {
    $html = pedir('GET', PHP_.'/produtos', [$login['ana']['cookie']])[1];
    $internos = pedir('GET', PHP_.'/produtos?aba=internos', [$login['ana']['cookie']])[1];
    $r = json_decode(pedir('GET', RUST.'/api/produtos', [$login['ana']['cookie']])[1], true);
    $real = fn ($c) => 'R$'.number_format($c / 100, 2, ',', '.');
    $lista = array_values(array_filter($r['sistemas'], fn ($s) => $s['natureza'] === 'produto'));
    usort($lista, fn ($a, $b) => [$b['mensal'], $a['nome']] <=> [$a['mensal'], $b['nome']]);
    $total = array_sum(array_column($lista, 'mensal'));
    $php = [];
    foreach (achar($html, '(//table)[1]//tbody/tr') as $tr) {
        $t = array_map(fn ($td) => $junto($td->textContent), iterator_to_array($tr->getElementsByTagName('td')));
        // O nome vem com versão e responsável; das outras, só os números que a tela mostra.
        $php[] = [preg_match('~^R\$[\d.]+,\d\d~', $t[1], $v) ? $v[0] : $t[1], $t[2], (string) (int) str_replace('.', '', $t[3]), $t[4], preg_match('~^[\d,]+%~', $t[5], $v) ? $v[0] : $t[5], str_contains(mb_strtolower($tr->textContent), 'sem tier')];
    }
    $rust = array_map(fn ($s) => [$real($s['mensal']), $real($s['mensal'] * 12), (string) $s['clientes'], $real($s['clientes'] ? round($s['mensal'] / $s['clientes'], 0) : 0),
        number_format($s['clientes'] + $s['cancelados'] ? $s['cancelados'] / ($s['clientes'] + $s['cancelados']) * 100 : 0, 1, ',', '.').'%', $s['sem_preco']], $lista);
    confere("produtos: a lista $quando", $php, $rust);
    preg_match_all('~R\$ [\d.,]+~u', $html, $v);
    $licencas = array_sum(array_column(array_filter($lista, fn ($s) => $s['ativo']), 'clientes'));
    $texto = $junto(strip_tags(explode('<table', $html)[0]));
    foreach (['receita' => $real($total), 'preço médio' => $real($licencas ? round($total / $licencas) : 0)] as $n => $q) {
        confere("produtos: $n de cima $quando ($q)", true, str_contains($texto, $q));
    }
    $nomes = [];
    foreach (achar($internos, '(//table)[1]//tbody/tr') as $tr) {
        $t = array_map(fn ($td) => $junto($td->textContent), iterator_to_array($tr->getElementsByTagName('td')));
        if (! isset($t[3]) || ! $tr->getElementsByTagName('span')->length) {
            continue;
        }
        $nomes[] = [$junto($tr->getElementsByTagName('span')[0]->textContent), (int) preg_replace('~\D~', '', $t[3])];
    }
    confere("produtos: internos e tarefas em aberto $quando", $nomes, array_map(fn ($s) => [$junto($s['nome']), $s['tarefas']], array_values(array_filter($r['sistemas'], fn ($s) => $s['natureza'] === 'interno'))));
};
$verProdutos('com preços de todo jeito');

$sistemaPhp = function (array $d) {
    foreach (['unidade' => 'unidade_cobranca', 'desde' => 'data_cadastro', 'chave' => 'token'] as $a => $b) {
        if (array_key_exists($a, $d)) {
            $d[$b] = $d[$a];
            unset($d[$a]);
        }
    }

    return $d;
};
$novoSistema = function (string $nome, string $q, array $d) use ($simples, $sistemaPhp, $ultimoEm) {
    $simples("produto: cadastrar $nome", $q, 'POST', '/sistemas', $sistemaPhp($d) + ['ativo' => true], '/api/produtos', $d);

    return $ultimoEm('sistemas');
};
$mudarSistema = fn (string $nome, string $q, int $id, array $antes, array $muda) => $simples("produto: mudar $nome", $q, 'PUT', "/sistemas/$id", $sistemaPhp($muda + $antes), "/api/produtos/$id", $muda);
$cheio = ['nome' => 'Álbum & Café São João', 'natureza' => 'produto', 'categoria' => 'saas', 'unidade' => 'loja ativa', 'versao' => 'v1.2', 'responsavel' => 'Léo', 'base_url' => 'https://api.loja.exemplo.com.br', 'url_acesso' => 'http://loja.exemplo.com.br', 'chave' => 'segredo-um', 'desde' => '2026-03-04'];
$s1 = $novoSistema('com tudo', 'ana', $cheio);
$s2 = $novoSistema('interno, com o resto do produto preenchido', 'ana', ['natureza' => 'interno'] + $cheio);
$novoSistema('com identificador escolhido', 'ana', ['slug' => 'Meu_id-1', 'nome' => 'Outro', 'natureza' => 'interno']);
$novoSistema('com identificador de outro', 'ana', ['slug' => 'alfagym', 'nome' => 'Outro', 'natureza' => 'interno']);
$novoSistema('com acento no identificador', 'ana', ['slug' => 'café', 'nome' => 'Outro', 'natureza' => 'interno']);
$novoSistema('só com símbolos no nome', 'ana', ['nome' => '!!!', 'natureza' => 'interno']);
$novoSistema('sem nome', 'ana', ['nome' => ' '] + $cheio);
$novoSistema('sem natureza', 'ana', ['nome' => 'X']);
$novoSistema('com natureza inventada', 'ana', ['natureza' => 'x'] + $cheio);
$novoSistema('produto sem categoria', 'ana', ['categoria' => null] + $cheio);
$novoSistema('produto com categoria inventada', 'ana', ['categoria' => 'erp'] + $cheio);
$novoSistema('produto sem unidade', 'ana', ['unidade' => ''] + $cheio);
$novoSistema('com nome de 256 letras', 'ana', ['nome' => str_repeat('a', 256)] + $cheio);
foreach (['http://api.exemplo.com.br', 'https://localhost/x', 'https://127.0.0.1', 'https://10.0.0.8:8080/x', 'https://192.168.0.4', 'https://169.254.1.1', 'nada', 'ftp://x.exemplo'] as $u) {
    $novoSistema("com a API em $u", 'ana', ['base_url' => $u] + $cheio);
}
$novoSistema('com link de acesso torto', 'ana', ['url_acesso' => 'javascript:alert(1)'] + $cheio);
$novoSistema('com data torta', 'ana', ['desde' => '2026-02-31'] + $cheio);
$novoSistema('sem poder', 'catalogo', $cheio);
$novoSistema('sem ver produtos', 'edu', $cheio);
$base = ['ativo' => true, 'categoria' => 'saas', 'unidade' => 'loja ativa'];
$mudarSistema('o nome e a versão', 'ana', $s1, $base, ['nome' => 'Café', 'versao' => 'v2']);
$mudarSistema('sem mudar nada', 'ana', $s1, $base, ['nome' => 'Café']);
$mudarSistema('esvaziando', 'ana', $s1, $base, ['versao' => null, 'responsavel' => '', 'desde' => null, 'url_acesso' => null]);
$mudarSistema('categoria e unidade', 'ana', $s1, $base, ['categoria' => 'crm', 'unidade' => 'licença']);
$base = ['ativo' => true, 'categoria' => 'crm', 'unidade' => 'licença'];
$mudarSistema('a chave', 'ana', $s1, $base, ['chave' => 'segredo-dois']);
$mudarSistema('com a chave em branco', 'ana', $s1, $base, ['chave' => '', 'versao' => 'v3']);
$mudarSistema('para inativo', 'ana', $s1, $base, ['ativo' => false]);
$mudarSistema('para ativo', 'ana', $s1, $base, ['ativo' => true]);
$mudarSistema('com nome vazio', 'ana', $s1, $base, ['nome' => '']);
$mudarSistema('com unidade vazia', 'ana', $s1, $base, ['unidade' => '']);
$mudarSistema('com API interna', 'ana', $s1, $base, ['base_url' => 'https://127.0.0.1/']);
$mudarSistema('para interno', 'ana', $s1, $base, ['natureza' => 'interno']);
$mudarSistema('para produto sem unidade', 'ana', $s1, ['ativo' => true], ['natureza' => 'produto', 'categoria' => 'saas']);
$mudarSistema('para produto', 'ana', $s1, ['ativo' => true], ['natureza' => 'produto', 'categoria' => 'saas', 'unidade' => 'loja']);
$mudarSistema('para interno, com cliente e preço', 'ana', $gym, ['ativo' => true, 'categoria' => 'saas', 'unidade' => 'x'], ['natureza' => 'interno']);
$mudarSistema('sem poder', 'catalogo', $s1, $base, ['nome' => 'Y']);
$mudarSistema('o que não existe', 'ana', 99999, $base, ['nome' => 'Y']);

$novoTier = function (string $nome, string $q, int $s, array $d) use ($simples, $ultimoEm) {
    $real = fn ($c) => $c === null ? null : number_format($c / 100, 2, '.', '');
    // Lá, o preço de uma revenda ia para o fim da fila e nunca valia: aqui ele nasce na frente.
    $php = ['nome' => $d['nome'] ?? null, 'revenda_id' => $d['revenda'] ?? null, 'preco_base' => $real($d['base'] ?? null), 'unidades_inclusas' => $d['inclusas'] ?? null, 'valor_excedente_unidade' => $real($d['excedente'] ?? null),
        'limite_unidades' => $d['limite'] ?? null, 'vigencia_inicio' => $d['inicio'] ?? null, 'vigencia_fim' => $d['fim'] ?? null] + (isset($d['revenda']) ? ['ordem' => 0] : []);
    $simples("preço: cadastrar $nome", $q, 'POST', "/sistemas/$s/precos", $php, "/api/produtos/$s/precos", $d);

    return $ultimoEm('precos_atacado');
};
$fechado = ['nome' => 'Start', 'base' => 9990, 'inclusas' => 10, 'limite' => 10, 'inicio' => '2026-01-01'];
$t1 = $novoTier('fechado', 'ana', $s1, $fechado);
$t2 = $novoTier('por unidade', 'ana', $s1, ['nome' => 'Unidade', 'base' => 0, 'inclusas' => 0, 'excedente' => 250, 'inicio' => '2026-01-01', 'fim' => '2099-01-01']);
$novoTier('com excedente', 'ana', $home, ['nome' => 'Misto', 'base' => 10000, 'inclusas' => 1, 'excedente' => 1505, 'inicio' => '2026-01-01']);
$novoTier('de uma revenda', 'ana', $s1, ['revenda' => $leste] + $fechado);
$novoTier('de revenda que não existe', 'ana', $s1, ['revenda' => 99999] + $fechado);
$novoTier('sem nome', 'ana', $s1, ['nome' => ' '] + $fechado);
$novoTier('sem preço', 'ana', $s1, ['base' => null] + $fechado);
$novoTier('com preço negativo', 'ana', $s1, ['base' => -1] + $fechado);
$novoTier('com limite zero', 'ana', $s1, ['limite' => 0] + $fechado);
$novoTier('sem começo', 'ana', $s1, ['inicio' => null] + $fechado);
$novoTier('que acaba antes de começar', 'ana', $s1, ['fim' => '2025-12-31'] + $fechado);
$novoTier('sem poder', 'catalogo', $s1, $fechado);
$verProdutos('depois de mexer');
$tirarTier = fn (string $nome, string $q, int $s, int $id) => $simples("preço: remover $nome", $q, 'DELETE', "/precos/$id", [], "/api/produtos/$s/precos/$id", []);
$tirarTier('sem poder', 'catalogo', $s1, $t1);
$tirarTier('', 'ana', $s1, $t1);
$tirarTier('já removido', 'ana', $s1, $t1);
$verProdutos('depois de tirar um preço');
// O ícone: o mesmo arquivo, no mesmo lugar.
$slug = um("SELECT slug FROM teste.sistemas WHERE id=$s1");
$icone = function (string $nome, ?string $arquivo, string $tipo) use ($login, $s1, $slug, $base) {
    $cab = [$login['ana']['cookie'], 'X-CSRF-TOKEN: '.$login['ana']['token'], 'Accept: application/json'];
    $p = pedir('POST', PHP_."/sistemas/$s1", $cab, ['_method' => 'PUT', 'ativo' => 1, 'categoria' => 'saas', 'unidade_cobranca' => 'loja'] + ($arquivo ? ['marca' => new CURLFile($arquivo, $tipo, basename($arquivo))] : ['remover_marca' => 1]));
    $r = pedir($arquivo ? 'PUT' : 'DELETE', RUST."/api/produtos/$s1/icone", [...$cab, "Content-Type: $tipo"], $arquivo ? file_get_contents($arquivo) : '');
    $ver = fn (string $raiz) => array_map(fn ($f) => basename($f).' '.md5_file($f), glob("$raiz/marcas/$slug.*"));
    confere("produto: ícone $nome ({$r[0]})", [$p[0] < 400, $ver('/srv/app/storage/app/public')], [$r[0] < 400, $ver('/srv/anexos-rust')]);
};
$i = imagecreatetruecolor(64, 64);
imagepng($i, '/srv/icone.png');
imagejpeg($i, '/srv/icone.jpg');
file_put_contents('/srv/icone.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>1</script></svg>');
$icone('em PNG', '/srv/icone.png', 'image/png');
$icone('trocado por JPG', '/srv/icone.jpg', 'image/jpeg');
$icone('em SVG', '/srv/icone.svg', 'image/svg+xml');
$icone('que mente o tipo', '/srv/falso.png', 'image/png');
$icone('removido', null, 'image/png');
foreach ($login as $q => $l) {
    $n = pedir('GET', PHP_.'/produtos', [$l['cookie']])[0];
    confere("produtos: $q abre ($n)", [$n, $n === 200], [pedir('GET', RUST.'/api/produtos', [$l['cookie']])[0], pedir('GET', RUST.'/api/produtos/porta', [$l['cookie']])[0] < 300]);
}

// ---- projetos -------------------------------------------------------------------------------
// A tela mudou de desenho, mas os números que as duas mostram têm de bater.
projetos:
foreach ([[$gym, 'em_desenvolvimento', null], [$gym, 'em_staging', '2026-01-02'], [$gym, 'concluida', null], [$gym, 'concluida', null], [$gym, 'cancelada', null], [$control, 'em_producao', null], [$control, 'backlog', '2026-01-02'], [$control, 'concluida', null]] as $i => [$s, $e, $prazo]) {
    $t = por('tarefas', ['titulo' => "Projeto $i", 'tipo' => 'operacional', 'prioridade' => 'media', 'status' => $e, 'criado_por_id' => $ana, 'sistema_id' => $s, 'prazo' => $prazo, 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00']);
    por('tarefa_eventos', ['tarefa_id' => $t, 'user_id' => $ana, 'para_status' => $e, 'entrou_em' => '2026-01-01 10:00:00']);
}
copiar(['tarefas', 'tarefa_eventos', 'sistemas']);
sleep(3); // O quadro do Rust olha o banco de tempos em tempos.
$html = pedir('GET', PHP_.'/vixcard/projetos', [$login['ana']['cookie']])[1];
$q = json_decode(pedir('GET', RUST.'/api/quadro', [$login['ana']['cookie']])[1], true);
$p = json_decode(pedir('GET', RUST.'/api/projetos', [$login['ana']['cookie']])[1], true);
$nomes = array_column($q['sistemas'], 'nome', 'id');
$php = $rust = [];
foreach (achar($html, '//h2/ancestor::a[1]') as $a) {
    preg_match('~(\d+)/\d+ concluídas~u', $limpo($a), $m);
    $php[$limpo($a->getElementsByTagName('h2')[0])] = (int) $m[1];
}
foreach ($p['projetos'] as $x) {
    $rust[$nomes[$x['id']]] = $x['concluidas'];
}
ksort($php);
ksort($rust);
confere('projetos: concluídas de cada um dos '.count($php), $php, $rust);
$dela = array_filter($q['tarefas'], fn ($t) => isset($t['sistema']) && in_array($t['sistema'], array_column($p['projetos'], 'id'), true));
$andando = count(array_filter($dela, fn ($t) => in_array($t['etapa'], ['em_desenvolvimento', 'em_revisao', 'em_staging', 'em_producao'], true)));
// O PHP tira da conta a primeira tarefa do sistema, se ela ainda está na fila.
$maes = array_column($db->query("SELECT MIN(id) id FROM teste.tarefas WHERE tarefa_pai_id IS NULL AND deleted_at IS NULL AND arquivada_em IS NULL AND status<>'cancelada' GROUP BY sistema_id")->fetchAll(PDO::FETCH_ASSOC), 'id');
$vencidas = count(array_filter($dela, fn ($t) => isset($t['prazo']) && $t['prazo'] < date('Y-m-d') && ! (in_array($t['id'], array_map(intval(...), $maes), true) && in_array($t['etapa'], ['aberta', 'backlog'], true))));
$topo = [];
foreach (achar($html, '//p[contains(@class,"text-[21px]")]') as $n) {
    $topo[] = (int) $limpo($n);
}
confere("projetos: quantos, andando e com prazo vencido (".implode(', ', array_slice($topo, 0, 3)).')', array_slice($topo, 0, 3), [count($p['projetos']), $andando, $vencidas]);
foreach ($login as $n => $l) {
    $s = pedir('GET', PHP_.'/vixcard/projetos', [$l['cookie']])[0];
    confere("projetos: $n abre ($s)", [$s, $s === 200], [pedir('GET', RUST.'/api/projetos', [$l['cookie']])[0], pedir('GET', RUST.'/api/projetos/porta', [$l['cookie']])[0] < 300]);
}
if (getenv('SO') === 'projetos') {
    exit($falhas ? 1 : 0);
}

// ---- faturamento ----------------------------------------------------------------------------
faturamento:
$lerSessao = $lerDaSessao;
$perfil('fecha', ['tarefas', 'faturamento']);
$login['fecha'] = entrar('fecha@teste.local', $senha);
$db->exec("UPDATE teste.perfil_permissao pp JOIN teste.perfis f ON f.id=pp.perfil_id JOIN teste.permissoes p ON p.id=pp.permissao_id SET incluir=1 WHERE f.slug='fecha' AND p.recurso='faturamento'");
foreach (['auditorias', 'precos_atacado', 'cliente_modulo', 'modulos', 'cobrancas', 'faturamento_snapshot', 'cliente_contratos', 'revendas', ...$doCliente] as $t) {
    $db->exec("DELETE FROM teste.$t");
}
$caixa = por('contas_financeiras', ['nome' => 'Caixa', 'tipo' => 'caixa']);
$sul = por('revendas', ['nome' => 'Sul', 'ativo' => 1]);
$dia31 = por('revendas', ['nome' => 'Dia 31', 'ativo' => 1, 'dia_vencimento' => 31, 'conta_financeira_id' => $caixa]);
$porCliente = por('revendas', ['nome' => 'Por cliente', 'ativo' => 1, 'cobranca_por_cliente' => 1, 'dia_vencimento' => 11]);
$semPreco = por('revendas', ['nome' => 'Por cliente, sem preço dela', 'ativo' => 1, 'cobranca_por_cliente' => 1]);
$parada = por('revendas', ['nome' => 'Parada', 'ativo' => 0]);
$apagada = por('revendas', ['nome' => 'Apagada', 'ativo' => 1, 'deleted_at' => date('Y-m-d H:i:s')]);
por('revendas', ['nome' => 'Sem ninguém', 'ativo' => 1]);
$tier($gym, null, 'Start', '99.90', 3, null, 3, 1);
$tier($gym, null, 'Growth', '249.00', 7, null, 7, 2);
$tier($gym, $dia31, 'Só dela', '100', 2, '33.33', null, 0);
$tier($gym, $porCliente, 'Por cliente', '0', 0, '89.90', null, 9); // no fim da fila, e mesmo assim é o dela
$tier($control, null, 'Unidade', '0', 0, '19.95', null, 1);
$tier($jornada, null, 'Pequeno', '50', 1, null, 1, 1); // ninguém cabe
$tier($home, null, 'De graça', '0', 0, '0', null, 1);
$modulo = [];
foreach (['zeta', 'alfa', 'vazio'] as $x) {
    $modulo[$x] = por('modulos', ['sistema_id' => $control, 'codigo' => $x, 'nome' => ucfirst($x)]);
}
$n = 0;
$cliente = function (int $r, int $s, array $c = [], array $v = [], bool $contrato = false, array $modulos = []) use (&$n, $modulo) {
    $n++;
    $id = por('clientes', $c + ['nome' => 'Cliente '.chr(90 - $n % 26).$n, 'revenda_id' => $r, 'ativo' => 1]);
    por('cliente_sistema', $v + ['cliente_id' => $id, 'sistema_id' => $s, 'ativo' => 1, 'faturavel' => 1]);
    if ($contrato) {
        por('cliente_contratos', ['cliente_id' => $id, 'sistema_id' => $s, 'plano' => 'x', 'valor_mensal' => 70, 'status' => 'ativo', 'data_inicio' => '2026-01-01']);
    }
    foreach ($modulos as [$m, $valor, $de, $ate, $status]) {
        por('cliente_modulo', ['cliente_id' => $id, 'modulo_id' => $modulo[$m], 'valor_mensal' => $valor, 'data_inicio' => $de, 'data_fim' => $ate, 'status' => $status]);
    }

    return $id;
};
foreach ([$sul, $dia31, $porCliente, $semPreco, $parada, $apagada] as $r) {
    for ($i = 0; $i < 4; $i++) {
        $cliente($r, $gym);
    }
    $cliente($r, $gym, ['ativo' => 0]);
    $cliente($r, $gym, ['deleted_at' => date('Y-m-d H:i:s')]);
    $cliente($r, $gym, [], ['ativo' => 0]);
    $cliente($r, $gym, [], ['faturavel' => 0]);
    $cliente($r, $gym, [], [], true);
    $cliente($r, $control, ['nome' => 'Pão & "Cia" D\'Água'], [], false, [['zeta', 30.10, '2026-01-01', null, 'ativo'], ['alfa', 12.35, null, '2026-02-15', 'ativo'], ['vazio', null, null, null, 'ativo']]);
    $cliente($r, $control, [], [], false, [['zeta', 9.99, '2026-02-28', null, 'ativo'], ['alfa', 500, null, null, 'cancelado']]);
    $cliente($r, $control, [], [], true, [['zeta', 1000, null, null, 'ativo']]);
    $cliente($r, $control, [], ['faturavel' => 0], false, [['zeta', 7, '2026-03-01', null, 'ativo']]);
    $cliente($r, $jornada);
    $cliente($r, $jornada);
    $cliente($r, $home);
}
$cliente($dia31, $jornada, [], [], true);
copiar([...COPIA, ...COMPARA]);

$doMes = fn (string $mes, string $q = 'ana') => json_decode(pedir('GET', RUST."/api/faturamento?competencia=$mes", [$login[$q]['cookie']])[1], true);
$fechar = function (string $nome, string $q, string $mes) use ($simples, $doMes) {
    $vai = array_values(array_filter($doMes($mes)['revendas'], fn ($r) => ! $r['cobranca'] && $r['total'] > 0));
    usort($vai, fn ($a, $b) => $a['id'] <=> $b['id']);
    $simples("faturamento: gerar $nome", $q, 'POST', '/faturamento/gerar', ['competencia' => $mes], '/api/faturamento', ['competencia' => $mes, 'revendas' => array_map(fn ($r) => ['id' => $r['id'], 'total' => $r['total']], $vai)]);

    return count($vai);
};
$fechar('sem poder', 'tudo', '2026-01');
$fechar('sem ver a tela', 'bia', '2026-01');
foreach (['2026-01' => 'com vencimento em fevereiro', '2026-02' => 'com módulo que começa e outro que acaba', '2026-03' => 'com módulos que já acabaram', '2025-12' => 'da virada do ano', date('Y-m') => 'do mês de hoje', '2028-01' => 'com vencimento em ano bissexto'] as $mes => $nome) {
    // No dia 29, 30 ou 31 o PHP lê o mês que não tem esse dia como o seguinte (`createFromFormat('Y-m')`): aí não serve de gabarito.
    if ((int) date('j') > (int) date('t', strtotime("$mes-01"))) {
        echo "pulado faturamento: $mes ($nome), que o PHP lê errado hoje, dia ".date('j')."\n";
        continue;
    }
    $feitas = $fechar($nome, $mes === '2026-02' ? 'fecha' : 'ana', $mes);
    $gravado = (int) um("SELECT COUNT(*) FROM teste.cobrancas WHERE competencia='$mes'");
    confere("faturamento: $mes tem $gravado cobranças", [true, $gravado], [$feitas > 1, $feitas]);
    // O que foi cobrado, lido de volta: o total é o que está no banco.
    confere("faturamento: $mes lido de volta", array_map(intval(...), array_column($db->query("SELECT ROUND(valor*100) FROM teste.cobrancas WHERE competencia='$mes' ORDER BY revenda_id")->fetchAll(PDO::FETCH_NUM), 0)),
        (function () use ($doMes, $mes) {
            $r = array_values(array_filter($doMes($mes)['revendas'], fn ($r) => $r['cobranca']));
            usort($r, fn ($a, $b) => $a['id'] <=> $b['id']);

            return array_map(fn ($x) => array_sum(array_column($x['linhas'], 'valor')) === $x['cobranca']['valor'] ? $x['cobranca']['valor'] : 'linhas não somam', $r);
        })());
}
// Uma sai pela tela nova, e o fechamento do fim do mês, no PHP, completa só o que faltou: o resultado é o mesmo de fechar tudo de uma vez.
$mes = '2026-05'; // Tem 31 dias: o PHP acerta em qualquer dia.
$doSul = array_values(array_filter($doMes($mes)['revendas'], fn ($r) => $r['id'] === $sul))[0];
[$s] = pedir('POST', RUST.'/api/faturamento', [$login['ana']['cookie'], 'X-CSRF-TOKEN: '.$login['ana']['token'], 'Content-Type: application/json'], json_encode(['competencia' => $mes, 'revendas' => [['id' => $sul, 'total' => $doSul['total']]]]));
foreach (['teste', 'rust'] as $onde) {
    exec("cd /srv/app && DB_DATABASE=$onde php artisan tinker --execute='app(App\\Services\\FaturamentoService::class)->gerarParaCompetencia(\"$mes\");' 2>&1", $saida, $codigo);
}
$tudo = fn (string $b) => $db->query("SELECT revenda_id, valor, data_vencimento, status, conta_financeira_id FROM $b.cobrancas WHERE competencia='$mes' ORDER BY revenda_id")->fetchAll(PDO::FETCH_ASSOC);
confere("faturamento: uma pela tela nova ($s) e o resto pelo fechamento automático (".count($tudo('teste')).')', [200, true, $tudo('teste')], [$s, count($tudo('rust')) > 1, $tudo('rust')]);
copiar(COMPARA);

// Onde ninguém fica de fora, a prévia do PHP e a daqui fazem a mesma conta.
$db->exec('DELETE FROM teste.cliente_contratos');
$db->exec('UPDATE teste.cliente_sistema SET faturavel=1');
copiar(['cliente_contratos', 'cliente_sistema']);
$csv = function (string $raiz, string $url) use ($login) {
    $linhas = array_map(fn ($l) => str_getcsv($l, ';', '"', ''), array_filter(explode("\n", substr(pedir('GET', $raiz.$url, [$login['ana']['cookie']])[1], 3))));

    return array_values(array_filter(array_slice($linhas, 1), fn ($l) => in_array($l[0], ['Sul', 'Dia 31'], true)));
};
$real = fn ($v) => (int) round((float) str_replace(',', '.', $v === '' ? '0' : $v) * 100);
$php = array_map(fn ($l) => [$l[0], $l[1], $l[2], $l[3], $l[4] === 'sem faixa' ? '' : $l[4], $l[4] === 'sem faixa' ? 0 : $real($l[6]), $l[4] === 'sem faixa' ? 0 : $real($l[7]), $real($l[8])], $csv(PHP_, '/faturamento?competencia=2026-07&exportar=csv'));
$rust = array_map(fn ($l) => [$l[0], $l[1], $l[2], $l[3], $l[4], $real($l[6]), $real($l[7]), $real($l[8])], $csv(RUST, '/api/faturamento/planilha?competencia=2026-07'));
confere('faturamento: a planilha, '.count($php).' linhas', $php, $rust);
foreach ($login as $q => $l) {
    [$n, $e] = [pedir('GET', PHP_.'/faturamento', [$l['cookie']])[0], pedir('GET', PHP_.'/faturamento?exportar=csv', [$l['cookie']])[0]];
    confere("faturamento: $q abre ($n) e exporta ($e)", [$n, $n === 200, $e], [pedir('GET', RUST.'/api/faturamento', [$l['cookie']])[0], pedir('GET', RUST.'/api/faturamento/porta', [$l['cookie']])[0] < 300, pedir('GET', RUST.'/api/faturamento/planilha', [$l['cookie']])[0]]);
}


// ---- receitas -------------------------------------------------------------------------------
receitas:
$lerSessao = $lerDaSessao;
foreach (['auditorias', 'cobrancas', 'faturamento_snapshot', 'movimentacoes_financeiras', 'contas_financeiras', 'precos_atacado', 'cliente_modulo', 'cliente_contratos', 'revendas', ...$doCliente] as $t) {
    $db->exec("DELETE FROM teste.$t");
}
$banco = por('contas_financeiras', ['nome' => 'Banco', 'tipo' => 'corrente', 'saldo' => 80]);
$gaveta = por('contas_financeiras', ['nome' => 'Gaveta', 'tipo' => 'caixa']);
// O saldo de antes, com uma saída lá na frente: a baixa entra no meio e acerta o que vem depois.
foreach ([['entrada', '100.10', '2026-01-10'], ['saida', '20.05', '2027-12-01'], ['ajuste', '0.33', '2026-03-01']] as [$x, $v, $quando]) {
    por('movimentacoes_financeiras', ['conta_financeira_id' => $banco, 'tipo' => $x, 'descricao' => $x, 'valor' => $v, 'saldo_resultante' => 0, 'data' => $quando]);
}
$norte = por('revendas', ['nome' => 'Norte', 'ativo' => 1, 'cobranca_por_cliente' => 1, 'dia_vencimento' => 11]);
$loja = por('clientes', ['nome' => 'Loja', 'revenda_id' => $norte, 'ativo' => 1]);
por('cliente_sistema', ['cliente_id' => $loja, 'sistema_id' => $gym, 'ativo' => 1, 'faturavel' => 1]);
$tier($gym, $norte, 'Por cliente', '0', 0, '89.90', null, 0);
copiar([...COPIA, ...COMPARA]);

const DA_RECEITA = ['revenda' => 'revenda_id', 'cliente' => 'cliente_id', 'sistema' => 'sistema_id', 'conta' => 'conta_financeira_id', 'vencimento' => 'data_vencimento', 'forma' => 'forma_pagamento'];
$paraPhp = function (array $d): array {
    $p = [];
    foreach ($d as $k => $v) {
        $p[DA_RECEITA[$k] ?? $k] = $k === 'valor' ? $v / 100 : $v;
    }

    return $p;
};
$cheia = ['descricao' => 'Implantação', 'tipo' => 'avulsa', 'valor' => 120050, 'vencimento' => '2026-12-10', 'competencia' => '2026-12', 'revenda' => $norte, 'cliente' => $loja, 'sistema' => $gym, 'conta' => $banco, 'forma' => 'PIX'];
$lancar = function (string $nome, string $q, array $d) use ($simples, $paraPhp, $ultimoEm) {
    $simples("receitas: lançar $nome", $q, 'POST', '/cobrancas', $paraPhp($d), '/api/receitas', $d);

    return $ultimoEm('cobrancas');
};
$r1 = $lancar('completa', 'ana', $cheia);
$r2 = $lancar('só o preciso', 'ana', ['descricao' => 'Aula', 'tipo' => 'direta', 'valor' => 9990, 'vencimento' => '2026-11-30']);
$lancar('sem descrição', 'ana', ['descricao' => ''] + $cheia);
$lancar('com descrição grande demais', 'ana', ['descricao' => str_repeat('a', 256)] + $cheia);
$lancar('com vencimento que não existe', 'ana', ['vencimento' => '2026-02-30'] + $cheia);
$lancar('com tipo que não existe', 'ana', ['tipo' => 'outro'] + $cheia);
$lancar('de revenda que não existe', 'ana', ['revenda' => 99999] + $cheia);
$lancar('sem poder', 'tudo', $cheia);
// O PHP recebe o formulário inteiro; aqui vai só o que mudou.
$mudar = fn (string $nome, string $q, int $id, array $antes, array $d) => $simples("receitas: mudar $nome", $q, 'PUT', "/cobrancas/$id", $paraPhp($d + $antes), "/api/receitas/$id", $d);
$mudar('valor e vencimento', 'ana', $r1, $cheia, ['valor' => 99999, 'vencimento' => '2027-01-05']);
$mudar('nada', 'ana', $r1, ['valor' => 99999, 'vencimento' => '2027-01-05'] + $cheia, ['descricao' => 'Implantação']);
$mudar('tirando cliente, mês e forma', 'ana', $r1, ['valor' => 99999, 'vencimento' => '2027-01-05'] + $cheia, ['cliente' => null, 'competencia' => null, 'forma' => null]);
$mudar('sem poder', 'tudo', $r1, $cheia, ['valor' => 1]);
$baixar = fn (string $nome, string $q, int $id, array $d = []) => $simples("receitas: baixa $nome", $q, 'POST', "/cobrancas/$id/baixar", array_filter(['valor_pago' => isset($d['valor']) ? $d['valor'] / 100 : null, 'data_pagamento' => $d['data'] ?? null]), "/api/receitas/$id/baixar", $d);
$baixar('sem conta', 'ana', $r2);
$baixar('sem poder', 'tudo', $r1);
$baixar('com desconto, em dia passado', 'ana', $r1, ['valor' => 95037, 'data' => '2026-02-15']);
$baixar('da que não existe', 'ana', 99999);
$varias = [];
foreach ([[$banco, 1010], [$gaveta, 2020], [$banco, 3033]] as $i => [$c, $v]) {
    $varias[] = $lancar("para receber junto, $i", 'ana', ['descricao' => "Junto $i", 'valor' => $v, 'conta' => $c] + $cheia);
}
$simples('receitas: baixa de várias, sem poder', 'tudo', 'POST', '/cobrancas/baixar-em-massa', ['ids' => $varias], '/api/receitas/baixar', ['ids' => $varias]);
$simples('receitas: baixa de várias, de duas contas', 'ana', 'POST', '/cobrancas/baixar-em-massa', ['ids' => $varias], '/api/receitas/baixar', ['ids' => $varias]);
confere('receitas: o saldo é a soma do que passou', $db->query('SELECT SUM(IF(tipo="saida",-valor,valor)) FROM teste.movimentacoes_financeiras GROUP BY conta_financeira_id ORDER BY conta_financeira_id')->fetchAll(PDO::FETCH_COLUMN), $db->query('SELECT saldo FROM rust.contas_financeiras ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
$simples('receitas: remover, sem poder', 'tudo', 'DELETE', "/cobrancas/$r2", [], "/api/receitas/$r2", []);
$simples('receitas: remover', 'ana', 'DELETE', "/cobrancas/$r2", [], "/api/receitas/$r2", []);
$simples('receitas: remover a que não existe', 'ana', 'DELETE', "/cobrancas/$r2", [], "/api/receitas/$r2", []);
// O que a tela mostra: os números e as previstas da revenda "por cliente", a única que as duas preveem.
$html = pedir('GET', PHP_.'/cobrancas', [$login['ana']['cookie']])[1];
$d = json_decode(pedir('GET', RUST.'/api/receitas', [$login['ana']['cookie']])[1], true);
exec("cd /srv/app && DB_DATABASE=teste php artisan tinker --execute='foreach (app(App\\Services\\ProjecaoFinanceira::class)->receitas(null, null) as \$p) { echo \"P|\".\$p[\"revenda\"].\"|\".\$p[\"competencia\"].\"|\".\$p[\"vencimento\"]->format(\"Y-m-d\").\"|\".round(\$p[\"valor\"] * 100).PHP_EOL; }' 2>&1", $projecao);
$todas = json_decode(pedir('GET', RUST.'/api/receitas?mes=todos', [$login['ana']['cookie']])[1], true);
confere('receitas: previstas ('.count($todas['previstas']).')', array_values(preg_grep('/^P\|/', $projecao)), array_map(fn ($p) => "P|{$p['revenda']['nome']}|{$p['competencia']}|{$p['vencimento']}|{$p['valor']}", $todas['previstas']));
confere('receitas: quantas de todos os meses', [(int) um('SELECT COUNT(*) FROM teste.cobrancas'), true], [count($todas['itens']), count($d['itens']) > 0 && str_contains($html, 'Junto 1')]);
foreach ($login as $q => $l) {
    $n = pedir('GET', PHP_.'/cobrancas', [$l['cookie']])[0];
    confere("receitas: $q abre ($n)", [$n, $n === 200], [pedir('GET', RUST.'/api/receitas', [$l['cookie']])[0], pedir('GET', RUST.'/api/receitas/porta', [$l['cookie']])[0] < 300]);
}
if (getenv('SO') === 'receitas') {
    exit($falhas ? 1 : 0);
}

// ---- despesas -------------------------------------------------------------------------------
despesas:
$lerSessao = $lerDaSessao;
foreach (['auditorias', 'contas_pagar', 'contas_fixas_pagar', 'movimentacoes_financeiras', 'contas_financeiras', 'fornecedores'] as $t) {
    $db->exec("DELETE FROM teste.$t");
}
$banco = por('contas_financeiras', ['nome' => 'Banco', 'tipo' => 'corrente', 'saldo' => 80]);
$gaveta = por('contas_financeiras', ['nome' => 'Gaveta', 'tipo' => 'caixa']);
foreach ([['entrada', '100.10', '2026-01-10'], ['saida', '20.05', '2027-12-01'], ['ajuste', '0.33', '2026-03-01']] as [$x, $v, $quando]) {
    por('movimentacoes_financeiras', ['conta_financeira_id' => $banco, 'tipo' => $x, 'descricao' => $x, 'valor' => $v, 'saldo_resultante' => 0, 'data' => $quando]);
}
$rede = por('fornecedores', ['razao_social' => 'Rede Ltda', 'nome_fantasia' => 'Rede', 'ativo' => 1]);
$centro = por('centros_custo', ['nome' => 'Alfa', 'ativo' => 1]);
$luz = por('contas', ['nome' => 'Luz', 'ativo' => 1, 'subcategoria_id' => por('subcategorias', ['nome' => 'Casa', 'categoria_id' => por('categorias', ['nome' => 'Fixas'])])]);
copiar([...COPIA, ...COMPARA]);

const DA_DESPESA = ['fornecedor' => 'fornecedor_id', 'categoria' => 'conta_id', 'centro' => 'centro_custo_id', 'conta' => 'conta_financeira_id', 'vencimento' => 'data_vencimento', 'forma' => 'forma_pagamento', 'dia' => 'dia_vencimento', 'inicio' => 'data_inicio', 'fim' => 'data_fim', 'ativa' => 'ativo'];
$paraPhp = function (array $d): array {
    $p = [];
    foreach ($d as $k => $v) {
        $p[DA_DESPESA[$k] ?? $k] = $k === 'valor' ? $v / 100 : $v;
    }

    return $p;
};
$lancar = function (string $nome, string $q, array $d) use ($simples, $paraPhp, $ultimoEm) {
    $simples("despesas: lançar $nome", $q, 'POST', '/contas-pagar', $paraPhp($d), '/api/despesas', $d);

    return $ultimoEm('contas_pagar');
};
$cheia = ['descricao' => 'Conserto', 'valor' => 120050, 'vencimento' => '2026-12-10', 'fornecedor' => $rede, 'categoria' => $luz, 'centro' => $centro, 'conta' => $banco, 'forma' => 'PIX'];
$d1 = $lancar('completa', 'ana', $cheia);
$d2 = $lancar('só o preciso', 'ana', ['descricao' => 'Café', 'valor' => 9990, 'vencimento' => '2026-11-30']);
$lancar('sem descrição', 'ana', ['descricao' => ''] + $cheia);
$lancar('com descrição grande demais', 'ana', ['descricao' => str_repeat('a', 256)] + $cheia);
$lancar('com vencimento que não existe', 'ana', ['vencimento' => '2026-02-30'] + $cheia);
$lancar('de fornecedor que não existe', 'ana', ['fornecedor' => 99999] + $cheia);
$lancar('de categoria que não existe', 'ana', ['categoria' => 99999] + $cheia);
$lancar('sem poder', 'tudo', $cheia);
$mudar = fn (string $nome, string $q, int $id, array $antes, array $d) => $simples("despesas: mudar $nome", $q, 'PUT', "/contas-pagar/$id", $paraPhp($d + $antes), "/api/despesas/$id", $d);
$mudar('valor e vencimento', 'ana', $d1, $cheia, ['valor' => 99999, 'vencimento' => '2027-01-05']);
$agora = ['valor' => 99999, 'vencimento' => '2027-01-05'] + $cheia;
$mudar('nada', 'ana', $d1, $agora, ['descricao' => 'Conserto']);
$mudar('tirando fornecedor, categoria, centro e forma', 'ana', $d1, $agora, ['fornecedor' => null, 'categoria' => null, 'centro' => null, 'forma' => null]);
$mudar('sem poder', 'tudo', $d1, $cheia, ['valor' => 1]);
$baixar = fn (string $nome, string $q, int $id, array $d = []) => $simples("despesas: baixa $nome", $q, 'POST', "/contas-pagar/$id/baixar", array_filter(['valor_pago' => isset($d['valor']) ? $d['valor'] / 100 : null, 'data_pagamento' => $d['data'] ?? null]), "/api/despesas/$id/baixar", $d);
$baixar('sem conta', 'ana', $d2);
$baixar('sem poder', 'tudo', $d1);
$baixar('com juros, em dia passado', 'ana', $d1, ['valor' => 101037, 'data' => '2026-02-15']);
$baixar('da que não existe', 'ana', 99999);
$varias = [];
foreach ([[$banco, 1010], [$gaveta, 2020], [$banco, 3033]] as $i => [$c, $v]) {
    $varias[] = $lancar("para pagar junto, $i", 'ana', ['descricao' => "Junto $i", 'valor' => $v, 'conta' => $c] + $cheia);
}
$simples('despesas: baixa de várias, sem poder', 'tudo', 'POST', '/contas-pagar/baixar-em-massa', ['ids' => $varias], '/api/despesas/baixar', ['ids' => $varias]);
$simples('despesas: baixa de várias, de duas contas', 'ana', 'POST', '/contas-pagar/baixar-em-massa', ['ids' => $varias], '/api/despesas/baixar', ['ids' => $varias]);
confere('despesas: o saldo é a soma do que passou', $db->query('SELECT SUM(IF(tipo="saida",-valor,valor)) FROM teste.movimentacoes_financeiras GROUP BY conta_financeira_id ORDER BY conta_financeira_id')->fetchAll(PDO::FETCH_COLUMN), $db->query('SELECT saldo FROM rust.contas_financeiras ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
$simples('despesas: remover, sem poder', 'tudo', 'DELETE', "/contas-pagar/$d2", [], "/api/despesas/$d2", []);
$simples('despesas: remover', 'ana', 'DELETE', "/contas-pagar/$d2", [], "/api/despesas/$d2", []);
$simples('despesas: remover a que não existe', 'ana', 'DELETE', "/contas-pagar/$d2", [], "/api/despesas/$d2", []);
// As que se repetem: cadastrar já lança a deste mês.
$mes = date('Y-m');
$fixa = function (string $nome, string $q, array $d) use ($simples, $paraPhp, $ultimoEm) {
    $simples("recorrente: cadastrar $nome", $q, 'POST', '/contas-fixas-pagar', $paraPhp($d), '/api/despesas/recorrentes', $d);

    return $ultimoEm('contas_fixas_pagar');
};
$todoMes = ['descricao' => 'Aluguel', 'valor' => 250000, 'dia' => 31, 'inicio' => '2026-01-20', 'fim' => null, 'fornecedor' => $rede, 'categoria' => $luz, 'centro' => $centro, 'conta' => $banco, 'forma' => 'boleto'];
$f1 = $fixa('completa', 'ana', $todoMes);
$f2 = $fixa('que só começa depois', 'ana', ['descricao' => 'Depois', 'dia' => 5, 'inicio' => date('Y-m-01', strtotime('first day of next month'))] + $todoMes);
$fixa('que já terminou', 'ana', ['descricao' => 'Terminou', 'fim' => '2026-03-31'] + $todoMes);
$fixa('com fim antes do começo', 'ana', ['fim' => '2026-01-01'] + $todoMes);
$fixa('com dia 32', 'ana', ['dia' => 32] + $todoMes);
$fixa('sem dizer o começo', 'ana', ['inicio' => ''] + $todoMes);
$fixa('sem poder', 'tudo', $todoMes);
confere('recorrente: só a que vale lançou a conta do mês', [(int) um("SELECT COUNT(*) FROM teste.contas_pagar WHERE competencia='$mes'")], [1]);
$mudarFixa = fn (string $nome, string $q, int $id, array $antes, array $d) => $simples("recorrente: mudar $nome", $q, 'PUT', "/contas-fixas-pagar/$id", $paraPhp($d + $antes + ['ativa' => 1]), "/api/despesas/recorrentes/$id", $d);
$mudarFixa('o valor e o dia', 'ana', $f1, $todoMes, ['valor' => 260010, 'dia' => 30]);
$mudarFixa('sem poder', 'tudo', $f1, $todoMes, ['valor' => 1]);
$simples('recorrente: pausar', 'ana', 'POST', "/contas-fixas-pagar/$f1/pausar", [], "/api/despesas/recorrentes/$f1", ['ativa' => false], 'PUT');
$simples('recorrente: reativar', 'ana', 'POST', "/contas-fixas-pagar/$f1/pausar", [], "/api/despesas/recorrentes/$f1", ['ativa' => true], 'PUT');
$que_vem = date('Y-m', strtotime('first day of next month'));
$simples('recorrente: lançar um mês, sem poder', 'tudo', 'POST', '/contas-fixas-pagar/gerar', ['competencia' => $que_vem], '/api/despesas/lancar', ['mes' => $que_vem]);
// As previstas, antes de o mês que vem ser lançado. No dia 15: do 29 em diante o PHP lê "2027-02" como março e perde o mês.
exec("cd /srv/app && DB_DATABASE=teste php artisan tinker --execute='Illuminate\\Support\\Carbon::setTestNow(now()->day(15)); foreach (app(App\\Services\\ProjecaoFinanceira::class)->despesas(null, null) as \$p) { echo \"P|\".\$p[\"descricao\"].\"|\".\$p[\"fornecedor\"].\"|\".\$p[\"competencia\"].\"|\".\$p[\"vencimento\"]->format(\"Y-m-d\").\"|\".round(\$p[\"valor\"] * 100).PHP_EOL; }' 2>&1", $doPhp);
$todas = json_decode(pedir('GET', RUST.'/api/despesas?mes=todos', [$login['ana']['cookie']])[1], true);
confere('despesas: previstas ('.count($todas['previstas']).')', array_values(preg_grep('/^P\|/', $doPhp)), array_map(fn ($p) => "P|{$p['descricao']}|{$p['fornecedor']['nome']}|{$p['competencia']}|{$p['vencimento']}|{$p['valor']}", $todas['previstas']));
$simples('recorrente: lançar um mês inteiro', 'ana', 'POST', '/contas-fixas-pagar/gerar', ['competencia' => $que_vem], '/api/despesas/lancar', ['mes' => $que_vem]);
$simples('recorrente: remover, sem poder', 'tudo', 'DELETE', "/contas-fixas-pagar/$f1", [], "/api/despesas/recorrentes/$f1", []);
$simples('recorrente: remover', 'ana', 'DELETE', "/contas-fixas-pagar/$f1", [], "/api/despesas/recorrentes/$f1", []);
$todas = json_decode(pedir('GET', RUST.'/api/despesas?mes=todos', [$login['ana']['cookie']])[1], true);
$d = json_decode(pedir('GET', RUST.'/api/despesas', [$login['ana']['cookie']])[1], true);
confere('despesas: quantas de todos os meses', [(int) um('SELECT COUNT(*) FROM teste.contas_pagar'), true], [count($todas['itens']), count($d['itens']) > 0 && str_contains(pedir('GET', PHP_.'/contas-pagar', [$login['ana']['cookie']])[1], 'Junto 1')]);
foreach ($login as $q => $l) {
    $n = pedir('GET', PHP_.'/contas-pagar', [$l['cookie']])[0];
    confere("despesas: $q abre ($n)", [$n, $n === 200], [pedir('GET', RUST.'/api/despesas', [$l['cookie']])[0], pedir('GET', RUST.'/api/despesas/porta', [$l['cookie']])[0] < 300]);
}
if (getenv('SO') === 'despesas') {
    exit($falhas ? 1 : 0);
}

// ---- caixa ----------------------------------------------------------------------------------
caixa:
$lerSessao = $lerDaSessao;
foreach (['auditorias', 'contas_pagar', 'contas_fixas_pagar', 'movimentacoes_financeiras', 'contas_financeiras'] as $t) {
    $db->exec("DELETE FROM teste.$t");
}
copiar([...COPIA, ...COMPARA]);
const DA_CONTA = ['banco' => 'banco_codigo', 'numero' => 'numero_conta', 'ativa' => 'ativo'];
$paraPhp = function (array $d): array {
    $p = [];
    foreach ($d as $k => $v) {
        $p[DA_CONTA[$k] ?? $k] = $k === 'saldo' ? $v / 100 : $v;
    }

    return array_filter($p, fn ($v) => $v !== false);
};
$criar = function (string $nome, string $q, array $d) use ($simples, $paraPhp, $ultimoEm) {
    $simples("caixa: cadastrar $nome", $q, 'POST', '/contas-financeiras', $paraPhp($d + ['ativa' => 1]), '/api/caixa/contas', $d);

    return $ultimoEm('contas_financeiras');
};
$cheia = ['nome' => 'Banco', 'tipo' => 'corrente', 'banco' => '077', 'agencia' => '0001', 'numero' => '12345-6'];
$c1 = $criar('com saldo', 'ana', $cheia + ['saldo' => 123456]);
$c2 = $criar('no vermelho', 'ana', ['nome' => 'Cartão', 'tipo' => 'cartao', 'saldo' => -5050]);
$c3 = $criar('sem saldo', 'ana', ['nome' => 'Gaveta', 'tipo' => 'caixa']);
$criar('desativada', 'ana', ['nome' => 'Velha', 'tipo' => 'poupanca', 'ativa' => false]);
$criar('sem nome', 'ana', ['nome' => ''] + $cheia);
$criar('com nome grande demais', 'ana', ['nome' => str_repeat('a', 256)] + $cheia);
$criar('de tipo que não existe', 'ana', ['tipo' => 'cofre'] + $cheia);
$criar('com código do banco grande demais', 'ana', ['banco' => '12345678901'] + $cheia);
$criar('com agência grande demais', 'ana', ['agencia' => str_repeat('1', 21)] + $cheia);
$criar('com número grande demais', 'ana', ['numero' => str_repeat('1', 31)] + $cheia);
$criar('sem poder', 'tudo', $cheia);
$mudar = fn (string $nome, string $q, int $id, array $d, array $antes) => $simples("caixa: mudar $nome", $q, 'PUT', "/contas-financeiras/$id", $paraPhp($d + $antes + ['ativa' => 1]), "/api/caixa/contas/$id", $d);
$mudar('o nome', 'ana', $c1, ['nome' => 'Banco novo'], $cheia);
$mudar('nada', 'ana', $c1, ['nome' => 'Banco novo'], $cheia);
$mudar('tirando os dados do banco', 'ana', $c1, ['banco' => null, 'agencia' => null, 'numero' => null], ['nome' => 'Banco novo', 'tipo' => 'corrente']);
$mudar('desativando', 'ana', $c2, ['ativa' => false], ['nome' => 'Cartão', 'tipo' => 'cartao']);
$mudar('para nome vazio', 'ana', $c1, ['nome' => ''], ['tipo' => 'corrente']);
$mudar('sem poder', 'tudo', $c1, ['nome' => 'X'], $cheia);
$simples('caixa: remover, sem poder', 'tudo', 'DELETE', "/contas-financeiras/$c3", [], "/api/caixa/contas/$c3", []);
$simples('caixa: remover a vazia', 'ana', 'DELETE', "/contas-financeiras/$c3", [], "/api/caixa/contas/$c3", []);
$simples('caixa: remover a que não existe', 'ana', 'DELETE', "/contas-financeiras/$c3", [], "/api/caixa/contas/$c3", []);
foreach ($login as $q => $l) {
    $n = pedir('GET', PHP_.'/contas-financeiras', [$l['cookie']])[0];
    confere("caixa: $q abre ($n)", [$n, $n === 200], [pedir('GET', RUST.'/api/caixa', [$l['cookie']])[0], pedir('GET', RUST.'/api/caixa/porta', [$l['cookie']])[0] < 300]);
}
if (getenv('SO') === 'caixa') {
    exit($falhas ? 1 : 0);
}

// ---- cobrança de revendas -------------------------------------------------------------------
boletos:
$lerSessao = $lerDaSessao;
foreach (['auditorias', 'notificacoes', 'cobrancas', 'faturamento_snapshot', 'movimentacoes_financeiras', 'contas_financeiras', 'precos_atacado', 'cliente_modulo', 'cliente_contratos', 'revendas', ...$doCliente] as $t) {
    $db->exec("DELETE FROM teste.$t");
}
// Nem o administrador tem este recurso: é dado à mão.
$perfilDaAna = (int) um("SELECT perfil_id FROM teste.perfil_user WHERE user_id=$ana");
$recurso = (int) um("SELECT id FROM teste.permissoes WHERE recurso='cobranca_revendas'");
$db->exec("DELETE FROM teste.perfil_permissao WHERE perfil_id=$perfilDaAna AND permissao_id=$recurso");
por('perfil_permissao', ['perfil_id' => $perfilDaAna, 'permissao_id' => $recurso, 'ler' => 1, 'incluir' => 1, 'editar' => 1, 'excluir' => 0]);
$banco = por('contas_financeiras', ['nome' => 'Banco', 'tipo' => 'corrente', 'saldo' => 0]);
$norte = por('revendas', ['nome' => 'Norte Sistemas Ltda', 'ativo' => 1]);
$so = por('revendas', ['nome' => 'Unica', 'ativo' => 1, 'cobranca_por_cliente' => 1, 'cnpj' => '11.222.333/0001-81', 'email_financeiro' => 'u@x.com', 'cep' => '77000-000', 'logradouro' => 'Rua "A" & B', 'numero' => '10', 'bairro' => 'Sul', 'cidade' => 'Palmas', 'uf' => 'TO', 'conta_financeira_id' => $banco]);
$lojas = [];
foreach (['Beta', 'Ação', 'Zeta'] as $x) {
    $lojas[] = $l = por('clientes', ['nome' => $x, 'revenda_id' => $norte, 'ativo' => 1]);
    por('cliente_sistema', ['cliente_id' => $l, 'sistema_id' => $gym, 'ativo' => 1, 'faturavel' => 1]);
}
$vence = fn (int $n) => date('Y-m-d', strtotime("$n days"));
$cobra = fn (int $r, string $valor, int $em, array $c = []) => por('cobrancas', $c + ['descricao' => "Licenciamento $valor", 'valor' => $valor, 'data_vencimento' => $vence($em), 'status' => 'pendente', 'tipo' => 'locacao_sistema', 'revenda_id' => $r]);
copiar([...COPIA, ...COMPARA]);

const DO_BOLETO = ['por_cliente' => 'cobranca_por_cliente', 'dia' => 'dia_vencimento', 'email' => 'email_financeiro', 'conta' => 'conta_financeira_id'];
$dados = function (string $nome, string $q, int $r, array $d) use ($simples, $db) {
    // O formulário de lá manda sempre tudo; aqui vai só o que mudou.
    $p = $db->query("SELECT cobranca_por_cliente, dia_vencimento, cnpj, email_financeiro, cep, logradouro, numero, bairro, cidade, uf, conta_financeira_id FROM teste.revendas WHERE id=$r")->fetch(PDO::FETCH_ASSOC);
    foreach ($d as $k => $v) {
        $p[DO_BOLETO[$k] ?? $k] = $v;
    }
    $simples("cobrança de revendas: $nome", $q, 'PUT', "/financeiro/cobranca-revendas/$r", $p, "/api/cobranca-revendas/$r", $d);
};
$completa = ['por_cliente' => true, 'dia' => 11, 'cnpj' => '22.333.444/0001-55', 'email' => 'fin@x.com', 'cep' => '77001-000', 'logradouro' => 'Rua Um', 'cidade' => 'Palmas', 'uf' => 'to', 'conta' => $banco];
$dados('preencher tudo', 'ana', $norte, $completa);
$dados('mudar só o dia', 'ana', $norte, ['dia' => 20]);
$dados('tirar o dia', 'ana', $norte, ['dia' => null]);
$dados('dia 29', 'ana', $norte, ['dia' => 29]);
$dados('e-mail torto', 'ana', $norte, ['email' => 'sem-arroba']);
$dados('UF comprida', 'ana', $norte, ['uf' => 'Tocantins']);
$dados('conta que não existe', 'ana', $norte, ['conta' => 99999]);
$dados('parar de cobrar por cliente', 'ana', $norte, ['por_cliente' => false]);
$dados('voltar a cobrar por cliente', 'ana', $norte, ['por_cliente' => true]);
$dados('sem poder', 'tudo', $norte, ['dia' => 5]);
$dados('sem ver', 'bia', $norte, ['dia' => 5]);
$preco = fn (string $nome, string $q, int $centavos) => $simples("cobrança de revendas: preço $nome", $q, 'PUT', "/financeiro/cobranca-revendas/$norte/precos", ['precos' => [$gym => $centavos / 100]], "/api/cobranca-revendas/$norte/precos/$gym", ['valor' => $centavos]);
$preco('novo', 'ana', 7990);
$preco('mudado', 'ana', 8990);
$preco('zero', 'ana', 0);
$preco('de volta', 'ana', 8990);
$preco('negativo', 'ana', -100);
$preco('grande demais', 'ana', 10_000_000);
$preco('sem poder', 'tudo', 100);
// Lá tirar um cliente da conta não fica na auditoria; aqui fica.
$soEstas = array_values(array_diff(COMPARA, ['auditorias']));
$quem = fn (string $nome, string $q, int $c, bool $sim) => $simples("cobrança de revendas: $nome", $q, 'POST', "/financeiro/cobranca-revendas/$norte/faturavel", ['cliente_id' => $c, 'sistema_id' => $gym, 'faturavel' => $sim], "/api/cobranca-revendas/$norte/clientes/$c", ['sistema' => $gym, 'cobra' => $sim], 'PUT');
$quem('tirar um cliente', 'ana', $lojas[0], false);
$quem('tirar de novo', 'ana', $lojas[0], false);
$quem('pôr de volta', 'ana', $lojas[0], true);
$quem('tirar outro', 'ana', $lojas[2], false);
$quem('cliente que não existe', 'ana', 99999, false);
$quem('sem poder', 'tudo', $lojas[0], false);
copiar(COMPARA);
$soEstas = null;
$li = fn (string $raiz, string $q = 'ana') => pedir('GET', $raiz, [$login[$q]['cookie']]);
$html = $li(PHP_."/financeiro/cobranca-revendas?revenda=$norte")[1];
$daqui2 = array_values(array_filter(json_decode($li(RUST.'/api/cobranca-revendas')[1], true)['revendas'], fn ($r) => $r['id'] === $norte))[0];
confere('cobrança de revendas: quanto dá o próximo mês', true, str_contains($html, number_format($daqui2['proximo']['total'] / 100, 2, ',', '.')) && $daqui2['proximo']['total'] === 17980);

// O boleto: o mesmo pedido ao Mercado Pago, e a mesma cobrança gravada. O aviso daqui leva à revenda; o de lá, à tela.
$soEstas = array_values(array_diff(COMPARA, ['notificacoes']));
$pagamentos = [];
$responde = function (int $id, array $p) use (&$pagamentos) {
    $pagamentos[$id] = $p;
    file_put_contents('/var/log/regras/pagamentos.json', json_encode($pagamentos));
};
$noBanco = function (string $nome, string $q, int $c, string $o, array $d = []) use ($simples) {
    @unlink('/var/log/regras/mp.txt');
    $simples("cobrança de revendas: $nome", $q, 'POST', "/financeiro/cobranca-revendas/cobrancas/$c/$o", [], "/api/cobranca-revendas/boletos/$c/$o", $d);
    $pedidos = ['php' => [], 'rust' => []];
    foreach (@file('/var/log/regras/mp.txt') ?: [] as $l) {
        [$de, $pedido] = json_decode($l, true);
        $pedidos[$de][] = $pedido;
    }
    confere("cobrança de revendas: $nome, o que foi pedido (".count($pedidos['php']).')', $pedidos['php'], $pedidos['rust']);
};
$a = $cobra($norte, '1538.30', 10, ['competencia' => '2026-11']);
$b2 = $cobra($so, '99.90', 28);
$casos = ['no passado' => $cobra($so, '50', -3), 'para hoje' => $cobra($so, '50', 0), 'longe demais' => $cobra($so, '50', 29), 'pequena demais' => $cobra($so, '2.99', 5), 'recebida' => $cobra($so, '50', 5, ['status' => 'pago']), 'avulsa' => $cobra($so, '50', 5, ['tipo' => 'avulsa'])];
$recusada = $cobra($so, '66.66', 5);
copiar(COMPARA);
$noBanco('emitir', 'ana', $a, 'emitir');
$noBanco('emitir para daqui a 28 dias', 'ana', $b2, 'emitir');
// O que nem chega ao Mercado Pago: o PHP grava a recusa como erro da cobrança; aqui ela só é dita, e nada muda.
$comRecado = $soEstas;
$soEstas = array_values(array_diff($soEstas, ['cobrancas', 'auditorias']));
$antes = [linhasDe('rust.cobrancas'), linhasDe('rust.auditorias')];
$noBanco('emitir de novo', 'ana', $a, 'emitir');
foreach ($casos as $x => $c) {
    $noBanco("emitir a $x", 'ana', $c, 'emitir');
}
$noBanco('emitir sem poder', 'tudo', $a, 'emitir');
confere('cobrança de revendas: recusada não muda nada', $antes, [linhasDe('rust.cobrancas'), linhasDe('rust.auditorias')]);
$soEstas = $comRecado;
$db->exec("DELETE FROM teste.auditorias WHERE alteracoes LIKE '%mp_erro%' AND alteracoes NOT LIKE '%mp_payment_id%'");
$db->exec('UPDATE teste.cobrancas SET mp_erro=NULL');
copiar(COMPARA);
sleep(61); // O PHP só deixa emitir dez por minuto.
$noBanco('emitir a que o Mercado Pago recusa', 'ana', $recusada, 'emitir');
$noBanco('conferir a que não foi paga', 'ana', $a, 'conferir');
$noBanco('conferir sem poder', 'tudo', $a, 'conferir');
$noBanco('conferir a que não tem boleto', 'ana', $recusada, 'conferir');
$responde(70000 + $b2, ['id' => 70000 + $b2, 'status' => 'cancelled', 'status_detail' => 'expired']);
$noBanco('conferir a cancelada', 'ana', $b2, 'conferir');
$responde(70000 + $a, ['id' => 70000 + $a, 'status' => 'approved', 'status_detail' => 'accredited', 'date_approved' => '2026-12-01T23:30:00.000-04:00', 'transaction_amount' => 1538.3, 'transaction_details' => ['total_paid_amount' => 1540.07]]);
// A conta e a baixa: lá são duas linhas na auditoria; aqui, uma, com o mesmo conteúdo.
$soEstas = array_values(array_diff($soEstas, ['auditorias']));
$ate = array_map(fn ($o) => max(array_column(linhasDe("$o.auditorias"), 'id')), ['teste' => 'teste', 'rust' => 'rust']);
$noBanco('conferir a paga', 'ana', $a, 'conferir');
$juntas = function (string $o) use ($ate): array {
    $r = [];
    foreach (linhasDe("$o.auditorias") as $l) {
        foreach ($l['id'] > $ate[$o] ? json_decode($l['alteracoes'] ?? '[]', true) : [] as $campo => $v) {
            // A hora da conferência, que lá não vai para a auditoria, e a origem, que lá se perde.
            if (in_array($campo, ['mp_conferido_em', 'origem_type', 'origem_id'], true)) {
                continue;
            }
            $r[$l['auditavel_type'].' '.$l['auditavel_id'].' '.$l['user_id'].' '.$campo] ??= $v;
            $r[$l['auditavel_type'].' '.$l['auditavel_id'].' '.$l['user_id'].' '.$campo]['para'] = is_numeric($v['para'] ?? null) ? (float) $v['para'] : $v['para'] ?? null;
        }
    }
    ksort($r);

    return $r;
};
confere('cobrança de revendas: a baixa na auditoria', $juntas('teste'), $juntas('rust'));
copiar(COMPARA);
$soEstas = null;
foreach ($login as $q => $l) {
    $n = pedir('GET', PHP_.'/financeiro/cobranca-revendas', [$l['cookie']])[0];
    confere("cobrança de revendas: $q abre ($n)", [$n, $n === 200], [pedir('GET', RUST.'/api/cobranca-revendas', [$l['cookie']])[0], pedir('GET', RUST.'/api/cobranca-revendas/porta', [$l['cookie']])[0] < 300]);
}
if (getenv('SO') === 'boletos') {
    exit($falhas ? 1 : 0);
}

$lerSessao = null;

// ---- o que a tela lê ------------------------------------------------------------------------
$sem = pedir('POST', RUST.'/api/tarefas/'.($b ?? 1).'/bloquear', [$login['ana']['cookie'], 'Content-Type: application/json'], '{"motivo":"x"}');
$fora = pedir('GET', RUST.'/api/quadro', []);
echo ($sem[0] === 419 && $fora[0] === 401 ? 'ok   ' : 'FALHA')." sem token: {$sem[0]}; sem login: {$fora[0]}\n";
$falhas += ! ($sem[0] === 419 && $fora[0] === 401);
echo "\n$passos ações nos dois; $falhas falhas\n";
exit($falhas ? 1 : 0);
