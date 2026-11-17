import { pathToFileURL } from 'node:url';
import { isAbsolute } from 'node:path';
import { criarTransporte, criarIdp } from './transporte.mjs';
import { criarBloqueios, criarVerificadorDeSessao } from './auth.mjs';
import { criarFontes } from './fontes.mjs';
import { criarServidor, escutar } from './servidor.mjs';

export function configurar(env) {
  const ler = nome => {
    const v = env[nome];
    if (typeof v !== 'string' || !v.trim() || /[\r\n\u0000]/.test(v)) throw new Error('Configuração inválida');
    return v;
  };
  const https = nome => {
    const u = new URL(ler(nome));
    if (u.protocol !== 'https:' || u.username || u.password || u.search || u.hash) throw new Error('Configuração inválida');
    return u.href;
  };
  const issuer = https('COCKPIT_ISSUER').replace(/\/$/, '');
  const resource = https('COCKPIT_RESOURCE');
  const caminho = ler('COCKPIT_BLOQUEIOS');
  if (!isAbsolute(caminho)) throw new Error('Configuração inválida');
  const porta = Number(ler('COCKPIT_PORTA'));
  if (!Number.isInteger(porta) || porta < 1024 || porta > 65535) throw new Error('Configuração inválida');
  if (env.COCKPIT_INTROSPECCAO_LOOPBACK !== undefined && !['0','1'].includes(env.COCKPIT_INTROSPECCAO_LOOPBACK)) throw new Error('Configuração inválida');
  const introspeccaoLoopback = env.COCKPIT_INTROSPECCAO_LOOPBACK === '1' ? `${issuer}/protocol/openid-connect/token/introspect` : undefined;
  const fontes = Object.fromEntries(['matriz','gestor'].map(n => [n, { base: https(`COCKPIT_${n.toUpperCase()}_URL`), bearer: ler(`COCKPIT_${n.toUpperCase()}_BEARER`) }]));
  return { issuer, resource, introspeccaoLoopback, identidades: [{ issuer, sub: ler('COCKPIT_SUB') }], caminho, porta, fontes,
    clientId: ler('COCKPIT_CLIENT_ID'), clientSecret: ler('COCKPIT_CLIENT_SECRET') };
}
export async function iniciar(env = process.env) {
  const c = configurar(env);
  const transporte = criarTransporte({ introspeccaoLoopback: c.introspeccaoLoopback, destinos: [`${c.issuer}/.well-known/openid-configuration`, `${c.issuer}/protocol/openid-connect/certs`, `${c.issuer}/protocol/openid-connect/token/introspect`] });
  const idp = await criarIdp(c, transporte);
  const bloqueios = criarBloqueios(c.caminho);
  const verificarSessao = criarVerificadorDeSessao({ bloqueios, introspectar: idp.introspectar });
  const fontes = criarFontes(c.fontes, { aindaAutorizado: verificarSessao });
  return escutar(criarServidor({ config: c, obterJwk: idp.obterJwk, verificarSessao, fontes,
    registrar: registro => process.stdout.write(`${JSON.stringify(registro)}\n`) }), c.porta);
}
if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  iniciar().catch(() => { process.stderr.write('Adaptador não iniciado: configuração ou IdP indisponível.\n'); process.exitCode = 1; });
}
