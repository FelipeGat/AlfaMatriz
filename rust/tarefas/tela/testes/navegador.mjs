// A tela inteira num navegador de verdade, contra o programa compilado e os dados fictícios.
// Uso: node navegador.mjs <programa> <pasta dos prints>
import { AsyncLocalStorage } from 'node:async_hooks';
import { spawn } from 'node:child_process';
import { mkdirSync } from 'node:fs';
import { chromium } from 'playwright';

const [programa, prints] = process.argv.slice(2);
mkdirSync(prints, { recursive: true });

const subir = async (porta, env = {}) => {
    const p = spawn(programa, { env: { ...process.env, QUADRO_DEMO: '1', QUADRO_PORTA: String(porta), ...env }, stdio: 'inherit' });
    for (let i = 0; i < 50; i++) {
        try {
            if ((await fetch(`http://127.0.0.1:${porta}/saude`)).ok) return p;
        } catch { /* ainda subindo */ }
        await new Promise((r) => setTimeout(r, 100));
    }
    throw new Error('o programa não subiu');
};

const servidores = [await subir(8140), await subir(8141, { QUADRO_PIOR_CASO: '1' }), await subir(8142)];
const navegador = await chromium.launch();
/** As janelas de cada teste, para fechar quando ele acaba. */
const janelas = new AsyncLocalStorage();
const NORMAL = 'http://127.0.0.1:8140/';
const PIOR = 'http://127.0.0.1:8141/';
const COMPUTADOR = { width: 1440, height: 900 };
const CELULAR = { width: 390, height: 844 };

const igual = (achou, esperado, o_que) => {
    if (JSON.stringify(achou) !== JSON.stringify(esperado)) throw new Error(`${o_que}: esperava ${JSON.stringify(esperado)}, veio ${JSON.stringify(achou)}`);
};
const certo = (v, o_que) => { if (!v) throw new Error(o_que); };

