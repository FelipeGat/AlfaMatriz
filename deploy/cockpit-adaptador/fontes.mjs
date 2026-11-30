/** Fronteira interna: destinos são configuração do servidor, nunca argumentos MCP. */
const FONTES = Object.freeze({
  matriz: Object.freeze({ escopo: 'cockpit.matriz.ler', caminhos: ['/api/executivo/acompanhamentos'] }),
  gestor: Object.freeze({ escopo: 'cockpit.gestor.ler', caminhos: ['/api/executiva/v1/central/chamados', '/api/executiva/v1/central/atividade'] }),
});

export class AcessoRecusado extends Error {
  constructor() { super('Autorização necessária'); this.name = 'AcessoRecusado'; }
}

/**
 * Só recebe uma autorização já verificada pelo resource server.
 * Não exportar esta função diretamente como ferramenta MCP.
 * O callback de bloqueio deve consultar o armazenamento consistente antes de cada GET.
 */
export function criarFontes(configuracao, { requisitar = fetch, aindaAutorizado } = {}) {
  if (typeof aindaAutorizado !== 'function') throw new Error('Verificação de autorização obrigatória');
  const destinos = new Map();
  for (const [nome, regra] of Object.entries(FONTES)) {
    const config = configuracao[nome];
    if (!config) continue;
    const base = new URL(config.base);
    if (base.protocol !== 'https:' || base.username || base.password || base.search || base.hash || base.pathname !== '/') {
      throw new Error('Destino interno inválido');
    }
    if (typeof config.bearer !== 'string' || !config.bearer || /[\r\n]/.test(config.bearer)) {
      throw new Error('Credencial interna inválida');
    }
    destinos.set(nome, { origem: base.origin, bearer: config.bearer, regra });
  }

  return Object.freeze({
    async consultar(nome, caminho, autorizacao) {
      const regra = FONTES[nome];
      if (!regra || !regra.caminhos.includes(caminho)) throw new Error('Rota não permitida');
      // A ferramenta decide a recusa global antes de compor resultados parciais.
      const escopos = new Set(autorizacao?.escopos ?? []);
      if (!Object.values(FONTES).some(fonte => escopos.has(fonte.escopo))) throw new AcessoRecusado();
      if (!escopos.has(regra.escopo)) return { origem: nome, cobertura: 'sem_escopo', dados: null };
      let permitido = false;
      try { permitido = await aindaAutorizado(autorizacao); } catch { throw new AcessoRecusado(); }
      if (permitido !== true) throw new AcessoRecusado();
      const destino = destinos.get(nome);
      if (!destino) return { origem: nome, cobertura: 'nao_configurado', dados: null };
      try {
        const resposta = await requisitar(new URL(caminho, destino.origem), {
          method: 'GET', redirect: 'manual',
          headers: { Authorization: `Bearer ${destino.bearer}`, Accept: 'application/json' },
          signal: AbortSignal.timeout(5000),
        });
        if (resposta.status >= 300 && resposta.status < 400) {
          return { origem: nome, cobertura: 'redirecionamento_recusado', dados: null };
        }
        if (!resposta.ok) return { origem: nome, cobertura: 'indisponivel', dados: null };
        // Cobertura original fica no envelope; não interpretar ausência como zero.
        return { origem: nome, cobertura: 'consultada', dados: await resposta.json() };
      } catch {
        // Erros de transporte podem conter URL, headers ou token: nunca propagá-los.
        return { origem: nome, cobertura: 'indisponivel', dados: null };
      }
    },
  });
}
