/**
 * O chat do canto da tela (T-715): uma conversa por tarefa, em qualquer tela.
 *
 * Mora DENTRO do `shell` (x-data aninhado), para reaproveitar o som do sino
 * (`sinoSom`, `bipe`) em vez de ter um segundo botão e uma segunda preferência.
 *
 * Uma batida só (`chat/resumo`) serve ao botão fechado e à lista aberta; com
 * a conversa aberta a batida acelera, e é ela que traz mensagem nova, tique e
 * presença. Sem canal ao vivo de propósito: o sino já funciona por consulta, e
 * um segundo mecanismo de tempo real é mais uma peça para cair em produção.
 */
const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

const pedir = async (url, opcoes = {}) => {
    const resposta = await fetch(url, {
        ...opcoes,
        headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf(), ...(opcoes.headers ?? {}) },
        credentials: 'same-origin',
    });
    const dados = await resposta.json().catch(() => ({}));

    if (! resposta.ok) {
        throw new Error(dados.erro || dados.message || 'Não foi possível concluir.');
    }

    return dados;
};

export const chatDoCanto = () => ({
    aberto: false,
    total: 0,
    conversas: [],
    atual: null, // { tarefa, mensagens, pessoas, presenca, pode_perguntar }
    atualId: null,
    texto: '',
    pedirA: '',
    /** A lista de "quem precisa responder" está aberta. */
    escolhendo: false,
    /** A tela "Pessoas na conversa" está aberta, por cima das mensagens. */
    adicionando: false,
    buscaPessoa: '',
    /** Id de quem está sendo adicionado agora (trava o segundo clique). */
    entrando: null,
    /** Nome de quem acabou de entrar, para a confirmação na tela. */
    adicionada: '',
    enviando: false,
    /** Id da mensagem própria que está sendo corrigida no campo (null = mensagem nova). */
    editando: null,
    erro: '',
    vistas: null, // novas por conversa na batida anterior, para o som
    timer: null,

    init() {
        this.bater();
        this.agendar();
        document.addEventListener('visibilitychange', () => this.agendar());
    },

    /** Mais rápido com a conversa aberta; quase parado com a aba escondida. */
    agendar() {
        clearTimeout(this.timer);
        const ms = document.hidden ? 60000 : (this.aberto ? 4000 : 15000);
        this.timer = setTimeout(async () => {
            await this.bater();
            this.agendar();
        }, ms);
    },

    async bater() {
        try {
            const d = await pedir('/chat/resumo');
            this.tocarSeNovo(d.conversas);
            this.total = d.total_novas;
            this.conversas = d.conversas;

            if (this.aberto && this.atualId) {
                await this.carregar(this.atualId, true);
            }
        } catch (e) {
            // Sem rede ou sessão vencida: tenta de novo na próxima batida.
        }
    },

    /**
     * Som: conversa NÃO aberta que ganhou mensagem de outra pessoa. A primeira
     * batida só aprende o que já existe (não é aviso). A lista só traz
     * conversas da pessoa, então vale para qualquer uma delas.
     */
    tocarSeNovo(lista) {
        if (this.vistas !== null) {
            const nova = lista.some((c) => {
                const antes = this.vistas[c.tarefa_id];
                return c.novas > 0 && c.tarefa_id !== this.atualId
                    && (antes === undefined || c.novas > antes);
            });

            if (nova && this.sinoSom) {
                this.bipe();
            }
        }

        this.vistas = {};
        lista.forEach((c) => { this.vistas[c.tarefa_id] = c.novas; });
    },

    alternar() {
        this.aberto = ! this.aberto;
        this.agendar();

        if (! this.aberto) {
            this.atualId = null;
            this.atual = null;
        }
    },

    /** Atalho de fora (ex.: "Abrir no chat" no detalhe da tarefa): evento `abrir-chat` com o id. */
    async abrirDe(id) {
        this.aberto = true;
        await this.abrir(Number(id));
    },

    async abrir(id) {
        this.atualId = id;
        this.erro = '';
        this.texto = '';
        this.pedirA = '';
        this.escolhendo = false;
        this.fecharPessoas();
        await this.carregar(id, false);
        this.agendar();
    },

    sairDaSala() {
        this.editando = null;
        this.atualId = null;
        this.atual = null;
        this.bater();
    },

    async carregar(id, silencioso) {
        try {
            const d = await pedir(`/chat/${id}`);

            if (this.atualId !== id) {
                return;
            }

            const mudou = ! this.atual || this.atual.mensagens.length !== d.mensagens.length;
            this.atual = d;

            if (mudou || ! silencioso) {
                this.$nextTick(() => this.rolarAoFim());
            }
        } catch (e) {
            if (! silencioso) {
                this.erro = e.message;
            }
        }
    },

    rolarAoFim() {
        const caixa = this.$refs.mensagens;
        if (caixa) {
            caixa.scrollTop = caixa.scrollHeight;
        }
    },

    async enviar() {
        const corpo = this.texto.trim();
        if (! corpo || this.enviando || ! this.atualId) {
            return;
        }

        this.enviando = true;
        this.erro = '';

        try {
            if (this.editando) {
                await pedir(`/chat/mensagens/${this.editando}`, {
                    method: 'PUT',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ corpo }),
                });
                this.editando = null;
            } else {
                await pedir(`/chat/${this.atualId}`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        corpo,
                        pergunta_para_id: this.pedirA ? Number(this.pedirA) : null,
                    }),
                });
            }
            this.texto = '';
            this.pedirA = '';
            await this.carregar(this.atualId, false);
            this.bater();
        } catch (e) {
            this.erro = e.message;
        } finally {
            this.enviando = false;
        }
    },

    podeAdicionar() {
        return !! this.atual && ! this.atual.tarefa.somente_leitura && this.atual.adicionaveis.length > 0;
    },

    abrirPessoas() {
        this.erro = '';
        this.adicionada = '';
        this.buscaPessoa = '';
        this.adicionando = true;
        this.$nextTick(() => this.$refs.buscaPessoa?.focus());
    },

    fecharPessoas() {
        this.adicionando = false;
        this.erro = '';
    },

    /** Busca sem acento nem caixa: "joao" acha "João". */
    pessoasFiltradas() {
        const limpo = (t) => t.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase().trim();
        const busca = limpo(this.buscaPessoa);

        return (this.atual?.adicionaveis ?? []).filter((p) => limpo(p.nome).includes(busca));
    },

    /**
     * Chama mais uma pessoa para a conversa; ela passa a ver tudo e a receber as
     * novas. A tela continua aberta: dá para ver que deu certo e chamar outra.
     */
    async adicionar(pessoa) {
        if (this.entrando !== null) {
            return;
        }

        this.erro = '';
        this.adicionada = '';
        this.entrando = pessoa.id;

        try {
            await pedir(`/chat/${this.atualId}/participantes`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ user_id: pessoa.id }),
            });
            await this.carregar(this.atualId, false);
            this.buscaPessoa = '';
            this.adicionada = pessoa.nome;
        } catch (e) {
            this.erro = e.message;
        } finally {
            this.entrando = null;
        }
    },

    /** Leva o texto da própria mensagem para o campo; o envio vira correção. */
    corrigir(m) {
        this.editando = m.id;
        this.texto = m.corpo;
        this.erro = '';
    },

    cancelarCorrecao() {
        this.editando = null;
        this.texto = '';
    },

    async apagar(m) {
        if (! window.confirm('Apagar esta mensagem?')) {
            return;
        }

        this.erro = '';

        try {
            await pedir(`/chat/mensagens/${m.id}`, { method: 'DELETE' });
            if (this.editando === m.id) {
                this.cancelarCorrecao();
            }
            await this.carregar(this.atualId, false);
            this.bater();
        } catch (e) {
            this.erro = e.message;
        }
    },

    // --- apresentação ---
    hora(iso) {
        return iso ? new Date(iso).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' }) : '';
    },

    dia(iso) {
        const d = new Date(iso);
        if (d.toDateString() === new Date().toDateString()) return 'Hoje';
        if (d.toDateString() === new Date(Date.now() - 86400000).toDateString()) return 'Ontem';
        return d.toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit', year: 'numeric' });
    },

    /** A mensagem abre um dia novo? (separador) */
    novoDia(i) {
        const m = this.atual.mensagens;
        return i === 0 || new Date(m[i].quando).toDateString() !== new Date(m[i - 1].quando).toDateString();
    },

    /** Mensagens seguidas da mesma pessoa juntam o nome. */
    mostraNome(i) {
        const m = this.atual.mensagens;
        return this.novoDia(i) || m[i].autor !== m[i - 1].autor;
    },

    iniciais(nome) {
        return nome.split(' ').filter(Boolean).slice(0, 2).map((p) => p[0].toUpperCase()).join('');
    },

    nomeDe(id) {
        return (this.atual?.pessoas ?? []).find((p) => String(p.id) === String(id))?.nome ?? '';
    },

    presencaTexto() {
        const p = this.atual?.presenca ?? [];
        if (! p.length) return '';
        const on = p.filter((x) => x.online).length;
        if (on) return p.length === 1 ? 'online' : `${on} online`;
        const visto = p.map((x) => x.visto_em).filter(Boolean).sort().pop();
        return visto ? `visto ${this.dia(visto).toLowerCase()} às ${this.hora(visto)}` : '';
    },
});
