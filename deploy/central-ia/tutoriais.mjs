import { readdir, readFile } from 'node:fs/promises';
import { join } from 'node:path';

/**
 * Os vídeos tutoriais do Pedro (docs/specs/pedro-tutoriais-em-video), lidos NA HORA da pasta do
 * OneDrive desta máquina (`CENTRAL_IA_TUTORIAIS`, a pasta "VIDEOS TUTORIAIS"): o servidor não
 * enxerga a pasta, e ler a cada pedido faz a mudança no catálogo valer na pergunta seguinte, sem
 * cópia em lugar nenhum (FR-017, FR-018). Cada sistema tem `<Sistema>/Treinamento/catalogo.json` e
 * uma pasta por tutorial, com o `conhecimento.md` e o `tutorial-whatsapp.mp4`.
 *
 * Aqui só a pré-seleção, por palavras (research Decision 3): quem escolhe pelo sentido é a IA, entre
 * no máximo 5 (FR-016), e quem decide se a escolha vale é o Matriz, contra a lista que sai daqui.
 */

/** "GYM-004", "JOR-001" e os do app do aluno, "GYM-M01": a mesma forma que o Matriz aceita (TutoriaisDoPedro::CODIGO). */
export const CODIGO = /^[A-Z]{2,5}-[A-Z0-9]{3}$/;
/** O que pode sair (FR-005); "aguardando_versao_do_app" nunca (FR-006). */
export const EM_USO = new Set(['aprovado', 'rascunho']);
/**
 * O que a equipe pode pedir (FR-023): também o que espera a versão do app, que ela precisa conferir antes
 * de o cliente ver. O Matriz confere de novo (TutoriaisDoPedro::STATUS_DA_CASA).
 */
export const DA_CASA = new Set([...EM_USO, 'aguardando_versao_do_app']);
/** Quem cita o código ("manda o GYM-004") quer aquele: passa à frente de qualquer palavra em comum. */
export const CITADO = 100;
export const MAX_CANDIDATOS = 5;
/** Quantos passam à segunda peneira, que lê o conhecimento.md: ler os 116 a frio custaria segundos. */
export const PRIMEIRA_PENEIRA = 10;
/** A primeira leitura pelo /mnt/c levou 6,75 s em 26/12/2026; passado disso, o pedido sai sem tutoriais. */
export const PRAZO_MS = 10_000;
/** O teto do Matriz em produção (upload_max_filesize = 12M), abaixo dos 16 MB do Gestor. */
export const ARQUIVO_MAXIMO = 12 * 1024 * 1024;
export const VIDEO = 'tutorial-whatsapp.mp4';
export const SEM_TUTORIAIS = '## TUTORIAIS EM VÍDEO\n- (nenhum disponível agora: não prometa vídeo)';
export const NENHUM_SERVE = '## TUTORIAIS EM VÍDEO\n- (nenhum serve a esta mensagem)';

// A pasta do tutorial é um nome só, sem barra: o catálogo não leva a máquina a ler fora da pasta.
const PASTA = /^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$/;
// Palavras que aparecem em quase toda pergunta e não dizem qual tutorial é.
const COMUNS = new Set(['como', 'onde', 'que', 'qual', 'quero', 'queria', 'preciso', 'precisa', 'fazer', 'faco', 'faz', 'consigo', 'posso', 'pode',
    'para', 'pra', 'por', 'com', 'sem', 'uma', 'umas', 'uns', 'dos', 'das', 'nos', 'nas', 'meu', 'minha', 'meus', 'minhas', 'seu', 'sua', 'esse', 'essa',
    'isso', 'este', 'esta', 'aqui', 'ali', 'mais', 'tem', 'ter', 'sistema', 'alfagym', 'alfajornada', 'alfa', 'bom', 'boa', 'dia', 'tarde', 'noite',
    'ola', 'obrigado', 'obrigada', 'favor', 'ajuda', 'ajudar', 'duvida', 'tela', 'nao', 'sim', 'ele', 'ela', 'eles', 'elas', 'voce', 'gente', 'estou']);

