// Cliente mínimo do Keycloak para o laboratório: administração e navegação do fluxo de login.
// Nenhum segredo é fixo aqui: senhas, TOTP e segredo de cliente chegam por parâmetro e vêm do estado efêmero.
import { createHmac, randomBytes, createHash } from 'node:crypto';

export const IDP = 'https://kc.cockpit.test';
export const REALM = 'cockpit';
export const CALLBACK = 'https://callback.cockpit.test/cb';

const entidades = s => s.replace(/&amp;/g, '&').replace(/&quot;/g, '"').replace(/&#x2F;/g, '/').replace(/&#39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>');
const rastro = m => { if (process.env.LAB_RASTRO) process.stderr.write(`  [login] ${m}\n`); };
const aleatorio = (n = 24) => randomBytes(n).toString('base64url');
export const segredo = aleatorio;

// --- TOTP (RFC 6238, SHA-1, 6 dígitos, 30 s) ---
const B32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
export function base32(texto) {
  let bits = 0, valor = 0; const bytes = [];
  for (const c of texto.replace(/[\s=]/g, '').toUpperCase()) {
    valor = (valor << 5) | B32.indexOf(c); bits += 5;
    if (bits >= 8) { bytes.push((valor >>> (bits - 8)) & 255); bits -= 8; }
  }
  return Buffer.from(bytes);
}
export const contador = (agora = Date.now()) => Math.floor(agora / 30000);
export function totp(chave, c = contador()) {
  const buf = Buffer.alloc(8); buf.writeBigUInt64BE(BigInt(c));
  const h = createHmac('sha1', chave).update(buf).digest();
  const o = h[19] & 15;
  return String(((h.readUInt32BE(o) & 0x7fffffff) % 1_000_000)).padStart(6, '0');
}
/** Espera o contador mudar quando o código desse período já foi consumido (o Keycloak recusa reuso). */
export async function proximoCodigo(chave, ultimo) {
  while (contador() <= ultimo.valor) await new Promise(r => setTimeout(r, 1000));
  ultimo.valor = contador();
  rastro(`totp contador=${ultimo.valor}`);
  return totp(chave, ultimo.valor);
}

// --- PKCE ---
export function pkce() {
  const verifier = aleatorio(48);
  return { verifier, challenge: createHash('sha256').update(verifier).digest('base64url') };
}

// --- Sessão HTTP com cookies (navegador simplificado, sem seguir redirects automaticamente) ---
export class Navegador {
  constructor() { this.cookies = new Map(); }
  async pedir(url, { method = 'GET', form } = {}) {
    const headers = { cookie: [...this.cookies].map(([k, v]) => `${k}=${v}`).join('; ') };
    let body;
    if (form) { headers['content-type'] = 'application/x-www-form-urlencoded'; body = new URLSearchParams(form).toString(); }
    const r = await fetch(url, { method, headers, body, redirect: 'manual' });
    for (const c of r.headers.getSetCookie()) {
      const [par] = c.split(';'); const i = par.indexOf('=');
      const nome = par.slice(0, i), valor = par.slice(i + 1);
      if (valor === '' || /max-age=0/i.test(c)) this.cookies.delete(nome); else this.cookies.set(nome, valor);
    }
    rastro(`${method} ${new URL(url).pathname.split('/').slice(-2).join('/')} -> ${r.status}`);
    return { status: r.status, location: r.headers.get('location'), html: await r.text() };
  }
}
export function formulario(html) {
  const f = /<form\b[^>]*\baction="([^"]+)"[^>]*>([\s\S]*?)<\/form>/i.exec(html);
  if (!f) return null;
  const campos = {};
  for (const m of f[2].matchAll(/<input\b[^>]*>/gi)) {
    const nome = /\bname="([^"]*)"/.exec(m[0])?.[1];
    if (nome) campos[nome] = entidades(/\bvalue="([^"]*)"/.exec(m[0])?.[1] ?? '');
  }
  return { action: entidades(f[1]), campos, html: f[2] };
}
const codigoDe = loc => { try { const u = new URL(loc); return u.origin + u.pathname === CALLBACK ? { code: u.searchParams.get('code'), iss: u.searchParams.get('iss'), state: u.searchParams.get('state'), erro: u.searchParams.get('error') } : null; } catch { return null; } };

/**
 * Percorre o login. Devolve o ponto em que parou:
 *  { fim: 'codigo', code, iss } | { fim: 'negado' } | { fim: 'cadastrar_totp', navegador, pagina } |
 *  { fim: 'pede_otp', ... } | { fim: 'senha_recusada' } | { fim: 'otp_recusado' }
 */
