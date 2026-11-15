import { createServer } from 'node:http';
import { TokenRecusado, verificarJwt } from './auth.mjs';
import { AcessoRecusado } from './fontes.mjs';

const ESC_MATRIZ = 'cockpit.matriz.ler';
const ESC_GESTOR = 'cockpit.gestor.ler';
const ESCOPOS = [ESC_MATRIZ, ESC_GESTOR];
const CH = '/api/executiva/v1/central/chamados';
const AT = '/api/executiva/v1/central/atividade';
const AC = '/api/executivo/acompanhamentos';

// Esquemas alternativos: um escopo por esquema (qualquer um basta); nunca `noauth`.
const SECURITY = ESCOPOS.map(e => ({ type: 'oauth2', scopes: [e] }));
const ferramenta = (name, description) => ({
  name, description,
  inputSchema: { type: 'object', properties: {}, additionalProperties: false },
  annotations: { readOnlyHint: true },
  securitySchemes: SECURITY,
  _meta: { securitySchemes: SECURITY },
});
export const FERRAMENTAS = [
  ferramenta('o_que_depende_de_mim', 'Decisões, perguntas e chamados que dependem do Felipe (somente leitura).'),
  ferramenta('destrava_equipe', 'Chamados e atividade recente que destravam a equipe (somente leitura).'),
  ferramenta('melhora_caixa', 'Ações que afetam o caixa; o financeiro do Gestor fica indisponível até o corte e o id da Alfa serem comprovados.'),
  ferramenta('estado_das_fontes', 'Quais fontes este acesso pode consultar, sem dados de negócio.'),
];

const COMPOSICAO = {
  o_que_depende_de_mim: [['matriz', AC], ['gestor', CH]],
  destrava_equipe: [['gestor', CH], ['gestor', AT], ['matriz', AC]],
  melhora_caixa: [['matriz', AC]],
  estado_das_fontes: [],
};

const json = (status, corpo, headers = {}) => ({ status, headers: { 'content-type': 'application/json', ...headers }, corpo: JSON.stringify(corpo) });
const rpc = (id, result) => json(200, { jsonrpc: '2.0', id, result });
const rpcErro = (id, code, message) => json(200, { jsonrpc: '2.0', id, error: { code, message } });

/**
 * Resource server MCP (Streamable HTTP, sem sessão). Toda a lógica fica em `tratar`,
 * que recebe e devolve dados puros; `escutar` só liga isso ao node:http.
 * `deps`: config, obterJwk, verificarSessao (bloqueio + introspecção), fontes, registrar, agora.
 */
