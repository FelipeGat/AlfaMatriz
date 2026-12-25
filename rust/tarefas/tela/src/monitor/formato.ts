/** Como o Monitor escreve os números. O AlfaMonitor manda tudo cru: bytes, segundos, porcentagem com duas casas. */
import { data, hora as horaEMinuto } from '../texto';
import type { Num, RefDoCliente } from './tipos';

const casas = [0, 1, 2].map((n) => new Intl.NumberFormat('pt-BR', { minimumFractionDigits: n, maximumFractionDigits: n }));
const temNumero = (v: Num): v is number => typeof v === 'number' && Number.isFinite(v);

export const pct = (v: Num, n = 1) => (temNumero(v) ? `${casas[n]!.format(v)}%` : '—');
/** 99,93% no ar não é o mesmo que 99,9%. */
export const noAr = (v: Num) => pct(v, 2);
export const inteiro = (v: Num) => (temNumero(v) ? casas[0]!.format(v) : '—');
export const ms = (v: Num) => (temNumero(v) ? `${inteiro(v)} ms` : '—');
export const carga = (l: number[] | null | undefined) => l?.map((v) => casas[2]!.format(v)).join(' · ') || '—';

/** Base 1024, como o painel da Hostinger mostra. */
export function bytes(v: Num): string {
    if (!temNumero(v)) return '—';
    const unidades = ['B', 'KB', 'MB', 'GB', 'TB'];
    let i = 0;
    for (; v >= 1024 && i < 4; i++) v /= 1024;
    return `${casas[i >= 3 ? 1 : 0]!.format(v)} ${unidades[i]}`;
}
export const de = (usado: Num, total: Num) => `${bytes(usado)} de ${bytes(total)}`;

/** "4 min", "3 h 23 min", "2 d 5 h". */
export function duracao(v: Num): string {
    if (!temNumero(v)) return '—';
    const s = Math.trunc(v);
    if (s < 60) return `${s} s`;
    const min = Math.floor(s / 60);
    if (min < 60) return `${min} min`;
    const h = Math.floor(min / 60);
    if (h < 24) return `${h} h${min % 60 ? ` ${min % 60} min` : ''}`;
    return `${Math.floor(h / 24)} d${h % 24 ? ` ${h % 24} h` : ''}`;
}

/** A hora do AlfaMonitor como instante. Ilegível é como se não viesse. */
export function instante(iso: string | null | undefined): number | null {
    const t = iso && /^\d{4}-/.test(iso) ? Date.parse(iso) : NaN;
    return Number.isNaN(t) ? null : Math.floor(t / 1000);
}
const segundos = new Intl.DateTimeFormat('pt-BR', { timeZone: 'America/Sao_Paulo', hour: '2-digit', minute: '2-digit', second: '2-digit' });
export const horaComSegundos = (em: number) => segundos.format(em * 1000);
/** "24/12 14:32" */
export const diaEHora = (em: number | null) => (em === null ? '—' : `${data(em).slice(0, 5)} ${horaEMinuto(em)}`);
export const quando = (iso: string | null | undefined) => diaEHora(instante(iso));

const TEMPOS: [string, string][] = [['ano', 'anos'], ['mês', 'meses'], ['semana', 'semanas'], ['dia', 'dias'], ['hora', 'horas'], ['minuto', 'minutos'], ['segundo', 'segundos']];
/** "2 meses", "3 dias", "26 segundos": só a maior parte, pelo calendário. */
export function intervalo(a: number, b: number): string {
    // Os dois na hora de São Paulo, que não muda no verão desde 2019.
    const [x, y] = [Math.min(a, b), Math.max(a, b)].map((t) => new Date((t - 10_800) * 1000)) as [Date, Date];
    let meses = (y.getUTCFullYear() - x.getUTCFullYear()) * 12 + y.getUTCMonth() - x.getUTCMonth();
    const andar = (n: number) => { const d = new Date(x); d.setUTCMonth(d.getUTCMonth() + n); return d.getTime(); };
    if (andar(meses) > y.getTime()) meses--;
    const s = Math.floor((y.getTime() - andar(Math.max(meses, 0))) / 1000);
    const partes = [Math.floor(meses / 12), meses % 12, Math.floor(s / 604_800), Math.floor(s / 86_400), Math.floor(s / 3600), Math.floor(s / 60), s];
    const i = partes.findIndex((n) => n > 0);
    return i < 0 ? '0 segundos' : `${partes[i]} ${TEMPOS[i]![partes[i] === 1 ? 0 : 1]}`;
}
export const faz = (em: number, agora: number) => (em > agora ? `em ${intervalo(em, agora)}` : `há ${intervalo(em, agora)}`);

export type Tom = 'crit' | 'warn' | 'good' | null;
export function tom(sev: string | null | undefined): Tom {
    if (/^(crit|critical|down|offline)$/.test(sev ?? '')) return 'crit';
    if (/^(warn|warning|lento|parcial)$/.test(sev ?? '')) return 'warn';
    return /^(ok|up|online)$/.test(sev ?? '') ? 'good' : null;
}
export function gravidade(sev: string | null | undefined): string {
    const t = tom(sev);
    return t === 'crit' ? 'Crítico' : t === 'warn' ? 'Atenção' : sev === 'ok' ? 'Ok' : sev === 'info' ? 'Info' : sev ?? '—';
}

/** O endereço do cliente é a fonte e o número dele nela; o id do monitor pode mudar numa atualização. */
export function idDoCliente(r: RefDoCliente | null | undefined): string | null {
    const a = r?.acesso?.[0];
    return a?.fonte && a.cliente_id != null ? `${a.fonte}:${a.cliente_id}` : r?.cliente ?? r?.id ?? null;
}
