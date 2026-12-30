/** Tudo o que se pede ao servidor passa por aqui. Os endereços são relativos: a tela mora em qualquer pasta. */

export const ligacao = {
    token: '',
    casa: '',
    /** Chamada quando o token ficou velho. Devolve se deu para pegar outro da mesma pessoa. */
    renovar: async () => false,
};

/** O servidor disse não, com uma frase para a pessoa ler. */
export class Recusa extends Error {}

const nunca = new Promise<never>(() => {});

/**
 * Dentro do sistema (`/quadro/`) os links ficam no endereço por onde a pessoa entrou: ele atende
 * pela internet e pela rede interna, e o login de um não vale no outro.
 */
export const daCasa = (url: string) => (/^\/(agenda|caixa|cobranca-revendas|despesas|faturamento|funil|manutencao|monitor|produtos|projetos|receitas|revendas)?$/.test(location.pathname) ? url : url.replace(/^https?:\/\/[^/]+/, ''));

export function irParaOLogin(endereco?: string) {
    location.assign(daCasa(endereco || `${ligacao.casa}/login`));
}

/** Sair é do AlfaMatriz: o login é o dele. */
export function sair(por = '/sessao/encerrar') {
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = ligacao.casa + por;
    const campo = document.createElement('input');
    campo.name = '_token';
    campo.value = ligacao.token;
    form.append(campo);
    document.body.append(form);
    form.submit();
}

/**
 * O cookie do login vence no navegador `SESSION_LIFETIME` minutos depois da última resposta do
 * AlfaMatriz, e só ele o renova: as respostas daqui esticam a sessão no banco, não o cookie. Sem
 * isto, quem ficava só nas telas novas caía no login a cada duas horas, usando ou não (T-1012).
 */
export async function manterLogin() {
    // Aberta fora do sistema (os testes), a casa é outro endereço e o cookie de lá não é o daqui.
    if (ligacao.casa) return;
    // Falhou, a próxima tenta de novo. Login que já acabou aparece no próximo pedido da tela.
    await fetch('/sessao', { headers: { Accept: 'application/json' }, cache: 'no-store' }).catch(() => {});
}

type Metodo = 'GET' | 'POST' | 'PUT' | 'DELETE';

export async function pedir<T = Record<string, never>>(
    metodo: Metodo, caminho: string, corpo?: object, sinal?: AbortSignal, repetindo = false,
): Promise<T> {
    // Arquivo e formulário vão como são; o resto vai como JSON.
    const cru = corpo instanceof FormData || corpo instanceof Blob ? corpo : undefined;
    const cabecalhos: Record<string, string> = { Accept: 'application/json' };
    if (metodo !== 'GET') cabecalhos['X-CSRF-TOKEN'] = ligacao.token;
    if (corpo && !cru) cabecalhos['Content-Type'] = 'application/json';

    let r: Response;
    try {
        r = await fetch(caminho, {
            method: metodo,
            headers: cabecalhos,
            body: cru ?? (corpo && JSON.stringify(corpo)),
            signal: sinal,
        });
    } catch (e) {
        if (sinal?.aborted) throw e;
        throw new Recusa('Sem conexão com o servidor. Tente de novo.');
    }
    const dados = await r.json().catch((e) => {
        // Desistiu ou caiu no meio da resposta: metade de uma resposta não é resposta.
        if (sinal?.aborted) throw e;
        if (r.ok) throw new Recusa('A resposta do servidor chegou pela metade. Tente de novo.');
        return {};
    });
    if (r.ok) return dados;
    if (r.status === 401) {
        irParaOLogin(dados.entrar);
        return nunca;
    }
    // A pessoa entrou de novo em outra aba: o login é o mesmo, só o token é outro.
    if (r.status === 419 && !repetindo && await ligacao.renovar()) return pedir(metodo, caminho, corpo, sinal, true);
    if (r.status === 413) throw new Recusa('Os arquivos passam do tamanho que o servidor aceita.');
    throw new Recusa(dados.erro ?? 'O servidor não respondeu. Tente de novo.');
}

/** Dados e arquivos no mesmo envio. */
export function comArquivos(dados: object, arquivos: File[] = []): FormData {
    const f = new FormData();
    f.set('dados', JSON.stringify(dados));
    for (const a of arquivos) f.append('anexos', a, a.name);
    return f;
}