export function criarServidor({ config, obterJwk, verificarSessao, fontes, registrar = () => {}, agora }) {
  const urlMetadata = new URL('/.well-known/oauth-protected-resource', config.resource).href;
  const desafio = (erro, extra = '') =>
    `Bearer resource_metadata="${urlMetadata}"${erro ? `, error="${erro}"` : ''}${extra}`;
  const log = (quem, motivo) => registrar({ quem, quando: new Date().toISOString(), motivo });

  async function tratar({ metodo, caminho, headers = {}, corpo }) {
    if (metodo === 'GET' && caminho === '/.well-known/oauth-protected-resource') {
      return json(200, {
        resource: config.resource,
        authorization_servers: [config.issuer],
        scopes_supported: ESCOPOS,
        bearer_methods_supported: ['header'],
      });
    }
    if (caminho !== '/mcp') return json(404, { erro: 'nao_encontrado' });
    if (metodo !== 'POST') return json(405, { erro: 'metodo_nao_permitido' }, { allow: 'POST' });

    const auth = /^Bearer (\S+)$/.exec(headers.authorization ?? '');
    if (!auth) { log('desconhecido', 'sem_token'); return json(401, { erro: 'nao_autenticado' }, { 'www-authenticate': desafio('') }); }
    let sessao;
    try {
      sessao = await verificarJwt(auth[1], config, { obterJwk, ...(agora ? { agora } : {}) });
    } catch (e) {
      const motivo = e instanceof TokenRecusado ? e.motivo : 'invalid_token';
      log('desconhecido', motivo);
      if (motivo === 'identidade_nao_autorizada') return json(403, { erro: 'acesso_negado' });
      return json(401, { erro: 'token_invalido' }, { 'www-authenticate': desafio('invalid_token') });
    }

    let msg;
    try { msg = JSON.parse(corpo); } catch { return rpcErro(null, -32700, 'JSON inválido'); }
    if (!msg || msg.jsonrpc !== '2.0' || typeof msg.method !== 'string') return rpcErro(msg?.id ?? null, -32600, 'Requisição inválida');
    if (msg.id === undefined) return { status: 202, headers: {}, corpo: '' };

    switch (msg.method) {
      case 'initialize':
        return rpc(msg.id, { protocolVersion: msg.params?.protocolVersion ?? '2025-06-18', capabilities: { tools: {} }, serverInfo: { name: 'cockpit-alfa', version: '0.1.0' } });
      case 'ping': return rpc(msg.id, {});
      case 'tools/list': return rpc(msg.id, { tools: FERRAMENTAS });
      case 'tools/call': return chamar(msg, sessao, desafio, log);
      default: return rpcErro(msg.id, -32601, 'Método não suportado');
    }
  }

  async function chamar(msg, sessao, desafio, log) {
    const nome = msg.params?.name;
    const composicao = COMPOSICAO[nome];
    if (!composicao) return rpcErro(msg.id, -32602, 'Ferramenta desconhecida');

    if (!sessao.escopos.some(e => ESCOPOS.includes(e))) {
      log(sessao.sub, 'insufficient_scope');
      return rpc(msg.id, {
        isError: true,
        content: [{ type: 'text', text: 'Autorização com escopo de leitura necessária.' }],
        _meta: { 'mcp/www_authenticate': [desafio('insufficient_scope', ', error_description="Escopo de leitura necessário"')] },
      });
    }
    // Revalidação por invocação: bloqueio local + introspecção, sem cache positivo.
    if (await verificarSessao(sessao) !== true) {
      log(sessao.sub, 'sessao_revogada');
      return json(401, { erro: 'token_invalido' }, { 'www-authenticate': desafio('invalid_token') });
    }

    const resultados = [];
    try {
      for (const [fonte, caminho] of composicao) resultados.push({ caminho, ...(await fontes.consultar(fonte, caminho, sessao)) });
    } catch (e) {
      if (!(e instanceof AcessoRecusado)) throw e;
      log(sessao.sub, 'sessao_revogada');
      return json(401, { erro: 'token_invalido' }, { 'www-authenticate': desafio('invalid_token') });
    }
    const cobertura = {
      matriz: sessao.escopos.includes(ESC_MATRIZ) ? 'autorizada' : 'sem_escopo',
      gestor: sessao.escopos.includes(ESC_GESTOR) ? 'autorizada' : 'sem_escopo',
      gestor_financeiro: 'indisponivel_corte_e_id_da_alfa_pendentes',
    };
    const saida = { ferramenta: nome, cobertura, fontes: resultados.map(({ origem, caminho, cobertura: c, dados }) => ({ origem, caminho, cobertura: c, dados })) };
    return rpc(msg.id, { content: [{ type: 'text', text: JSON.stringify(saida) }], structuredContent: saida });
  }

  return { tratar };
}

/** Liga `tratar` ao node:http. Corpo limitado a 64 KiB. */
export function escutar(servidor, porta, host = '127.0.0.1') {
  const http = createServer((req, res) => {
    const partes = [];
    let tamanho = 0;
    req.on('data', c => { tamanho += c.length; if (tamanho > 65536) req.destroy(); else partes.push(c); });
    req.on('end', async () => {
      let r;
      try {
        r = await servidor.tratar({ metodo: req.method, caminho: new URL(req.url, 'http://x').pathname, headers: req.headers, corpo: Buffer.concat(partes).toString('utf8') });
      } catch { r = json(500, { erro: 'falha_interna' }); }
      res.writeHead(r.status, r.headers);
      res.end(r.corpo);
    });
  });
  return new Promise(ok => http.listen(porta, host, () => ok(http)));
}
