/** O que vem do AlfaMonitor. Tudo pode faltar: o que ele não mandou aparece como "—". */
export type Num = number | null | undefined;
type Txt = string | null | undefined;

export interface Retrato<T> { dados: (T & { gerado_em?: Txt }) | null; velho: boolean; erro: string | null }
export interface Total { liberados?: Num; negados?: Num }
export interface Totais { hoje?: Total | null; d7?: Total | null; d30?: Total | null }
export interface Traco { inicio?: Txt; estado?: Txt }
export interface Historico { pontos?: Traco[] | null }
/** Quem é o cliente: a fonte e o número dele nela; o `id` do monitor pode mudar. */
export interface RefDoCliente { id?: Txt; cliente?: Txt; nome?: Txt; acesso?: { fonte?: Txt; cliente_id?: Num }[] | null }

export interface Servidor {
    nome?: Txt; slug?: Txt; online?: boolean; sev?: Txt; agente?: boolean;
    cpu_pct?: Num; cpu_stat?: { media_24h_pct?: Num; pico_1h_pct?: Num } | null;
    mem_pct?: Num; mem_usada_bytes?: Num; mem_total_bytes?: Num;
    disco_pct?: Num; disco_usado_bytes?: Num; disco_total_bytes?: Num;
    load?: number[] | null; steal_pct?: Num;
    vps?: { hostname?: Txt; estado?: Txt; estado_tipo?: Txt; banda_pct?: Num; banda_usada_bytes?: Num; banda_cota_bytes?: Num } | null;
    discos?: { ponto?: Txt; pct?: Num; usado_bytes?: Num; total_bytes?: Num }[];
    serie_1h?: { pontos?: Amostra[] } | null;
    processos?: { comando?: Txt; usuario?: Txt; pid?: Num; cpu_pct?: Num; mem_pct?: Num }[];
}
export interface Amostra { t?: Txt; cpu?: Num; mem?: Num }

export interface VisaoGeral {
    topo?: Record<'servidores_online' | 'servidores_total' | 'monitores_no_ar' | 'monitores_total' | 'dispositivos_online' | 'dispositivos_total' | 'acessos_hoje' | 'atencao_crit' | 'atencao_warn', number | undefined>;
    atencao?: { sev?: Txt; tipo?: Txt; nome?: Txt; detalhe?: Txt; desde?: Txt; ref?: (RefDoCliente & { servidor?: Txt }) | null }[];
    servidores?: Servidor[];
    disponibilidade?: { nome?: Txt; tipo?: Txt; alvo?: Txt; estado?: Txt; resp_ms?: Num; media_24h_ms?: Num; pct_no_ar_24h?: Num; pct_no_ar_30d?: Num; barra?: Historico | null }[];
    acesso?: { fonte?: Txt; online?: Num; total?: Num; coleta?: Txt; ultima_coleta?: Txt; hoje?: Total | null }[];
}
export interface Assinatura { nome?: Txt; plano?: Txt; dias?: Num; vence_em?: Txt; renovacao_automatica?: boolean }
export interface Hostinger { configurada?: boolean; erro_integracao?: Txt; erro_vencimentos?: Txt; assinaturas?: Assinatura[]; dominios?: Assinatura[] }

export interface Aparelho { id?: Num; nome?: Txt; modelo?: Txt; ip?: Txt; estado?: Txt; ultimo_ping?: Txt; ping_ms?: Num; pct_no_ar_24h?: Num; sino?: boolean; barra?: Historico | null }
export interface ClienteNaFonte { cliente_id?: Num; nome?: Txt; online?: Num; total?: Num; acessos_hoje?: Num; negados_hoje?: Num; horario?: Txt; fechado_agora?: boolean; aparelhos?: Aparelho[] }
export interface NoAcesso { fontes?: { fonte?: Txt; online?: Num; total?: Num; coleta?: Txt; ultima_coleta?: Txt; totais?: Totais; clientes?: ClienteNaFonte[] }[] }

export interface ClienteNaLista extends RefDoCliente { fontes?: string[]; horario?: Txt; sev?: Txt; dispositivos_online?: Num; dispositivos_total?: Num; acessos_hoje?: Num; negados_hoje?: Num; servidores?: Num; monitores?: Num }
export interface Cliente {
    nome?: Txt; horario?: Txt; dispositivos_online?: Num; dispositivos_total?: Num; acessos?: Totais;
    pct_no_ar_24h?: Num; pct_no_ar_7d?: Num; quedas_24h?: Num; quedas_7d?: Num; quedas_descontadas_7d?: Num;
    serie_30d?: ({ dia: string } & Total)[];
    aparelhos?: { id?: Num; nome?: Txt; fonte?: Txt; estado?: Txt; pct_no_ar_24h?: Num; pct_no_ar_7d?: Num; quedas_7d?: Num }[];
    quedas_lista_7d?: { aparelho?: Txt; inicio?: Txt; fim?: Txt; duracao_s?: Num }[];
    servidores?: { nome?: Txt; slug?: Txt; online?: boolean; sev?: Txt }[];
    monitores?: { nome?: Txt; estado?: Txt }[];
}
export interface Incidente { id?: Num; aberto?: boolean; sev?: Txt; tipo?: Txt; origem?: Txt; nome?: Txt; inicio?: Txt; fim?: Txt; duracao_s?: Num; recorrencia_7d?: Num; cliente?: RefDoCliente | null }

export interface Medida { media_pct?: Num; pico_pct?: Num; pico_em?: Txt }
export interface Relatorio {
    resumo?: Record<'saude_geral' | 'disponibilidade_media_pct' | 'fora_do_ar_s' | 'incidentes' | 'monitores_total' | 'resposta_media_ms' | 'servidores_saudaveis' | 'servidores_total' | 'servidores_atencao' | 'servidores_criticos', number | undefined>;
    servidores?: { nome?: Txt; slug?: Txt; online?: boolean; saude?: Num; amostras?: Num; cpu?: Medida | null; mem?: Medida | null; disco?: Medida | null; steal?: Medida | null }[];
    disponibilidade?: { nome?: Txt; alvo?: Txt; pct_no_ar?: Num; slo_pct?: Num; orcamento_usado_pct?: Num; quedas?: Num; fora_do_ar_s?: Num; mttr_s?: Num; media_ms?: Num }[];
    dispositivos?: { fonte?: Txt; online?: Num; total?: Num; offline_agora?: { aparelho?: Txt; cliente?: Txt }[] }[];
    incidentes?: { monitor?: Txt; http?: Num; inicio?: Txt; fim?: Txt; duracao_s?: Num }[];
    recomendacoes?: { severidade?: Txt; categoria?: Txt; titulo?: Txt; escopo?: Txt; confianca?: Txt; detalhe?: Txt; evidencias?: string[]; acao?: Txt }[];
}

/** O que o AlfaMonitor empurrou e o AlfaMatriz guardou. */
export interface OQue { nome: string; kind: string; entity: string; link: string | null }
export interface Aberto { id: number; o_que: OQue; cliente: string | null; gravidade: string; detalhe: string | null; caiu_em: number | null; avisado_em: number | null }
export interface EventoRecebido { id: number; o_que: OQue; em: number | null; voltou: boolean; lembrete: boolean; fora_de_ordem: boolean; caiu_em: number | null; gravidade: string; detalhe: string | null }
export interface Alertas {
    ligado: boolean; ultimo_recebido: number | null; fora: number; criticos: number; quedas_7d: number; voltas_24h: number;
    abertos: Aberto[]; eventos: EventoRecebido[]; total: number; pagina: number; paginas: number;
}
