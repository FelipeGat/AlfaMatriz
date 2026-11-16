// Laboratório do adaptador Cockpit: Keycloak real (HTTPS, CA local só neste processo), DNS real e adaptador real (iniciar.mjs).
// Uso: node lab.mjs preparar | node lab.mjs verificar <rotulo>
// Todo segredo é gerado aqui, em tempo de execução, e fica no estado efêmero (fora do repositório). O relatório só leva ids e notas neutras.
import { readFileSync, writeFileSync, existsSync, chmodSync } from 'node:fs';
import { spawn } from 'node:child_process';
import { createServer } from 'node:https';
import { createSecureContext } from 'node:tls';
import { iniciarDns } from './dns.mjs';
import * as kc from './kc.mjs';
import { readdirSync } from 'node:fs';
import { criarTransporte } from '../transporte.mjs';
import { criarBloqueios, verificarJwt } from '../auth.mjs';

const [modo, rotulo = 'sem-rotulo'] = process.argv.slice(2);
const IP_KC = process.env.IP_KC, IP_RUN = process.env.IP_RUN;
const ESTADO = '/estado/estado.json', SAIDA = '/saida';
const RESOURCE = 'https://adaptador.cockpit.test/mcp';
const ISSUER = `${kc.IDP}/realms/${kc.REALM}`;
const PORTA = 18080, BLOQ = '/tmp/bloqueios.json';
const ESC = { matriz: 'cockpit.matriz.ler', gestor: 'cockpit.gestor.ler' };
const dorme = ms => new Promise(r => setTimeout(r, ms));

const dns = await iniciarDns({
  'kc.cockpit.test': [IP_KC], 'matriz.cockpit.test': [IP_RUN], 'gestor.cockpit.test': [IP_RUN], 'estranha.cockpit.test': [IP_RUN],
  'naocert.cockpit.test': [IP_KC], 'misto.cockpit.test': [IP_KC, '10.9.9.9'], 'v6.cockpit.test': ['fd00::1'], 'v6doc.cockpit.test': ['2001:db8::1'],
  'flip.cockpit.test': n => (n <= 1 ? [IP_KC] : ['10.9.9.9']),
}, 53, IP_RUN);

async function aguardarIdp() {
  for (let i = 0; i < 300; i++) {
    try { const r = await fetch(`${kc.IDP}/realms/master/.well-known/openid-configuration`); if (r.ok) return; } catch {}
    await dorme(2000);
  }
  throw new Error('Keycloak não respondeu');
}
const admin = kc.criarAdmin({ usuario: process.env.ADMIN_USER, senha: process.env.ADMIN_PASS });
const A = (m, c, b) => { process.stderr.write(`  admin ${m} ${c.replace(/[0-9a-f-]{36}/g, ':id')}\n`); return admin.chamar(m, c, b); }, R = admin.r;
await aguardarIdp();

// ---------------------------------------------------------------- preparar
async function preparar() {
  const s = { senhas: {}, clientes: {}, bearers: { matriz: kc.segredo(), gestor: kc.segredo() }, ids: {}, totp: null };
  for (const u of ['felipe', 'semmfa', 'outro']) s.senhas[u] = kc.segredo();
  for (const c of ['cockpit-chatgpt', 'cockpit-controle']) s.clientes[c] = kc.segredo();

  await A('POST', '/realms', { realm: kc.REALM, enabled: true, sslRequired: 'all', revokeRefreshToken: true, refreshTokenMaxReuse: 0, accessTokenLifespan: 900,
    eventsEnabled: true, enabledEventTypes: ['INTROSPECT_TOKEN', 'INTROSPECT_TOKEN_ERROR'] });
  await A('POST', R('/roles'), { name: 'cockpit-acesso' });
  for (const nome of Object.values(ESC)) await A('POST', R('/client-scopes'), { name: nome, protocol: 'openid-connect', attributes: { 'include.in.token.scope': 'true', 'display.on.consent.screen': 'false' } });

  // Fluxo dedicado: senha -> (sem o papel: nega) -> OTP obrigatório. Só o cliente do Cockpit o usa.
  const F = 'cockpit-browser', S = 'cockpit-restricao', fx = a => `/authentication/flows/${encodeURIComponent(a)}`;
  await A('POST', R('/authentication/flows'), { alias: F, providerId: 'basic-flow', topLevel: true, builtIn: false, description: 'Fluxo dedicado do cliente Cockpit' });
  const adicionar = (fluxo, provider) => A('POST', R(`${fx(fluxo)}/executions/execution`), { provider });
  await adicionar(F, 'auth-username-password-form');
  await A('POST', R(`${fx(F)}/executions/flow`), { alias: S, type: 'basic-flow', provider: 'registration-page-form', description: 'Só quem tem o papel cockpit-acesso' });
  await adicionar(S, 'conditional-user-role');
  await adicionar(S, 'deny-access-authenticator');
  await adicionar(F, 'auth-otp-form');
  const exec = (await A('GET', R(`${fx(F)}/executions`))).corpo;
  const requisito = e => e.providerId === 'conditional-user-role' || e.providerId === 'deny-access-authenticator' || e.providerId === 'auth-username-password-form' || e.providerId === 'auth-otp-form' ? 'REQUIRED' : 'CONDITIONAL';
  for (const e of exec) await A('PUT', R(`${fx(F)}/executions`), { ...e, requirement: requisito(e) });
  for (const e of exec) {
    if (e.providerId === 'conditional-user-role') await A('POST', R(`/authentication/executions/${e.id}/config`), { alias: 'cockpit-papel', config: { condUserRole: 'cockpit-acesso', negate: 'true' } });
    if (e.providerId === 'deny-access-authenticator') await A('POST', R(`/authentication/executions/${e.id}/config`), { alias: 'cockpit-negar', config: { denyErrorMessage: 'Acesso restrito' } });
  }
  const fluxoId = (await A('GET', R('/authentication/flows'))).corpo.find(f => f.alias === F).id;

  const escopos = (await A('GET', R('/client-scopes'))).corpo;
  for (const [clientId, sobrepor] of [['cockpit-chatgpt', { authenticationFlowBindingOverrides: { browser: fluxoId } }], ['cockpit-controle', {}]]) {
    const criado = await A('POST', R('/clients'), { clientId, protocol: 'openid-connect', publicClient: false, secret: s.clientes[clientId], standardFlowEnabled: true,
      directAccessGrantsEnabled: false, implicitFlowEnabled: false, serviceAccountsEnabled: false, redirectUris: [kc.CALLBACK], attributes: { 'pkce.code.challenge.method': 'S256' },
      protocolMappers: [{ name: 'aud-adaptador', protocol: 'openid-connect', protocolMapper: 'oidc-audience-mapper', config: { 'included.custom.audience': RESOURCE, 'access.token.claim': 'true', 'id.token.claim': 'false', 'introspection.token.claim': 'true' } }],
      ...sobrepor });
    const id = criado.location.split('/').pop(); s.ids[clientId] = id;
    for (const nome of Object.values(ESC)) await A('PUT', R(`/clients/${id}/optional-client-scopes/${escopos.find(e => e.name === nome).id}`));
  }

  const papel = (await A('GET', R('/roles/cockpit-acesso'))).corpo;
  for (const [u, temPapel] of [['felipe', true], ['semmfa', true], ['outro', false]]) {
    const c = await A('POST', R('/users'), { username: u, enabled: true, email: `${u}@cockpit.test`, emailVerified: true, firstName: u, lastName: 'Lab', credentials: [{ type: 'password', value: s.senhas[u], temporary: false }] });
    s.ids[u] = c.location.split('/').pop();
    if (temPapel) await A('POST', R(`/users/${s.ids[u]}/role-mappings/realm`), [papel]);
  }

  // Matrícula real do TOTP do usuário autorizado, pelo fluxo CONFIGURE_TOTP.
  const ultimo = { valor: 0 }; const { verifier, challenge } = kc.pkce();
  const fim = await kc.entrar({ clientId: 'cockpit-chatgpt', usuario: 'felipe', senha: s.senhas.felipe, escopos: 'openid', desafio: challenge, codigoTotp: 'cadastrar', ultimo });
  if (fim.fim !== 'codigo' || !ultimo.chave) throw new Error(`matrícula do TOTP não concluiu (${fim.fim})`);
  s.totp = { chave: ultimo.chave.toString('hex'), valor: ultimo.valor };
  mkEstado(s);
  return { preparado: true };
}
function mkEstado(s) { writeFileSync(ESTADO, JSON.stringify(s), { mode: 0o600 }); chmodSync(ESTADO, 0o600); }

