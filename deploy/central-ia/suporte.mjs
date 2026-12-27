import { execFile, spawn } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, unlinkSync, writeFileSync } from 'node:fs';
import { readFile, stat } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import { modeloArgs, permissoes } from './politica.mjs';
import { analisarVideoCurto, transcreverAudioCurto, whisperInstalado } from './transcricao.mjs';
import { ARQUIVO_MAXIMO, DA_CASA, EM_USO, lerCatalogos, tutoriaisParaOPedido, VIDEO } from './tutoriais.mjs';

/**
 * O Pedro, atendente do suporte no WhatsApp (docs/specs/suporte-pedro-whatsapp).
 * A mesma IA da Central (o Claude ou o Codex desta máquina), numa vaga SÓ DO
 * SUPORTE — nunca espera os pedidos de código — e SEM NENHUMA FERRAMENTA: a
 * mensagem do cliente é texto de terceiro e pode tentar dar ordens à IA. Sem
 * pasta de projeto: roda numa pasta temporária vazia.
 */
export const TEMPO_MS = 90_000;

/** Tempo total para transcrever os áudios de um pedido do Pedro. */
export const ORCAMENTO_AUDIO_MS = 70_000;

function rodar(bin, args, entrada, cwd, timeoutMs) {
    return new Promise((resolve, reject) => {
        const filho = spawn(bin, args, { cwd, stdio: ['pipe', 'pipe', 'pipe'] });
        let stdout = '';
        let stderr = '';
        let killed = false;
        const relogio = setTimeout(() => { killed = true; filho.kill('SIGKILL'); }, timeoutMs);
        filho.stdout.on('data', d => { if (stdout.length < 4_000_000) stdout += d; });
        filho.stderr.on('data', d => { if (stderr.length < 100_000) stderr += d; });
        filho.on('error', e => { clearTimeout(relogio); reject(e); });
        filho.on('close', codigo => { clearTimeout(relogio); resolve({ codigo, stdout, stderr, killed }); });
        filho.stdin.end(entrada);
    });
}

