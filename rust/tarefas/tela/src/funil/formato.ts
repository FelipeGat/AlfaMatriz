const inteiro = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL', maximumFractionDigits: 0 });
const comCentavos = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' });
/** Os centavos só aparecem quando existem. */
export const reais = (centavos: number) => (centavos % 100 ? comCentavos : inteiro).format(centavos / 100);

/** "1.234,56", "R$ 1234" e "1234.5" viram centavos. Vazio é `null`; o que não é dinheiro é `undefined`. */
export function emCentavos(texto: string): number | null | undefined {
    let t = texto.replace(/r\$|\s/gi, '');
    if (!t) return null;
    if (t.includes(',') || /^\d{1,3}(\.\d{3})+$/.test(t)) t = t.replaceAll('.', '').replace(',', '.');
    return /^\d+(\.\d{1,2})?$/.test(t) ? Math.round(Number(t) * 100) : undefined;
}

const preencher = (molde: string, numeros: string) => { let i = 0; return molde.replace(/0/g, () => numeros[i++]!); };
/** Só arruma o que tem o tamanho certo: o resto fica como a pessoa escreveu. */
export function comoDocumento(texto: string): string {
    const n = texto.replace(/\D/g, '');
    if (/[a-z]/i.test(texto)) return texto.trim();
    return n.length === 11 ? preencher('000.000.000-00', n) : n.length === 14 ? preencher('00.000.000/0000-00', n) : texto.trim();
}
export function comoTelefone(texto: string): string {
    const n = texto.replace(/\D/g, '');
    if (/[a-z+]/i.test(texto)) return texto.trim();
    return n.length === 11 ? preencher('(00) 00000-0000', n) : n.length === 10 ? preencher('(00) 0000-0000', n) : texto.trim();
}
/** O endereço da conversa no WhatsApp, quando o número é de celular. */
export function whatsapp(telefone: string): string | null {
    const n = telefone.replace(/\D/g, '');
    return /^\d{2}9\d{8}$/.test(n) ? `https://wa.me/55${n}` : /^55\d{2}9\d{8}$/.test(n) ? `https://wa.me/${n}` : null;
}
