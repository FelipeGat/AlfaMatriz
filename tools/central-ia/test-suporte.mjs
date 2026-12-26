// O Pedro no runner (docs/specs/suporte-pedro-whatsapp): a IA roda SEM ferramentas,
// numa pasta vazia, com o pedido pelo stdin; e o que volta (ou o erro) vai ao Matriz.
import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, existsSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { atenderSuporte, enviarTutoriais, gravarAberturas, gravarAgenda, gravarContatoNoGestor, gravarContatos, gravarNoGestor, gravarOrcamentoNoGestor, gravarOrcamentos, naPonte, PONTE_PRESA_MS, pontePresa, responderComIa } from '../../deploy/central-ia/suporte.mjs';
import { ARQUIVO_MAXIMO, SEM_TUTORIAIS } from '../../deploy/central-ia/tutoriais.mjs';

const chamadas = [];
const executar = async (bin, args, entrada, cwd) => {
    chamadas.push({ bin, args, entrada, cwd });
    return { codigo: 0, killed: false, stdout: JSON.stringify({ type: 'result', is_error: false, result: '<<<PEDRO {"resposta":"oi","acao":"responder"} PEDRO>>>' }) };
};
const texto = await responderComIa({ agente: 'claude', modelo: 'sonnet', prompt: 'PROMPT' }, { claude: '/bin/claude' }, { executar });
assert.match(texto, /<<<PEDRO/);
const { args, entrada, cwd } = chamadas[0];
assert.equal(entrada, 'PROMPT', 'o pedido vai pelo stdin');
assert.ok(args.includes('--disallowedTools') && args.includes('Bash') && args.includes('Read') && args.includes('WebFetch'), 'nenhuma ferramenta');
assert.ok(args.includes('--no-session-persistence'));
assert.deepEqual(args.slice(args.indexOf('--model'), args.indexOf('--model') + 2), ['--model', 'sonnet']);
assert.match(cwd, /pedro-/, 'pasta temporária vazia, fora dos projetos');

await assert.rejects(responderComIa({ agente: 'claude', prompt: 'x' }, { claude: '/bin/claude' },
    { executar: async () => ({ killed: false, stdout: JSON.stringify({ is_error: true, result: 'Credit balance is too low' }) }) }), /Credit balance/);
await assert.rejects(responderComIa({ agente: 'claude', prompt: 'x' }, { claude: '/bin/claude' }, { executar: async () => ({ killed: true, stdout: '' }) }), /passou do tempo/);

