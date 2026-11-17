import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { EventEmitter } from 'node:events';
import { global, criarTransporte, criarIdp } from '../transporte.mjs';
import { configurar } from '../iniciar.mjs';
const url = 'https://idp.example.org/certs';
test('CA9: IPv4 e IPv6 especiais, mapeados e documentação são recusados', () => {
  for (const ip of ['127.0.0.1','10.0.0.1','100.100.100.100','169.254.169.254','192.168.1.1','::1','fe80::1','fc00::1','::ffff:8.8.8.8','2001:db8::1','2002::1']) assert.equal(global(ip), false, ip);
  assert.equal(global('8.8.8.8'), true); assert.equal(global('2606:4700::1111'), true);
});
test('CA9: DNS misto recusa tudo antes da conexão; resolução repetida a cada chamada', async () => {
  let conexoes = 0; let vezes = 0;
  const t = criarTransporte({ destinos: [url], resolver: async () => { vezes++; return [{address:'8.8.8.8',family:4},{address:'::1',family:6}]; }, solicitar: () => { conexoes++; } });
  await assert.rejects(t(url)); await assert.rejects(t(url));
  assert.equal(conexoes,0); assert.equal(vezes,2);
});
test('CA9: destino literal, URL não aprovada e userinfo recusados', async () => {
  for (const s of ['https://127.0.0.1/certs','https://[::1]/certs','http://idp.example.org/certs','https://user@idp.example.org/certs']) assert.throws(() => criarTransporte({destinos:[s]}));
  const t = criarTransporte({destinos:[url]}); await assert.rejects(t('https://outro.example.org/certs'));
});
function simular({status = 200, corpo = '{}', peer = '8.8.8.8', esperado = '8.8.8.8'} = {}) {
  return (u, opts, callback) => {
    const req = new EventEmitter(); let destruido = false;
    req.setTimeout = () => {}; req.destroy = () => { destruido = true; req.emit('error',new Error('segredo-sintetico')); };
    req.end = () => queueMicrotask(() => {
      const socket = new EventEmitter(); socket.authorized = true; socket.remoteAddress = peer;
      req.emit('socket',socket); socket.emit('secureConnect');
      if (destruido) return;
      opts.lookup(u.hostname, {}, (err, address) => assert.equal(address,esperado));
      const res = new EventEmitter(); res.statusCode = status; res.destroy = () => {};
      callback(res); res.emit('data',Buffer.from(corpo)); res.emit('end');
    });
    return req;
  };
}
test('CA9: IP fixado, peer divergente, redirect, tamanho e JSON inválido', async () => {
  const resolver = async () => [{address:'8.8.8.8',family:4}];
  assert.deepEqual(await criarTransporte({destinos:[url],resolver,solicitar:simular()})(url),{});
  for (const op of [{peer:'10.0.0.1'},{status:302},{corpo:'x'.repeat(262145)},{corpo:'invalido'}]) {
    await assert.rejects(criarTransporte({destinos:[url],resolver,solicitar:simular(op)})(url), e => e.message === 'Transporte de autenticação recusado');
  }
});
test('IdP: metadata fixa, JWKS em cache e introspecção sem cache positivo', async () => {
  const issuer='https://idp.example.org/realms/cockpit'; const chamadas=[];
  const t=async (u,o) => { chamadas.push({u,o}); if(u.endsWith('configuration')) return {issuer,jwks_uri:`${issuer}/protocol/openid-connect/certs`,introspection_endpoint:`${issuer}/protocol/openid-connect/token/introspect`}; if(u.endsWith('certs')) return {keys:[{kid:'k',kty:'RSA',alg:'RS256'}]}; return {active:false}; };
  const idp=await criarIdp({issuer,clientId:'sintetico',clientSecret:'sintetico'},t);
  await idp.obterJwk('k'); await idp.obterJwk('k'); await idp.introspectar('token-sintetico'); await idp.introspectar('token-sintetico');
  assert.equal(chamadas.filter(c=>c.u.endsWith('certs')).length,1);
  assert.equal(chamadas.filter(c=>c.o?.method==='POST').length,2);
  await assert.rejects(criarIdp({issuer},async()=>({issuer:'outro'})));
});
test('entrada: configuração ausente ou inválida impede iniciar', () => {
  assert.throws(()=>configurar({}));
  assert.throws(()=>configurar({COCKPIT_ISSUER:'http://idp.example.org'}));
});
test('JWKS: falha e concorrência não multiplicam atualizações', async () => {
  const issuer='https://idp.example.org/realms/cockpit'; let vezes=0;
  const idp=await criarIdp({issuer},async u => {
    if(u.endsWith('configuration')) return {issuer,jwks_uri:`${issuer}/protocol/openid-connect/certs`,introspection_endpoint:`${issuer}/protocol/openid-connect/token/introspect`};
    vezes++; await new Promise(r=>setTimeout(r,10)); throw new Error('segredo');
  });
  const r=await Promise.allSettled([idp.obterJwk('k'),idp.obterJwk('k'),idp.obterJwk('k')]);
  assert.ok(r.every(i=>i.status==='rejected')); assert.equal(vezes,1);
  assert.equal(await idp.obterJwk('k'),null); assert.equal(vezes,1);
});

