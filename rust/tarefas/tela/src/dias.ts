/** Datas da Agenda como texto "AAAA-MM-DD": sem hora e sem fuso, elas se comparam e se ordenam sozinhas. */

const emUtc = (dia: string) => new Date(`${dia}T00:00:00Z`);
const texto = (d: Date) => d.toISOString().slice(0, 10);

export const somarDias = (dia: string, n: number) => {
    const d = emUtc(dia);
    d.setUTCDate(d.getUTCDate() + n);
    return texto(d);
};
/** 31 de janeiro mais um mês é 28 de fevereiro, e não 3 de março. */
export const somarMeses = (dia: string, n: number) => {
    const d = emUtc(dia);
    const ultimo = new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + n + 1, 0));
    ultimo.setUTCDate(Math.min(d.getUTCDate(), ultimo.getUTCDate()));
    return texto(ultimo);
};
export const diaDaSemana = (dia: string) => emUtc(dia).getUTCDay();
/** A semana começa no domingo. */
export const comecoDaSemana = (dia: string) => somarDias(dia, -diaDaSemana(dia));
export const diasEntre = (de: string, ate: string) => Math.round((emUtc(ate).getTime() - emUtc(de).getTime()) / 86_400_000);
/** Os dias da faixa, com as duas pontas. */
export const dias = (de: string, ate: string) => Array.from({ length: Math.max(0, diasEntre(de, ate) + 1) }, (_, i) => somarDias(de, i));
export const ehDia = (v: string | null): v is string => !!v && /^\d{4}-\d{2}-\d{2}$/.test(v) && !Number.isNaN(emUtc(v).getTime());

const formato = (o: Intl.DateTimeFormatOptions) => {
    const f = new Intl.DateTimeFormat('pt-BR', { timeZone: 'UTC', ...o });
    return (dia: string) => f.format(emUtc(dia)).replace(/\./g, '');
};
export const semanaCurta = formato({ weekday: 'short' });
/** "quinta, 24 de dezembro" */
export const porExtenso = (dia: string) => `${formato({ weekday: 'long' })(dia).replace('-feira', '')}, ${formato({ day: 'numeric', month: 'long' })(dia)}`;
const mes = formato({ month: 'long' });
const mesCurto = formato({ month: 'short' });
export const maiuscula = (t: string) => t.charAt(0).toUpperCase() + t.slice(1);

export const mesEAno = (dia: string) => `${maiuscula(mes(dia))} de ${dia.slice(0, 4)}`;
/** "20 – 26 de dezembro" ou "27 de dez – 2 de jan" */
export function semanaFalada(de: string): string {
    const ate = somarDias(de, 6);
    const numero = (d: string) => Number(d.slice(8));
    return de.slice(0, 7) === ate.slice(0, 7)
        ? `${numero(de)} – ${numero(ate)} de ${mes(ate)}`
        : `${numero(de)} de ${mesCurto(de)} – ${numero(ate)} de ${mesCurto(ate)}`;
}

/** 45 vira "45 min"; 165 vira "2h45". */
export const duracao = (min: number) => (min < 60 ? `${min} min` : `${Math.floor(min / 60)}h${min % 60 ? String(min % 60).padStart(2, '0') : ''}`);

/** "09:30" vira 570. */
export const minutos = (hora: string) => Number(hora.slice(0, 2)) * 60 + Number(hora.slice(3, 5));
export const comoHora = (min: number) => `${String(Math.floor(min / 60) % 24).padStart(2, '0')}:${String(min % 60).padStart(2, '0')}`;