const enviados = [];
const api = async (caminho, corpo) => {
    enviados.push([caminho, corpo]);
    return caminho === 'suporte/proxima' ? { status: 200, json: { id: 7, agente: 'claude', prompt: 'P' } } : { status: 200, json: { ok: true } };
};
const r = await atenderSuporte('wsl', { api, agentes: { claude: '/bin/claude' }, responder: async () => { throw new Error('máquina sem login'); } });
assert.equal(r.id, 7);
assert.deepEqual(enviados[1], ['suporte/7/resposta', { maquina: 'wsl', texto: null, erro: 'máquina sem login' }], 'o erro também volta, para o Matriz responder sozinho');
assert.equal((await atenderSuporte('wsl', { api: async () => ({ status: 204 }), agentes: {} })).status, 204);
// Fase 2: fotos para a IA.
{
    let visto;
    const executar = async (bin, args, entrada) => { visto = { args, entrada }; return { codigo: 0, killed: false, stdout: '{"type":"system"}\n{"type":"result","result":"<<<PEDRO {} PEDRO>>>","is_error":false}\n' }; };
    const foto = { id: 9, mime: 'image/jpeg', base64: Buffer.from('JPEG').toString('base64') };
    const t = await responderComIa({ agente: 'claude', modelo: 'sonnet', prompt: 'PROMPT', imagens: [foto, { id: 10, mime: 'application/pdf', base64: 'x' }] }, { claude: '/bin/claude' }, { executar });
    assert.equal(t, '<<<PEDRO {} PEDRO>>>');
    assert.ok(visto.args.includes('--input-format') && visto.args.includes('stream-json'), 'com foto, entrada em stream-json');
    const msg = JSON.parse(visto.entrada);
    assert.deepEqual(msg.message.content.map(c => c.type), ['image', 'text'], 'só a foto válida vai, e o prompt por último');
    assert.equal(msg.message.content[0].source.data, foto.base64);
    assert.ok(visto.args.includes('--disallowedTools'), 'continua sem ferramentas');
}
{
    let visto;
    const executar = async (bin, args, entrada, dir) => { visto = args; (await import('node:fs')).writeFileSync(args[args.indexOf('-o') + 1], 'ok'); return { codigo: 0, killed: false, stdout: '' }; };
    await responderComIa({ agente: 'codex', prompt: 'P', imagens: [{ id: 1, mime: 'image/png', base64: 'UE5H' }] }, { codex: '/bin/codex' }, { executar });
    assert.equal(visto[visto.indexOf('-i') + 1].endsWith('.png'), true, 'Codex recebe a foto com -i');
}
// Fase 2: áudio transcrito no lugar do marcador, e a transcrição volta ao Matriz.
{
    const enviados2 = [];
    const api2 = async (caminho, corpo) => { enviados2.push([caminho, corpo]);
        return caminho === 'suporte/proxima' ? { status: 200, json: { id: 8, agente: 'claude', prompt: 'CLIENTE: ⟦AUDIO:5⟧\nCLIENTE: ⟦AUDIO:6⟧', audios: [{ id: 5, extensao: 'ogg', base64: 'T0dH' }] } } : { status: 200, json: { ok: true } }; };
    let prompt;
    await atenderSuporte('wsl', { api: api2, agentes: { claude: '/bin/claude' }, temWhisper: async () => true,
        transcrever: async () => 'a catraca apagou', responder: async job => { prompt = job.prompt; return 'R'; } });
    assert.equal(prompt, 'CLIENTE: [áudio, transcrito] a catraca apagou\nCLIENTE: [áudio não transcrito]');
    assert.deepEqual(enviados2[1][1].transcricoes, [{ id: 5, texto: 'a catraca apagou' }]);
}
// Vídeo (20/10/2026): quadros viram imagens para a IA, a fala entra no marcador e volta ao Matriz.
{
    const enviados3 = [];
    const api3 = async (caminho, corpo) => { enviados3.push([caminho, corpo]);
        return caminho === 'suporte/proxima' ? { status: 200, json: { id: 9, agente: 'claude', prompt: 'CLIENTE: ⟦VIDEO:7⟧', imagens: [{ id: 3, mime: 'image/png', base64: 'UE5H' }],
            videos: [{ id: 7, extensao: 'mp4', base64: 'TVA0' }] } } : { status: 200, json: { ok: true } }; };
    let recebido;
    await atenderSuporte('wsl', { api: api3, agentes: { claude: '/bin/claude' }, temWhisper: async () => true,
        analisarVideo: async (bytes, ext) => { assert.equal(ext, 'mp4'); assert.equal(bytes.toString(), 'MP4'); return { quadros: ['QTE=', 'QTI='], fala: 'ele trava aqui' }; },
        responder: async job => { recebido = job; return 'R'; } });
    assert.equal(recebido.prompt, 'CLIENTE: [VÍDEO nº 7 — 2 quadro(s) dele ANEXADO(S) como imagens, do início ao fim; veja-os] fala no vídeo: ele trava aqui');
    assert.deepEqual(recebido.imagens.map(i => [i.id, i.mime, i.base64]), [[3, 'image/png', 'UE5H'], [7, 'image/jpeg', 'QTE='], [7, 'image/jpeg', 'QTI=']]);
    assert.deepEqual(enviados3[1][1].transcricoes, [{ id: 7, texto: '[vídeo visto] ele trava aqui' }]);

    // Sem conseguir abrir: o marcador diz que fica para a equipe, e nada é registrado como visto.
    enviados3.length = 0;
    await atenderSuporte('wsl', { api: api3, agentes: { claude: '/bin/claude' }, temWhisper: async () => true,
        analisarVideo: async () => null, responder: async job => { recebido = job; return 'R'; } });
    assert.match(recebido.prompt, /não consegui abrir; fica registrado para a equipe técnica/);
    assert.equal(enviados3[1][1].transcricoes, undefined);
}
console.log('PASSOU: suporte — IA sem ferramentas pelo stdin, numa pasta vazia; fotos para a IA (Claude e Codex); áudio transcrito no prompt; vídeo em quadros e fala; resposta e erro voltam ao Matriz.');