// ---------------------------------------------------------------- verificar
const verificacoes = []; const conhecidos = new Set(); const capturas = []; const saidasAdaptador = [];
let estado;
const segredoConhecido = v => { if (typeof v === 'string' && v.length >= 8) conhecidos.add(v); return v; };
function limpar(t) { let x = String(t); for (const v of conhecidos) x = x.split(v).join('[omitido]'); return x.slice(0, 300); }
const notasBrutas = [];
function checar(id, ok, nota = '') { notasBrutas.push(String(nota)); verificacoes.push({ id, ok: !!ok, ...(nota ? { nota: limpar(nota) } : {}) }); process.stderr.write(`${ok ? 'OK ' : 'FALHA'} ${id}${nota ? ' — ' + limpar(nota) : ''}\n`); }
async function seguro(id, fn) { try { await fn(); } catch (e) { checar(id, false, `exceção: ${e.message}`); } }

const hits = [];
function subirUpstream() {
  const ctx = (c, k) => createSecureContext({ cert: readFileSync(`/certs/${c}.pem`), key: readFileSync(`/certs/${k}.key`) });
  const principal = ctx('upstream', 'upstream'), estranha = ctx('estranha', 'estranha');
  const srv = createServer({ SNICallback: (nome, cb) => cb(null, nome === 'estranha.cockpit.test' ? estranha : principal), ...{ cert: readFileSync('/certs/upstream.pem'), key: readFileSync('/certs/upstream.key') } }, (req, res) => {
    const host = (req.headers.host ?? '').split('.')[0];
    if (req.url === '/' || host === 'estranha') { res.writeHead(200, { 'content-type': 'application/json' }); return res.end('{}'); }
    const okBearer = req.headers.authorization === `Bearer ${estado.bearers[host]}`;
    hits.push({ t: Date.now(), fonte: host, caminho: req.url, bearerOk: okBearer });
    res.writeHead(okBearer ? 200 : 401, { 'content-type': 'application/json' });
    res.end(JSON.stringify({ total: 2, itens: [{ id: 1 }, { id: 2 }] }));
  });
  return new Promise(ok => srv.listen(443, '0.0.0.0', () => ok(srv)));
}
const hitsDe = fonte => hits.filter(h => !fonte || h.fonte === fonte).length;

function subirAdaptador({ omitir = [], substituir = {}, esperarPronto = true } = {}) {
  const env = { PATH: process.env.PATH, NODE_EXTRA_CA_CERTS: '/certs/ca.pem', COCKPIT_ISSUER: ISSUER, COCKPIT_RESOURCE: RESOURCE, COCKPIT_BLOQUEIOS: BLOQ, COCKPIT_PORTA: String(PORTA),
    COCKPIT_MATRIZ_URL: 'https://matriz.cockpit.test/', COCKPIT_MATRIZ_BEARER: estado.bearers.matriz, COCKPIT_GESTOR_URL: 'https://gestor.cockpit.test/', COCKPIT_GESTOR_BEARER: estado.bearers.gestor,
    COCKPIT_SUB: estado.ids.felipe, COCKPIT_CLIENT_ID: 'cockpit-chatgpt', COCKPIT_CLIENT_SECRET: estado.clientes['cockpit-chatgpt'], ...substituir };
  for (const o of omitir) delete env[o];
  const p = spawn(process.execPath, ['/app/deploy/cockpit-adaptador/iniciar.mjs'], { env, stdio: ['ignore', 'pipe', 'pipe'] });
  const saida = []; p.stdout.on('data', d => saida.push(String(d))); p.stderr.on('data', d => saida.push(String(d)));
  saidasAdaptador.push(saida);
  const fim = new Promise(r => p.on('exit', code => r(code)));
  const pronto = async () => {
    for (let i = 0; i < 40; i++) {
      try { const r = await fetch(`http://127.0.0.1:${PORTA}/.well-known/oauth-protected-resource`); if (r.ok) return true; } catch {}
      if (p.exitCode !== null) return false; await dorme(250);
    }
    return false;
  };
  return { p, fim, saida, pronto, parar: async () => { p.kill('SIGTERM'); await Promise.race([fim, dorme(3000)]); } };
}
async function mcp(token, method, params, porta = PORTA) {
  const r = await fetch(`http://127.0.0.1:${porta}/mcp`, { method: 'POST', headers: { 'content-type': 'application/json', accept: 'application/json, text/event-stream', ...(token ? { authorization: `Bearer ${token}` } : {}) }, body: JSON.stringify({ jsonrpc: '2.0', id: 1, method, params }) });
  const corpo = await r.text(); capturas.push(`${r.status} ${JSON.stringify([...r.headers])} ${corpo}`);
  let json = null; try { json = JSON.parse(corpo); } catch {}
  return { status: r.status, www: r.headers.get('www-authenticate'), json };
}
const chamar = (token, nome) => mcp(token, 'tools/call', { name: nome, arguments: {} });
const eventosIntrospeccao = async () => (await A('GET', R('/events?type=INTROSPECT_TOKEN&max=1000'))).corpo;
const guardar = t => { for (const k of ['access_token', 'refresh_token', 'id_token']) segredoConhecido(t?.[k]); return t; };

