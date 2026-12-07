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

/** Busca sem acento nem caixa: "joao" acha "João". */
const limpo = (t) => t.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase().trim();

export const chatDoCanto = () => ({
    aberto: false,
    total: 0,
    conversas: [],
    /** A aba "Não lidas" da lista. */
    soNaoLidas: false,
    atual: null, // { tarefa, mensagens, pessoas, presenca, pode_perguntar }
    atualId: null,
    texto: '',
    /** O que se digitou depois do "@" (null = não está citando ninguém). */
    citando: null,
    citandoIndice: 0,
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
    /** A conversa inventada que o tutorial mostra; com ela, nada vai ao servidor. */
    exemplo: null,
    vistas: null, // novas por conversa na batida anterior, para o som
    timer: null,

    init() {
        this.bater();
        this.agendar();
        document.addEventListener('visibilitychange', () => this.agendar());
    },

    get naoLidas() {
        return this.conversas.filter((c) => c.novas > 0);
    },

    /** A lista na tela: as encerradas vão para o fim. */
    get listadas() {
        return (this.soNaoLidas ? this.naoLidas : this.conversas).toSorted((a, b) => Boolean(a.encerrada) - Boolean(b.encerrada));
    },

    async marcarLidas() {
        await pedir('/chat/lidas', { method: 'POST' }).catch(() => {});
        this.bater();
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
            const d = this.exemplo ? null : await pedir('/chat/resumo');
            // O exemplo pode ter começado enquanto a resposta vinha.
            if (this.exemplo) return;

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
        this.citando = null;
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
        if (this.exemplo) {
            this.atual = this.exemplo;
            return;
        }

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
                        pergunta_para_id: this.citada()?.id ?? null,
                    }),
                });
            }
            this.texto = '';
            this.citando = null;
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

    pessoasFiltradas() {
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

    // --- citar com "@" = perguntar a alguém ---
    /** Quem está devendo resposta responde primeiro; e correção não vira pergunta. */
    podePerguntar() {
        return !! this.atual?.pode_perguntar && ! this.atual.tarefa.espera_voce && ! this.editando;
    },

    /**
     * A pessoa citada no texto: é dela que a tarefa espera resposta. Só uma, porque
     * a pergunta é de uma pessoa só. O nome mais longo ganha ("Ana Lima" antes de "Ana").
     */
    citada() {
        if (! this.podePerguntar()) {
            return null;
        }

        return [...this.atual.pessoas]
            .sort((a, b) => b.nome.length - a.nome.length)
            .find((p) => {
                const i = this.texto.indexOf('@' + p.nome);
                const antes = this.texto[i - 1] ?? ' ';
                const depois = this.texto[i + p.nome.length + 1] ?? ' ';

                return i >= 0 && /\s/.test(antes) && ! /[\p{L}\p{N}]/u.test(depois);
            }) ?? null;
    },

    lerCitacao() {
        const campo = this.$refs.campo;
        const achado = campo.value.slice(0, campo.selectionStart).match(/(?:^|\s)@([^@\n]{0,60})$/);
        this.citando = achado ? achado[1] : null;
        this.citandoIndice = 0;
    },

    citaveis() {
        if (this.citando === null || ! this.podePerguntar() || this.citada()) {
            return [];
        }

        return this.atual.pessoas.filter((p) => limpo(p.nome).includes(limpo(this.citando)));
    },

    citar(pessoa) {
        const campo = this.$refs.campo;
        const fim = campo.selectionStart;
        const inicio = fim - this.citando.length;
        const antes = this.texto.slice(0, inicio) + pessoa.nome + ' ';
        this.texto = antes + this.texto.slice(fim).trimStart();
        this.citando = null;
        // Na hora, e não no próximo tick: quem digita rápido já está na letra
        // seguinte, e ela cairia no lugar errado.
        campo.value = this.texto;
        campo.focus();
        campo.setSelectionRange(antes.length, antes.length);
    },

    /** Com a lista do "@" aberta, as teclas escolhem a pessoa; sem ela, Enter envia. */
    teclaNoCampo(evento) {
        if (evento.isComposing) {
            return;
        }

        const lista = this.citaveis();

        if (lista.length && ['ArrowDown', 'ArrowUp'].includes(evento.key)) {
            evento.preventDefault();
            const passo = evento.key === 'ArrowDown' ? 1 : -1;
            this.citandoIndice = (this.citandoIndice + passo + lista.length) % lista.length;
        } else if (lista.length && ['Enter', 'Tab'].includes(evento.key)) {
            evento.preventDefault();
            this.citar(lista[this.citandoIndice] ?? lista[0]);
        } else if (lista.length && evento.key === 'Escape') {
            evento.stopPropagation();
            this.citando = null;
        } else if (evento.key === 'Enter' && ! evento.shiftKey) {
            evento.preventDefault();
            this.enviar();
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

    presencaTexto() {
        const p = this.atual?.presenca ?? [];
        if (! p.length) return '';
        const on = p.filter((x) => x.online).length;
        if (on) return p.length === 1 ? 'online' : `${on} online`;
        const visto = p.map((x) => x.visto_em).filter(Boolean).sort().pop();
        return visto ? `visto ${this.dia(visto).toLowerCase()} às ${this.hora(visto)}` : '';
    },
});
