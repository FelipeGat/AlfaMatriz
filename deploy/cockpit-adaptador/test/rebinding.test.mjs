import test from 'node:test';
import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import { criarTransporte } from '../transporte.mjs';

const destino = 'https://idp.example.org/certs';
function socketSintetico(verificar) {
  return (url, options, responder) => {
    const req = new EventEmitter();
    let encerrado = false;
    req.setTimeout = () => {};
    req.destroy = () => { encerrado = true; req.emit('error', new Error('marcador-sintetico-privado')); };
    req.end = () => queueMicrotask(() => {
      const socket = new EventEmitter();
      socket.authorized = true;
      socket.remoteAddress = '8.8.8.8';
      verificar(options, socket);
      req.emit('socket', socket);
      socket.emit('secureConnect');
      if (encerrado) return;
      const res = new EventEmitter();
      res.statusCode = 200;
      res.destroy = () => {};
      responder(res);
      res.emit('data', Buffer.from('{}'));
      res.emit('end');
    });
    return req;
  };
}

test('rebinding: conexão usa o IP validado; próxima resolução privada não abre socket', async () => {
  let resolucoes = 0;
  let sockets = 0;
  const transporte = criarTransporte({
    destinos: [destino],
    resolver: async () => [{ address: ++resolucoes === 1 ? '8.8.8.8' : '127.0.0.1', family: 4 }],
    solicitar: socketSintetico((options) => {
      sockets++;
      assert.equal(options.agent, false);
      assert.equal(options.servername, 'idp.example.org');
      assert.equal(options.rejectUnauthorized, true);
      options.lookup('idp.example.org', {}, (erro, ip, familia) => {
        assert.equal(erro, null);
        assert.equal(ip, '8.8.8.8');
        assert.equal(familia, 4);
      });
    }),
  });
  assert.deepEqual(await transporte(destino), {});
  await assert.rejects(transporte(destino));
  assert.equal(resolucoes, 2);
  assert.equal(sockets, 1);
});

test('TLS: certificado não autorizado e peer trocado recusam com erro sanitizado', async () => {
  for (const modo of ['certificado', 'peer']) {
    const transporte = criarTransporte({
      destinos: [destino],
      resolver: async () => [{ address: '8.8.8.8', family: 4 }],
      solicitar: socketSintetico((_options, socket) => {
        if (modo === 'certificado') socket.authorized = false;
        else socket.remoteAddress = '1.1.1.1';
      }),
    });
    await assert.rejects(transporte(destino), erro => {
      assert.equal(erro.message, 'Transporte de autenticação recusado');
      assert.equal(String(erro).includes('marcador-sintetico-privado'), false);
      return true;
    });
  }
});