export function normalizar(texto) {
    return String(texto ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
}

/**
 * As raízes das palavras: sem acento, sem as comuns, e cortadas em 6 letras, para "cadastro",
 * "cadastrar" e "cadastrei" se acharem; plural sem o "s".
 */
export function raizes(texto) {
    const lista = normalizar(texto).split(/[^a-z0-9]+/).filter(p => p.length >= 3 && !COMUNS.has(p));
    return new Set(lista.map(p => (p.length > 6 ? p.slice(0, 6) : p.length > 4 ? p.replace(/s$/, '') : p)));
}

const fala = (texto, termo) => new RegExp(`(^|[^a-z0-9])${termo.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}($|[^a-z0-9])`).test(texto);

/**
 * Os tutoriais que podem sair, de todos os catálogos da pasta. Entrada sem código, título, status ou
 * pasta fica de fora, e o código só na forma que o Matriz aceita: um código estranho faria o Matriz
 * recusar a resposta inteira do Pedro. Sem a pasta, falha — e o pedido sai sem tutoriais. O cliente
 * fica com os em uso; a equipe passa `DA_CASA`.
 */
export async function lerCatalogos(raiz, status = EM_USO) {
    const lista = [];
    for (const d of await readdir(raiz, { withFileTypes: true })) {
        if (!d.isDirectory()) continue;
        const base = join(raiz, d.name, 'Treinamento');
        let catalogo;
        try { catalogo = JSON.parse(await readFile(join(base, 'catalogo.json'), 'utf8')); } catch { continue; }
        const sistema = String(catalogo?.sistema || d.name).slice(0, 40);
        for (const t of Array.isArray(catalogo?.tutoriais) ? catalogo.tutoriais : []) {
            if (!t || !CODIGO.test(String(t.id || '')) || typeof t.titulo !== 'string' || !t.titulo.trim() || !status.has(t.status) || !PASTA.test(String(t.pasta || ''))) continue;
            lista.push({ sistema, codigo: t.id, modulo: String(t.modulo || ''), titulo: t.titulo.trim().slice(0, 160), status: t.status,
                pergunta: String(t.pergunta_do_cliente || ''), palavras: Array.isArray(t.palavras_chave) ? t.palavras_chave.map(String) : [], dir: join(base, t.pasta) });
        }
    }
    return lista;
}

/** As seções do conhecimento.md, pelo começo do título ("## Importante (explica…)" vale como "importante"). */
export function secoes(md) {
    const s = {};
    let atual = null;
    for (const linha of String(md || '').split(/\r?\n/)) {
        const m = linha.match(/^##\s+(.+?)\s*$/);
        if (m) { atual = normalizar(m[1]); s[atual] = []; continue; }
        if (atual) s[atual].push(linha);
    }
    const de = inicio => {
        const chave = Object.keys(s).find(k => k.startsWith(inicio));
        // Sem o negrito do markdown: o Pedro escreve sem markdown, e o texto vai quase igual para a resposta.
        return chave ? s[chave].join('\n').replace(/\*\*/g, '').trim().slice(0, 1200) : '';
    };
    return { importante: de('importante'), passo: de('passo a passo'), erros: de('erros comuns'), passar: de('quando passar'), parecidas: de('perguntas parecidas') };
}

/**
 * A nota de um tutorial contra as mensagens: palavra-chave inteira vale mais, depois as palavras do
 * título e das palavras-chave, depois as da pergunta do catálogo e do módulo. O "App do aluno" só para
 * quem fala do app (FR-002): a equipe da academia não recebe tutorial do aplicativo do aluno. A equipe
 * da Alfa (`casa`, FR-023) pede o vídeo de qualquer módulo.
 */
export function pontuar(t, texto, termos = raizes(texto), casa = false) {
    const n = normalizar(texto);
    if (!casa && normalizar(t.modulo).startsWith('app do aluno') && !/(^|[^a-z])(app|aplicativo)([^a-z]|$)/.test(n)) return 0;
    let nota = 0;
    for (const p of t.palavras) if (normalizar(p).trim() && fala(n, normalizar(p).trim())) nota += 4;
    const fortes = new Set([...raizes(t.titulo), ...raizes(t.palavras.join(' '))]);
    for (const r of fortes) if (termos.has(r)) nota += 2;
    for (const r of new Set([...raizes(t.pergunta), ...raizes(t.modulo)])) if (!fortes.has(r) && termos.has(r)) nota += 1;
    return nota;
}

/** A segunda peneira: a pergunta parecida que mais se aproxima soma o dobro das raízes em comum. */
function pontuarParecidas(parecidas, termos) {
    let melhor = 0;
    for (const linha of parecidas.split('\n')) {
        let n = 0;
        for (const r of raizes(linha.replace(/^\s*-\s*/, ''))) if (termos.has(r)) n++;
        melhor = Math.max(melhor, n);
    }
    return melhor * 2;
}

/**
 * A seção do pedido à IA, no lugar do marcador ⟦TUTORIAIS⟧ (contrato runner-tutoriais §1). O status só
 * para a equipe, que precisa dizê-lo (FR-023); para o cliente, rascunho e aprovado saem iguais (FR-005).
 */
export function secao(candidatos, casa = false) {
    if (!candidatos.length) return NENHUM_SERVE;
    const itens = candidatos.map(c => [`### ${c.codigo} — ${c.titulo}`, `Sistema: ${c.sistema} · Módulo: ${c.modulo || '-'}${casa ? ` · Status: ${c.status}` : ''}`,
        c.importante && `Importante: ${c.importante}`, c.passo && `Passo a passo:\n${c.passo}`, c.erros && `Erros comuns:\n${c.erros}`,
        c.passar && `Quando passar para uma pessoa:\n${c.passar}`].filter(Boolean).join('\n'));
    return ['## TUTORIAIS EM VÍDEO', ...itens].join('\n\n');
}

async function escolher(raiz, { sistemas, consulta, contexto }, ler) {
    const casa = contexto === 'casa';
    const catalogo = await ler(raiz, casa ? DA_CASA : EM_USO);
    if (!catalogo.length) return { secao: SEM_TUTORIAIS, lista: [] };
    const doCliente = Array.isArray(sistemas) && sistemas.length ? new Set(sistemas.map(normalizar)) : null;
    const termos = raizes(consulta);
    // "GYM-004", "gym 004" e "GYM004"; a leitura sobreposta acha o código mesmo colado a uma palavra ("aluno GYM 004").
    const citados = new Set([...String(consulta || '').toUpperCase().matchAll(/(?=\b([A-Z]{2,5})[\s-]?([A-Z0-9]{3})\b)/g)].map(m => `${m[1]}-${m[2]}`));
    const primeiros = catalogo.filter(t => !doCliente || doCliente.has(normalizar(t.sistema)))
        .map(t => ({ ...t, nota: pontuar(t, consulta, termos, casa) + (citados.has(t.codigo) ? CITADO : 0) })).filter(t => t.nota > 0)
        .sort((a, b) => b.nota - a.nota).slice(0, PRIMEIRA_PENEIRA);
    const lidos = await Promise.all(primeiros.map(async t => {
        let s = secoes('');
        try { s = secoes(await readFile(join(t.dir, 'conhecimento.md'), 'utf8')); } catch {}
        return { ...t, ...s, nota: t.nota + pontuarParecidas(s.parecidas, termos) };
    }));
    // A ordem do catálogo desempata: o sort do Node é estável.
    const candidatos = lidos.sort((a, b) => b.nota - a.nota).slice(0, MAX_CANDIDATOS);
    return { secao: secao(candidatos, casa), lista: candidatos.map(c => ({ sistema: c.sistema, codigo: c.codigo, titulo: c.titulo, status: c.status })) };
}

/**
 * O que vai no pedido: a seção e a lista oferecida. Sem a pasta, com a leitura falhando ou passando do
 * prazo, o Pedro segue o atendimento normal e não promete vídeo (FR-017). A leitura que passou do prazo
 * continua em segundo plano e é descartada; a seguinte já encontra a pasta no cache.
 *
 * @returns {Promise<{secao: string, lista: Array<{sistema: string, codigo: string, titulo: string, status: string}>}>}
 */
export async function tutoriaisParaOPedido(raiz, pedido, { prazoMs = PRAZO_MS, ler = lerCatalogos } = {}) {
    const sem = { secao: SEM_TUTORIAIS, lista: [] };
    if (!raiz) return sem;
    let relogio;
    const prazo = new Promise(res => { relogio = setTimeout(() => res(null), prazoMs); });
    try {
        return (await Promise.race([escolher(raiz, pedido || {}, ler), prazo])) || sem;
    } catch {
        return sem;
    } finally {
        clearTimeout(relogio);
    }
}