// Gravação no Gestor (acesso-interno.md, FR-A8): o pedido vai no script, com --apply,
// sem nova tentativa; o resultado volta ao Matriz; e a ponte atende uma chamada por vez.
{
    const pasta = mkdtempSync(join(tmpdir(), 'ponte-'));
    let script = '';
    let argumentos = [];
    const executar = async (programa, args) => {
        argumentos = args;
        script = readFileSync(join(pasta, 'pedro_gestor_gravar.php'), 'utf8');
        return { stdout: 'lixo\nSUPORTE_GESTOR_GRAVADO:{"ok":true,"modo":"reabrir","numero":"700","id":9}\n' };
    };
    const pedido = { id: 1, modo: 'reabrir', atendimento: '700', cliente_id: 30, descricao: 'x', autor_email: 'f@x' };
    const r = await gravarNoGestor(`py|C:\\tmp\\run_prod.py|C:\\tmp\\secretario_gestor.php|${pasta}`, pedido, { executar });
    assert.deepEqual(r, { ok: true, modo: 'reabrir', numero: '700', id: 9 });
    assert.equal(argumentos.at(-1), '--apply');
    assert.ok(script.includes(`base64_decode('${Buffer.from(JSON.stringify(pedido)).toString('base64')}')`), 'o pedido entra no lugar do marcador do código');
    assert.ok(!existsSync(join(pasta, 'pedro_gestor_gravar.php')), 'o script não fica na pasta da ponte');

    let vezes = 0;
    const semResposta = await gravarNoGestor(`py|s|C:\\tmp\\a.php|${pasta}`, pedido, { executar: async () => { vezes++; return { stdout: '' }; } });
    assert.equal(semResposta.ok, false);
    assert.equal(vezes, 1, 'sem nova tentativa: a ponte pode ter gravado');

    const enviados = [];
    const api = async (rota, corpo) => { enviados.push([rota, corpo]); return rota === 'suporte/gestor/aberturas' ? { status: 200, json: { aberturas: [pedido] } } : { status: 200 }; };
    await gravarAberturas('cfg', 'wsl', { api, gravar: async () => ({ ok: true, modo: 'reabrir', numero: '700' }) });
    assert.deepEqual(enviados[1], ['suporte/gestor/aberturas/1', { maquina: 'wsl', numero: '700', modo: 'reabrir', agendado: false }]);

    const ordem = [];
    await Promise.all([
        naPonte(async () => { ordem.push('a1'); await new Promise(r => setTimeout(r, 30)); ordem.push('a2'); }),
        naPonte(async () => { ordem.push('b1'); ordem.push('b2'); }),
    ]);
    assert.deepEqual(ordem, ['a1', 'a2', 'b1', 'b2'], 'uma chamada da ponte por vez');

    // T-494: ponte presa, nada é reservado — o Matriz dá a abertura como falha, e ela não volta a sair.
    assert.equal(pontePresa(), false, 'ponte livre não está presa');
    let segura;
    const travada = naPonte(() => new Promise(r => { segura = r; }));
    await new Promise(r => setImmediate(r));
    assert.equal(pontePresa(), false, 'rodando há pouco não é presa');
    assert.equal(pontePresa(Date.now() + PONTE_PRESA_MS + 1), true, 'rodando há mais de 60 s é presa');
    segura();
    await travada;
    assert.equal(pontePresa(Date.now() + PONTE_PRESA_MS + 1), false, 'terminou, livre de novo');
    const pedidos = [];
    const apiPresa = async rota => { pedidos.push(rota); return { status: 200, json: { aberturas: [pedido], mudancas: [] } }; };
    assert.deepEqual(await gravarAberturas('cfg', 'wsl', { api: apiPresa, presa: () => true }), { status: 200, feitos: 0, adiado: true });
    assert.deepEqual(await gravarAgenda('cfg', 'wsl', { api: apiPresa, presa: () => true }), { status: 200, feitos: 0, adiado: true });
    assert.deepEqual(pedidos, [], 'com a ponte presa, nem pede a lista (pedir é reservar)');
}
console.log('PASSOU: suporte — gravação no Gestor com --apply e sem repetir; o número volta ao Matriz; a ponte atende um por vez e, presa, não reserva.');

