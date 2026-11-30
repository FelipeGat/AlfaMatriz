import test from 'node:test';
import assert from 'node:assert/strict';
import { generateKeyPairSync, sign } from 'node:crypto';
import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { criarServidor } from '../servidor.mjs';
import { criarFontes } from '../fontes.mjs';
import { criarBloqueios, criarVerificadorDeSessao } from '../auth.mjs';

const ISS = 'https://idp.exemplo.test/realms/cockpit';
const RES = 'https://cockpit.exemplo.test/';
const SUB = 'sub-sintetico-1';
const AGORA = 1_800_000_000;
const par = generateKeyPairSync('rsa', { modulusLength: 2048 });
const outro = generateKeyPairSync('rsa', { modulusLength: 2048 });
const jwk = { ...par.publicKey.export({ format: 'jwk' }), kid: 'k1' };
const SEGREDOS = ['bearer-matriz-sintetico', 'bearer-gestor-sintetico'];

const b = o => Buffer.from(JSON.stringify(o)).toString('base64url');
function jwt(extra = {}, { chave = par.privateKey, kid = 'k1', alg = 'RS256' } = {}) {
  const cab = b({ alg, kid, typ: 'JWT' });
  const cor = b({ iss: ISS, aud: RES, sub: SUB, exp: AGORA + 900, nbf: AGORA - 10, scope: 'cockpit.matriz.ler cockpit.gestor.ler', ...extra });
  const ass = sign('RSA-SHA256', Buffer.from(`${cab}.${cor}`), chave).toString('base64url');
  return `${cab}.${cor}.${ass}`;
}

function montar({ ativo = true } = {}) {
  const chamadas = [];
  const logs = [];
  const bloqueios = criarBloqueios(join(mkdtempSync(join(tmpdir(), 'blq-')), 'bloqueios.json'));
  const estado = { ativo };
  const verificarSessao = criarVerificadorDeSessao({ bloqueios, introspectar: async () => { if (estado.erro) throw new Error('idp'); return { active: estado.ativo, sub: SUB, iss: ISS }; } });
  const requisitar = async (url, opcoes) => {
    chamadas.push({ url: String(url), metodo: opcoes.method });
    if (estado.gestorFora && url.host === 'gestor.exemplo.test') return { status: 503, ok: false };
    return { status: 200, ok: true, json: async () => ({ dados: { total: 1 } }) };
  };
  const fontes = criarFontes({
    matriz: { base: 'https://matriz.exemplo.test/', bearer: SEGREDOS[0] },
    gestor: { base: 'https://gestor.exemplo.test/', bearer: SEGREDOS[1] },
  }, { requisitar, aindaAutorizado: verificarSessao });
  const config = { issuer: ISS, resource: RES, identidades: [{ issuer: ISS, sub: SUB }] };
  const servidor = criarServidor({ config, obterJwk: async kid => (kid === 'k1' ? jwk : null), verificarSessao, fontes, registrar: l => logs.push(l), agora: () => AGORA });
  const chamar = (token, metodo = 'tools/call', params = { name: 'o_que_depende_de_mim' }, http = 'POST') => servidor.tratar({
    metodo: http, caminho: '/mcp', headers: token ? { authorization: `Bearer ${token}` } : {},
    corpo: JSON.stringify({ jsonrpc: '2.0', id: 1, method: metodo, params }),
  });
  return { servidor, chamar, chamadas, logs, estado, bloqueios };
}

test('CA1: sem token → 401 com WWW-Authenticate e metadata do recurso', async () => {
  const { servidor, chamar, chamadas } = montar();
  const r = await chamar(null);
  assert.equal(r.status, 401);
  assert.match(r.headers['www-authenticate'], /resource_metadata="https:\/\/cockpit\.exemplo\.test\/\.well-known\/oauth-protected-resource"/);
  const m = await servidor.tratar({ metodo: 'GET', caminho: '/.well-known/oauth-protected-resource' });
  const meta = JSON.parse(m.corpo);
  assert.equal(meta.resource, RES);
  assert.deepEqual(meta.authorization_servers, [ISS]);
  assert.equal(chamadas.length, 0);
});

