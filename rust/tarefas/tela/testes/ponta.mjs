// O quadro de ponta a ponta: navegador, programa e banco de verdade, com o login do AlfaMatriz.
// Uso: node ponta.mjs <programa> <pasta dos prints>   (precisa do banco do `testar-local --mysql`)
import { spawn } from 'node:child_process';
import { createCipheriv, createHmac, randomBytes } from 'node:crypto';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { createServer, request } from 'node:http';
import mysql from 'mysql2/promise';
import { chromium } from 'playwright';

const [programa, prints] = process.argv.slice(2);
mkdirSync(prints, { recursive: true });
const { DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD } = process.env;
// Em partes que rodam ao mesmo tempo, cada uma com o seu banco e as suas portas: PARTE=0/2 e PARTE=1/2.
const [parte, partes] = (process.env.PARTE ?? '0/1').split('/').map(Number);
const BANCO = `${DB_DATABASE}_${parte}`;
const db = await mysql.createConnection({ host: DB_HOST, port: Number(DB_PORT), user: DB_USERNAME, password: DB_PASSWORD, multipleStatements: true, dateStrings: true });
await db.query(`DROP DATABASE IF EXISTS \`${BANCO}\`; CREATE DATABASE \`${BANCO}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; USE \`${BANCO}\``);
const sql = async (q, v = []) => (await db.query(q, v))[0];
const um = async (q, v) => Object.values((await sql(q, v))[0] ?? {})[0];

// ---- o banco ----------------------------------------------------------------------------------
const estrutura = readFileSync(new URL('../../banco/estrutura.sql', import.meta.url), 'utf8');
await sql('SET FOREIGN_KEY_CHECKS=0');
for (const [, t] of estrutura.matchAll(/CREATE TABLE `(\w+)`/g)) await sql(`DROP TABLE IF EXISTS \`${t}\``);
await sql(estrutura);
await sql(`INSERT INTO users (id,name,email,password,primeiro_acesso) VALUES (1,'Ana Lima','ana@x','x',0),(2,'Bia Souza','bia@x','x',0),(3,'Caio Reis','caio@x','x',0),(4,'Painel','p@x','x',0);
    INSERT INTO perfis (id,nome,slug,nao_expira_por_ociosidade) VALUES (1,'Admin','admin',0),(2,'Membro','membro',0),(3,'Exibição','exibicao',1);
    INSERT INTO permissoes (id,recurso,descricao) VALUES (1,'tarefas','x'),(2,'tarefas_triagem','x'),(3,'agenda','x'),(4,'secretario','x'),(5,'central_ia','x'),(6,'dashboard','x'),(7,'revendas','x'),(8,'financeiro','x'),(9,'cobrancas','x'),(10,'manutencao','x'),(11,'usuarios','x'),(12,'relatorios','x'),(13,'leads','x'),(14,'monitor','x'),(15,'monitor_hostinger','x');
    INSERT INTO perfil_user (user_id,perfil_id) VALUES (1,1),(2,2),(3,2),(4,3);
    INSERT INTO perfil_permissao (perfil_id,permissao_id,ler,incluir,editar,excluir) VALUES (1,1,1,1,1,1),(1,2,1,1,1,1),(1,3,1,1,1,1),(2,1,1,1,1,0),(2,3,1,1,1,0),(3,1,1,0,0,0);
    INSERT INTO perfil_permissao (perfil_id,permissao_id,ler) SELECT 1,id,1 FROM permissoes WHERE id>3;
    INSERT INTO sistemas (id,nome,slug,natureza) VALUES (7,'AlfaGym','alfagym','produto'),(8,'AlfaMatriz','alfamatriz','interno');`);
/** A hora que o Laravel gravaria: a de São Paulo, sem fuso. */
const AGORA = '(UTC_TIMESTAMP() - INTERVAL 3 HOUR)';
const nasceu = async (titulo, c = {}) => {
    const t = { tipo: 'desenvolvimento', prioridade: 'media', status: 'backlog', criado_por_id: 1, sistema_id: 7, resumo: 'Resumo de teste', ...c };
    const { apontado, ...campos } = t;
    const { insertId } = await sql(`INSERT INTO tarefas SET ?, titulo=?, created_at=${AGORA}-INTERVAL 3 HOUR, updated_at=${AGORA}-INTERVAL 3 HOUR`, [campos, titulo]);
    await sql(`INSERT INTO tarefa_eventos SET ?, entrou_em=${AGORA}-INTERVAL 3 HOUR`, [{ tarefa_id: insertId, user_id: 1, para_status: t.status, apontado_id: apontado ?? null }]);
    return insertId;
};
const avisou = async (pessoa, titulo, c = {}) => (await sql(`INSERT INTO notificacoes SET ?, created_at=${AGORA}, updated_at=${AGORA}`, [{ destinatario_id: pessoa, tipo: 'pergunta', nivel: 'atencao', sonora: 1, icone: 'duvida', titulo, meta: 'AlfaGym', rota: 'http://velho/tarefas', ...c }])).insertId;
const linha = async (id) => (await sql('SELECT * FROM tarefas WHERE id=?', [id]))[0];
const etapa = async (id) => (await linha(id)).status;

// ---- o login, como o Laravel o escreve ----------------------------------------------------------
const chave = randomBytes(32);
const COOKIE = 'alfamatriz-session';
const hmac = (algoritmo, texto) => createHmac(algoritmo, chave).update(texto).digest('hex');
const fechar = (texto) => {
    const iv = randomBytes(16);
    const cifra = createCipheriv('aes-256-cbc', chave, iv);
    const value = Buffer.concat([cifra.update(texto), cifra.final()]).toString('base64');
    const ivb = iv.toString('base64');
    return Buffer.from(JSON.stringify({ iv: ivb, value, mac: hmac('sha256', ivb + value), tag: '' })).toString('base64');
};
async function login(pessoa) {
    const id = randomBytes(20).toString('hex');
    const token = randomBytes(20).toString('hex');
    await sql('INSERT INTO sessions SET ?', [{ id, user_id: pessoa, payload: Buffer.from(`a:1:{s:6:"_token";s:40:"${token}";}`).toString('base64'), last_activity: Math.floor(Date.now() / 1000) }]);
    return { id, cookie: encodeURIComponent(fechar(`${hmac('sha1', `${COOKIE}v2`)}|${id}`)) };
}

// O AlfaMatriz de mentira: só para ver para onde a tela manda quem precisa entrar ou sair.
// Em `/quadro/` ele repassa ao programa, como o nginx faz no servidor.
// Em `/sessao` ele renova o cookie do login, que é o que o PHP faz em toda resposta.
const renovacoes = [];
const matriz = createServer((p, r) => {
    if (p.url === '/sessao') {
        const c = (p.headers.cookie ?? '').split('; ').find((x) => x.startsWith(`${COOKIE}=`));
        renovacoes.push(c);
        if (!c) return r.writeHead(401).end('{}');
        return r.setHeader('set-cookie', `${c}; Max-Age=7200; Path=/; HttpOnly; SameSite=Lax`).end('{}');
    }
    if (!p.url.startsWith('/quadro/')) return r.setHeader('content-type', 'text/html').end(`<h1>matriz ${p.method} ${p.url}</h1>`);
    const ida = request({ port: 8150 + parte, host: '127.0.0.1', path: p.url.slice(7), method: p.method, headers: p.headers }, (v) => { r.writeHead(v.statusCode, v.headers); v.pipe(r); });
    r.on('close', () => ida.destroy());
    ida.on('error', () => r.destroy());
    p.pipe(ida);
}).listen(8190 + parte);
// O AlfaMonitor de mentira: as respostas gravadas do de verdade, as mesmas que o PHP leu para o gabarito.
const pedidosAoMonitor = [];
const alfamonitor = createServer((p, r) => {
    const u = new URL(p.url, 'http://x');
    const c = u.pathname.replace('/api/v1/', '');
    pedidosAoMonitor.push(c);
    if (p.headers.authorization !== 'Bearer segredo') return r.writeHead(401).end('{}');
    if (c === 'relatorio/exportar') return r.setHeader('content-type', 'text/csv').end('sistema;no ar\nGym;99,9\n');
    const nome = { acesso: 'acesso-AlfaGym', incidentes: `incidentes-${u.searchParams.get('estado')}`, relatorio: 'relatorio-7d' }[c] ?? c.replace('clientes/', 'cliente-').replace('servidores/', 'servidor-').replaceAll(':', '-');
    try { r.end(readFileSync(new URL(`../../alfamonitor/${nome}.json`, import.meta.url))); } catch { r.writeHead(404).end('{}'); }
}).listen(8230 + parte);
// Um sistema da Alfa de mentira, pelo contrato. Anota o que chegou.
const pedidosAoSistema = [];
const sistema = createServer(async (p, r) => {
    let t = '';
    for await (const b of p) t += b;
    const corpo = JSON.parse(t || '{}');
    pedidosAoSistema.push([p.url.replace('/api/matriz/v1', ''), corpo]);
    const dados = p.url.endsWith('/clientes') ? { id_externo: 'c-1', status: 'pendente' } : p.url.endsWith('/revendas') ? { id_externo: 'r-1' }
        : p.url.endsWith('/bloquear') ? { status: 'bloqueado' } : { id_externo: 'l-1', status: 'ativo', plano: corpo.tipo, inicio_em: '2026-01-01', fim_em: corpo.tipo === 'anual' ? '2099-12-31' : '2099-01-31' };
    if (p.headers['x-matriz-key'] !== 'chave' || corpo.nome === 'Academia Recusada') return r.writeHead(409).end('{"erro":{"mensagem":"Este CNPJ já tem cadastro."}}');
    // Como o AlfaGym de verdade: sem estes três, ele não cria a academia.
    const falta = p.url.endsWith('/clientes') && ['cidade', 'uf', 'telefone'].find((k) => !corpo[k]);
    if (falta) return r.writeHead(422).end(JSON.stringify({ erro: { mensagem: `${falta}: ${falta} é obrigatório` } }));
    r.end(JSON.stringify({ contrato: '1.0', dados }));
}).listen(8250 + parte);
// O Mercado Pago de mentira: nenhum boleto sai daqui. `noMercadoPago` diz como está cada pagamento.
const noMercadoPago = {};
const pedidosAoMercadoPago = [];
const mercadoPago = createServer(async (p, r) => {
    let t = '';
    for await (const b of p) t += b;
    const corpo = JSON.parse(t || 'null');
    pedidosAoMercadoPago.push([p.method, p.url, p.headers['x-idempotency-key'], corpo]);
    if (p.headers.authorization !== 'Bearer segredo-mp') return r.writeHead(401).end('{}');
    if (p.method === 'GET') return r.end(JSON.stringify(noMercadoPago[p.url.split('/').pop()] ?? { status: 'pending' }));
    const id = 800 + pedidosAoMercadoPago.length;
    r.writeHead(201).end(JSON.stringify({ id, status: 'pending', status_detail: 'pending_waiting_payment', date_of_expiration: corpo.date_of_expiration, transaction_details: { external_resource_url: 'https://exemplo.invalid/boleto', digitable_line: `23790.${id}` } }));
}).listen(8270 + parte);
const DENTRO = `http://localhost:${8190 + parte}/quadro/`;
const URL_ = `http://127.0.0.1:${8150 + parte}/`;
const servidor = spawn(programa, {
    stdio: 'inherit',
    env: { ...process.env, QUADRO_PORTA: String(8150 + parte), DB_DATABASE: BANCO, APP_KEY: `base64:${chave.toString('base64')}`, APP_NAME: 'AlfaMatriz', APP_URL: `http://127.0.0.1:${8190 + parte}`, SESSION_LIFETIME: '40', FILESYSTEM_PUBLIC_ROOT: `${prints}/anexos-${parte}`, ALFAMONITOR_URL: 'https://monitor.exemplo', ALFAMONITOR_API_URL: `http://127.0.0.1:${8230 + parte}`, ALFAMONITOR_API_TOKEN: 'segredo', MERCADOPAGO_ACCESS_TOKEN: 'segredo-mp', MERCADOPAGO_URL: `http://127.0.0.1:${8270 + parte}` },
});
for (let i = 0; ; i++) {
    if (await fetch(`${URL_}saude`).then((r) => r.ok, () => false)) break;
    if (i > 80) throw new Error('o programa não subiu');
    await new Promise((r) => setTimeout(r, 100));
}

// ---- o navegador --------------------------------------------------------------------------------
const navegador = await chromium.launch();
const COMPUTADOR = { width: 1440, height: 900 };
const CELULAR = { width: 390, height: 844 };
const igual = (achou, esperado, o_que) => {
    if (JSON.stringify(achou) !== JSON.stringify(esperado)) throw new Error(`${o_que}: esperava ${JSON.stringify(esperado)}, veio ${JSON.stringify(achou)}`);
};
const certo = (v, o_que) => { if (!v) throw new Error(o_que); };
const erros = [];
const abertos = [];
async function como(pessoa, { onde = '', viewport = COMPUTADOR, claro = false, aviso = false, relogio = false, quem = navegador, base = URL_ } = {}) {
    // O aviso de entrada fica para o teste dele: nos outros, taparia o quadro.
    if (!aviso) await sql("UPDATE users SET espera_silenciada_ate=NOW()+INTERVAL 1 DAY WHERE id=?", [pessoa]);
    const s = await login(pessoa);
    const contexto = await quem.newContext({ viewport, hasTouch: viewport === CELULAR, permissions: ['clipboard-read', 'clipboard-write'] });
    abertos.push(contexto);
    await contexto.addCookies([{ name: COOKIE, value: s.cookie, url: new URL('/', base).href }]);
    await contexto.addInitScript((c) => localStorage.setItem('alfamatriz:tema', c ? 'claro' : 'escuro'), claro);
    contexto.setDefaultTimeout(8_000);
    const p = await contexto.newPage();
    if (relogio) await p.clock.install();
    p.sessao = s.id;
    p.on('pageerror', (e) => erros.push(e.stack ?? e.message));
    // Recusa do servidor é resposta esperada; o resto do que cai no console é defeito.
    p.on('console', (m) => m.type() === 'error' && !/status of 4\d\d/.test(m.text()) && erros.push(m.text()));
    p.on('response', async (r) => (r.status() >= 500 || (r.status() >= 400 && r.status() !== 401 && r.request().method() === 'GET')) && erros.push(`${r.status()} ${r.url()} ${(await r.text().catch(() => '')).slice(0, 200)}`));
    await p.goto(base + onde);
    await p.getByRole('navigation', { name: 'Tarefas' }).waitFor();
    p.foto = (nome) => p.screenshot({ path: `${prints}/p-${nome}.png` });
    p.card = (id) => p.locator(`[data-quadro] article[data-tarefa="${id}"]`);
    p.coluna = (e) => p.locator(`section[data-status=${e}]`);
    p.painel = p.getByRole('dialog');
    p.abrir = async (id) => { await p.card(id).locator('[data-card-titulo]').click(); await p.painel.getByText(`#${id}`, { exact: true }).first().waitFor(); };
    p.menu = async (id, opcao) => {
        await p.card(id).getByRole('button', { name: /^Mover/ }).click();
        await p.card(id).locator('[data-menu-mover]').getByRole('button', { name: opcao }).click();
    };
    return p;
}
/** Rosto e prioridade ficam à vista; sistema tem o seu botão; o resto mora no "Mais". */
const filtrar = async (p, chave, ...nomes) => {
    const aVista = { prioridade: 'Prioridade', responsavel: 'Responsável' }[chave];
    for (const nome of nomes) {
        if (aVista) await p.getByRole('group', { name: aVista }).getByRole('button', { name: nome, exact: true }).click();
        else {
            await p.locator(`[data-filtro=${chave === 'sistema' ? 'sistema' : 'mais'}]`).click();
            await p.locator(`[data-secao=${chave}]`).getByRole('button', { name: nome }).click();
        }
    }
};
const chega = async (o_que, f, esperado) => {
    let v;
    for (let i = 0; i < 60; i++) {
        v = await f();
        if (JSON.stringify(v) === JSON.stringify(esperado)) return;
        await new Promise((r) => setTimeout(r, 80));
    }
    igual(v, esperado, o_que);
};
const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');
writeFileSync(`${prints}/print.png`, png);

const cenarioDoFaturamento = `DELETE FROM cobrancas; DELETE FROM faturamento_snapshot; DELETE FROM precos_atacado; DELETE FROM cliente_sistema; DELETE FROM clientes; DELETE FROM revendas;
    INSERT INTO revendas (id,nome,ativo,cobranca_por_cliente,dia_vencimento) VALUES (5,'Revenda Sul',1,0,NULL),(6,'Revenda Norte',1,1,11);
    INSERT INTO precos_atacado (sistema_id,revenda_id,nome,preco_base,unidades_inclusas,valor_excedente_unidade,limite_unidades,ordem,vigencia_inicio) VALUES (7,NULL,'Start',99.90,2,NULL,2,1,'2026-01-01'),(7,NULL,'Growth',249,9,NULL,9,2,'2026-01-01'),(7,6,'Por cliente',0,0,89.90,NULL,0,'2026-01-01');
    INSERT INTO clientes (id,nome,revenda_id,ativo) VALUES (70,'Loja Um',5,1),(71,'Loja Dois',5,1),(72,'Loja Três',6,1),(73,'Loja Cortesia',6,1);
    INSERT INTO cliente_sistema (cliente_id,sistema_id,ativo,faturavel) VALUES (70,7,1,1),(71,7,1,1),(72,7,1,1),(73,7,1,0)`;
const cenarioDasReceitas = `DELETE FROM cobranca_anexos; DELETE FROM movimentacoes_financeiras; DELETE FROM contas_financeiras; ${cenarioDoFaturamento};
    INSERT INTO contas_financeiras (id,nome,tipo,saldo) VALUES (1,'Banco','corrente',100),(2,'Gaveta','caixa',0);
    INSERT INTO movimentacoes_financeiras (conta_financeira_id,tipo,descricao,valor,saldo_resultante,data) VALUES (1,'entrada','Antes',100,100,'2026-01-01');
    INSERT INTO cobrancas (id,descricao,valor,data_vencimento,status,tipo,conta_financeira_id,cliente_id,revenda_id) VALUES (1,'Mensalidade',50,'2026-02-10','pendente','locacao_cliente',1,70,5),(2,'Aula',20,DATE(${AGORA}),'pendente','avulsa',NULL,NULL,NULL),(3,'Velha',9,'2026-03-01','cancelado','avulsa',1,70,5)`;
const semReceitas = `DELETE FROM cobranca_anexos; DELETE FROM movimentacoes_financeiras; DELETE FROM contas_financeiras; DELETE FROM cobrancas; DELETE FROM precos_atacado; DELETE FROM cliente_sistema; DELETE FROM clientes; DELETE FROM revendas; DELETE FROM perfil_permissao WHERE permissao_id IN (22,23) OR (permissao_id=9 AND perfil_id=2); DELETE FROM permissoes WHERE id IN (22,23); UPDATE perfil_permissao SET incluir=0, editar=0, excluir=0, imprimir=0 WHERE permissao_id=9`;
const semDespesas = `DELETE FROM conta_pagar_anexos; DELETE FROM contas_pagar; DELETE FROM contas_fixas_pagar; DELETE FROM movimentacoes_financeiras; DELETE FROM contas_financeiras; DELETE FROM fornecedores; DELETE FROM contas; DELETE FROM subcategorias; DELETE FROM categorias; DELETE FROM centros_custo; DELETE FROM perfil_permissao WHERE permissao_id IN (22,24); DELETE FROM permissoes WHERE id IN (22,24)`;
const cenarioDasDespesas = `${semDespesas}; INSERT INTO permissoes (id,recurso,descricao) VALUES (24,'contas_pagar','x');
    INSERT INTO contas_financeiras (id,nome,tipo,saldo) VALUES (1,'Banco','corrente',100),(2,'Gaveta','caixa',0);
    INSERT INTO movimentacoes_financeiras (conta_financeira_id,tipo,descricao,valor,saldo_resultante,data) VALUES (1,'entrada','Antes',100,100,'2026-01-01');
    INSERT INTO fornecedores (id,razao_social,nome_fantasia,ativo) VALUES (5,'Rede Ltda','Rede',1); INSERT INTO categorias (id,nome) VALUES (1,'Fixas'); INSERT INTO subcategorias (id,categoria_id,nome) VALUES (1,1,'Casa'); INSERT INTO contas (id,subcategoria_id,nome,ativo) VALUES (1,1,'Luz',1); INSERT INTO centros_custo (id,nome,ativo) VALUES (1,'Alfa',1);
    INSERT INTO contas_pagar (id,descricao,valor,data_vencimento,status,conta_financeira_id,fornecedor_id,data_pagamento,valor_pago) VALUES (1,'Conta de luz',50,'2026-02-10','em_aberto',1,5,NULL,NULL),(2,'Café',20,DATE(${AGORA}),'em_aberto',NULL,NULL,NULL,NULL),(3,'Velha',9,'2026-03-01','cancelado',1,NULL,NULL,NULL),(4,'Paga pelo Gestor',70,DATE(${AGORA}),'pago',NULL,5,DATE(${AGORA}),70)`;
const semCaixa = `${semDespesas}; DELETE FROM perfil_permissao WHERE permissao_id=8 AND perfil_id=2; UPDATE perfil_permissao SET incluir=0, editar=0, excluir=0 WHERE permissao_id=8`;
/** 8 é o Financeiro; o lançamento 50 é da despesa 5, paga pelo PHP, que não diz a origem. */
const cenarioDoCaixa = `${cenarioDasDespesas};
    UPDATE contas_financeiras SET saldo=-6 WHERE id=1; DELETE FROM movimentacoes_financeiras;
    INSERT INTO contas_pagar (id,descricao,valor,data_vencimento,status,conta_financeira_id,fornecedor_id,data_pagamento,valor_pago) VALUES (5,'Internet',6,DATE(${AGORA}),'pago',1,5,DATE(${AGORA}),6);
    INSERT INTO movimentacoes_financeiras (id,conta_financeira_id,tipo,descricao,valor,saldo_resultante,data) VALUES (50,1,'saida','Internet',6,-6,DATE(${AGORA}))`;
