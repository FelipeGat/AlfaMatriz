/** O changelog guarda as marcas do Telegram. Aqui elas viram estilo; todo o resto é texto, nunca HTML. */
export type Marca = 'b' | 'i' | 'u' | 's' | 'code';
export interface Trecho { texto: string; marcas: Marca[] }

const MARCAS: Record<string, Marca> = { b: 'b', strong: 'b', i: 'i', em: 'i', u: 'u', s: 's', code: 'code', pre: 'code' };
const SINAIS: Record<string, string> = { '&lt;': '<', '&gt;': '>', '&quot;': '"', '&amp;': '&' };
const limpar = (t: string) => t.replace(/&(?:lt|gt|quot|amp);/g, (s) => SINAIS[s]!);

export function trechos(parte: string): Trecho[] {
    const saida: Trecho[] = [];
    const abertas: Marca[] = [];
    let endereco: string | null = null;
    const por = (texto: string) => { if (texto) saida.push({ texto: limpar(texto), marcas: [...new Set(abertas)] }); };
    let fim = 0;
    for (const m of parte.matchAll(/<(\/?)(b|strong|i|em|u|s|code|pre)>|<a href="([^"]*)">|<\/a>/gi)) {
        por(parte.slice(fim, m.index));
        fim = m.index + m[0].length;
        if (m[2]) {
            const marca = MARCAS[m[2].toLowerCase()]!;
            if (!m[1]) abertas.push(marca);
            else if (abertas.includes(marca)) abertas.splice(abertas.lastIndexOf(marca), 1);
        } else if (m[3] !== undefined) endereco = m[3];
        else {
            // Link vira texto com o endereço à vista: endereço de fora se clica sem ler.
            if (endereco) por(` (${endereco})`);
            endereco = null;
        }
    }
    por(parte.slice(fim));
    return saida;
}
