import type { Prioridade, Tipo } from './tipos';

export const PRIORIDADES: Record<Prioridade, { rotulo: string; cor: string | null }> = {
    critica: { rotulo: 'Crítica', cor: 'crit' },
    alta: { rotulo: 'Alta', cor: 'amber' },
    media: { rotulo: 'Média', cor: 'brand' },
    baixa: { rotulo: 'Baixa', cor: null },
    nao_definida: { rotulo: 'A definir', cor: 'triagem' },
};
export const TIPOS: Record<Tipo, string> = {
    desenvolvimento: 'Desenvolvimento',
    bug: 'Bug',
    operacional: 'Operacional',
};

/** "3h" quer dizer a mesma coisa em todas as telas: arredonda sempre para baixo. */
export function duracao(segundos: number): string {
    if (segundos < 60) return 'agora';
    if (segundos < 3600) return `${Math.floor(segundos / 60)}m`;
    if (segundos < 86400) return `${Math.floor(segundos / 3600)}h`;
    return `${Math.floor(segundos / 86400)}d`;
}
/** A mesma conta, por extenso: "3 dias". */
export function duracaoLonga(segundos: number): string {
    const curta = duracao(segundos);
    if (curta === '1d') return '1 dia';
    return curta.replace(/d$/, ' dias').replace(/^(\d+)h$/, '$1 h').replace(/^(\d+)m$/, '$1 min');
}

const naHoraDaqui = { timeZone: 'America/Sao_Paulo' } as const;
const dia = new Intl.DateTimeFormat('pt-BR', { ...naHoraDaqui, day: '2-digit', month: '2-digit', year: 'numeric' });
const horario = new Intl.DateTimeFormat('pt-BR', { ...naHoraDaqui, hour: '2-digit', minute: '2-digit' });
const iso = new Intl.DateTimeFormat('en-CA', naHoraDaqui);

export const data = (instante: number) => dia.format(instante * 1000);
export const hora = (instante: number) => horario.format(instante * 1000);
export const dataEHora = (instante: number) => `${data(instante)} ${hora(instante)}`;
/** O dia de hoje como AAAA-MM-DD, para comparar com prazo. */
export const diaIso = (instante: number) => iso.format(instante * 1000);
/** "2026-12-24" vira "24/12". */
export const diaEMes = (prazo: string) => `${prazo.slice(8, 10)}/${prazo.slice(5, 7)}`;
/** "2026-12-24" vira "24/12/2026". */
export const diaInteiro = (prazo: string) => `${diaEMes(prazo)}/${prazo.slice(0, 4)}`;
/** "Hoje", "Ontem" ou a data. */
export function diaFalado(instante: number, agora: number): string {
    const d = diaIso(instante);
    if (d === diaIso(agora)) return 'Hoje';
    return d === diaIso(agora - 86400) ? 'Ontem' : data(instante);
}

/** Primeiro e último nome: só o primeiro empata duas pessoas do time. */
export function nomeCurto(nome: string): string {
    const partes = nome.trim().split(/\s+/);
    return partes.length > 1 ? `${partes[0]} ${partes.at(-1)}` : nome;
}
export const primeiroNome = (nome: string) => nome.trim().split(/\s+/)[0]!;
export const iniciais = (nome: string) =>
    nome.split(' ').filter(Boolean).slice(0, 2).map((p) => p[0]!.toUpperCase()).join('');

/** Sem acento e sem maiúscula: "revisao" acha "Revisão". */
export const achatar = (texto: string) =>
    texto.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase();

export const plural = (n: number, um: string, varios: string) => `${n} ${n === 1 ? um : varios}`;

export function tamanho(bytes: number): string {
    const casa = (n: number) => String(Math.round(n * 10) / 10).replace('.', ',');
    if (bytes < 1024) return `${bytes} B`;
    return bytes < 1048576 ? `${casa(bytes / 1024)} KB` : `${casa(bytes / 1048576)} MB`;
}

/** Separa os endereços do resto do texto, para virarem link sem confiar no texto como HTML. */
export function comLinks(texto: string): { texto: string; url: string | null }[] {
    return texto.split(/(https?:\/\/[^\s<>"']+)/i).filter(Boolean).flatMap((parte) => {
        if (!/^https?:\/\//i.test(parte)) return [{ texto: parte, url: null }];
        // O ponto que fecha a frase não é do endereço.
        const url = parte.replace(/[.,;:!?)]+$/, '');
        const sobra = parte.slice(url.length);
        return [{ texto: url, url }, ...(sobra ? [{ texto: sobra, url: null }] : [])];
    });
}

// O erro que o vigia de logs cola na tarefa vem com a conexão do banco inteira emendada.
// Só muda como ele aparece: o texto gravado continua inteiro.
export function tituloLegivel(titulo: string): string {
    if (!titulo.includes('SQLSTATE[')) return titulo;
    return titulo.replace(/SQLSTATE\[\w+\](?: \[\d+\])?:? */g, '').replace(/ *\(Connection:.*$/s, '').trim() || titulo;
}
export function partesDoErro(texto: string): { antes: string; erro: string; comando: string | null; depois: string } | null {
    const m = /^(.*?)O que apareceu: «(.+?)(?:»\.?\s*(.*))?$/su.exec(texto);
    if (!m) return null;
    const sql = /^(.*?) *\(Connection:.*?SQL: (.*?)\)?$/su.exec(m[2]!);
    return { antes: m[1]!.trim(), erro: sql?.[1] ?? m[2]!, comando: sql?.[2] ?? null, depois: (m[3] ?? '').trim() };
}