async function pagina(url, { viewport = COMPUTADOR, claro = false, ...resto } = {}) {
    const contexto = await navegador.newContext({ viewport, hasTouch: viewport === CELULAR, ...resto });
    janelas.getStore().push(contexto);
    await contexto.addInitScript((c) => localStorage.setItem('alfamatriz:tema', c ? 'claro' : 'escuro'), claro);
    contexto.setDefaultTimeout(12_000);
    const p = await contexto.newPage();
    p.erros = [];
    p.on('pageerror', (e) => p.erros.push(e.message));
    p.on('console', (m) => m.type() === 'error' && p.erros.push(m.text()));
    await p.goto(url);
    await p.locator('article, tr[data-revenda], tr[data-cliente], [data-produto], [data-projeto], [data-receita], [data-corpo-da-receita], [data-despesa], [data-corpo-da-despesa], [data-movimento], [data-corpo-da-conta], [data-cobranca]').first().waitFor({ state: 'attached' });
    p.foto = (nome) => p.screenshot({ path: `${prints}/${nome}.png` });
    p.semVazar = async (onde) => {
        const sobra = await p.evaluate(() => document.documentElement.scrollWidth - innerWidth);
        certo(sobra <= 0, `${onde}: a página passa ${sobra}px da largura`);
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
const testes = {
    async 'abre com as 6 colunas e os totais do servidor'() {
        const p = await pagina(NORMAL);
        const q = await (await fetch(NORMAL + 'api/quadro')).json();
        igual(await p.locator('section[data-status]').evaluateAll((l) => l.map((e) => e.dataset.status)), q.etapas.filter((e) => !e.encerrada).map((e) => e.chave), 'colunas');
        await p.getByText('123 em curso').waitFor();
        await p.foto('01-computador-escuro');
        const backlog = p.locator('section[data-status=backlog]');
        igual(await backlog.locator('article').count(), 20, 'cards do Backlog');
        await backlog.getByRole('button', { name: 'Ver as outras 50' }).click();
        igual(await backlog.locator('article').count(), 70, 'Backlog inteiro');
        await p.semVazar('computador');
        igual(p.erros, [], 'erros');
    },
    async 'tema claro, cards compactos e coluna recolhida ficam guardados'() {
        const p = await pagina(NORMAL, { claro: true });
        await p.foto('02-computador-claro');
        await p.getByRole('button', { name: 'Cards compactos' }).click();
        await p.getByRole('button', { name: 'Recolher Backlog' }).click();
        await p.foto('03-compacto-e-recolhida');
        await p.reload();
        await p.getByRole('button', { name: 'Expandir Backlog' }).waitFor();
        igual(await p.getByRole('button', { name: 'Cards compactos' }).getAttribute('aria-pressed'), 'true', 'compacto');
        igual(p.erros, [], 'erros');
    },
    async 'filtros recortam, vão para o endereço e sobrevivem ao F5'() {
        const p = await pagina(NORMAL);
        await p.keyboard.press('/');
        await p.keyboard.type('avisar o suporte');
        await p.locator('[data-resultado]').first().waitFor();
        await p.getByText('Procurando nas conversas').waitFor({ state: 'detached' });
        await p.getByText('123 em curso', { exact: true }).waitFor();
        igual(await p.locator('[data-resultado]:not(:has(mark)):not(:has-text("Achado"))').count(), 0, 'todo resultado diz por que apareceu');
        await p.foto('04-busca-lista');
        await p.getByRole('button', { name: /^Mostrar só estas? ?\d* no quadro$/ }).click();
        await p.waitForFunction(() => location.search.includes('busca='));
        await p.getByText(/^\d+ de 123 em curso$/).waitFor();
        await p.getByText(/^\d+ com “avisar o suporte”$/).waitFor();
        igual(await p.locator('article:not(:has(mark)):not(:has([data-achado]))').count(), 0, 'todo card diz por que apareceu');
        await p.locator('[data-achado]').first().waitFor();
        await p.foto('04-busca');
        await p.locator('[data-tirar-filtro=busca]').click();
        await p.getByText('123 em curso', { exact: true }).waitFor();
        await filtrar(p, 'sistema', 'AlfaGym');
        await filtrar(p, 'prioridade', 'Alta', 'Média');
        await p.locator('[data-filtro=sistema]').click();
        await p.foto('04-filtros');
        await p.keyboard.press('Escape');
        await p.locator('[data-secao]').waitFor({ state: 'detached' });
        // Pelo teclado: abre, anda, escolhe; clicar de novo no mesmo tira.
        await p.locator('[data-filtro=mais]').focus(); await p.keyboard.press('Enter');
        await p.locator('[data-secao=tipo] [data-valor=bug]').waitFor();
        await p.keyboard.press('ArrowUp'); await p.keyboard.press('ArrowUp'); await p.keyboard.press('ArrowUp'); await p.keyboard.press('ArrowUp');
        await p.keyboard.press('Enter');
        await p.waitForFunction(() => location.search.includes('tipo=bug'));
        await p.foto('04-filtros-mais');
        await filtrar(p, 'tipo', 'Bug');
        await p.waitForFunction(() => !location.search.includes('tipo='));
        await p.locator('h1').click();
        const q = await (await fetch(NORMAL + 'api/quadro')).json();
        const gym = q.sistemas.find((s) => s.nome === 'AlfaGym').id;
        const total = q.tarefas.filter((t) => t.sistema === gym && ['alta', 'media'].includes(t.prioridade)).length;
        await p.getByText(`${total} de 123 em curso`).waitFor();
        await p.reload();
        await p.getByText(`${total} de 123 em curso`).waitFor();
        await p.goto(NORMAL + '?busca=zzzz');
        await p.getByText('Nenhuma tarefa em curso com “zzzz”.').waitFor();
        await p.foto('05-nada-no-recorte');
        await p.getByRole('button', { name: 'Ver todas' }).click();
        await p.getByText('123 em curso', { exact: true }).waitFor();
        igual(p.erros, [], 'erros');
    },
    async 'filtro separa o que o vigia de logs abriu do que as pessoas abriram'() {
        const p = await pagina(NORMAL);
        const q = await (await fetch(NORMAL + 'api/quadro')).json();
        const doVigia = q.tarefas.filter((t) => t.do_vigia).length;
        certo(doVigia > 0 && doVigia < 123, 'a demonstração tem dos dois');
        await filtrar(p, 'origem', 'Vigia de logs');
        await p.getByText(`${doVigia} de 123 em curso`).waitFor();
        await p.waitForFunction(() => location.search.includes('origem=vigia'));
        await p.locator('[data-filtro=mais]').click();
        await p.locator('[data-secao=origem]').waitFor();
        igual(await p.locator('div:has(> [data-secao=origem])').evaluate((e) => e.scrollHeight > e.clientHeight), false, 'o menu esconde seção embaixo');
        await p.foto('04-filtro-vigia');
        await p.keyboard.press('Escape');
        await p.reload();
        await p.getByText(`${doVigia} de 123 em curso`).waitFor();
        await filtrar(p, 'origem', 'Pessoas');
        await p.getByText(`${123 - doVigia} de 123 em curso`).waitFor();
        await p.getByRole('button', { name: 'Limpar', exact: true }).click();
        await p.getByText('123 em curso', { exact: true }).waitFor();
        await p.setViewportSize(CELULAR);
        await p.locator('[data-filtro=mais]').click();
        await p.locator('[data-secao=origem]').waitFor();
        await p.semVazar('filtro no celular');
        await p.foto('04-filtro-vigia-celular');
        igual(p.erros, [], 'erros');
    },
    async 'filtro por data: criação, prazo, atrasadas e entre datas'() {
        const p = await pagina(NORMAL);
        const q = await (await fetch(NORMAL + 'api/quadro')).json();
        const iso = (em) => new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Sao_Paulo' }).format(em * 1000);
        const hoje = iso(q.agora);
        const escolher = async (valor) => { await p.locator('[data-filtro=data]').click(); await p.locator(`[data-valor=${valor}]`).click(); };
        const ver = (n) => p.getByText(n === 123 ? '123 em curso' : `${n} de 123 em curso`, { exact: true }).waitFor();
        const quantas = (f) => q.tarefas.filter(f).length;

        const atrasadas = quantas((t) => t.etapa !== 'em_producao' && [t.prazo, t.combinado_para].some((d) => d && d < hoje));
        certo(atrasadas > 0 && atrasadas < 123, 'a demonstração tem atrasadas');
        await escolher('prazo_atrasadas');
        await ver(atrasadas);
        await p.waitForFunction(() => location.search.includes('data=prazo_atrasadas'));
        await p.reload();
        await ver(atrasadas);
        await p.locator('[data-filtro=data]').click();
        await p.foto('04-filtro-data');
        await p.keyboard.press('Escape');

        const semana = iso(q.agora - 6 * 86400);
        await escolher('criada_7d');
        await ver(quantas((t) => iso(t.criada_em) >= semana));

        // Sem nenhuma data, "Entre datas" ainda não recorta; o menu fica aberto para preencher.
        await escolher('criada_datas');
        await ver(123);
        const datas = p.locator('[data-secao=data_criada] input[type=date]');
        await datas.nth(1).fill(semana);
        await ver(quantas((t) => iso(t.criada_em) <= semana));
        const mes = iso(q.agora - 30 * 86400);
        await datas.nth(0).fill(mes);
        const entre = quantas((t) => iso(t.criada_em) >= mes && iso(t.criada_em) <= semana);
        await ver(entre);
        await p.foto('04-filtro-entre-datas');
        await p.keyboard.press('Escape');
        await p.semVazar('filtro por data');
        await p.reload();
        await ver(entre);
        await p.getByRole('button', { name: 'Limpar', exact: true }).click();
        await ver(123);

        await p.setViewportSize(CELULAR);
        await p.locator('[data-filtro=mais]').click();
        await p.locator('[data-valor=prazo_datas]').click();
        await p.locator('[data-secao=data_prazo] input[type=date]').first().fill(hoje);
        await p.semVazar('filtro por data no celular');
        await p.foto('04-filtro-data-celular');
        igual(p.erros, [], 'erros');
    },
    async 'chip de situação liga e desliga'() {
        const p = await pagina(NORMAL);
        const chip = p.getByRole('button', { name: /^\d+ travadas$/ });
        const n = Number.parseInt(await chip.innerText());
        await chip.click();
        await p.getByText(`${n} de 123 em curso`).waitFor();
        await chip.click();
        await p.getByText('123 em curso', { exact: true }).waitFor();
        igual(p.erros, [], 'erros');
    },
    async 'raias por responsável e por sistema'() {
        const p = await pagina(NORMAL);
        await filtrar(p, 'raias', 'Responsável');
        await p.getByRole('heading', { name: 'Sem responsável' }).waitFor({ state: 'attached' });
        await p.foto('06-raias');
        igual(await p.locator('article').count(), 123, 'cards somando as raias');
        igual(await p.getByText('Fila de triagem vazia').count(), 0, 'avisos de coluna vazia dentro das raias');
        await p.locator('[data-quadro]').evaluate((e) => e.scrollTo(0, 500));
        await p.foto('07-raias-roladas');
        await p.getByRole('button', { name: 'ver só estas' }).first().click();
        await p.getByText(/^\d+ de 123 em curso$/).waitFor();
        await p.goto(NORMAL + '?raias=sistema');
        await p.getByRole('heading', { name: 'AlfaMatriz' }).waitFor({ state: 'attached' });
        igual(p.erros, [], 'erros');
    },
    async 'detalhe abre pelo card e pelo teclado, e fecha com Esc'() {
        const p = await pagina(NORMAL);
        const card = p.locator('section[data-status=em_desenvolvimento] article').first();
        const id = await card.getAttribute('data-tarefa');
        await card.click();
        const caixa = p.getByRole('dialog');
        await caixa.getByRole('heading', { name: 'Histórico' }).waitFor();
        await caixa.getByText(`#${id}`, { exact: true }).first().waitFor();
        await p.foto('08-detalhe');
        await p.keyboard.press('Escape');
        await caixa.waitFor({ state: 'detached' });
        await card.locator('[data-card-titulo] [role=button]').focus();
        await p.keyboard.press('Enter');
        await caixa.waitFor();
        igual(p.erros, [], 'erros');
    },
    async 'o que muda numa janela aparece na outra sem recarregar'() {
        const url = 'http://127.0.0.1:8142/';
        const a = await pagina(url);
        const b = await pagina(url);
        const retrato = (p) => p.evaluate(() => [...document.querySelectorAll('section[data-status]')].map((c) => [c.dataset.status, [...c.querySelectorAll('article')].map((x) => x.dataset.tarefa)]));
        let mudou = 0;
        for (let i = 0; i < 12; i++) {
            const antes = JSON.stringify(await b.evaluate(() => document.querySelector('main').innerText));
            await a.getByRole('button', { name: 'Simular alguém mexendo' }).click();
            await b.waitForTimeout(700);
            if (JSON.stringify(await b.evaluate(() => document.querySelector('main').innerText)) !== antes) mudou++;
            if (i === 0) await b.foto('09-ao-vivo-na-outra-janela');
            // O cartão que muda de coluna fica nas duas enquanto desliza: com a máquina cheia, passa dos 700 ms.
            for (let n = 0; n < 40 && JSON.stringify(await retrato(b)) !== JSON.stringify(await retrato(a)); n++) await b.waitForTimeout(100);
            igual(await retrato(b), await retrato(a), `janelas iguais na rodada ${i}`);
        }
        certo(mudou >= 8, `só ${mudou} de 12 mudanças apareceram na outra janela`);
        igual([...a.erros, ...b.erros], [], 'erros');
    },
    async 'servidor cai, a tela avisa e se acerta sozinha quando ele volta'() {
        const p = await (async () => { servidores.push(await subir(8143)); return pagina('http://127.0.0.1:8143/'); })();
        servidores.at(-1).kill('SIGKILL');
        await p.getByText('Sem conexão. Religando…').waitFor();
        await p.foto('10-sem-conexao');
        servidores.push(await subir(8143));
        await p.getByText('Sem conexão. Religando…').waitFor({ state: 'detached', timeout: 20_000 });
    },
    async 'carregando e erro, com tentar de novo'() {
        const contexto = await navegador.newContext({ viewport: COMPUTADOR });
        const p = await contexto.newPage();
        let modo = 'preso';
        const presos = [];
        await p.route('**/api/quadro', (r) => (modo === 'preso' ? presos.push(r) : modo === 'erro' ? r.fulfill({ status: 503 }) : r.continue()));
        await p.goto(NORMAL, { waitUntil: 'commit' });
        await p.getByText('Carregando o quadro…').waitFor();
        await p.screenshot({ path: `${prints}/11-carregando.png` });
        modo = 'erro';
        for (const r of presos) await r.fulfill({ status: 503 });
        await p.getByText('Não consegui carregar o quadro.').waitFor();
        await p.screenshot({ path: `${prints}/12-erro.png` });
        modo = 'normal';
        await p.getByRole('button', { name: 'Tentar de novo' }).click();
        await p.locator('article').first().waitFor();
    },
    async 'celular: uma etapa por vez, sem vazar'() {
        const p = await pagina(NORMAL, { viewport: CELULAR });
        await p.foto('13-celular-escuro');
        await p.semVazar('celular');
        igual(await p.locator('section[data-status]:visible').count(), 1, 'colunas à vista');
        await p.goto(NORMAL + '?busca=zzzz');
        await p.getByText('Nenhuma tarefa em curso com “zzzz”.').waitFor();
        await p.goto(NORMAL + '?busca=avisar+o+suporte');
        const linhas = await p.locator('[data-busca-e-filtros]').boundingBox();
        await p.locator('[data-filtro=mais]').click();
        await p.locator('[data-secao=responsavel]').waitFor(); await p.locator('[data-secao=raias]').waitFor({ state: 'attached' });
        await p.semVazar('celular com os filtros abertos');
        await p.foto('13-celular-filtros');
        await p.keyboard.press('Escape');
        await p.locator('[data-secao]').first().waitFor({ state: 'detached' });
        await p.locator('[data-tirar-filtro=busca]').click();
        certo((await p.locator('[data-busca-e-filtros]').boundingBox()).height < 110, `no celular os filtros cabem em duas linhas (com a busca aplicada: ${linhas.height}px)`);
        await p.getByLabel('Buscar tarefas').fill('suporte');
        await p.locator('[data-resultado]').first().waitFor();
        certo((await p.getByLabel('Buscar tarefas').boundingBox()).width > 150, 'a etiqueta não espreme o campo');
        await p.semVazar('celular com a lista da busca');
        await p.getByText('Procurando nas conversas').waitFor({ state: 'detached' });
        igual(await p.locator('[data-resultado]:not(:has(mark)):not(:has-text("Achado"))').count(), 0, 'achado no resumo também se explica');
        await p.foto('13-celular-busca');
        await p.keyboard.press('Escape');
        await p.goto(NORMAL + '?busca=avisar+o+suporte');
        await p.getByRole('button', { name: /^Em revisão 0/ }).click();
        await p.getByText('Nada no recorte').locator('visible=true').waitFor();
        certo((await p.locator('section[data-status]:visible').boundingBox()).width > 300, 'coluna vazia virou uma tira no celular');
        await p.goto(NORMAL);
        await p.getByRole('button', { name: /^Em revisão/ }).click();
        await p.locator('section[data-status=em_revisao]').waitFor();
        await p.locator('section[data-status=em_revisao] article').first().click();
        await p.getByRole('dialog').getByRole('heading', { name: 'Histórico' }).waitFor();
        await p.foto('14-celular-detalhe');
        igual(p.erros, [], 'erros');
    },
    async 'pior caso no computador e no celular'() {
        for (const [nome, viewport, claro] of [['15-pior-computador', COMPUTADOR, false], ['16-pior-celular', CELULAR, true]]) {
            const p = await pagina(PIOR, { viewport, claro });
            await p.foto(nome);
            await p.semVazar(nome);
            const vazam = await p.locator('article:visible').evaluateAll((l) => l.filter((e) => e.scrollWidth > e.clientWidth + 1).map((e) => e.dataset.tarefa));
            igual(vazam, [], `${nome}: cards com conteúdo para fora`);
            const titulos = await p.locator('[data-card-titulo]:visible').evaluateAll((l) => Math.max(...l.map((e) => e.clientHeight)));
            certo(titulos <= 58, `${nome}: título com ${titulos}px, mais de três linhas`);
            await p.locator('article:visible [data-card-titulo]').first().click({ position: { x: 5, y: 5 } });
            await p.getByRole('dialog').getByRole('heading', { name: 'Histórico' }).waitFor();
            await p.foto(`${nome}-detalhe`);
            igual(p.erros, [], 'erros');
        }
    },
    async 'agenda: semana, mês, lista, dia e janela'() {
        const p = await pagina(NORMAL);
        await p.goto(NORMAL + 'agenda');
        const semana = p.locator('[data-semana]');
        await semana.locator('[data-compromisso]').first().waitFor();
        await p.locator('[data-agora]').waitFor({ state: 'attached' });
        await p.foto('20-agenda-semana');
        await p.semVazar('semana');
        // Bloco nenhum passa da coluna, e os que se cruzam não se tapam.
        const tapados = await p.locator('[data-horas]').evaluateAll((l) => l.flatMap((d) => {
            const r = [...d.querySelectorAll('[data-compromisso]')].map((b) => b.getBoundingClientRect());
            return r.flatMap((a, i) => r.slice(i + 1).filter((b) => a.left < b.right - 1 && b.left < a.right - 1 && a.top < b.bottom - 2 && b.top < a.bottom - 2).map(() => d.dataset.horas));
        }));
        igual(tapados, [], 'compromissos um em cima do outro');
        await semana.locator('[data-compromisso]').first().click();
        await p.getByRole('dialog').getByRole('heading', { name: 'Editar compromisso' }).waitFor();
        await p.foto('21-agenda-janela');
        await p.keyboard.press('Escape');
        await p.getByRole('dialog').waitFor({ state: 'detached' });
        await p.getByRole('button', { name: 'Mês', exact: true }).click();
        await p.locator('[data-mes]').waitFor();
        await p.foto('22-agenda-mes');
        igual(await p.locator('[data-mes] [data-dia]').count(), 42, 'dias do mês');
        await p.locator('[data-mes] [data-dia]').filter({ has: p.locator('[aria-current=date]') }).click({ position: { x: 60, y: 8 } });
        await p.getByRole('dialog').getByRole('heading', { name: /^Hoje/ }).waitFor();
        await p.waitForTimeout(200);
        await p.foto('23-agenda-dia');
        await p.keyboard.press('Escape');
        await p.getByRole('button', { name: 'Lista', exact: true }).click();
        // Dia sem nada não aparece, e no domingo a demonstração não tem nada hoje: vale o primeiro dia com compromisso.
        const primeiro = p.locator('[data-lista-da-agenda] section').filter({ has: p.getByRole('heading', { name: /^(Hoje|Amanhã|\S+, \d+ de )/ }) }).first();
        await primeiro.locator('h3 + div > *').first().waitFor();
        await p.foto('24-agenda-lista');
        // O "voltar" do navegador desfaz cada passo.
        await p.goBack();
        await p.locator('[data-mes]').waitFor();
        await p.goBack();
        await semana.waitFor();
        igual(p.erros, [], 'erros');
    },
    async 'agenda no claro, no celular e no pior caso'() {
        const claro = await pagina(NORMAL, { claro: true });
        for (const v of ['semana', 'mes', 'lista']) {
            await claro.goto(`${NORMAL}agenda?visao=${v}`);
            await claro.locator('[data-compromisso], [data-item]').first().waitFor();
            await claro.foto(`25-agenda-claro-${v}`);
        }
        await claro.getByRole('button', { name: '+ Novo compromisso' }).click();
        await claro.getByRole('dialog').waitFor();
        await claro.foto('25-agenda-claro-janela');
        const c = await pagina(NORMAL, { viewport: CELULAR });
        await c.goto(NORMAL + 'agenda');
        await c.locator('[data-lista-da-agenda] [data-item]').first().waitFor();
        await c.foto('26-agenda-celular-lista');
        await c.semVazar('lista no celular');
        await c.getByRole('button', { name: '+ Novo compromisso' }).click();
        await c.getByRole('dialog').waitFor();
        await c.foto('26-agenda-celular-janela');
        await c.keyboard.press('Escape');
        for (const v of ['Mês', 'Semana']) {
            await c.getByRole('button', { name: v, exact: true }).click();
            await c.locator(v === 'Mês' ? '[data-mes]' : '[data-semana]').waitFor();
            await c.waitForTimeout(150);
            await c.foto(`26-agenda-celular-${v === 'Mês' ? 'mes' : 'semana'}`);
            await c.semVazar(`${v} no celular`);
        }
        igual([...claro.erros, ...c.erros], [], 'erros');
        for (const [nome, viewport] of [['computador', COMPUTADOR], ['celular', CELULAR]]) {
            const p = await pagina(PIOR, { viewport });
            for (const v of ['semana', 'mes', 'lista']) {
                await p.goto(`${PIOR}agenda?visao=${v}`);
                await p.locator('[data-semana], [data-mes], [data-lista-da-agenda]').waitFor();
                await p.waitForTimeout(150);
                await p.foto(`27-agenda-pior-${nome}-${v}`);
                await p.semVazar(`pior caso ${nome} ${v}`);
            }
            await p.locator('[data-item^=c]').first().click();
            await p.getByRole('dialog').waitFor();
            await p.foto(`27-agenda-pior-${nome}-janela`);
            igual(p.erros, [], 'erros');
        }
    },
    async 'monitor: as sete telas, os filtros e o voltar do navegador'() {
        const p = await pagina(NORMAL);
        const ler = (onde) => fetch(`${NORMAL}api/monitor/${onde}`).then((r) => r.json());
        const painel = (nome) => p.getByRole('region', { name: nome, exact: true });
        const linhas = (nome) => p.locator(`[data-tabela="${nome}"] tbody tr`);
        await p.goto(NORMAL + 'monitor');
        await painel('Atenção').waitFor();
        const { visao: { dados: g }, hostinger } = await ler('geral');
        igual(await linhas('Atenção').count(), g.atencao.length, 'pontos de atenção');
        igual(await linhas('Disponibilidade dos sistemas').count(), g.disponibilidade.length, 'sistemas');
        igual(await linhas('Hostinger').count(), hostinger.dados.assinaturas.length + hostinger.dados.dominios.length, 'assinaturas');
        const dias = await linhas('Hostinger').locator('td:nth-child(4)').allInnerTexts();
        const numeros = dias.map((t) => Number(/em (\d+)/.exec(t)[1]));
        igual(numeros, [...numeros].sort((a, b) => a - b), 'o que vence primeiro vem primeiro');
        await p.foto('30-monitor-geral');
        await p.locator('[data-corpo-do-monitor]').evaluate((e) => e.scrollTo(0, e.scrollHeight));
        await p.foto('30-monitor-geral-fim');

        await p.getByRole('link', { name: 'Ver servidor ›' }).first().click();
        await p.getByRole('heading', { level: 1, name: g.servidores[0].nome }).waitFor();
        await painel('Última hora').waitFor();
        certo(p.url().endsWith(`/monitor?servidor=${g.servidores[0].slug}`), 'endereço do servidor');
        const grafico = await painel('Última hora').locator('svg').boundingBox();
        await p.mouse.move(grafico.x + grafico.width / 2, grafico.y + 60);
        await painel('Última hora').getByText(/^\d\d:\d\d$/).first().waitFor();
        await p.foto('31-monitor-servidor');
        await p.goBack();
        await painel('Atenção').waitFor();

        const nav = p.getByRole('navigation', { name: 'Monitor' });
        await nav.getByRole('link', { name: 'Acesso' }).click();
        await p.getByRole('group', { name: 'Sistema' }).getByRole('button', { name: 'AlfaGym' }).click();
        await p.locator('[data-cliente^="AlfaGym:"]').first().waitFor();
        const { dados: { fontes: [f] } } = await ler('acesso?fonte=AlfaGym');
        igual(await p.locator('[data-cliente]').count(), f.clientes.length, 'clientes no AlfaGym');
        await p.foto('32-monitor-acesso');
        const mostrar = p.getByRole('button', { name: /^Mostrar \d+/ }).first();
        const dono = p.locator(`[data-cliente="${await mostrar.evaluate((e) => e.closest('[data-cliente]').dataset.cliente)}"]`);
        igual(await dono.locator('table').count(), 0, 'parado começa recolhido');
        await mostrar.click();
        await dono.locator('table').waitFor();
        // A atualização não desfaz o que a pessoa abriu.
        await Promise.all([p.waitForResponse(/api\/monitor\/acesso/), p.getByRole('button', { name: 'Atualizar' }).click()]);
        igual(await dono.locator('table').count(), 1, 'continua aberto');
        const aparelho = f.clientes[0].aparelhos[0];
        await p.getByRole('searchbox').fill(aparelho.ip);
        await p.waitForFunction((ip) => [...document.querySelectorAll('[data-tabela=aparelhos] tbody tr')].every((t) => t.textContent.includes(ip)), aparelho.ip);
        igual(await p.locator('[data-tabela=aparelhos] tbody tr').count(), f.clientes.flatMap((c) => c.aparelhos).filter((a) => a.ip.includes(aparelho.ip)).length, 'busca por IP');
        certo(p.url().includes(`busca=${aparelho.ip}`), 'busca no endereço');
        await p.getByRole('searchbox').fill('nada disso');
        await p.getByText('Nenhum aparelho com “nada disso” no AlfaGym.').waitFor();
        await p.getByRole('searchbox').press('Escape');
        await p.getByRole('group', { name: 'Situação' }).getByRole('button', { name: 'Offline' }).click();
        await p.reload();
        await p.locator('[data-cliente]').first().waitFor();
        igual(await p.getByRole('group', { name: 'Situação' }).getByRole('button', { name: 'Offline' }).getAttribute('aria-pressed'), 'true', 'filtro depois do F5');

        await nav.getByRole('link', { name: 'Clientes' }).click();
        await linhas('Clientes').first().waitFor();
        const situacoes = await linhas('Clientes').locator('td:nth-child(2)').allInnerTexts();
        const peso = situacoes.map((s) => ['Crítico', 'Atenção', 'Ok'].indexOf(s.trim()));
        igual(peso, [...peso].sort(), 'o pior vem primeiro');
        await p.foto('33-monitor-clientes');
        await linhas('Clientes').first().getByRole('link').click();
        await painel('Acessos por dia').waitFor();
        igual(await p.locator('[data-dia]').count(), 30, 'dias no gráfico');
        await p.foto('34-monitor-cliente');
        await p.getByRole('navigation', { name: 'Caminho' }).getByRole('link', { name: 'Clientes' }).click();
        await linhas('Clientes').first().waitFor();

        await nav.getByRole('link', { name: 'Incidentes' }).click();
        await painel('Em aberto').waitFor();
        await p.foto('35-monitor-incidentes');
        await p.getByRole('button', { name: 'Histórico' }).click();
        await p.getByRole('button', { name: '30 dias' }).click();
        await painel('Histórico').waitFor();
        await p.waitForFunction(() => !document.querySelector('[data-corpo-do-monitor][aria-busy=true]'));
        const { dados: { incidentes } } = await ler('incidentes?estado=historico&dias=30');
        igual(await linhas('Incidentes').count(), Math.min(50, incidentes.length), 'incidentes da página');
        await p.getByRole('button', { name: 'Por cliente' }).click();
        await p.foto('35-monitor-incidentes-por-cliente');
        await p.getByRole('button', { name: 'Alertas recebidos' }).click();
        await painel('Fora agora').waitFor();
        await p.foto('36-monitor-alertas');
        await p.getByLabel('Tipo').selectOption('metric');
        await p.waitForFunction(() => location.search.includes('kind=metric') && !document.querySelector('[aria-busy=true]'));
        certo((await linhas('Histórico').allInnerTexts()).every((t) => /Servidor|Nenhum evento/.test(t)), 'só alertas de servidor');

        await nav.getByRole('link', { name: 'Relatórios' }).click();
        await painel('Servidores').waitFor();
        await p.getByRole('button', { name: '7 dias' }).click();
        await painel('Recomendações').waitFor();
        await p.foto('37-monitor-relatorio');
        await p.locator('[data-corpo-do-monitor]').evaluate((e) => e.scrollTo(0, e.scrollHeight));
        await p.foto('37-monitor-relatorio-fim');
        igual(p.erros, [], 'erros');
        // Quem veio de fora com um nome que não existe lê uma frase, e tem como sair.
        await p.goto(NORMAL + 'monitor?servidor=nenhum');
        await p.getByText('O AlfaMonitor não conhece este servidor.').waitFor();
        await p.foto('38-monitor-nao-existe');
    },
    async 'monitor no claro, no celular e no pior caso'() {
        const g = await (await fetch(`${NORMAL}api/monitor/geral`)).json();
        const cliente = (await (await fetch(`${NORMAL}api/monitor/clientes`)).json()).dados.clientes[0].acesso[0];
        const telas = { geral: '', servidor: `?servidor=${g.visao.dados.servidores[0].slug}`, acesso: '?ver=acesso&fonte=AlfaGym', clientes: '?ver=clientes', cliente: `?cliente=${cliente.fonte}:${cliente.cliente_id}`,
            incidentes: '?ver=incidentes&estado=historico&dias=30', alertas: '?ver=incidentes&origem=alertas', relatorio: '?ver=relatorios&janela=7d' };
        await Promise.all([['claro', NORMAL, { claro: true }], ['celular', NORMAL, { viewport: CELULAR }], ['pior', PIOR, {}], ['pior-celular', PIOR, { viewport: CELULAR, claro: true }], ['meio', PIOR, { viewport: { width: 900, height: 1000 } }]].map(async ([modo, base, opcoes]) => {
            const p = await pagina(base, opcoes);
            for (const [nome, onde] of Object.entries(telas)) {
                await p.goto(`${base}monitor${onde}`);
                await p.locator('[data-numeros], [data-tabela]').first().waitFor();
                await p.waitForTimeout(100);
                await p.screenshot({ path: `${prints}/39-monitor-${modo}-${nome}.png`, fullPage: modo.includes('celular') });
                await p.semVazar(`${modo} ${nome}`);
            }
            igual(p.erros, [], `erros (${modo})`);
        }));
    },
    async 'manutenção: filtros, mensagem inteira, changelog e o voltar do navegador'() {
        const p = await pagina(NORMAL);
        const ler = (onde) => fetch(`${NORMAL}api/manutencao/${onde}`).then((r) => r.json());
        await p.goto(NORMAL + 'manutencao');
        const nav = p.getByRole('navigation', { name: 'Manutenção' });
        await nav.waitFor();
        const e = await ler('erros');
        await p.locator('[data-erro]').first().waitFor();
        igual(await p.locator('[data-erro]').count(), e.erros.length, 'erros');
        igual(await p.locator('[data-regra]').count(), e.regras.length, 'regras');
        certo((await p.locator('[data-em-paz]').textContent()).includes('AlfaMatriz'), 'ligado e sem erro');
        await p.semVazar('erros');
        igual((await p.locator('h1').innerText()).replace(/\s/g, ' '), 'Manutenção e atualizações', 'título');
        await p.foto('40-manutencao-erros');
        const primeiro = p.locator('[data-erro]').first();
        await primeiro.getByRole('button').first().click();
        await primeiro.locator('[data-mensagem]').waitFor();
        await p.foto('41-manutencao-mensagem');
        await p.getByRole('button', { name: /^O que o vigia ignora/ }).click();
        await p.waitForTimeout(500);
        await p.foto('42-manutencao-regras');
        await p.getByRole('group', { name: 'Situação' }).getByRole('button', { name: 'Ignorados' }).click();
        const calados = (await ler('erros?situacao=ignorados')).erros;
        await p.waitForFunction((n) => document.querySelectorAll('[data-erro]').length === n, calados.length);
        await p.locator('[data-erro]').getByRole('button', { name: 'Voltar a vigiar' }).first().click();
        await p.getByRole('dialog').getByText(/cala \d+ erros?/).waitFor();
        await p.foto('43-manutencao-voltar-a-vigiar');
        await p.keyboard.press('Escape');
        await p.getByRole('group', { name: 'Sistema' }).getByRole('button').nth(1).click();
        await p.waitForFunction(() => /sistema=\d+/.test(location.search) && /situacao=ignorados/.test(location.search));
        await p.getByRole('group', { name: 'Sistema' }).getByRole('button').nth(1).click();
        await p.waitForFunction(() => !/sistema=/.test(location.search));
        await p.waitForFunction((n) => document.querySelectorAll('[data-erro]').length === n, calados.length);
        await nav.getByRole('link', { name: 'Atualizações' }).click();
        await p.locator('[data-atualizacao]').first().waitFor();
        igual(await p.locator('[data-atualizacao]').count(), 15, 'atualizações por página');
        await p.foto('44-manutencao-atualizacoes');
        await p.locator('[data-atualizacao]').first().getByRole('button', { name: /^Ver o changelog/ }).click();
        const texto = await p.locator('[data-changelog]').innerText();
        certo(!/<b>|&amp;|<code>/.test(texto) && texto.includes('R$ 1.000 & menor') && texto.includes('central de ajuda (https://exemplo.com.br/ajuda)'), texto);
        await p.foto('45-manutencao-changelog');
        await p.getByRole('button', { name: 'Próxima página' }).click();
        await p.waitForFunction(() => /pagina=2/.test(location.search));
        await p.goBack();
        await nav.getByRole('link', { name: 'Programadas' }).click();
        await p.locator('[data-janela]').first().waitFor();
        await p.foto('46-manutencao-programadas');
        await p.getByRole('link', { name: 'Abrir na Agenda' }).first().click();
        await p.locator('[data-semana]').waitFor();
        await p.goBack();
        await p.locator('[data-janela]').first().waitFor();
        await p.getByRole('button', { name: 'Marcar janela' }).click();
        await p.getByRole('dialog').waitFor();
        await p.foto('47-manutencao-marcar');
        igual(p.erros, [], 'erros');
    },
    async 'manutenção no claro, no celular e no pior caso'() {
        await Promise.all([['claro', NORMAL, { claro: true }], ['celular', NORMAL, { viewport: CELULAR }], ['pior', PIOR, {}], ['pior-celular', PIOR, { viewport: CELULAR, claro: true }], ['meio', PIOR, { viewport: { width: 900, height: 1000 } }]].map(async ([modo, base, opcoes]) => {
            const p = await pagina(base, opcoes);
            for (const [aba, pronto] of [['erros', '[data-erro]'], ['atualizacoes', '[data-atualizacao]'], ['programadas', '[data-janela]']]) {
                await p.goto(`${base}manutencao?aba=${aba}`);
                await p.locator(pronto).first().waitFor();
                if (aba === 'erros') await p.locator('[data-erro]').nth(1).getByRole('button').first().click();
                if (aba === 'atualizacoes') await p.locator('[data-atualizacao]').nth(1).getByRole('button', { name: /changelog/ }).click();
                await p.waitForTimeout(100);
                await p.screenshot({ path: `${prints}/48-manutencao-${modo}-${aba}.png` });
                await p.semVazar(`${modo} ${aba}`);
            }
            igual(p.erros, [], `erros (${modo})`);
        }));
    },
    async 'funil: colunas, números, filtros, painel e tela cheia'() {
        const p = await pagina(NORMAL + 'funil');
        const f = await (await fetch(NORMAL + 'api/funil')).json();
        const colunas = () => p.locator('section[data-estagio]').evaluateAll((l) => l.map((e) => e.dataset.estagio));
        igual(await colunas(), f.estagios.map((e) => e.chave), 'colunas');
        igual(await p.locator('article[data-lead]').count(), f.leads.length, 'cards');
        await p.getByText(`${f.leads.length} leads`, { exact: true }).waitFor();
        igual(await p.title(), 'Funil de Vendas', 'título da aba');
        const ganhos = f.leads.filter((l) => l.estagio === 'cliente_ativo').length;
        certo((await p.locator('[data-numeros]').innerText()).includes(`${Math.round((ganhos / f.leads.length) * 100)}%`), 'taxa de conversão');
        await p.semVazar('funil');
        await p.foto('50-funil');
        // Uma escolha de cada filtro, e o endereço guarda.
        await p.getByRole('button', { name: /^Frios/ }).click();
        const frios = f.leads.filter((l) => !['cliente_ativo', 'perdido'].includes(l.estagio) && Date.now() / 1000 - l.desde >= 15 * 86400).length;
        igual(await p.locator('article[data-lead]').count(), frios, 'frios');
        await p.locator('[data-filtro=revenda]').click();
        await p.foto('51-funil-filtro-revenda');
        await p.locator('[data-secao=revenda]').getByRole('button', { name: /^Venda direta/ }).click();
        await p.waitForFunction(() => /temperatura=frio/.test(location.search) && /revenda=direta/.test(location.search));
        await p.reload();
        await p.getByText(new RegExp(`^\\d+ de ${f.leads.length} leads$`)).waitFor();
        await p.getByRole('button', { name: 'Limpar', exact: true }).click();
        await p.locator('[data-filtro=mais]').click();
        await p.foto('52-funil-mais-filtros');
        await p.keyboard.press('Escape');
        await p.locator('[data-filtro=periodo]').click();
        await p.locator('[data-secao=periodo]').getByRole('button', { name: 'Escolher as datas' }).click();
        await p.getByLabel('Entraram de').fill('2020-01-01');
        await p.waitForFunction(() => /periodo_de=2020-01-01/.test(location.search));
        igual(await p.locator('article[data-lead]').count(), f.leads.length, 'desde 2020 cabem todos');
        await p.foto('53-funil-datas');
        await p.getByRole('button', { name: 'Limpar', exact: true }).click();
        await p.keyboard.press('/');
        await p.keyboard.type('gerente nao existe');
        await p.locator('[data-nada-achado]').waitFor();
        await p.foto('54-funil-nada-achado');
        await p.keyboard.press('Escape');
        // Sem acento, e pelo que o card não mostra.
        const comObs = f.leads.find((l) => l.observacoes?.includes('indicação'));
        await p.keyboard.type('indicacao de um cliente');
        await p.locator(`article[data-lead="${comObs.id}"]`).waitFor();
        await p.getByRole('button', { name: 'Limpar a busca' }).click();
        const l = f.leads.find((x) => x.comentarios > 1 && x.anexos && x.proximo_passo && x.sistema);
        await p.locator(`article[data-lead="${l.id}"]`).click();
        await p.getByRole('dialog').getByText('Conversa', { exact: false }).first().waitFor();
        await p.waitForFunction((id) => new URLSearchParams(location.search).get('lead') === String(id), l.id);
        await p.waitForTimeout(150);
        await p.foto('55-funil-painel');
        await p.locator('[data-corpo-do-lead]').evaluate((e) => e.scrollTo(0, 9999));
        await p.foto('56-funil-painel-fim');
        await p.getByRole('dialog').getByRole('button', { name: 'Mover', exact: true }).click();
        await p.foto('57-funil-painel-mover');
        await p.getByRole('dialog').getByRole('button', { name: 'Perdido' }).click();
        await p.getByRole('dialog', { name: 'Motivo da perda' }).waitFor();
        await p.foto('58-funil-motivo');
        await p.keyboard.press('Escape');
        await p.getByRole('dialog', { name: 'Motivo da perda' }).waitFor({ state: 'detached' });
        await p.keyboard.press('Escape');
        await p.getByRole('dialog').waitFor({ state: 'detached' });
        await p.getByRole('button', { name: '+ Novo lead' }).click();
        await p.getByLabel('Nome da empresa ou pessoa').fill(l.nome.toUpperCase());
        await p.getByText(/^Já existe um lead com este nome/).waitFor();
        await p.getByLabel('Valor estimado, em reais').fill('mil');
        await p.getByText('Escreva assim: 1.500 ou 1.500,50.').waitFor();
        await p.foto('59-funil-novo');
        await p.keyboard.press('Escape');
        await p.getByText('Fechar perde o que você escreveu.').waitFor();
        await p.getByRole('button', { name: 'Descartar' }).click();
        await p.getByRole('button', { name: 'Tela cheia' }).click();
        await p.waitForTimeout(100);
        await p.foto('60-funil-tela-cheia');
        await p.keyboard.press('Escape');
        igual(await p.evaluate(() => document.documentElement.hasAttribute('data-tela-cheia')), false, 'saiu da tela cheia');
        igual(p.erros, [], 'erros');
    },
    async 'funil no claro, no celular, no pior caso, carregando e com erro'() {
        await Promise.all([['claro', NORMAL, { claro: true }], ['celular', NORMAL, { viewport: CELULAR }], ['pior', PIOR, {}], ['pior-celular', PIOR, { viewport: CELULAR, claro: true }], ['meio', PIOR, { viewport: { width: 900, height: 1000 } }]].map(async ([modo, base, opcoes]) => {
            const p = await pagina(base + 'funil', opcoes);
            await p.screenshot({ path: `${prints}/61-funil-${modo}.png` });
            await p.semVazar(modo);
            const sobra = await p.locator('article[data-lead]').evaluateAll((l) => l.filter((e) => e.scrollWidth > e.clientWidth + 1).length);
            igual(sobra, 0, `cards com texto vazando (${modo})`);
            const primeiro = p.locator('article[data-lead]:visible').first();
            await primeiro.getByRole('button', { name: /^Mover/ }).click();
            await p.waitForTimeout(400);
            await p.screenshot({ path: `${prints}/62-funil-${modo}-mover.png` });
            await primeiro.getByRole('button', { name: /^Mover/ }).click();
            await primeiro.locator('h3').click();
            await p.getByRole('dialog').getByRole('heading', { name: /^Conversa/ }).waitFor();
            await p.waitForTimeout(100);
            await p.screenshot({ path: `${prints}/63-funil-${modo}-painel.png` });
            const largo = await p.locator('[data-corpo-do-lead]').evaluate((e) => e.scrollWidth - e.clientWidth);
            certo(largo <= 0, `painel passa ${largo}px (${modo})`);
            await p.keyboard.press('Escape');
            await p.getByRole('button', { name: '+ Novo lead' }).click();
            await p.screenshot({ path: `${prints}/64-funil-${modo}-novo.png` });
            igual(p.erros, [], `erros (${modo})`);
        }));
        const p = await pagina(NORMAL + 'funil');
        let soltar;
        await p.route('**/api/funil', async (r) => { await new Promise((ok) => (soltar = ok)); await r.abort(); });
        await p.reload();
        await p.getByText('Carregando o funil…').waitFor();
        await p.foto('65-funil-carregando');
        soltar();
        await p.getByText('Não consegui abrir o funil.').waitFor();
        await p.foto('66-funil-erro');
        await p.unroute('**/api/funil');
        await p.route('**/api/funil', async (r) => { const v = await r.fetch(); r.fulfill({ json: { ...await v.json(), leads: [] } }); });
        await p.getByRole('button', { name: 'Tentar de novo' }).click();
        await p.getByText('Nenhum lead cadastrado').waitFor();
        await p.foto('67-funil-vazio');
    },
    async 'revendas e clientes: abas, números, filtros e ordem'() {
        const p = await pagina(NORMAL + 'revendas');
        const d = await (await fetch(NORMAL + 'api/carteira')).json();
        const ids = (tipo) => p.locator(`tr[data-${tipo}]`).evaluateAll((l, t) => l.map((e) => Number(e.dataset[t])), tipo);
        const usa = (c) => c.sistemas.filter((u) => u.ativo || u.licenca === 'pendente');
        igual(await p.title(), 'Revendas e clientes', 'título da aba');
        await p.getByText(`${d.revendas.length} revendas`, { exact: true }).first().waitFor();
        igual((await ids('revenda')).length, d.revendas.length, 'revendas');
        igual((await ids('revenda'))[0], [...d.revendas].sort((a, b) => b.mensal - a.mensal)[0].id, 'começa pela maior receita');
        await p.semVazar('revendas');
        await p.foto('68-revendas');
        await p.getByRole('button', { name: 'Nome', exact: true }).click();
        igual(await ids('revenda'), [...d.revendas].sort((a, b) => a.nome.localeCompare(b.nome, 'pt-BR')).map((r) => r.id), 'por nome');
        await p.getByRole('button', { name: 'Inativas' }).click();
        igual((await ids('revenda')).sort(), d.revendas.filter((r) => !r.ativo).map((r) => r.id).sort(), 'inativas');
        await p.getByRole('button', { name: 'Limpar', exact: true }).click();
        // O número de clientes leva à lista já filtrada.
        const r = d.revendas.find((x) => x.clientes > 1);
        await p.getByRole('button', { name: `Ver os clientes de ${r.nome}` }).click();
        await p.waitForFunction((id) => new URLSearchParams(location.search).get('revenda') === String(id), r.id);
        igual((await ids('cliente')).sort(), d.clientes.filter((c) => c.revenda === r.id).map((c) => c.id).sort(), 'clientes dela');
        await p.getByRole('button', { name: 'Limpar', exact: true }).click();
        igual((await ids('cliente')).length, Math.min(50, d.clientes.length), 'todos os clientes');
        await p.foto('69-clientes');
        await p.locator('[data-corpo-da-carteira]').evaluate((e) => e.scrollTo(0, 99999));
        await p.foto('70-clientes-fim');
        await p.locator('[data-corpo-da-carteira]').evaluate((e) => e.scrollTo(0, 0));

        const vencidas = d.clientes.filter((c) => usa(c).some((u) => u.licenca === 'vencida'));
        await p.getByRole('group', { name: 'Situação da licença' }).getByRole('button', { name: /^Vencidas/ }).click();
        igual((await ids('cliente')).sort(), vencidas.map((c) => c.id).sort(), 'vencidas');
        await p.locator('[data-filtro=sistema]').click();
        await p.foto('71-clientes-filtro-sistema');
        await p.keyboard.press('Escape');
        await p.locator('[data-filtro=mais]').click();
        await p.foto('72-clientes-mais-filtros');
        await p.locator('[data-secao=pagamento]').getByRole('button', { name: /^Atrasado/ }).click();
        const estreito = vencidas.filter((c) => c.pagamento === 'atrasado').length;
        await p.reload().catch(() => {});
        await p.getByText(`${estreito} de ${d.clientes.length} clientes`, { exact: true }).first().waitFor();
        await p.getByRole('button', { name: 'Limpar', exact: true }).click();
        // "Precisam de atenção" é um filtro também.
        await p.getByRole('button', { name: /Precisam de atenção/ }).click();
        await p.waitForFunction(() => /licenca=atencao/.test(location.search));
        await p.foto('73-clientes-atencao');
        await p.getByRole('button', { name: /Precisam de atenção/ }).click();

        // CNPJ colado com pontos ou digitado sem eles acha o mesmo.
        const doc = d.clientes.find((c) => c.documento?.replace(/\D/g, '').length === 14);
        for (const t of [doc.documento.replace(/\D/g, ''), doc.documento.replace(/\D/g, '').replace(/(..)(...)(...)(....)(..)/, '$1.$2.$3/$4-$5')]) {
            await p.keyboard.press('/');
            await p.keyboard.type(t);
            igual(await ids('cliente'), [doc.id], `busca por ${t}`);
            await p.keyboard.press('Escape');
        }
        await p.keyboard.type('nao existe este nome');
        await p.locator('[data-nada-achado]').waitFor();
        await p.foto('74-clientes-nada-achado');
        igual(p.erros, [], 'erros');
    },
    async 'revendas e clientes: painéis e janelas de cadastro'() {
        const d = await (await fetch(NORMAL + 'api/carteira')).json();
        const c = d.clientes.filter((x) => x.contrato && x.ativo).sort((a, b) => b.sistemas.length - a.sistemas.length)[0];
        const p = await pagina(`${NORMAL}revendas?aba=clientes`);
        await p.locator(`tr[data-cliente="${c.id}"]`).getByRole('button').first().click();
        const painel = p.getByRole('dialog');
        await painel.getByRole('heading', { name: 'E-mails' }).waitFor();
        await p.waitForFunction((id) => new URLSearchParams(location.search).get('cliente') === String(id), c.id);
        await p.waitForTimeout(150);
        await p.foto('75-cliente-painel');
        await p.locator('[data-corpo-do-cliente]').evaluate((e) => e.scrollTo(0, 700));
        await p.foto('76-cliente-painel-meio');
        await painel.getByRole('button', { name: 'Incluir telefone' }).click();
        await painel.getByLabel('Novo telefone').fill('27900000000');
        await p.foto('76-cliente-incluir-telefone');
        await p.keyboard.press('Escape');
        igual([await painel.count(), await painel.getByLabel('Novo telefone').count()], [1, 0], 'o Esc fecha só a caixa de incluir');
        await p.locator('[data-corpo-do-cliente]').evaluate((e) => e.scrollTo(0, 99999));
        await p.foto('77-cliente-painel-fim');
        await p.locator('[data-corpo-do-cliente]').evaluate((e) => e.scrollTo(0, 0));
        await painel.getByRole('button', { name: 'Mais ações' }).click();
        await painel.getByRole('button', { name: 'Remover cliente' }).click();
        await painel.getByText(/^O cliente sai da lista/).waitFor();
        await p.foto('78-cliente-remover');
        await p.keyboard.press('Escape');
        igual(await painel.count(), 1, 'o Esc fecha só o menu');
        await p.keyboard.press('Escape');
        await painel.waitFor({ state: 'detached' });

        const comLicenca = d.clientes.find((x) => x.sistemas.some((u) => u.tem_licenca && u.licenca === 'vencendo' && d.produtos.find((q) => q.id === u.sistema)?.licencas));
        const u = comLicenca.sistemas.find((x) => x.licenca === 'vencendo' && x.tem_licenca);
        await p.goto(`${NORMAL}revendas?cliente=${comLicenca.id}`);
        const l = painel.locator(`[data-licenca="${u.sistema}"]`);
        await l.getByRole('button', { name: 'Renovar' }).click();
        await l.getByLabel('Valor, em reais').fill('cem');
        await l.getByText('Escreva assim: 199 ou 199,90.').waitFor();
        await p.waitForTimeout(200);
        await p.foto('79-cliente-renovar');
        await l.getByRole('button', { name: 'Cancelar' }).click();
        await l.getByRole('button', { name: 'Suspender' }).click();
        await p.waitForTimeout(200);
        await p.foto('80-cliente-suspender');
        await p.keyboard.press('Escape');

        // Da ficha da revenda para o cliente dela.
        const r = d.revendas.find((x) => !x.provisionada && x.ativo && d.clientes.some((y) => y.revenda === x.id));
        await p.goto(`${NORMAL}revendas?ver=${r.id}`);
        await painel.getByText('Clientes desta revenda').waitFor();
        await p.waitForTimeout(150);
        await p.foto('81-revenda-painel');
        await painel.getByRole('button', { name: 'Dar acesso' }).click();
        await p.waitForTimeout(200);
        await p.foto('82-revenda-acesso');
        await painel.getByRole('button', { name: 'Cancelar' }).click();
        const dela = d.clientes.find((x) => x.revenda === r.id);
        await painel.getByRole('button', { name: dela.nome }).first().click();
        await p.getByRole('dialog', { name: `Cliente ${dela.nome}` }).waitFor();
        await p.keyboard.press('Escape');

        await p.getByRole('button', { name: 'Novo cliente' }).click();
        await p.foto('83-cliente-novo');
        await p.route('https://brasilapi.com.br/**', (q) => q.fulfill({ json: { razao_social: 'EMPRESA DE TESTE LTDA', nome_fantasia: 'Empresa de Teste', cep: '29100000', municipio: 'VILA VELHA', uf: 'ES', logradouro: 'DAS FLORES', descricao_tipo_de_logradouro: 'RUA', numero: '10', bairro: 'CENTRO', ddd_telefone_1: '2733330000', email: null } }));
        const f = p.getByRole('dialog');
        await f.getByLabel('CNPJ').fill('11222333000181');
        await f.getByLabel('Razão social').focus();
        await p.waitForFunction(() => [...document.querySelectorAll('input')].some((e) => e.value === 'EMPRESA DE TESTE LTDA'));
        await f.getByRole('button', { name: 'Contrato mensal' }).click();
        const admin = d.produtos.find((q) => q.pede_admin);
        const nomes = Object.fromEntries((await (await fetch(NORMAL + 'api/quadro')).json()).sistemas.map((s) => [s.id, s.nome]));
        await f.getByRole('button', { name: nomes[admin.id] }).click();
        await f.getByLabel('Nome de quem administra').waitFor();
        await f.getByRole('button', { name: 'Endereço, nota fiscal e observações' }).click();
        igual([await f.getByLabel('Logradouro').inputValue(), await f.getByLabel('Cidade').inputValue()], ['RUA DAS FLORES', 'VILA VELHA'], 'endereço veio junto');
        await p.waitForTimeout(250);
        await p.setViewportSize({ width: 1440, height: 1700 });
        await p.foto('84-cliente-novo-cheio');
        await p.setViewportSize(COMPUTADOR);
        await f.getByLabel('CNPJ').fill(d.clientes.find((x) => x.documento?.replace(/\D/g, '').length === 14).documento);
        await f.getByText(/^Já é do cliente/).waitFor();
        await p.keyboard.press('Escape');
        await p.getByText('Fechar perde o que você escreveu.').waitFor();
        await p.getByRole('button', { name: 'Descartar' }).click();
        await p.getByRole('navigation', { name: 'Revendas e clientes' }).getByRole('button', { name: /^Revendas/ }).click();
        await p.getByRole('button', { name: 'Nova revenda' }).click();
        await p.getByRole('dialog').getByLabel('Nome da revenda').fill(d.revendas[0].nome.toUpperCase());
        await p.getByText('Já existe uma revenda com este nome.').waitFor();
        await p.foto('85-revenda-nova');
        igual(p.erros, [], 'erros');
    },
    async 'revendas e clientes no claro, no celular, no pior caso, carregando e com erro'() {
        await Promise.all([['claro', NORMAL, { claro: true }], ['celular', NORMAL, { viewport: CELULAR }], ['pior', PIOR, {}], ['pior-celular', PIOR, { viewport: CELULAR, claro: true }], ['meio', PIOR, { viewport: { width: 900, height: 1000 } }]].map(async ([modo, base, opcoes]) => {
            const p = await pagina(base + 'revendas', opcoes);
            const foto = (nome) => p.screenshot({ path: `${prints}/${nome.replace('*', modo)}.png` });
            const cabe = async (onde, corpo) => {
                await p.semVazar(`${onde} (${modo})`);
                const largo = await p.locator(corpo).evaluate((e) => e.scrollWidth - e.clientWidth);
                certo(largo <= 0, `${onde} passa ${largo}px (${modo})`);
            };
            await foto('86-revendas-*');
            await cabe('revendas', '[data-corpo-da-carteira]');
            await p.locator('tr[data-revenda]').first().getByRole('button').first().click();
            await p.locator('[data-corpo-da-revenda]').waitFor();
            await p.waitForTimeout(250);
            await foto('87-revenda-*');
            await cabe('painel da revenda', '[data-corpo-da-revenda]');
            await p.keyboard.press('Escape');
            await p.getByRole('navigation', { name: 'Revendas e clientes' }).getByRole('button', { name: /^Clientes/ }).click();
            await p.waitForTimeout(100);
            await foto('88-clientes-*');
            await cabe('clientes', '[data-corpo-da-carteira]');
            const d = await (await fetch(base + 'api/carteira')).json();
            const cheio = [...d.clientes].sort((a, b) => b.sistemas.length - a.sistemas.length || b.nome.length - a.nome.length)[0];
            await p.goto(`${base}revendas?aba=clientes&cliente=${cheio.id}`);
            await p.getByRole('heading', { name: 'E-mails' }).waitFor();
            await p.waitForTimeout(250);
            await foto('89-cliente-*');
            await cabe('painel do cliente', '[data-corpo-do-cliente]');
            await p.locator('[data-corpo-do-cliente]').evaluate((e) => e.scrollTo(0, 800));
            await foto('90-cliente-*-meio');
            await p.keyboard.press('Escape');
            await p.getByRole('button', { name: 'Novo cliente' }).click();
            await p.waitForTimeout(100);
            await foto('91-cliente-novo-*');
            igual(p.erros, [], `erros (${modo})`);
        }));
        const p = await pagina(NORMAL + 'revendas');
        let soltar;
        await p.route('**/api/carteira', async (r) => { await new Promise((ok) => (soltar = ok)); await r.abort(); });
        await p.reload();
        await p.getByText('Carregando…').waitFor();
        await p.foto('92-carteira-carregando');
        while (!soltar) await p.waitForTimeout(20);
        soltar();
        await p.getByText('Não consegui abrir as revendas e os clientes.').waitFor();
        await p.foto('93-carteira-erro');
        await p.unroute('**/api/carteira');
        await p.route('**/api/carteira', async (r) => { const v = await r.fetch(); r.fulfill({ json: { ...await v.json(), clientes: [], revendas: [], escolhiveis: [] } }); });
        await p.getByRole('button', { name: 'Tentar de novo' }).click();
        await p.getByText('Nenhuma revenda cadastrada').waitFor();
        await p.foto('94-carteira-vazia');
    },
    async 'produtos: números, lista, cartões, internos e links'() {
        const p = await pagina(NORMAL + 'produtos');
        const { sistemas } = await (await fetch(NORMAL + 'api/produtos')).json();
        const vende = sistemas.filter((s) => s.natureza === 'produto').sort((a, b) => b.mensal - a.mensal);
        const ids = () => p.locator('[data-corpo-dos-produtos] [data-produto]').evaluateAll((l) => l.map((e) => Number(e.dataset.produto)));
        igual(await p.title(), 'Produtos', 'título da aba');
        igual((await ids())[0], vende[0].id, 'começa pelo que rende mais');
        igual((await ids()).length, vende.length, 'todos os produtos');
        await p.foto('100-produtos');
        await p.evaluate(() => localStorage.setItem('alfamatriz:produtos-modo', 'cartoes'));
        await p.reload();
        await p.locator('[data-corpo-dos-produtos] [data-produto]').first().waitFor();
        igual(await p.getByRole('button', { name: 'Lista', exact: true }).getAttribute('aria-pressed'), 'true', 'abre na lista, mesmo com cartões guardado pela tela antiga');
        igual(await p.locator('[data-cartoes-dos-produtos]').count(), 0, 'sem cartões ao abrir');
        const semPreco = vende.filter((s) => s.sem_preco);
        await p.getByRole('button', { name: /^Sem preço de atacado/ }).click();
        igual(await ids(), semPreco.map((s) => s.id), 'só os sem preço');
        igual(new URL(p.url()).search, '?so=sem-preco', 'endereço do filtro');
        await p.getByRole('button', { name: 'Ver todos os produtos' }).click();
        await p.getByRole('button', { name: 'Cartões' }).click();
        igual(await p.getByRole('button', { name: 'Cartões' }).getAttribute('aria-pressed'), 'true', 'modo marcado');
        await p.waitForTimeout(250);
        await p.foto('101-produtos-cartoes');
        await p.reload();
        await p.locator('[data-cartoes-dos-produtos]').waitFor();
        await p.getByRole('button', { name: 'Lista', exact: true }).click();
        await p.getByRole('navigation', { name: 'Produtos e sistemas internos' }).getByRole('button', { name: /^Sistemas internos/ }).click();
        igual((await ids()).length, sistemas.filter((s) => s.natureza === 'interno').length, 'internos');
        await p.foto('102-internos');
        const comTarefa = sistemas.find((s) => s.natureza === 'interno' && s.tarefas);
        await p.getByRole('button', { name: `Ver as tarefas de ${comTarefa.nome}` }).click();
        await p.locator('section[data-status]').first().waitFor();
        await p.goto(NORMAL + 'produtos');
        const comCliente = vende.find((s) => s.clientes);
        await p.getByRole('button', { name: `Ver os clientes do ${comCliente.nome}` }).click();
        await p.waitForFunction(() => location.pathname === '/revendas');
        igual(new URL(p.url()).searchParams.get('sistema'), String(comCliente.id), 'clientes deste produto');
        // O link antigo da ficha abre a aba certa.
        await p.goto(`${NORMAL}produtos?ver=${comTarefa.id}`);
        await p.getByRole('dialog', { name: comTarefa.nome }).waitFor();
        await p.keyboard.press('Escape');
        igual(new URL(p.url()).search, '?aba=internos', 'aba do interno');
        await p.semVazar('internos');
        igual(p.erros, [], 'erros');
    },
    async 'produtos: ficha, novo preço e novo cadastro'() {
        const p = await pagina(NORMAL + 'produtos');
        const { sistemas } = await (await fetch(NORMAL + 'api/produtos')).json();
        const s = sistemas.find((x) => x.precos.length > 3);
        await p.getByRole('button', { name: s.nome, exact: true }).click();
        const d = p.getByRole('dialog');
        await d.getByRole('heading', { name: 'Quem mexeu' }).waitFor();
        await d.getByText('mudou o cadastro').waitFor();
        await p.setViewportSize({ width: 1440, height: 2300 });
        await p.waitForTimeout(250);
        await p.foto('103-produto');
        await p.setViewportSize(COMPUTADOR);
        await d.getByRole('button', { name: '+ Novo preço' }).click();
        await d.getByRole('button', { name: 'Os dois' }).click();
        await d.getByLabel('Nome deste preço').fill('Plus');
        await d.getByLabel('Preço por mês, em reais').fill('100');
        await d.getByLabel('Unidades incluídas').fill('5');
        await d.getByLabel('Por unidade a mais, em reais').fill('10,50');
        await d.getByText(/^Exemplo: com 8 .* R\$\s131,50 por mês\.$/).waitFor();
        await d.locator('[data-novo-preco]').scrollIntoViewIfNeeded();
        await p.foto('104-novo-preco');
        await d.getByLabel('Preço por mês, em reais').fill('abc');
        await d.getByText('Escreva assim').waitFor();
        await d.getByRole('button', { name: 'Cancelar' }).click();
        await d.getByRole('button', { name: `Remover ${s.precos[0].nome}` }).click();
        await d.getByText('deixa de ser cobrado').waitFor();
        await p.foto('105-remover-preco');
        await d.getByRole('button', { name: 'Mais ações' }).click();
        await d.getByRole('button', { name: 'Passar para sistemas internos' }).waitFor();
        igual(await d.getByRole('button', { name: 'Passar para sistemas internos' }).isDisabled(), true, 'com preço, não muda de lado');
        await p.foto('106-produto-acoes');
        await p.keyboard.press('Escape');
        await p.keyboard.press('Escape');
        await d.waitFor({ state: 'detached' });

        await p.getByRole('button', { name: 'Novo produto' }).click();
        await d.getByLabel('Nome').fill(s.nome.toLowerCase());
        await d.getByText('Já existe um cadastro com este nome.').waitFor();
        await d.getByRole('button', { name: 'Endereços, chave e identificador' }).click();
        await p.waitForTimeout(250);
        await p.foto('107-produto-novo');
        await d.getByLabel('Arquivo do ícone').setInputFiles({ name: 'x.svg', mimeType: 'image/svg+xml', buffer: Buffer.from('<svg/>') });
        await d.getByText('O ícone precisa ser uma imagem').waitFor();
        await d.getByRole('button', { name: 'Sistema interno' }).click();
        igual(await d.getByLabel('Categoria').count(), 0, 'interno não tem categoria');
        await p.foto('108-interno-novo');
        igual(p.erros, [], 'erros');
    },
    async 'produtos no claro, no celular, no pior caso, carregando e com erro'() {
        await Promise.all([['claro', NORMAL, { claro: true }], ['celular', NORMAL, { viewport: CELULAR }], ['pior', PIOR, {}], ['pior-celular', PIOR, { viewport: CELULAR, claro: true }], ['meio', PIOR, { viewport: { width: 900, height: 1000 } }]].map(async ([modo, base, opcoes]) => {
            const p = await pagina(base + 'produtos', opcoes);
            const foto = (nome) => p.screenshot({ path: `${prints}/${nome.replace('*', modo)}.png` });
            const cabe = async (onde, corpo) => {
                await p.semVazar(`${onde} (${modo})`);
                const largo = await p.locator(corpo).evaluate((e) => e.scrollWidth - e.clientWidth);
                certo(largo <= 0, `${onde} passa ${largo}px (${modo})`);
            };
            await foto('110-produtos-*');
            await cabe('produtos', '[data-corpo-dos-produtos]');
            const invade = await p.locator('[data-tabela] td').evaluateAll((l) => l.filter((e) => e.scrollWidth > e.clientWidth + 1).length);
            igual(invade, 0, `texto por cima da coluna vizinha (${modo})`);
            await p.getByRole('button', { name: 'Cartões' }).click();
            await p.waitForTimeout(250);
            await foto('111-produtos-cartoes-*');
            await cabe('cartões', '[data-corpo-dos-produtos]');
            await p.getByRole('navigation', { name: 'Produtos e sistemas internos' }).getByRole('button', { name: /^Sistemas internos/ }).click();
            await foto('112-internos-*');
            await cabe('internos', '[data-corpo-dos-produtos]');
            const { sistemas } = await (await fetch(base + 'api/produtos')).json();
            await p.goto(`${base}produtos?ver=${sistemas.find((s) => s.precos.length > 3).id}`);
            await p.getByText('mudou o cadastro').waitFor();
            await p.waitForTimeout(250);
            await foto('113-produto-*');
            await cabe('painel do produto', '[data-corpo-do-produto]');
            certo((await p.locator('[data-numeros-do-produto]').boundingBox()).height > 60, `os números da ficha aparecem (${modo})`);
            await p.locator('[data-corpo-do-produto]').evaluate((e) => e.scrollTo(0, 700));
            await foto('114-produto-*-meio');
            await p.locator('[data-corpo-do-produto]').evaluate((e) => e.scrollTo(0, 9999));
            await foto('115-produto-*-fim');
            await p.getByRole('button', { name: '+ Novo preço' }).click();
            await p.waitForTimeout(250);
            await p.locator('[data-novo-preco]').scrollIntoViewIfNeeded();
            await foto('116-novo-preco-*');
            await cabe('novo preço', '[data-corpo-do-produto]');
            await p.keyboard.press('Escape');
            await p.getByRole('button', { name: 'Novo produto' }).click();
            await p.waitForTimeout(100);
            await foto('117-produto-novo-*');
            igual(p.erros, [], `erros (${modo})`);
        }));
        const p = await pagina(NORMAL + 'produtos');
        let soltar;
        await p.route('**/api/produtos', async (r) => { await new Promise((ok) => (soltar = ok)); await r.abort(); });
        await p.reload();
        await p.getByText('Carregando…').waitFor();
        await p.foto('118-produtos-carregando');
        while (!soltar) await p.waitForTimeout(20);
        soltar();
        await p.getByText('Não consegui abrir os produtos.').waitFor();
        await p.foto('119-produtos-erro');
        await p.unroute('**/api/produtos');
        await p.route('**/api/produtos', async (r) => { const v = await r.fetch(); r.fulfill({ json: { ...await v.json(), sistemas: [] } }); });
        await p.getByRole('button', { name: 'Tentar de novo' }).click();
        await p.getByText('Nenhum produto cadastrado').waitFor();
        await p.foto('120-produtos-vazio');
    },
    async 'faturamento: números, meses, escolher e conferir'() {
        const p = await pagina(NORMAL + 'faturamento');
        const d = await (await fetch(NORMAL + 'api/faturamento')).json();
        const abertas = d.revendas.filter((r) => !r.cobranca && r.total > 0);
        const real = (c) => new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL', minimumFractionDigits: c % 100 ? 2 : 0 }).format(c / 100);
        const soma = (l) => l.reduce((n, r) => n + r.total, 0);
        const mes = p.getByRole('combobox', { name: 'Mês do faturamento' });
        igual([await p.title(), await p.locator('h1').innerText()], ['Faturamento', 'Faturamento'], 'título');
        igual(await p.locator('[data-revenda]').count(), d.revendas.length, 'todas as revendas');
        igual(await p.locator('[data-total]').allInnerTexts(), d.revendas.map((r) => (r.total ? real(r.total) : '—')), 'totais');
        certo((await p.locator('[data-numeros]').innerText()).includes(real(soma(d.revendas))), 'total do mês');
        await p.foto('121-faturamento');
        await p.getByRole('region', { name: abertas[0].nome }).getByRole('button', { name: /^Ver os/ }).click();
        await p.locator('[data-clientes]').getByText('Tem contrato').first().waitFor();
        await p.waitForTimeout(250);
        await p.foto('122-faturamento-clientes');
        await p.getByRole('checkbox', { name: `Gerar a cobrança de ${abertas[0].nome}` }).uncheck();
        await p.getByRole('button', { name: `Gerar ${abertas.length - 1} cobranças` }).click();
        const c = p.getByRole('dialog');
        igual(await c.locator('li').getByText(abertas[0].nome).count(), 0, 'a desmarcada não vai');
        certo((await c.innerText()).includes(real(soma(abertas.slice(1)))), 'total da conferência');
        await p.waitForTimeout(250);
        await p.foto('123-faturamento-conferir');
        // A demonstração não grava: a recusa aparece na própria janela.
        await c.getByRole('button', { name: /^Gerar/ }).click();
        await c.getByRole('alert').waitFor();
        await p.keyboard.press('Escape');
        await c.waitFor({ state: 'detached' });
        await p.getByRole('button', { name: 'Marcar todas' }).click();
        await p.getByRole('button', { name: 'Desmarcar todas' }).click();
        igual(await p.getByRole('button', { name: 'Escolha uma revenda' }).isDisabled(), true, 'sem nenhuma, não gera');
        await p.getByRole('button', { name: /^Clientes sem preço/ }).click();
        igual(await p.locator('[data-revenda]').count(), d.revendas.filter((r) => r.linhas.some((l) => l.situacao === 'sem_preco')).length, 'só as sem preço');
        await p.foto('124-faturamento-sem-preco');
        await p.getByRole('button', { name: 'Mês anterior' }).click();
        await p.locator('[data-corpo-do-faturamento][aria-busy=false]').waitFor();
        igual(new URL(p.url()).search, `?competencia=${await mes.inputValue()}`, 'o endereço diz o mês');
        igual(await p.getByRole('button', { name: /^Gerar/ }).count(), 0, 'mês todo cobrado não gera');
        await p.foto('125-faturamento-passado');
        await p.reload();
        igual(await mes.inputValue(), new URL(p.url()).searchParams.get('competencia'), 'F5 fica no mês');
        await p.getByRole('button', { name: 'Mês seguinte' }).click();
        await p.waitForFunction(() => !location.search);
        await p.getByRole('button', { name: 'Mês seguinte' }).click();
        await p.getByText('Este mês ainda não começou').waitFor();
        await p.getByRole('button', { name: 'Ver preços' }).first().click();
        await p.waitForFunction(() => location.pathname === '/produtos');
        await p.goBack();
        await p.locator('[data-corpo-do-faturamento]').waitFor();
        igual(await p.locator('h1').innerText(), 'Faturamento', 'o voltar volta');
        await p.goto(`${NORMAL}faturamento?competencia=2026-99`);
        await p.locator('[data-revenda]').first().waitFor();
        igual(await mes.inputValue(), d.atual, 'mês torto no endereço abre o de hoje');
        igual(p.erros.filter((e) => !e.includes('status of 4')), [], 'erros');
    },
    async 'faturamento no claro, no celular, no pior caso, carregando e com erro'() {
        await Promise.all([['claro', NORMAL, { claro: true }], ['celular', NORMAL, { viewport: CELULAR }], ['pior', PIOR, {}], ['pior-celular', PIOR, { viewport: CELULAR, claro: true }], ['meio', PIOR, { viewport: { width: 900, height: 1000 } }]].map(async ([modo, base, opcoes]) => {
            const p = await pagina(base + 'faturamento', opcoes);
            const foto = (nome) => p.screenshot({ path: `${prints}/${nome}-${modo}.png` });
            const cabe = async (onde, corpo) => {
                await p.semVazar(`${onde} (${modo})`);
                const largo = await p.locator(corpo).evaluate((e) => e.scrollWidth - e.clientWidth);
                certo(largo <= 0, `${onde} passa ${largo}px (${modo})`);
            };
            await foto('130-faturamento');
            await cabe('faturamento', '[data-corpo-do-faturamento]');
            igual(await p.locator('[data-tabela] td').evaluateAll((l) => l.filter((e) => e.scrollWidth > e.clientWidth + 1).length), 0, `texto por cima da coluna vizinha (${modo})`);
            for (const b of await p.getByRole('button', { name: /^Ver os/ }).all()) { await b.click(); break; }
            await p.waitForTimeout(250);
            await p.locator('[data-clientes]').first().scrollIntoViewIfNeeded();
            await foto('131-faturamento-clientes');
            await cabe('clientes', '[data-corpo-do-faturamento]');
            await p.locator('[data-corpo-do-faturamento]').evaluate((e) => e.scrollTo(0, 99999));
            await foto('132-faturamento-fim');
            await p.getByRole('button', { name: /^Gerar/ }).click();
            await p.waitForTimeout(250);
            await foto('133-faturamento-conferir');
            await cabe('conferência', '[data-conferencia]');
            await p.keyboard.press('Escape');
            await p.getByRole('button', { name: 'Mês anterior' }).click();
            await p.locator('[data-corpo-do-faturamento][aria-busy=false]').waitFor();
            await p.locator('[data-corpo-do-faturamento]').evaluate((e) => e.scrollTo(0, 0));
            await p.waitForTimeout(200);
            await foto('134-faturamento-passado');
            await cabe('mês passado', '[data-corpo-do-faturamento]');
            igual(p.erros, [], `erros (${modo})`);
        }));
        const p = await pagina(NORMAL + 'faturamento');
        let soltar;
        await p.route('**/api/faturamento', async (r) => { await new Promise((ok) => (soltar = ok)); await r.abort(); });
        await p.reload();
        await p.getByText('Carregando…').waitFor();
        await p.foto('135-faturamento-carregando');
        while (!soltar) await p.waitForTimeout(20);
        soltar();
        await p.getByText('Não consegui abrir o faturamento.').waitFor();
        await p.foto('136-faturamento-erro');
        await p.unroute('**/api/faturamento');
        await p.route('**/api/faturamento', async (r) => { const v = await r.fetch(); r.fulfill({ json: { ...await v.json(), revendas: [] } }); });
        await p.getByRole('button', { name: 'Tentar de novo' }).click();
        await p.getByText('Nada a cobrar em').waitFor();
        await p.foto('137-faturamento-vazio');
    },
    async 'projetos: as etapas, o que emperrou, o ritmo e o painel'() {
        const p = await pagina(NORMAL + 'projetos');
        const [q, d] = await Promise.all(['quadro', 'projetos'].map(async (c) => (await fetch(`${NORMAL}api/${c}`)).json()));
        const casa = { aberta: 0, backlog: 0, em_desenvolvimento: 1, em_revisao: 2, em_staging: 3, em_producao: 4 };
        const conta = (id) => q.tarefas.reduce((n, t) => { if (t.sistema === id) n[casa[t.etapa]]++; return n; }, [0, 0, 0, 0, 0]);
        const andando = (id) => conta(id).slice(1).reduce((a, b) => a + b, 0);
        const linhas = p.locator('tr[data-projeto]');
        igual([await p.title(), await p.locator('h1').innerText()], ['Projetos', 'Projetos'], 'título');
        await p.locator('[data-ritmo]').first().waitFor();
        const lidas = await linhas.evaluateAll((l) => l.map((e) => [Number(e.dataset.projeto), [...e.querySelectorAll('td.casa')].map((c) => Number(c.textContent.trim()))]));
        igual(lidas.length, d.projetos.length, 'todos os projetos');
        igual(lidas.map(([, n]) => n), lidas.map(([id]) => conta(id)), 'tarefas por etapa');
        igual(lidas.map(([id]) => andando(id)), lidas.map(([id]) => andando(id)).sort((a, b) => b - a), 'quem tem mais andando vem primeiro');
        const numero = (n) => p.locator('[data-numeros] li').nth(n).locator('strong').innerText();
        const todos = d.projetos.map((x) => conta(x.id));
        igual([await numero(0), await numero(1), await numero(3)], [todos.reduce((n, c) => n + c[1], 0), todos.reduce((n, c) => n + c[2] + c[3] + c[4], 0), d.projetos.reduce((n, x) => n + x.semanas[7], 0)].map(String), 'números do alto');
        await p.foto('140-projetos');
        // O número de emperradas é o das tarefas que a pessoa acha abrindo cada projeto.
        const emperradas = Number(await numero(2));
        const porLinha = (await linhas.locator('td:nth-child(7) strong').allInnerTexts()).map(Number);
        igual([porLinha.reduce((a, b) => a + b, 0), emperradas > 0], [emperradas, true], 'emperradas');
        await p.getByRole('button', { name: /^Emperradas/ }).click();
        igual([await linhas.count(), new URL(p.url()).search], [porLinha.length, '?so=emperradas'], 'só os que têm emperrada');
        await p.foto('141-projetos-emperradas');
        await p.reload();
        await p.getByRole('button', { name: 'Ver todos' }).click();
        igual(await linhas.count(), d.projetos.length, 'todos de novo');
        // Clicar no número da etapa abre o painel já nela.
        const alvo = lidas.find(([id]) => andando(id) > 3 && conta(id)[3] && d.projetos.find((x) => x.id === id).no_ar)[0];
        await p.locator(`tr[data-projeto="${alvo}"] td[data-casa=em_staging]`).click();
        const painel = p.getByRole('dialog');
        await painel.getByRole('heading', { name: 'Atualizações publicadas' }).waitFor();
        await p.waitForTimeout(250);
        igual(await painel.locator('[data-faixa] > * > span:first-child').allInnerTexts(), conta(alvo).map(String), 'as etapas no painel');
        const noAlto = () => painel.locator('[data-corpo-do-projeto]').evaluate((c) => c.querySelector('[data-lista=em_staging]').getBoundingClientRect().top - c.getBoundingClientRect().top);
        certo(Math.abs(await noAlto()) < 40, `a etapa clicada fica no alto (${await noAlto()})`);
        const barra = async () => (await painel.getByRole('button', { name: 'Fechar' }).boundingBox()).y;
        certo(await barra() >= 0 && await barra() < 52, 'a barra com o fechar continua no alto');
        await p.foto('142-projeto-na-etapa');
        await painel.locator('[data-corpo-do-projeto]').evaluate((e) => e.scrollTo(0, 0));
        await p.foto('143-projeto');
        await painel.locator('[data-corpo-do-projeto]').evaluate((e) => e.scrollTo(0, 99999));
        await p.foto('144-projeto-fim');
        await painel.locator('[data-corpo-do-projeto]').evaluate((e) => e.scrollTo(0, 0));
        await painel.locator('[data-faixa] button').last().click();
        await p.waitForFunction(() => document.querySelector('[data-corpo-do-projeto]').scrollTop > 0);
        await p.waitForTimeout(500);
        certo(await barra() >= 0, 'nem ao clicar na etapa dentro do painel');
        // A tarefa abre por cima, e fechar volta ao projeto.
        const primeira = painel.locator('[data-na-lista]').first();
        const t = await primeira.getAttribute('data-na-lista');
        await primeira.click();
        await p.getByRole('dialog').last().getByText(`#${t}`, { exact: true }).first().waitFor();
        await p.keyboard.press('Escape');
        await p.waitForFunction(() => document.querySelectorAll('dialog[open]').length === 1);
        await painel.getByRole('button', { name: 'Ver no quadro' }).click();
        await p.locator('[data-quadro] article').first().waitFor();
        igual(new URL(p.url()).searchParams.get('sistema'), String(alvo), 'o quadro já filtrado');
        await p.goBack();
        await painel.locator('[data-faixa]').waitFor();
        await p.keyboard.press('Escape');
        await p.waitForFunction(() => !location.search);
        await p.goto(`${NORMAL}projetos?ver=999`);
        await painel.getByText('Este projeto não existe mais.').waitFor();
        igual(p.erros.filter((e) => !e.includes('status of 4')), [], 'erros');
    },
    async 'projetos no claro, no celular, no pior caso, carregando e com erro'() {
        await Promise.all([['claro', NORMAL, { claro: true }], ['celular', NORMAL, { viewport: CELULAR }], ['pior', PIOR, {}], ['pior-celular', PIOR, { viewport: CELULAR, claro: true }], ['meio', PIOR, { viewport: { width: 900, height: 1000 } }]].map(async ([modo, base, opcoes]) => {
            const p = await pagina(base + 'projetos', opcoes);
            if (base === NORMAL) {
                // Dois sem nada andando, e um deles nem fila tem.
                await p.route('**/api/quadro', async (r) => { const v = await (await r.fetch()).json(); r.fulfill({ json: { ...v, tarefas: v.tarefas.filter((t) => t.sistema !== 4 && (t.sistema !== 7 || t.etapa === 'backlog')) } }); });
                await p.reload();
                await p.getByText('Sem nada em andamento').waitFor();
            }
            const foto = (nome) => p.screenshot({ path: `${prints}/${nome}-${modo}.png` });
            const cabe = async (onde, corpo) => {
                await p.semVazar(`${onde} (${modo})`);
                const largo = await p.locator(corpo).evaluate((e) => e.scrollWidth - e.clientWidth);
                certo(largo <= 0, `${onde} passa ${largo}px (${modo})`);
            };
            await p.locator('[data-ritmo]').first().waitFor();
            await foto('145-projetos');
            await cabe('projetos', '[data-corpo-dos-projetos]');
            igual(await p.locator('[data-tabela] td, [data-projeto] [data-faixa] > *').evaluateAll((l) => l.filter((e) => e.scrollWidth > e.clientWidth + 1).length), 0, `texto por cima do vizinho (${modo})`);
            await p.locator('[data-corpo-dos-projetos]').evaluate((e) => e.scrollTo(0, 99999));
            await foto('146-projetos-fim');
            await p.goto(`${base}projetos?ver=2`);
            const painel = p.locator('[data-corpo-do-projeto]');
            await painel.getByRole('heading', { name: 'Reuniões compartilhadas com você' }).waitFor();
            await p.waitForTimeout(250);
            await foto('147-projeto');
            await cabe('projeto', '[data-corpo-do-projeto]');
            const mais = painel.getByRole('button', { name: /^Mostrar mais/ }).first();
            if (await mais.count()) await mais.click();
            await painel.getByRole('heading', { name: 'Concluídas nas últimas 8 semanas' }).scrollIntoViewIfNeeded();
            await foto('148-projeto-meio');
            await painel.evaluate((e) => e.scrollTo(0, 99999));
            await foto('149-projeto-fim');
            await cabe('projeto aberto', '[data-corpo-do-projeto]');
            igual(p.erros, [], `erros (${modo})`);
        }));
        const p = await pagina(NORMAL + 'projetos');
        let soltar;
        await p.route('**/api/projetos', async (r) => { await new Promise((ok) => (soltar = ok)); await r.abort(); });
        await p.reload();
        await p.locator('tr[data-projeto]').first().waitFor();
        await p.foto('150-projetos-carregando');
        while (!soltar) await p.waitForTimeout(20);
        soltar();
        await p.getByText('Não consegui trazer as concluídas').waitFor();
        await p.foto('151-projetos-erro');
        await p.unroute('**/api/projetos');
        await p.getByRole('button', { name: 'Tentar de novo' }).click();
        await p.locator('[data-ritmo]').first().waitFor();
        await p.route('**/api/quadro', async (r) => { const v = await r.fetch(); r.fulfill({ json: { ...await v.json(), sistemas: [] } }); });
        await p.reload().catch(() => {});
        await p.getByText('Nenhum projeto ainda').waitFor();
        await p.foto('152-projetos-vazio');
    },
    async 'receitas: grupos, filtros, meses, baixa e o painel'() {
        const p = await pagina(NORMAL + 'receitas');
        const d = await (await fetch(NORMAL + 'api/receitas')).json();
        const real = (c) => new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL', minimumFractionDigits: c % 100 ? 2 : 0, maximumFractionDigits: c % 100 ? 2 : 0 }).format(c / 100);
        const soma = (l) => l.reduce((n, r) => n + r.valor, 0);
        const { hoje, periodo: { de, ate } } = d;
        const abertas = d.itens.filter((r) => r.status === 'pendente');
        const atrasadas = abertas.filter((r) => r.vencimento < hoje);
        const recebidas = d.itens.filter((r) => r.pago_em >= de && r.pago_em <= ate);
        const numero = (n) => p.locator('[data-numeros] li').nth(n).locator('strong').innerText();
        const grupo = (g) => p.locator(`tr[data-grupo=${g}]`);
        const linhas = p.locator('tr[data-receita]');
        igual([await p.title(), await p.locator('h1').innerText()], ['Receitas', 'Receitas'], 'título');
        igual([await numero(0), await numero(2), await numero(3)], [real(soma(atrasadas)), real(recebidas.reduce((n, r) => n + r.valor_pago, 0)), real(soma(abertas))], 'números do alto');
        igual(await numero(1), real(soma(abertas.filter((r) => r.vencimento >= de && r.vencimento <= ate)) + soma(d.previstas)), 'a receber: cobrado e previsto');
        certo((await grupo('atraso').innerText()).includes(real(soma(atrasadas))), 'soma do atraso');
        igual(await p.locator('tr[data-prevista]').count(), d.previstas.length, 'previstas');
        await p.foto('153-receitas');
        // Escolher várias: a barra soma só o que está em aberto.
        await grupo('atraso').getByRole('checkbox').check();
        const barra = p.getByRole('region', { name: 'Receitas escolhidas' });
        certo((await barra.innerText()).includes(real(soma(atrasadas))), 'soma das escolhidas');
        await p.foto('154-receitas-escolhidas');
        await barra.getByRole('button', { name: 'Dar baixa' }).click();
        const janela = p.getByRole('dialog', { name: `Dar baixa em ${atrasadas.length} receitas` });
        await p.waitForTimeout(250);
        await p.foto('155-receitas-baixa-de-varias');
        await janela.getByLabel(/^Conta da|^Em que conta/).selectOption({ label: 'Banco da Alfa' });
        await janela.getByRole('button', { name: 'Confirmar recebimento' }).click();
        // A demonstração não grava: a recusa aparece na própria janela.
        await janela.getByRole('alert').waitFor();
        await janela.getByRole('button', { name: 'Cancelar' }).click();
        await janela.getByRole('button', { name: 'Descartar' }).click();
        await barra.getByRole('button', { name: 'Desmarcar' }).click();
        await barra.waitFor({ state: 'detached' });
        // Em atraso, por faixa.
        await p.getByRole('button', { name: /^Em atraso/ }).click();
        igual(await linhas.count(), atrasadas.length, 'só as atrasadas');
        igual(await p.locator('tr.grupo').evaluateAll((l) => l.map((e) => e.dataset.grupo)), ['mais', 'meio', 'pouco'], 'faixas de atraso');
        igual(new URL(p.url()).search, '?situacao=atraso', 'o endereço diz');
        await p.foto('156-receitas-em-atraso');
        await p.getByRole('button', { name: 'Voltar ao mês' }).click();
        await p.getByRole('searchbox').fill('dourado');
        igual(await linhas.count(), 1, 'busca pelo nome');
        await p.getByRole('searchbox').fill('350,50');
        igual(await linhas.count(), 1, 'busca pelo valor');
        await p.getByRole('searchbox').fill('nada disso');
        await p.getByText('Nenhuma receita com esses filtros').waitFor();
        await p.getByRole('button', { name: 'Limpar os filtros' }).click();
        await p.locator('[data-filtro=revenda]').click();
        await p.locator('[data-secao=revenda]').getByRole('button', { name: 'Conecta Sistemas' }).click();
        igual(await linhas.count(), d.itens.filter((r) => r.revenda?.id === 1).length, 'de uma revenda');
        await p.getByRole('button', { name: 'Limpar', exact: true }).click();
        // Meses.
        await p.getByRole('button', { name: 'Mês seguinte' }).click();
        await p.locator('[data-corpo-das-receitas][aria-busy=false]').waitFor();
        await p.locator('tr[data-prevista]').first().waitFor();
        await p.foto('157-receitas-mes-seguinte');
        const mes = p.getByRole('combobox', { name: 'Mês das receitas' });
        await mes.selectOption('todos');
        await p.waitForFunction(() => location.search === '?mes=todos');
        await p.locator('[data-corpo-das-receitas][aria-busy=false]').waitFor();
        igual(await linhas.count(), 13, 'todos os meses');
        igual(await p.getByRole('button', { name: 'Mês seguinte' }).isDisabled(), true, 'sem mês não há seguinte');
        await mes.selectOption('datas');
        await p.getByLabel('De', { exact: true }).fill(hoje);
        await p.getByLabel('Até', { exact: true }).fill(hoje);
        await p.waitForFunction((h) => location.search === `?de=${h}&ate=${h}`, hoje);
        await p.locator('[data-corpo-das-receitas][aria-busy=false]').waitFor();
        await p.foto('158-receitas-por-datas');
        await p.goto(`${NORMAL}receitas?status=pendente`);
        await linhas.first().waitFor();
        igual(await linhas.count(), abertas.length, 'o link antigo mostra as em aberto');
        // O painel.
        await p.goto(`${NORMAL}receitas?ver=404`);
        const painel = p.locator('[data-corpo-da-receita]');
        await painel.getByRole('heading', { name: 'Quem mexeu' }).waitFor();
        await p.waitForTimeout(250);
        await p.foto('159-receita');
        await painel.evaluate((e) => e.scrollTo(0, 99999));
        await p.foto('160-receita-fim');
        await painel.getByRole('button', { name: 'Dar baixa' }).click();
        const uma = p.getByRole('dialog', { name: 'Dar baixa' });
        await uma.getByLabel('Quanto entrou, em reais').fill('200');
        await uma.getByText(/^Faltam/).waitFor();
        await uma.getByText('Dar baixa aqui não cancela o boleto').waitFor();
        await p.waitForTimeout(250);
        await p.foto('161-receita-baixa');
        await uma.getByRole('button', { name: 'Fechar' }).click();
        await uma.getByRole('button', { name: 'Descartar' }).click();
        await p.goto(`${NORMAL}receitas?ver=408`);
        await painel.getByRole('button', { name: 'Desfazer recebimento' }).click();
        await painel.getByText('A entrada sai do Caixa').waitFor();
        await p.waitForTimeout(250);
        await p.foto('162-receita-desfazer');
        await p.goto(`${NORMAL}receitas?ver=402`);
        await painel.getByText('Este boleto não vale mais').waitFor();
        await p.waitForTimeout(250);
        await p.foto('163-receita-boleto-recusado');
        await p.getByRole('button', { name: 'Mais ações' }).click();
        await p.getByRole('button', { name: 'Lançar outra igual' }).click();
        const nova = p.getByRole('dialog', { name: 'Nova receita' });
        await nova.getByRole('option', { name: 'Conecta Sistemas' }).first().waitFor({ state: 'attached' });
        igual([await nova.getByLabel('Valor, em reais').inputValue(), await nova.getByLabel('Tipo').inputValue(), await nova.getByLabel('Revenda').inputValue()], ['897,00', 'locacao_sistema', '1'], 'outra igual já vem preenchida');
        await p.waitForTimeout(250);
        await p.foto('164-receita-nova');
        await nova.getByRole('button', { name: 'Cancelar' }).click();
        await p.goto(`${NORMAL}receitas?ver=99999`);
        await painel.getByText('Esta receita não existe mais.').waitFor();
        igual(p.erros.filter((e) => !e.includes('status of 4')), [], 'erros');
    },
    async 'receitas no claro, no celular, no pior caso, carregando e com erro'() {
        await Promise.all([['claro', NORMAL, { claro: true }], ['celular', NORMAL, { viewport: CELULAR }], ['pior', PIOR, {}], ['pior-celular', PIOR, { viewport: CELULAR, claro: true }], ['meio', PIOR, { viewport: { width: 900, height: 1000 } }]].map(async ([modo, base, opcoes]) => {
            const p = await pagina(base + 'receitas', opcoes);
            const foto = (nome) => p.screenshot({ path: `${prints}/${nome}-${modo}.png` });
            const cabe = async (onde, corpo) => {
                await p.semVazar(`${onde} (${modo})`);
                const largo = await p.locator(corpo).evaluate((e) => e.scrollWidth - e.clientWidth);
                certo(largo <= 0, `${onde} passa ${largo}px (${modo})`);
            };
            await foto('165-receitas');
            await cabe('receitas', '[data-corpo-das-receitas]');
            igual(await p.locator('[data-tabela] td, li[data-receita]').evaluateAll((l) => l.filter((e) => e.scrollWidth > e.clientWidth + 1).length), 0, `texto por cima do vizinho (${modo})`);
            await p.locator('[data-receita]').first().getByRole('checkbox').check();
            await p.locator('[data-corpo-das-receitas]').evaluate((e) => e.scrollTo(0, 99999));
            certo(await p.getByRole('region', { name: 'Receitas escolhidas' }).evaluate((e) => { const r = e.getBoundingClientRect(); return r.top > 0 && r.bottom <= innerHeight; }), `a barra das escolhidas fica à vista (${modo})`);
            await foto('166-receitas-fim');
            await cabe('receitas no fim', '[data-corpo-das-receitas]');
            await p.goto(`${base}receitas?ver=402`);
            const painel = p.locator('[data-corpo-da-receita]');
            await painel.getByRole('heading', { name: 'Quem mexeu' }).waitFor();
            await p.waitForTimeout(250);
            await foto('167-receita');
            await cabe('receita', '[data-corpo-da-receita]');
            await painel.evaluate((e) => e.scrollTo(0, 99999));
            await foto('168-receita-fim');
            await painel.getByRole('button', { name: 'Dar baixa' }).click();
            await p.waitForTimeout(250);
            await foto('169-receita-baixa');
            await p.getByRole('dialog', { name: 'Dar baixa' }).getByRole('button', { name: 'Cancelar' }).click();
            await p.getByRole('dialog').getByRole('button', { name: 'Fechar' }).click();
            await p.getByRole('button', { name: 'Nova receita' }).click();
            await p.getByRole('option', { name: 'Grupo Integra' }).first().waitFor({ state: 'attached' });
            await p.waitForTimeout(250);
            await foto('170-receita-nova');
            await p.semVazar(`nova (${modo})`);
            igual(p.erros, [], `erros (${modo})`);
        }));
        const p = await pagina(NORMAL + 'receitas');
        let soltar;
        await p.route('**/api/receitas?*', async (r) => { await new Promise((ok) => (soltar = ok)); await r.abort(); });
        await p.reload();
        await p.getByText('Carregando…').waitFor();
        await p.foto('171-receitas-carregando');
        while (!soltar) await p.waitForTimeout(20);
        soltar();
        await p.getByText('Não consegui abrir as receitas.').waitFor();
        await p.foto('172-receitas-erro');
        await p.unroute('**/api/receitas?*');
        await p.route('**/api/receitas?*', async (r) => { const v = await r.fetch(); r.fulfill({ json: { ...await v.json(), itens: [], previstas: [] } }); });
        await p.getByRole('button', { name: 'Tentar de novo' }).click();
        await p.getByText(/^Nenhuma receita em/).waitFor();
        await p.foto('173-receitas-vazio');
    },
    async 'despesas: grupos, filtros, baixa, o painel e as recorrentes'() {
        const p = await pagina(NORMAL + 'despesas');
        const d = await (await fetch(NORMAL + 'api/despesas')).json();
        const real = (c) => new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL', minimumFractionDigits: c % 100 ? 2 : 0, maximumFractionDigits: c % 100 ? 2 : 0 }).format(c / 100);
        const soma = (l) => l.reduce((n, r) => n + r.valor, 0);
        const { hoje, periodo: { de, ate } } = d;
        const abertas = d.itens.filter((r) => r.status === 'em_aberto');
        const atrasadas = abertas.filter((r) => r.vencimento < hoje);
        const pagas = d.itens.filter((r) => r.pago_em >= de && r.pago_em <= ate);
        const numero = (n) => p.locator('[data-numeros] li').nth(n).locator('strong').innerText();
        const grupo = (g) => p.locator(`tr[data-grupo=${g}]`);
        const linhas = p.locator('tr[data-despesa]');
        const quieto = () => p.locator('[data-corpo-das-despesas][aria-busy=false]').waitFor();
        igual([await p.title(), await p.locator('h1').innerText()], ['Despesas', 'Despesas'], 'título');
        igual([await numero(0), await numero(2), await numero(3)], [real(soma(atrasadas)), real(pagas.reduce((n, r) => n + r.valor_pago, 0)), real(soma(abertas))], 'números do alto');
        igual(await numero(1), real(soma(abertas.filter((r) => r.vencimento >= de && r.vencimento <= ate)) + soma(d.previstas)), 'a pagar: lançado e previsto');
        certo((await grupo('atraso').innerText()).includes(real(soma(atrasadas))), 'soma do atraso');
        igual(await p.locator('tr[data-prevista]').count(), d.previstas.length, 'previstas');
        await p.foto('174-despesas');
        await grupo('atraso').getByRole('checkbox').check();
        const barra = p.getByRole('region', { name: 'Despesas escolhidas' });
        certo((await barra.innerText()).includes(real(soma(atrasadas))), 'soma das escolhidas');
        await barra.getByRole('button', { name: 'Dar baixa' }).click();
        const janela = p.getByRole('dialog', { name: `Dar baixa em ${atrasadas.length} despesas` });
        await p.waitForTimeout(250);
        await p.foto('175-despesas-baixa-de-varias');
        const conta = janela.getByLabel(/^Conta da|^De que conta/);
        if (await conta.count()) await conta.selectOption({ label: 'Banco da Alfa' });
        await janela.getByRole('button', { name: 'Confirmar pagamento' }).click();
        await janela.getByRole('alert').waitFor();
        await janela.getByRole('button', { name: 'Cancelar' }).click();
        if (await janela.count()) await janela.getByRole('button', { name: 'Descartar' }).click();
        await barra.getByRole('button', { name: 'Desmarcar' }).click();
        // Filtros.
        await p.getByRole('button', { name: /^Em atraso/ }).click();
        igual(await linhas.count(), atrasadas.length, 'só as atrasadas');
        await p.getByRole('button', { name: 'Voltar ao mês' }).click();
        await p.getByRole('searchbox').fill('ar-condicionado');
        igual(await linhas.count(), 1, 'busca pela descrição');
        await p.getByRole('searchbox').fill('213,50');
        igual(await linhas.count(), 1, 'busca pelo valor');
        await p.getByRole('searchbox').fill('nada disso');
        await p.getByText('Nenhuma despesa com esses filtros').waitFor();
        await p.getByRole('button', { name: 'Limpar os filtros' }).click();
        await p.locator('[data-filtro=tipo]').click();
        await p.locator('[data-secao=tipo]').getByRole('button', { name: 'Avulsa' }).click();
        igual([await linhas.count(), await p.locator('tr[data-prevista]').count()], [d.itens.filter((r) => !r.repete).length, 0], 'só as avulsas');
        await p.getByRole('button', { name: 'Limpar', exact: true }).click();
        await p.locator('[data-filtro=fornecedor]').click();
        await p.locator('[data-secao=fornecedor]').getByRole('button', { name: 'Fibra Rápida' }).click();
        igual(await linhas.count(), d.itens.filter((r) => r.fornecedor?.nome === 'Fibra Rápida').length, 'de um fornecedor');
        await p.getByRole('button', { name: 'Limpar', exact: true }).click();
        // O mês que vem é só previsão, e se lança de uma vez.
        await p.getByRole('button', { name: 'Mês seguinte' }).click();
        await quieto();
        await p.locator('tr[data-prevista]').nth(5).waitFor();
        await p.getByRole('button', { name: /^Lançar as 7 de / }).waitFor();
        await p.foto('176-despesas-mes-seguinte');
        // Os links das telas antigas.
        for (const [link, situacao] of [['status=em_aberto', 'aberta'], ['status_filtro=vencido', 'atraso'], ['status_filtro=pago', 'paga']]) {
            await p.goto(`${NORMAL}despesas?${link}`);
            igual(await p.getByRole('combobox', { name: 'Situação' }).inputValue(), situacao, link);
        }
        // O painel de uma que se repete.
        const energia = d.itens.find((r) => r.recorrente && r.status === 'em_aberto');
        const painel = p.locator('[data-corpo-da-despesa]');
        await p.goto(`${NORMAL}despesas?ver=401`);
        await painel.getByRole('heading', { name: 'Quem mexeu' }).waitFor();
        await p.waitForTimeout(250);
        await p.foto('177-despesa');
        await painel.getByRole('button', { name: 'Dar baixa' }).click();
        const uma = p.getByRole('dialog', { name: 'Dar baixa' });
        await uma.getByLabel('Quanto saiu, em reais').fill('400');
        await uma.getByText('juros ou multa').waitFor();
        await p.waitForTimeout(250);
        await p.foto('178-despesa-baixa');
        await uma.getByRole('button', { name: 'Fechar' }).click();
        await uma.getByRole('button', { name: 'Descartar' }).click();
        await p.goto(`${NORMAL}despesas?ver=406`);
        await painel.getByRole('button', { name: 'Desfazer pagamento' }).click();
        await painel.getByText('o Caixa não muda').waitFor();
        await p.waitForTimeout(250);
        await p.foto('179-despesa-paga-por-fora');
        await p.goto(`${NORMAL}despesas?ver=${energia.id}`);
        await painel.getByRole('button', { name: /Ver a recorrente/ }).click();
        const fixa = p.locator('[data-corpo-da-recorrente]');
        await fixa.getByRole('heading', { name: 'Contas já lançadas' }).waitFor();
        igual(new URL(p.url()).search, `?fixa=${energia.recorrente}`, 'o endereço diz qual recorrente');
        await p.waitForTimeout(250);
        await p.foto('180-recorrente');
        await fixa.getByRole('button', { name: /^Mês/ }).first().click();
        await painel.waitFor();
        await p.getByRole('dialog').getByRole('button', { name: 'Fechar' }).click();
        // As recorrentes.
        await p.getByRole('navigation', { name: 'Despesas' }).getByRole('button', { name: /^Recorrentes/ }).click();
        const mes = hoje.slice(0, 7);
        const vale = d.recorrentes.filter((x) => x.ativa && x.inicio.slice(0, 7) <= mes && (!x.fim || x.fim.slice(0, 7) >= mes));
        igual(await numero(0), real(soma(vale)), 'por mês');
        igual(await p.locator('tr.grupo').evaluateAll((l) => l.map((e) => e.dataset.grupo)), ['ativas', 'pausadas', 'terminadas'], 'grupos');
        await p.foto('181-recorrentes');
        await p.getByRole('searchbox').fill('aluguel da sala');
        igual(await p.locator('tr[data-recorrente]').count(), 1, 'busca nas recorrentes');
        await p.getByRole('button', { name: 'Limpar a busca' }).click();
        // Nova: daqui já vem como a que se repete.
        await p.getByRole('button', { name: 'Nova despesa' }).click();
        const nova = p.getByRole('dialog', { name: 'Nova despesa' });
        igual(await nova.getByRole('button', { name: 'Todo mês' }).getAttribute('aria-pressed'), 'true', 'já em todo mês');
        await nova.getByLabel('Do que é').fill('Notebook');
        await nova.getByLabel('Valor por mês, em reais').fill('475,80');
        await nova.getByLabel('Vence todo dia').fill('31');
        await nova.getByLabel('Quantas vezes', { exact: true }).last().fill('10');
        await nova.getByText('A conta deste mês já entra na lista').waitFor();
        await nova.getByText(/^A última é a de/).waitFor();
        await p.waitForTimeout(250);
        await p.foto('182-despesa-nova-todo-mes');
        await nova.getByRole('button', { name: 'Uma vez só' }).click();
        await nova.getByLabel('Vence em').waitFor();
        await p.foto('183-despesa-nova');
        await nova.getByRole('button', { name: 'Cancelar' }).click();
        await nova.getByRole('button', { name: 'Descartar' }).click();
        await p.goto(`${NORMAL}despesas?ver=99999`);
        await painel.getByText('Esta despesa não existe mais.').waitFor();
        igual(p.erros.filter((e) => !e.includes('status of 4')), [], 'erros');
    },
    async 'despesas no claro, no celular, no pior caso, carregando e com erro'() {
        await Promise.all([['claro', NORMAL, { claro: true }], ['celular', NORMAL, { viewport: CELULAR }], ['pior', PIOR, {}], ['pior-celular', PIOR, { viewport: CELULAR, claro: true }], ['meio', PIOR, { viewport: { width: 900, height: 1000 } }]].map(async ([modo, base, opcoes]) => {
            const p = await pagina(base + 'despesas', opcoes);
            const foto = (nome) => p.screenshot({ path: `${prints}/${nome}-${modo}.png` });
            const cabe = async (onde, corpo) => {
                await p.semVazar(`${onde} (${modo})`);
                const largo = await p.locator(corpo).evaluate((e) => e.scrollWidth - e.clientWidth);
                certo(largo <= 0, `${onde} passa ${largo}px (${modo})`);
            };
            const limpa = async (onde, item) => igual(await p.locator(`[data-tabela] td, li[${item}]`).evaluateAll((l) => l.filter((e) => e.scrollWidth > e.clientWidth + 1).length), 0, `${onde}: texto por cima do vizinho (${modo})`);
            await foto('184-despesas');
            await cabe('despesas', '[data-corpo-das-despesas]');
            await limpa('despesas', 'data-despesa');
            await p.locator('[data-despesa]').first().getByRole('checkbox').check();
            await p.locator('[data-corpo-das-despesas]').evaluate((e) => e.scrollTo(0, 99999));
            certo(await p.getByRole('region', { name: 'Despesas escolhidas' }).evaluate((e) => { const r = e.getBoundingClientRect(); return r.top > 0 && r.bottom <= innerHeight; }), `a barra das escolhidas fica à vista (${modo})`);
            await foto('185-despesas-fim');
            await p.goto(`${base}despesas?ver=401`);
            await p.locator('[data-corpo-da-despesa]').getByRole('heading', { name: 'Quem mexeu' }).waitFor();
            await p.waitForTimeout(250);
            await foto('186-despesa');
            await cabe('despesa', '[data-corpo-da-despesa]');
            await p.goto(`${base}despesas?visao=recorrentes`);
            await p.locator('[data-recorrente]').first().waitFor();
            await foto('187-recorrentes');
            await cabe('recorrentes', '[data-corpo-das-recorrentes]');
            await limpa('recorrentes', 'data-recorrente');
            await p.goto(`${base}despesas?visao=recorrentes&fixa=7`);
            await p.locator('[data-corpo-da-recorrente]').getByRole('heading', { name: 'Quem mexeu' }).waitFor();
            await p.waitForTimeout(250);
            await foto('188-recorrente');
            await cabe('recorrente', '[data-corpo-da-recorrente]');
            await p.getByRole('dialog').getByRole('button', { name: 'Fechar' }).click();
            await p.getByRole('button', { name: 'Nova despesa' }).click();
            await p.getByLabel('Vence todo dia').fill('1');
            await p.waitForTimeout(250);
            await foto('189-despesa-nova');
            await p.semVazar(`nova (${modo})`);
            igual(p.erros, [], `erros (${modo})`);
        }));
        const p = await pagina(NORMAL + 'despesas');
        await p.route('**/api/despesas?*', (r) => r.abort());
        await p.reload();
        await p.getByText('Não consegui abrir as despesas.').waitFor();
        await p.foto('190-despesas-erro');
        await p.unroute('**/api/despesas?*');
        await p.route('**/api/despesas?*', async (r) => { const v = await r.fetch(); r.fulfill({ json: { ...await v.json(), itens: [], previstas: [], recorrentes: [] } }); });
        await p.getByRole('button', { name: 'Tentar de novo' }).click();
        await p.getByText(/^Nenhuma despesa em/).waitFor();
        await p.foto('191-despesas-vazio');
        await p.getByRole('button', { name: /^Recorrentes/ }).click();
        await p.getByText('Nada se repete todo mês ainda').waitFor();
        await p.foto('192-recorrentes-vazio');
    },
    async 'cobrança de revendas: a conta, os boletos, os clientes e os dados'() {
        const p = await pagina(NORMAL + 'cobranca-revendas');
        const d = await (await fetch(NORMAL + 'api/cobranca-revendas')).json();
        const texto = async (l) => (await l.innerText()).replace(/\s/g, ' ');
        const falado = (c) => (c / 100).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL', minimumFractionDigits: c % 100 ? 2 : 0 }).replace(/\s/g, ' ');
        const soma = (l) => l.reduce((n, c) => n + c.valor, 0);
        const r = d.revendas[0];
        const abertas = r.cobrancas.filter((c) => c.status === 'pendente');
        const perdidas = abertas.filter((c) => ['rejected', 'cancelled'].includes(c.boleto?.status));
        igual([await p.title(), await p.locator('h1').innerText()], ['Cobrança de revendas', 'Cobrança de revendas'], 'título');
        igual([await texto(p.locator('[data-proximo]')), await texto(p.locator('[data-aberto]')), await p.locator('[data-cobranca]').count()], [falado(r.proximo.total), falado(soma(abertas)), r.cobrancas.length], 'os números');
        certo((await texto(p.locator('[data-perdidas]'))).includes(falado(soma(perdidas))) && perdidas.length === 2, 'sem boleto válido');
        await p.foto('201-cobranca-de-revendas');
        // Cada situação oferece só o que serve para ela.
        const acoes = async (id) => p.locator(`[data-cobranca="${id}"] td`).last().locator('a, button').allInnerTexts();
        igual([await acoes(300), await acoes(301), await acoes(303), await acoes(305)], [['Abrir', 'Copiar número', 'Conferir'], ['Emitir outro boleto'], [], []], 'o que fazer');
        await p.locator('[data-cobranca="301"]').getByRole('button', { name: 'Emitir outro boleto' }).click();
        const janela = p.getByRole('dialog', { name: 'Emitir outro boleto' });
        const dia = janela.getByLabel('Novo vencimento');
        certo((await texto(janela)).includes(falado(r.cobrancas[1].valor)) && await dia.getAttribute('min') > d.hoje, 'valor e dia');
        await p.foto('202-emitir-outro-boleto');
        await janela.getByRole('button', { name: 'Cancelar' }).click();
        await p.locator('[data-dados-do-boleto]').scrollIntoViewIfNeeded();
        await p.locator('[data-corpo-da-cobranca]').evaluate((e) => e.scrollTo(0, e.scrollHeight));
        await p.foto('203-cobranca-clientes-e-dados');
        const parar = p.getByRole('button', { name: 'Parar de cobrar esta revenda por cliente' });
        await parar.click();
        await p.getByText('sem boleto. As que já saíram').waitFor();
        await p.getByRole('button', { name: 'Deixar como está' }).click();
        await parar.waitFor();

        // A que tem dados faltando: diz o que falta e leva até lá.
        await p.getByLabel('Revenda', { exact: true }).selectOption('5');
        igual(new URL(p.url()).search, '?revenda=5', 'no endereço');
        await p.locator('[data-falta]').getByText('o e-mail, o CEP, a rua e a conta do Caixa').waitFor();
        await p.getByText('AlfaJornada fica fora da conta até ter preço.').waitFor();
        await p.foto('204-cobranca-faltando-dados');
        await p.getByRole('button', { name: 'Preencher' }).click();
        await p.waitForFunction(() => document.activeElement?.getAttribute('aria-label') === 'E-mail de quem paga');
        await p.waitForTimeout(500);
        await p.foto('205-cobranca-preencher');
        // E a que não paga por cliente.
        await p.getByLabel('Revenda', { exact: true }).selectOption('1');
        await p.getByRole('button', { name: 'Cobrar por cliente' }).click();
        await p.getByText('passam a somar os clientes marcados').waitFor();
        igual(await p.getByRole('button', { name: /Emitir/ }).count(), 0, 'sem boleto');
        await p.foto('206-cobranca-nao-por-cliente');
        await p.getByLabel('Revenda', { exact: true }).selectOption('4');
        await p.getByText('não tem cliente ativo').waitFor();
        // A cobrança leva à receita, e o "voltar" volta para a mesma revenda.
        await p.getByLabel('Revenda', { exact: true }).selectOption('3');
        await p.locator('[data-cobranca="300"]').getByRole('button', { name: /^Licenciamento/ }).click();
        await p.waitForURL('**/receitas?ver=300');
        await p.goBack();
        await p.waitForURL('**/cobranca-revendas?revenda=3');
        await p.locator('[data-cobranca="300"]').waitFor();
        await p.goto(`${NORMAL}cobranca-revendas?revenda=99`);
        await p.getByText('A revenda pedida não está ativa').waitFor();
        await p.locator('[data-cobranca="300"]').waitFor();
    },
    async 'cobrança de revendas no claro, no celular, no pior caso, vazia e com erro'() {
        await Promise.all([['claro', NORMAL, { claro: true }], ['celular', NORMAL, { viewport: CELULAR }], ['pior', PIOR, {}], ['pior-celular', PIOR, { viewport: CELULAR, claro: true }], ['meio', PIOR, { viewport: { width: 900, height: 1000 } }]].map(async ([modo, base, opcoes]) => {
            const p = await pagina(base + 'cobranca-revendas', opcoes);
            const foto = (nome) => p.screenshot({ path: `${prints}/${nome}-${modo}.png` });
            const rolar = (y) => p.locator('[data-corpo-da-cobranca]').evaluate((e, y) => (e.scrollHeight > e.clientHeight ? e : document.scrollingElement).scrollTo(0, y), y);
            await foto('207-cobranca');
            for (const id of ['3', '5', '1']) {
                await p.getByLabel('Revenda', { exact: true }).selectOption(id);
                await p.semVazar(`revenda ${id} (${modo})`);
                certo(await p.locator('[data-corpo-da-cobranca]').evaluate((e) => e.scrollWidth <= e.clientWidth), `revenda ${id} passa da largura (${modo})`);
                igual(await p.locator('[data-tabela] td, [data-produto] li, dl > div').evaluateAll((l) => l.filter((e) => e.scrollWidth > e.clientWidth + 1).length), 0, `texto por cima do vizinho na revenda ${id} (${modo})`);
            }
            await p.getByLabel('Revenda', { exact: true }).selectOption('3');
            await rolar(620);
            await foto('208-cobranca-meio');
            await rolar(99999);
            await foto('209-cobranca-fim');
            await rolar(0);
            await p.locator('[data-cobranca="301"]').getByRole('button', { name: 'Emitir outro boleto' }).click();
            await p.waitForTimeout(250);
            await foto('210-emitir');
        }));
        const responder = async (corpo) => {
            const p = await pagina(NORMAL + 'cobranca-revendas');
            await p.route('**/api/cobranca-revendas', (r) => r.fulfill(corpo));
            return p;
        };
        const d = await (await fetch(NORMAL + 'api/cobranca-revendas')).json();
        const vazia = await responder({ json: { ...d, revendas: [] } });
        await vazia.reload();
        await vazia.getByText('Nenhuma revenda ativa').waitFor();
        const sem = await responder({ json: { ...d, configurado: false } });
        await sem.reload();
        await sem.getByText('O Mercado Pago não está ligado neste servidor').waitFor();
        const caida = await responder({ status: 500, json: { erro: 'Caiu.' } });
        await caida.reload();
        await caida.getByText('Não consegui abrir a cobrança de revendas.').waitFor();
        await caida.unroute('**/api/cobranca-revendas');
        await caida.getByRole('button', { name: 'Tentar de novo' }).click();
        await caida.locator('[data-cobranca="300"]').waitFor();
    },
    async 'caixa: saldo, contas, extrato, filtros e a origem de cada lançamento'() {
        const p = await pagina(NORMAL + 'caixa');
        const d = await (await fetch(NORMAL + 'api/caixa')).json();
        const falado = (c) => (c / 100).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL', minimumFractionDigits: c % 100 ? 2 : 0 }).replace('-', '−').replace(/\s/g, ' ');
        const texto = async (l) => (await l.innerText()).replace(/\s/g, ' ');
        const ativas = d.contas.filter((c) => c.ativa);
        const soma = (l) => l.reduce((n, x) => n + x, 0);
        const linhas = () => p.locator('tr[data-movimento]').count();
        const saldo = p.locator('[data-saldo]');
        igual([await p.title(), await p.locator('h1').innerText()], ['Caixa', 'Caixa'], 'título');
        igual([await texto(saldo), await linhas()], [falado(soma(ativas.map((c) => c.saldo))), d.itens.length], 'saldo e extrato');
        const numeros = await p.locator('[data-numeros] strong').allInnerTexts();
        const doTipo = (t) => Math.abs(soma(d.itens.filter((m) => m.tipo === t).map((m) => m.valor)));
        igual(numeros.map((t) => t.replace(/\s/g, ' ')), [falado(doTipo('entrada')), falado(doTipo('saida')), falado(Math.abs(doTipo('entrada') - doTipo('saida'))), falado(soma(ativas.map((c) => c.saldo)) + d.adiante.a_receber - d.adiante.a_pagar)], 'os números');
        await p.foto('193-caixa');
        const caixaDaLinha = await p.locator('[data-linha-do-saldo]').boundingBox();
        await p.mouse.move(caixaDaLinha.x + caixaDaLinha.width - 1, caixaDaLinha.y + 40);
        await p.getByRole('region', { name: 'Saldo' }).getByText(falado(soma(ativas.map((c) => c.saldo)))).nth(1).waitFor();

        // Uma conta: saldo, linha e extrato são dela. De novo, volta a todas.
        const contas = p.getByRole('region', { name: 'Contas' });
        const gaveta = contas.getByRole('button', { name: /^Caixa do escritório/ });
        await gaveta.click();
        igual([await texto(saldo), await linhas(), new URL(p.url()).search], [falado(d.contas.find((c) => c.id === 2).saldo), d.itens.filter((m) => m.conta === 2).length, '?conta=2'], 'uma conta');
        igual([await p.getByText('Cobre cerca de').count(), await p.locator('[data-numeros] li').last().getByText('em todas as contas').count(), (await texto(p.locator('[data-numeros] strong').last()))], [0, 1, numeros.at(-1).replace(/\s/g, ' ')], 'o que é de todas diz que é');
        await p.foto('194-caixa-uma-conta');
        await gaveta.click();
        igual(await linhas(), d.itens.length, 'todas de novo');
        igual(await p.locator('[data-conta]').count(), ativas.length, 'a desativada fica guardada');
        await contas.getByRole('button', { name: 'Ver a desativada' }).click();
        igual(await p.locator('[data-conta]').count(), d.contas.length, 'e aparece');

        // O que entrou, o que saiu, os acertos e a busca.
        await p.locator('[data-numeros]').getByRole('button', { name: /^Entrou/ }).click();
        igual([await linhas(), new URL(p.url()).search], [d.itens.filter((m) => m.tipo === 'entrada').length, '?tipo=entrada'], 'só o que entrou');
        await p.getByLabel('Lançamentos', { exact: true }).selectOption('acerto');
        await p.getByText('Nenhum lançamento com esses filtros').waitFor();
        await p.getByRole('button', { name: 'Limpar os filtros' }).click();
        await p.getByLabel('Buscar no extrato').fill('correio 32,75');
        igual(await linhas(), 1, 'pela descrição e pelo valor');
        await p.getByRole('button', { name: 'Limpar', exact: true }).click();
        await p.getByLabel('Mês do extrato').selectOption('todos');
        await p.locator('tr[data-grupo]').first().waitFor();
        const todos = await (await fetch(NORMAL + 'api/caixa?mes=todos')).json();
        igual([await linhas(), await p.locator('tr[data-grupo]').count()], [todos.itens.length, new Set(todos.itens.map((m) => m.data.slice(0, 7))).size], 'todos os meses, um grupo por mês');
        await p.foto('195-caixa-todos-os-meses');
        // Desfazer pede dois cliques; ir embora desarma.
        const lixo = p.locator('tr[data-movimento]', { hasText: 'Acerto de saldo' }).getByRole('button');
        await lixo.click();
        await p.getByText('Desfazer?').waitFor();
        await lixo.blur();
        await p.getByText('Desfazer?').waitFor({ state: 'detached' });

        // O lançamento leva à receita ou à despesa que o gerou, no mês em que foi paga; e o "voltar" volta.
        const comOrigem = todos.itens.find((m) => m.origem?.tela === 'receitas' && m.data.slice(0, 7) !== d.hoje.slice(0, 7)) ?? todos.itens.find((m) => m.origem?.tela === 'receitas');
        await p.locator(`tr[data-movimento="${comOrigem.id}"]`).click();
        await p.locator('[data-corpo-da-receita]').getByText(comOrigem.descricao).first().waitFor();
        igual([new URL(p.url()).pathname, new URL(p.url()).searchParams.get('ver')], ['/receitas', String(comOrigem.origem.id)], 'a receita');
        await p.goBack();
        await p.locator('tr[data-movimento]').first().waitFor();
        igual(new URL(p.url()).search, '?mes=todos', 'e volta para o extrato');

        // A ficha da conta, e o que o acerto vai fazer, dito antes.
        await contas.getByRole('button', { name: 'Abrir Banco da Alfa' }).click();
        const painel = p.locator('[data-corpo-da-conta]');
        await painel.getByText('Está escolhida em 5 receitas em aberto, 4 despesas em aberto, 7 recorrentes e 1 revenda.').waitFor();
        igual(await p.getByRole('dialog').getByRole('button', { name: 'Mais ações' }).count(), 0, 'com lançamento não se remove');
        await p.waitForTimeout(250);
        await p.foto('196-conta');
        await painel.getByRole('button', { name: 'Acertar saldo' }).click();
        const janela = p.getByRole('dialog', { name: 'Acertar saldo' });
        const banco = d.contas.find((c) => c.id === 1);
        await janela.getByLabel('Quanto o banco mostra').fill('-10');
        await janela.getByText(`Vou lançar ${falado(-1000 - banco.saldo)} como acerto de saldo.`).waitFor();
        await p.foto('197-acertar-saldo');
        await janela.getByLabel('No fim do dia').fill('2020-01-01');
        await janela.getByText(`Vou lançar −R$ 10 como saldo inicial, e o saldo de agora passa a ser ${falado(banco.saldo - 1000)}.`).waitFor();
        await janela.getByLabel('Quanto o banco mostra').fill('-');
        await janela.getByText('No vermelho, com o sinal').waitFor();
        await janela.getByLabel('Quanto o banco mostra').fill('dez');
        await janela.getByText('No vermelho, com o sinal').waitFor();
        igual(p.erros, [], 'erros');
        await p.goto(`${NORMAL}caixa?ver=99`);
        await p.getByText('Esta conta não existe mais.').waitFor();
    },
    async 'caixa no claro, no celular, no pior caso, vazio e com erro'() {
        await Promise.all([['claro', NORMAL, { claro: true }], ['celular', NORMAL, { viewport: CELULAR }], ['pior', PIOR, {}], ['pior-celular', PIOR, { viewport: CELULAR, claro: true }], ['meio', PIOR, { viewport: { width: 900, height: 1000 } }]].map(async ([modo, base, opcoes]) => {
            const p = await pagina(base + 'caixa', opcoes);
            const foto = (nome) => p.screenshot({ path: `${prints}/${nome}-${modo}.png` });
            const cabe = async (onde, corpo) => {
                await p.semVazar(`${onde} (${modo})`);
                const largo = await p.locator(corpo).evaluate((e) => e.scrollWidth - e.clientWidth);
                certo(largo <= 0, `${onde} passa ${largo}px (${modo})`);
            };
            igual(await p.locator('[data-sem-comeco]').count() > 0, base === PIOR, `o aviso de quem nunca disse o saldo (${modo})`);
            certo(await p.getByRole('button', { name: 'Nova conta' }).evaluate((e) => e.getBoundingClientRect().right <= innerWidth), `o botão do alto inteiro (${modo})`);
            await foto('198-caixa');
            await cabe('caixa', '[data-corpo-do-caixa]');
            igual(await p.locator('[data-tabela] td, li[data-movimento], [data-conta]').evaluateAll((l) => l.filter((e) => e.scrollWidth > e.clientWidth + 1).length), 0, `texto por cima do vizinho (${modo})`);
            await p.locator('[data-movimento]').first().scrollIntoViewIfNeeded();
            await p.locator('[data-corpo-do-caixa]').evaluate((e) => (e.scrollHeight > e.clientHeight ? e : document.scrollingElement).scrollBy(0, 500));
            await foto('199-caixa-extrato');
            await p.goto(`${base}caixa?ver=2`);
            await p.locator('[data-corpo-da-conta]').getByRole('heading', { name: 'Quem mexeu' }).waitFor();
            await p.waitForTimeout(250);
            await foto('200-conta');
            await cabe('conta', '[data-corpo-da-conta]');
            await p.getByRole('dialog').getByRole('button', { name: 'Fechar' }).click();
            await p.getByRole('button', { name: 'Nova conta' }).click();
            await p.waitForTimeout(250);
            await foto('201-conta-nova');
            await p.semVazar(`nova (${modo})`);
            igual(p.erros, [], `erros (${modo})`);
        }));
        const p = await pagina(NORMAL + 'caixa');
        await p.route('**/api/caixa?*', (r) => r.abort());
        await p.reload();
        await p.getByText('Não consegui abrir o Caixa.').waitFor();
        await p.foto('202-caixa-erro');
        const com = async (mais) => {
            await p.unroute('**/api/caixa?*');
            await p.route('**/api/caixa?*', async (r) => { const v = await (await r.fetch()).json(); r.fulfill({ json: { ...v, ...mais(v) } }); });
        };
        await com(() => ({ itens: [], dias: [], contas: [] }));
        await p.getByRole('button', { name: 'Tentar de novo' }).click();
        await p.getByText('Nenhuma conta cadastrada').waitFor();
        await p.foto('203-caixa-sem-conta');
        // Uma conta só, como é hoje de verdade.
        await com((v) => ({ itens: v.itens.filter((m) => m.conta === 1), dias: v.dias.filter((x) => x.conta === 1).slice(-6), contas: [{ ...v.contas[0], saldo: -515444, acertada: false }] }));
        await p.reload();
        await p.locator('[data-sem-comeco]').waitFor();
        await p.foto('204-caixa-uma-conta-so');
        await p.locator('[data-conta="1"]').getByRole('button').first().click();
        await p.locator('[data-corpo-da-conta]').waitFor();
        await com(() => ({ itens: [] }));
        await p.goto(`${NORMAL}caixa`);
        await p.getByText(/^Nada entrou nem saiu em/).waitFor();
        await p.foto('205-caixa-mes-vazio');
    },
};

// Seis por vez: todos juntos passam da memória que o container tem.
const fila = Object.entries(testes).filter(([nome]) => !process.env.SO || nome.includes(process.env.SO));
const resultados = [];
await Promise.all(Array.from({ length: 6 }, async () => {
    for (let t; (t = fila.shift());) resultados.push(await rodar(...t));
}));
async function rodar(nome, teste) {
    const abertas = [];
    try {
        await janelas.run(abertas, teste);
        return `passou  ${nome}`;
    } catch (e) {
        process.exitCode = 1;
        return `FALHOU  ${nome}\n        ${e.message.split('\n').slice(0, 12).join('\n        ')}\n        ${(e.stack ?? '').split('\n').find((l) => l.includes('navegador.mjs:'))?.trim() ?? ''}`;
    } finally {
        for (const c of abertas) await c.close().catch(() => {});
    }
}
console.log(resultados.join('\n'));
await navegador.close();
for (const s of servidores) s.kill('SIGKILL');