async function verificar() {
  estado = JSON.parse(readFileSync(ESTADO, 'utf8'));
  for (const v of [...Object.values(estado.senhas), ...Object.values(estado.clientes), ...Object.values(estado.bearers), estado.totp.chave, process.env.ADMIN_PASS]) segredoConhecido(v);
  const totpChave = Buffer.from(estado.totp.chave, 'hex'); segredoConhecido(kc.base32 ? totpChave.toString('utf8') : '');
  const ultimo = { valor: estado.totp.valor };
  const cli = 'cockpit-chatgpt', seg = estado.clientes[cli], todos = `openid ${ESC.matriz} ${ESC.gestor}`;
  const upstream = await subirUpstream();
  const dados = {};
  const ativa = async tok => (await (await fetch(`${ISSUER}/protocol/openid-connect/token/introspect`, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ token: tok, client_id: cli, client_secret: seg }) })).json()).active === true;
  const login = async (usuario, senha, extra = {}) => { const p = kc.pkce(); const r = await kc.entrar({ clientId: extra.clientId ?? cli, usuario, senha, escopos: extra.escopos ?? todos, desafio: extra.semPkce ? null : (extra.desafio ?? p.challenge), metodo: extra.metodo, extraAuth: extra.extraAuth, totpChave: extra.totp ? totpChave : null, ultimo, codigoTotp: extra.codigoTotp ?? null }); if (r.code) segredoConhecido(r.code); return { ...r, verifier: p.verifier }; };

  // ---- Política do cliente dedicado: MFA obrigatório e acesso exclusivo
  await seguro('pkce_obrigatorio', async () => { const r = await login('felipe', estado.senhas.felipe, { semPkce: true }); checar('pkce_obrigatorio', r.fim === 'recusado_no_inicio' && r.erro === 'invalid_request', r.fim); });
  await seguro('callback_nao_registrado_recusado', async () => {
    const pedir = async redirect => { const u = new URL(`${ISSUER}/protocol/openid-connect/auth`); u.search = new URLSearchParams({ client_id: cli, response_type: 'code', redirect_uri: redirect, scope: 'openid', code_challenge: kc.pkce().challenge, code_challenge_method: 'S256' }).toString(); return new kc.Navegador().pedir(u); };
    const controle = await pedir(kc.CALLBACK);
    checar('controle_positivo_callback_registrado_mostra_login', controle.status === 200 && /name="username"/.test(controle.html), `HTTP ${controle.status}`);
    const r = await pedir('https://outro.cockpit.test/cb');
    checar('callback_nao_registrado_recusado', r.status === 400 && /redirect_uri/i.test(r.html) && !/name="username"/.test(r.html) && !r.location, `HTTP ${r.status}, página de erro de redirect_uri, sem formulário nem redirecionamento`);
  });
  await seguro('senha_errada_sem_codigo', async () => { const r = await login('felipe', kc.segredo()); checar('senha_errada_sem_codigo', r.fim === 'senha_recusada', r.fim); });
  await seguro('otp_errado_sem_codigo', async () => { const r = await login('felipe', estado.senhas.felipe, { codigoTotp: '000000' }); checar('otp_errado_sem_codigo', r.fim === 'otp_recusado', r.fim); });
  await seguro('outra_conta_negada_no_idp', async () => { const r = await login('outro', estado.senhas.outro); checar('outra_conta_negada_no_idp', r.fim === 'negado' && !r.code, `${r.fim} (senha correta, sem o papel)`); });
  await seguro('sem_mfa_exige_cadastro_e_nao_recebe_codigo', async () => {
    // Dois desfechos distintos: (a) precisa cadastrar o MFA e o faz de verdade -> segue; (b) tenta contornar o cadastro -> nunca recebe código.
    const r = await login('semmfa', estado.senhas.semmfa);
    checar('sem_mfa_exige_cadastro', r.fim === 'cadastrar_totp', `parou em ${r.fim}: precisa cadastrar o MFA (senha correta, papel presente)`);
    if (r.fim !== 'cadastrar_totp') return;
    const tentativa = await r.navegador.pedir(r.form.action, { method: 'POST', form: { ...r.form.campos, totp: '000000', userLabel: 'lab' } });
    const d1 = await kc.seguirAteDesfecho(r.navegador, tentativa);
    checar('cadastro_com_codigo_invalido_nao_conclui', d1.desfecho === 'pede_cadastro_totp' && d1.status === 200 && /totp/i.test(d1.html), `desfecho ${d1.desfecho}, passos ${d1.passos.join('>')}`);
    const burla = await r.navegador.pedir(r.navegador.url);
    const d2 = await kc.seguirAteDesfecho(r.navegador, burla);
    checar('nova_ida_ao_auth_nao_pula_o_cadastro', ['pede_cadastro_totp', 'pede_senha'].includes(d2.desfecho), `desfecho ${d2.desfecho}, passos ${d2.passos.join('>')}`);
    const omitido = await r.navegador.pedir(r.form.action, { method: 'POST', form: { ...r.form.campos, userLabel: 'lab' } });
    const d3 = await kc.seguirAteDesfecho(r.navegador, omitido);
    checar('cadastro_sem_o_campo_totp_nao_conclui', ['pede_cadastro_totp', 'pede_senha'].includes(d3.desfecho), `desfecho ${d3.desfecho}, passos ${d3.passos.join('>')}: só vale parar de novo no cadastro ou no login; sem_desfecho, página sem formulário e erro no callback reprovam`);
    checar('nenhuma_tentativa_de_burla_chegou_a_codigo', [d1, d2, d3].every(d => ['pede_cadastro_totp', 'pede_senha'].includes(d.desfecho)), 'três tentativas acompanhadas até um desfecho seguro explícito (limite de 8 redirects); sem_desfecho reprova');
    // Controle positivo: outro usuário, mesmo papel, sem MFA, que cadastra o TOTP de verdade, conclui e recebe código.
    const nome = `semmfa-${rotulo}`; const senhaN = segredoConhecido(kc.segredo());
    const papel = (await A('GET', R('/roles/cockpit-acesso'))).corpo;
    const c = await A('POST', R('/users'), { username: nome, enabled: true, email: `${nome}@cockpit.test`, emailVerified: true, firstName: nome, lastName: 'Lab', credentials: [{ type: 'password', value: senhaN, temporary: false }] });
    const idN = c.location.split('/').pop(); await A('POST', R(`/users/${idN}/role-mappings/realm`), [papel]);
    const pos = await login(nome, senhaN, { codigoTotp: 'cadastrar' });
    checar('controle_positivo_cadastro_valido_do_mfa_conclui', pos.fim === 'codigo', `quem cadastra o MFA de verdade recebe código: ${pos.fim}`);
    await A('DELETE', R(`/users/${idN}`));
  });
  await seguro('outros_clientes_nao_alterados', async () => { const r = await login('outro', estado.senhas.outro, { clientId: 'cockpit-controle' }); checar('outros_clientes_nao_alterados', r.fim === 'codigo', `cliente de controle sem o fluxo dedicado: ${r.fim}`); dados.controle = r; });
  await seguro('direct_grant_desligado', async () => {
    const pedirComo = (cid, csec, u, p) => fetch(`${ISSUER}/protocol/openid-connect/token`, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ grant_type: 'password', client_id: cid, client_secret: csec, username: u, password: p }) });
    const pedir = (cid, csec) => pedirComo(cid, csec, 'felipe', estado.senhas.felipe);
    // Controle positivo: um cliente descartável COM direct grant devolve token, então o teste detecta o furo se ele existisse.
    const idT = `cockpit-dg-${rotulo}`, segT = segredoConhecido(kc.segredo());
    const cr = await A('POST', R('/clients'), { clientId: idT, protocol: 'openid-connect', publicClient: false, secret: segT, directAccessGrantsEnabled: true, standardFlowEnabled: false });
    const ctrl = await pedirComo(idT, segT, 'outro', estado.senhas.outro); const jc = await ctrl.json().catch(() => ({})); guardar(jc);
    checar('controle_positivo_direct_grant_habilitado_emite_token', ctrl.status === 200 && !!jc.access_token, `HTTP ${ctrl.status}: o teste enxerga o furo quando ele existe`);
    await A('DELETE', R(`/clients/${cr.location.split('/').pop()}`));
    const r = await pedir(cli, seg); const j = await r.json().catch(() => ({}));
    checar('direct_grant_desligado', r.status === 400 && j.error === 'unauthorized_client' && !j.access_token, `HTTP ${r.status}, error=${j.error}: senha direta não contorna o MFA`);
  });

  // ---- PKCE plain e iss em respostas de erro
  await seguro('pkce_plain', async () => {
    const verif = kc.segredo(); const r = await login('felipe', estado.senhas.felipe, { desafio: verif, metodo: 'plain' });
    checar('pkce_plain_recusado', r.fim === 'recusado_no_inicio' && r.erro === 'invalid_request', `${r.fim}/${r.erro}: o cliente só aceita S256`);
    const conf = await (await fetch(`${ISSUER}/.well-known/openid-configuration`)).json();
    dados.issErroAnunciado = conf.authorization_response_iss_parameter_supported === true;
    checar('iss_em_erro_conforme_o_anuncio', dados.issErroAnunciado ? r.iss === ISSUER : true, dados.issErroAnunciado ? `anunciado: o erro de autorização traz iss=${r.iss === ISSUER ? 'igual ao issuer' : 'AUSENTE/DIFERENTE'}` : 'não anunciado pelo IdP: nada a exigir');
    const sem = await login('felipe', estado.senhas.felipe, { semPkce: true });
    if (dados.issErroAnunciado) checar('iss_no_erro_de_pkce_ausente', sem.iss === ISSUER, `iss=${sem.iss === ISSUER ? 'igual ao issuer' : 'AUSENTE/DIFERENTE'}`);
  });
  await seguro('resource_param', async () => {
    // FR-A8: testa `resource` (RFC 8707) no authorize E no token, com um valor de outro adaptador e com um valor malformado. Observação, não aprovação: não relaxa a spec.
    const outroRes = 'https://outro-adaptador.cockpit.test/mcp';
    const audDe = t => [].concat(kc.claims(t.access_token).aud);
    const L = await login('felipe', estado.senhas.felipe, { totp: true, extraAuth: { resource: outroRes } });
    const t = guardar((await kc.trocar({ clientId: cli, clientSecret: seg, code: L.code, verifier: L.verifier })).corpo);
    const audAuth = audDe(t);
    const L2 = await login('felipe', estado.senhas.felipe, { totp: true });
    const r2 = await kc.trocar({ clientId: cli, clientSecret: seg, code: L2.code, verifier: L2.verifier, extra: { resource: outroRes } });
    const audTok = r2.status === 200 ? audDe(guardar(r2.corpo)) : [];
    const L3 = await login('felipe', estado.senhas.felipe, { totp: true });
    const r3 = await kc.trocar({ clientId: cli, clientSecret: seg, code: L3.code, verifier: L3.verifier, extra: { resource: 'não-é-uri' } });
    if (r3.corpo?.access_token) guardar(r3.corpo);
    const ignoraAuth = audAuth.includes(RESOURCE) && !audAuth.includes(outroRes);
    const ignoraTok = r2.status === 200 && audTok.includes(RESOURCE) && !audTok.includes(outroRes);
    const aceitaMalformado = r3.status === 200;
    checar('observacao_idp_ignora_resource_no_authorize', ignoraAuth, `aud mantém o do mapper; o IdP não aplicou nem validou resource no authorize`);
    checar('observacao_idp_ignora_resource_no_token', ignoraTok, `HTTP ${r2.status}; aud do mapper; resource de outro adaptador não aplicado no token`);
    checar('observacao_idp_aceita_resource_malformado', aceitaMalformado, `HTTP ${r3.status}: o IdP não valida o formato; FR-A8 NÃO é cumprido pelo IdP (nesta configuração do 26.4.7)`);
  });

  // ---- Login completo do usuário autorizado (L1): tokens para o adaptador
  let A1;
  await seguro('login_autorizado', async () => {
    const L = await login('felipe', estado.senhas.felipe, { totp: true });
    checar('login_autorizado_com_mfa_emite_codigo', L.fim === 'codigo', L.fim);
    checar('iss_na_resposta_de_autorizacao', L.iss === ISSUER, 'iss do callback igual ao issuer');
    const t = await kc.trocar({ clientId: cli, clientSecret: seg, code: L.code, verifier: L.verifier }); A1 = guardar(t.corpo);
    checar('troca_de_codigo_com_pkce', t.status === 200 && !!A1.access_token, `HTTP ${t.status}`);
    const reuso = await kc.trocar({ clientId: cli, clientSecret: seg, code: L.code, verifier: L.verifier });
    checar('codigo_reutilizado_recusado', reuso.status >= 400, `HTTP ${reuso.status}`);
    checar('reuso_de_codigo_revoga_o_que_foi_emitido', await ativa(A1.access_token) === false, 'o token trocado antes passa a inativo (RFC 6749 §4.1.2), visto pela introspecção do Keycloak');
    const c = kc.claims(A1.access_token); segredoConhecido(A1.access_token);
    checar('token_tem_sub_do_usuario', c.sub === estado.ids.felipe, 'mapper de sub presente');
    checar('aud_fixada_pelo_mapper', [].concat(c.aud).includes(RESOURCE), 'aud contém o resource do adaptador');
    checar('escopos_pedidos_no_token', c.scope.includes(ESC.matriz) && c.scope.includes(ESC.gestor), 'os dois escopos de leitura');
    checar('iss_do_token', c.iss === ISSUER, 'issuer do IdP');
    checar('token_dura_no_maximo_900s', c.exp - c.iat <= 900, `${c.exp - c.iat}s`);
  });
  await seguro('pkce_errado', async () => { const L = await login('felipe', estado.senhas.felipe, { totp: true }); const t = await kc.trocar({ clientId: cli, clientSecret: seg, code: L.code, verifier: kc.pkce().verifier }); checar('pkce_errado_recusado', t.status >= 400, `HTTP ${t.status}`); });
  await seguro('refresh', async () => {
    const L = await login('felipe', estado.senhas.felipe, { totp: true }); const t = guardar((await kc.trocar({ clientId: cli, clientSecret: seg, code: L.code, verifier: L.verifier })).corpo);
    const novo = guardar((await kc.renovar({ clientId: cli, clientSecret: seg, refresh: t.refresh_token })).corpo);
    checar('refresh_rotaciona', !!novo.refresh_token && novo.refresh_token !== t.refresh_token, 'novo refresh token emitido');
    const reuso = await kc.renovar({ clientId: cli, clientSecret: seg, refresh: t.refresh_token });
    checar('refresh_antigo_recusado', reuso.status >= 400, `HTTP ${reuso.status}`);
    const apos = await kc.renovar({ clientId: cli, clientSecret: seg, refresh: novo.refresh_token });
    checar('reuso_revoga_a_familia', apos.status >= 400, `HTTP ${apos.status}: o refresh vigente também caiu`);
  });
  // Sessão nova para o adaptador: o teste de reuso acima pode derrubar outras sessões do usuário.
  let S;
  await seguro('login_para_adaptador', async () => {
    const L = await login('felipe', estado.senhas.felipe, { totp: true });
    S = guardar((await kc.trocar({ clientId: cli, clientSecret: seg, code: L.code, verifier: L.verifier })).corpo);
    checar('sessao_nova_para_o_adaptador', !!S.access_token, L.fim);
  });
  if (!S?.access_token) { checar('adaptador_nao_testado', false, 'sem token autorizado'); return fechar(upstream); }

  // ---- Adaptador real (iniciar.mjs) contra o Keycloak por HTTPS
  await seguro('inicio_seguro', async () => {
    for (const [id, cfg] of [['sem_configuracao', { omitir: ['COCKPIT_ISSUER'] }], ['issuer_http', { substituir: { COCKPIT_ISSUER: 'http://kc.cockpit.test/realms/cockpit' } }], ['idp_indisponivel', { substituir: { COCKPIT_ISSUER: 'https://inexistente.cockpit.test/realms/cockpit' } }], ['bearer_interno_ausente', { omitir: ['COCKPIT_GESTOR_BEARER'] }]]) {
      const a = subirAdaptador(cfg); const code = await Promise.race([a.fim, dorme(15000).then(() => 'timeout')]);
      if (code === 'timeout') await a.parar();
      checar(`nao_inicia_${id}`, code === 1, `saída ${code}`);
    }
  });
  const adaptador = subirAdaptador();
  if (!await adaptador.pronto()) { checar('adaptador_inicia_com_idp_real', false, limpar(adaptador.saida.join(''))); await adaptador.parar(); return fechar(upstream); }
  checar('adaptador_inicia_com_idp_real', true, 'iniciar.mjs: metadata e issuer conferidos por HTTPS com certificado validado');
  const tokenA = S.access_token;
  await seguro('adaptador', async () => {
    const meta = await (await fetch(`http://127.0.0.1:${PORTA}/.well-known/oauth-protected-resource`)).json();
    checar('metadata_separa_resource_e_issuer', meta.resource === RESOURCE && meta.authorization_servers?.[0] === ISSUER, 'resource do adaptador; issuer do IdP');
    const semToken = await mcp(null, 'tools/list', {}); checar('sem_token_401_com_desafio', semToken.status === 401 && /resource_metadata=/.test(semToken.www ?? ''), `HTTP ${semToken.status}`);
    const adulterado = await mcp(`${tokenA.slice(0, -4)}AAAA`, 'tools/list', {}); checar('assinatura_invalida_401', adulterado.status === 401, `HTTP ${adulterado.status}`);
    const lista = await mcp(tokenA, 'tools/list', {}); checar('tools_list_com_token', lista.status === 200 && lista.json?.result?.tools?.length === 4 && lista.json.result.tools.every(t => t.annotations?.readOnlyHint === true), '4 ferramentas somente leitura');

    // Introspecção ANTES de cada consulta interna: uma ao validar a sessão e outra imediatamente antes de cada GET interno.
    const ev0 = (await eventosIntrospeccao()).length, h0 = hitsDe();
    const completa = await chamar(tokenA, 'o_que_depende_de_mim');
    const ev1 = await eventosIntrospeccao(); const novos = hits.slice(h0);
    const saida = completa.json?.result?.structuredContent;
    checar('consulta_completa_nas_duas_fontes', completa.status === 200 && saida?.fontes?.length === 2 && saida.fontes.every(f => f.cobertura === 'consultada'), `HTTP ${completa.status}`);
    checar('bearer_interno_correto_nas_apis', novos.length === 2 && novos.every(h => h.bearerOk), `${novos.length} GET internos com o Bearer da própria fonte`);
    const tempos = ev1.map(e => e.time).sort((a, b) => a - b).slice(-(ev1.length - ev0));
    checar('uma_introspeccao_para_validar_e_uma_por_get_interno', ev1.length - ev0 === 1 + novos.length, `${ev1.length - ev0} evento(s) para ${novos.length} GET internos`);
    checar('cada_get_interno_precedido_de_introspeccao', novos.every((h, k) => tempos.filter(t => t <= h.t).length >= k + 2), 'o k-ésimo GET só ocorre depois de k+1 introspecções (relógio do Keycloak × do laboratório, mesmo host)');
    checar('financeiro_declarado_indisponivel', saida?.cobertura?.gestor_financeiro === 'indisponivel_corte_e_id_da_alfa_pendentes', 'sem total zero');
    checar('nenhum_caminho_financeiro_consultado', hits.every(h => /acompanhamentos|central\/(chamados|atividade)/.test(h.caminho)), 'só rotas catalogadas');

    // Escopos parciais, por refresh com escopo reduzido (mesma sessão)
    const B = guardar((await kc.renovar({ clientId: cli, clientSecret: seg, refresh: S.refresh_token, escopo: `openid ${ESC.matriz}` })).corpo);
    const C = guardar((await kc.renovar({ clientId: cli, clientSecret: seg, refresh: B.refresh_token, escopo: 'openid' })).corpo);
    checar('token_reduzido_so_matriz', kc.claims(B.access_token).scope.includes(ESC.matriz) && !kc.claims(B.access_token).scope.includes(ESC.gestor), 'escopo do gestor ausente no token');
    const hm = hitsDe('matriz'), hg = hitsDe('gestor');
    const parcial = await chamar(B.access_token, 'destrava_equipe'); const f = parcial.json?.result?.structuredContent;
    checar('escopo_unico_gera_resultado_parcial', parcial.status === 200 && f?.fontes?.some(x => x.origem === 'gestor' && x.cobertura === 'sem_escopo') && f.fontes.some(x => x.origem === 'matriz' && x.cobertura === 'consultada'), 'matriz consultada; gestor sem_escopo');
    checar('fonte_sem_escopo_nao_e_consultada', hitsDe('gestor') === hg && hitsDe('matriz') === hm + 1, 'zero GET ao gestor');
    const hAntes = hitsDe(); const nenhum = await chamar(C.access_token, 'o_que_depende_de_mim');
    checar('nenhum_escopo_recusa_com_desafio_mcp', nenhum.json?.result?.isError === true && /insufficient_scope/.test(JSON.stringify(nenhum.json.result._meta?.['mcp/www_authenticate'] ?? '')) && hitsDe() === hAntes, 'isError + _meta["mcp/www_authenticate"], zero GET interno');
    dados.B = B.access_token;

    // Identidade: mesmo issuer, outro sub (cliente de controle) => 403 sem consulta
    const lc = await login('outro', estado.senhas.outro, { clientId: 'cockpit-controle' });
    if (lc.code) {
      const tc = guardar((await kc.trocar({ clientId: 'cockpit-controle', clientSecret: estado.clientes['cockpit-controle'], code: lc.code, verifier: lc.verifier })).corpo);
      const h1 = hitsDe(); const outro = await chamar(tc.access_token, 'o_que_depende_de_mim');
      checar('outro_sub_do_mesmo_issuer_403', outro.status === 403 && hitsDe() === h1, `HTTP ${outro.status}`);
    } else checar('outro_sub_do_mesmo_issuer_403', false, 'sem token de controle');

    // Audiência: outra instância com resource diferente rejeita este token
    const alt = subirAdaptador({ substituir: { COCKPIT_RESOURCE: 'https://outro-adaptador.cockpit.test/mcp', COCKPIT_PORTA: String(PORTA + 1) } });
    const prontoAlt = await (async () => { for (let i = 0; i < 40; i++) { try { if ((await fetch(`http://127.0.0.1:${PORTA + 1}/.well-known/oauth-protected-resource`)).ok) return true; } catch {} await dorme(250); } return false; })();
    if (prontoAlt) { const r = await mcp(tokenA, 'tools/list', {}, PORTA + 1); checar('audiencia_errada_recusada', r.status === 401, `HTTP ${r.status}`); } else checar('audiencia_errada_recusada', false, 'instância extra não subiu');
    await alt.parar();

    // Rotação REAL de chave de assinatura: nova chave RS256 de prioridade maior; a antiga segue publicada (token antigo vale), a nova assina os tokens novos.
    const L0 = await login('felipe', estado.senhas.felipe, { totp: true });
    const R1 = guardar((await kc.trocar({ clientId: cli, clientSecret: seg, code: L0.code, verifier: L0.verifier })).corpo);
    const kid1 = JSON.parse(Buffer.from(R1.access_token.split('.')[0], 'base64url')).kid;
    const realmId = (await A('GET', R(''))).corpo.id;
    await A('POST', '/realms/' + kc.REALM + '/components', { name: `rsa-rotacionada-${rotulo}`, providerId: 'rsa-generated', providerType: 'org.keycloak.keys.KeyProvider', parentId: realmId, config: { priority: [String(Math.floor(Date.now() / 1000))], keySize: ['2048'], algorithm: ['RS256'], enabled: ['true'], active: ['true'] } });
    const R2 = guardar((await kc.renovar({ clientId: cli, clientSecret: seg, refresh: R1.refresh_token })).corpo);
    const kid2 = JSON.parse(Buffer.from(R2.access_token.split('.')[0], 'base64url')).kid;
    checar('rotacao_real_novo_token_com_outro_kid', !!kid1 && !!kid2 && kid1 !== kid2, 'o IdP passou a assinar com outra chave');
    const novoTok = await mcp(R2.access_token, 'tools/list', {});
    checar('rotacao_token_novo_aceito_apos_refetch_do_jwks', novoTok.status === 200, `HTTP ${novoTok.status}: kid desconhecido provoca nova leitura do JWKS`);
    // Resultado inequívoco: a chave antiga segue no JWKS (assinatura) e a sessão segue ativa na introspecção; então o adaptador DEVE aceitar. 401 aqui seria defeito, não "talvez".
    const jwksRot = await (await fetch(`${ISSUER}/protocol/openid-connect/certs`)).json();
    const antigaPublicada = jwksRot.keys.some(k => k.kid === kid1), novaPublicada = jwksRot.keys.some(k => k.kid === kid2);
    checar('rotacao_chave_antiga_segue_publicada_no_jwks', antigaPublicada && novaPublicada, `kid antigo e novo no JWKS (assinatura): ${antigaPublicada}/${novaPublicada}`);
    const antigoAtivo = await ativa(R1.access_token);
    checar('rotacao_sessao_do_token_antigo_ativa_na_introspeccao', antigoAtivo === true, 'a rotação de chave não revoga a sessão (introspecção do Keycloak)');
    const antigoTok = await mcp(R1.access_token, 'tools/list', {});
    checar('rotacao_token_antigo_aceito_enquanto_a_chave_antiga_esta_publicada', antigoTok.status === 200, `HTTP ${antigoTok.status}: esperado 200 (assinatura pela chave antiga publicada + introspecção ativa)`);
    const tampa = await mcp(`${R2.access_token.split('.')[0]}.${R2.access_token.split('.')[1]}.${R1.access_token.split('.')[2]}`, 'tools/list', {});
    checar('rotacao_assinatura_de_outra_chave_recusada', tampa.status === 401, `HTTP ${tampa.status}: payload novo com assinatura da chave antiga`);

    // Bloqueio local persistente, lido a cada chamada
    const bl = criarBloqueios(BLOQ); const h2 = hitsDe();
    bl.bloquear(ISSUER, estado.ids.felipe); const bloqueada = await chamar(tokenA, 'o_que_depende_de_mim');
    writeFileSync(BLOQ, '{corrompido'); const corrompido = await chamar(tokenA, 'o_que_depende_de_mim');
    checar('bloqueio_local_recusa_sem_consulta', bloqueada.status === 401 && corrompido.status === 401 && hitsDe() === h2, 'par bloqueado e arquivo corrompido (falha fechada)');
    writeFileSync(BLOQ, '[]'); const liberada = await chamar(tokenA, 'estado_das_fontes');
    checar('bloqueio_lido_a_cada_chamada', liberada.status === 200, 'sem cache local');
  });

  // ---- Revogação no IdP: o JWT continua válido pela assinatura; só a introspecção recusa
  await seguro('revogacao', async () => {
    const h = hitsDe(); const jwks = await (await fetch(`${ISSUER}/protocol/openid-connect/certs`)).json();
    const obterJwk = async kid => jwks.keys.find(k => k.kid === kid) ?? null;
    const cfg = { issuer: ISSUER, resource: RESOURCE, identidades: [{ issuer: ISSUER, sub: estado.ids.felipe }] };
    const antes = await chamar(tokenA, 'o_que_depende_de_mim'); checar('antes_da_revogacao_responde', antes.status === 200, `HTTP ${antes.status}`);
    const h1 = hitsDe();
    const t0 = Date.now(); await A('POST', R(`/users/${estado.ids.felipe}/logout`));
    let ms = null;
    for (let i = 0; i < 120; i++) { const r = await chamar(tokenA, 'o_que_depende_de_mim'); if (r.status === 401) { ms = Date.now() - t0; break; } await dorme(500); }
    checar('revogacao_dentro_de_30s', ms !== null && ms <= 30000, `recusado após ${ms} ms`);
    checar('revogada_sem_consulta_interna', hitsDe() === h1, 'nenhum GET interno após o logout');
    let jwtValido = false; try { await verificarJwt(tokenA, cfg, { obterJwk }); jwtValido = true; } catch {}
    checar('jwt_segue_valido_pela_assinatura', jwtValido, 'por isso a introspecção a cada chamada é obrigatória');
    const outraSessao = await chamar(dados.B, 'destrava_equipe'); checar('refresh_da_mesma_sessao_tambem_revogado', outraSessao.status === 401, `HTTP ${outraSessao.status}`);
    verificacoes.push({ id: 'medida_revogacao_ms', ok: true, valor: ms });
  });
  await adaptador.parar();

  // ---- Transporte com DNS e TLS reais
  await seguro('dns', async () => {
    const caminho = '/realms/cockpit/.well-known/openid-configuration';
    const nomes = ['kc', 'misto', 'v6', 'v6doc', 'flip', 'naocert', 'estranha'];
    const t = criarTransporte({ destinos: nomes.map(n => `https://${n}.cockpit.test${n === 'estranha' ? '/' : caminho}`) });
    const url = n => `https://${n}.cockpit.test${n === 'estranha' ? '/' : caminho}`;
    const tenta = async n => { try { await t(url(n)); return true; } catch (e) { return e.message; } };
    checar('transporte_ok_com_ca_local_e_ip_global', await tenta('kc') === true, 'TLS validado pela CA do laboratório');
    checar('dns_misto_recusado', await tenta('misto') !== true, 'A global + A privado');
    checar('ipv6_privado_recusado', await tenta('v6') !== true, 'fd00::/8');
    checar('ipv6_documentacao_recusado', await tenta('v6doc') !== true, '2001:db8::/32');
    const a0 = dns.consultasA.get('flip.cockpit.test') ?? 0; const r1 = await tenta('flip'); const a1 = dns.consultasA.get('flip.cockpit.test') ?? 0;
    checar('uma_resolucao_por_requisicao_e_ip_fixado', r1 === true && a1 - a0 === 1, `${a1 - a0} consulta(s) A durante a conexão`);
    const r2 = await tenta('flip'); checar('rebinding_para_ip_privado_recusado', r2 !== true && (dns.consultasA.get('flip.cockpit.test') ?? 0) === a1 + 1, 'segunda resolução devolveu 10.x');
    checar('certificado_com_nome_errado_recusado', await tenta('naocert') !== true, 'SAN não cobre o host');
    checar('ca_desconhecida_recusada', await tenta('estranha') !== true, 'cadeia fora da CA do laboratório');
    for (const [id, alvo] of [['ip_literal', 'https://11.77.0.2/x'], ['porta_explicita', 'https://kc.cockpit.test:8443/x'], ['http', 'http://kc.cockpit.test/x']]) {
      let recusou = false; try { criarTransporte({ destinos: [alvo] }); } catch { recusou = true; }
      checar(`destino_${id}_recusado_na_configuracao`, recusou);
    }
    const fora = spawn(process.execPath, ['-e', `fetch('${ISSUER}/.well-known/openid-configuration').then(()=>process.exit(0),()=>process.exit(3))`], { env: { PATH: process.env.PATH } });
    const code = await new Promise(r => fora.on('exit', r)); checar('ca_local_nao_e_confianca_global', code === 3, 'processo sem NODE_EXTRA_CA_CERTS não valida o IdP');
  });

  return fechar(upstream);
}