// Contatos identificados pelo Pedro (T-478, com a T-479 do Gestor): o contato vai no script,
// com --apply; o resultado volta ao Matriz, e a falha também.
{
    const pasta = mkdtempSync(join(tmpdir(), 'ponte-'));
    let script = '';
    let argumentos = [];
    const contato = { id: 4, cliente_id: 13, nome: 'João', papel: 'porteiro', telefone: '5527988887777', telefone_chave: '2788887777' };
    const r = await gravarContatoNoGestor(`py|C:\\tmp\\run_prod.py|C:\\tmp\\secretario_gestor.php|${pasta}`, contato, { executar: async (programa, args) => {
        argumentos = args;
        script = readFileSync(join(pasta, 'pedro_gestor_contato.php'), 'utf8');
        return { stdout: 'SUPORTE_GESTOR_CONTATO:{"ok":true,"id":77,"nome":"João Carlos","papel":"porteiro"}\n' };
    } });
    assert.deepEqual(r, { ok: true, id: 77, nome: 'João Carlos', papel: 'porteiro' });
    assert.equal(argumentos.at(-1), '--apply');
    assert.ok(script.includes(`base64_decode('${Buffer.from(JSON.stringify(contato)).toString('base64')}')`));
    assert.ok(script.includes('ON DUPLICATE KEY UPDATE telefone = VALUES(telefone), visto_em = VALUES(visto_em), updated_at = VALUES(updated_at), deleted_at = NULL'), 'o upsert combinado com o Gestor: nome e papel não mudam');
    assert.ok(!existsSync(join(pasta, 'pedro_gestor_contato.php')), 'o script não fica na pasta da ponte');

    const enviados = [];
    const api = async (rota, corpo) => { enviados.push([rota, corpo]); return rota === 'suporte/gestor/contatos' ? { status: 200, json: { contatos: [contato, { ...contato, id: 5 }] } } : { status: 200 }; };
    let vez = 0;
    await gravarContatos('cfg', 'wsl', { api, gravar: async () => (++vez === 1 ? { ok: true, id: 77 } : { ok: false, erro: 'cliente inexistente ou excluído no Gestor' }) });
    assert.deepEqual(enviados.slice(1), [
        ['suporte/gestor/contatos/4', { maquina: 'wsl', ok: true }],
        ['suporte/gestor/contatos/5', { maquina: 'wsl', ok: false, erro: 'cliente inexistente ou excluído no Gestor' }],
    ]);
}
console.log('PASSOU: suporte — contato identificado gravado no Gestor com --apply e o upsert combinado; resultado e falha voltam ao Matriz.');