/** O texto que a IA devolveu para o pedido (o bloco <<<PEDRO … PEDRO>>> é conferido no Matriz). */
export async function responderComIa(job, agentes, { executar = rodar, tempoMs = TEMPO_MS } = {}) {
    const dir = mkdtempSync(join(tmpdir(), 'pedro-'));
    // As fotos que o cliente mandou (Fase 2): o Pedro as vê junto do prompt.
    const imagens = (job.imagens || []).filter(i => /^image\/(jpeg|png|webp)$/.test(i.mime) && typeof i.base64 === 'string' && i.base64);
    try {
        if (job.agente === 'codex') {
            if (!agentes.codex) throw new Error('Codex não instalado nesta máquina');
            const saida = join(dir, 'resposta.txt');
            const fotos = imagens.map((img, n) => {
                const arq = join(dir, `foto-${n}.${img.mime.split('/')[1].replace('jpeg', 'jpg')}`);
                writeFileSync(arq, Buffer.from(img.base64, 'base64'));
                return arq;
            });
            const args = ['exec', '--json', '-o', saida, '--skip-git-repo-check', ...permissoes('codex', 'leitura', { semFerramentas: true }),
                ...modeloArgs('codex', job.modelo), '-c', 'forced_login_method="chatgpt"', ...fotos.flatMap(f => ['-i', f]), '-'];
            const r = await executar(agentes.codex, args, job.prompt, dir, tempoMs);
            if (r.killed) throw new Error('a IA passou do tempo');
            return readFileSync(saida, 'utf8');
        }
        if (!agentes.claude) throw new Error('Claude não instalado nesta máquina');
        // Com foto, o prompt vai como mensagem stream-json com os blocos de imagem
        // (testado em 20/10/2026, sem nenhuma ferramenta liberada); sem foto, texto puro.
        const comFotos = imagens.length > 0;
        const args = ['-p', ...(comFotos ? ['--input-format', 'stream-json', '--output-format', 'stream-json', '--verbose'] : ['--output-format', 'json']), '--no-session-persistence',
            ...permissoes('claude', 'leitura', { semFerramentas: true }), ...modeloArgs('claude', job.modelo)];
        const entrada = comFotos
            ? JSON.stringify({ type: 'user', message: { role: 'user', content: [
                ...imagens.map(i => ({ type: 'image', source: { type: 'base64', media_type: i.mime, data: i.base64 } })),
                { type: 'text', text: job.prompt }] } }) + '\n'
            : job.prompt;
        const r = await executar(agentes.claude, args, entrada, dir, tempoMs);
        if (r.killed) throw new Error('a IA passou do tempo');
        let j;
        // Com --verbose (stream-json), o resultado é a linha de tipo "result".
        const linhas = r.stdout.trim().split('\n');
        try { j = JSON.parse(linhas.reverse().find(l => l.includes('"type":"result"')) || linhas[0]); } catch { throw new Error('resposta ilegível do Claude'); }
        if (j.is_error || typeof j.result !== 'string') throw new Error(String(j.result || j.subtype || 'o Claude não respondeu').slice(0, 200));
        return j.result;
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
}

/**
 * Uma rodada: pega o próximo pedido do suporte e devolve a resposta (ou o erro).
 * @returns {Promise<{status: number, id?: number, ms?: number, erro?: string}>}
 */
export async function atenderSuporte(maquina, { api, agentes, responder = responderComIa, transcrever = transcreverAudioCurto, analisarVideo = analisarVideoCurto, temWhisper = whisperInstalado,
    tutoriais = '', escolherTutoriais = tutoriaisParaOPedido, lerTutoriais = lerCatalogos }) {
    const r = await api('suporte/proxima', { maquina });
    if (r.status !== 200 || !r.json?.id) return { status: r.status };
    const inicio = Date.now();
    // Os tutoriais em vídeo (pedro-tutoriais-em-video) só quando o Matriz pede: conversa identificada ou da
    // casa. A primeira leitura do OneDrive é a lenta (6,75 s em 26/12/2026): ela já começa aqui, junto
    // das transcrições, e a escolha, que precisa do que o cliente disse no áudio, encontra a pasta no cache.
    const pedeTutoriais = r.json.tutoriais && typeof r.json.tutoriais === 'object';
    if (pedeTutoriais && tutoriais) lerTutoriais(tutoriais).catch(() => {});
    // Áudios do cliente: transcritos aqui, sem rede, e o texto entra no prompt no
    // lugar do marcador (⟦AUDIO:id⟧). Sem Whisper ou com falha: "não transcrito".
    const transcricoes = [];
    const audios = r.json.audios || [];
    // Vídeos (20/10/2026): quadros que viram fotos para a IA, e a fala transcrita.
    const videos = r.json.videos || [];
    const vistos = [];
    if ((audios.length || videos.length) && await temWhisper()) {
        // Orçamento: o Gestor manda o menu se o Pedro passar de 2 min; a IA ainda precisa do tempo dela.
        const limite = Date.now() + ORCAMENTO_AUDIO_MS;
        for (const v of videos) {
            const resta = limite - Date.now();
            if (resta < 15_000) break;
            const visto = await analisarVideo(Buffer.from(String(v.base64 || ''), 'base64'), v.extensao, tmpdir(), { timeoutMs: resta });
            if (!visto) continue;
            vistos.push({ id: v.id, ...visto });
            // Registrado como "transcrição" do vídeo: o Matriz não o manda de novo no próximo pedido.
            transcricoes.push({ id: v.id, texto: visto.fala ? `[vídeo visto] ${visto.fala}` : '[vídeo visto, sem fala]' });
        }
        for (const a of audios) {
            const resta = limite - Date.now();
            if (resta < 15_000) break;
            const texto = await transcrever(Buffer.from(String(a.base64 || ''), 'base64'), a.extensao, tmpdir(), { timeoutMs: resta });
            if (texto) transcricoes.push({ id: a.id, texto });
        }
    }
    const job = { ...r.json,
        imagens: [...(r.json.imagens || []), ...vistos.flatMap(v => v.quadros.map(base64 => ({ id: v.id, mime: 'image/jpeg', base64 })))],
        prompt: String(r.json.prompt || '').replace(/⟦AUDIO:(\d+)⟧/g, (_, id) => {
            const t = transcricoes.find(x => String(x.id) === id);
            return t ? `[áudio, transcrito] ${t.texto}` : '[áudio não transcrito]';
        }).replace(/⟦VIDEO:(\d+)⟧/g, (_, id) => {
            const v = vistos.find(x => String(x.id) === id);
            if (!v) return '[vídeo — não consegui abrir; fica registrado para a equipe técnica]';
            return `[VÍDEO nº ${id} — ${v.quadros.length} quadro(s) dele ANEXADO(S) como imagens, do início ao fim; veja-os]`
                + (v.fala ? ` fala no vídeo: ${v.fala}` : ' (sem fala)');
        }) };
    // A seção no lugar do marcador, e a lista do que foi oferecido volta ao Matriz, que só aceita dela (FR-016).
    let oferecidos = null;
    if (pedeTutoriais) {
        const consulta = [...transcricoes.map(t => t.texto), String(r.json.tutoriais.consulta || '')].filter(Boolean).join('\n');
        const t = await escolherTutoriais(tutoriais, { sistemas: r.json.tutoriais.sistemas ?? null, consulta, contexto: r.json.tutoriais.contexto === 'casa' ? 'casa' : 'cliente' });
        job.prompt = job.prompt.replace('⟦TUTORIAIS⟧', () => t.secao);
        oferecidos = t.lista;
    }
    let texto = null;
    let erro = null;
    try { texto = await responder(job, agentes); } catch (e) { erro = String(e.message || e).slice(0, 400); }
    const enviada = await api(`suporte/${r.json.id}/resposta`, { maquina, texto, erro, ...(transcricoes.length ? { transcricoes } : {}), ...(oferecidos ? { tutoriais: oferecidos } : {}) });
    return { status: 200, id: r.json.id, ms: Date.now() - inicio, erro: erro || undefined, ...(enviada?.json?.tutorial ? { tutorial: true } : {}) };
}

/**
 * Onde está o vídeo de um envio, ou por que ele não sai (contrato runner-tutoriais §4). O catálogo é
 * relido: o tutorial pode ter saído de uso entre a escolha e o envio (edge case da spec). O pedido da
 * equipe (`casa`, FR-023) também leva o que espera a versão do app; o do cliente, nunca (FR-006).
 */
async function videoDoEnvio(catalogo, envio, tamanho) {
    if (!catalogo) return { motivo: 'pasta fora do alcance' };
    const t = catalogo.find(x => x.sistema === envio.sistema && x.codigo === envio.codigo);
    if (!t || !(envio.casa === true ? DA_CASA : EM_USO).has(t.status)) return { motivo: 'fora de uso no catálogo' };
    const arquivo = join(t.dir, VIDEO);
    let bytes;
    try { bytes = await tamanho(arquivo); } catch { return { motivo: 'arquivo ausente' }; }
    return bytes > ARQUIVO_MAXIMO ? { motivo: 'arquivo grande demais' } : { arquivo };
}

/**
 * Os vídeos que o Matriz deixou para esta máquina mandar (pedro-tutoriais-em-video), um por vez e sem nova
 * tentativa: o Matriz só aceita o resultado de envio reservado, e o Gestor não repete a mesma chave (FR-015).
 * O arquivo sai da pasta do OneDrive direto para a requisição, sem cópia aqui (FR-017).
 */
export async function enviarTutoriais(raiz, maquina, { api, apiArquivo, log = () => {}, ler = lerCatalogos, lerArquivo = readFile, tamanho = async f => (await stat(f)).size }) {
    const r = await api('suporte/tutoriais', { maquina });
    if (r.status !== 200) return { status: r.status, feitos: 0 };
    const envios = r.json?.envios || [];
    if (!envios.length) return { status: 200, feitos: 0 };
    let catalogo = null;
    try { catalogo = await ler(raiz, DA_CASA); } catch {}
    let feitos = 0;
    for (const e of envios) {
        const v = await videoDoEnvio(catalogo, e, tamanho);
        let status;
        if (v.motivo) {
            status = (await api(`suporte/tutoriais/${e.id}`, { maquina, nao_enviado: v.motivo })).status;
        } else {
            const st = await apiArquivo(`suporte/tutoriais/${e.id}`, { maquina }, await lerArquivo(v.arquivo), VIDEO);
            status = typeof st === 'number' ? st : st?.status;
        }
        log(`suporte: tutorial ${e.codigo} ${v.motivo ? `não enviado (${v.motivo})` : 'enviado ao Matriz'} → ${status}`);
        feitos++;
    }
    return { status: 200, feitos };
}

// ── O retrato do Gestor, SÓ LEITURA (Felipe, 20/10/2026) ────────────────────
// Mesma ponte e mesmo `CENTRAL_IA_GESTOR="programa|ponte|script|pasta"` do
// retrato do Secretário. O `script` diz a pasta do lado do Windows (onde a
// ponte lê) e a `pasta`, a mesma pasta do lado do WSL (onde este código copia o
// script). Nunca passa --apply; o script recusa APPLY=1, abre a sessão READ
// ONLY e desfaz a transação.
const execP = promisify(execFile);
const AQUI = dirname(fileURLToPath(import.meta.url));

/** O retrato do Gestor: clientes ativos com telefones, atendimentos recentes e assuntos. */
export async function lerGestorParaPedro(config, { executar = execP, tentativas = 3 } = {}) {
    const [programa, script, arquivoWin, pasta] = String(config || '').split('|');
    if (!programa || !script || !arquivoWin || !pasta) throw new Error('CENTRAL_IA_GESTOR incompleto');
    const nome = 'pedro_gestor_ler.php';
    const local = join(pasta, nome);
    writeFileSync(local, readFileSync(join(AQUI, 'suporte_gestor_ler.php'), 'utf8'));
    try {
        let falha;
        // A chamada do WSL ao Python do Windows às vezes cai (vsock): tenta de novo.
        for (let i = 1; i <= tentativas; i++) {
            try {
                const { stdout } = await executar(programa, [script, `${arquivoWin.replace(/[\\/][^\\/]*$/, '')}\\${nome}`],
                    { cwd: pasta, timeout: 180000, maxBuffer: 16 * 1024 * 1024 });
                const l = String(stdout).split(/\r?\n/).find(x => x.startsWith('SUPORTE_GESTOR:'));
                const r = l ? JSON.parse(l.slice('SUPORTE_GESTOR:'.length)) : null;
                if (!r || !Array.isArray(r.clientes) || !Array.isArray(r.atendimentos)) throw new Error('saída da ponte sem o retrato');
                return r;
            } catch (e) {
                falha = e;
                if (i < tentativas) await new Promise(res => setTimeout(res, 3000 * i));
            }
        }
        throw falha;
    } finally {
        try { unlinkSync(local); } catch {}
    }
}

/**
 * Uma chamada da ponte do Gestor por vez nesta máquina: ela grava o script num
 * nome fixo no servidor (_run.php), e duas ao mesmo tempo trocariam um script pelo
 * outro — a leitura do Secretário rodaria a gravação do Pedro, ou o contrário.
 */
let filaDaPonte = Promise.resolve();
// Desde quando a chamada da vez está rodando (0 = ponte livre).
let ponteRodandoDesde = 0;
export function naPonte(fn) {
    const rodar = async () => {
        ponteRodandoDesde = Date.now();
        try { return await fn(); } finally { ponteRodandoDesde = 0; }
    };
    const vez = filaDaPonte.then(rodar, rodar);
    filaDaPonte = vez.catch(() => {});
    return vez;
}

/**
 * A chamada da vez roda há mais que isso: a ponte está presa (23/10/2026: das 08:59 em diante
 * nada andou). Reservar agora deixaria o pedido na fila atrás dela, e ele seria gravado quando
 * ela destravasse — depois de o Matriz ter dito "lance à mão" (T-494). Sem reservar, ele vence
 * pendente no Matriz e nunca mais é oferecido: o aviso de falha passa a ser verdade.
 */
export const PONTE_PRESA_MS = 60_000;
export function pontePresa(agora = Date.now()) {
    return ponteRodandoDesde > 0 && agora - ponteRodandoDesde > PONTE_PRESA_MS;
}

/**
 * Grava UM atendimento no Gestor (novo, vincular ou reabrir) pela ponte, com
 * --apply (acesso-interno.md, FR-A8; Felipe, 21/10/2026: "sempre ir para o Gestor").
 * Sem nova tentativa: a ponte pode cair DEPOIS de gravar, e repetir abriria dois.
 * Sem a linha de resposta, devolve erro e a equipe confere no Gestor.
 */
export async function gravarNoGestor(config, pedido, { executar = execP } = {}) {
    const [programa, script, arquivoWin, pasta] = String(config || '').split('|');
    if (!programa || !script || !arquivoWin || !pasta) throw new Error('CENTRAL_IA_GESTOR incompleto');
    const nome = 'pedro_gestor_gravar.php';
    const local = join(pasta, nome);
    const dados = Buffer.from(JSON.stringify(pedido), 'utf8').toString('base64');
    writeFileSync(local, readFileSync(join(AQUI, 'suporte_gestor_gravar.php'), 'utf8').replace("'__DADOS__'", `'${dados}'`));
    try {
        const { stdout } = await executar(programa, [script, `${arquivoWin.replace(/[\\/][^\\/]*$/, '')}\\${nome}`, '--apply'],
            { cwd: pasta, timeout: 180000, maxBuffer: 4 * 1024 * 1024 });
        const l = String(stdout).split(/\r?\n/).find(x => x.startsWith('SUPORTE_GESTOR_GRAVADO:'));
        if (!l) return { ok: false, erro: 'a ponte não devolveu resposta — conferir no Gestor antes de repetir' };
        return JSON.parse(l.slice('SUPORTE_GESTOR_GRAVADO:'.length));
    } catch (e) {
        return { ok: false, erro: `a ponte falhou (${String(e.message).slice(0, 120)}) — conferir no Gestor antes de repetir` };
    } finally {
        try { unlinkSync(local); } catch {}
    }
}

/**
 * UMA mudança da agenda dos técnicos no Gestor (pedro-dia-do-tecnico, contrato §3), com --apply.
 * Sem nova tentativa: o script já é idempotente, mas a ponte pode cair depois de gravar.
 */
export async function gravarAgendaNoGestor(config, mudanca, { executar = execP } = {}) {
    const [programa, script, arquivoWin, pasta] = String(config || '').split('|');
    if (!programa || !script || !arquivoWin || !pasta) throw new Error('CENTRAL_IA_GESTOR incompleto');
    const nome = 'pedro_gestor_agenda.php';
    const local = join(pasta, nome);
    const dados = Buffer.from(JSON.stringify(mudanca), 'utf8').toString('base64');
    writeFileSync(local, readFileSync(join(AQUI, 'suporte_gestor_agenda.php'), 'utf8').replace("'__DADOS__'", `'${dados}'`));
    try {
        const { stdout } = await executar(programa, [script, `${arquivoWin.replace(/[\\/][^\\/]*$/, '')}\\${nome}`, '--apply'],
            { cwd: pasta, timeout: 180000, maxBuffer: 4 * 1024 * 1024 });
        const l = String(stdout).split(/\r?\n/).find(x => x.startsWith('SUPORTE_AGENDA:'));
        if (!l) return { ok: false, erro: 'a ponte não devolveu resposta — conferir no Gestor antes de repetir' };
        return JSON.parse(l.slice('SUPORTE_AGENDA:'.length));
    } catch (e) {
        return { ok: false, erro: `a ponte falhou (${String(e.message).slice(0, 120)}) — conferir no Gestor antes de repetir` };
    } finally {
        try { unlinkSync(local); } catch {}
    }
}

/**
 * UM contato identificado pelo Pedro no Gestor (T-478, com a T-479 do Gestor), com --apply.
 * Sem nova tentativa aqui: o upsert do Gestor é idempotente, e o que falhar fica registrado
 * no Matriz para a equipe ver.
 */
export async function gravarContatoNoGestor(config, contato, { executar = execP } = {}) {
    const [programa, script, arquivoWin, pasta] = String(config || '').split('|');
    if (!programa || !script || !arquivoWin || !pasta) throw new Error('CENTRAL_IA_GESTOR incompleto');
    const nome = 'pedro_gestor_contato.php';
    const local = join(pasta, nome);
    const dados = Buffer.from(JSON.stringify(contato), 'utf8').toString('base64');
    writeFileSync(local, readFileSync(join(AQUI, 'suporte_gestor_contato.php'), 'utf8').replace("'__DADOS__'", `'${dados}'`));
    try {
        const { stdout } = await executar(programa, [script, `${arquivoWin.replace(/[\\/][^\\/]*$/, '')}\\${nome}`, '--apply'],
            { cwd: pasta, timeout: 180000, maxBuffer: 4 * 1024 * 1024 });
        const l = String(stdout).split(/\r?\n/).find(x => x.startsWith('SUPORTE_GESTOR_CONTATO:'));
        if (!l) return { ok: false, erro: 'a ponte não devolveu resposta' };
        return JSON.parse(l.slice('SUPORTE_GESTOR_CONTATO:'.length));
    } catch (e) {
        return { ok: false, erro: `a ponte falhou (${String(e.message).slice(0, 120)})` };
    } finally {
        try { unlinkSync(local); } catch {}
    }
}

/**
 * UM orçamento pedido por um proprietário e confirmado com o "sim" (pedro-orcamento, contrato §2),
 * com --apply. Sem nova tentativa: a ponte pode cair DEPOIS de gravar; a chave da prévia faz o
 * Gestor devolver o mesmo orçamento se o pedido voltar.
 */
export async function gravarOrcamentoNoGestor(config, orcamento, { executar = execP } = {}) {
    const [programa, script, arquivoWin, pasta] = String(config || '').split('|');
    if (!programa || !script || !arquivoWin || !pasta) throw new Error('CENTRAL_IA_GESTOR incompleto');
    const nome = 'pedro_gestor_orcamento.php';
    const local = join(pasta, nome);
    const dados = Buffer.from(JSON.stringify(orcamento), 'utf8').toString('base64');
    writeFileSync(local, readFileSync(join(AQUI, 'suporte_gestor_orcamento.php'), 'utf8').replace("'__DADOS__'", `'${dados}'`));
    try {
        const { stdout } = await executar(programa, [script, `${arquivoWin.replace(/[\\/][^\\/]*$/, '')}\\${nome}`, '--apply'],
            { cwd: pasta, timeout: 180000, maxBuffer: 4 * 1024 * 1024 });
        const l = String(stdout).split(/\r?\n/).find(x => x.startsWith('SUPORTE_ORCAMENTO:'));
        if (!l) return { ok: false, erro: 'a ponte não devolveu resposta — conferir no Gestor antes de repetir' };
        return JSON.parse(l.slice('SUPORTE_ORCAMENTO:'.length));
    } catch (e) {
        return { ok: false, erro: `a ponte falhou (${String(e.message).slice(0, 120)}) — conferir no Gestor antes de repetir` };
    } finally {
        try { unlinkSync(local); } catch {}
    }
}

/** Os orçamentos confirmados que o Matriz deixou para esta máquina (pedro-orcamento). */
export async function gravarOrcamentos(config, maquina, { api, gravar = gravarOrcamentoNoGestor, log = () => {}, presa = pontePresa }) {
    if (presa()) { log('suporte: ponte presa — os orçamentos ficam no Matriz, sem reservar'); return { status: 200, feitos: 0, adiado: true }; }
    const r = await api('suporte/gestor/orcamentos', { maquina });
    if (r.status !== 200) return { status: r.status, feitos: 0 };
    let feitos = 0;
    for (const o of r.json?.orcamentos || []) {
        const g = await naPonte(() => gravar(config, o));
        const envio = await api(`suporte/gestor/orcamentos/${o.id}`, { maquina, ok: !!g.ok, ...(g.ok
            ? { orcamento_id: g.id ?? null, numero: g.numero ? String(g.numero) : null, empresa: g.empresa ? String(g.empresa).slice(0, 120) : null,
                valor_total: typeof g.valor_total === 'number' ? g.valor_total : null, imposto_nf_percentual: typeof g.imposto_nf_percentual === 'number' ? g.imposto_nf_percentual : null,
                link: g.link ? String(g.link).slice(0, 300) : null, pdf: g.pdf ? String(g.pdf).slice(0, 300) : null, ja_estava: !!g.ja_estava }
            : { erro: String(g.erro || 'falhou').slice(0, 300) }) });
        log(`suporte: orçamento ${g.ok ? `nº ${g.numero}${g.ja_estava ? ' (já estava)' : ''}` : `não gravou (${g.erro})`} → ${envio.status}`);
        feitos++;
    }
    return { status: 200, feitos };
}

/** Os contatos identificados que o Matriz deixou para esta máquina gravar no Gestor. */
export async function gravarContatos(config, maquina, { api, gravar = gravarContatoNoGestor, log = () => {} }) {
    const r = await api('suporte/gestor/contatos', { maquina });
    if (r.status !== 200) return { status: r.status, feitos: 0 };
    let feitos = 0;
    for (const c of r.json?.contatos || []) {
        const g = await naPonte(() => gravar(config, c));
        const envio = await api(`suporte/gestor/contatos/${c.id}`, { maquina, ok: !!g.ok, ...(g.ok ? {} : { erro: String(g.erro || 'falhou').slice(0, 300) }) });
        log(`suporte: contato ${g.ok ? `gravado no Gestor (${g.id})` : `não gravou (${g.erro})`} → ${envio.status}`);
        feitos++;
    }
    return { status: 200, feitos };
}

/** As mudanças da agenda que o Matriz deixou para esta máquina. */
export async function gravarAgenda(config, maquina, { api, gravar = gravarAgendaNoGestor, log = () => {}, presa = pontePresa }) {
    if (presa()) { log('suporte: ponte presa — a agenda fica no Matriz, sem reservar'); return { status: 200, feitos: 0, adiado: true }; }
    const r = await api('suporte/gestor/agenda', { maquina });
    if (r.status !== 200) return { status: r.status, feitos: 0 };
    let feitos = 0;
    for (const m of r.json?.mudancas || []) {
        const g = await naPonte(() => gravar(config, m));
        const envio = await api(`suporte/gestor/agenda/${m.id}`, { maquina, ok: !!g.ok, ...(g.ok ? { visita_id: g.visita_id ?? null, numero: g.numero ? String(g.numero) : null, ja_estava: !!g.ja_estava }
            : { erro: String(g.erro || 'falhou').slice(0, 300) }) });
        log(`suporte: agenda ${m.tipo} ${g.ok ? `ok (visita ${g.visita_id})` : `não gravou (${g.erro})`} → ${envio.status}`);
        feitos++;
    }
    return { status: 200, feitos };
}

/** Os pedidos de gravação no Gestor que o Matriz deixou para esta máquina. @returns {Promise<number>} quantos foram tratados */
export async function gravarAberturas(config, maquina, { api, gravar = gravarNoGestor, log = () => {}, presa = pontePresa }) {
    // Ponte presa (T-494): não reserva; o Matriz dá a abertura como falha, e ela não volta a sair.
    if (presa()) { log('suporte: ponte presa — as aberturas ficam no Matriz, sem reservar'); return { status: 200, feitos: 0, adiado: true }; }
    const r = await api('suporte/gestor/aberturas', { maquina });
    if (r.status !== 200) return { status: r.status, feitos: 0 };
    let feitos = 0;
    for (const a of r.json?.aberturas || []) {
        const g = await naPonte(() => gravar(config, a));
        const envio = await api(`suporte/gestor/aberturas/${a.id}`, { maquina, ...(g.ok ? { numero: String(g.numero), modo: g.modo, agendado: !!g.agendado, ...(g.agendamento_erro ? { agendamento_erro: String(g.agendamento_erro).slice(0, 300) } : {}) }
            : { erro: String(g.erro || 'falhou').slice(0, 300) }) });
        log(`suporte: Gestor ${g.ok ? `${g.modo} nº ${g.numero}` : `não gravou (${g.erro})`} → ${envio.status}`);
        feitos++;
    }
    return { status: 200, feitos };
}