const recusas = {
  'assinatura inválida': () => jwt({}, { chave: outro.privateKey }),
  'iss errado': () => jwt({ iss: 'https://outro.test/realms/x' }),
  'aud errado': () => jwt({ aud: 'https://outro.test/' }),
  'exp vencido': () => jwt({ exp: AGORA - 1 }),
  'nbf futuro': () => jwt({ nbf: AGORA + 60 }),
  'kid desconhecido': () => jwt({}, { kid: 'k9' }),
  'alg none': () => { const c = b({ alg: 'none', kid: 'k1' }); return `${c}.${b({ iss: ISS, aud: RES, sub: SUB, exp: AGORA + 9 })}.`; },
  'lixo': () => 'abc.def',
};
for (const [nome, fazer] of Object.entries(recusas)) {
  test(`CA2: recusa ${nome} sem consultar fontes`, async () => {
    const { chamar, chamadas } = montar();
    const r = await chamar(fazer());
    assert.equal(r.status, 401);
    assert.match(r.headers['www-authenticate'], /error="invalid_token"/);
    assert.equal(chamadas.length, 0);
  });
}

test('CA2: outro sub, mesmo sub com outro issuer e config de identidade vazia → recusa', async () => {
  const a = montar();
  assert.equal((await a.chamar(jwt({ sub: 'outro' }))).status, 403);
  const b2 = montar();
  assert.equal((await b2.chamar(jwt({ iss: 'https://outro.test/realms/x' }))).status, 401);
  const cfgVazia = criarServidor({ config: { issuer: ISS, resource: RES, identidades: [] }, obterJwk: async () => jwk, verificarSessao: async () => true, fontes: { consultar: async () => { throw new Error('não deveria'); } }, agora: () => AGORA });
  const r = await cfgVazia.tratar({ metodo: 'POST', caminho: '/mcp', headers: { authorization: `Bearer ${jwt()}` }, corpo: '{}' });
  assert.equal(r.status, 401);
  assert.equal(b2.chamadas.length, 0);
  assert.equal(a.chamadas.length, 0);
});

test('CA11: descriptors têm readOnlyHint e esquemas alternativos iguais em _meta', async () => {
  const { chamar } = montar();
  const r = JSON.parse((await chamar(jwt(), 'tools/list')).corpo);
  assert.equal(r.result.tools.length, 4);
  for (const t of r.result.tools) {
    assert.equal(t.annotations.readOnlyHint, true);
    assert.deepEqual(t.securitySchemes.map(s => s.scopes), [['cockpit.matriz.ler'], ['cockpit.gestor.ler']]);
    assert.deepEqual(t._meta.securitySchemes, t.securitySchemes);
    assert.ok(!t.securitySchemes.some(s => s.type === 'noauth'));
  }
});

test('CA11: nenhum escopo aceito → isError com _meta mcp/www_authenticate e zero chamadas', async () => {
  const { chamar, chamadas } = montar();
  const r = JSON.parse((await chamar(jwt({ scope: 'openid profile' }))).corpo);
  assert.equal(r.result.isError, true);
  const d = r.result._meta['mcp/www_authenticate'][0];
  assert.match(d, /error="insufficient_scope"/);
  assert.match(d, /resource_metadata=/);
  assert.equal(r.result.structuredContent, undefined);
  assert.equal(chamadas.length, 0);
});

test('CA6: só matriz → nenhuma chamada ao Gestor; só gestor → nenhuma à Matriz', async () => {
  const m = montar();
  const rm = JSON.parse((await m.chamar(jwt({ scope: 'cockpit.matriz.ler' }))).corpo).result.structuredContent;
  assert.ok(m.chamadas.length > 0 && m.chamadas.every(c => c.url.includes('matriz.exemplo.test')));
  assert.equal(rm.cobertura.gestor, 'sem_escopo');
  const g = montar();
  await g.chamar(jwt({ scope: 'cockpit.gestor.ler' }), 'tools/call', { name: 'destrava_equipe' });
  assert.ok(g.chamadas.length > 0 && g.chamadas.every(c => c.url.includes('gestor.exemplo.test')));
});

