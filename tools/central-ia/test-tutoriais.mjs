// Os vídeos tutoriais do Pedro (docs/specs/pedro-tutoriais-em-video), lidos na hora de uma pasta
// como a "VIDEOS TUTORIAIS" do OneDrive. Pasta fictícia em tmpdir(), com dados fictícios.
import assert from 'node:assert/strict';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { DA_CASA, lerCatalogos, NENHUM_SERVE, SEM_TUTORIAIS, secoes, tutoriaisParaOPedido } from '../../deploy/central-ia/tutoriais.mjs';

/** Uma pasta como a do OneDrive: catálogo por sistema, uma pasta por tutorial. */
function pastaDeTutoriais() {
    const raiz = mkdtempSync(join(tmpdir(), 'tutoriais-'));
    const sistema = (nome, tutoriais, conhecimentos = {}) => {
        const base = join(raiz, nome, 'Treinamento');
        mkdirSync(base, { recursive: true });
        writeFileSync(join(base, 'catalogo.json'), JSON.stringify({ sistema: nome, atualizado_em: '2026-12-25', total: tutoriais.length, tutoriais }));
        for (const t of tutoriais) {
            if (!/^[A-Za-z0-9-]+$/.test(String(t.pasta || ''))) continue;
            mkdirSync(join(base, t.pasta), { recursive: true });
            writeFileSync(join(base, t.pasta, 'conhecimento.md'), conhecimentos[t.id] || `# ${t.titulo}\n\n## Passo a passo\n1. Abra a tela.\n`);
        }
        return base;
    };
    const t = (id, modulo, titulo, status, palavras, pergunta = '') => ({ id, modulo, titulo, status, palavras_chave: palavras, pergunta_do_cliente: pergunta, pasta: id });
    const gym = sistema('AlfaGym', [
        t('GYM-004', 'CRM / Alunos', 'Cadastrar um novo aluno', 'rascunho', ['cadastrar aluno', 'novo aluno', 'lead'], 'Como eu cadastro um aluno novo?'),
        t('GYM-015', 'Financeiro / Cobranças', 'Registrar o pagamento de uma mensalidade', 'aprovado', ['pagamento', 'mensalidade', 'baixa']),
        t('GYM-M01', 'App do aluno', 'Ver os treinos no app', 'aprovado', ['treino', 'ver treino']),
        t('GYM-M13', 'App do aluno', 'Nova tela de treinos do app', 'aguardando_versao_do_app', ['treino']),
        ...['Editar', 'Inativar', 'Transferir', 'Excluir', 'Buscar', 'Fotografar'].map((v, i) => t(`GYM-10${i}`, 'Alunos', `${v} aluno`, 'aprovado', [])),
        // Entradas que não passam: sem pasta, código estranho e pasta fora da pasta.
        { id: 'GYM-200', modulo: 'Alunos', titulo: 'Sem pasta', status: 'aprovado', palavras_chave: ['aluno'] },
        { id: 'gym 9', modulo: 'Alunos', titulo: 'Código estranho', status: 'aprovado', palavras_chave: ['aluno'], pasta: 'gym9' },
        { id: 'GYM-201', modulo: 'Alunos', titulo: 'Pasta de fora', status: 'aprovado', palavras_chave: ['aluno'], pasta: '../fora' },
    ], {
        'GYM-004': '---\nid: GYM-004\n---\n\n# Cadastrar um novo aluno\n\n## Perguntas parecidas\n- Onde adiciono aluno?\n- Não acho o botão de novo aluno.\n\n'
            + '## Importante (explica a dúvida mais provável)\nNa tela **Alunos** o botão se chama **"Novo Lead"**.\n\n## Passo a passo\n1. Clique em **CRM / Leads**.\n2. Clique em **+ Novo Lead**.\n\n'
            + '## Erros comuns\n- CPF inválido: conferir os 11 dígitos.\n\n## Quando passar para uma pessoa\n- Mensagem de erro diferente.\n\n## Textos para o Pedro\n- "Vou te mostrar."\n',
    });
    writeFileSync(join(gym, 'GYM-004', 'tutorial-whatsapp.mp4'), 'MP4-GYM-004');
    sistema('AlfaJornada', [t('JOR-001', 'Cadastros / Colaboradores', 'Cadastrar um novo colaborador', 'rascunho', ['cadastrar colaborador', 'colaborador'])]);
    // Sistema sem catálogo (como o AlfaHealth em 26/12/2026): fica de fora sem erro.
    mkdirSync(join(raiz, 'AlfaHealth', 'Treinamento'), { recursive: true });
    return raiz;
}