const PDF = Buffer.from('%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF');
const semFaturamento = `DELETE FROM cobrancas; DELETE FROM faturamento_snapshot; DELETE FROM precos_atacado; DELETE FROM cliente_sistema; DELETE FROM clientes; DELETE FROM revendas; DELETE FROM notificacoes WHERE tipo='faturamento'; DELETE FROM perfil_permissao WHERE permissao_id IN (20,21); DELETE FROM permissoes WHERE id IN (20,21)`;
const testes = {
    async 'criar pelo formulário, com anexo e checklist'() {
        const p = await como(1);
        await p.getByRole('button', { name: '+ Nova tarefa' }).first().click();
        const f = p.getByRole('dialog');
        await f.getByLabel('Título').fill('Exportar relatório em PDF');
        await f.getByLabel('Resumo').fill('Botão na tela de relatórios');
        await f.getByLabel('Tipo').selectOption('desenvolvimento');
        await f.getByLabel('Sistema').selectOption('7');
        await f.getByLabel('Prioridade').selectOption('alta');
        await f.getByLabel('Responsável').selectOption('2');
        await f.getByLabel('Quem pediu').fill('Academia Teste');
        await f.getByLabel('Combinado para', { exact: true }).check();
        await f.getByLabel('Data combinada com o cliente').fill('2027-01-20');
        await f.locator('input[type=file]').setInputFiles(`${prints}/print.png`);
        await f.getByRole('button', { name: 'Checklist' }).click();
        await f.getByLabel('Novo item').fill('desenhar'); await p.keyboard.press('Enter');
        await f.getByLabel('Novo item').fill('testar');
        await p.foto('01-formulario');
        await f.getByRole('button', { name: 'Salvar' }).click();
        await f.waitFor({ state: 'detached' });
        const t = (await sql("SELECT * FROM tarefas WHERE titulo='Exportar relatório em PDF'"))[0];
        igual([t.status, t.prioridade, t.responsavel_id, t.pedido_por, t.combinado_para], ['backlog', 'alta', 2, 'Academia Teste', '2027-01-20'], 'gravado');
        igual((await sql('SELECT texto FROM tarefa_itens WHERE tarefa_id=? ORDER BY ordem', [t.id])).map((i) => i.texto), ['desenhar', 'testar'], 'itens');
        igual(await um('SELECT COUNT(*) FROM tarefa_anexos WHERE tarefa_id=?', [t.id]), 1, 'anexo');
        await p.card(t.id).waitFor();
    },
    async 'o botão do T3 começa ou reabre a conversa, e é só de uma conta'() {
        const link = 'https://app.t3.codes/threads/0a1b-2c3d/e3ba0367';
        const id = await nasceu('Tarefa ligada', { status: 'aberta', responsavel_id: 2 });
        const vizinha = await nasceu('Vizinha do T3');
        const solta = await nasceu('Solta & sem sistema', { sistema_id: null });
        const pronta = await nasceu('Já encerrada', { status: 'concluida' });
        await sql("UPDATE users SET email='rossinidesouza06@gmail.com' WHERE id=1");
        const p = await como(1);
        await p.card(id).click();
        const f = p.getByRole('dialog');
        await f.getByRole('link', { name: 'Começar no T3' }).waitFor();
        await p.foto('t3-pagina-sem-conversa');
        const campo = f.getByLabel('Link do T3 desta tarefa');
        await campo.fill(link);
        await campo.press('Enter');
        await f.getByRole('link', { name: 'Abrir no T3' }).waitFor();
        igual((await linha(id)).conversa_t3, link, 'gravado');
        await p.foto('t3-pagina');
        await f.getByRole('button', { name: 'Fechar', exact: true }).click();
        const botao = p.card(id).getByRole('link', { name: 'Abrir no T3' });
        await botao.waitFor();
        igual([await botao.getAttribute('href'), await botao.getAttribute('target')], [link, '_blank'], 'leva ao T3');
        await p.foto('t3-cartao');
        // A tarefa quase sempre nasce antes da conversa: sem link, o botão começa uma.
        const novo = async (pagina, n) => {
            const b = pagina.card(n).getByRole('link', { name: 'Começar no T3' });
            await b.waitFor();
            const u = new URL(await b.getAttribute('href'));
            return [u.origin + u.pathname, u.searchParams.get('repo'), u.searchParams.get('prompt'), [...u.searchParams.keys()].length];
        };
        let [onde, repo, pedido, partes] = await novo(p, vizinha);
        igual([onde, repo, partes], ['https://app.t3.codes/new', 'FelipeGat/AlfaGym', 2], 'conversa nova no projeto do sistema');
        certo(pedido.startsWith('TESTE') && pedido.includes('não faça nada') && pedido.includes(`T-${vizinha} `), `fora da produção é teste: ${pedido}`);
        [onde, repo, pedido, partes] = await novo(p, solta);
        igual([onde, repo, partes], ['https://app.t3.codes/new', null, 1], 'sem sistema, sem projeto');
        certo(!pedido.includes('Solta'), 'o título não vai no endereço');
        await p.goto(`${URL_}?tarefa=${pronta}`);
        await p.getByRole('dialog').getByText('Quem pediu').waitFor();
        igual(await p.getByRole('dialog').locator('[data-conversa-t3]').count(), 0, 'encerrada não começa conversa');
        await p.goto(URL_);
        await p.route('**/api/conversas', async (r) => {
            const resposta = await r.fetch();
            const corpo = await resposta.json();
            await r.fulfill({ response: resposta, json: { ...corpo, t3: { ...corpo.t3, ensaio: false } } });
        });
        await p.reload();
        [, , pedido] = await novo(p, vizinha);
        certo(pedido.startsWith(`Dá andamento na tarefa T-${vizinha} do quadro.`) && pedido.includes('conversa_t3') && !pedido.includes('TESTE'), `em produção é para valer: ${pedido}`);
        await p.unrouteAll({ behavior: 'wait' });
        // Puxar o card pelo botão leva o card, e não o link.
        const [de, para] = [await botao.boundingBox(), await p.coluna('backlog').boundingBox()];
        await p.mouse.move(de.x + 60, de.y + 12);
        await p.mouse.down();
        await p.mouse.move(de.x + 70, de.y + 20, { steps: 3 });
        await p.waitForTimeout(80);
        await p.mouse.move(para.x + 90, para.y + 200, { steps: 12 });
        await p.waitForTimeout(80);
        await p.mouse.move(para.x + 91, para.y + 200);
        await p.mouse.up();
        await chega('arrastou pelo botão', () => etapa(id), 'backlog');
        const bia = await como(2);
        igual(await bia.evaluate(async () => 't3' in await (await fetch('api/conversas')).json()), false, 'o link nem chega ao navegador dos outros');
        await bia.card(id).click();
        await bia.getByRole('dialog').getByText('Quem pediu').waitFor();
        igual([await bia.locator('[data-conversa-t3]').count(), await bia.getByText('Link do T3').count()], [0, 0], 'os outros não veem');
        await sql("UPDATE users SET email='ana@x' WHERE id=1");
        await sql('DELETE FROM tarefa_eventos WHERE tarefa_id IN (?)', [[id, vizinha, solta, pronta]]);
        await sql('DELETE FROM tarefas WHERE id IN (?)', [[id, vizinha, solta, pronta]]);
    },
    async 'formulário: bug pede quem e quando, avisa das parecidas e não perde o texto'() {
        const p = await como(2);
        const id = await nasceu('Catraca não libera o aluno');
        await p.card(id).waitFor();
        await p.coluna('aberta').click({ position: { x: 5, y: 5 } }).catch(() => {});
        await p.keyboard.press('n');
        const f = p.getByRole('dialog');
        await f.getByLabel('Título').fill('Catraca não libera aluno novo');
        await f.getByText('Já existem tarefas parecidas em curso:').waitFor();
        await f.getByLabel('Tipo').selectOption('bug');
        await f.getByText('Relato do bug').waitFor();
        await p.foto('02-formulario-bug');
        await p.keyboard.press('Escape');
        await f.getByText('Fechar perde o que você escreveu.').waitFor();
        await f.getByLabel('O que aconteceu').fill('Aluno parado na porta');
        await f.getByLabel('Quem').fill('Aluno João');
        await f.getByLabel('Quando').fill('2026-12-23T18:30');
        await f.getByLabel('Sistema').selectOption('7');
        await f.getByLabel('Sem prazo combinado').check();
        igual(await f.getByLabel('Prioridade').count(), 0, 'quem não tria não escolhe prioridade');
        await f.getByRole('button', { name: 'Salvar' }).click();
        await f.waitFor({ state: 'detached' });
        const t = (await sql("SELECT status,prioridade,defeito_quem FROM tarefas WHERE titulo='Catraca não libera aluno novo'"))[0];
        igual({ ...t }, { status: 'aberta', prioridade: 'nao_definida', defeito_quem: 'Aluno João' }, 'gravado');
    },
    async 'a tarefa anda da bancada até concluída, com cada painel'() {
        const id = await nasceu('Percurso inteiro', { status: 'em_desenvolvimento', responsavel_id: 1 });
        const p = await como(1);
        await p.menu(id, /Em revisão/);
        const m = p.card(id).locator('[data-motivo]');
        certo(await m.getByRole('button', { name: 'Enviar para revisão' }).isDisabled(), 'sem a entrega o botão fica apagado');
        await m.getByLabel('O que foi feito').fill('Novo botão');
        await m.getByLabel('Como testar').fill('Abrir relatórios');
        await m.getByLabel('Quem revisa?').selectOption('2');
        await p.foto('03-entrega');
        await m.getByRole('button', { name: 'Enviar para revisão' }).click();
        await chega('foi para revisão', () => etapa(id), 'em_revisao');
        igual(await um('SELECT o_que_foi_feito FROM tarefa_entregas WHERE tarefa_id=?', [id]), 'Novo botão', 'entrega');
        await p.coluna('em_revisao').locator(`[data-tarefa="${id}"]`).waitFor();
        await p.menu(id, /Em staging/);
        await p.card(id).getByLabel('Quem testa?').selectOption('1');
        await p.card(id).getByRole('button', { name: 'Enviar para staging' }).click();
        await chega('foi para staging', () => etapa(id), 'em_staging');
        await p.card(id).getByRole('button', { name: 'Aprovar staging' }).click();
        await p.card(id).getByText('Staging aprovado').waitFor();
        await p.menu(id, /Em produção/);
        await p.card(id).getByLabel('Versão').fill('v2026.12.24');
        await p.card(id).getByLabel('Quem valida no ar?').selectOption('1');
        await p.card(id).getByRole('button', { name: 'Subiu para produção' }).click();
        await chega('foi para produção', () => etapa(id), 'em_producao');
        await p.menu(id, /Concluída/);
        await p.card(id).getByRole('button', { name: 'Dar por entregue' }).click();
        await p.getByRole('alert').first().waitFor();
        igual(await etapa(id), 'em_producao', 'sem veredito não encerra');
        await p.foto('04-recusa');
        if (await p.card(id).locator('[data-motivo]').count()) await p.card(id).getByRole('button', { name: 'Cancelar', exact: true }).click();
        await p.card(id).getByRole('button', { name: 'Aprovar no ar' }).click();
        await p.card(id).getByText('Produção aprovada').waitFor();
        await p.menu(id, /Concluída/);
        await p.card(id).getByRole('button', { name: 'Dar por entregue' }).click();
        await chega('encerrou', () => etapa(id), 'concluida');
        await p.card(id).waitFor({ state: 'detached' });
        await p.getByRole('button', { name: /\d+ hoje$/ }).click();
        await p.locator(`[data-encerrada="${id}"]`).locator('visible=true').waitFor();
    },
    async 'devolver com motivo e imagem, bloquear e destravar'() {
        const id = await nasceu('Vai voltar', { status: 'em_revisao', responsavel_id: 2, apontado: 1 });
        const p = await como(1);
        await p.menu(id, 'Devolver para correção');
        const m = p.card(id).locator('[data-motivo]');
        await m.locator('textarea').fill('Falta o caso vazio');
        await m.locator('input[type=file]').setInputFiles(`${prints}/print.png`);
        await m.getByRole('button', { name: 'Devolver para correção' }).click();
        await chega('voltou', () => etapa(id), 'em_desenvolvimento');
        await p.card(id).getByText('Falta o caso vazio').waitFor();
        await p.menu(id, 'Marcar como bloqueada');
        await p.card(id).locator('[data-motivo] textarea').fill('Esperando o fornecedor');
        await p.card(id).locator('[data-motivo]').getByRole('button', { name: 'Bloquear tarefa' }).click();
        await p.card(id).getByText('Esperando o fornecedor').waitFor();
        await p.foto('05-voltou-e-bloqueada');
        await p.card(id).getByRole('button', { name: 'Destravar tarefa' }).click();
        await chega('destravou', async () => (await linha(id)).bloqueado_em, null);
    },
    async 'arrastar troca de etapa e de lugar na coluna'() {
        const a = await nasceu('Arrasta A', { status: 'aberta', prioridade: 'baixa', responsavel_id: 2 });
        const b = await nasceu('Arrasta B', { status: 'aberta', prioridade: 'baixa' });
        // Coluna vazia nasce recolhida: com um card, o alvo tem largura.
        await nasceu('Já no backlog');
        const p = await como(1);
        await p.card(b).waitFor();
        const ordem = () => p.coluna('aberta').locator('article').evaluateAll((l) => l.map((e) => Number(e.dataset.tarefa)));
        const arrastar = async (de, x, y, foto) => {
            await de.scrollIntoViewIfNeeded();
            // O card ainda desliza da troca anterior: a mão espera ele parar.
            let c, estava;
            do { estava = c?.y; await p.waitForTimeout(60); c = await de.boundingBox(); } while (c.y !== estava);
            await p.mouse.move(c.x + 60, c.y + c.height - 12);
            await p.mouse.down();
            await p.mouse.move(c.x + 70, c.y + c.height - 4, { steps: 3 });
            await p.waitForTimeout(80);
            await p.mouse.move(x, y, { steps: 12 });
            // Numa mão de verdade o navegador repete o aviso de posição sozinho.
            await p.waitForTimeout(80);
            await p.mouse.move(x + 1, y);
            if (foto) { await p.waitForTimeout(300); await p.foto(foto); }
            await p.mouse.up();
        };
        const antes = await ordem();
        const [cima, baixo] = antes.indexOf(a) < antes.indexOf(b) ? [a, b] : [b, a];
        const alvo = await p.card(cima).boundingBox();
        await arrastar(p.card(baixo), alvo.x + 80, alvo.y + 6);
        await chega('trocaram de lugar', async () => { const o = await ordem(); return o.indexOf(baixo) < o.indexOf(cima); }, true);
        await chega('gravou a ordem', async () => (await linha(baixo)).ordem < (await linha(cima)).ordem, true);
        const coluna = await p.coluna('backlog').boundingBox();
        await arrastar(p.card(a), coluna.x + 90, coluna.y + 200, '06-arrastando');
        await chega('mudou de etapa', () => etapa(a), 'backlog');
        await p.coluna('backlog').locator(`[data-tarefa="${a}"]`).waitFor();
        igual(await p.getByRole('dialog').count(), 0, 'soltar não abre a tarefa');
    },
    async 'painel lateral: editar tudo'() {
        const id = await nasceu('Editar no painel', { responsavel_id: 2 });
        const p = await como(1);
        await p.abrir(id);
        const d = p.painel;
        await d.locator('[data-titulo]').click();
        await d.getByLabel('Título').fill('Título novo'); await p.keyboard.press('Enter');
        await chega('título', async () => (await linha(id)).titulo, 'Título novo');
        await d.getByLabel('Responsável').selectOption('3');
        await chega('responsável', async () => (await linha(id)).responsavel_id, 3);
        await d.getByLabel('Prioridade').selectOption('critica');
        await d.getByLabel('Sistema').selectOption('8');
        await chega('sistema', async () => { const t = await linha(id); return [t.prioridade, t.sistema_id]; }, ['critica', 8]);
        await d.getByRole('button', { name: 'Checklist' }).click();
        await d.getByLabel('Novo item').fill('primeiro'); await p.keyboard.press('Enter');
        await d.getByRole('checkbox', { name: 'primeiro' }).waitFor();
        await d.getByLabel('Novo item').fill('segundo'); await p.keyboard.press('Enter');
        await d.getByRole('checkbox', { name: 'segundo' }).check();
        await chega('item feito', () => um("SELECT feito FROM tarefa_itens WHERE tarefa_id=? AND texto='segundo'", [id]), 1);
        await d.getByLabel('Anexar arquivo').setInputFiles(`${prints}/print.png`);
        await d.getByText('print.png').first().waitFor();
        // Print colado com a tarefa aberta também vira anexo.
        await p.evaluate(() => {
            const dt = new DataTransfer();
            dt.items.add(new File([new Uint8Array([137, 80, 78, 71, 13, 10, 26, 10])], 'colado.log', { type: 'text/plain' }));
            dispatchEvent(new ClipboardEvent('paste', { clipboardData: dt, bubbles: true, cancelable: true }));
        });
        await chega('anexos', () => um('SELECT COUNT(*) FROM tarefa_anexos WHERE tarefa_id=?', [id]), 2);
        await p.foto('07-painel');
        await d.locator('[data-corpo-da-tarefa]').evaluate((e) => e.scrollTo(0, 9999));
        await p.foto('08-painel-fim');
        await d.getByRole('button', { name: 'Subtarefa' }).click();
        const f = p.getByRole('dialog', { name: 'Nova subtarefa' });
        await f.getByLabel('Título').fill('Filha');
        await f.getByRole('button', { name: 'Salvar' }).click();
        await chega('filha', () => um('SELECT COUNT(*) FROM tarefas WHERE tarefa_pai_id=?', [id]), 1);
    },
    async 'arquivar, tirar do arquivo, duplicada e excluir'() {
        const outra = await nasceu('Guardada por outro motivo', { arquivada_em: '2026-12-20 10:00:00', arquivada_por_id: 1, arquivamento_motivo: 'sem_retorno' });
        const [a, b, c] = [await nasceu('Vai para o arquivo'), await nasceu('Original'), await nasceu('Vai sumir')];
        const p = await como(1);
        const acao = async (id, nome) => { await p.abrir(id); await p.painel.getByRole('button', { name: 'Mais ações' }).click(); await p.painel.getByRole('button', { name: nome }).click(); };
        await acao(a, 'Arquivar');
        await p.painel.getByLabel('Por que arquivar?').selectOption('depois');
        await p.painel.getByRole('button', { name: 'Arquivar', exact: true }).last().click();
        await chega('arquivou', async () => (await linha(a)).arquivamento_motivo, 'depois');
        await p.keyboard.press('Escape');
        if (await p.painel.count()) await p.keyboard.press('Escape');
        await p.getByRole('button', { name: 'Arquivadas' }).click();
        await p.card(a).waitFor();
        await p.card(outra).waitFor();
        await filtrar(p, 'motivo', 'Fica para depois');
        await p.card(outra).waitFor({ state: 'detached' });
        await p.card(a).waitFor();
        certo(p.url().includes('motivo=depois'), 'o filtro vai no endereço');
        await p.foto('09-arquivadas');
        await p.getByRole('button', { name: 'Limpar', exact: true }).click();
        await p.card(outra).waitFor();
        await p.abrir(a);
        await p.painel.getByRole('button', { name: /(Tirar|Trazer|Desarquivar|Voltar para o quadro)/ }).first().click();
        await chega('voltou', async () => (await linha(a)).arquivada_em, null);
        if (await p.painel.count()) await p.painel.getByRole('button', { name: 'Fechar' }).first().click();
        await p.getByRole('navigation', { name: 'Tarefas' }).getByRole('button', { name: 'Quadro' }).click();
        await acao(a, 'Marcar como duplicada');
        await p.painel.getByLabel('Duplicada de qual tarefa?').fill(`#${b}`);
        await p.painel.getByRole('button', { name: 'Cancelar como duplicada' }).click();
        await chega('duplicada', async () => { const t = await linha(a); return [t.status, t.duplicada_de_id]; }, ['cancelada', b]);
        await p.painel.getByRole('button', { name: 'Fechar' }).first().click();
        await acao(c, 'Excluir');
        certo(await linha(c), 'o primeiro clique só pergunta');
        await p.painel.getByRole('button', { name: 'Confirmar exclusão' }).click();
        await chega('excluiu', () => linha(c), undefined);
        await p.painel.waitFor({ state: 'detached' });
    },
    async 'conversa: perguntar, chegar na outra pessoa, responder e corrigir'() {
        const id = await nasceu('Conversa dos dois', { responsavel_id: 2 });
        const ana = await como(1);
        const bia = await como(2);
        await ana.abrir(id);
        await ana.painel.getByRole('button', { name: /^Conversa( \d+)?$/ }).click();
        await ana.painel.getByLabel('Mensagem', { exact: true }).click();
        await ana.keyboard.type('@bia');
        await ana.painel.getByRole('option', { name: 'Bia Souza' }).waitFor();
        await ana.keyboard.press('Enter');
        await ana.keyboard.type('pode subir hoje?');
        await ana.painel.getByText('A tarefa vai ficar aguardando a resposta de Bia Souza').waitFor();
        await ana.foto('10-conversa');
        await ana.keyboard.press('Enter');
        await bia.card(id).getByText('Aguardando resposta').waitFor();
        await bia.getByRole('button', { name: /O que espera você/ }).click();
        await bia.foto('11-espera');
        await bia.locator('[data-espera=pergunta]').filter({ hasText: `#${id}` }).getByRole('button', { name: 'Responder' }).click();
        await bia.painel.getByLabel('Mensagem', { exact: true }).fill('Pode sim');
        await bia.painel.getByRole('button', { name: 'Responder' }).click();
        await ana.painel.getByText('Pode sim').waitFor();
        await chega('a bola voltou', async () => (await linha(id)).pergunta_em, null);
        await bia.painel.getByRole('button', { name: 'corrigir' }).click();
        await bia.painel.getByLabel('Mensagem', { exact: true }).fill('Pode, depois das 18h');
        await bia.painel.getByRole('button', { name: 'Salvar' }).click();
        await bia.painel.getByText('editada').waitFor();
        await bia.painel.getByRole('button', { name: 'Fechar' }).first().click();
        await bia.getByRole('button', { name: 'Abrir as conversas das tarefas' }).click();
        await bia.locator(`[data-conversa="${id}"]`).waitFor();
        await bia.getByRole('button', { name: 'Som dos avisos' }).click();
        await chega('som desligado', () => um('SELECT aviso_sonoro FROM users WHERE id=2'), 0);
        await bia.foto('12-conversas');
        await bia.locator(`[data-conversa="${id}"]`).click();
        await bia.getByRole('region', { name: 'Conversas das tarefas' }).getByText('Pode, depois das 18h').waitFor();
    },
    async 'prévia da conversa no card, e da conversa para a tarefa'() {
        const id = await nasceu('Prévia no card', { status: 'em_desenvolvimento', responsavel_id: 2 });
        const ana = await como(1);
        const bia = await como(2);
        const previa = bia.card(id).locator('[data-card-previa]');
        igual(await previa.count(), 0, 'sem mensagem, sem prévia');
        await sql(`INSERT INTO tarefa_comentarios (tarefa_id,autor_id,corpo,created_at,updated_at) VALUES (?,1,?,${AGORA},${AGORA})`, [id, 'Subi a correção.\nPode olhar? ' + 'x'.repeat(200)]);
        await previa.getByText('Subi a correção. Pode olhar?').waitFor();
        certo(/^Ana: .*\.\.\.\s*1 nova$/s.test((await previa.innerText()).trim()), `quem, corte e nova: ${await previa.innerText()}`);
        certo((await ana.card(id).locator('[data-card-previa]').innerText()).startsWith('Você: Subi'), 'para quem escreveu é Você');
        await bia.foto('50-previa-no-card');
        await previa.click();
        await bia.painel.getByLabel('Mensagem', { exact: true }).waitFor();
        await bia.painel.getByRole('button', { name: 'Fechar' }).first().click();
        await bia.painel.waitFor({ state: 'detached' });
        await chega('lida, a marca some', () => previa.getByText('1 nova').count(), 0);
        await previa.focus(); await bia.keyboard.press('Enter');
        await bia.painel.getByLabel('Mensagem', { exact: true }).waitFor();
        await bia.painel.getByRole('button', { name: 'Fechar' }).first().click();
        await bia.painel.waitFor({ state: 'detached' });

        await bia.getByRole('button', { name: 'Abrir as conversas das tarefas' }).click();
        await bia.foto('51-previa-na-lista');
        await bia.locator(`[data-conversa="${id}"]`).click();
        await bia.getByRole('region', { name: 'Conversas das tarefas' }).getByRole('button', { name: 'Abrir tarefa' }).waitFor();
        await bia.foto('52-conversa-aberta');
        await bia.evaluate(() => document.documentElement.classList.add('theme-light')); await bia.waitForTimeout(200);
        await bia.foto('53-conversa-aberta-claro'); await bia.evaluate(() => document.documentElement.classList.remove('theme-light'));
        await bia.getByRole('region', { name: 'Conversas das tarefas' }).getByRole('heading', { name: 'Prévia no card' }).click();
        await bia.painel.getByText(`#${id}`, { exact: true }).first().waitFor();
        igual(await bia.painel.getByLabel('Mensagem', { exact: true }).count(), 0, 'abre na tarefa, e não na conversa');
        igual(await bia.getByRole('region', { name: 'Conversas das tarefas' }).count(), 0, 'a conversa sai da frente');
        // A pergunta em aberto já mostra o texto dela: a prévia não repete.
        await bia.keyboard.press('Escape');
        await sql(`UPDATE tarefas SET pergunta_em=${AGORA}, pergunta_de_id=1, pergunta_para_id=2, rodadas=1, updated_at=${AGORA} WHERE id=?`, [id]);
        await bia.card(id).getByText('Aguardando resposta').waitFor();
        igual(await previa.count(), 0, 'com pergunta em aberto, sem prévia repetida');
    },
    async 'o que ficou escrito na conversa não se perde'() {
        const id = await nasceu('Rascunho guardado', { responsavel_id: 1 });
        const p = await como(1);
        const abrir = async () => { await p.abrir(id); await p.painel.getByRole('button', { name: /^Conversa( \d+)?$/ }).click(); };
        const campo = p.painel.getByLabel('Mensagem', { exact: true });
        await abrir();
        await campo.fill('primeira'); await p.keyboard.press('Enter');
        await p.painel.getByText('primeira').waitFor();
        await chega('a caixa esvazia', () => campo.inputValue(), '');
        await campo.fill('pela metade');
        await p.painel.getByRole('button', { name: 'corrigir' }).click();
        igual(await campo.inputValue(), 'primeira', 'corrigindo a antiga');
        await p.painel.getByRole('button', { name: 'cancelar' }).click();
        igual(await campo.inputValue(), 'pela metade', 'volta o que estava escrito');
        await p.painel.getByRole('button', { name: 'Fechar' }).first().click();
        await p.painel.waitFor({ state: 'detached' });
        await abrir();
        igual(await campo.inputValue(), 'pela metade', 'guardado ao fechar');
    },
    async 'criação rápida nasce na coluna em que foi escrita'() {
        const p = await como(1);
        await p.coluna('backlog').getByLabel(/^Nova tarefa em/).fill('Rápida no backlog');
        await p.keyboard.press('Enter');
        const f = p.getByRole('dialog', { name: 'Nova tarefa' });
        igual(await f.getByLabel('Título').inputValue(), 'Rápida no backlog', 'título');
        await f.getByLabel('Resumo').fill('Sem dono ainda');
        await f.getByLabel('Tipo').selectOption('operacional');
        await f.getByLabel('Quem pediu').fill('ideia nossa');
        await f.getByLabel('Sem prazo combinado').check();
        await f.getByRole('button', { name: 'Salvar' }).click();
        await f.waitFor({ state: 'detached' });
        await p.coluna('backlog').getByText('Rápida no backlog').waitFor();
    },
    async 'histórico: filtrar, trocar de página e reabrir'() {
        for (let i = 0; i < 32; i++) await nasceu(`Antiga ${i}`, { status: i % 4 ? 'concluida' : 'cancelada', responsavel_id: 3, versao_producao: i % 4 ? 'v1.0' : null });
        const id = await nasceu('Reabrir esta', { status: 'concluida', responsavel_id: 3 });
        const p = await como(1, { onde: '?aba=historico' });
        await p.getByText(/página 1 de/).waitFor();
        await p.foto('13-historico');
        await p.getByRole('button', { name: 'Próxima' }).click();
        await p.getByText(/página 2 de/).waitFor();
        await filtrar(p, 'desfecho', 'Cancelada');
        await p.getByText(/\d+ de \d+ no histórico/).waitFor();
        await chega('só canceladas', async () => new Set((await p.locator('tr[data-encerrada] td:nth-child(5)').allInnerTexts()).map((x) => x.trim().split('\n')[0])).size, 1);
        await p.getByRole('button', { name: 'Limpar', exact: true }).click();
        await p.keyboard.press('/');
        await p.keyboard.type('Reabrir esta');
        const l = p.locator(`tr[data-encerrada="${id}"]`);
        await l.getByRole('button', { name: 'Reabrir', exact: true }).click();
        await p.getByRole('dialog').locator('textarea').fill('Voltou a falhar');
        await p.foto('14-reabrir');
        await p.getByRole('button', { name: 'Reabrir tarefa' }).click();
        await chega('reabriu', () => etapa(id), 'em_desenvolvimento');
        await l.waitFor({ state: 'detached' });
    },
    async 'teclado: andar, mover, bloquear, tela cheia'() {
        const id = await nasceu('Pelo teclado', { status: 'backlog', responsavel_id: 1, prioridade: 'critica' });
        const p = await como(1, { onde: '?busca=Pelo+teclado' });
        await p.card(id).waitFor();
        const escolhido = () => p.locator('[data-quadro] article.ring-1').evaluateAll((l) => l.map((e) => Number(e.dataset.tarefa)));
        await p.keyboard.press('ArrowDown');
        await p.keyboard.press('ArrowRight');
        await chega('escolheu', escolhido, [id]);
        await p.keyboard.press('Shift+ArrowRight');
        await chega('andou', () => etapa(id), 'em_desenvolvimento');
        await p.coluna('em_desenvolvimento').locator(`[data-tarefa="${id}"]`).waitFor();
        await p.keyboard.press('b');
        await p.keyboard.type('travou');
        await p.card(id).locator('[data-motivo]').getByRole('button', { name: 'Bloquear tarefa' }).click();
        await chega('bloqueou', async () => (await linha(id)).bloqueio_motivo, 'travou');
        await p.locator('h1').click();
        await p.keyboard.press('b');
        await chega('destravou', async () => (await linha(id)).bloqueado_em, null);
        await p.keyboard.press('?');
        await p.getByRole('dialog', { name: 'Atalhos do quadro' }).waitFor();
        await p.foto('15-atalhos');
        await p.keyboard.press('Escape');
        await p.getByRole('button', { name: 'Como a esteira funciona' }).click();
        await p.foto('16-esteira');
        await p.keyboard.press('Escape');
        await p.getByRole('button', { name: 'Tela cheia' }).click();
        await p.foto('17-tela-cheia');
        const caixa = await p.locator('[data-corpo-do-quadro]').boundingBox();
        igual([caixa.x, caixa.y, caixa.width, caixa.height], [0, 0, 1440, 900], 'ocupa a tela toda');
        await p.keyboard.press('/');
        await p.getByLabel('Buscar tarefas').fill('teclado');
        await p.locator('[data-resultado]').first().waitFor();
        await p.foto('18-tela-cheia-busca');
        await p.keyboard.press('Escape');
        await p.foto('18-tela-cheia-filtros');
        const [barra, nome] = [await p.locator('[data-busca-e-filtros]').boundingBox(), await p.getByRole('heading', { name: 'Em andamento' }).boundingBox()];
        certo(barra.y >= 0 && barra.y + barra.height <= nome.y, 'a busca não cobre o nome das colunas');
        await p.keyboard.press('Escape');
        await chega('saiu da tela cheia', () => p.evaluate(() => document.documentElement.hasAttribute('data-tela-cheia')), false);
        await p.locator('h1').click(); await p.keyboard.press('/');
        certo(await p.getByLabel('Buscar tarefas').evaluate((e) => e === document.activeElement), 'a tecla / volta a achar o campo da página');
    },
    async 'reler a tarefa no meio da resposta anterior não quebra o painel'() {
        const id = await nasceu('Relida depressa', { responsavel_id: 1 });
        const p = await como(1);
        // Segura o corpo da resposta: é quando a releitura desiste da anterior.
        await p.evaluate((alvo) => {
            const pedir = window.fetch;
            window.fetch = async (u, o) => {
                const r = await pedir(u, o);
                if (o?.method === 'PUT') await new Promise((f) => setTimeout(f, 200));
                if (!String(u).endsWith(`api/tarefas/${alvo}`) || (o?.method ?? 'GET') !== 'GET') return r;
                const texto = await r.text();
                return new Response(new ReadableStream({ start(c) {
                    let acabou = false;
                    const t = setTimeout(() => { acabou = true; c.enqueue(new TextEncoder().encode(texto)); c.close(); }, 500);
                    o.signal.addEventListener('abort', () => { if (acabou) return; clearTimeout(t); window.desistiu = true; c.error(new DOMException('x', 'AbortError')); });
                } }), r);
            };
        }, id);
        await p.abrir(id);
        await p.painel.getByRole('heading', { name: 'Histórico' }).waitFor();
        // Gravar relê a tarefa, e o card que mudou manda reler também: uma desiste da outra.
        await p.painel.getByLabel('Sistema').selectOption('8');
        await chega('gravou', async () => (await linha(id)).sistema_id, 8);
        await chega('uma leitura desistiu no meio', () => p.evaluate(() => !!window.desistiu), true);
        await p.painel.getByRole('heading', { name: 'Histórico' }).waitFor();
    },
    async 'busca: diz onde achou e aponta as encerradas; card tem a cor da prioridade'() {
        const id = await nasceu('Título sem a palavra', { prioridade: 'critica', responsavel_id: 1 });
        const acento = await nasceu('Integração com avaliação', { prioridade: 'alta', responsavel_id: 1 });
        const baixa = await nasceu('Sem pressa', { prioridade: 'baixa', responsavel_id: 1 });
        await nasceu('Antiga do pinguim', { status: 'concluida' });
        await sql(`INSERT INTO tarefa_comentarios (tarefa_id,autor_id,corpo,created_at,updated_at) VALUES (?,1,?,${AGORA},${AGORA})`, [id, 'fala do pinguim']);
        const p = await como(1);
        await p.card(id).waitFor();
        const fundos = await p.evaluate((ids) => ids.map((i) => getComputedStyle(document.querySelector(`article[data-tarefa="${i}"]`)).backgroundImage), [id, acento, baixa]);
        certo(new Set(fundos).size === 3 && !fundos.includes('none'), `cada prioridade tem o seu fundo: ${fundos}`);
        const busca = p.getByLabel('Buscar tarefas');
        await busca.fill('pinguim');
        await p.locator(`[data-resultado="${id}"]`).getByText('Achado na conversa').waitFor();
        await p.card(baixa).waitFor();
        certo(!p.url().includes('busca='), 'digitar não mexe no quadro');
        await p.foto('54-busca-lista');
        await p.getByRole('button', { name: 'Mostrar só esta no quadro' }).click();
        await p.card(baixa).waitFor({ state: 'detached' });
        await p.card(id).getByText('Achado na conversa').waitFor();
        await p.getByText('1 com “pinguim”').waitFor();
        await p.foto('54-busca');
        await p.getByRole('button', { name: '1 encerrada no Histórico' }).click();
        await p.locator('tr[data-encerrada]').getByText('Antiga do pinguim').waitFor();
        await p.getByRole('navigation', { name: 'Tarefas' }).getByRole('button', { name: 'Quadro' }).click();
        await p.locator('[data-tirar-filtro=busca]').click();
        await busca.fill('avaliacao');
        await p.locator(`[data-resultado="${acento}"] mark`).waitFor();
        await p.getByRole('button', { name: 'Mostrar só esta no quadro' }).click();
        igual(await p.card(acento).locator('mark').innerText(), 'avaliação', 'marca com o acento do título');
        igual(await p.card(acento).locator('[data-achado]').count(), 0, 'à vista não precisa explicar');
        await p.locator('[data-tirar-filtro=busca]').click();
        await filtrar(p, 'responsavel', 'Ana Lima');
        await p.card(id).waitFor();
        certo(p.url().includes('responsavel=1'), 'o filtro vai no endereço');
        await p.foto('55-cores-escuro');
        await p.evaluate(() => document.documentElement.classList.add('theme-light')); await p.waitForTimeout(250);
        await p.foto('56-cores-claro');
    },
    async 'lista da busca: teclado, número exato, encerrada e nada achado'() {
        const [a, b] = [await nasceu('Girafa na catraca', { responsavel_id: 1 }), await nasceu('Girafa no portão', { responsavel_id: 3 })];
        const velha = await nasceu('Girafa encerrada', { status: 'concluida' });
        const p = await como(1, { onde: '?responsavel=1' });
        await p.card(a).waitFor();
        const busca = p.getByLabel('Buscar tarefas');
        const lista = p.locator('[data-resultado]');
        const marcado = () => p.locator('[data-resultado][aria-selected=true]').evaluateAll((l) => l.map((e) => Number(e.dataset.resultado)));
        await p.keyboard.press('/');
        await p.keyboard.type('girafa');
        await chega('acha também fora do filtro e as encerradas', () => lista.evaluateAll((l) => l.map((e) => Number(e.dataset.resultado))), [b, a, velha]);
        await chega('a primeira já vem escolhida', marcado, [b]);
        await p.keyboard.press('ArrowDown');
        await chega('a seta desce', marcado, [a]);
        await p.keyboard.press('ArrowUp'); await p.keyboard.press('ArrowUp');
        await chega('e dá a volta', marcado, [velha]);
        await p.keyboard.press('Enter');
        await p.painel.getByText('Girafa encerrada').first().waitFor();
        igual(await lista.count(), 0, 'abrir fecha a lista');
        await p.keyboard.press('Escape');
        await p.painel.waitFor({ state: 'detached' });
        await busca.fill(`#${a}`);
        await lista.first().waitFor();
        await chega('o número exato vem primeiro', async () => Number(await lista.first().getAttribute('data-resultado')), a);
        await lista.first().click();
        await p.painel.getByText('Girafa na catraca').first().waitFor();
        await p.keyboard.press('Escape');
        await p.painel.waitFor({ state: 'detached' });
        await busca.fill('nada disso existe');
        await p.getByText('Nada em curso nem encerrado com “nada disso existe”.').waitFor();
        await p.foto('57-busca-vazia');
        await busca.press('Escape');
        igual(await busca.inputValue(), '', 'Esc limpa o campo');
        certo(p.url().includes('responsavel=1'), 'e o filtro que já estava continua');
        await busca.fill('girafa'); await lista.first().waitFor();
        await p.locator('h1').click();
        await lista.first().waitFor({ state: 'detached' });
    },
    async 'aprovadas por etapa: staging e produção, só com o veredito desta passagem'() {
        await sql("UPDATE tarefas SET arquivada_em=NOW() WHERE status IN ('em_revisao','em_staging','em_producao')");
        const conferida = async (titulo, status, aprovado) => {
            const id = await nasceu(titulo, { status, responsavel_id: 2, apontado: 1, versao_producao: 'v2026.12.30' });
            const evento = await um('SELECT id FROM tarefa_eventos WHERE tarefa_id=?', [id]);
            await sql(`INSERT INTO tarefa_relatorios_teste SET ?, created_at=${AGORA}, updated_at=${AGORA}`, [{ tarefa_id: id, tarefa_evento_id: evento, user_id: 1, aprovado }]);
            return id;
        };
        const aprovada = await conferida('Conferida no ar', 'em_producao', 1);
        const reprovada = await conferida('Reprovada no ar', 'em_producao', 0);
        const semVeredito = await nasceu('Ninguém conferiu', { status: 'em_producao', responsavel_id: 2, apontado: 1 });
        const noStaging = await conferida('Aprovada no staging', 'em_staging', 1);
        // Foi aprovada, saiu e subiu de novo: a aprovação antiga não vale para esta passagem.
        const deNovo = await conferida('Subiu de novo', 'em_producao', 1);
        await sql(`UPDATE tarefa_eventos SET saiu_em=${AGORA} WHERE tarefa_id=?`, [deNovo]);
        await sql(`INSERT INTO tarefa_eventos SET ?, entrou_em=${AGORA}`, [{ tarefa_id: deNovo, user_id: 1, para_status: 'em_producao', apontado_id: 1 }]);

        const naRevisao = await nasceu('Esperando a revisão', { status: 'em_revisao', responsavel_id: 2, apontado: 1 });
        const aTestar = await nasceu('Esperando o teste', { status: 'em_staging', responsavel_id: 2, apontado: 1 });

        const p = await como(1);
        const naTela = () => p.locator('[data-quadro] article[data-tarefa]').evaluateAll((l) => l.map((e) => Number(e.dataset.tarefa)).sort((a, b) => a - b));
        const vista = (e) => p.waitForFunction((s) => { const r = document.querySelector(`[data-quadro] section[data-status=${s}]`).getBoundingClientRect(); return r.width > 200 && r.left >= 0 && r.right <= innerWidth; }, e);
        for (const id of [aprovada, reprovada, semVeredito, noStaging, deNovo, naRevisao, aTestar]) await p.card(id).waitFor();
        const chip = p.getByRole('button', { name: '1 p/ concluir', exact: true });
        await chip.click();
        await chega('só a aprovada', naTela, [aprovada]);
        igual(new URL(p.url()).searchParams.get('situacao'), 'aprovadas', 'endereço');
        await vista('em_producao');
        await p.foto('97-aprovadas');
        await p.reload();
        await p.card(aprovada).waitFor();
        igual(await naTela(), [aprovada], 'depois do F5');
        await chip.click();
        await p.card(reprovada).waitFor();
        await p.locator('[data-filtro=mais]').click();
        const opcao = p.locator('[data-secao=situacao] [data-valor=aprovadas]');
        igual((await opcao.innerText()).replace(/\s+/g, ' ').trim(), 'Aprovadas em produção 1', 'no menu, com a contagem');
        await p.foto('97-menu');
        await opcao.click();
        await chega('pelo menu', naTela, [aprovada]);
        await p.locator('[data-filtro=mais]').click();
        const doStaging = p.locator('[data-secao=situacao] [data-valor=prontas]');
        igual((await doStaging.innerText()).replace(/\s+/g, ' ').trim(), 'Aprovadas no staging 1', 'a do staging, com a contagem');
        await doStaging.click();
        await chega('só a do staging', naTela, [noStaging]);
        await chip.click();
        await chega('de volta às de produção', naTela, [aprovada]);
        for (const [chave, rotulo, quais, onde] of [
            ['a_revisar', 'A aprovar na revisão 1', [naRevisao], 'em_revisao'],
            ['a_testar', 'A aprovar no staging 1', [aTestar], 'em_staging'],
            // A reprovada espera correção, e não aprovação.
            ['a_conferir', 'A aprovar em produção 2', [semVeredito, deNovo], 'em_producao'],
        ]) {
            await p.locator('[data-filtro=mais]').click();
            const o = p.locator(`[data-secao=situacao] [data-valor=${chave}]`);
            igual((await o.innerText()).replace(/\s+/g, ' ').trim(), rotulo, 'no menu');
            await o.click();
            await chega(rotulo, naTela, quais);
            await vista(onde);
        }
        await chip.click();
        await chega('de novo as aprovadas', naTela, [aprovada]);
        const c = await como(1, { onde: '?situacao=aprovadas', viewport: CELULAR });
        await c.card(aprovada).waitFor();
        await chega('a etapa escolhida à vista no celular', () => c.getByRole('button', { name: /^Em produção/, pressed: true }).evaluate((e) => { const r = e.getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth; }), true);
        await c.getByRole('button', { name: '1 p/ concluir', exact: true }).waitFor();
        igual(await c.evaluate(() => document.documentElement.scrollWidth - innerWidth), 0, 'nada vaza no celular');
        await c.foto('97-celular');
        // Concluída, sai da fila sozinha.
        await p.menu(aprovada, /Concluída/);
        await p.card(aprovada).getByRole('button', { name: 'Dar por entregue' }).click();
        await chega('concluiu', () => etapa(aprovada), 'concluida');
        await chega('fila vazia', naTela, []);
    },
    async 'raias viram lista quando há recorte'() {
        const id = await nasceu('Na lista de raias', { responsavel_id: 3 });
        const p = await como(1, { onde: '?raias=responsavel&busca=Na+lista+de+raias' });
        const l = p.locator('[data-tabela-raias] tr[data-tarefa]');
        await l.first().waitFor();
        await p.foto('19-lista-de-raias');
        await p.locator(`tr[data-tarefa="${id}"]`).getByRole('button', { name: 'Mover' }).click();
        await p.locator(`tr[data-tarefa="${id}"]`).getByRole('button', { name: /Em andamento/ }).click();
        await chega('moveu pela lista', () => etapa(id), 'em_desenvolvimento');
        await p.getByRole('button', { name: 'ver como quadro' }).click();
        await p.card(id).waitFor();
    },
    async 'aviso ao entrar: abre uma vez e o visto vale o dia'() {
        await sql('UPDATE users SET espera_silenciada_ate=NULL WHERE id=3');
        await nasceu('Prazo estourado', { responsavel_id: 3, prazo: '2026-12-01' });
        await new Promise((r) => setTimeout(r, 1500)); // o quadro confere o banco uma vez por segundo
        const p = await como(3, { aviso: true });
        await p.getByRole('dialog', { name: 'O que espera você' }).waitFor();
        await p.foto('20-aviso');
        await p.getByRole('button', { name: 'Ok, vi' }).click();
        await chega('calado até o fim do dia', async () => String(await um('SELECT espera_silenciada_ate FROM users WHERE id=3')).slice(11), '23:59:59');
        await p.reload();
        await p.waitForTimeout(700);
        igual(await p.getByRole('dialog').count(), 0, 'não abre de novo');
    },
    async 'compromisso da Agenda vira tarefa'() {
        const { insertId } = await sql("INSERT INTO compromissos (titulo,descricao,data,hora,data_fim,hora_fim,criado_por_id) VALUES ('Visita ao cliente','levar proposta','2027-01-08','10:00','2027-01-08','11:00',1)");
        const p = await como(1, { onde: `?de_compromisso=${insertId}` });
        const f = p.getByRole('dialog', { name: 'Nova tarefa' });
        await f.waitFor();
        igual([await f.getByLabel('Título').inputValue(), await f.getByLabel('Prazo do time').inputValue()], ['Visita ao cliente', '2027-01-08'], 'preenchido');
        await f.getByLabel('Tipo').selectOption('operacional');
        await f.getByLabel('Quem pediu').fill('ideia nossa');
        await f.getByLabel('Sem prazo combinado').check();
        await f.getByRole('button', { name: 'Salvar' }).click();
        await chega('ligou', async () => !!(await um('SELECT tarefa_id FROM compromissos WHERE id=?', [insertId])), true);
    },
    async 'gravação por fora (o PHP) aparece sem recarregar'() {
        const p = await como(1);
        const id = await nasceu('Veio do outro lado', { status: 'aberta' });
        await p.card(id).waitFor();
        await sql(`UPDATE tarefas SET titulo='Mudou do outro lado', updated_at=${AGORA} WHERE id=?`, [id]);
        await p.card(id).getByText('Mudou do outro lado').waitFor();
    },
    async 'cada perfil vê só o que pode, e quem está de fora vai para o login'() {
        const id = await nasceu('Vista de cada um', { status: 'em_desenvolvimento', responsavel_id: 2 });
        const p = await como(4);
        await p.card(id).waitFor();
        igual(await p.getByRole('button', { name: /Nova tarefa|O que espera você|Abrir as conversas/ }).count(), 0, 'painel da parede não cria nem conversa');
        igual(await p.card(id).getByRole('button', { name: /^Mover/ }).count(), 0, 'nem move');
        await p.card(id).locator('[data-card-titulo]').click();
        igual(await p.getByRole('dialog').count(), 0, 'nem abre a tarefa');
        const b = await como(2);
        await b.abrir(id);
        igual(await b.painel.getByLabel('Responsável').evaluateAll((l) => l.filter((e) => e.tagName === 'SELECT' && !e.disabled).length), 0, 'membro não escolhe responsável');
        await b.painel.getByRole('button', { name: 'Mais ações' }).click();
        igual(await b.painel.getByRole('button', { name: /Excluir|Arquivar/ }).count(), 0, 'membro não arquiva nem exclui');
        const c = await navegador.newContext();
        const q = await c.newPage();
        await q.goto(URL_);
        await q.getByText('matriz GET /login').waitFor();
        await c.close();
        // Sair em outra aba derruba esta também.
        await sql('DELETE FROM sessions WHERE id=?', [b.sessao]);
        await b.getByText('matriz GET /login').waitFor({ timeout: 90_000 });
    },
    async 'dentro do sistema, em /quadro/, tudo fica no mesmo endereço'() {
        const id = await nasceu('Dentro do sistema', { status: 'em_desenvolvimento', responsavel_id: 1 });
        const p = await como(1, { base: DENTRO });
        await p.card(id).waitFor();
        await sql(`UPDATE tarefas SET titulo=?, updated_at=${AGORA} WHERE id=?`, ['Mudou ao vivo', id]);
        await p.card(id).getByText('Mudou ao vivo').waitFor();
        await p.abrir(id);
        await p.painel.getByLabel('Anexar arquivo').setInputFiles(`${prints}/print.png`);
        await chega('o anexo gravou', () => um('SELECT COUNT(*) FROM tarefa_anexos WHERE tarefa_id=?', [id]), 1);
        await p.keyboard.press('Escape');
        await p.getByPlaceholder(/^Buscar/).fill('ao vivo');
        await p.getByRole('button', { name: /^Mostrar só/ }).click();
        await p.waitForURL(/\/quadro\/\?busca=/);
        await p.reload(); await p.card(id).waitFor();
        const de = (l) => l.map((a) => new URL(a.href).origin);
        igual([...new Set(await p.locator('aside a').evaluateAll(de))], [new URL(DENTRO).origin], 'o menu não troca de endereço');
        await sql('DELETE FROM sessions WHERE id=?', [p.sessao]);
        await p.reload();
        await p.getByText('matriz GET /login').waitFor();
        igual(p.url(), new URL('/login', DENTRO).href, 'o login é o do endereço de entrada');
    },
    async 'parado demais: avisa e sai'() {
        const p = await como(3, { relogio: true });
        await p.clock.fastForward('29:20');
        await p.getByText('Sua sessão está prestes a expirar').waitFor();
        await p.foto('21-sessao');
        await p.getByRole('button', { name: 'Continuar conectado' }).click();
        await p.getByText('Sua sessão está prestes a expirar').waitFor({ state: 'detached' });
        await p.clock.fastForward('31:00');
        await p.getByText('matriz POST /sessao/encerrar').waitFor();
    },
    async 'quadro em tela cheia não sai por ficar parado; o Funil sai'() {
        const aviso = (p) => p.getByText('Sua sessão está prestes a expirar');
        const p = await como(1, { relogio: true });
        const outra = await p.context().newPage();
        await outra.goto(new URL('agenda', p.url()).href);
        await outra.getByRole('heading', { name: 'Agenda' }).first().waitFor();
        await p.getByRole('button', { name: 'Tela cheia' }).click();
        // O relógio é do contexto: anda nas duas abas. De 5 em 5 minutos, por 2 horas.
        for (let i = 0; i < 24; i++) await p.clock.runFor('05:00');
        igual([await aviso(p).count(), await aviso(outra).count()], [0, 0], 'nem o quadro nem a outra aba avisam');
        certo(!p.url().includes('encerrar') && !outra.url().includes('encerrar'), 'ninguém saiu');
        await outra.close();
        // Saiu da tela cheia: o prazo inteiro recomeça dali.
        await p.keyboard.press('Escape');
        await p.clock.runFor('28:00');
        igual(await aviso(p).count(), 0, 'não sai na hora');
        await p.clock.runFor('01:20');
        await aviso(p).waitFor();
        await p.clock.runFor('01:00');
        await p.getByText('matriz POST /sessao/encerrar').waitFor();

        const f = await como(1, { relogio: true });
        await f.goto(`${URL_}funil`);
        await f.getByRole('button', { name: 'Tela cheia' }).click();
        await f.clock.fastForward('31:00');
        await f.getByText('matriz POST /sessao/encerrar').waitFor();
    },
    async 'o login não vence com o quadro em tela cheia, e a tela esquecida não o segura'() {
        // O prazo do cookie é do navegador e corre em tempo de verdade: aqui ele vale poucos segundos.
        const p = await como(1, { base: DENTRO, relogio: true });
        const login = async () => (await p.context().cookies()).find((x) => x.name === COOKIE);
        await p.getByRole('button', { name: 'Tela cheia' }).click();
        await p.clock.runFor('00:05');
        await p.context().addCookies([{ ...await login(), expires: Math.floor(Date.now() / 1000) + 4 }]);
        const antes = renovacoes.length;
        for (let i = 0; i < 6; i++) await p.clock.runFor('05:00');
        await new Promise((r) => setTimeout(r, 5_000));
        certo(await login(), 'o cookie do login continua lá');
        certo(renovacoes.length - antes >= 5, `renova a cada 5 minutos: ${renovacoes.length - antes}`);
        await p.reload();
        await p.getByRole('navigation', { name: 'Tarefas' }).waitFor();

        // A tela cheia sobrevive ao F5. Fora dela e sem ninguém mexer, para de renovar.
        await p.keyboard.press('Escape');
        await p.getByRole('button', { name: 'Tela cheia' }).waitFor();
        await p.clock.runFor('06:00');
        const parou = renovacoes.length;
        await p.clock.runFor('20:00');
        igual(renovacoes.length, parou, 'tela esquecida não renova');
    },
    async 'menu: as portas de cada um, recolher, grupos e conta'() {
        const p = await como(1);
        const menu = p.getByRole('navigation', { name: 'Menu principal' });
        const casa = `http://127.0.0.1:${8190 + parte}`;
        igual(await menu.getByRole('link', { name: 'Relatórios' }).getAttribute('href'), `${casa}/relatorios`, 'endereço');
        igual(await menu.getByRole('link', { name: 'Tarefas' }).getAttribute('aria-current'), 'page', 'ativo');
        await p.foto('40-menu');
        await menu.getByRole('button', { name: 'Financeiro' }).click();
        await menu.getByRole('link', { name: 'Caixa' }).waitFor({ state: 'hidden' });
        const largura = () => p.locator('aside').evaluate((e) => e.offsetWidth);
        const aberto = await largura();
        await p.getByRole('button', { name: 'Recolher ou expandir o menu' }).click();
        await chega('recolhido', largura, 60);
        // Recolhido não há título de grupo: o ícone volta.
        await menu.getByRole('link', { name: 'Caixa' }).waitFor();
        await p.reload();
        await menu.getByRole('link', { name: 'Caixa' }).waitFor();
        igual(await largura(), 60, 'continua recolhido depois do F5');
        await p.foto('41-menu-recolhido');
        await p.getByRole('button', { name: 'Conta de Ana Lima' }).click();
        await p.getByText('ana@x').waitFor();
        const [conta, sino] = [await p.getByRole('group', { name: 'Conta' }).boundingBox(), await p.locator('aside').getByRole('button', { name: /^Notificações/ }).boundingBox()];
        certo(conta.x >= sino.x + sino.width, 'a conta não cobre o sino');
        await p.foto('42-conta-recolhida');
        await p.keyboard.press('Escape');
        await p.getByText('ana@x').waitFor({ state: 'detached' });
        await p.getByRole('button', { name: 'Recolher ou expandir o menu' }).click();
        await chega('aberto', largura, aberto);
        igual(await menu.getByRole('button', { name: 'Financeiro' }).getAttribute('aria-expanded'), 'false', 'grupo fechado guardado');
        await p.getByRole('button', { name: 'Tela cheia' }).click();
        certo(await p.evaluate(() => !document.elementFromPoint(20, 300).closest('aside')), 'a tela cheia cobre o menu');
        await p.keyboard.press('Escape');
        await p.getByRole('button', { name: 'Conta de Ana Lima' }).click();
        await p.getByRole('button', { name: 'Sair' }).click();
        await p.getByText('matriz POST /logout').waitFor();

        const b = await como(2, { claro: true });
        igual((await b.getByRole('navigation', { name: 'Menu principal' }).getByRole('link').allInnerTexts()).map((t) => t.trim()), ['Projetos', 'Tarefas', 'Agenda'], 'portas da Bia');
        await b.foto('43-menu-membro-claro');
        const t = await como(4);
        igual(await t.getByRole('button', { name: /^Notificações/ }).count(), 0, 'o telão não tem sino');
    },
    async 'sino: chega na hora, chama, toca uma vez e abre a tarefa'() {
        const id = await nasceu('A do aviso');
        await sql('DELETE FROM notificacoes WHERE destinatario_id=2; UPDATE users SET aviso_sonoro=1 WHERE id=2');
        await avisou(2, 'Aviso antigo');
        const p = await como(2);
        const sino = p.getByRole('button', { name: /^Notificações/ });
        const numero = () => p.locator('[data-sino-numero]').first().innerText().catch(() => '');
        await chega('o que já havia', numero, '1');
        await p.evaluate(() => { window.toques = 0; const o = AudioContext.prototype.createOscillator; AudioContext.prototype.createOscillator = function () { window.toques++; return o.call(this); }; });
        await sino.click();
        await p.locator('[data-sino-chama]').waitFor({ state: 'detached' });
        await p.keyboard.press('Escape');
        const outra = await como(2);
        const n = await avisou(2, 'Ana perguntou em «A do aviso» se o relatório já pode ir para o cliente ainda hoje', { tarefa_id: id });
        await chega('chegou sem recarregar', numero, '2');
        await p.locator('[data-sino-chama]').first().waitFor({ state: 'attached' });
        // Duas notas, um toque.
        await chega('tocou', () => p.evaluate(() => window.toques), 2);
        await avisou(3, 'De outra pessoa');
        await avisou(2, 'Tarefa concluída', { sonora: 0, nivel: 'marca', icone: 'check-circle', meta: null });
        await avisou(2, 'Prazo vence hoje', { sonora: 0, nivel: 'critico', icone: 'clock', rota: 'http://velho/tarefas?esperando=1' });
        await chega('mais dois', numero, '4');
        await sino.click();
        const painel = p.getByRole('region', { name: 'Notificações' });
        igual(await painel.locator('[data-aviso]').count(), 4, 'só os dela');
        await p.foto('44-sino');
        await painel.getByRole('button', { name: 'Marcar como lida: Aviso antigo' }).click();
        await chega('marcou um', numero, '3');
        await chega('a outra aba acompanha', () => outra.locator('[data-sino-numero]').first().innerText(), '3');
        await painel.locator(`[data-aviso="${n}"] a`).click();
        await p.painel.getByText(`#${id}`, { exact: true }).first().waitFor();
        await chega('abrir dá por lido', () => um('SELECT lida_em IS NOT NULL FROM notificacoes WHERE id=?', [n]), 1);
        await p.keyboard.press('Escape');
        await p.painel.waitFor({ state: 'detached' });
        await sino.click();
        await painel.getByRole('button', { name: 'Marcar lidas' }).click();
        await chega('nenhum', () => p.locator('[data-sino-numero]').count(), 0);
        igual(await um('SELECT COUNT(*) FROM notificacoes WHERE destinatario_id=3 AND lida_em IS NULL AND titulo="De outra pessoa"'), 1, 'o da outra pessoa fica');
        igual(await p.evaluate(() => window.toques), 2, 'mudo não toca');
        // Mudou pelo PHP: volta a não lido, e o número volta.
        await sql('UPDATE notificacoes SET lida_em=NULL WHERE id=?', [n]);
        await chega('pelo PHP', numero, '1');
    },
    async 'sino: quem tem Acompanhamentos trata lá'() {
        await sql('DELETE FROM notificacoes WHERE destinatario_id=1');
        const n = await avisou(1, 'Revisar a proposta');
        const p = await como(1, { claro: true });
        await p.getByRole('button', { name: 'Notificações: 1 não lida' }).click();
        const painel = p.getByRole('region', { name: 'Notificações' });
        await painel.getByText('Tratar uma a uma em Acompanhamentos · 1').waitFor();
        await p.foto('45-sino-claro');
        await painel.getByRole('link', { name: /Revisar a proposta/ }).click();
        await p.getByText(`matriz GET /secretario/acompanhamentos?notificacao=${n}`).waitFor();
        igual(await um('SELECT lida_em FROM notificacoes WHERE id=?', [n]), null, 'ir até lá não dá por lido');
    },
    async 'celular: abas, Mais e sino'() {
        for (let i = 0; i < 14; i++) await avisou(1, `Aviso ${i} com um título comprido que não cabe na largura do celular`);
        const p = await como(1, { viewport: CELULAR });
        const abas = p.getByRole('navigation', { name: 'Abas' });
        igual((await abas.getByRole('link').allInnerTexts()).map((t) => t.trim()), ['Hoje', 'Tarefas', 'Agenda', 'Central IA'], 'abas');
        const cabe = async (onde) => certo(await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `${onde}: passa da largura`);
        await cabe('quadro'); await p.foto('46-celular-abas');
        const conversas = p.getByRole('button', { name: 'Abrir as conversas das tarefas' });
        const [c, a] = [await conversas.boundingBox(), await abas.boundingBox()];
        certo(c.y + c.height <= a.y, 'as conversas ficam acima das abas');
        await p.locator('main').getByRole('button', { name: /^Notificações/ }).click();
        await p.getByRole('region', { name: 'Notificações' }).waitFor();
        igual(await p.locator('[data-aviso]').count(), 12, 'os 12 mais novos');
        await cabe('sino'); await p.foto('47-celular-sino');
        await p.keyboard.press('Escape');
        await abas.getByRole('button', { name: 'Mais' }).click();
        const menu = p.getByRole('navigation', { name: 'Menu principal' });
        await menu.getByRole('heading', { name: 'Mais' }).waitFor();
        await p.waitForTimeout(300);
        await cabe('Mais'); await p.foto('48-celular-mais');
        await abas.getByRole('link', { name: 'Tarefas' }).click();
        await menu.waitFor({ state: 'hidden' });
        await p.setViewportSize({ width: 900, height: 800 });
        await p.getByRole('button', { name: 'Recolher ou expandir o menu' }).click();
        await p.waitForTimeout(300);
        await p.foto('49-tablet-gaveta');
        await p.mouse.click(700, 400);
        await menu.waitFor({ state: 'hidden' });
    },
    async 'celular: criar, mover, conversar, tudo cabe'() {
        const id = await nasceu('No celular '.repeat(8).trim(), { status: 'em_desenvolvimento', responsavel_id: 1, prioridade: 'critica' });
        const p = await como(1, { viewport: CELULAR, claro: true });
        const cabe = async (onde) => igual(await p.evaluate(() => Math.max(0, document.documentElement.scrollWidth - innerWidth)), 0, `${onde} passa da largura`);
        await p.getByRole('button', { name: /^Em andamento \d/ }).click();
        await p.card(id).waitFor();
        await cabe('quadro'); await p.foto('22-celular');
        await p.card(id).getByRole('button', { name: /^Mover/ }).click();
        await p.card(id).getByRole('button', { name: /Em revisão/ }).click();
        await cabe('painel da entrega'); await p.foto('23-celular-entrega');
        await p.card(id).getByRole('button', { name: 'Cancelar', exact: true }).click();
        await p.abrir(id);
        await cabe('tarefa'); await p.foto('24-celular-tarefa');
        await p.painel.getByRole('button', { name: /^Conversa( \d+)?$/ }).click();
        await p.painel.getByLabel('Mensagem', { exact: true }).waitFor();
        await p.foto('25-celular-conversa');
        await p.painel.getByRole('button', { name: 'Fechar' }).first().click();
        await p.getByRole('button', { name: '+ Nova tarefa' }).first().click();
        await p.getByRole('dialog').getByLabel('Tipo').selectOption('bug');
        await cabe('formulário'); await p.foto('26-celular-formulario');
        await p.getByRole('dialog').getByRole('button', { name: 'Cancelar' }).click();
        await p.getByRole('button', { name: 'Histórico' }).click();
        await cabe('histórico'); await p.foto('27-celular-historico');
        await p.goto(`${URL_}?raias=responsavel&busca=celular`);
        await p.locator('[data-tabela-raias]').waitFor();
        await cabe('lista de raias'); await p.foto('28-celular-raias');
    },
    // Sem isto o navegador de teste esconde a barra de rolagem, que no computador toma espaço da janela.
    async 'janela estreita com barra de rolagem não corta o painel'() {
        const id = await nasceu('Na janela estreita', { status: 'em_desenvolvimento', responsavel_id: 1 });
        const quem = await chromium.launch({ ignoreDefaultArgs: ['--hide-scrollbars'] });
        try {
            const p = await como(1, { quem, viewport: { width: 420, height: 844 } });
            await p.getByRole('button', { name: /^Em andamento \d/ }).click();
            await p.addStyleTag({ content: 'html { overflow-y: scroll !important }' });
            certo(await p.evaluate(() => document.documentElement.clientWidth < innerWidth), 'a barra de rolagem toma espaço');
            await p.abrir(id);
            igual((await p.painel.boundingBox()).x, 0, 'o painel começa na beira da janela');
            await p.context().close();
        } finally { await quem.close(); }
    },
    async 'agenda: marca, remarca, avisa quem vai e desmarca'() {
        const titulo = 'Alinhamento da entrega';
        const tarefa = await nasceu('Ligada ao compromisso', { responsavel_id: 2 });
        const p = await como(1);
        const b = await como(2);
        await b.getByRole('link', { name: 'Agenda', exact: true }).first().click();
        await b.locator('[data-semana]').waitFor();
        await p.getByRole('link', { name: 'Agenda', exact: true }).first().click();
        await p.locator('[data-semana]').waitFor();
        certo(new URL(p.url()).pathname === '/agenda', 'o endereço é o da Agenda');
        // Clicar num horário vazio já traz o dia e a hora.
        const hoje = await p.locator('[data-dia][aria-current=date]').getAttribute('data-dia');
        const coluna = p.locator(`[data-horas="${hoje}"]`);
        const h = (await coluna.boundingBox()).height / 24;
        await coluna.click({ position: { x: 40, y: h * 10 + 3 } });
        await p.painel.getByLabel('Título').fill(titulo);
        igual([await p.painel.getByLabel('Início', { exact: true }).inputValue(), await p.painel.getByLabel('Hora de início').inputValue()], [hoje, '10:00'], 'dia e hora do clique');
        const dura = p.painel.getByLabel('Quanto dura');
        igual(await dura.inputValue(), '1h', 'a duração de partida');
        await p.painel.getByRole('button', { name: 'Mais 15 minutos' }).click();
        igual(await dura.inputValue(), '1h15', 'a seta anda 15 minutos');
        for (const [escrito, fica, termina] of [['2:45', '2h45', '12:45'], ['45 min', '45 min', '10:45'], ['bobagem', '45 min', '10:45'], ['1,5', '1h30', '11:30']]) {
            await dura.fill(escrito);
            await dura.blur();
            igual(await dura.inputValue(), fica, `quem digita ${escrito}`);
            await p.painel.getByText(termina).waitFor();
        }
        await p.painel.getByRole('button', { name: /Bia Souza/ }).click();
        await p.painel.getByLabel('Tarefa ligada').fill(String(tarefa));
        await p.painel.getByRole('option', { name: 'Ligada ao compromisso' }).click();
        await p.painel.getByRole('button', { name: 'Marcar', exact: true }).click();
        await p.painel.waitFor({ state: 'detached' });
        await p.locator('[data-compromisso]').getByText(titulo).waitFor();
        await b.locator('[data-compromisso]').getByText(titulo).waitFor();
        const [c] = await sql('SELECT * FROM compromissos WHERE titulo=?', [titulo]);
        igual([c.data, c.hora, c.hora_fim, c.tarefa_id, c.criado_por_id], [hoje, '10:00:00', '11:30:00', tarefa, 1], 'gravado');
        igual((await sql('SELECT user_id FROM compromisso_participantes WHERE compromisso_id=? ORDER BY user_id', [c.id])).map((x) => x.user_id), [1, 2], 'participantes');
        igual(await um('SELECT COUNT(*) FROM notificacoes WHERE destinatario_id=2 AND titulo LIKE ?', [`%${titulo}%`]), 1, 'aviso a quem vai');

        // Quem só participa vê, e não mexe.
        await b.locator('[data-compromisso]').getByText(titulo).click();
        await b.painel.getByText('Só quem marcou este compromisso').waitFor();
        igual(await b.painel.getByRole('button', { name: 'Salvar' }).count(), 0, 'salvar para quem só participa');

        // Muda enquanto a outra pessoa olha: a janela dela avisa.
        await p.locator('[data-compromisso]').getByText(titulo).click();
        await p.painel.getByRole('button', { name: 'Dia e hora' }).click();
        igual(await p.painel.getByLabel('Hora do término').inputValue(), '11:30', 'o término gravado');
        await p.painel.getByLabel('Hora do término').fill('09:00');
        await p.painel.getByText('O término precisa ser depois do início.').waitFor();
        await p.painel.getByLabel('Hora do término').fill('12:00');
        await p.painel.getByRole('button', { name: 'Salvar' }).click();
        await p.painel.waitFor({ state: 'detached' });
        await b.painel.getByText('Alguém mudou este compromisso agora.').waitFor();
        await b.painel.getByRole('button', { name: 'Ver como ficou' }).click();
        igual(await b.painel.getByLabel('Hora do término').inputValue(), '12:00', 'como ficou');
        await b.keyboard.press('Escape');

        // Outro no mesmo horário: a Bia aparece ocupada.
        await p.getByRole('button', { name: '+ Novo compromisso' }).click();
        await p.painel.getByLabel('Hora de início').fill('11:45');
        await p.painel.getByRole('button', { name: /Bia Souza conflito/ }).click();
        await p.painel.getByText(`Bia Souza já tem “${titulo}”`).waitFor();
        await p.foto('agenda-conflito');
        await p.keyboard.press('Escape');
        await p.painel.getByText('Fechar perde o que você mudou.').waitFor();
        await p.painel.getByRole('button', { name: 'Descartar' }).click();

        // Na tarefa, a reunião aparece; e ela some das duas telas ao desmarcar.
        await p.getByRole('link', { name: 'Tarefas' }).first().click();
        await p.abrir(tarefa);
        await p.painel.locator('[data-reunioes]').getByText(titulo).waitFor();
        await p.foto('agenda-na-tarefa');
        await p.painel.locator('[data-reunioes]').getByText(titulo).click();
        await p.getByRole('dialog').last().getByRole('button', { name: 'Desmarcar' }).click();
        await p.getByRole('dialog').last().getByRole('button', { name: 'Desmarcar' }).click();
        await p.painel.locator('[data-reunioes]').waitFor({ state: 'detached' });
        await b.locator('[data-compromisso]').getByText(titulo).waitFor({ state: 'detached' });
        igual(await um('SELECT COUNT(*) FROM compromissos WHERE id=?', [c.id]), 0, 'desmarcado');
    },
    async 'agenda: reservar tempo, duplicar, virar tarefa e arrastar o prazo'() {
        const hoje = await um('SELECT DATE_FORMAT(UTC_TIMESTAMP() - INTERVAL 3 HOUR, "%Y-%m-%d")');
        const id = await nasceu('Entregar o relatório', { responsavel_id: 1, prazo: hoje });
        const p = await como(1);
        await p.abrir(id);
        await p.painel.getByRole('button', { name: 'Reservar tempo' }).click();
        const janela = p.getByRole('dialog').last();
        igual(await janela.getByLabel('Título').inputValue(), 'Entregar o relatório', 'título da tarefa');
        await janela.getByRole('button', { name: 'Marcar', exact: true }).click();
        await p.painel.locator('[data-reunioes]').getByText('Entregar o relatório').waitFor();
        await p.painel.locator('[data-reunioes]').getByText('Entregar o relatório').click();
        await janela.getByRole('button', { name: 'Duplicar' }).click();
        await janela.getByRole('heading', { name: 'Novo compromisso' }).waitFor();
        await janela.getByLabel('Título').fill('Sem tarefa');
        await janela.getByRole('button', { name: 'Desligar a tarefa' }).click();
        await janela.getByRole('button', { name: 'Marcar', exact: true }).click();
        await chega('a cópia', () => um("SELECT COUNT(*) FROM compromissos WHERE titulo='Sem tarefa' AND tarefa_id IS NULL"), 1);
        await p.getByRole('dialog', { name: 'Novo compromisso' }).waitFor({ state: 'detached' });
        await p.keyboard.press('Escape');
        await p.painel.waitFor({ state: 'detached' });

        await p.goto(`${URL_}agenda?visao=mes`);
        const prazo = p.locator(`[data-prazo="${id}"]`);
        await prazo.waitFor();
        const dias = await p.locator('[data-mes] [data-dia]').evaluateAll((l) => l.map((e) => e.dataset.dia));
        const outro = dias[dias.indexOf(hoje) + (dias.indexOf(hoje) % 7 === 6 ? -1 : 1)];
        await prazo.dragTo(p.locator(`[data-mes] [data-dia="${outro}"]`));
        await chega('o prazo no outro dia', async () => String((await linha(id)).prazo).slice(0, 10), outro);
        await p.locator(`[data-mes] [data-dia="${outro}"] [data-prazo="${id}"]`).waitFor();

        const c = await um("SELECT id FROM compromissos WHERE titulo='Sem tarefa'");
        await p.goto(`${URL_}agenda?visao=lista`);
        await p.locator(`[data-item=c${c}]`).click();
        await p.painel.getByRole('button', { name: 'Virar tarefa' }).click();
        await p.painel.getByRole('heading', { name: 'Nova tarefa' }).waitFor();
        igual(await p.painel.getByLabel('Título').inputValue(), 'Sem tarefa', 'o título vai junto');
        await p.painel.getByRole('button', { name: 'Cancelar' }).click();

        // Quem não vê a Agenda e abre o endereço dela fica no quadro.
        const q = await como(4, { onde: 'agenda' });
        await q.waitForFunction(() => !location.pathname.endsWith('agenda'));
        igual(await q.locator('h1').innerText(), 'Tarefas', 'tela de quem não vê a Agenda');
    },
    async 'agenda: arrastar move, a borda estende e o Alt duplica'() {
        const novo = async (titulo, data, hora, data_fim, hora_fim, dono = 1, horas = null) => {
            const { insertId } = await sql('INSERT INTO compromissos (titulo,descricao,categoria,data,hora,data_fim,hora_fim,duracao_modo,duracao_horas,criado_por_id) VALUES (?,?,?,?,?,?,?,?,?,?)', [titulo, 'Pauta', 'cliente', data, hora, data_fim, hora_fim, horas ? 1 : 0, horas, dono]);
            await sql('INSERT INTO compromisso_participantes (compromisso_id,user_id,data) VALUES (?,2,?)', [insertId, data]);
            return insertId;
        };
        const como_esta = async (id) => { const [c] = await sql('SELECT * FROM compromissos WHERE id=?', [id]); return [c.data, c.hora.slice(0, 5), c.data_fim, c.hora_fim.slice(0, 5), c.duracao_modo, c.duracao_horas && Number(c.duracao_horas)].join(' '); };
        // Uma semana longe de tudo: domingo, 7 de março de 2027.
        const id = await novo('Visita', '2027-03-08', '10:00', '2027-03-08', '11:00', 1, 1);
        const noite = await novo('Virada', '2027-03-08', '22:00', '2027-03-09', '01:00');
        const p = await como(1);
        await p.goto(`${URL_}agenda?visao=semana&em=2027-03-08`);
        const bloco = (n = id, dia) => p.locator(`${dia ? `[data-horas="${dia}"] ` : ''}[data-compromisso="${n}"]`);
        await bloco().waitFor();
        /** Leva da parte agarrada até tantos dias para o lado e tantas horas para baixo. */
        const levar = async (alvo, dias, horas, { pega = 'mover', antes, solta = true } = {}) => {
            const d = await p.locator('[data-horas]').first().boundingBox();
            const b = await alvo.boundingBox();
            const [x, y] = pega === 'dias' ? [b.x + b.width - 3, b.y + b.height / 2] : [b.x + 20, pega === 'horas' ? b.y + b.height - 3 : b.y + 8];
            await p.mouse.move(x, y);
            await p.mouse.down();
            await p.mouse.move(x + 8, y + 8);
            await p.mouse.move(x + dias * d.width, y + (horas * d.height) / 24, { steps: 6 });
            await antes?.();
            if (solta) await p.mouse.up();
        };
        const semJanela = async (o) => { await p.waitForTimeout(120); igual(await p.getByRole('dialog').count(), 0, `janela aberta depois de ${o}`); };

        await levar(bloco(), 2, 3, { antes: async () => { await p.locator('[data-dica]').getByText('qua, 10/03, 13:00–14:00').waitFor(); await p.foto('agenda-arrastando'); } });
        await chega('movido', () => como_esta(id), '2027-03-10 13:00 2027-03-10 14:00 1 1');
        await semJanela('mover');
        igual(await um('SELECT descricao FROM compromissos WHERE id=?', [id]), 'Pauta', 'o resto fica como estava');
        await p.locator('[aria-live]').getByText('Agora é qua, 10/03, 13:00–14:00.').waitFor();
        await p.getByRole('button', { name: 'Desfazer' }).last().click();
        await chega('desfeito', () => como_esta(id), '2027-03-08 10:00 2027-03-08 11:00 1 1');
        await bloco(id, '2027-03-08').waitFor();

        await levar(bloco(), 0, 1.5, { pega: 'horas' });
        await chega('mais uma hora e meia', () => como_esta(id), '2027-03-08 10:00 2027-03-08 12:30 1 2.5');
        await semJanela('estender as horas');
        await levar(bloco(), 2, 0, { pega: 'dias', antes: () => p.foto('agenda-estendendo') });
        await chega('três dias', () => como_esta(id), '2027-03-08 10:00 2027-03-10 12:30 0 ');
        await bloco(id, '2027-03-10').waitFor();
        igual(await bloco().count(), 3, 'um pedaço em cada dia');
        await bloco(id, '2027-03-09').click();
        await p.painel.getByText('Todo dia das').waitFor();
        await p.getByRole('button', { name: 'Desfazer' }).waitFor({ state: 'detached' });
        await p.foto('agenda-varios-dias');
        await p.keyboard.press('Escape');
        await p.painel.waitFor({ state: 'detached' });
        // Agarrado pelo dia do meio, anda inteiro.
        await levar(bloco(id, '2027-03-09'), 1, -1);
        await chega('os três dias andam', () => como_esta(id), '2027-03-09 09:00 2027-03-11 11:30 0 ');
        await levar(bloco(id, '2027-03-11'), -5, 0, { pega: 'dias' });
        await chega('volta a um dia só', () => como_esta(id), '2027-03-09 09:00 2027-03-09 11:30 0 ');

        // Esc larga onde estava, e soltar depois não abre nada.
        await levar(bloco(), 1, 1, { antes: () => p.keyboard.press('Escape') });
        await semJanela('desistir');
        igual(await como_esta(id), '2027-03-09 09:00 2027-03-09 11:30 0 ', 'depois do Esc');
        // Alt solta uma cópia, e o Desfazer apaga só ela.
        const visitas = () => um("SELECT COUNT(*) FROM compromissos WHERE titulo='Visita'");
        await p.keyboard.down('Alt');
        await levar(bloco(), 3, 0, { antes: async () => { await p.locator('[data-dica]').getByText('Duplicar para').waitFor(); await p.foto('agenda-duplicando'); } });
        await p.keyboard.up('Alt');
        await chega('a cópia', visitas, 2);
        igual(await como_esta(id), '2027-03-09 09:00 2027-03-09 11:30 0 ', 'o original fica');
        const copia = await um("SELECT MAX(id) FROM compromissos WHERE titulo='Visita'");
        igual(await como_esta(copia), '2027-03-12 09:00 2027-03-12 11:30 0 ', 'onde a cópia nasceu');
        igual(await um('SELECT user_id FROM compromisso_participantes WHERE compromisso_id=?', [copia]), 2, 'quem participa vai junto');
        await p.getByRole('button', { name: 'Desfazer' }).last().click();
        await chega('a cópia desfeita', visitas, 1);

        // O que vira a noite muda de hora sem perder o tamanho, e não tem borda de estender dias.
        await p.locator('[data-semana]').evaluate((e) => (e.scrollTop = e.scrollHeight));
        igual(await bloco(noite).locator('[data-puxa=dias]').count(), 0, 'estender dias de quem vira a noite');
        await levar(bloco(noite, '2027-03-08'), 1, -4);
        await chega('a noite muda de hora', () => como_esta(noite), '2027-03-09 18:00 2027-03-09 21:00 0 ');

        // No mês: leva para outra semana e estende até o fim da outra.
        await p.goto(`${URL_}agenda?visao=mes&em=2027-03-08`);
        const celula = (dia) => p.locator(`[data-mes] [data-dia="${dia}"]`);
        const noMes = (dia) => celula(dia).locator(`[data-compromisso="${id}"]`);
        const puxa = async (de, para, pega) => {
            const [b, a] = [await noMes(de).boundingBox(), await celula(para).boundingBox()];
            await p.mouse.move(pega ? b.x + b.width - 3 : b.x + 15, b.y + 10);
            await p.mouse.down();
            await p.mouse.move(a.x + 20, a.y + 40, { steps: 6 });
            if (pega) await p.foto('agenda-mes-estendendo');
            await p.mouse.up();
        };
        await noMes('2027-03-09').waitFor();
        await puxa('2027-03-09', '2027-03-17');
        await chega('outro dia, mesma hora', () => como_esta(id), '2027-03-17 09:00 2027-03-17 11:30 0 ');
        await semJanela('mover no mês');
        await noMes('2027-03-17').waitFor();
        await puxa('2027-03-17', '2027-03-23', true);
        await chega('sete dias', () => como_esta(id), '2027-03-17 09:00 2027-03-23 11:30 0 ');

        // Quem só participa não arrasta: vira clique, que abre a janela dele.
        const b = await como(2);
        await b.goto(`${URL_}agenda?visao=mes&em=2027-03-08`);
        const dele = b.locator(`[data-mes] [data-dia="2027-03-17"] [data-compromisso="${id}"]`);
        await dele.waitFor();
        igual(await dele.locator('[data-puxa]').count(), 0, 'bordas para quem só participa');
        await dele.dragTo(b.locator('[data-mes] [data-dia="2027-03-10"]'));
        await b.waitForTimeout(200);
        igual(await como_esta(id), '2027-03-17 09:00 2027-03-23 11:30 0 ', 'quem só participa não move');
        // O servidor recusa: a tela diz e volta.
        await p.route('**/api/agenda/compromissos/*', (r) => r.fulfill({ status: 422, contentType: 'application/json', body: '{"message":"Não deu.","erro":"Não deu."}' }));
        await puxa('2027-03-17', '2027-03-10');
        await p.getByRole('alert').waitFor();
        await noMes('2027-03-17').waitFor();
        igual(await noMes('2027-03-10').count(), 0, 'recusado volta');
        await sql('DELETE FROM compromissos WHERE id IN (?,?)', [id, noite]);
    },
    async 'agenda: o aviso do sino abre o dia, em /quadro/'() {
        const { insertId } = await sql("INSERT INTO compromissos (titulo,data,hora,data_fim,hora_fim,criado_por_id) VALUES ('Virada do ano','2027-02-03','10:00','2027-02-03','11:00',1)");
        // Quem tem Acompanhamentos trata os avisos lá; a Bia não tem.
        await avisou(2, 'Alguém marcou "Virada do ano"', { rota: 'http://velho/agenda?em=2027-02-03', icone: 'calendar' });
        const p = await como(2, { base: DENTRO });
        await p.getByRole('button', { name: /^Notificações/ }).first().click();
        await p.locator('[data-aviso]').getByText('Virada do ano').click();
        await p.locator(`[data-compromisso="${insertId}"]`).waitFor();
        igual(new URL(p.url()).pathname, '/quadro/agenda', 'endereço');
        await p.reload();
        await p.locator(`[data-compromisso="${insertId}"]`).waitFor();
        await p.goBack();
        await p.getByRole('navigation', { name: 'Tarefas' }).waitFor();
        await p.goForward();
        await p.locator('[data-semana]').waitFor();
        await sql('DELETE FROM compromissos WHERE id=?', [insertId]);
        await p.locator(`[data-compromisso="${insertId}"]`).waitFor({ state: 'detached' });
    },
    async 'monitor: cada tela diz o mesmo que a do PHP'() {
        const { telas } = JSON.parse(readFileSync(new URL('monitor-do-php.json', import.meta.url), 'utf8'));
        const p = await como(1);
        const semHa = (t) => t.replace(/há\d+\p{L}+/gu, 'há');
        for (const [onde, php] of Object.entries(telas)) {
            await p.goto(`${URL_}monitor${onde}`);
            const corpo = p.locator('[data-corpo-do-monitor]');
            await corpo.locator('[data-numeros], [data-tabela]').first().waitFor();
            for (const b of await p.getByRole('button', { name: /^Mostrar \d+/ }).all()) await p.getByRole('button', { name: /^Mostrar \d+/ }).first().click();
            // Quem rola é o corpo: nem a página nem a fila de abas podem ganhar uma barra a mais.
            igual(await p.evaluate(() => {
                const [d, abas] = [document.documentElement, document.querySelector('nav[aria-label="Monitor"]')];
                return [d.scrollHeight > d.clientHeight, getComputedStyle(abas).overflowY];
            }), [false, 'hidden'], `${onde || 'geral'}: barras de rolagem`);
            const { tabelas, texto } = await corpo.evaluate((c) => {
                const junto = (t) => t.replace(/[\s·]+/gu, '');
                const tabelas = [...c.querySelectorAll('table')].map((t) => [...t.querySelectorAll('tbody tr')].map((tr) => [...tr.cells].map((td) => junto(td.textContent))).filter((l) => l.length > 1)).filter((t) => t.length);
                return { tabelas, texto: [...c.querySelectorAll('h2,p,td,strong,span,dd,dt,li')].map((e) => e.textContent).join(' ') };
            });
            // A Geral ganhou uma tabela no lugar dos três cartões de acesso.
            if (!onde) tabelas.pop();
            igual(tabelas.length, php.tabelas.length, `${onde || 'geral'}: tabelas`);
            php.tabelas.forEach((t, i) => {
                igual(tabelas[i].length, t.length, `${onde || 'geral'}: linhas da tabela ${i + 1}`);
                t.forEach((l, j) => igual(tabelas[i][j].map(semHa), l.map(semHa), `${onde || 'geral'}: tabela ${i + 1}, linha ${j + 1}`));
            });
            igual(php.numeros.filter((n) => !texto.includes(n)), [], `${onde || 'geral'}: números do PHP que faltam na tela`);
        }
    },
    async 'monitor: quem não tem a permissão não vê, e a Hostinger tem a dela'() {
        const bia = await como(2);
        igual(await bia.getByRole('link', { name: 'Monitor', exact: true }).count(), 0, 'item do menu');
        igual((await bia.request.get(`${URL_}api/monitor/geral`)).status(), 403, 'api');
        await bia.goto(`${URL_}monitor?ver=acesso`);
        await bia.getByRole('navigation', { name: 'Tarefas' }).waitFor();
        await sql('DELETE FROM perfil_permissao WHERE permissao_id=15');
        const antes = pedidosAoMonitor.length;
        const ana = await como(1, { base: DENTRO });
        await ana.getByRole('link', { name: 'Monitor', exact: true }).first().click();
        await ana.getByRole('region', { name: 'Atenção' }).waitFor();
        igual(new URL(ana.url()).pathname, '/quadro/monitor', 'endereço');
        igual(await ana.getByRole('region', { name: 'Hostinger' }).count(), 0, 'Hostinger');
        igual(pedidosAoMonitor.slice(antes).filter((c) => c === 'hostinger'), [], 'nem consulta');
        await ana.screenshot({ path: `${prints}/40-monitor-com-menu.png` });
        await sql('INSERT INTO perfil_permissao (perfil_id,permissao_id,ler) VALUES (1,15,1)');
        // Sem a permissão de exportar, o botão não aparece; com ela, a planilha desce.
        await ana.goto(`${DENTRO}monitor?ver=relatorios&janela=7d`);
        await ana.getByRole('button', { name: 'Imprimir' }).waitFor();
        igual(await ana.getByRole('link', { name: 'Exportar CSV' }).count(), 0, 'exportar');
        await sql('UPDATE perfil_permissao SET imprimir=1 WHERE perfil_id=1 AND permissao_id=14');
        await ana.reload();
        const [baixou] = await Promise.all([ana.waitForEvent('download'), ana.getByRole('link', { name: 'Exportar CSV' }).click()]);
        certo(/^alfamonitor-relatorio-7d-\d{4}-\d\d-\d\d\.csv$/.test(baixou.suggestedFilename()), baixou.suggestedFilename());
        certo(readFileSync(await baixou.path(), 'utf8').startsWith('sistema;no ar'), 'conteúdo da planilha');
        const papel = await ana.pdf({ preferCSSPageSize: true }).catch((e) => e.message);
        certo(papel.length > 20_000, `impressão: ${papel}`);
        writeFileSync(`${prints}/41-monitor-impresso.pdf`, papel);
        igual(await ana.evaluate(() => document.documentElement.classList.contains('theme-light')), false, 'o tema volta depois de imprimir');
    },
    async 'monitor: o alerta que chega aparece sozinho'() {
        const p = await como(1);
        await p.goto(`${URL_}monitor?ver=incidentes&origem=alertas`);
        await p.getByText('O AlfaMonitor ainda não mandou nenhum alerta.').waitFor();
        const { insertId } = await sql(`INSERT INTO monitor_alertas (kind,entity,title,severity,aberto,caiu_em,created_at) VALUES ('metric','vps:9','Disco cheio','critical',1,${AGORA},${AGORA})`);
        await sql(`INSERT INTO monitor_eventos (monitor_alerta_id,event_id,severity,title,ocorreu_em,created_at) VALUES (?,1,'critical','x',${AGORA},${AGORA})`, [insertId]);
        await p.getByRole('region', { name: 'Fora agora' }).getByText('Disco cheio').waitFor();
        await p.screenshot({ path: `${prints}/42-monitor-alerta-ao-vivo.png` });
    },
    async 'manutenção: ignorar, voltar a vigiar e a expressão recusada'() {
        await sql('UPDATE perfil_permissao SET editar=1 WHERE perfil_id=1 AND permissao_id=10');
        const p = await como(1);
        await p.goto(`${URL_}manutencao`);
        await p.getByText('Nenhum sistema manda erros ao vigia ainda.').waitFor();
        const errou = (texto, sistema = 7) => sql(`INSERT INTO vigia_erros SET ?, primeira_vez=${AGORA}, ultima_vez=${AGORA}, created_at=${AGORA}, updated_at=${AGORA}`, [{ sistema_id: sistema, ambiente: 'producao', assinatura: randomBytes(32).toString('hex'), padrao: texto, nivel: 'ERROR', mensagem: texto, total: 3 }]).then((r) => r.insertId);
        const [um_, dois] = [await errou('Catraca muda'), await errou('Boleto sem linha digitável', 8)];
        // O vigia grava por fora: aparece sozinho.
        const linhaDe = (id) => p.locator(`[data-erro="${id}"]`);
        await linhaDe(dois).waitFor();
        await linhaDe(um_).getByRole('button', { name: 'Ignorar' }).click();
        await p.getByRole('dialog').getByText('Ignorar este erro no AlfaGym?').waitFor();
        await p.screenshot({ path: `${prints}/43-manutencao-ignorar.png` });
        await p.getByRole('dialog').getByRole('button', { name: 'Ignorar' }).click();
        await linhaDe(um_).waitFor({ state: 'detached' });
        igual(await sql('SELECT sistema_id,padrao FROM vigia_ignorados').then((l) => l.map((x) => ({ ...x }))), [{ sistema_id: 7, padrao: 'Catraca muda' }], 'regra');
        igual(await um('SELECT ignorado FROM vigia_erros WHERE id=?', [um_]), 1, 'marca');
        const campo = p.getByLabel('Texto ou /regex/ a ignorar');
        await campo.fill('/(boleto/');
        await campo.press('Enter');
        await p.getByText('Expressão regular inválida: /(boleto/').waitFor();
        igual(await campo.inputValue(), '/(boleto/', 'a recusada fica para corrigir');
        await campo.fill('/^boleto/');
        await campo.press('Enter');
        await linhaDe(dois).waitFor({ state: 'detached' });
        await chega('campo limpo', () => campo.inputValue(), '');
        // Janela baixa: a lista rola, e o botão "Conversas" não pode ficar por cima do último.
        await p.setViewportSize({ width: 1440, height: 480 });
        await p.locator('[data-regra]').filter({ hasText: 'Catraca muda' }).getByRole('button', { name: 'Voltar a vigiar' }).click();
        await p.getByRole('dialog').getByRole('button', { name: 'Voltar a vigiar' }).click();
        await linhaDe(um_).waitFor();
        igual(await um('SELECT COUNT(*) FROM vigia_ignorados'), 1, 'sobra uma');
        // Quem só lê vê tudo e não mexe; quem não tem a permissão nem vê.
        await sql('UPDATE perfil_permissao SET editar=0 WHERE perfil_id=1 AND permissao_id=10');
        await p.reload();
        await linhaDe(um_).waitFor();
        igual(await p.locator('[data-corpo-da-manutencao]').getByRole('button', { name: /^(Ignorar|Voltar a vigiar)$/ }).count(), 0, 'botões de quem só lê');
        const bia = await como(2);
        igual(await bia.getByRole('link', { name: 'Manutenção e atualizações' }).count(), 0, 'item do menu');
        igual((await bia.request.get(`${URL_}api/manutencao/erros`)).status(), 403, 'api');
        await sql('DELETE FROM vigia_erros; DELETE FROM vigia_ignorados');
    },
    async 'funil: cadastrar, editar, mover, perder, virar cliente e excluir'() {
        await sql("UPDATE perfil_permissao SET incluir=1,editar=1,excluir=1 WHERE perfil_id=1 AND permissao_id=13; INSERT INTO revendas (id,nome,ativo) VALUES (3,'Revenda Sul',1),(4,'Revenda Parada',0)");
        const p = await como(1);
        await p.getByRole('link', { name: 'Funil de Vendas' }).first().click();
        await p.getByText('Nenhum lead cadastrado').waitFor();
        igual(new URL(p.url()).pathname, '/funil', 'endereço');
        const lead = async (nome) => ({ ...(await sql('SELECT * FROM leads WHERE nome=?', [nome]))[0] });
        const card = (id) => p.locator(`article[data-lead="${id}"]`);
        const coluna = (e) => p.locator(`section[data-estagio=${e}]`);

        await p.getByRole('button', { name: '+ Novo lead' }).first().click();
        const f = p.getByRole('dialog');
        await f.getByLabel('Nome da empresa ou pessoa').fill('Academia Nova');
        await f.getByLabel('Sistema').selectOption('7');
        igual(await f.getByLabel('Revenda').locator('option').allInnerTexts(), ['Venda direta', 'Revenda Sul'], 'só as revendas ativas');
        igual(await f.getByLabel('Sistema').locator('option').allInnerTexts(), ['Ainda não sei', 'AlfaGym'], 'só produtos');
        await f.getByLabel('Revenda').selectOption('3');
        await f.getByLabel('Como chegou').selectOption('Indicação');
        await f.getByLabel('Valor estimado, em reais').fill('1.234,5');
        await f.getByLabel('Telefone').fill('00912345678');
        await f.getByLabel('E-mail').fill('dono@nova.exemplo');
        await f.getByLabel('Próximo passo').fill('Ligar amanhã');
        await f.getByRole('button', { name: 'Cadastrar' }).click();
        await f.waitFor({ state: 'detached' });
        let l = await lead('Academia Nova');
        const { id } = l;
        igual([l.valor_estimado, l.telefone, l.email, l.revenda_id, l.sistema_id, l.tipo_interesse, l.origem, l.estagio, l.vendedor_id, l.proximo_passo], ['1234.50', '(00) 91234-5678', 'dono@nova.exemplo', 3, 7, 'saas', 'Indicação', 'lead', 1, 'Ligar amanhã'], 'cadastro');
        await card(id).getByText('R$ 1.234,50').waitFor();

        // Pelo painel, cada campo grava ao sair dele.
        await card(id).locator('h3').click();
        const d = p.getByRole('dialog');
        await d.getByRole('button', { name: /^Próximo passo/ }).click();
        await d.getByLabel('Próximo passo').fill('Mandar proposta');
        await d.getByRole('heading', { name: 'Observações' }).click();
        await chega('próximo passo', async () => (await lead('Academia Nova')).proximo_passo, 'Mandar proposta');
        await d.getByLabel('Valor').fill('R$ 2.000');
        await d.getByLabel('Valor').press('Enter');
        await chega('valor', async () => (await lead('Academia Nova')).valor_estimado, '2000.00');
        await d.getByLabel('CPF ou CNPJ').fill('12345678000199');
        await d.getByLabel('CPF ou CNPJ').press('Enter');
        await chega('documento', async () => (await lead('Academia Nova')).cpf_cnpj, '12.345.678/0001-99');
        const busca = await como(1);
        for (const [gravado, termos] of [['12.ABC.345/01DE-35', ['12abc34501de35', '12.abc.345/01de-35']], ['12ABC34501DE35', ['12.abc.345/01de-35']], ['12.345.678/0001-99', ['12345678000199', '12.345.678/0001-99']]]) {
            await sql('UPDATE leads SET cpf_cnpj=? WHERE id=?', [gravado, id]);
            for (const t of termos) {
                await busca.goto(`${URL_}funil?busca=${encodeURIComponent(t)}`);
                await busca.locator(`[data-lead="${id}"]`).getByText('no CPF ou CNPJ').waitFor();
            }
        }
        await d.getByLabel('E-mail').fill('errado');
        await d.getByLabel('E-mail').press('Enter');
        await p.getByText('Este e-mail não parece válido.').waitFor();
        await chega('recusado volta ao gravado', () => d.getByLabel('E-mail').inputValue(), 'dono@nova.exemplo');
        await p.getByRole('alert').getByRole('button', { name: 'Fechar o aviso' }).click();
        await d.getByLabel('Novo comentário').fill('Falei com o dono');
        await d.getByRole('button', { name: 'Comentar' }).click();
        await d.getByText('Falei com o dono').last().waitFor();
        await d.getByLabel('Anexar arquivo').setInputFiles(`${prints}/print.png`);
        await d.getByRole('link', { name: /print\.png/ }).waitFor();
        const baixa = await p.request.get(`${URL_}${await d.getByRole('link', { name: /print\.png/ }).getAttribute('href')}`);
        igual([baixa.status(), (await baixa.body()).equals(png)], [200, true], 'o arquivo volta igual');
        await p.foto('44-funil-painel');
        await d.getByRole('button', { name: 'Remover print.png' }).click();
        await d.getByRole('button', { name: 'Remover', exact: true }).click();
        await d.getByText('Nenhum arquivo.').waitFor();
        igual(await um('SELECT COUNT(*) FROM lead_anexos WHERE lead_id=?', [id]), 0, 'anexo removido');
        await p.keyboard.press('Escape');
        await d.waitFor({ state: 'detached' });

        // Arrastar até uma coluna vazia, que está recolhida.
        const puxar = async (para) => {
            const [c, alvo] = [await card(id).boundingBox(), await coluna(para).boundingBox()];
            await p.mouse.move(c.x + 60, c.y + 12);
            await p.mouse.down();
            await p.mouse.move(c.x + 70, c.y + 20, { steps: 3 });
            await p.waitForTimeout(80);
            await p.mouse.move(alvo.x + 20, alvo.y + 160, { steps: 12 });
            await p.waitForTimeout(80);
            await p.mouse.move(alvo.x + 21, alvo.y + 160);
            await p.mouse.up();
        };
        await puxar('proposta');
        await chega('arrastou', async () => (await lead('Academia Nova')).estagio, 'proposta');
        await coluna('proposta').locator(`[data-lead="${id}"]`).waitFor();
        igual(await p.getByRole('dialog').count(), 0, 'soltar não abre o lead');
        await puxar('perdido');
        await p.getByRole('dialog', { name: 'Motivo da perda' }).getByRole('button', { name: 'Preço' }).click();
        await chega('perdeu', async () => { const x = await lead('Academia Nova'); return [x.estagio, x.motivo_perda]; }, ['perdido', 'preco']);
        await coluna('perdido').getByText('Preço').waitFor();

        // Outra pessoa moveu enquanto a tela estava velha: não passa por cima.
        await p.route('**/api/funil', (r) => r.abort());
        await p.route('**/ao-vivo*', (r) => r.abort());
        await sql("UPDATE leads SET estagio='contrato',motivo_perda=NULL WHERE id=?", [id]);
        const r = await p.evaluate(async (x) => { const q = await (await fetch('api/quadro')).json(); const v = await fetch(`api/funil/${x}/mover`, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': q.token }, body: JSON.stringify({ de: 'perdido', para: 'lead' }) }); return (await v.json()).erro; }, id);
        igual(r, 'Alguém já moveu este lead: ele está em Contrato.', 'recusa');
        await p.unroute('**/api/funil');
        // Sem religar, a página recarregada ainda acusaria a conexão cortada de propósito.
        await p.unroute('**/ao-vivo*');
        await p.reload();
        erros.length = 0;

        // Virar cliente pergunta, cria o cadastro uma vez só e avisa quem acompanha o comercial.
        const virar = async () => {
            await card(id).getByRole('button', { name: /^Mover/ }).click();
            await card(id).getByRole('button', { name: 'Cliente Ativo' }).click();
        };
        await coluna('contrato').locator(`[data-lead="${id}"]`).waitFor();
        await virar();
        await p.getByRole('dialog', { name: 'Virar cliente' }).waitFor();
        await p.foto('45-funil-virar-cliente');
        igual(await um('SELECT COUNT(*) FROM clientes'), 0, 'ainda não criou');
        await p.getByRole('dialog').getByRole('button', { name: 'Virar cliente' }).click();
        await p.getByText('Academia Nova convertido em cliente!').waitFor();
        const c = (await sql('SELECT * FROM clientes'))[0];
        igual([c.nome, c.revenda_id, c.cpf_cnpj, (await lead('Academia Nova')).cliente_id], ['Academia Nova', 3, '12.345.678/0001-99', c.id], 'cliente');
        await card(id).getByRole('button', { name: /^Mover/ }).click();
        await card(id).getByRole('button', { name: 'Implantação' }).click();
        await coluna('implantacao').locator(`[data-lead="${id}"]`).waitFor();
        await virar();
        await coluna('cliente_ativo').locator(`[data-lead="${id}"]`).waitFor();
        igual(await um('SELECT COUNT(*) FROM clientes'), 1, 'não duplicou');

        // Gravação por fora aparece sozinha.
        await sql(`INSERT INTO leads (nome,tipo_interesse,estagio,created_at,updated_at) VALUES ('Veio do PHP','site','qualificacao',${AGORA},${AGORA})`);
        await coluna('qualificacao').getByText('Veio do PHP').waitFor();

        await card(id).locator('h3').click();
        await p.getByRole('dialog').getByRole('button', { name: 'Mais ações' }).click();
        await p.getByRole('dialog').getByRole('button', { name: 'Excluir lead' }).click();
        igual(await um('SELECT COUNT(*) FROM leads WHERE deleted_at IS NOT NULL'), 0, 'o primeiro clique só pergunta');
        await p.getByRole('dialog').getByRole('button', { name: 'Confirmar exclusão' }).click();
        await card(id).waitFor({ state: 'detached' });
        certo((await lead('Academia Nova')).deleted_at, 'fica guardado no banco');
        await sql('DELETE FROM leads; DELETE FROM clientes');
    },
    async 'funil: quem só lê, quem não vê e quem só tem o funil'() {
        await sql(`INSERT INTO leads (id,nome,tipo_interesse,estagio,vendedor_id,created_at,updated_at) VALUES (901,'Da Ana','site','lead',1,${AGORA},${AGORA}),(902,'Do Caio','site','lead',3,${AGORA},${AGORA})`);
        const bia = await como(2);
        igual(await bia.getByRole('link', { name: 'Funil de Vendas' }).count(), 0, 'item do menu');
        igual((await bia.request.get(`${URL_}api/funil`)).status(), 403, 'api');
        await bia.goto(`${URL_}funil?lead=901`);
        await bia.getByRole('navigation', { name: 'Tarefas' }).waitFor();
        igual(new URL(bia.url()).pathname, '/', 'cai no quadro');
        // O financeiro: vê o funil inteiro, e nada de tarefas.
        await sql("INSERT INTO perfis (id,nome,slug,nao_expira_por_ociosidade) VALUES (9,'Financeiro','financeiro',0); INSERT INTO perfil_permissao (perfil_id,permissao_id,ler) VALUES (9,13,1),(9,6,1); DELETE FROM perfil_user WHERE user_id=3; INSERT INTO perfil_user (user_id,perfil_id) VALUES (3,9)");
        const s = await login(3);
        const contexto = await navegador.newContext({ viewport: COMPUTADOR });
        abertos.push(contexto);
        await contexto.addCookies([{ name: COOKIE, value: s.cookie, url: DENTRO }]);
        const p = await contexto.newPage();
        p.on('pageerror', (e) => erros.push(e.message));
        await p.goto(DENTRO);
        await p.locator('article[data-lead="901"]').waitFor();
        igual(new URL(p.url()).pathname, '/quadro/funil', 'entra direto no funil');
        igual([await p.getByRole('button', { name: /espera você|conversas das tarefas/ }).count(), await p.getByRole('button', { name: /Novo lead|^Mover/ }).count(), await p.locator('article').count()], [0, 0, 2], 'sem tarefas e sem mexer');
        await p.screenshot({ path: `${prints}/p-46-funil-financeiro.png` });
        const q = await (await p.request.get(`${DENTRO}api/quadro`)).json();
        igual([q.tarefas.length, q.eu.ler], [0, false], 'nenhuma tarefa vai na resposta');
        igual((await p.request.get(`${DENTRO}api/busca?q=a`)).status(), 403, 'busca de tarefas');
        // Sem o painel financeiro, só a própria carteira.
        await sql('DELETE FROM perfil_permissao WHERE perfil_id=9 AND permissao_id=6');
        await p.reload();
        await p.getByText('1 lead da sua carteira').waitFor();
        igual(await p.locator('article').evaluateAll((l) => l.map((e) => e.dataset.lead)), ['902'], 'carteira');
        igual((await p.request.get(`${DENTRO}api/funil/901`)).status(), 403, 'o lead do outro');
        await sql('DELETE FROM leads; DELETE FROM perfil_user WHERE user_id=3; INSERT INTO perfil_user (user_id,perfil_id) VALUES (3,2); DELETE FROM perfil_permissao WHERE perfil_id=9; DELETE FROM perfis WHERE id=9');
    },
    async 'revendas e clientes: cadastrar, dar acesso, licença, ficha e remover'() {
        await sql(`INSERT INTO permissoes (id,recurso,descricao) VALUES (20,'clientes','x'),(21,'licencas','x');
            INSERT INTO perfil_permissao (perfil_id,permissao_id,ler,incluir,editar,excluir) VALUES (1,20,1,1,1,1),(1,21,1,1,1,1);
            UPDATE perfil_permissao SET incluir=1,editar=1,excluir=1 WHERE perfil_id=1 AND permissao_id=7;
            DELETE FROM clientes; DELETE FROM revendas; INSERT INTO perfis (id,nome,slug) VALUES (30,'Revenda','revenda')`);
        await sql(`UPDATE sistemas SET base_url='http://127.0.0.1:${8250 + parte}', token=?, unidade_cobranca='academia ativa', capacidades='["provisiona_revenda","provisiona_cliente","exige_admin_no_cliente","gerencia_licenca"]' WHERE id=7`, [fechar('chave')]);
        const p = await como(1);
        // Quem consulta CNPJ é a internet: aqui, de mentira.
        await p.route('**/brasilapi.com.br/**', (r) => r.fulfill({ headers: { 'access-control-allow-origin': '*' }, json: {} }));
        await p.getByRole('link', { name: 'Revendas e clientes' }).first().click();
        await p.getByText('Nenhuma revenda cadastrada').waitFor();
        igual(new URL(p.url()).pathname, '/revendas', 'endereço');
        const d = p.getByRole('dialog');

        await p.getByRole('button', { name: 'Nova revenda' }).first().click();
        await d.getByLabel('Nome da revenda').fill('Revenda Sul');
        await d.getByLabel('Quem atende').fill('Lia');
        await d.getByLabel('Telefone').fill('00912345678');
        await d.getByLabel('CNPJ').fill('12.abc.345/01de-36');
        await d.getByRole('button', { name: 'Cadastrar' }).click();
        await d.getByText('CNPJ inválido. Confira as letras e os números.').waitFor();
        igual(await um('SELECT COUNT(*) FROM revendas'), 0, 'CNPJ torto não cadastra');
        await d.getByLabel('CNPJ').fill('12.abc.345/01de-35');
        await d.getByRole('button', { name: 'Cadastrar' }).click();
        await p.getByRole('dialog', { name: 'Revenda Revenda Sul' }).waitFor();
        const r = (await sql('SELECT * FROM revendas'))[0];
        igual([r.nome, r.contato_nome, r.contato_telefone, r.ativo, r.cnpj], ['Revenda Sul', 'Lia', '(00) 91234-5678', 1, '12ABC34501DE35'], 'revenda');
        // Gravado antes com pontos, vai limpo ao outro sistema do mesmo jeito.
        await sql("UPDATE revendas SET cnpj='12.abc.345/01de-35'");
        await d.getByRole('button', { name: 'Dar acesso' }).click();
        await d.getByLabel('Nome de quem administra').fill('Lia Sul');
        await d.getByLabel('E-mail para entrar').fill('bia@x.exemplo');
        await d.getByLabel(/^Senha/).fill('senha-de-teste');
        await d.getByRole('button', { name: 'Criar o acesso' }).click();
        await d.getByText('Já tem conta no AlfaGym e entra neste painel.').waitFor();
        igual([pedidosAoSistema.at(-1)[0], pedidosAoSistema.at(-1)[1].cnpj], ['/revendas', '12ABC34501DE35'], 'CNPJ enviado da revenda');
        const conta = (await sql("SELECT * FROM users WHERE email='bia@x.exemplo'"))[0];
        igual([conta.revenda_id, conta.primeiro_acesso, conta.password.slice(0, 7)], [r.id, 0, '$2y$12$'], 'conta da revenda');
        certo(!JSON.stringify(await sql('SELECT alteracoes FROM auditorias')).includes('senha-de-teste'), 'a senha não vai à auditoria');
        await p.keyboard.press('Escape');

        // O cliente nasce aqui e no AlfaGym, à espera da licença. Recusado lá, não nasce em lugar nenhum.
        await p.getByRole('button', { name: /^Clientes/ }).click();
        await p.getByRole('button', { name: 'Novo cliente' }).first().click();
        igual(await d.getByLabel('Revenda').inputValue(), String(r.id), 'a única revenda já vem escolhida');
        await d.getByLabel('CNPJ').fill('ab.cde.fgh/0001-95');
        await d.getByLabel('Razão social').fill('Academia Recusada');
        await d.getByRole('button', { name: 'AlfaGym' }).click();
        await d.getByLabel('Nome de quem administra').fill('Rui');
        await d.getByLabel('E-mail para entrar').fill('rui@x.exemplo');
        await d.getByLabel(/^Senha/).fill('outra-senha-1');
        await d.getByRole('button', { name: 'Contrato mensal' }).click();
        await d.getByLabel('Valor mensal, em reais').fill('199,9');
        await d.getByLabel(/^Dia do vencimento/).fill('10');
        const antes = pedidosAoSistema.length;
        await d.getByRole('button', { name: 'Cadastrar' }).click();
        igual(await d.locator('input:invalid').evaluateAll((l) => l.map((e) => e.labels[0].textContent)), ['Telefone', 'Cidade', 'UF'], 'o AlfaGym exige');
        await d.getByLabel('Telefone').fill('27900000000');
        await d.getByLabel('Cidade').fill('Vitória');
        await d.getByLabel('UF').fill('ES');
        igual(pedidosAoSistema.length, antes, 'faltando dado, nada é enviado');
        await d.getByRole('button', { name: 'Cadastrar' }).click();
        await p.getByText('AlfaGym recusou: Este CNPJ já tem cadastro.').waitFor();
        igual([await um('SELECT COUNT(*) FROM clientes'), await um('SELECT COUNT(*) FROM cliente_sistema')], [0, 0], 'recusado não fica');
        await p.foto('47-cliente-recusado');
        await d.getByLabel('Razão social').fill('Academia Nova Ltda');
        await d.getByRole('button', { name: 'Cadastrar' }).click();
        await p.getByRole('dialog', { name: 'Cliente Academia Nova Ltda' }).waitFor();
        const cliente = async () => (await sql('SELECT * FROM clientes ORDER BY id DESC LIMIT 1'))[0];
        const { id } = await cliente();
        igual([(await cliente()).cpf_cnpj, pedidosAoSistema.at(-1)[0], pedidosAoSistema.at(-1)[1].cnpj], ['ABCDEFGH000195', '/clientes', 'ABCDEFGH000195'], 'CNPJ do cliente, gravado e enviado');
        igual([(await cliente()).valor_mensal, (await cliente()).dia_vencimento, (await cliente()).tipo_cliente], ['199.90', 10, 'CONTRATO'], 'contrato');

        const l = d.locator('[data-licenca="7"]');
        const licenca = async () => (await sql('SELECT * FROM cliente_sistema WHERE cliente_id=? AND sistema_id=7', [id]))[0];
        await l.getByText('Aguarda liberação').waitFor();
        // Quem espera pode ainda não contar como quem usa: liberado, passa a contar e não some da ficha.
        await sql('UPDATE cliente_sistema SET ativo=0, cancelado_em=NOW(), uso_unidades=0 WHERE cliente_id=? AND sistema_id=7', [id]);
        await l.getByText('0 academias ativas').waitFor();
        await l.getByRole('button', { name: 'Liberar licença' }).click();
        await l.getByLabel('Valor, em reais').fill('150');
        await l.getByRole('button', { name: 'Liberar a licença' }).click();
        await l.getByText('Ativa', { exact: true }).waitFor();
        igual([(await licenca()).licenca_fim_em, (await licenca()).licenca_id_externo], ['2099-01-31', 'l-1'], 'liberada');
        igual([(await licenca()).ativo, (await licenca()).cancelado_em], [1, null], 'passa a usar');
        igual(pedidosAoSistema.at(-1), ['/licencas', { tipo: 'mensal', valor: 150, obs: null, cliente_id_externo: 'c-1' }], 'pedido ao AlfaGym');
        await l.getByRole('button', { name: 'Suspender' }).click();
        igual((await licenca()).status_saas, 'ativo', 'o primeiro clique só pergunta');
        await l.getByRole('button', { name: 'Suspender o acesso' }).click();
        await l.getByText('Suspensa', { exact: true }).waitFor();
        await p.foto('48-cliente-suspenso');
        igual((await sql("SELECT titulo FROM notificacoes WHERE destinatario_id=? ORDER BY id", [conta.id])).map((n) => n.titulo), ['Licença de Academia Nova Ltda liberada', 'Acesso de Academia Nova Ltda bloqueado'], 'avisos à revenda');
        // Na hora seguinte a sincronização marca o suspenso como quem não usa: ele continua na ficha, para ser reativado.
        await sql('UPDATE cliente_sistema SET ativo=0 WHERE cliente_id=? AND sistema_id=7', [id]);
        await p.reload();
        await l.getByText('Suspensa', { exact: true }).waitFor();
        await l.getByRole('button', { name: 'Reativar' }).click();
        await l.getByRole('button', { name: 'Reativar o acesso' }).click();
        await l.getByText('Ativa', { exact: true }).waitFor();
        igual((await licenca()).ativo, 1, 'reativado volta a usar');
        // Quem renovou com a tela velha não passa por cima do que outra pessoa fez.
        await p.route('**/ao-vivo*', (q) => q.abort());
        const quantos = pedidosAoSistema.length;
        const recusa = await p.evaluate(async (c) => { const q = await (await fetch('api/quadro')).json(); const v = await fetch(`api/clientes/${c}/licencas/7`, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': q.token }, body: JSON.stringify({ gesto: 'renovar', fim: '2030-01-01' }) }); return (await v.json()).erro; }, id);
        igual([recusa, pedidosAoSistema.length], ['Alguém já mexeu nesta licença. Confira como ela ficou antes de continuar.', quantos], 'renovação velha');
        await p.unroute('**/ao-vivo*');

        // A ficha grava campo a campo.
        const campo = async (nome, valor) => { await d.getByLabel(nome, { exact: true }).fill(valor); await d.getByLabel(nome, { exact: true }).press('Enter'); };
        const doc = (await cliente()).cpf_cnpj;
        await campo('CNPJ', '12.abc.345/01de-36');
        await p.getByText('CNPJ inválido. Confira as letras e os números.').waitFor();
        igual((await cliente()).cpf_cnpj, doc, 'CNPJ torto não grava');
        await campo('CNPJ', '12.abc.345/01de-35');
        await chega('CNPJ com letras', async () => (await cliente()).cpf_cnpj, '12ABC34501DE35');
        const busca = await como(1);
        for (const t of ['12.ABC.345/01DE-35', '12abc34501de35', '12.abc.345']) {
            await busca.goto(`${URL_}revendas?aba=clientes&busca=${encodeURIComponent(t)}`);
            await busca.locator(`tr[data-cliente="${id}"]`).getByText('12.ABC.345/01DE-35').waitFor();
            await busca.goto(`${URL_}revendas?busca=${encodeURIComponent(t)}`);
            await busca.locator(`tr[data-revenda="${r.id}"]`).getByText('12.ABC.345/01DE-35').waitFor();
        }
        // Ficha antiga, com texto no campo: reenviada igual, grava o resto e não mexe nele.
        await sql("UPDATE clientes SET cpf_cnpj='a definir 1' WHERE id=?", [id]);
        igual(await p.evaluate(async (c) => { const q = await (await fetch('api/quadro')).json(); return (await fetch(`api/clientes/${c}`, { method: 'PUT', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': q.token }, body: JSON.stringify({ documento: 'a definir 1', numero: '77' }) })).ok; }, id), true, 'ficha antiga');
        igual([(await cliente()).cpf_cnpj, (await cliente()).numero], ['a definir 1', '77'], 'ficha antiga fica como está');
        // A mudança chega à ficha aberta sozinha: escrever antes disso perderia o que se digitou.
        await chega('a ficha aberta acompanha', () => d.getByLabel('CNPJ', { exact: true }).inputValue(), 'a definir 1');
        await campo('CNPJ', '12345678000199');
        await chega('CNPJ', async () => (await cliente()).cpf_cnpj, '12345678000199');
        await campo('Nome fantasia', 'Academia Nova');
        await chega('nome', async () => (await cliente()).nome, 'Academia Nova');
        await d.getByLabel('Vencimento', { exact: true }).selectOption('15');
        await chega('vencimento', async () => (await cliente()).dia_vencimento, 15);
        await campo('Valor mensal', 'abc');
        await p.getByText('Escreva o valor assim: 199 ou 199,90.').waitFor();
        igual((await cliente()).valor_mensal, '199.90', 'valor torto não grava');
        await d.getByRole('button', { name: 'Incluir e-mail' }).click();
        await d.getByLabel('Novo e-mail').fill('contas@nova.exemplo');
        await d.getByLabel('Novo e-mail').press('Enter');
        await d.getByLabel('E-mail 1').waitFor();
        await d.getByRole('button', { name: 'Financeiro' }).click();
        await chega('e-mail financeiro', async () => (await sql('SELECT email,principal,financeiro FROM cliente_emails')).map((e) => [e.email, e.principal, e.financeiro]), [['contas@nova.exemplo', 1, 1]]);
        await d.getByLabel('Como paga', { exact: true }).selectOption('avulso');
        await chega('avulso', async () => [(await cliente()).tipo_cliente, (await cliente()).valor_mensal], ['AVULSO', null]);
        await d.getByLabel('Como paga', { exact: true }).selectOption('contrato');
        await d.getByLabel('Valor mensal, em reais').fill('300');
        await d.getByLabel(/^Dia do vencimento/).fill('5');
        await d.getByRole('button', { name: 'Passar para contrato' }).click();
        await chega('contrato', async () => [(await cliente()).tipo_cliente, (await cliente()).valor_mensal, (await cliente()).dia_vencimento], ['CONTRATO', '300.00', 5]);
        await d.getByRole('button', { name: 'Mais ações' }).click();
        await d.getByRole('button', { name: 'Marcar como inativo' }).click();
        await chega('inativo', async () => (await cliente()).ativo, 0);
        await p.foto('49-cliente-ficha');
        const maisAcoes = d.getByRole('button', { name: 'Mais ações' });
        if (await maisAcoes.getAttribute('aria-expanded') !== 'true') await maisAcoes.click();
        await d.getByRole('button', { name: 'Remover cliente' }).click();
        igual((await cliente()).deleted_at, null, 'o primeiro clique só pergunta');
        await d.getByRole('button', { name: 'Confirmar', exact: true }).click();
        await d.waitFor({ state: 'detached' });
        certo((await cliente()).deleted_at, 'fica guardado no banco');
        await p.unroute('**/ao-vivo*');
        // Gravação por fora aparece sozinha.
        await p.reload();
        await p.getByText('Nenhum cliente cadastrado').waitFor();
        await sql(`INSERT INTO clientes (nome,revenda_id,created_at,updated_at) VALUES ('Veio do PHP',?,${AGORA},${AGORA})`, [r.id]);
        await p.getByRole('button', { name: 'Veio do PHP' }).waitFor();
        await sql("DELETE FROM clientes; DELETE FROM users WHERE email='bia@x.exemplo'; DELETE FROM notificacoes; DELETE FROM origens_externas; DELETE FROM revendas; DELETE FROM perfil_permissao WHERE permissao_id IN (20,21); DELETE FROM permissoes WHERE id IN (20,21); DELETE FROM perfis WHERE id=30");
    },
    async 'revendas e clientes: quem só lê, quem só cuida de licença e quem não vê'() {
        await sql(`INSERT INTO permissoes (id,recurso,descricao) VALUES (20,'clientes','x'),(21,'licencas','x'); DELETE FROM clientes; DELETE FROM revendas;
            INSERT INTO revendas (id,nome,ativo) VALUES (5,'Revenda Sul',1); INSERT INTO clientes (id,nome,razao_social,revenda_id) VALUES (50,'Academia Um','Academia Um',5);
            UPDATE sistemas SET capacidades='["gerencia_licenca"]' WHERE id=7;
            INSERT INTO cliente_sistema (cliente_id,sistema_id,ativo,status_saas,licenca_id_externo,licenca_fim_em) VALUES (50,7,1,'ativo','9','2099-01-01')`);
        const bia = await como(2);
        igual(await bia.getByRole('link', { name: 'Revendas e clientes' }).count(), 0, 'item do menu');
        igual([(await bia.request.get(`${URL_}api/carteira`)).status(), (await bia.request.get(`${URL_}api/clientes/50`)).status()], [403, 403], 'api');
        await sql(`INSERT INTO perfis (id,nome,slug,nao_expira_por_ociosidade) VALUES (9,'Financeiro','financeiro',0); INSERT INTO perfil_permissao (perfil_id,permissao_id,ler,incluir,editar) VALUES (9,20,1,0,0),(9,21,1,0,1);
            DELETE FROM perfil_user WHERE user_id=3; INSERT INTO perfil_user (user_id,perfil_id) VALUES (3,9)`);
        const s = await login(3);
        const contexto = await navegador.newContext({ viewport: COMPUTADOR });
        abertos.push(contexto);
        await contexto.addCookies([{ name: COOKIE, value: s.cookie, url: DENTRO }]);
        const p = await contexto.newPage();
        p.on('pageerror', (e) => erros.push(e.message));
        await p.goto(`${DENTRO}revendas?cliente=50`);
        const d = p.getByRole('dialog');
        await d.getByText('Sistemas e licenças').waitFor();
        await d.getByText('E-mails').waitFor();
        igual([await p.getByRole('navigation', { name: 'Revendas e clientes' }).count(), await d.getByRole('button', { name: 'Suspender' }).count(), await d.getByRole('button', { name: /Renovar|Não usa mais|Mais ações/ }).count(), await d.locator('input, select, textarea').count()], [0, 1, 0, 0], 'só suspender');
        await p.screenshot({ path: `${prints}/p-50-cliente-so-licenca.png` });
        const q = await (await p.request.get(`${DENTRO}api/quadro`)).json();
        const manda = async (metodo, onde, data) => (await p.request.fetch(`${DENTRO}api/${onde}`, { method: metodo, headers: { 'X-CSRF-TOKEN': q.token }, data })).status();
        igual([await manda('PUT', 'clientes/50', { cidade: 'X' }), await manda('DELETE', 'clientes/50', {}), await manda('POST', 'clientes/50/licencas/7', { gesto: 'renovar' }), await manda('PUT', 'revendas/5', { nome: 'X' }), await manda('PUT', 'clientes/50/sistemas/7', { usa: false })], [403, 403, 403, 403, 403], 'recusas');
        const c = await (await p.request.get(`${DENTRO}api/carteira`)).json();
        igual([c.revendas.length, c.clientes.length], [0, 1], 'sem permissão de revendas, elas não vão na resposta');
        await sql('DELETE FROM clientes; DELETE FROM revendas; DELETE FROM perfil_user WHERE user_id=3; INSERT INTO perfil_user (user_id,perfil_id) VALUES (3,2); DELETE FROM perfil_permissao WHERE perfil_id=9; DELETE FROM perfis WHERE id=9; DELETE FROM permissoes WHERE id IN (20,21)');
    },
    async 'produtos: cadastrar, corrigir, preço, chave, ícone e histórico'() {
        await sql(`INSERT INTO permissoes (id,recurso,descricao) VALUES (20,'sistemas','x'),(21,'auditoria','x'); INSERT INTO perfil_permissao (perfil_id,permissao_id,ler,incluir,editar,excluir) VALUES (1,20,1,1,1,1),(1,21,1,0,0,0);
            DELETE FROM clientes; DELETE FROM revendas; INSERT INTO revendas (id,nome,ativo) VALUES (5,'Revenda Sul',1)`);
        const p = await como(1);
        await p.getByRole('link', { name: 'Produtos' }).first().click();
        await p.getByRole('button', { name: 'Novo produto' }).click();
        const d = p.getByRole('dialog');
        const s = async () => (await sql("SELECT * FROM sistemas WHERE slug='loja-sao-joao'"))[0];
        const ate = async (quer, o_que) => { for (let i = 0; !await quer(); i++) { certo(i < 60, o_que); await p.waitForTimeout(50); } };
        const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');
        await d.getByLabel('Nome').fill('Loja São João');
        await d.getByLabel('O que se conta para cobrar').fill('loja ativa');
        await d.getByLabel('Arquivo do ícone').setInputFiles({ name: 'x.png', mimeType: 'image/png', buffer: png });
        await d.getByRole('button', { name: 'Endereços, chave e identificador' }).click();
        await d.getByLabel('Endereço da API').fill('https://10.0.0.1');
        await d.getByLabel('Chave de integração').fill('segredo-um');
        await d.getByRole('button', { name: 'Cadastrar' }).click();
        await d.getByText('O endereço não pode apontar').waitFor();
        await d.getByLabel('Endereço da API').fill('https://api.loja.exemplo');
        await d.getByRole('button', { name: 'Cadastrar' }).click();
        await p.getByRole('dialog', { name: 'Loja São João' }).waitFor();
        const nasceu = await s();
        igual([nasceu.natureza, nasceu.categoria, nasceu.unidade_cobranca, nasceu.base_url, nasceu.ativo], ['produto', 'saas', 'loja ativa', 'https://api.loja.exemplo', 1], 'gravado');
        certo(nasceu.token && !nasceu.token.includes('segredo'), 'a chave é guardada fechada');
        await d.getByRole('button', { name: 'Trocar ícone' }).waitFor();
        igual((await p.request.get(`${URL_}marcas/loja-sao-joao`)).status(), 200, 'ícone no ar');
        certo((await d.locator('img').first().getAttribute('src')).startsWith('marcas/loja-sao-joao?v='), 'a ficha mostra o ícone enviado');
        // Corrigir no lugar: só o que mudou.
        await d.getByLabel('Versão').fill('v1.0');
        await d.getByLabel('Versão').press('Enter');
        await ate(async () => (await s()).versao === 'v1.0', 'versão gravada');
        await d.getByRole('button', { name: 'Trocar', exact: true }).click();
        await d.getByLabel('Nova chave de integração').fill('segredo-dois');
        await d.getByRole('button', { name: 'Gravar', exact: true }).click();
        await ate(async () => (await s()).token !== nasceu.token, 'chave trocada');
        // O preço de uma revenda passa na frente do que vale para todas.
        await d.getByRole('button', { name: '+ Novo preço' }).click();
        await d.getByLabel('Nome deste preço').fill('Start');
        await d.getByLabel('Preço por mês, em reais').fill('99,90');
        await d.getByLabel('Vai até quantas unidades').fill('10');
        await d.getByRole('button', { name: 'Cadastrar preço' }).click();
        await d.getByText(/R\$\s99,90 por mês, até 10/).waitFor();
        await d.getByRole('button', { name: '+ Novo preço' }).click();
        await d.getByRole('button', { name: 'Por unidade' }).click();
        await d.getByLabel('Nome deste preço').fill('Especial');
        await d.getByLabel('Vale para').selectOption({ label: 'Revenda Sul' });
        await d.getByLabel('Preço por unidade, em reais').fill('7,5');
        await d.getByRole('button', { name: 'Cadastrar preço' }).click();
        await d.getByText('Só Revenda Sul').waitFor();
        const precos = await sql('SELECT nome,revenda_id,preco_base,unidades_inclusas,valor_excedente_unidade,limite_unidades FROM precos_atacado WHERE sistema_id=? ORDER BY ordem,id', [nasceu.id]);
        igual(precos.map((x) => Object.values(x)), [['Especial', 5, '0.00', 0, '7.50', null], ['Start', null, '99.90', 10, null, 10]], 'preços, na ordem em que valem');
        // Quem passa a usar aparece na conta, sem recarregar.
        await sql(`INSERT INTO clientes (id,nome,revenda_id,ativo) VALUES (70,'Loja Um',5,1); INSERT INTO cliente_sistema (cliente_id,sistema_id,ativo) VALUES (70,?,1)`, [nasceu.id]);
        await d.getByText('1 cliente · preço Especial').waitFor();
        // Módulo vendido sem valor preenchido (todos os do AlfaControl em produção) soma zero, e a tela abre.
        await sql(`INSERT INTO modulos (id,sistema_id,codigo,nome) VALUES (90,?,'extra','Extra'); INSERT INTO cliente_modulo (cliente_id,modulo_id,status) VALUES (70,90,'ativo')`, [nasceu.id]);
        igual((await p.request.get(`${URL_}api/produtos`)).status(), 200, 'módulo sem valor não derruba a tela');
        await p.foto('60-produto');
        await d.getByRole('button', { name: 'Remover Especial' }).click();
        igual(await um('SELECT COUNT(*) FROM precos_atacado WHERE sistema_id=?', [nasceu.id]), 2, 'o primeiro clique só pergunta');
        await d.getByRole('button', { name: 'Confirmar: remover Especial' }).click();
        await d.getByText('1 cliente · preço Start').waitFor();
        await d.getByText('removeu o preço Especial').waitFor();
        const html = await d.innerText();
        certo(!html.includes('segredo'), 'a chave não aparece no histórico');
        await d.getByRole('button', { name: 'Remover o enviado' }).click();
        await d.getByRole('button', { name: 'Enviar ícone' }).waitFor();
        igual((await p.request.get(`${URL_}marcas/loja-sao-joao`)).status(), 404, 'ícone fora do ar');
        await d.getByRole('button', { name: 'Mais ações' }).click();
        await d.getByRole('button', { name: 'Marcar como inativo' }).click();
        await d.getByText('Inativo', { exact: true }).waitFor();
        igual((await s()).ativo, 0, 'inativo');
        await p.keyboard.press('Escape');
        // Um interno que passa a ser vendido.
        await p.getByRole('navigation', { name: 'Produtos e sistemas internos' }).getByRole('button', { name: /^Sistemas internos/ }).click();
        await p.getByRole('button', { name: 'AlfaMatriz', exact: true }).last().click();
        await d.getByRole('button', { name: 'Mais ações' }).click();
        await d.getByRole('button', { name: 'Passar para produtos' }).click();
        await d.getByLabel('O que se conta para cobrar').fill('empresa');
        await d.getByRole('button', { name: 'Passar para produtos' }).last().click();
        await d.getByText('Preços de atacado').waitFor();
        igual(Object.values((await sql('SELECT natureza,categoria,unidade_cobranca FROM sistemas WHERE id=8'))[0]), ['produto', 'saas', 'empresa'], 'virou produto');
        await sql(`UPDATE sistemas SET natureza='interno',categoria=NULL,unidade_cobranca=NULL WHERE id=8; DELETE FROM precos_atacado; DELETE FROM cliente_sistema; DELETE FROM clientes; DELETE FROM revendas; DELETE FROM sistemas WHERE id=${nasceu.id}; DELETE FROM perfil_permissao WHERE permissao_id IN (20,21); DELETE FROM permissoes WHERE id IN (20,21)`);
    },
    async 'produtos: quem só lê e quem não vê'() {
        await sql(`INSERT INTO permissoes (id,recurso,descricao) VALUES (20,'sistemas','x'); INSERT INTO perfil_permissao (perfil_id,permissao_id,ler) VALUES (2,20,1); UPDATE sistemas SET capacidades='[]' WHERE id=7;
            INSERT INTO precos_atacado (id,sistema_id,nome,preco_base,ordem,vigencia_inicio) VALUES (90,7,'Start',99,1,'2026-01-01')`);
        const p = await como(2);
        await p.goto(`${URL_}produtos?ver=7`);
        const d = p.getByRole('dialog');
        await d.getByText('Preços de atacado').waitFor();
        igual([await p.getByRole('button', { name: '+ Novo' }).count(), await d.getByRole('button', { name: /Novo preço|Remover|Mais ações|Trocar|Colocar/ }).count(), await d.locator('input, select, textarea').count(), await d.getByText('Quem mexeu').count()], [0, 0, 0, 0], 'só leitura');
        const q = await (await p.request.get(`${URL_}api/quadro`)).json();
        const manda = async (metodo, onde, data) => (await p.request.fetch(`${URL_}api/produtos${onde}`, { method: metodo, headers: { 'X-CSRF-TOKEN': q.token }, data })).status();
        igual([await manda('POST', '', { nome: 'X' }), await manda('PUT', '/7', { nome: 'X' }), await manda('POST', '/7/precos', { nome: 'X' }), await manda('DELETE', '/7/precos/90'), await manda('PUT', '/7/icone', 'x'), await manda('DELETE', '/7/icone')], [403, 403, 403, 403, 403, 403], 'recusas');
        igual((await p.request.get(`${URL_}api/produtos/7/historico`)).status(), 403, 'histórico');
        const v = await como(4);
        igual([(await v.request.get(`${URL_}api/produtos`)).status(), (await v.request.get(`${URL_}api/produtos/porta`)).status()], [403, 403], 'quem não vê');
        await sql('DELETE FROM precos_atacado; DELETE FROM perfil_permissao WHERE permissao_id=20; DELETE FROM permissoes WHERE id=20');
    },
    async 'cobrança de revendas: dados, preço, quem paga e o boleto de ponta a ponta'() {
        await sql(`INSERT INTO permissoes (id,recurso,descricao) VALUES (21,'cobranca_revendas','x'); INSERT INTO perfil_permissao (perfil_id,permissao_id,ler,incluir,editar) VALUES (1,21,1,1,1),(2,21,1,0,0); ${cenarioDasReceitas}; DELETE FROM cobrancas;
            INSERT INTO cobrancas (id,descricao,valor,data_vencimento,status,tipo,competencia,revenda_id,mp_payment_id,mp_status,mp_status_detail) VALUES
              (40,'Licenciamento novo',179.80,DATE(${AGORA})+INTERVAL 10 DAY,'pendente','locacao_sistema','2026-11',6,NULL,NULL,NULL),
              (41,'Licenciamento velho',89.90,DATE(${AGORA})-INTERVAL 20 DAY,'pendente','locacao_sistema','2026-10',6,'700','cancelled','expired')`);
        const p = await como(1);
        // Quem consulta endereço é a internet: aqui, de mentira.
        await p.route('**/viacep.com.br/**', (r) => r.fulfill({ headers: { 'access-control-allow-origin': '*' }, json: { logradouro: 'Rua do CEP', bairro: 'Centro', localidade: 'Palmas', uf: 'TO' } }));
        await p.route('**/brasilapi.com.br/**', (r) => r.fulfill({ headers: { 'access-control-allow-origin': '*' }, json: {} }));
        await p.getByRole('link', { name: 'Cobrança de revendas' }).first().click();
        const da = (id) => p.locator(`[data-cobranca="${id}"]`);
        const revenda = async () => (await sql('SELECT * FROM revendas WHERE id=6'))[0];
        await p.locator('[data-falta]').getByText('o CNPJ, o e-mail, o CEP, a rua, a cidade, a UF e a conta do Caixa').waitFor();
        await da(40).getByText('Falta nos dados do boleto').waitFor();
        igual(await p.getByRole('button', { name: /^Emitir/ }).count(), 0, 'sem os dados não emite');
        const campo = async (nome, v) => { const c = p.getByLabel(nome, { exact: true }); await c.fill(v); await c.press('Enter'); };
        await campo('CNPJ', '12.abc.345/01de-35');
        await chega('CNPJ com letras', async () => (await revenda()).cnpj, '12ABC34501DE35');
        await p.locator('[data-falta]').getByText('o CNPJ').waitFor({ state: 'detached' });
        await campo('CNPJ', '11222333000181');
        await chega('CNPJ', async () => (await revenda()).cnpj, '11.222.333/0001-81');
        // Com a rede lenta, o que se digita logo depois da recusa não pode sumir.
        const lenta = async (r) => { await new Promise((f) => setTimeout(f, 700)); await r.continue().catch(() => {}); };
        await p.route('**/api/cobranca-revendas', lenta);
        await campo('E-mail de quem paga', 'sem-arroba');
        await p.getByText('Este e-mail não parece válido.').waitFor();
        igual((await revenda()).email_financeiro, null, 'e-mail torto não grava');
        await p.getByLabel('E-mail de quem paga', { exact: true }).fill('fin@exemplo.com');
        await p.waitForTimeout(1000);
        await p.getByLabel('E-mail de quem paga', { exact: true }).press('Enter');
        await chega('e-mail', async () => (await revenda()).email_financeiro, 'fin@exemplo.com');
        await p.unroute('**/api/cobranca-revendas', lenta);
        await campo('CEP', '77001000');
        await chega('o CEP traz a rua', async () => { const r = await revenda(); return [r.cep, r.logradouro, r.bairro, r.cidade, r.uf]; }, ['77001-000', 'Rua do CEP', 'Centro', 'Palmas', 'TO']);
        await p.getByLabel('Conta em que o dinheiro entra').selectOption({ label: 'Banco' });
        await p.locator('[data-falta]').waitFor({ state: 'detached' });

        // Preço e quem entra na conta mudam o próximo boleto na hora.
        const proximo = async () => (await p.locator('[data-proximo]').innerText()).replace(/\s/g, ' ');
        igual(await proximo(), 'R$ 89,90', 'antes');
        const preco = p.getByLabel('Preço por cliente de AlfaGym');
        await preco.fill('100'); await preco.press('Enter');
        await chega('preço novo', proximo, 'R$ 100');
        await preco.fill('cem'); await preco.press('Enter');
        await chega('o que não é preço volta', () => preco.inputValue(), '100,00');
        await p.getByLabel('Cobrar Loja Cortesia').check();
        await chega('mais um', proximo, 'R$ 200');
        await p.getByLabel('Cobrar Loja Três').uncheck();
        await chega('menos um', proximo, 'R$ 100');
        igual([await um('SELECT valor_excedente_unidade FROM precos_atacado WHERE revenda_id=6'), (await sql('SELECT faturavel FROM cliente_sistema WHERE cliente_id IN (72,73) ORDER BY cliente_id')).map((l) => l.faturavel)], ['100.00', [0, 1]], 'gravado');

        // Emitir o que ainda não tem, e outro no lugar do que venceu.
        const pago = (id) => sql('SELECT status,mp_status,mp_payment_id,CAST(data_vencimento AS CHAR) AS vence FROM cobrancas WHERE id=?', [id]).then((l) => l[0]);
        await da(40).getByRole('button', { name: 'Emitir boleto' }).click();
        let d = p.getByRole('dialog', { name: 'Emitir boleto' });
        igual(await d.getByLabel('Novo vencimento').count(), 0, 'com o vencimento que já tem');
        await d.getByRole('button', { name: 'Emitir boleto' }).click();
        await p.getByText('Boleto de R$ 179,80 emitido').waitFor();
        await da(40).getByText('Boleto a pagar').waitFor();
        await da(40).getByRole('button', { name: 'Copiar número' }).click();
        certo((await p.evaluate(() => navigator.clipboard.readText())).startsWith('23790.'), 'copiou');
        await p.foto('70-cobranca-com-boleto');
        noMercadoPago[700] = { id: 700, status: 'cancelled', status_detail: 'expired' };
        await da(41).getByRole('button', { name: 'Emitir outro boleto' }).click();
        d = p.getByRole('dialog', { name: 'Emitir outro boleto' });
        const dia = await d.getByLabel('Novo vencimento').inputValue();
        await d.getByRole('button', { name: 'Emitir boleto' }).click();
        await da(41).getByText('Boleto a pagar').waitFor();
        const [novo, velho] = [await pago(40), await pago(41)];
        igual([velho.vence, velho.mp_status, novo.mp_payment_id !== velho.mp_payment_id && velho.mp_payment_id !== '700'], [dia, 'pending', true], 'o outro boleto');
        igual(pedidosAoMercadoPago.map(([m, u, k]) => [m, u, k]), [['POST', '/v1/payments', 'matriz-cobranca-40'], ['GET', '/v1/payments/700', undefined], ['POST', '/v1/payments', 'matriz-cobranca-41-depois-de-700']], 'o que foi pedido');
        igual([pedidosAoMercadoPago[0][3].transaction_amount, pedidosAoMercadoPago[0][3].payer.email], [179.8, 'fin@exemplo.com'], 'o pedido');

        // Ainda não pago; depois pago: a baixa entra uma vez, e a tela muda sem recarregar.
        await da(40).getByRole('button', { name: 'Conferir' }).click();
        await p.getByText('Ainda não foi pago.').waitFor();
        noMercadoPago[novo.mp_payment_id] = { status: 'approved', transaction_amount: 179.8 };
        await da(40).getByRole('button', { name: 'Conferir' }).click();
        await p.getByText('A baixa foi feita no Caixa.').waitFor();
        await da(40).getByText('Paga', { exact: true }).waitFor();
        igual([(await pago(40)).status, await um('SELECT CAST(saldo AS CHAR) FROM contas_financeiras WHERE id=1'), await um("SELECT COUNT(*) FROM movimentacoes_financeiras WHERE descricao<>'Antes'")], ['pago', '279.80', 1], 'a baixa');
        // O que a rotina do PHP muda aparece aqui.
        await sql("UPDATE cobrancas SET mp_status='rejected', mp_status_detail='rejected_by_bank' WHERE id=41");
        await da(41).getByText('o banco não aceitou').waitFor();
        // Antes de emitir outro, descobre que o recusado foi pago: nada sai em dobro, e o motivo aparece na janela.
        noMercadoPago[velho.mp_payment_id] = { status: 'approved', transaction_amount: 89.9 };
        const antes = pedidosAoMercadoPago.length;
        await da(41).getByRole('button', { name: 'Emitir outro boleto' }).click();
        await d.getByRole('button', { name: 'Emitir boleto' }).click();
        await d.getByRole('alert').getByText('Não emiti outro: o boleto antigo está pago').waitFor();
        igual([pedidosAoMercadoPago.slice(antes).map((x) => x[0]), (await pago(41)).status], [['GET'], 'pago'], 'não saiu outro');
        await p.foto('71-cobranca-antigo-pago');
        await d.getByRole('button', { name: 'Cancelar' }).click();

        // Parar e voltar a cobrar por cliente.
        await p.getByRole('button', { name: 'Parar de cobrar esta revenda por cliente' }).click();
        await p.getByRole('button', { name: 'Parar de cobrar por cliente' }).click();
        await p.getByText('não paga por cliente').waitFor();
        igual((await revenda()).cobranca_por_cliente, 0, 'parou');
        await p.getByRole('button', { name: 'Cobrar por cliente' }).click();
        await p.getByRole('button', { name: 'Confirmar' }).click();
        await chega('voltou', async () => (await revenda()).cobranca_por_cliente, 1);

        // Quem só lê, e quem não vê.
        const l = await como(2);
        await l.goto(`${URL_}cobranca-revendas?revenda=6`);
        await l.locator('[data-cobranca="41"]').waitFor();
        igual([await l.locator('main input').count(), await l.getByRole('button', { name: /Emitir|Conferir|Preencher|por cliente/ }).count()], [0, 0], 'só leitura');
        const q = await (await l.request.get(`${URL_}api/quadro`)).json();
        const manda = async (m, o, data = {}) => (await l.request.fetch(`${URL_}api/cobranca-revendas/${o}`, { method: m, headers: { 'X-CSRF-TOKEN': q.token }, data })).status();
        igual([await manda('PUT', '6', { dia: 3 }), await manda('PUT', '6/precos/7', { valor: 1 }), await manda('PUT', '6/clientes/72', { sistema: 7, cobra: true }), await manda('POST', 'boletos/41/emitir'), await manda('POST', 'boletos/41/conferir')], [403, 403, 403, 403, 403], 'recusas');
        const v = await como(4);
        igual([(await v.request.get(`${URL_}api/cobranca-revendas`)).status(), (await v.request.get(`${URL_}api/cobranca-revendas/porta`)).status()], [403, 403], 'quem não vê');
        await sql(`${semReceitas}; DELETE FROM notificacoes WHERE tipo='cobranca_revendas'; DELETE FROM perfil_permissao WHERE permissao_id=21; DELETE FROM permissoes WHERE id=21`);
    },
    async 'faturamento: gerar uma, valor que muda, já cobrada e o que mudou depois'() {
        await sql(`INSERT INTO permissoes (id,recurso,descricao) VALUES (20,'faturamento','x'),(21,'cobranca_revendas','x'); INSERT INTO perfil_permissao (perfil_id,permissao_id,ler,incluir,imprimir) VALUES (1,20,1,1,1),(1,21,1,0,0); ${cenarioDoFaturamento}`);
        const p = await como(1);
        await p.getByRole('link', { name: 'Faturamento' }).first().click();
        const sul = p.getByRole('region', { name: 'Revenda Sul' });
        const norte = p.getByRole('region', { name: 'Revenda Norte' });
        const total = async (r) => (await r.locator('[data-total]').innerText()).replace(/\s/g, ' ');
        await sul.waitFor();
        igual([await total(sul), await total(norte)], ['R$ 99,90', 'R$ 89,90'], 'a conta de cada uma');
        // Módulo sem valor não enche a conta; o que tem valor aparece.
        await sql(`INSERT INTO modulos (id,sistema_id,codigo,nome) VALUES (91,7,'gratis','Módulo sem valor'),(92,7,'pago','Módulo pago'); INSERT INTO cliente_modulo (cliente_id,modulo_id,status,valor_mensal) VALUES (70,91,'ativo',NULL),(70,92,'ativo',10)`);
        await sul.getByText('Módulo pago').waitFor();
        igual([await sul.getByText('Módulo sem valor').count(), await total(sul)], [0, 'R$ 109,90'], 'módulos');
        await sql('DELETE FROM cliente_modulo WHERE modulo_id IN (91,92); DELETE FROM modulos WHERE id IN (91,92)');
        await sul.getByText('Módulo pago').waitFor({ state: 'detached' });
        await norte.getByText('1 fica de fora').waitFor();
        await norte.getByRole('button', { name: 'Escolher quem é cobrado' }).click();
        await p.waitForURL('**/cobranca-revendas?revenda=6');
        await p.getByRole('region', { name: 'Clientes e preços' }).getByText('Loja Cortesia').waitFor();
        igual(await p.getByRole('checkbox').count(), 0, 'quem só lê não escolhe');
        await p.goBack();
        await sul.waitFor();
        const baixada = await p.request.get(`${URL_}api/faturamento/planilha`);
        certo((await baixada.text()).includes('Revenda Norte;AlfaGym;1;'), 'planilha');
        // Só a Norte. No meio da conferência entra mais um cliente nela: a tela mostra o valor novo e pede para conferir.
        await p.getByRole('checkbox', { name: 'Gerar a cobrança de Revenda Sul' }).uncheck();
        await p.route('**/api/faturamento', async (r) => {
            if (r.request().method() === 'POST') await sql('UPDATE cliente_sistema SET faturavel=1 WHERE cliente_id=73');
            await r.continue();
        });
        await p.getByRole('button', { name: 'Gerar 1 cobrança' }).click();
        const d = p.getByRole('dialog');
        await d.getByText('sai sozinho depois, às 8h').waitFor();
        await d.getByRole('button', { name: 'Gerar 1 cobrança' }).click();
        await d.getByRole('alert').getByText('mudou de R$ 89,90 para R$ 179,80').waitFor();
        igual(await um('SELECT COUNT(*) FROM cobrancas'), 0, 'recusada não grava nada');
        await d.locator('li').getByText('179,80').first().waitFor();
        await p.foto('61-faturamento-mudou');
        await d.getByRole('button', { name: 'Gerar 1 cobrança' }).click();
        await d.waitFor({ state: 'detached' });
        await norte.getByText('Cobrada', { exact: true }).waitFor();
        const c = (await sql('SELECT * FROM cobrancas'))[0];
        igual([c.revenda_id, c.valor, c.status, c.tipo, c.data_vencimento.slice(8)], [6, '179.80', 'pendente', 'locacao_sistema', '11'], 'gravada');
        igual(JSON.parse(c.detalhamento)[0].clientes, ['Loja Cortesia', 'Loja Três'], 'os clientes ficam escritos nela');
        igual(await um('SELECT cobranca_id FROM faturamento_snapshot'), c.id, 'fechamento ligado à cobrança');
        igual(await um("SELECT CONCAT(recurso,' ',acao) FROM auditorias WHERE recurso='faturamento'"), 'faturamento gerou', 'histórico');
        await norte.getByRole('button', { name: 'Abrir a cobrança' }).click();
        await p.locator('[data-corpo-da-receita]').getByText('De que é feito o valor').waitFor();
        igual(new URL(p.url()).search.includes(`ver=${c.id}`), true, 'abrir a cobrança');
        await p.goBack();
        await norte.waitFor();
        // Pedir de novo é recusado, mesmo por fora da tela.
        const q = await (await p.request.get(`${URL_}api/quadro`)).json();
        const manda = (revendas, competencia = c.competencia) => p.request.post(`${URL_}api/faturamento`, { headers: { 'X-CSRF-TOKEN': q.token }, data: { competencia, revendas } });
        const repetida = await manda([{ id: 5, total: 9990 }, { id: 6, total: 17980 }]);
        certo(!repetida.ok() && (await repetida.json()).erro.includes('Revenda Norte já foi cobrada'), 'já cobrada');
        igual(await um('SELECT COUNT(*) FROM cobrancas'), 1, 'e a outra do mesmo pedido não sai pela metade');
        for (const [r, m] of [[[], undefined], [[{ id: 999, total: 1 }], undefined], [[{ id: 5, total: 9990 }], '2026-13']]) certo(!(await manda(r, m)).ok(), `recusa ${JSON.stringify(r)} ${m}`);
        // Dois cliques ao mesmo tempo, em duas janelas: só uma cobrança.
        const juntos = await Promise.all([1, 2, 3].map(() => manda([{ id: 5, total: 9990 }], '2027-01')));
        igual([juntos.filter((r) => r.ok()).length, await um("SELECT COUNT(*) FROM cobrancas WHERE competencia='2027-01'")], [1, 1], 'pedidos juntos');
        // Entrou cliente depois da cobrança: a tela conta sozinha.
        await sql(`INSERT INTO clientes (id,nome,revenda_id,ativo) VALUES (74,'Loja Nova',6,1); INSERT INTO cliente_sistema (cliente_id,sistema_id,ativo,faturavel) VALUES (74,7,1,1)`);
        await norte.getByText('AlfaGym foi de 2 para 3 clientes').waitFor();
        await p.foto('62-faturamento-cobrada');
        await sql("UPDATE cobrancas SET status='pago', data_pagamento=data_vencimento WHERE id=?", [c.id]);
        await norte.getByText('Paga', { exact: true }).waitFor();
        await sql("UPDATE cobrancas SET status='cancelado' WHERE id=?", [c.id]);
        await norte.getByText('Cancelada não gera outra neste mês').waitFor();
        await sql('DELETE FROM cobrancas WHERE id=?', [c.id]);
        await norte.getByText('a cobrança foi apagada depois').waitFor();
        igual(await p.getByRole('checkbox', { name: 'Gerar a cobrança de Revenda Norte' }).count(), 0, 'e não gera outra');
        certo(!(await manda([{ id: 6, total: 26970 }])).ok(), 'nem por fora da tela');
        await p.foto('63-faturamento-apagada');
        await sql(semFaturamento);
    },
    async 'projetos: ao vivo, concluir conta no ritmo, a agenda e as reuniões de cada um'() {
        await sql('DELETE FROM secretario_reunioes; DELETE FROM secretario_reuniao_participantes; DELETE FROM compromissos; DELETE FROM atualizacoes');
        await sql("UPDATE tarefas SET deleted_at=NOW() WHERE deleted_at IS NULL");
        const [a, b] = [await nasceu('Relatório do mês', { status: 'em_producao', tipo: 'operacional', responsavel_id: 1 }), await nasceu('Fila', { status: 'backlog' })];
        const p = await como(1);
        await p.getByRole('link', { name: 'Projetos' }).first().click();
        await p.waitForFunction(() => location.pathname.endsWith('/projetos'));
        const gym = p.locator('tr[data-projeto="7"]');
        const casas = () => gym.locator('td.casa').evaluateAll((l) => l.map((e) => Number(e.textContent.trim())));
        await chega('as etapas', casas, [1, 0, 0, 0, 1]);
        igual(await p.locator('tr[data-projeto]').count(), 2, 'os dois sistemas');
        await gym.getByText('Ana', { exact: true }).waitFor();
        // Outra pessoa trava uma: aparece sozinho, sem recarregar.
        await sql(`UPDATE tarefas SET bloqueado_em=${AGORA}, bloqueio_motivo='Sem acesso', updated_at=${AGORA} WHERE id=?`, [b]);
        await gym.getByText('1 travada').waitFor();
        // Concluir tira da esteira e entra no ritmo da semana.
        const feitas = () => gym.locator('[data-ritmo]').count();
        const antes = await um("SELECT COUNT(*) FROM tarefas WHERE status='concluida' AND deleted_at IS NULL");
        igual([antes, await feitas()], [0, 0], 'nada concluído ainda');
        await sql(`UPDATE tarefas SET status='concluida', updated_at=${AGORA} WHERE id=?; UPDATE tarefa_eventos SET saiu_em=${AGORA} WHERE tarefa_id=? AND saiu_em IS NULL; INSERT INTO tarefa_eventos (tarefa_id,user_id,para_status,entrou_em) VALUES (?,1,'concluida',${AGORA})`, [a, a, a]);
        await chega('saiu da esteira', casas, [1, 0, 0, 0, 0]);
        await gym.locator('[data-ritmo]').waitFor();
        igual(await gym.locator('td:nth-child(8) strong').innerText(), '1', 'concluída conta em 7 dias');
        await p.getByText('Sem nada em andamento').waitFor();
        // O painel: a agenda, a reunião e a concluída.
        await sql(`INSERT INTO compromissos (id,titulo,categoria,data,hora,data_fim,hora_fim,criado_por_id,sistema_id) VALUES (900,'Mostrar o relatório','cliente',CURDATE()+INTERVAL 3 DAY,'10:00',CURDATE()+INTERVAL 3 DAY,'11:00',1,7);
            INSERT INTO secretario_reunioes (id,user_id,titulo,resumo,origem,mime,tamanho,sha256,sistema_id,created_at) VALUES (5,3,'Conversa com o cliente','O combinado.','web','a',1,'a',7,${AGORA}); INSERT INTO secretario_reuniao_participantes (reuniao_id,user_id) VALUES (5,1)`);
        await gym.click();
        await p.painel.getByText('Mostrar o relatório').waitFor();
        await p.painel.locator('[data-na-lista]').getByText('Travada', { exact: true }).waitFor();
        await p.painel.getByText('Relatório do mês').waitFor();
        igual(await p.painel.getByRole('link', { name: /Conversa com o cliente/ }).getAttribute('href'), `http://127.0.0.1:${8190 + parte}/reunioes-compartilhadas/5`, 'reunião compartilhada');
        await p.foto('64-projeto');
        // Quem não participou não vê a reunião; quem não vê a Agenda não vê o compromisso.
        await sql('DELETE FROM perfil_permissao WHERE perfil_id=2 AND permissao_id=3');
        const v = await como(2);
        await v.goto(`${URL_}projetos?ver=7`);
        await v.painel.getByText('Relatório do mês').waitFor();
        igual([await v.painel.getByText('Mostrar o relatório').count(), await v.painel.getByText('Conversa com o cliente').count()], [0, 0], 'só o que é de cada um');
        const h = await (await v.request.get(`${URL_}api/projetos/7`)).json();
        igual([h.compromissos.length, h.reunioes.length], [0, 0], 'nem pela porta');
        await sql('INSERT INTO perfil_permissao (perfil_id,permissao_id,ler,incluir,editar) VALUES (2,3,1,1,1)');
        // Sem ver as tarefas, não há projetos.
        await sql('UPDATE perfil_permissao SET ler=0 WHERE perfil_id=2 AND permissao_id=1');
        const status = [];
        for (const c of ['api/projetos', 'api/projetos/porta', 'api/projetos/7']) status.push((await v.request.get(`${URL_}${c}`)).status());
        igual(status, [403, 403, 403], 'quem não vê as tarefas');
        await sql('UPDATE perfil_permissao SET ler=1 WHERE perfil_id=2 AND permissao_id=1; DELETE FROM compromissos; DELETE FROM secretario_reunioes; DELETE FROM secretario_reuniao_participantes');
    },
    async 'receitas: lançar, receber, desfazer, várias juntas, anexo e quem mexeu'() {
        await sql(`${cenarioDasReceitas}; UPDATE perfil_permissao SET incluir=1, editar=1, excluir=1, imprimir=1 WHERE perfil_id=1 AND permissao_id=9; INSERT INTO permissoes (id,recurso,descricao) VALUES (22,'auditoria','x'); INSERT INTO perfil_permissao (perfil_id,permissao_id,ler) VALUES (1,22,1)`);
        const p = await como(1);
        await p.getByRole('navigation', { name: 'Menu principal' }).getByRole('link', { name: 'Receitas' }).click();
        const linha = (id) => p.locator(`tr[data-receita="${id}"]`);
        const painel = p.locator('[data-corpo-da-receita]');
        const saldo = (c) => um('SELECT saldo FROM contas_financeiras WHERE id=?', [c]);
        const situacao = (id) => um('SELECT status FROM cobrancas WHERE id=?', [id]);
        await linha(1).waitFor();
        await p.foto('80-receitas');
        // Lançar: com o cliente vem a revenda dele.
        await p.getByRole('button', { name: 'Nova receita' }).click();
        const nova = p.getByRole('dialog', { name: 'Nova receita' });
        await nova.getByLabel('Do que é').fill('Implantação');
        await nova.getByLabel('Valor, em reais').fill('1.250,50');
        await nova.getByLabel('Vence em').fill('2027-01-15');
        await nova.getByLabel('Cliente').selectOption({ label: 'Loja Um' });
        igual(await nova.getByLabel('Revenda').inputValue(), '5', 'a revenda do cliente');
        await nova.getByRole('button', { name: 'Lançar receita' }).click();
        await painel.getByText('Implantação').first().waitFor();
        const id = await um('SELECT MAX(id) FROM cobrancas');
        const c = (await sql('SELECT * FROM cobrancas WHERE id=?', [id]))[0];
        igual([c.valor, c.status, c.tipo, c.revenda_id, c.cliente_id, c.conta_financeira_id], ['1250.50', 'pendente', 'avulsa', 5, 70, null], 'gravada');
        // Mudar no lugar.
        await painel.getByRole('textbox', { name: 'Valor', exact: true }).fill('300');
        await p.keyboard.press('Enter');
        await chega('valor novo', () => um('SELECT valor FROM cobrancas WHERE id=?', [id]), '300.00');
        // O anexo: só PDF.
        const arquivo = painel.locator('input[type=file]').first();
        await arquivo.setInputFiles({ name: 'x.png', mimeType: 'image/png', buffer: png });
        await painel.getByRole('alert').getByText('não é PDF').waitFor();
        await arquivo.setInputFiles({ name: 'nota de janeiro.pdf', mimeType: 'application/pdf', buffer: PDF });
        const link = painel.getByRole('link', { name: /nota.de.janeiro\.pdf/ });
        await link.waitFor();
        const baixado = await p.request.get(new URL(await link.getAttribute('href'), URL_).href);
        igual([baixado.status(), baixado.headers()['cache-control'], (await baixado.body()).equals(PDF)], [200, 'no-store', true], 'baixar o anexo');
        // E pela porta, sem passar pela tela: PNG, e PNG que se diz PDF.
        const chaveiro = (await (await p.request.get(`${URL_}api/quadro`)).json()).token;
        for (const [name, mimeType] of [['x.png', 'image/png'], ['x.pdf', 'application/pdf']]) {
            const r = await p.request.post(`${URL_}api/receitas/${id}/anexos`, { headers: { 'X-CSRF-TOKEN': chaveiro }, multipart: { dados: JSON.stringify({ tipo: 'nf' }), anexos: { name, mimeType, buffer: png } } });
            igual(r.status(), 422, `${name} pela porta`);
        }
        igual(await um('SELECT COUNT(*) FROM cobranca_anexos'), 1, 'só o PDF ficou');
        // Boleto que ainda pode ser pago: nem cancelar, nem remover.
        await sql("UPDATE cobrancas SET mp_payment_id='9', mp_status='pending' WHERE id=?", [id]);
        await painel.getByText('Boleto a pagar').waitFor();
        await p.getByRole('button', { name: 'Mais ações' }).click();
        await p.getByRole('button', { name: 'Lançar outra igual' }).waitFor();
        igual(await p.getByRole('button', { name: /Cancelar receita|Remover receita/ }).count(), 0, 'boleto vivo prende a receita');
        await p.keyboard.press('Escape');
        await sql('UPDATE cobrancas SET mp_payment_id=NULL, mp_status=NULL WHERE id=?', [id]);
        await painel.getByText('Boleto a pagar').waitFor({ state: 'detached' });
        // Receber menos do que o valor, com a conta escolhida na hora.
        await painel.getByRole('button', { name: 'Dar baixa' }).click();
        const baixa = p.getByRole('dialog', { name: 'Dar baixa' });
        await baixa.getByLabel('Quanto entrou, em reais').fill('280');
        await baixa.getByLabel('Em que conta').selectOption({ label: 'Banco' });
        await baixa.getByRole('button', { name: 'Confirmar recebimento' }).click();
        await painel.getByText('Recebida', { exact: true }).first().waitFor();
        igual([await situacao(id), await saldo(1)], ['pago', '380.00'], 'recebida, e o saldo');
        await painel.getByText(/baixou o arquivo/).waitFor();
        await p.foto('81-receita-recebida');
        const q = await (await p.request.get(`${URL_}api/quadro`)).json();
        const manda = (metodo, onde, data) => p.request.fetch(`${URL_}api/receitas/${onde}`, { method: metodo, headers: { 'X-CSRF-TOKEN': q.token }, data });
        for (const [m, o, d] of [['PUT', id, { valor: 1 }], ['DELETE', id], ['POST', `${id}/baixar`, {}], ['POST', `${id}/cancelar`]]) certo(!(await manda(m, o, d)).ok(), `recebida recusa ${m} ${o}`);
        await painel.getByRole('button', { name: 'Desfazer recebimento' }).click();
        await painel.getByRole('button', { name: 'Confirmar' }).click();
        await painel.getByRole('button', { name: 'Dar baixa' }).waitFor();
        igual([await situacao(id), await saldo(1), await um('SELECT COUNT(*) FROM movimentacoes_financeiras')], ['pendente', '100.00', 1], 'a entrada saiu do Caixa');
        // Cancelar, reabrir e remover.
        await p.getByRole('button', { name: 'Mais ações' }).click();
        await p.getByRole('button', { name: 'Cancelar receita' }).click();
        await painel.getByText('Cancelada', { exact: true }).first().waitFor();
        await painel.getByRole('button', { name: 'Reabrir' }).click();
        await painel.getByText('Em aberto', { exact: true }).first().waitFor();
        await p.getByRole('button', { name: 'Mais ações' }).click();
        await p.getByRole('button', { name: 'Remover receita' }).click();
        await p.getByRole('button', { name: 'Confirmar' }).click();
        await painel.waitFor({ state: 'detached' });
        igual([await um('SELECT COUNT(*) FROM cobrancas WHERE id=?', [id]), await um('SELECT COUNT(*) FROM cobranca_anexos')], [0, 0], 'removida com o anexo');
        // Duas juntas. No meio, outra pessoa cancela uma: não entra nenhuma, e a janela diz por quê.
        await linha(1).getByRole('checkbox').check();
        await linha(2).getByRole('checkbox').check();
        await p.getByRole('region', { name: 'Receitas escolhidas' }).getByRole('button', { name: 'Dar baixa' }).click();
        const varias = p.getByRole('dialog', { name: 'Dar baixa em 2 receitas' });
        await sql("UPDATE cobrancas SET status='cancelado' WHERE id=2");
        await varias.getByLabel('Conta da que está sem').selectOption({ label: 'Gaveta' });
        await varias.getByRole('button', { name: 'Confirmar recebimento' }).click();
        await varias.getByRole('alert').getByText('não está mais em aberto').waitFor();
        igual([await situacao(1), await saldo(1), await saldo(2)], ['pendente', '100.00', '0.00'], 'nada pela metade');
        await p.foto('82-receitas-recusa');
        await sql("UPDATE cobrancas SET status='pendente' WHERE id=2");
        await varias.getByRole('button', { name: 'Confirmar recebimento' }).click();
        await varias.waitFor({ state: 'detached' });
        igual([await situacao(1), await situacao(2), await saldo(1), await saldo(2)], ['pago', 'pago', '150.00', '20.00'], 'as duas, cada uma na sua conta');
        await p.locator('tr[data-grupo=recebidas]').waitFor();
        // O que muda por fora chega sozinho.
        await sql("INSERT INTO cobrancas (id,descricao,valor,data_vencimento,status,tipo) VALUES (90,'Chegou agora',7,'2026-01-01','pendente','avulsa')");
        await linha(90).waitFor();
        await sql(semReceitas);
    },
    async 'receitas: quem só lê, quem não vê, e os caminhos de Faturamento e Clientes'() {
        await sql(`${cenarioDasReceitas}; INSERT INTO cobranca_anexos (id,cobranca_id,tipo,nome_original,nome_arquivo,caminho,tamanho) VALUES (5,1,'nf','a.pdf','a.pdf','anexos/cobrancas/a.pdf',9); INSERT INTO perfil_permissao (perfil_id,permissao_id,ler) VALUES (2,9,1); INSERT INTO permissoes (id,recurso,descricao) VALUES (23,'clientes','x'); INSERT INTO perfil_permissao (perfil_id,permissao_id,ler) VALUES (1,23,1)`);
        const p = await como(2);
        await p.goto(`${URL_}receitas?ver=1`);
        const painel = p.locator('[data-corpo-da-receita]');
        await painel.getByText('a.pdf').waitFor();
        await p.locator('tr[data-receita="1"]').waitFor();
        igual([await p.getByRole('checkbox').count(), await p.getByRole('button', { name: /Dar baixa|Nova receita|Mais ações/ }).count(), await painel.getByRole('link').count(), await painel.locator('input').count(), await painel.getByText('Quem mexeu').count()], [0, 0, 0, 0, 0], 'quem só lê');
        await p.foto('83-receita-so-ler');
        const tentar = async (q) => {
            const token = (await (await q.request.get(`${URL_}api/quadro`)).json()).token;
            const r = [];
            for (const [m, o, data] of [['POST', '', { descricao: 'x', tipo: 'avulsa', valor: 1, vencimento: '2027-01-01' }], ['PUT', '/1', { valor: 1 }], ['DELETE', '/1'], ['POST', '/1/baixar', {}], ['POST', '/baixar', { ids: [1] }], ['POST', '/1/desfazer'], ['POST', '/1/cancelar'], ['POST', '/1/reabrir'], ['DELETE', '/anexos/5'], ['GET', '/anexos/5'], ['GET', '/listas']])
                r.push((await q.request.fetch(`${URL_}api/receitas${o}`, { method: m, headers: { 'X-CSRF-TOKEN': token }, data })).status());
            return r;
        };
        igual(await tentar(p), Array(11).fill(403), 'e a porta também recusa');
        const v = await como(4);
        igual([(await v.request.get(`${URL_}api/receitas`)).status(), (await v.request.get(`${URL_}api/receitas/1`)).status(), (await v.request.get(`${URL_}api/receitas/porta`)).status()], [403, 403, 403], 'quem não vê');
        igual(await tentar(v), Array(11).fill(403), 'nem mexe');
        igual(await v.getByRole('link', { name: 'Receitas' }).count(), 0, 'nem no menu');
        // Da ficha do cliente, a tela abre com todas as dele, de qualquer mês.
        const a = await como(1);
        await a.goto(`${URL_}receitas?cliente=70`);
        await a.locator('tr[data-receita="1"]').waitFor();
        igual([await a.locator('tr[data-receita]').count(), await a.getByRole('combobox', { name: 'Mês das receitas' }).inputValue()], [2, 'todos'], 'as do cliente');
        await a.getByRole('button', { name: 'Loja Um' }).and(a.getByTitle('Tirar o filtro de cliente')).click();
        await a.locator('tr[data-receita="2"]').waitFor();
        // No celular, tudo cabe e a barra não fica embaixo do "Conversas".
        await sql('UPDATE perfil_permissao SET editar=1 WHERE perfil_id=1 AND permissao_id=9');
        const m = await como(1, { viewport: CELULAR });
        await m.goto(`${URL_}receitas`);
        await m.locator('li[data-receita="1"]').getByRole('checkbox').check();
        const caixa = (l) => l.boundingBox();
        const [barra, conversas] = [await caixa(m.getByRole('region', { name: 'Receitas escolhidas' })), await caixa(m.getByRole('button', { name: /conversas/i }).last())];
        certo(barra.y + barra.height <= conversas.y && barra.y > 0, `a barra (${JSON.stringify(barra)}) e o Conversas (${JSON.stringify(conversas)})`);
        await m.foto('84-receitas-celular');
        await sql(semReceitas);
    },
    async 'despesas: lançar, pagar, desfazer, várias juntas, anexo e quem mexeu'() {
        await sql(`${cenarioDasDespesas}; INSERT INTO perfil_permissao (perfil_id,permissao_id,ler,incluir,editar,excluir,imprimir) VALUES (1,24,1,1,1,1,1); INSERT INTO permissoes (id,recurso,descricao) VALUES (22,'auditoria','x'); INSERT INTO perfil_permissao (perfil_id,permissao_id,ler) VALUES (1,22,1)`);
        const p = await como(1);
        await p.getByRole('navigation', { name: 'Menu principal' }).getByRole('link', { name: 'Despesas' }).click();
        const linha = (id) => p.locator(`tr[data-despesa="${id}"]`);
        const painel = p.locator('[data-corpo-da-despesa]');
        const saldo = (c) => um('SELECT saldo FROM contas_financeiras WHERE id=?', [c]);
        const situacao = (id) => um('SELECT status FROM contas_pagar WHERE id=?', [id]);
        await linha(1).waitFor();
        await p.foto('90-despesas');
        await p.getByRole('button', { name: 'Nova despesa' }).click();
        const nova = p.getByRole('dialog', { name: 'Nova despesa' });
        await nova.getByLabel('Do que é').fill('Conserto do ar');
        await nova.getByLabel('Valor, em reais').fill('1.250,50');
        await nova.getByLabel('Vence em').fill('2027-01-15');
        await nova.getByLabel('Fornecedor').selectOption({ label: 'Rede' });
        await nova.getByLabel('Categoria').selectOption({ label: 'Luz' });
        await nova.getByRole('button', { name: 'Lançar despesa' }).click();
        await painel.getByText('Conserto do ar').first().waitFor();
        const id = await um('SELECT MAX(id) FROM contas_pagar');
        const c = (await sql('SELECT * FROM contas_pagar WHERE id=?', [id]))[0];
        igual([c.valor, c.status, c.tipo, c.fornecedor_id, c.conta_id, c.centro_custo_id, c.conta_financeira_id], ['1250.50', 'em_aberto', 'avulsa', 5, 1, 1, null], 'gravada');
        await painel.getByRole('textbox', { name: 'Valor', exact: true }).fill('300');
        await p.keyboard.press('Enter');
        await chega('valor novo', () => um('SELECT valor FROM contas_pagar WHERE id=?', [id]), '300.00');
        // O anexo: só PDF, também pela porta.
        const arquivo = painel.locator('input[type=file]').first();
        await arquivo.setInputFiles({ name: 'x.png', mimeType: 'image/png', buffer: png });
        await painel.getByRole('alert').getByText('não é PDF').waitFor();
        await arquivo.setInputFiles({ name: 'nota de janeiro.pdf', mimeType: 'application/pdf', buffer: PDF });
        const link = painel.getByRole('link', { name: /nota.de.janeiro\.pdf/ });
        await link.waitFor();
        const baixado = await p.request.get(new URL(await link.getAttribute('href'), URL_).href);
        igual([baixado.status(), baixado.headers()['cache-control'], (await baixado.body()).equals(PDF)], [200, 'no-store', true], 'baixar o anexo');
        const token = (await (await p.request.get(`${URL_}api/quadro`)).json()).token;
        const r = await p.request.post(`${URL_}api/despesas/${id}/anexos`, { headers: { 'X-CSRF-TOKEN': token }, multipart: { dados: JSON.stringify({ tipo: 'nf' }), anexos: { name: 'x.pdf', mimeType: 'application/pdf', buffer: png } } });
        igual([r.status(), await um('SELECT COUNT(*) FROM conta_pagar_anexos')], [422, 1], 'PNG que se diz PDF');
        // Pagar com juros, e a conta escolhida na hora.
        await painel.getByRole('button', { name: 'Dar baixa' }).click();
        const baixa = p.getByRole('dialog', { name: 'Dar baixa' });
        await baixa.getByLabel('Quanto saiu, em reais').fill('320');
        await baixa.getByText('juros ou multa').waitFor();
        await baixa.getByLabel('De que conta').selectOption({ label: 'Banco' });
        await baixa.getByRole('button', { name: 'Confirmar pagamento' }).click();
        await painel.getByText('Paga', { exact: true }).first().waitFor();
        igual([await situacao(id), await saldo(1), await um("SELECT CONCAT(tipo,' ',valor) FROM movimentacoes_financeiras ORDER BY id DESC LIMIT 1")], ['pago', '-220.00', 'saida 320.00'], 'paga, e o saldo');
        await painel.getByText(/baixou o arquivo/).waitFor();
        await p.foto('91-despesa-paga');
        const manda = (metodo, onde, data) => p.request.fetch(`${URL_}api/despesas/${onde}`, { method: metodo, headers: { 'X-CSRF-TOKEN': token }, data });
        for (const [m, o, d] of [['PUT', id, { valor: 1 }], ['DELETE', id], ['POST', `${id}/baixar`, {}], ['POST', `${id}/cancelar`]]) certo(!(await manda(m, o, d)).ok(), `paga recusa ${m} ${o}`);
        const desfazer = async () => {
            await painel.getByRole('button', { name: 'Desfazer pagamento' }).click();
            await painel.getByRole('button', { name: 'Confirmar' }).click();
            await painel.getByRole('button', { name: 'Dar baixa' }).waitFor();
        };
        await desfazer();
        igual([await situacao(id), await saldo(1), await um('SELECT COUNT(*) FROM movimentacoes_financeiras')], ['em_aberto', '100.00', 1], 'a saída saiu do Caixa');
        // Cancelar, reabrir e remover.
        await p.getByRole('button', { name: 'Mais ações' }).click();
        await p.getByRole('button', { name: 'Cancelar despesa' }).click();
        await painel.getByText('Cancelada', { exact: true }).first().waitFor();
        await painel.getByRole('button', { name: 'Reabrir' }).click();
        await painel.getByText('Em aberto', { exact: true }).first().waitFor();
        await p.getByRole('button', { name: 'Mais ações' }).click();
        await p.getByRole('button', { name: 'Remover despesa' }).click();
        await p.getByRole('button', { name: 'Confirmar' }).click();
        await painel.waitFor({ state: 'detached' });
        igual([await um('SELECT COUNT(*) FROM contas_pagar WHERE id=?', [id]), await um('SELECT COUNT(*) FROM conta_pagar_anexos')], [0, 0], 'removida com o anexo');
        // A que o Gestor pagou nunca passou pelo Caixa daqui.
        await p.goto(`${URL_}despesas?ver=4`);
        await painel.getByText('Paga por fora').waitFor();
        await desfazer();
        igual([await situacao(4), await saldo(1), await saldo(2), await um('SELECT COUNT(*) FROM movimentacoes_financeiras')], ['em_aberto', '100.00', '0.00', 1], 'o Caixa não muda');
        await p.keyboard.press('Escape');
        await painel.waitFor({ state: 'detached' });
        // Duas juntas. No meio, outra pessoa cancela uma: não sai nenhuma, e a janela diz por quê.
        await linha(1).getByRole('checkbox').check();
        await linha(2).getByRole('checkbox').check();
        await p.getByRole('region', { name: 'Despesas escolhidas' }).getByRole('button', { name: 'Dar baixa' }).click();
        const varias = p.getByRole('dialog', { name: 'Dar baixa em 2 despesas' });
        await sql("UPDATE contas_pagar SET status='cancelado' WHERE id=2");
        await varias.getByLabel('Conta da que está sem').selectOption({ label: 'Gaveta' });
        await varias.getByRole('button', { name: 'Confirmar pagamento' }).click();
        await varias.getByRole('alert').getByText('não está mais em aberto').waitFor();
        igual([await situacao(1), await saldo(1), await saldo(2)], ['em_aberto', '100.00', '0.00'], 'nada pela metade');
        await sql("UPDATE contas_pagar SET status='em_aberto' WHERE id=2");
        await varias.getByRole('button', { name: 'Confirmar pagamento' }).click();
        await varias.waitFor({ state: 'detached' });
        igual([await situacao(1), await situacao(2), await saldo(1), await saldo(2)], ['pago', 'pago', '50.00', '-20.00'], 'as duas, cada uma da sua conta');
        // O que muda por fora chega sozinho.
        await sql("INSERT INTO contas_pagar (id,descricao,valor,data_vencimento) VALUES (90,'Chegou agora',7,'2026-01-01')");
        await linha(90).waitFor();
        await sql(semDespesas);
    },
    async 'despesas que se repetem: cadastrar, mudar, pausar, remover, e lançar o mês'() {
        await sql(`${cenarioDasDespesas}; INSERT INTO perfil_permissao (perfil_id,permissao_id,ler,incluir,editar,excluir,imprimir) VALUES (1,24,1,1,1,1,1)`);
        const p = await como(1);
        await p.goto(`${URL_}despesas?visao=recorrentes`);
        const painel = p.locator('[data-corpo-da-recorrente]');
        const lancadas = () => um('SELECT COUNT(*) FROM contas_pagar WHERE conta_fixa_pagar_id IS NOT NULL');
        await p.getByText('Nada se repete todo mês ainda').waitFor();
        await p.getByRole('button', { name: /^Nova / }).click();
        const nova = p.getByRole('dialog', { name: 'Nova despesa' });
        await nova.getByRole('button', { name: 'Todo mês' }).click();
        await nova.getByLabel('Do que é').fill('Aluguel');
        await nova.getByLabel('Valor por mês, em reais').fill('2500');
        await nova.getByLabel('Vence todo dia').fill('31');
        await nova.getByLabel('Quantas vezes').last().fill('3');
        await nova.getByLabel('Conta de onde sai').selectOption({ label: 'Banco' });
        await nova.getByRole('button', { name: 'Cadastrar recorrente' }).click();
        await painel.getByText('entra sozinha todo dia 1º').waitFor();
        const f = (await sql(`SELECT *, DATE_FORMAT(data_inicio,'%Y-%m-%d')=DATE_FORMAT(${AGORA},'%Y-%m-01') AS inicio_certo, DATE_FORMAT(data_fim,'%Y-%m-%d')=DATE_FORMAT(LAST_DAY(${AGORA}+INTERVAL 2 MONTH),'%Y-%m-%d') AS fim_certo FROM contas_fixas_pagar`))[0];
        igual([f.valor, f.dia_vencimento, f.ativo, f.conta_financeira_id, f.inicio_certo, f.fim_certo], ['2500.00', 31, 1, 1, 1, 1], 'a recorrente');
        const deste = (await sql(`SELECT *, DATE_FORMAT(data_vencimento,'%Y-%m-%d')=DATE_FORMAT(LAST_DAY(${AGORA}),'%Y-%m-%d') AS no_fim FROM contas_pagar WHERE conta_fixa_pagar_id=?`, [f.id]));
        igual([deste.length, deste[0].valor, deste[0].tipo, deste[0].status, deste[0].no_fim], [1, '2500.00', 'fixa', 'em_aberto', 1], 'e a conta deste mês');
        // O valor novo é das próximas; a já lançada fica.
        await painel.getByRole('textbox', { name: 'Valor por mês' }).fill('2600');
        await p.keyboard.press('Enter');
        await chega('valor novo', () => um('SELECT valor FROM contas_fixas_pagar WHERE id=?', [f.id]), '2600.00');
        igual(await um('SELECT valor FROM contas_pagar WHERE id=?', [deste[0].id]), '2500.00', 'a lançada fica');
        await p.foto('92-recorrente');
        // Sem a conta do mês, dá para lançar; duas vezes não.
        await sql('DELETE FROM contas_pagar WHERE id=?', [deste[0].id]);
        await painel.getByRole('button', { name: 'Lançar agora' }).click();
        await painel.getByRole('button', { name: 'Lançar agora' }).waitFor({ state: 'detached' });
        igual(await lancadas(), 1, 'lançada de novo');
        const q = await (await p.request.get(`${URL_}api/quadro`)).json();
        const mes = (await (await p.request.get(`${URL_}api/despesas`)).json()).hoje.slice(0, 7);
        igual([(await p.request.post(`${URL_}api/despesas/lancar`, { headers: { 'X-CSRF-TOKEN': q.token }, data: { mes, recorrentes: [f.id] } })).status(), await lancadas()], [422, 1], 'nunca em dobro');
        await painel.getByRole('button', { name: 'Pausar' }).click();
        await painel.getByText('Pausada', { exact: true }).waitFor();
        igual([await um('SELECT ativo FROM contas_fixas_pagar WHERE id=?', [f.id]), (await (await p.request.get(`${URL_}api/despesas?mes=todos`)).json()).previstas.length], [0, 0], 'pausada não prevê');
        await painel.getByRole('button', { name: 'Reativar' }).click();
        await painel.getByText('Ativa', { exact: true }).waitFor();
        igual((await (await p.request.get(`${URL_}api/despesas?mes=todos`)).json()).previstas.length, 2, 'as duas que faltam');
        await p.getByRole('button', { name: 'Mais ações' }).click();
        await p.getByRole('button', { name: 'Remover recorrente' }).click();
        await p.getByRole('button', { name: 'Confirmar' }).click();
        await painel.waitFor({ state: 'detached' });
        igual([await um('SELECT COUNT(*) FROM contas_fixas_pagar'), await um("SELECT COUNT(*) FROM contas_pagar WHERE tipo='fixa'")], [0, 1], 'a conta já lançada continua');
        await sql(semDespesas);
    },
    async 'despesas: quem só lê, quem não vê, e no celular'() {
        await sql(`${cenarioDasDespesas}; INSERT INTO conta_pagar_anexos (id,conta_pagar_id,tipo,nome_original,nome_arquivo,caminho,tamanho) VALUES (5,1,'nf','a.pdf','a.pdf','anexos/contas-pagar/a.pdf',9); INSERT INTO contas_fixas_pagar (id,descricao,valor,dia_vencimento,data_inicio) VALUES (3,'Internet',99,5,'2026-01-01'); INSERT INTO perfil_permissao (perfil_id,permissao_id,ler) VALUES (2,24,1)`);
        const p = await como(2);
        await p.goto(`${URL_}despesas?ver=1`);
        const painel = p.locator('[data-corpo-da-despesa]');
        await painel.getByText('a.pdf').waitFor();
        await p.locator('tr[data-despesa="1"]').waitFor();
        igual([await p.getByRole('checkbox').count(), await p.getByRole('button', { name: /Dar baixa|Nova despesa|Mais ações|^Lançar/ }).count(), await painel.getByRole('link').count(), await painel.locator('input').count(), await painel.getByText('Quem mexeu').count()], [0, 0, 0, 0, 0], 'quem só lê');
        await p.goto(`${URL_}despesas?visao=recorrentes&fixa=3`);
        const fixa = p.locator('[data-corpo-da-recorrente]');
        await fixa.getByText('Internet').first().waitFor();
        igual([await fixa.locator('input, select').count(), await p.getByRole('button', { name: /Pausar|Lançar agora|Mais ações/ }).count()], [0, 0], 'nem na recorrente');
        const tentar = async (q) => {
            const token = (await (await q.request.get(`${URL_}api/quadro`)).json()).token;
            const r = [];
            for (const [m, o, data] of [['POST', '', { descricao: 'x', valor: 1, vencimento: '2027-01-01' }], ['PUT', '/1', { valor: 1 }], ['DELETE', '/1'], ['POST', '/1/baixar', {}], ['POST', '/baixar', { ids: [1] }], ['POST', '/1/desfazer'], ['POST', '/1/cancelar'], ['POST', '/1/reabrir'], ['DELETE', '/anexos/5'], ['GET', '/anexos/5'], ['GET', '/listas'],
                ['POST', '/recorrentes', { descricao: 'x', valor: 1, dia: 1, inicio: '2027-01-01' }], ['PUT', '/recorrentes/3', { valor: 1 }], ['DELETE', '/recorrentes/3'], ['POST', '/lancar', { mes: '2027-01' }]])
                r.push((await q.request.fetch(`${URL_}api/despesas${o}`, { method: m, headers: { 'X-CSRF-TOKEN': token }, data })).status());
            return r;
        };
        igual(await tentar(p), Array(15).fill(403), 'e a porta também recusa');
        const v = await como(4);
        const status = [];
        for (const o of ['', '/1', '/porta', '/recorrentes/3']) status.push((await v.request.get(`${URL_}api/despesas${o}`)).status());
        igual(status, [403, 403, 403, 403], 'quem não vê');
        igual(await tentar(v), Array(15).fill(403), 'nem mexe');
        igual(await v.getByRole('link', { name: 'Despesas' }).count(), 0, 'nem no menu');
        // Lançar o mês faz nascer conta: pede incluir, e não editar.
        const lancar = async () => (await p.request.post(`${URL_}api/despesas/lancar`, { headers: { 'X-CSRF-TOKEN': (await (await p.request.get(`${URL_}api/quadro`)).json()).token }, data: { mes: (await (await p.request.get(`${URL_}api/despesas`)).json()).hoje.slice(0, 7) } })).status();
        await sql('UPDATE perfil_permissao SET editar=1 WHERE perfil_id=2 AND permissao_id=24');
        const soEdita = await lancar();
        await sql('UPDATE perfil_permissao SET editar=0, incluir=1 WHERE perfil_id=2 AND permissao_id=24');
        igual([soEdita, await lancar(), await um('SELECT COUNT(*) FROM contas_pagar WHERE conta_fixa_pagar_id=3')], [403, 200, 1], 'lançar o mês');
        await sql('INSERT INTO perfil_permissao (perfil_id,permissao_id,ler,editar) VALUES (1,24,1,1)');
        const m = await como(1, { viewport: CELULAR });
        await m.goto(`${URL_}despesas`);
        await m.locator('li[data-despesa="1"]').getByRole('checkbox').check();
        const caixa = (l) => l.boundingBox();
        const [barra, conversas] = [await caixa(m.getByRole('region', { name: 'Despesas escolhidas' })), await caixa(m.getByRole('button', { name: /conversas/i }).last())];
        certo(barra.y + barra.height <= conversas.y && barra.y > 0, `a barra (${JSON.stringify(barra)}) e o Conversas (${JSON.stringify(conversas)})`);
        await m.foto('93-despesas-celular');
        await sql(semDespesas);
    },
    async 'caixa: acertar, cadastrar, mudar, remover, e a baixa que chega sozinha'() {
        await sql(`${cenarioDoCaixa}; INSERT INTO perfil_permissao (perfil_id,permissao_id,ler,incluir,editar,excluir,imprimir) VALUES (1,24,1,1,1,1,1); UPDATE perfil_permissao SET incluir=1, editar=1, excluir=1 WHERE perfil_id=1 AND permissao_id=8; INSERT INTO permissoes (id,recurso,descricao) VALUES (22,'auditoria','x'); INSERT INTO perfil_permissao (perfil_id,permissao_id,ler) VALUES (1,22,1)`);
        const p = await como(1);
        await p.getByRole('navigation', { name: 'Menu principal' }).getByRole('link', { name: 'Caixa' }).click();
        const saldo = async () => (await p.locator('[data-saldo]').innerText()).replace(/\s/g, ' ');
        const doBanco = (c) => um('SELECT saldo FROM contas_financeiras WHERE id=?', [c]);
        await p.locator('tr[data-movimento="50"]').waitFor();
        igual(await saldo(), '−R$ 6', 'no vermelho');
        await p.foto('94-caixa');
        await p.locator('[data-sem-comeco]').getByRole('button', { name: 'Dizer o saldo' }).click();
        const janela = p.getByRole('dialog', { name: 'Acertar saldo' });
        await janela.getByLabel('Quanto o banco mostra').fill('1.250,50');
        await janela.getByLabel('No fim do dia').fill('2026-01-31');
        await janela.getByText('como saldo inicial').waitFor();
        await janela.getByRole('button', { name: 'Acertar saldo' }).click();
        await janela.waitFor({ state: 'detached' });
        await chega('o saldo com o que já havia', saldo, 'R$ 1.244,50');
        igual([await p.locator('[data-sem-comeco]').count(), await doBanco(1), await um('SELECT CONCAT(tipo,descricao,valor) FROM movimentacoes_financeiras WHERE data=?', ['2026-01-31'])], [0, '1244.50', 'ajusteSaldo inicial1250.50'], 'no banco');

        // Outra pessoa paga uma despesa: aqui aparece sozinho.
        const token = (await (await p.request.get(`${URL_}api/quadro`)).json()).token;
        const manda = (metodo, onde, data) => p.request.fetch(`${URL_}api/${onde}`, { method: metodo, headers: { 'X-CSRF-TOKEN': token }, data });
        igual((await manda('POST', 'despesas/2/baixar', { conta: 1 })).status(), 200, 'a baixa');
        await p.locator('tr[data-movimento]', { hasText: 'Café' }).waitFor();
        await chega('e o saldo acompanha', saldo, 'R$ 1.224,50');
        // A que o PHP pagou, sem dizer a origem, também leva à despesa.
        await p.locator('tr[data-movimento="50"]').getByRole('button', { name: 'Internet' }).click();
        await p.locator('[data-corpo-da-despesa]').getByText('Internet').first().waitFor();
        igual(new URL(p.url()).pathname.split('/').pop() + new URL(p.url()).search, 'despesas?ver=5', 'a despesa');
        await p.goBack();
        await p.locator('tr[data-movimento="50"]').waitFor();

        // Nova conta, com saldo negativo; recusa fica na janela.
        await p.getByRole('button', { name: 'Nova conta' }).click();
        const nova = p.getByRole('dialog', { name: 'Nova conta' });
        await nova.getByLabel('Nome da conta').fill('   ');
        await nova.getByRole('button', { name: 'Cadastrar conta' }).click();
        await nova.getByText('Diga o nome da conta.').waitFor();
        await nova.getByLabel('Nome da conta').fill('Cartão azul');
        await nova.getByLabel('Tipo').selectOption('cartao');
        await nova.getByLabel('Quanto há nela').fill('-300');
        await nova.getByRole('button', { name: 'Cadastrar conta' }).click();
        const painel = p.locator('[data-corpo-da-conta]');
        await painel.getByText('Saldo de agora, com 1 lançamento.').waitFor();
        const id = await um("SELECT id FROM contas_financeiras WHERE nome='Cartão azul'");
        igual([await doBanco(id), await um('SELECT tipo FROM contas_financeiras WHERE id=?', [id]), await p.getByRole('button', { name: 'Mais ações' }).count()], ['-300.00', 'cartao', 0], 'a nova conta');
        await painel.getByLabel('Agência').fill('0042');
        await painel.getByLabel('Agência').press('Enter');
        await chega('agência', () => um('SELECT agencia FROM contas_financeiras WHERE id=?', [id]), '0042');
        await painel.getByRole('button', { name: 'Desativar' }).click();
        await painel.getByText('Desativada, não aparece').waitFor();
        await painel.getByText('Situação').waitFor();
        await p.waitForTimeout(200);
        await p.foto('95-conta');
        igual((await manda('DELETE', `caixa/contas/${id}`)).status(), 422, 'com lançamento não sai');

        // Desfeito o saldo inicial, sai.
        await painel.getByRole('button', { name: 'Ver o extrato' }).click();
        await p.locator('tr[data-movimento]', { hasText: 'Saldo inicial' }).getByRole('button', { name: 'Desfazer Saldo inicial' }).click();
        await p.getByRole('button', { name: 'Confirmar: desfazer Saldo inicial' }).click();
        await chega('desfeito', () => doBanco(id), '0.00');
        await p.getByRole('button', { name: 'Abrir Cartão azul' }).click();
        await p.getByRole('button', { name: 'Mais ações' }).click();
        await p.getByRole('button', { name: 'Remover conta' }).click();
        await p.getByText('Ela não tem nenhum lançamento.').waitFor();
        await p.getByRole('button', { name: 'Confirmar', exact: true }).click();
        await chega('removida', () => um('SELECT COUNT(*) FROM contas_financeiras WHERE id=?', [id]), 0);
        await painel.waitFor({ state: 'detached' });
        igual((await manda('DELETE', 'caixa/acertos/50')).status(), 422, 'saída não se desfaz por aqui');
        await sql(semCaixa);
    },
    async 'caixa: quem só lê, quem não vê, e no celular'() {
        await sql(`${cenarioDoCaixa}; INSERT INTO movimentacoes_financeiras (id,conta_financeira_id,tipo,descricao,valor,saldo_resultante,data) VALUES (51,2,'ajuste','Saldo inicial',4,4,DATE(${AGORA})); UPDATE contas_financeiras SET saldo=4 WHERE id=2; INSERT INTO perfil_permissao (perfil_id,permissao_id,ler) VALUES (2,8,1)`);
        const p = await como(2);
        await p.goto(`${URL_}caixa?ver=1`);
        const painel = p.locator('[data-corpo-da-conta]');
        await painel.getByText('Saldo de agora').waitFor();
        await p.locator('tr[data-movimento="51"]').waitFor();
        igual([await p.getByRole('button', { name: /Acertar saldo|Dizer o saldo|Nova conta|Desfazer|Mais ações|Desativar/ }).count(), await painel.locator('input, select').count(), await painel.getByText('Quem mexeu').count()], [0, 0, 0], 'quem só lê');
        // Sem poder ver Despesas, o lançamento não leva a lugar nenhum.
        igual([await p.locator('tr[data-movimento="50"]').getByRole('button').count(), (await (await p.request.get(`${URL_}api/caixa`)).text()).includes('Rede')], [0, false], 'sem link nem o nome do fornecedor');
        // Mês sem saída: o zero não leva sinal.
        await p.goto(`${URL_}caixa?mes=2025-06`);
        await p.getByText('nada saiu').waitFor();
        igual((await p.locator('[data-numeros]').innerText()).includes('−R$\u00a00\n'), false, 'zero sem sinal');
        const tentar = async (q) => {
            const token = (await (await q.request.get(`${URL_}api/quadro`)).json()).token;
            const r = [];
            for (const [m, o, data] of [['POST', '/contas', { nome: 'x', tipo: 'caixa' }], ['PUT', '/contas/1', { nome: 'x' }], ['DELETE', '/contas/2'], ['POST', '/contas/1/acertar', { saldo: 1 }], ['DELETE', '/acertos/51']])
                r.push((await q.request.fetch(`${URL_}api/caixa${o}`, { method: m, headers: { 'X-CSRF-TOKEN': token }, data })).status());
            return r;
        };
        igual(await tentar(p), Array(5).fill(403), 'e a porta também recusa');
        // Cada poder abre só o seu.
        await sql('UPDATE perfil_permissao SET incluir=1 WHERE perfil_id=2 AND permissao_id=8');
        igual(await tentar(p), [200, 403, 403, 403, 403], 'incluir');
        await sql('UPDATE perfil_permissao SET incluir=0, editar=1 WHERE perfil_id=2 AND permissao_id=8');
        igual(await tentar(p), [403, 200, 403, 200, 403], 'editar');
        await sql('UPDATE perfil_permissao SET editar=0, excluir=1 WHERE perfil_id=2 AND permissao_id=8');
        igual(await tentar(p), [403, 403, 422, 403, 200], 'excluir');
        const v = await como(4);
        const status = [];
        for (const o of ['', '/porta', '/contas/1']) status.push((await v.request.get(`${URL_}api/caixa${o}`)).status());
        igual([status, await tentar(v), await v.getByRole('link', { name: 'Caixa' }).count()], [[403, 403, 403], Array(5).fill(403), 0], 'quem não vê');
        await sql('UPDATE perfil_permissao SET editar=1 WHERE perfil_id=1 AND permissao_id=8');
        const m = await como(1, { viewport: CELULAR });
        await m.goto(`${URL_}caixa`);
        await m.locator('li[data-movimento="50"]').waitFor();
        await m.foto('96-caixa-celular');
        await sql(semCaixa);
    },
    async 'faturamento: quem só lê e quem não vê, e o aviso de quem gerou'() {
        await sql(`INSERT INTO permissoes (id,recurso,descricao) VALUES (20,'faturamento','x'); INSERT INTO perfil_permissao (perfil_id,permissao_id,ler,incluir) VALUES (1,20,1,1),(2,20,1,0); DELETE FROM perfil_permissao WHERE perfil_id=2 AND permissao_id IN (9); ${cenarioDoFaturamento}`);
        const p = await como(2);
        await p.goto(`${URL_}faturamento`);
        await p.getByRole('region', { name: 'Revenda Sul' }).waitFor();
        igual([await p.getByRole('checkbox').count(), await p.getByRole('button', { name: /^Gerar|marcar todas/i }).count(), await p.getByRole('link', { name: 'Exportar' }).count(), await p.getByRole('button', { name: 'Escolher quem é cobrado' }).count()], [0, 0, 0, 0], 'quem só lê');
        const mes = (await (await p.request.get(`${URL_}api/faturamento`)).json()).competencia;
        const manda = async (q) => (await q.request.post(`${URL_}api/faturamento`, { headers: { 'X-CSRF-TOKEN': (await (await q.request.get(`${URL_}api/quadro`)).json()).token }, data: { competencia: mes, revendas: [{ id: 5, total: 9990 }] } })).status();
        igual([await manda(p), (await p.request.get(`${URL_}api/faturamento/planilha`)).status()], [403, 403], 'e a porta também recusa');
        const v = await como(4);
        igual([(await v.request.get(`${URL_}api/faturamento`)).status(), (await v.request.get(`${URL_}api/faturamento/porta`)).status(), await manda(v)], [403, 403, 403], 'quem não vê');
        igual(await v.getByRole('link', { name: 'Faturamento' }).count(), 0, 'nem no menu');
        // Quem gera não recebe o próprio aviso; quem vê a tela recebe, e ele abre o mês.
        igual(await manda(await como(1)), 200, 'a Ana gera');
        igual((await sql("SELECT DISTINCT destinatario_id FROM notificacoes WHERE tipo='faturamento' ORDER BY 1")).map((l) => l.destinatario_id), [2, 3], 'quem recebe o aviso');
        await p.getByRole('region', { name: 'Revenda Sul' }).getByText('Cobrada', { exact: true }).waitFor();
        await p.goto(URL_);
        await p.locator('aside').getByRole('button', { name: /^Notificações/ }).click();
        await p.getByText(`Faturamento de ${mes} gerado: 1 cobrança(s)`).last().click();
        await p.waitForURL(/\/notificacoes\/\d+\/abrir$/);
        igual(await um("SELECT DISTINCT SUBSTRING_INDEX(rota,'/',-1) FROM notificacoes WHERE tipo='faturamento'"), `faturamento?competencia=${mes}`, 'o aviso abre o mês');
        await sql(semFaturamento);
    },
    async 'as páginas da lista não ficam debaixo do botão das conversas'() {
        await sql(`INSERT INTO permissoes (id,recurso,descricao) VALUES (20,'clientes','x'); INSERT INTO perfil_permissao (perfil_id,permissao_id,ler,incluir,editar,excluir) VALUES (1,20,1,1,1,1); DELETE FROM clientes; DELETE FROM revendas`);
        for (let i = 100; i < 160; i++) await sql(`INSERT INTO revendas (id,nome,ativo) VALUES (${i},'Revenda ${i}',1); INSERT INTO clientes (id,nome,razao_social,revenda_id) VALUES (${i},'Academia ${i}','Academia ${i}',${i})`);
        for (const viewport of [COMPUTADOR, CELULAR]) for (const lista of ['clientes', 'revendas']) {
            const p = await como(1, { viewport });
            await p.goto(`${URL_}revendas${lista === 'clientes' ? '?aba=clientes' : ''}`);
            const seguinte = p.getByRole('navigation', { name: `Páginas: ${lista}` }).getByRole('button', { name: 'Próxima página' });
            await seguinte.waitFor();
            await p.locator('[data-corpo-da-carteira]').evaluate((e) => { for (let x = e; x; x = x.parentElement) x.scrollTop = x.scrollHeight; });
            const [b, c] = [await seguinte.boundingBox(), await p.getByRole('button', { name: 'Abrir as conversas das tarefas' }).boundingBox()];
            certo(b.y + b.height <= c.y || b.x + b.width <= c.x, `${lista} ${viewport.width}: ${JSON.stringify([b, c])}`);
            await p.foto(`51-paginas-${lista}-${viewport.width}`);
            await seguinte.click();
            await p.getByText('51–60 de 60').waitFor();
        }
        await sql('DELETE FROM clientes; DELETE FROM revendas; DELETE FROM perfil_permissao WHERE permissao_id=20; DELETE FROM permissoes WHERE id=20');
    },
    async 'página fechada no meio do pedido não prende o banco'() {
        const ana = await login(1);
        const fim = Date.now() + 5000;
        const ler = (quem, onde, signal) => fetch(URL_ + onde, { signal, headers: { cookie: `${COOKIE}=${quem.cookie}` } });
        const larga = async (onde) => {
            while (Date.now() < fim) {
                const a = new AbortController();
                setTimeout(() => a.abort(), Math.random() * 12);
                await ler(ana, onde, a.signal).then((r) => r.text()).catch(() => {});
            }
        };
        const respostas = {};
        const confere = async () => {
            while (Date.now() < fim) {
                // Login novo a cada volta: uma conexão presa numa foto antiga do banco não o conhece.
                const { status } = await ler(await login(1), 'api/manutencao/erros');
                respostas[status] = (respostas[status] ?? 0) + 1;
            }
        };
        await Promise.all([...['manutencao/erros', 'manutencao/atualizacoes', 'agenda?de=2027-01-01&ate=2027-01-31', 'quadro', 'busca?q=x', 'monitor/alertas', 'carteira'].map((o) => larga(`api/${o}`)), confere(), confere()]);
        igual(Object.keys(respostas), ['200'], `respostas ${JSON.stringify(respostas)}`);
    },
};

const so = process.env.SO;
for (const [i, [nome, teste]] of Object.entries(testes).entries()) {
    if (i % partes !== parte) continue;
    if (so && !nome.includes(so)) continue;
    erros.length = 0;
    try {
        await teste();
        igual(erros, [], 'erros no navegador');
        console.log(`passou  ${nome}`);
    } catch (e) {
        process.exitCode = 1;
        console.log(`FALHOU  ${nome}\n        ${e.message.split('\n').slice(0, 9).join('\n        ')}\n        ${(e.stack ?? '').split('\n').find((l) => l.includes('ponta.mjs:'))?.trim() ?? ''}`);
        const ultima = abertos.at(-1)?.pages()[0];
        await ultima?.screenshot({ path: `${prints}/falhou-${nome.replace(/\W+/g, '-').slice(0, 40)}.png` }).catch(() => {});
    }
    for (const c of abertos.splice(0)) await c.close();
}
await navegador.close();
servidor.kill('SIGKILL');
matriz.close();
alfamonitor.close();
sistema.close();
mercadoPago.close();
await db.end();
