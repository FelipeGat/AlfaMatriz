// Servidor DNS de laboratório (UDP real). Responde por tabela e conta consultas A por nome:
// é o que permite provar que o transporte resolve UMA vez por requisição e conecta ao IP validado.
import dgram from 'node:dgram';
import { isIP } from 'node:net';

function ipv6Bytes(ip) {
  const [a, b] = ip.split('::'); const esq = a ? a.split(':') : []; const dir = b ? b.split(':') : [];
  const grupos = [...esq, ...Array(8 - esq.length - dir.length).fill('0'), ...dir].map(g => parseInt(g, 16));
  return Buffer.from(grupos.flatMap(g => [g >> 8, g & 255]));
}
export function iniciarDns(tabela, porta = 53, host = '0.0.0.0') {
  const consultasA = new Map();
  const sock = dgram.createSocket('udp4');
  sock.on('message', (msg, rinfo) => {
    let i = 12; const rotulos = [];
    while (msg[i] !== 0) { rotulos.push(msg.toString('ascii', i + 1, i + 1 + msg[i])); i += msg[i] + 1; }
    const nome = rotulos.join('.').toLowerCase(); const tipo = msg.readUInt16BE(i + 1); const fimQ = i + 5;
    const pergunta = msg.subarray(12, fimQ);
    let respostas = null;
    if (tipo === 1) consultasA.set(nome, (consultasA.get(nome) ?? 0) + 1);
    const entrada = tabela[nome];
    if (entrada) {
      const lista = typeof entrada === 'function' ? entrada(consultasA.get(nome) ?? 0) : entrada;
      respostas = lista.filter(ip => (tipo === 1 && isIP(ip) === 4) || (tipo === 28 && isIP(ip) === 6));
    }
    const cab = Buffer.alloc(12); msg.copy(cab, 0, 0, 2);
    cab.writeUInt16BE(0x8180 | (respostas ? 0 : 3), 2); cab.writeUInt16BE(1, 4); cab.writeUInt16BE(respostas?.length ?? 0, 6);
    const rr = (respostas ?? []).map(ip => {
      const dados = isIP(ip) === 4 ? Buffer.from(ip.split('.').map(Number)) : ipv6Bytes(ip);
      const h = Buffer.alloc(12); h.writeUInt16BE(0xc00c, 0); h.writeUInt16BE(tipo, 2); h.writeUInt16BE(1, 4); h.writeUInt32BE(0, 6); h.writeUInt16BE(dados.length, 10);
      return Buffer.concat([h, dados]);
    });
    sock.send(Buffer.concat([cab, pergunta, ...rr]), rinfo.port, rinfo.address);
  });
  return new Promise(ok => sock.bind(porta, host, () => ok({ consultasA, fechar: () => sock.close() })));
}
