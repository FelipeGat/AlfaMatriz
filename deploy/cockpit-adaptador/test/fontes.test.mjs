import test from 'node:test';
import assert from 'node:assert/strict';
import { criarFontes, AcessoRecusado } from '../fontes.mjs';

const config = {
  matriz: { base: 'https://matriz.example.invalid', bearer: 'ficticio-matriz' },
  gestor: { base: 'https://gestor.example.invalid', bearer: 'ficticio-gestor' },
};
const identidade = { escopos: ['cockpit.matriz.ler'] };
const caminhoM = '/api/executivo/acompanhamentos';
const caminhoG = '/api/executiva/v1/central/atividade';

test('escopo isolado não consulta a outra fonte e preserva cobertura parcial', async () => {
  const chamadas = [];
  const fontes = criarFontes(config, { aindaAutorizado: async () => true,
    requisitar: async (url, opcoes) => { chamadas.push([url, opcoes]); return Response.json({ cobertura: { financeiro: 'indisponivel' } }); },
  });
  assert.equal((await fontes.consultar('gestor', caminhoG, identidade)).cobertura, 'sem_escopo');
  assert.equal(chamadas.length, 0);
  const resposta = await fontes.consultar('matriz', caminhoM, identidade);
  assert.equal(chamadas.length, 1);
  assert.equal(chamadas[0][1].method, 'GET');
  assert.equal(chamadas[0][1].redirect, 'manual');
  assert.equal(chamadas[0][1].headers.Authorization, 'Bearer ficticio-matriz');
  assert.equal(resposta.dados.cobertura.financeiro, 'indisponivel');
});

test('nenhum escopo aceito recusa sem consultar API', async () => {
  const fontes = criarFontes(config, { aindaAutorizado: async () => true,
    requisitar: async () => { assert.fail('chamada indevida'); },
  });
  for (const escopos of [[], ['escrita'], ['cockpit.matriz.ler.falso']]) {
    await assert.rejects(fontes.consultar('matriz', caminhoM, { escopos }), AcessoRecusado);
  }
});

test('bloqueio é rechecado antes de cada GET e interrompe chamadas futuras', async () => {
  let permitido = true;
  let chamadas = 0;
  const fontes = criarFontes(config, { aindaAutorizado: async () => permitido,
    requisitar: async () => { chamadas++; return Response.json({}); },
  });
  await fontes.consultar('matriz', caminhoM, identidade);
  permitido = false;
  await assert.rejects(fontes.consultar('matriz', caminhoM, identidade), AcessoRecusado);
  assert.equal(chamadas, 1);
});

test('Bearers são segregados e não aparecem no resultado de erro de transporte', async () => {
  const recebidos = [];
  const fontes = criarFontes(config, { aindaAutorizado: async () => true,
    requisitar: async (url, opcoes) => { recebidos.push(opcoes.headers.Authorization); throw new Error(opcoes.headers.Authorization); },
  });
  const ambos = { escopos: ['cockpit.matriz.ler', 'cockpit.gestor.ler'] };
  const respostas = [await fontes.consultar('matriz', caminhoM, ambos), await fontes.consultar('gestor', caminhoG, ambos)];
  assert.deepEqual(recebidos, ['Bearer ficticio-matriz', 'Bearer ficticio-gestor']);
  assert.ok(respostas.every(r => r.dados === null && r.cobertura === 'indisponivel'));
  assert.ok(!JSON.stringify(respostas).includes('ficticio'));
});

test('redirect é recusado sem ler corpo e sem segunda chamada', async () => {
  let chamadas = 0;
  const fontes = criarFontes(config, { aindaAutorizado: async () => true,
    requisitar: async () => { chamadas++; return { status: 302, json: () => assert.fail('corpo indevido') }; },
  });
  assert.equal((await fontes.consultar('matriz', caminhoM, identidade)).cobertura, 'redirecionamento_recusado');
  assert.equal(chamadas, 1);
});

test('catálogo recusa URL arbitrária, querystring e escrita', async () => {
  const fontes = criarFontes(config, { aindaAutorizado: async () => true,
    requisitar: async () => assert.fail('chamada indevida'),
  });
  for (const caminho of ['https://outro.example.invalid', '/api/executivo/acompanhamentos?user_id=2', '/mcp', '/api/executivo/../acompanhamentos']) {
    await assert.rejects(fontes.consultar('matriz', caminho, identidade), /Rota não permitida/);
  }
});

test('configuração insegura e ausência da porta de autorização falham fechadas', () => {
  assert.throws(() => criarFontes(config), /obrigatória/);
  for (const base of ['http://matriz.example.invalid', 'https://user:pass@matriz.example.invalid', 'https://matriz.example.invalid/caminho']) {
    assert.throws(() => criarFontes({ matriz: { base, bearer: 'ficticio' } }, { aindaAutorizado: async () => true }), /inválido/);
  }
});

test('sem configuração da fonte retorna desconhecido sem transformar em zero', async () => {
  const fontes = criarFontes({}, { aindaAutorizado: async () => true });
  assert.deepEqual(await fontes.consultar('matriz', caminhoM, identidade), { origem: 'matriz', cobertura: 'nao_configurado', dados: null });
});


test('erro da porta de autorização é sanitizado e não consulta API', async () => {
  const fontes = criarFontes(config, { aindaAutorizado: async () => { throw new Error('segredo-ficticio'); },
    requisitar: async () => assert.fail('chamada indevida'),
  });
  await assert.rejects(fontes.consultar('matriz', caminhoM, identidade), erro => {
    assert.ok(erro instanceof AcessoRecusado);
    assert.equal(erro.message, 'Autorização necessária');
    assert.ok(!String(erro.stack).includes('segredo-ficticio'));
    return true;
  });
});