test('CA7: uma fonte fora → a outra responde e a lacuna é declarada', async () => {
  const t = montar();
  t.estado.gestorFora = true;
  const r = JSON.parse((await t.chamar(jwt())).corpo).result.structuredContent;
  const por = Object.fromEntries(r.fontes.map(f => [f.origem, f.cobertura]));
  assert.equal(por.matriz, 'consultada');
  assert.equal(por.gestor, 'indisponivel');
});

test('CA10: só GET chega às APIs; financeiro do Gestor nunca é consultado', async () => {
  const t = montar();
  for (const n of ['o_que_depende_de_mim', 'destrava_equipe', 'melhora_caixa', 'estado_das_fontes']) await t.chamar(jwt(), 'tools/call', { name: n });
  assert.ok(t.chamadas.every(c => c.metodo === 'GET'));
  assert.ok(!t.chamadas.some(c => /financeir|cobranc|fluxo|vencimento/.test(c.url)));
  const r = JSON.parse((await t.chamar(jwt(), 'tools/call', { name: 'melhora_caixa' })).corpo).result.structuredContent;
  assert.match(r.cobertura.gestor_financeiro, /^indisponivel/);
});

test('CA12: JWT válido mas introspecção negativa, indisponível ou bloqueio local → 401 sem GET', async () => {
  const a = montar({ ativo: false });
  assert.equal((await a.chamar(jwt())).status, 401);
  const b2 = montar(); b2.estado.erro = true;
  assert.equal((await b2.chamar(jwt())).status, 401);
  const c = montar();
  assert.equal(JSON.parse((await c.chamar(jwt())).corpo).result.isError, undefined);
  const antes = c.chamadas.length;
  c.bloqueios.bloquear(ISS, SUB);
  assert.equal((await c.chamar(jwt())).status, 401);
  assert.equal(c.chamadas.length, antes);
  assert.equal(a.chamadas.length + b2.chamadas.length, 0);
});

test('CA12: bloqueio persiste após "reinício" (nova instância sobre o mesmo arquivo) e arquivo corrompido bloqueia', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'blq-'));
  const arq = join(dir, 'b.json');
  criarBloqueios(arq).bloquear(ISS, SUB);
  assert.equal(criarBloqueios(arq).bloqueado(ISS, SUB), true);
  assert.equal(criarBloqueios(arq).bloqueado(ISS, 'outro'), false);
  (await import('node:fs')).writeFileSync(arq, '{lixo');
  assert.equal(criarBloqueios(arq).bloqueado(ISS, 'outro'), true);
});

test('CA8: nenhum segredo (bearers internos, token, assinatura) em respostas nem logs', async () => {
  const t = montar();
  const token = jwt({ scope: 'openid' });
  const saidas = [await t.chamar(null), await t.chamar(token), await t.chamar(jwt('x' && {}), 'tools/call', { name: 'estado_das_fontes' }), await t.chamar(jwt({ sub: 'outro' })), await t.chamar('abc.def.ghi')];
  const tudo = JSON.stringify(saidas) + JSON.stringify(t.logs);
  for (const s of [...SEGREDOS, token, token.split('.')[2]]) assert.ok(!tudo.includes(s));
  assert.ok(t.logs.length >= 3 && t.logs.every(l => l.quem && l.quando && l.motivo));
});

test('método diferente de POST em /mcp e rota desconhecida', async () => {
  const t = montar();
  assert.equal((await t.chamar(jwt(), 'tools/list', {}, 'GET')).status, 405);
  assert.equal((await t.servidor.tratar({ metodo: 'GET', caminho: '/x' })).status, 404);
});