// ---- Varredura de segredos: função pura (testada com controles de detecção) e escopo declarado
const JWT = /eyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]*/;
const PADROES = [['jwt', JWT], ['bearer', /Bearer\s+[A-Za-z0-9._~+\/-]{8,}(?![A-Za-z0-9._~+\/=-])/], ['code_na_url', /[?&]code=[A-Za-z0-9._-]{20,}/], ['segredo_na_url', /(client_secret|password|refresh_token)=[^&\s"]{8,}/]];
export function varrerTexto(texto, segredos) {
  const achados = [];
  for (const v of segredos) if (texto.includes(v)) achados.push('valor_conhecido');
  for (const [nome, re] of PADROES) if (re.test(texto)) achados.push(nome);
  return achados;
}
function controlesDeDeteccao() {
  const plantado = kc.segredo(); const cj = `eyJ${'a'.repeat(12)}.${'b'.repeat(12)}.${'c'.repeat(8)}`;
  checar('controle_varredura_detecta_valor_conhecido', varrerTexto(`linha ${plantado} fim`, new Set([plantado])).includes('valor_conhecido'), 'segredo sintético plantado');
  checar('controle_varredura_detecta_jwt', varrerTexto(`x ${cj} y`, new Set()).includes('jwt'), 'JWT plantado');
  checar('controle_varredura_detecta_bearer', varrerTexto('Authorization: Bearer abcdefghijkl', new Set()).includes('bearer'), 'cabeçalho de autorização plantado');
  checar('controle_varredura_detecta_code_na_url', varrerTexto('GET /cb?code=0123456789abcdef0123456789', new Set()).includes('code_na_url'), 'code plantado');
  checar('controle_varredura_texto_limpo_nao_dispara', varrerTexto('adaptador iniciado na porta 18080', new Set([plantado])).length === 0, 'sem falso positivo');
}
function fechar(upstream) {
  // Escopo: log do adaptador (stdout+stderr de TODAS as instâncias), respostas HTTP do adaptador (inclui metadata e desafios 401) e as notas do relatório.
  // Logs do harness e do Keycloak são varridos depois, pelo modo `varrer` (executar.sh), porque só existem quando esta execução termina.
  const texto = saidasAdaptador.map(s => s.join('')).join('\n'); const resp = capturas.join('\n');
  if (process.env.LAB_RASTRO) process.stderr.write(`--- log do adaptador ---\n${texto}\n--- fim ---\n`);
  controlesDeDeteccao();
  const aLog = varrerTexto(texto, conhecidos), aResp = varrerTexto(resp, conhecidos);
  const nLinhas = texto.split('\n').filter(Boolean).length;
  checar('logs_do_adaptador_sem_segredos', !aLog.length && nLinhas > 0, `achados=[${aLog}] ${conhecidos.size} segredos sintéticos + 4 padrões; ${nLinhas} linhas de log de ${saidasAdaptador.length} instâncias`);
  checar('respostas_do_adaptador_sem_segredos', !aResp.length && capturas.length > 0, `achados=[${aResp}] ${capturas.length} respostas`);
  const aNotas = varrerTexto(notasBrutas.join('\n'), conhecidos); checar('notas_brutas_do_harness_sem_segredos', !aNotas.length, `achados=[${aNotas}] notas antes da sanitização, para o relatório não depender só do filtro`);
  const relatorio = { rotulo, quando: new Date().toISOString(), node: process.version, escopo_varredura: ['log do adaptador (todas as instâncias)', 'respostas HTTP do adaptador', 'notas do harness antes da sanitização', 'relatório serializado', 'log do harness e log do Keycloak (modo varrer)'], fora_do_escopo_varredura: ['respostas do endpoint OAuth do Keycloak (tokens e códigos, que o harness usa e não persiste)', 'tráfego de rede bruto', 'disco e banco do Keycloak'], verificacoes, resumo: { total: verificacoes.length, falhas: verificacoes.filter(v => !v.ok).length } };
  const vazou = varrerTexto(JSON.stringify(relatorio, null, 2), conhecidos);
  checar('relatorio_sem_segredos', !vazou.length, `achados=[${vazou}]`);
  relatorio.verificacoes = verificacoes; relatorio.resumo = { total: verificacoes.length, falhas: verificacoes.filter(v => !v.ok).length };
  writeFileSync(`${SAIDA}/relatorio-${rotulo}.json`, JSON.stringify(relatorio, null, 2));
  estado.totp.valor = Math.max(estado.totp.valor, kc.contador()); mkEstado(estado);
  upstream.close(); dns.fechar();
  process.exitCode = relatorio.resumo.falhas ? 1 : 0;
}
// Varre os artefatos que só existem depois da execução: log do harness, log do Keycloak e relatórios. Detecta também um segredo plantado.
function varrerArtefatos() {
  const s = JSON.parse(readFileSync(ESTADO, 'utf8'));
  const segredos = new Set([...Object.values(s.senhas), ...Object.values(s.clientes), ...Object.values(s.bearers), s.totp.chave, process.env.ADMIN_PASS].filter(v => typeof v === 'string' && v.length >= 8));
  const arquivos = readdirSync(SAIDA).filter(f => new RegExp(`(^|-)${rotulo}\\.(log|txt|json)$`).test(f) && !f.startsWith('varredura-'));
  const resultado = []; let ok = true;
  for (const f of arquivos) { const a = varrerTexto(readFileSync(`${SAIDA}/${f}`, 'utf8'), segredos); resultado.push({ arquivo: f, achados: a }); if (a.length) ok = false; }
  const plantado = kc.segredo(); const detecta = varrerTexto(`log ${plantado}`, new Set([plantado])).includes('valor_conhecido');
  const rel = { rotulo, arquivos: resultado, controle_de_deteccao: detecta, segredos_procurados: segredos.size, padroes: PADROES.map(p => p[0]), ok: ok && detecta && arquivos.length >= 3 };
  writeFileSync(`${SAIDA}/varredura-${rotulo}.json`, JSON.stringify(rel, null, 2));
  process.stderr.write(`varredura ${rotulo}: ${arquivos.length} arquivos, ${segredos.size} segredos, ok=${rel.ok}\n`);
  process.exitCode = rel.ok ? 0 : 1;
}
const segredosCount = () => conhecidos.size;

if (modo === 'preparar') { try { await preparar(); process.stderr.write('preparado\n'); } catch (e) { process.stderr.write(`FALHA preparar: ${e.message}\n`); process.exitCode = 1; } dns.fechar(); }
else if (modo === 'verificar') await verificar();
else if (modo === 'varrer') { varrerArtefatos(); dns.fechar(); }
else if (modo === 'zerar') { await A('DELETE', R('')); dns.fechar(); } // só para repetir o laboratório contra o mesmo Keycloak
else { process.stderr.write('uso: lab.mjs preparar | verificar <rotulo>\n'); process.exitCode = 2; dns.fechar(); }
