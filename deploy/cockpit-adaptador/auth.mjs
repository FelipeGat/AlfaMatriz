import { createPublicKey, verify } from 'node:crypto';
import { readFileSync, writeFileSync, renameSync, existsSync } from 'node:fs';

/** Motivos sem dado sensível: só o que o desafio HTTP/MCP pode mostrar ao cliente. */
export class TokenRecusado extends Error {
  constructor(motivo) { super('Token recusado'); this.name = 'TokenRecusado'; this.motivo = motivo; }
}

const ALGORITMOS = Object.freeze({ RS256: 'RSA-SHA256' });
const b64 = s => Buffer.from(s, 'base64url');
const chave = (iss, sub) => `${iss}\u0000${sub}`;

/**
 * Bloqueio local persistente do par (issuer, sub). Lê o arquivo a cada consulta:
 * sem cache local, para valer após reinício e entre instâncias que compartilhem o arquivo.
 * Arquivo ilegível bloqueia (falha fechada).
 */
export function criarBloqueios(caminho) {
  const ler = () => {
    if (!existsSync(caminho)) return new Set();
    try { return new Set(JSON.parse(readFileSync(caminho, 'utf8'))); } catch { return null; }
  };
  return Object.freeze({
    bloqueado(iss, sub) {
      const lista = ler();
      return lista === null || lista.has(chave(iss, sub));
    },
    bloquear(iss, sub) {
      const lista = ler() ?? new Set();
      lista.add(chave(iss, sub));
      const tmp = `${caminho}.tmp`;
      writeFileSync(tmp, JSON.stringify([...lista]), { mode: 0o600 });
      renameSync(tmp, caminho);
    },
  });
}

/**
 * Valida o JWT localmente: algoritmo fixo, assinatura (JWKS por kid), issuer do IdP,
 * audiência = resource do adaptador, exp/nbf e par (issuer, sub) autorizado.
 * `config.identidades` vazio ou ausente recusa tudo.
 * `obterJwk(kid)` devolve a JWK ou null; falha dele recusa (nunca aceita sem verificar).
 */
export async function verificarJwt(token, config, { obterJwk, agora = () => Date.now() / 1000 }) {
  if (!config?.issuer || !config?.resource || !Array.isArray(config.identidades) || config.identidades.length === 0) {
    throw new TokenRecusado('configuracao_ausente');
  }
  const partes = typeof token === 'string' ? token.split('.') : [];
  if (partes.length !== 3) throw new TokenRecusado('invalid_token');
  let cab, cor;
  try { cab = JSON.parse(b64(partes[0])); cor = JSON.parse(b64(partes[1])); } catch { throw new TokenRecusado('invalid_token'); }
  const algoritmo = ALGORITMOS[cab?.alg];
  if (!algoritmo || typeof cab.kid !== 'string') throw new TokenRecusado('invalid_token');

  let jwk;
  try { jwk = await obterJwk(cab.kid); } catch { throw new TokenRecusado('idp_indisponivel'); }
  if (!jwk) throw new TokenRecusado('invalid_token');
  let assinaturaOk = false;
  try {
    assinaturaOk = verify(algoritmo, Buffer.from(`${partes[0]}.${partes[1]}`),
      createPublicKey({ key: jwk, format: 'jwk' }), b64(partes[2]));
  } catch { assinaturaOk = false; }
  if (!assinaturaOk) throw new TokenRecusado('invalid_token');

  const t = agora();
  if (cor.iss !== config.issuer) throw new TokenRecusado('invalid_token');
  const aud = Array.isArray(cor.aud) ? cor.aud : [cor.aud];
  if (!aud.includes(config.resource)) throw new TokenRecusado('invalid_token');
  if (typeof cor.exp !== 'number' || cor.exp <= t) throw new TokenRecusado('invalid_token');
  if (cor.nbf !== undefined && (typeof cor.nbf !== 'number' || cor.nbf > t)) throw new TokenRecusado('invalid_token');
  if (typeof cor.sub !== 'string' || !config.identidades.some(i => i.issuer === cor.iss && i.sub === cor.sub)) {
    throw new TokenRecusado('identidade_nao_autorizada');
  }
  const escopos = typeof cor.scope === 'string' ? cor.scope.split(' ').filter(Boolean) : [];
  return Object.freeze({ issuer: cor.iss, sub: cor.sub, escopos, token });
}

/**
 * Revalida a cada invocação: bloqueio local e introspecção do IdP, sem cache positivo.
 * `active !== true`, erro ou divergência de sub/iss recusam.
 */
export function criarVerificadorDeSessao({ bloqueios, introspectar }) {
  return async autorizacao => {
    if (bloqueios.bloqueado(autorizacao.issuer, autorizacao.sub)) return false;
    let r;
    try { r = await introspectar(autorizacao.token); } catch { return false; }
    return r?.active === true && r.sub === autorizacao.sub && (r.iss === undefined || r.iss === autorizacao.issuer);
  };
}
