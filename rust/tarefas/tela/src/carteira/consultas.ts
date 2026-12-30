/** As duas consultas públicas que poupam digitação no cadastro. Falhou, a pessoa escreve à mão. */
async function perguntar(url: string): Promise<Record<string, unknown> | null> {
    try {
        const r = await fetch(url, { signal: AbortSignal.timeout(8000), referrerPolicy: 'no-referrer', credentials: 'omit' });
        return r.ok ? await r.json() : null;
    } catch {
        return null;
    }
}
const texto = (v: unknown) => (typeof v === 'string' ? v.trim() : typeof v === 'number' ? String(v) : '');
/** Só o que veio preenchido: o vazio de lá não apaga o que há aqui. */
const cheios = <T extends object>(o: T) => Object.fromEntries(Object.entries(o).filter(([, v]) => v)) as Partial<T>;

export interface Endereco { logradouro: string; bairro: string; cidade: string; uf: string }
export async function peloCep(cep: string): Promise<Partial<Endereco> | null> {
    const n = cep.replace(/\D/g, '');
    if (n.length !== 8) return null;
    const d = await perguntar(`https://viacep.com.br/ws/${n}/json/`);
    return d && !d.erro ? cheios({ logradouro: texto(d.logradouro), bairro: texto(d.bairro), cidade: texto(d.localidade), uf: texto(d.uf) }) : null;
}

export interface Empresa extends Endereco { razao_social: string; fantasia: string; cep: string; numero: string; complemento: string; telefone: string; email: string }
export async function peloCnpj(cnpj: string): Promise<Partial<Empresa> | null> {
    const n = cnpj.replace(/\W/g, '').toUpperCase();
    if (n.length !== 14) return null;
    const d = await perguntar(`https://brasilapi.com.br/api/cnpj/v1/${encodeURIComponent(n)}`);
    return d && cheios({
        razao_social: texto(d.razao_social), fantasia: texto(d.nome_fantasia), cep: comoCep(texto(d.cep)), numero: texto(d.numero), complemento: texto(d.complemento),
        logradouro: [texto(d.descricao_tipo_de_logradouro), texto(d.logradouro)].filter(Boolean).join(' '), bairro: texto(d.bairro), cidade: texto(d.municipio), uf: texto(d.uf),
        telefone: texto(d.ddd_telefone_1), email: texto(d.email).toLowerCase(),
    });
}
export function comoCep(t: string): string {
    const n = t.replace(/\D/g, '');
    return n.length === 8 ? `${n.slice(0, 5)}-${n.slice(5)}` : t.trim();
}