const raiz = pastaDeTutoriais();
try {
    const catalogo = await lerCatalogos(raiz);
    const codigos = catalogo.map(c => c.codigo).sort();
    assert.deepEqual(codigos, ['GYM-004', 'GYM-015', 'GYM-100', 'GYM-101', 'GYM-102', 'GYM-103', 'GYM-104', 'GYM-105', 'GYM-M01', 'JOR-001'],
        'o aguardando_versao_do_app nunca; sem pasta, código estranho e pasta de fora também não');
    assert.equal(catalogo.find(c => c.codigo === 'JOR-001').sistema, 'AlfaJornada');

    const escolher = (consulta, sistemas = null) => tutoriaisParaOPedido(raiz, { sistemas, consulta });

    // A pergunta do exemplo do pedido (24/12/2026).
    let r = await escolher('como cadastro um aluno novo?', ['AlfaGym']);
    assert.equal(r.lista[0].codigo, 'GYM-004');
    assert.deepEqual(r.lista[0], { sistema: 'AlfaGym', codigo: 'GYM-004', titulo: 'Cadastrar um novo aluno', status: 'rascunho' }, 'o que volta ao Matriz');
    assert.ok(r.lista.length <= 5, 'no máximo 5 (FR-016)');
    assert.ok(r.secao.startsWith('## TUTORIAIS EM VÍDEO\n\n### GYM-004 — Cadastrar um novo aluno\nSistema: AlfaGym · Módulo: CRM / Alunos'));
    assert.ok(r.secao.includes('Importante: Na tela Alunos o botão se chama "Novo Lead".'), 'o Importante vai, sem o negrito do markdown');
    assert.ok(r.secao.includes('Passo a passo:\n1. Clique em CRM / Leads.\n2. Clique em + Novo Lead.'));
    assert.ok(r.secao.includes('Erros comuns:\n- CPF inválido') && r.secao.includes('Quando passar para uma pessoa:\n- Mensagem de erro diferente.'));
    assert.ok(!r.secao.includes('Vou te mostrar'), 'os "Textos para o Pedro" ficam de fora (Contexto::HUMANO)');

    // Com outras palavras: a segunda peneira, pelas perguntas parecidas.
    r = await escolher('onde adiciono aluno?', ['AlfaGym']);
    assert.equal(r.lista[0].codigo, 'GYM-004');
    // Muitas parecidas: só 5.
    r = await escolher('dúvida sobre aluno', ['AlfaGym']);
    assert.equal(r.lista.length, 5);

    // O app do aluno só para quem fala do app (FR-002), e o aguardando versão nunca.
    r = await escolher('como vejo o treino?', ['AlfaGym']);
    assert.ok(!r.lista.some(c => c.codigo.startsWith('GYM-M')), 'a equipe da academia não recebe tutorial do app');
    r = await escolher('como vejo o treino no aplicativo?', ['AlfaGym']);
    assert.deepEqual(r.lista.map(c => c.codigo), ['GYM-M01']);

    // Filtro pelo sistema do cliente (FR-003, FR-016); sem sistemas (só disse o nome), de todos os catálogos.
    r = await escolher('como cadastro um colaborador novo?', ['AlfaGym']);
    assert.ok(!r.lista.some(c => c.sistema === 'AlfaJornada'));
    r = await escolher('como cadastro um colaborador novo?', ['AlfaJornada']);
    assert.deepEqual(r.lista.map(c => c.codigo), ['JOR-001']);
    r = await escolher('como cadastro?');
    assert.ok(r.lista.some(c => c.codigo === 'GYM-004') && r.lista.some(c => c.codigo === 'JOR-001'), 'quem só disse o nome: a IA pergunta o sistema');

    // Nada que sirva.
    assert.deepEqual(await escolher('qual o horário de vocês?', ['AlfaGym']), { secao: NENHUM_SERVE, lista: [] });
    assert.deepEqual(await escolher('como cadastro um aluno?', ['AlfaControl']), { secao: NENHUM_SERVE, lista: [] }, 'sistema sem catálogo');

    // Sem a pasta, sem configuração, ou leitura lenta: sem tutoriais, e o Pedro não promete vídeo (FR-017).
    assert.deepEqual(await tutoriaisParaOPedido(join(raiz, 'nao-existe'), { consulta: 'aluno' }), { secao: SEM_TUTORIAIS, lista: [] });
    assert.deepEqual(await tutoriaisParaOPedido('', { consulta: 'aluno' }), { secao: SEM_TUTORIAIS, lista: [] });
    const inicio = Date.now();
    const lenta = await tutoriaisParaOPedido(raiz, { consulta: 'aluno' }, { prazoMs: 50, ler: () => new Promise(res => setTimeout(() => res([]), 2000)) });
    assert.deepEqual(lenta, { secao: SEM_TUTORIAIS, lista: [] });
    assert.ok(Date.now() - inicio < 1000, 'o prazo corta a espera');

    // A equipe (FR-023): o que espera a versão do app também vem, com o status na seção; o app do aluno sem falar
    // do app; e o código citado passa à frente.
    assert.ok((await lerCatalogos(raiz, DA_CASA)).some(c => c.codigo === 'GYM-M13'));
    const daCasa = (consulta) => tutoriaisParaOPedido(raiz, { sistemas: null, consulta, contexto: 'casa' });
    r = await daCasa('me manda o vídeo do treino');
    assert.deepEqual(r.lista.map(c => c.codigo).sort(), ['GYM-M01', 'GYM-M13'], 'a equipe recebe o do app sem dizer "app"');
    assert.ok(r.secao.includes('Módulo: App do aluno · Status: aguardando_versao_do_app'), 'o status, para ela dizer');
    r = await daCasa('manda o gym 015 pro cliente, e aquele de aluno');
    assert.equal(r.lista[0].codigo, 'GYM-015', 'o código citado vem primeiro, mesmo com outras palavras na mensagem');
    r = await daCasa('manda o GYM-M13');
    assert.deepEqual(r.lista[0], { sistema: 'AlfaGym', codigo: 'GYM-M13', titulo: 'Nova tela de treinos do app', status: 'aguardando_versao_do_app' });
    // O cliente continua sem: nem citando o código (FR-006), e sem o status na seção.
    r = await escolher('manda o GYM-M13 no aplicativo', ['AlfaGym']);
    assert.ok(!r.lista.some(c => c.codigo === 'GYM-M13'));
    r = await escolher('como cadastro um aluno novo?', ['AlfaGym']);
    assert.ok(r.lista.length && !r.secao.includes('Status:'), 'com candidatos, e sem o status');

    // Mudança no catálogo vale na pergunta seguinte (FR-018): não há cópia guardada.
    const base = join(raiz, 'AlfaGym', 'Treinamento');
    const cat = JSON.parse((await import('node:fs')).readFileSync(join(base, 'catalogo.json'), 'utf8'));
    cat.tutoriais.find(x => x.id === 'GYM-004').status = 'aguardando_versao_do_app';
    writeFileSync(join(base, 'catalogo.json'), JSON.stringify(cat));
    r = await escolher('como cadastro um aluno novo?', ['AlfaGym']);
    assert.ok(!r.lista.some(c => c.codigo === 'GYM-004'));

    assert.deepEqual(secoes('## Importante\nA\n## Outra\nB'), { importante: 'A', passo: '', erros: '', passar: '', parecidas: '' });
} finally {
    rmSync(raiz, { recursive: true, force: true });
}
console.log('PASSOU: tutoriais — catálogo lido na hora, só aprovado e rascunho, até 5 do sistema do cliente, app só para o app, sem pasta ou lento sai sem tutoriais; a equipe vê tudo, com o status, e acha pelo código.');
