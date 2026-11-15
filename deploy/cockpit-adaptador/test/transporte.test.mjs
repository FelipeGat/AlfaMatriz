import test from 'node:test';
import assert from 'node:assert/strict';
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
function simular({status = 200, corpo = '{}', peer = '8.8.8.8'} = {}) {
  return (u, opts, callback) => {
    const req = new EventEmitter(); let destruido = false;
    req.setTimeout = () => {}; req.destroy = () => { destruido = true; req.emit('error',new Error('segredo-sintetico')); };
    req.end = () => queueMicrotask(() => {
      const socket = new EventEmitter(); socket.authorized = true; socket.remoteAddress = peer;
      req.emit('socket',socket); socket.emit('secureConnect');
      if (destruido) return;
      opts.lookup(u.hostname, {}, (err, address) => assert.equal(address,'8.8.8.8'));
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
