import https from 'node:https';
import { lookup } from 'node:dns/promises';
import { isIP, BlockList } from 'node:net';

const negados = new BlockList();
for (const [ip, bits] of [['0.0.0.0',8],['10.0.0.0',8],['100.64.0.0',10],['127.0.0.0',8],['169.254.0.0',16],['172.16.0.0',12],['192.0.0.0',24],['192.0.2.0',24],['192.168.0.0',16],['198.18.0.0',15],['198.51.100.0',24],['203.0.113.0',24],['224.0.0.0',3]]) negados.addSubnet(ip,bits,'ipv4');
export function global(ip) {
  if (isIP(ip) === 4) return !negados.check(ip,'ipv4');
  // Aceita apenas unicast global IPv6; exclui documentação, transição e mapeados.
  if (isIP(ip) !== 6 || !/^[23]/i.test(ip)) return false;
  const b = new BlockList();
  b.addSubnet('2001::',23,'ipv6'); b.addSubnet('2001:db8::',32,'ipv6'); b.addSubnet('2002::',16,'ipv6'); b.addSubnet('3fff::',20,'ipv6');
  return !b.check(ip,'ipv6');
}
export function criarTransporte({ destinos, introspeccaoLoopback, resolver = lookup, solicitar = https.request }) {
  const permitidos = new Set(destinos.map(s => validar(s).href));
  const privada = introspeccaoLoopback === undefined ? null : validar(introspeccaoLoopback);
  if (privada && (!permitidos.has(privada.href) || privada.search || !/^\/realms\/[^/]+\/protocol\/openid-connect\/token\/introspect$/.test(privada.pathname))) throw new Error('Exceção de introspecção inválida');
  function validar(s) {
    const u = new URL(s);
    if (u.protocol !== 'https:' || u.username || u.password || u.hash || u.port || isIP(u.hostname) || u.hostname.startsWith('[')) throw new Error('Destino de autenticação inválido');
    return u;
  }
  return async (destino, { method = 'GET', headers = {}, body } = {}) => {
    let timer;
    const controller = new AbortController();
    try {
      const u = validar(destino);
      if (!permitidos.has(u.href) || !['GET','POST'].includes(method)) throw new Error();
      return await Promise.race([
        new Promise((_, reject) => { timer = setTimeout(() => { controller.abort(); reject(new Error()); }, 5000); }),
        (async () => {
          const local = privada?.href === u.href;
          if (local && method !== 'POST') throw new Error();
          // Única exceção: endpoint fixo de introspecção no proxy da mesma VM.
          // Não usa DNS privado nem aceita endereço vindo do cliente MCP.
          const enderecos = local ? [{ address: '127.0.0.1', family: 4 }] : await resolver(u.hostname, { all: true, verbatim: true });
          if (!enderecos.length || (!local && enderecos.some(e => !global(e.address) || isIP(e.address) !== e.family))) throw new Error();
          if (controller.signal.aborted) throw new Error();
          const ip = enderecos[0];
          return await new Promise((resolve, reject) => {
            const req = solicitar(u, { method, headers, signal: controller.signal, agent: false, servername: u.hostname, rejectUnauthorized: true,
              // O ClientRequest precisa instalar seus tratadores antes de um connect sem rota.
              lookup: (_host, options, cb) => process.nextTick(cb, null, ...(options?.all ? [[ip]] : [ip.address, ip.family])),
            }, res => {
              if (res.statusCode !== 200) { res.destroy(); reject(new Error()); return; }
              let size = 0; const chunks = [];
              res.on('data', c => { size += c.length; if (size > 262144) { res.destroy(); reject(new Error()); } else chunks.push(c); });
              res.on('error', reject);
              res.on('end', () => { try { resolve(JSON.parse(Buffer.concat(chunks).toString('utf8'))); } catch { reject(new Error()); } });
            });
            req.on('socket', socket => socket.on('secureConnect', () => {
              const peers = new BlockList(); peers.addAddress(ip.address, ip.family === 6 ? 'ipv6' : 'ipv4');
              if (!socket.authorized || !peers.check(socket.remoteAddress, ip.family === 6 ? 'ipv6' : 'ipv4')) req.destroy(new Error());
            }));
            req.setTimeout(5000, () => req.destroy(new Error()));
            req.on('error', reject); req.end(body);
          });
        })(),
      ]);
    } catch { throw new Error('Transporte de autenticação recusado'); }
    finally { clearTimeout(timer); }
  };
}

export async function criarIdp({ issuer, clientId, clientSecret }, transporte) {
  const metadata = await transporte(`${issuer}/.well-known/openid-configuration`);
  if (metadata.issuer !== issuer || metadata.jwks_uri !== `${issuer}/protocol/openid-connect/certs` || metadata.introspection_endpoint !== `${issuer}/protocol/openid-connect/token/introspect`) throw new Error('Metadata do IdP inválido');
  let cache; let validade = 0; let ultima = 0; let pendente;
  return {
    async obterJwk(kid) {
      const now = Date.now();
      if (pendente) await pendente;
      if (!cache || now >= validade || (!cache.keys.some(k => k.kid === kid) && now - ultima >= 1000)) {
        if (now - ultima < 1000) return null;
        ultima = now;
        cache = null;
        pendente = (async () => {
          const novo = await transporte(metadata.jwks_uri);
          if (!Array.isArray(novo.keys)) throw new Error('JWKS inválido');
          cache = novo; validade = Date.now() + 300000;
        })();
        try { await pendente; } finally { pendente = undefined; }
      }
      if (!cache) return null;
      return cache.keys.find(k => k.kid === kid && k.kty === 'RSA' && (!k.alg || k.alg === 'RS256') && (!k.use || k.use === 'sig')) ?? null;
    },
    introspectar(token) {
      return transporte(metadata.introspection_endpoint, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ token, client_id: clientId, client_secret: clientSecret }).toString() });
    },
  };
}