// Orçamento de um proprietário (pedro-orcamento): o pedido vai no script, com --apply e sem nova
// tentativa; número, total e links voltam ao Matriz; a recusa do Gestor também; ponte presa não reserva.
{
    const pasta = mkdtempSync(join(tmpdir(), 'ponte-'));
    let script = '';
    let argumentos = [];
    let vezes = 0;
    const orcamento = { id: 12, chave: 'o41-20261103100000', autor_email: 'felipe@gestor.local', cliente_id: 501, empresa_id: 3, sem_nf: false,
        itens: [{ nome: 'Manutenção do motor', tipo: 'servico', quantidade: 1, valor_unitario: 450 }] };
    const r = await gravarOrcamentoNoGestor(`py|C:\\tmp\\run_prod.py|C:\\tmp\\secretario_gestor.php|${pasta}`, orcamento, { executar: async (programa, args) => {
        vezes++;
        argumentos = args;
        script = readFileSync(join(pasta, 'pedro_gestor_orcamento.php'), 'utf8');
        return { stdout: 'ruído\nSUPORTE_ORCAMENTO:{"ok":true,"id":991,"numero":"045/2026","empresa":"INVEST","valor_total":517.5,"imposto_nf_percentual":15,"sem_nf":false,"ja_estava":false,"link":"https://g/orcamentos/991","pdf":"https://g/orcamentos/991/imprimir","ensaio":false}\n' };
    } });
    assert.equal(r.numero, '045/2026');
    assert.equal(argumentos.at(-1), '--apply');
    assert.equal(argumentos[1], 'C:\\tmp\\pedro_gestor_orcamento.php', 'o script vai na pasta da ponte, do lado do Windows');
    assert.ok(script.includes(`base64_decode('${Buffer.from(JSON.stringify(orcamento)).toString('base64')}')`), 'o pedido entra no lugar do marcador');
    assert.ok(script.includes('OrcamentoPeloPedro'), 'a regra é a do Gestor');
    assert.ok(!existsSync(join(pasta, 'pedro_gestor_orcamento.php')), 'o script não fica na pasta da ponte');
    const semResposta = await gravarOrcamentoNoGestor(`py|s|C:\\tmp\\a.php|${pasta}`, orcamento, { executar: async () => { vezes++; return { stdout: '' }; } });
    assert.deepEqual(semResposta, { ok: false, erro: 'a ponte não devolveu resposta — conferir no Gestor antes de repetir' });
    assert.equal(vezes, 2, 'sem nova tentativa: a ponte pode ter gravado');

    const enviados = [];
    const api = async (rota, corpo) => { enviados.push([rota, corpo]); return rota === 'suporte/gestor/orcamentos' ? { status: 200, json: { orcamentos: [orcamento, { ...orcamento, id: 13 }] } } : { status: 200 }; };
    let vez = 0;
    await gravarOrcamentos('cfg', 'wsl', { api, presa: () => false, gravar: async () => (++vez === 1
        ? { ok: true, id: 991, numero: '045/2026', empresa: 'INVEST', valor_total: 517.5, imposto_nf_percentual: 15, link: 'https://g/orcamentos/991', pdf: 'https://g/orcamentos/991/imprimir', ja_estava: false }
        : { ok: false, erro: 'o atendimento nº 812 é de outro cliente' }) });
    assert.deepEqual(enviados.slice(1), [
        ['suporte/gestor/orcamentos/12', { maquina: 'wsl', ok: true, orcamento_id: 991, numero: '045/2026', empresa: 'INVEST', valor_total: 517.5, imposto_nf_percentual: 15,
            link: 'https://g/orcamentos/991', pdf: 'https://g/orcamentos/991/imprimir', ja_estava: false }],
        ['suporte/gestor/orcamentos/13', { maquina: 'wsl', ok: false, erro: 'o atendimento nº 812 é de outro cliente' }],
    ]);
    const pedidos = [];
    assert.deepEqual(await gravarOrcamentos('cfg', 'wsl', { api: async rota => { pedidos.push(rota); return { status: 200, json: { orcamentos: [orcamento] } }; }, presa: () => true }),
        { status: 200, feitos: 0, adiado: true });
    assert.deepEqual(pedidos, [], 'com a ponte presa, nem pede a lista (pedir é reservar)');
}
console.log('PASSOU: suporte — orçamento gravado no Gestor com --apply e sem repetir; número, total e links voltam ao Matriz; ponte presa não reserva.');