export async function entrar({ clientId, usuario, senha, escopos, desafio, metodo = 'S256', extraAuth = {}, totpChave = null, ultimo = null, codigoTotp = null, state = aleatorio(8) }) {
  const nav = new Navegador();
  const u = new URL(`${IDP}/realms/${REALM}/protocol/openid-connect/auth`);
  u.search = new URLSearchParams({ client_id: clientId, response_type: 'code', redirect_uri: CALLBACK, scope: escopos, state, nonce: aleatorio(8),
    ...(desafio ? { code_challenge: desafio, code_challenge_method: metodo } : {}) }).toString();
  for (const [nome, valor] of Object.entries(extraAuth)) for (const v of [].concat(valor)) u.searchParams.append(nome, v);
  nav.url = u.href;
  let r = await nav.pedir(u);
  if (r.status === 302) { const c = codigoDe(r.location); return c?.erro ? { fim: 'recusado_no_inicio', erro: c.erro, iss: c.iss } : { fim: 'inesperado', status: r.status }; }
  let f = formulario(r.html);
  if (!f?.campos.hasOwnProperty('username')) return { fim: 'inesperado', status: r.status };
  r = await nav.pedir(f.action, { method: 'POST', form: { username: usuario, password: senha, credentialId: '' } });
  return continuar(nav, r, { totpChave, ultimo, codigoTotp });
}
/** Segue os redirects da mesma sessão até um desfecho limitado: código emitido, formulário ou erro. Nunca segue além de `max` passos. */
export async function seguirAteDesfecho(nav, r, max = 8) {
  const passos = [r.status];
  for (let i = 0; i < max && r.status === 302; i++) {
    const c = codigoDe(r.location);
    if (c?.code) return { desfecho: 'codigo', passos };
    if (c?.erro) return { desfecho: 'erro_no_callback', erro: c.erro, passos };
    r = await nav.pedir(r.location); passos.push(r.status);
  }
  if (r.status === 302) return { desfecho: 'sem_desfecho', passos };
  const f = formulario(r.html);
  const campos = f ? Object.keys(f.campos) : [];
  const desfecho = campos.includes('totpSecret') ? 'pede_cadastro_totp' : campos.includes('otp') ? 'pede_otp' : campos.includes('username') ? 'pede_senha' : 'pagina_sem_formulario';
  return { desfecho, passos, status: r.status, html: r.html };
}
export async function continuar(nav, r, { totpChave, ultimo, codigoTotp }) {
  for (let i = 0; i < 6; i++) {
    if (r.status === 302) {
      const c = codigoDe(r.location);
      if (c?.code) return { fim: 'codigo', code: c.code, iss: c.iss, state: c.state };
      if (c?.erro) return { fim: 'negado', erro: c.erro };
      r = await nav.pedir(r.location); continue;
    }
    const f = formulario(r.html);
    rastro(`pagina campos=${f ? Object.keys(f.campos).join(',') : 'sem-form'}`);
    if (!f) return { fim: 'negado', status: r.status };
    if (f.campos.hasOwnProperty('username')) return { fim: 'senha_recusada' };
    if (f.campos.hasOwnProperty('totpSecret') || f.campos.hasOwnProperty('totp') && !f.campos.hasOwnProperty('otp')) {
      // O Keycloak usa os bytes do segredo cru (campo totpSecret) como chave HMAC; a versão base32 é só para o app autenticador.
      const chave = Buffer.from(f.campos.totpSecret ?? '', 'utf8');
      if (codigoTotp === 'cadastrar') {
        const c = await proximoCodigo(chave, ultimo);
        const resp = await nav.pedir(f.action, { method: 'POST', form: { ...f.campos, totp: c, userLabel: 'lab' } });
        r = resp; ultimo.chave = chave; continue;
      }
      return { fim: 'cadastrar_totp', navegador: nav, pagina: r, form: f };
    }
    if (f.campos.hasOwnProperty('otp')) {
      if (!totpChave && codigoTotp == null) return { fim: 'pede_otp', navegador: nav, form: f };
      const c = codigoTotp ?? await proximoCodigo(totpChave, ultimo);
      r = await nav.pedir(f.action, { method: 'POST', form: { otp: c, login: 'Sign In' } });
      const g = formulario(r.html);
      if (r.status !== 302 && g?.campos.hasOwnProperty('otp')) return { fim: 'otp_recusado' };
      continue;
    }
    return { fim: 'negado', status: r.status };
  }
  return { fim: 'inesperado' };
}
export async function trocar({ clientId, clientSecret, code, verifier, extra = {} }) {
  const r = await fetch(`${IDP}/realms/${REALM}/protocol/openid-connect/token`, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({ grant_type: 'authorization_code', client_id: clientId, client_secret: clientSecret, code, redirect_uri: CALLBACK, ...(verifier ? { code_verifier: verifier } : {}), ...extra }) });
  return { status: r.status, corpo: await r.json().catch(() => ({})) };
}
export async function renovar({ clientId, clientSecret, refresh, escopo }) {
  const r = await fetch(`${IDP}/realms/${REALM}/protocol/openid-connect/token`, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({ grant_type: 'refresh_token', client_id: clientId, client_secret: clientSecret, refresh_token: refresh, ...(escopo ? { scope: escopo } : {}) }) });
  return { status: r.status, corpo: await r.json().catch(() => ({})) };
}
export const claims = jwt => JSON.parse(Buffer.from(jwt.split('.')[1], 'base64url'));

// --- Administração ---
export function criarAdmin({ usuario, senha }) {
  let token, ate = 0;
  const bearer = async () => {
    if (Date.now() < ate) return token;
    const r = await fetch(`${IDP}/realms/master/protocol/openid-connect/token`, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({ grant_type: 'password', client_id: 'admin-cli', username: usuario, password: senha }) });
    if (!r.ok) throw new Error('admin sem acesso');
    token = (await r.json()).access_token; ate = Date.now() + 20000; return token;
  };
  const chamar = async (metodo, caminho, corpo) => {
    const r = await fetch(`${IDP}/admin${caminho}`, { method: metodo, headers: { authorization: `Bearer ${await bearer()}`, ...(corpo ? { 'content-type': 'application/json' } : {}) }, body: corpo ? JSON.stringify(corpo) : undefined });
    if (!r.ok) throw new Error(`admin ${metodo} ${caminho.replace(/\/[0-9a-f-]{36}/g, '/:id')} -> ${r.status}`);
    const t = await r.text();
    return { location: r.headers.get('location'), corpo: t ? JSON.parse(t) : null };
  };
  return { chamar, r: p => `/realms/${REALM}${p}` };
}