test('introspecção privada: apenas POST no endpoint exato usa loopback com TLS/SNI', async () => {
  const endpoint = 'https://idp.example.org/realms/cockpit/protocol/openid-connect/token/introspect';
  let dns = 0; let conexoes = 0;
  const solicitar = (u, op, cb) => {
    conexoes++;
    assert.equal(op.rejectUnauthorized, true);
    assert.equal(op.servername, 'idp.example.org');
    assert.equal(u.href, endpoint);
    return simular({peer:'127.0.0.1',esperado:'127.0.0.1'})(u,op,cb);
  };
  const t = criarTransporte({destinos:[url,endpoint], introspeccaoLoopback:endpoint,
    resolver:async()=>{ dns++; return [{address:'127.0.0.1',family:4}]; }, solicitar});
  assert.deepEqual(await t(endpoint,{method:'POST'}),{});
  assert.equal(dns,0);
  await assert.rejects(t(endpoint));
  await assert.rejects(t(endpoint+'?extra=1',{method:'POST'}));
  await assert.rejects(t(url));
  assert.equal(dns,1); assert.equal(conexoes,1);
});
test('introspecção privada: configuração incorreta e peer divergente recusados', async () => {
  const endpoint = 'https://idp.example.org/realms/cockpit/protocol/openid-connect/token/introspect';
  for (const invalido of [url,endpoint+'?x=1',endpoint+'/extra']) {
    assert.throws(()=>criarTransporte({destinos:[invalido],introspeccaoLoopback:invalido}));
  }
  assert.throws(()=>criarTransporte({destinos:[url],introspeccaoLoopback:endpoint}));
  await assert.rejects(criarTransporte({destinos:[endpoint],introspeccaoLoopback:endpoint,
    solicitar:simular()})(endpoint,{method:'POST'}));
  // Sem a opção, o mesmo endpoint continua recusando DNS privado.
  await assert.rejects(criarTransporte({destinos:[endpoint],resolver:async()=>[{address:'127.0.0.1',family:4}]})(endpoint,{method:'POST'}));
});

test('HTTPS real: IPs globais sem rota recusam sem uncaughtException', (t) => {
  // Sem unshare com namespace de usuário a prova não roda: fica PENDENTE (skip), nunca aprovada
  // por omissão nem reprovada por causa do host. Ver test/README.md.
  const previa = spawnSync('unshare', ['-r', '-n', 'true'], { encoding: 'utf8', timeout: 5000, env: { PATH: process.env.PATH ?? '' } });
  if (previa.error || previa.status !== 0) {
    const motivo = previa.error?.code === 'ENOENT' ? 'comando unshare ausente (pacote util-linux)'
      : `unshare -r -n recusado pelo host (${(previa.stderr || previa.error?.message || `saída ${previa.status}`).trim()})`;
    t.skip(`PENDENTE: regressão do IP sem rota não executada — ${motivo}; exige namespace de usuário sem privilégio`);
    return;
  }
  // Namespace sem interfaces/rotas: nenhuma conexão externa é possível.
  const modulo = new URL('../transporte.mjs', import.meta.url).href;
  const codigo = `
    import assert from 'node:assert/strict';
    const { criarTransporte } = await import(${JSON.stringify(modulo)});
    process.on('uncaughtException', () => process.exit(91));
    const url = 'https://idp.example.org/certs';
    for (const [address, family] of [['8.8.8.8', 4], ['2606:4700::1111', 6]]) {
      await assert.rejects(criarTransporte({
        destinos: [url], resolver: async () => [{ address, family }]
      })(url), { message: 'Transporte de autenticação recusado' });
    }
    console.log('duas recusas tratadas');
  `;
  const filho = spawnSync('unshare', ['-r', '-n', process.execPath, '--input-type=module', '-e', codigo],
    { encoding: 'utf8', timeout: 15000, env: {} });
  assert.ifError(filho.error);
  assert.equal(filho.status, 0, filho.stderr + filho.stdout);
  assert.equal(filho.signal, null);
  assert.match(filho.stdout, /duas recusas tratadas/);
});