// Os vídeos tutoriais (pedro-tutoriais-em-video): o marcador vira a seção, a lista oferecida volta ao
// Matriz, e a máquina manda o vídeo da pasta, relendo o catálogo.
{
    const resposta = (json = {}) => async (caminho, corpo) => { enviados.push([caminho, corpo]);
        return caminho === 'suporte/proxima' ? { status: 200, json } : { status: 200, json: { ok: true, tutorial: true } }; };
    // Sem o campo no pedido: tudo como antes, byte a byte.
    enviados.length = 0;
    let prompt;
    const semCampo = await atenderSuporte('wsl', { api: resposta({ id: 20, agente: 'claude', prompt: 'P ⟦AUDIO:1⟧ fim' }), agentes: { claude: '/bin/claude' }, tutoriais: '/pasta',
        escolherTutoriais: async () => { throw new Error('não deveria escolher'); }, lerTutoriais: async () => { throw new Error('não deveria ler'); }, responder: async job => { prompt = job.prompt; return 'R'; } });
    assert.equal(prompt, 'P [áudio não transcrito] fim');
    assert.deepEqual(enviados[1], ['suporte/20/resposta', { maquina: 'wsl', texto: 'R', erro: null }], 'sem a lista no corpo');
    assert.equal(semCampo.tutorial, true, 'o Matriz diz que nasceu envio: a volta dos vídeos vem logo');

    // Com o campo: a consulta leva a transcrição do áudio de agora, e a seção entra no lugar do marcador.
    enviados.length = 0;
    let pedido;
    const lista = [{ sistema: 'AlfaGym', codigo: 'GYM-004', titulo: 'Cadastrar um novo aluno', status: 'rascunho' }];
    await atenderSuporte('wsl', { api: resposta({ id: 21, agente: 'claude', prompt: 'ANTES\n⟦TUTORIAIS⟧\nCLIENTE: ⟦AUDIO:5⟧', audios: [{ id: 5, extensao: 'ogg', base64: 'T0dH' }],
        tutoriais: { sistemas: ['AlfaGym'], consulta: 'bom dia', contexto: 'cliente' } }), agentes: { claude: '/bin/claude' }, tutoriais: '/pasta', lerTutoriais: async () => [],
        temWhisper: async () => true, transcrever: async () => 'como cadastro um aluno novo',
        escolherTutoriais: async (raiz, p) => { pedido = [raiz, p]; return { secao: 'SECAO $& $1', lista }; }, responder: async job => { prompt = job.prompt; return 'R'; } });
    assert.deepEqual(pedido, ['/pasta', { sistemas: ['AlfaGym'], consulta: 'como cadastro um aluno novo\nbom dia', contexto: 'cliente' }]);
    assert.equal(prompt, 'ANTES\nSECAO $& $1\nCLIENTE: [áudio, transcrito] como cadastro um aluno novo', 'a seção entra literal, sem os padrões do replace');
    assert.deepEqual(enviados[1][1].tutoriais, lista);

    // O pedido da equipe (FR-023) leva o contexto à escolha; valor estranho vale como cliente, o mais restrito.
    for (const [contexto, esperado] of [['casa', 'casa'], ['outro', 'cliente']]) {
        await atenderSuporte('wsl', { api: resposta({ id: 23, agente: 'claude', prompt: 'A ⟦TUTORIAIS⟧', tutoriais: { sistemas: null, consulta: 'manda o GYM-004', contexto } }),
            agentes: { claude: '/bin/claude' }, tutoriais: '/pasta', lerTutoriais: async () => [],
            escolherTutoriais: async (raiz, p) => { pedido = p; return { secao: 'S', lista: [] }; }, responder: async () => 'R' });
        assert.equal(pedido.contexto, esperado);
    }

    // Sem a pasta configurada: a seção diz que não há, e a lista vai vazia.
    enviados.length = 0;
    await atenderSuporte('wsl', { api: resposta({ id: 22, agente: 'claude', prompt: 'A ⟦TUTORIAIS⟧', tutoriais: { sistemas: null, consulta: 'x', contexto: 'casa' } }),
        agentes: { claude: '/bin/claude' }, tutoriais: '', responder: async job => { prompt = job.prompt; return 'R'; } });
    assert.equal(prompt, `A ${SEM_TUTORIAIS}`);
    assert.deepEqual(enviados[1][1].tutoriais, []);

    // O envio: relê o catálogo; fora de uso, sem arquivo e grande demais não leem o mp4.
    const dir = mkdtempSync(join(tmpdir(), 'tutoriais-envio-'));
    const catalogo = [
        { sistema: 'AlfaGym', codigo: 'GYM-004', titulo: 'Cadastrar um novo aluno', status: 'rascunho', dir: join(dir, 'GYM-004') },
        { sistema: 'AlfaGym', codigo: 'GYM-015', titulo: 'Registrar o pagamento', status: 'aprovado', dir: join(dir, 'GYM-015') },
        { sistema: 'AlfaGym', codigo: 'GYM-100', titulo: 'Editar aluno', status: 'aprovado', dir: join(dir, 'GYM-100') },
    ];
    const pedidos = [];
    const arquivos = [];
    const lidos = [];
    const envios = [{ id: 1, sistema: 'AlfaGym', codigo: 'GYM-004' }, { id: 2, sistema: 'AlfaGym', codigo: 'GYM-M13' }, { id: 3, sistema: 'AlfaGym', codigo: 'GYM-015' },
        { id: 4, sistema: 'AlfaGym', codigo: 'GYM-100' }, { id: 5, sistema: 'AlfaJornada', codigo: 'GYM-004' }];
    const api = async (caminho, corpo) => { pedidos.push([caminho, corpo]); return caminho === 'suporte/tutoriais' ? { status: 200, json: { envios } } : { status: 200 }; };
    let lidoCom;
    const r = await enviarTutoriais('/pasta', 'wsl', { api, ler: async (raiz, status) => { lidoCom = status; return catalogo; },
        tamanho: async f => { if (f.includes('GYM-015')) throw new Error('ENOENT'); return f.includes('GYM-100') ? ARQUIVO_MAXIMO + 1 : 900_000; },
        lerArquivo: async f => { lidos.push(f); return Buffer.from('MP4'); },
        apiArquivo: async (caminho, campos, conteudo, nome) => { arquivos.push([caminho, campos, conteudo.toString(), nome]); return 200; } });
    assert.deepEqual(r, { status: 200, feitos: 5 });
    assert.deepEqual(pedidos, [['suporte/tutoriais', { maquina: 'wsl' }],
        ['suporte/tutoriais/2', { maquina: 'wsl', nao_enviado: 'fora de uso no catálogo' }],
        ['suporte/tutoriais/3', { maquina: 'wsl', nao_enviado: 'arquivo ausente' }],
        ['suporte/tutoriais/4', { maquina: 'wsl', nao_enviado: 'arquivo grande demais' }],
        ['suporte/tutoriais/5', { maquina: 'wsl', nao_enviado: 'fora de uso no catálogo' }]], 'o sistema também tem de bater');
    assert.deepEqual(arquivos, [['suporte/tutoriais/1', { maquina: 'wsl' }, 'MP4', 'tutorial-whatsapp.mp4']], 'o campo "arquivo" vai pelo apiArquivo');
    assert.deepEqual(lidos, [join(dir, 'GYM-004', 'tutorial-whatsapp.mp4')], 'só o que vai sai do disco');
    assert.ok(lidoCom.has('aguardando_versao_do_app') && lidoCom.has('rascunho'), 'o catálogo é lido inteiro; quem filtra é o envio');

    // O que espera a versão do app: sai para a equipe (FR-023), nunca para o cliente (FR-006).
    const aguardando = [...catalogo, { sistema: 'AlfaGym', codigo: 'GYM-M13', titulo: 'Nova tela de treinos', status: 'aguardando_versao_do_app', dir: join(dir, 'GYM-M13') }];
    const deCadaUm = [{ id: 7, sistema: 'AlfaGym', codigo: 'GYM-M13', casa: true }, { id: 8, sistema: 'AlfaGym', codigo: 'GYM-M13', casa: false },
        { id: 9, sistema: 'AlfaGym', codigo: 'GYM-M13' }];
    pedidos.length = 0;
    arquivos.length = 0;
    await enviarTutoriais('/pasta', 'wsl', { api: async (caminho, corpo) => { pedidos.push([caminho, corpo]); return caminho === 'suporte/tutoriais' ? { status: 200, json: { envios: deCadaUm } } : { status: 200 }; },
        ler: async () => aguardando, tamanho: async () => 900_000, lerArquivo: async () => Buffer.from('MP4'),
        apiArquivo: async (caminho, campos, conteudo, nome) => { arquivos.push(caminho); return 200; } });
    assert.deepEqual(arquivos, ['suporte/tutoriais/7']);
    assert.deepEqual(pedidos.slice(1), [['suporte/tutoriais/8', { maquina: 'wsl', nao_enviado: 'fora de uso no catálogo' }],
        ['suporte/tutoriais/9', { maquina: 'wsl', nao_enviado: 'fora de uso no catálogo' }]], 'sem a marca, vale a regra do cliente');

    // A pasta sumiu entre a escolha e o envio.
    pedidos.length = 0;
    await enviarTutoriais('/pasta', 'wsl', { api, ler: async () => { throw new Error('ENOENT'); }, apiArquivo: async () => { throw new Error('não deveria enviar'); } });
    assert.deepEqual(pedidos.slice(1).map(p => p[1].nao_enviado), Array(5).fill('pasta fora do alcance'));
    // Matriz sem a rota (publicado antes dele) ou conta que não atende: nada a fazer.
    assert.deepEqual(await enviarTutoriais('/pasta', 'wsl', { api: async () => ({ status: 404 }), apiArquivo: async () => 200 }), { status: 404, feitos: 0 });
    rmSync(dir, { recursive: true, force: true });
}
console.log('PASSOU: suporte — tutoriais: marcador trocado, lista oferecida no corpo, sem o campo nada muda; o vídeo sai só se ainda está em uso, existe e cabe.');
