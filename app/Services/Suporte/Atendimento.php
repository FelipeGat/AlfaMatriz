<?php

namespace App\Services\Suporte;

use App\Models\Notificacao;
use App\Models\SuporteConversa;
use App\Models\SuporteGestorAbertura;
use App\Models\User;
use App\Services\AvisoNoTelegram;
use Illuminate\Support\Str;

/**
 * O atendimento que o Pedro abre (docs/specs/suporte-pedro-whatsapp): sempre NO Gestor,
 * gravado pela máquina, pela ponte. O quadro do Matriz não recebe pedido de cliente
 * (T-488, dono em 22/10/2026): o suporte é da Invest (N1), que fala com o cliente final e
 * abre chamado só no Gestor; a Alfa é N2/N3 dos sistemas dela, e o quadro é do ciclo de
 * desenvolvimento. Quando o Gestor não dá (cliente sem ligação lá, gravação desligada,
 * recusa, máquina parada), a conversa vai a um atendente com a nota do que lançar lá —
 * nunca uma tarefa, e o cliente nunca ouve um número T-N.
 */
class Atendimento
{
    public const CONTA = User::EMAIL_DO_PEDRO;

    /** Até quanto depois de um chamado a mensagem do cliente ainda é a mesma conversa falando dele. */
    public const CONVERSA_DE_AGORA_HORAS = 2;

    /**
     * As palavras que não dizem qual é o problema, já sem o plural: a conversa, o chamado, quem pede, o
     * lugar (o portão e o interfone da garagem são dois chamados) e o sintoma ("não abre" serve ao portão e
     * à cancela). Sem elas, sobra o que distingue um pedido do outro.
     */
    private const PALAVRAS_GERAIS = [
        'que', 'por', 'para', 'pra', 'com', 'sem', 'nao', 'sim', 'uma', 'ele', 'ela', 'dele', 'dela', 'seu', 'sua', 'nosso', 'nossa', 'meu', 'minha',
        'esse', 'essa', 'este', 'esta', 'isso', 'isto', 'aquele', 'aquela', 'pela', 'pelo', 'qual', 'como', 'quando', 'onde', 'mai', 'muito', 'muita',
        'tambem', 'ainda', 'apena', 'mesmo', 'mesma', 'outro', 'outra', 'todo', 'toda', 'tudo', 'dua', 'doi', 'tre', 'foi', 'tem', 'ter', 'tinha', 'ser',
        'sao', 'estao', 'estava', 'continua', 'continuam', 'segue', 'seguem', 'voltou', 'ficou', 'agora', 'hoje', 'ontem', 'amanha', 'dia', 'manha', 'tarde', 'noite',
        'cliente', 'contato', 'pessoa', 'solicitante', 'morador', 'moradora', 'sindico', 'sindica', 'zelador', 'porteiro', 'proprietaria', 'proprietario',
        'condominio', 'edificio', 'empresa', 'academia', 'colegio', 'escola', 'predio', 'apto', 'apartamento', 'bloco', 'sala',
        'pede', 'pediu', 'pedido', 'pedindo', 'solicita', 'solicitou', 'solicitacao', 'informa', 'informou', 'informacao', 'relata', 'relatou', 'relato',
        'diz', 'disse', 'reclama', 'reclamou', 'reclamacao', 'quer', 'queria', 'precisa', 'precisam', 'preciso', 'favor', 'gentileza', 'obrigado', 'obrigada',
        'verificar', 'verificacao', 'ajuda', 'ajudar', 'resolver', 'resolvido', 'problema', 'defeito', 'erro', 'falha', 'atendimento', 'chamado', 'visita',
        'tecnico', 'tecnica', 'equipe', 'suporte', 'manutencao', 'servico', 'orcamento', 'whatsapp', 'mensagem', 'foto', 'video', 'audio', 'aberto', 'novo', 'nova',
        'entrada', 'saida', 'garagem', 'recepcao', 'portaria', 'frente', 'fundo', 'lateral', 'social',
        'acesso', 'controle', 'abre', 'abrir', 'abrindo', 'fecha', 'fechar', 'fechando', 'funciona', 'funcionar', 'funcionando', 'liga', 'ligar', 'ligou',
        'desliga', 'desligou', 'parou', 'parado', 'parada', 'travou', 'travado', 'travada', 'quebrou', 'quebrado', 'quebrada', 'libera', 'liberar', 'liberam',
    ];

    public function __construct(private AvisoNoTelegram $telegram) {}

    /**
     * Sem chamado no Gestor (T-488): a conversa vai a um atendente, com o motivo e a nota do
     * que lançar lá. A nota vem primeiro porque o motivo da fila cabe em 250 caracteres.
     *
     * @return array{atendente: ?User, texto: string} o que o cliente ouve
     */
    public function paraAtendente(SuporteConversa $c, string $porque, string $resumo, ?int $assuntoId = null): array
    {
        return app(Transferencia::class)->transferir($c, null, $this->notaDoGestor($c, $resumo, $assuntoId).' ('.$porque.')');
    }

    /** O que lançar no Gestor: o cliente de lá (ou o do Matriz, para procurar), o assunto sugerido e o pedido. */
    public function notaDoGestor(SuporteConversa $c, string $resumo, ?int $assuntoId = null, ?int $gestorId = null): string
    {
        $d = app(DiretorioGestor::class);
        $gestorId ??= $c->gestor_cliente_id ? (int) $c->gestor_cliente_id : null;
        $g = $gestorId ? $d->cliente($gestorId) : null;
        $assunto = $g && $assuntoId ? collect($d->assuntosPara($g))->firstWhere('id', $assuntoId) : null;
        $cliente = match (true) {
            $g !== null => 'cliente nº '.$g['id'].' ('.(trim((string) ($g['fantasia'] ?? '')) ?: $g['nome']).')',
            $gestorId !== null => 'cliente nº '.$gestorId,
            $c->cliente !== null => ($c->cliente->nome_fantasia ?: $c->cliente->nome).' (cadastro do Matriz sem ligação no Gestor: procure pelo nome)',
            default => 'cliente sem cadastro, '.$c->telefoneLegivel(),
        };
        // Quem pediu é a pessoa que se identificou (T-478), e não o nome do perfil do WhatsApp.
        $quem = filled($c->solicitante_nome) ? 'Solicitante: '.$c->solicitante().'. ' : '';

        return 'LANÇAR NO GESTOR: '.$cliente.($assunto ? ', assunto '.$assunto['id'].' '.$assunto['nome'] : '').'. '.$quem.(trim($resumo) ?: 'Cliente pediu atendimento pelo WhatsApp.');
    }

    /**
     * Antes de abrir, conferir (Felipe, 21/10/2026: "sempre conferir se não tem chamado em
     * aberto, se não tem chamado anterior com o mesmo assunto para, em vez de abrir um novo,
     * reabrir — garantia"). O assunto do Gestor é uma categoria: só ele juntava pedidos que não têm
     * nada a ver (05/11/2026: o pedido de duas tags foi parar no chamado do portão), por isso
     * vale também o problema (mesmoProblema):
     *   - o nº que a conversa citou, se é deste cliente: aberto → vincular; concluído → reabrir;
     *   - aberto do mesmo assunto e do mesmo problema → vincular;
     *   - o chamado da conversa de agora, do mesmo assunto, ou ainda fora do retrato → vincular:
     *     "Marta, apartamento 101" continua o pedido, sem nenhuma palavra em comum com ele;
     *   - mesmo assunto e mesmo problema, concluído dentro da garantia → reabrir (o mais recente);
     *   - senão, novo.
     * O Gestor confere de novo na hora de gravar (o retrato pode ter 10 min).
     *
     * @return array{modo: string, numero: ?string}
     */
    public function modoNoGestor(int $clienteId, ?int $assuntoId, ?string $numeroCitado = null, string $pedido = '', ?string $chamadoDeAgora = null): array
    {
        $doCliente = collect(app(DiretorioGestor::class)->retrato()['atendimentos'] ?? [])->filter(fn ($a) => (int) ($a['cliente_id'] ?? 0) === $clienteId)
            ->reject(fn ($a) => ($a['status'] ?? '') === 'cancelado')->sortByDesc(fn ($a) => (string) ($a['criado_em'] ?? ''));
        $aberto = fn ($a) => ($a['status'] ?? '') !== 'concluido';
        if ($numeroCitado && ($a = $doCliente->first(fn ($x) => (string) ($x['numero'] ?? '') === $numeroCitado))) {
            return ['modo' => $aberto($a) ? 'vincular' : 'reabrir', 'numero' => $numeroCitado];
        }
        if (! $assuntoId) {
            return ['modo' => 'novo', 'numero' => null];
        }
        $mesmo = $doCliente->filter(fn ($a) => (int) ($a['assunto_id'] ?? 0) === $assuntoId);
        if ($a = $mesmo->first(fn ($x) => $aberto($x) && $this->mesmoProblema($pedido, $x))) {
            return ['modo' => 'vincular', 'numero' => (string) $a['numero']];
        }
        if ($chamadoDeAgora) {
            $dele = fn ($x) => (string) ($x['numero'] ?? '') === $chamadoDeAgora;
            // Fora do retrato, ele acabou de nascer (o retrato é de até 10 min atrás): sem isto, viraria um segundo chamado.
            if ($mesmo->contains(fn ($x) => $dele($x) && $aberto($x)) || ! $doCliente->contains($dele)) {
                return ['modo' => 'vincular', 'numero' => $chamadoDeAgora];
            }
        }
        $limite = now()->subDays(max(0, (int) config('services.suporte_pedro.garantia_dias', 90)))->toDateTimeString();
        if ($a = $mesmo->first(fn ($x) => ! $aberto($x) && (string) ($x['criado_em'] ?? '') >= $limite && $this->mesmoProblema($pedido, $x))) {
            return ['modo' => 'reabrir', 'numero' => (string) $a['numero']];
        }

        return ['modo' => 'novo', 'numero' => null];
    }

    /**
     * O pedido fala do que o chamado fala? Uma palavra que identifica o problema em comum basta. O
     * erro para cá é um chamado a mais, que o responsável vê e junta; para lá, um pedido escondido
     * no chamado de outra coisa, que ninguém vê. Sem o "Assunto:" do começo, que é a categoria, nem a
     * assinatura do fim, que traz o nome de quem pediu.
     */
    private function mesmoProblema(string $pedido, array $atendimento): bool
    {
        $descricao = (string) preg_replace(['/^\s*Assunto:[^\n]*/u', '/\(\s*(?:Aberto|Registrado) pelo Pedro.*$/su'], '', (string) ($atendimento['descricao'] ?? ''));

        return array_intersect(self::palavrasDoProblema($pedido), self::palavrasDoProblema($descricao)) !== [];
    }

    /** @return list<string> sem o plural, para "tags" e "tag", "portões" e "portão" serem a mesma */
    private static function palavrasDoProblema(string $texto): array
    {
        $palavras = array_map(fn ($p) => rtrim((string) preg_replace('/(?:oes|aes)$/', 'ao', (string) $p), 's'), array_keys(DiretorioGestor::palavrasDe($texto)));

        return array_values(array_diff(array_filter($palavras, fn ($p) => mb_strlen($p) >= 3 && ! ctype_digit($p)), self::PALAVRAS_GERAIS));
    }

    /** O chamado que esta conversa abriu ou alimentou há pouco, do cliente de agora. */
    private function chamadoDeAgora(SuporteConversa $c): ?string
    {
        $numero = SuporteGestorAbertura::where('conversa_id', $c->id)->where('gestor_cliente_id', $c->gestor_cliente_id)->whereNull('pedido_por')->where('situacao', 'feito')
            ->where('updated_at', '>=', now()->subHours(self::CONVERSA_DE_AGORA_HORAS))->orderByDesc('id')->value('numero');

        return $numero !== null ? (string) $numero : null;
    }

    /**
     * O funcionário do Gestor que responde pelo chamado novo. Fora da equipe do retrato (desligado, ou
     * com mais de um usuário), o chamado nasce sem responsável: a máquina recusaria funcionário
     * inativo, e perder o chamado do cliente é pior que ele nascer sem dono.
     */
    private function responsavelDoChamado(): ?int
    {
        $email = mb_strtolower(trim((string) config('services.suporte_pedro.responsavel_chamados')));
        $dele = $email !== '' ? collect(app(DiretorioGestor::class)->retrato()['equipe'] ?? [])->first(fn ($p) => mb_strtolower(trim((string) ($p['usuario'] ?? ''))) === $email) : null;

        return $dele ? (int) $dele['id'] : null;
    }

    /**
     * A conversa tem um chamado que ainda não terminou? Quem agradece esperando o retorno não está
     * dizendo que resolveu (04 e 05/11/2026: "Obrigado! Ficamos no aguardo" recebeu o pedido de
     * nota, com as catracas paradas). Vale o chamado desta conversa, e não qualquer um do cliente: o
     * condomínio com um portão em aberto ainda pode tirar uma dúvida e avaliar.
     */
    public function chamadoEmAberto(SuporteConversa $c): bool
    {
        if (SuporteGestorAbertura::where('conversa_id', $c->id)->whereNull('pedido_por')->whereIn('situacao', ['pendente', 'reservado'])->exists()) {
            return true;
        }
        if (blank($c->gestor_atendimento)) {
            return false;
        }
        $a = app(DiretorioGestor::class)->atendimentoPorNumero((string) $c->gestor_atendimento);
        if ($a) {
            return ! in_array($a['status'] ?? '', ['concluido', 'cancelado'], true);
        }

        // Fora do retrato: acabou de nascer, ou foi concluído há mais de 120 dias.
        return $this->chamadoDeAgora($c) === (string) $c->gestor_atendimento;
    }

    /** O Pedro só encerra com uma pessoa da equipe na conversa ou com o chamado desta conversa já fechado. */
    public function podeEncerrarSemPessoa(SuporteConversa $c): bool
    {
        if ($c->humano_id || $c->mensagens()->whereIn('direcao', ['humano_matriz', 'humano_app'])->exists()) {
            return true;
        }

        return filled($c->gestor_atendimento) && ! $this->chamadoEmAberto($c);
    }

    /**
     * Cliente do Gestor (Felipe, 21/10/2026: "sempre ir para o Gestor"): o atendimento é
     * gravado NO Gestor pela máquina, pela ponte — novo, vinculado ou reaberto, conforme
     * modoNoGestor. Aqui só se anota o pedido (um por conversa em aberto).
     */
    public function pedirNoGestor(SuporteConversa $c, string $resumo, ?int $assuntoId = null, ?string $numeroCitado = null, ?string $prioridade = null): ?SuporteGestorAbertura
    {
        $aberta = SuporteGestorAbertura::where('conversa_id', $c->id)->whereIn('situacao', ['pendente', 'reservado'])->first();
        if ($aberta) {
            return $aberta;
        }
        $g = app(DiretorioGestor::class)->cliente((int) $c->gestor_cliente_id);
        $assuntos = $g ? app(DiretorioGestor::class)->assuntosPara($g) : [];
        // Só assunto que já existe no Gestor para a empresa do cliente; o escolhido fora da lista dá lugar ao que ele mais usa.
        $assunto = collect($assuntos)->firstWhere('id', $assuntoId) ?? ($assuntos[0] ?? null);
        if (! $g || ! $assunto) {
            return null;
        }
        // Quem pediu é a pessoa que se identificou (T-478), e não o nome do perfil do WhatsApp.
        $solicitante = $c->solicitante();
        // "Ipês" é a torre Ipês do Parque das Castanheiras (apelido-de-cliente): o técnico precisa saber aonde ir.
        $dito = $c->mensagens()->reorder()->where('direcao', 'entrada')->orderByDesc('id')->limit(6)->get()->map(fn ($m) => $m->transcricao ?: $m->texto)->implode(' ');
        $apelido = app(DiretorioGestor::class)->apelidoCitado((int) $c->gestor_cliente_id, $dito);
        if ($apelido && $apelido['complemento'] && ! Str::contains(Str::lower(Str::ascii($resumo)), Str::lower(Str::ascii($apelido['complemento'])))) {
            $resumo = rtrim($resumo)." (Local: {$apelido['complemento']}, o cliente chamou de \"{$apelido['apelido']}\".)";
        }
        $modo = $this->modoNoGestor((int) $c->gestor_cliente_id, (int) $assunto['id'], $numeroCitado, $resumo, $this->chamadoDeAgora($c));

        return SuporteGestorAbertura::create(['conversa_id' => $c->id, 'gestor_cliente_id' => $c->gestor_cliente_id, 'assunto_id' => $assunto['id'], 'empresa_id' => $g['empresa_id'] ?? null,
            'modo' => $modo['modo'], 'atendimento_numero' => $modo['numero'], 'prioridade' => $prioridade ?? 'media',
            // Só o que nasce agora: o que já existia continua com quem está, e a máquina não mexe nele.
            'funcionario_id' => $modo['modo'] === 'novo' ? $this->responsavelDoChamado() : null,
            'descricao' => Str::limit(trim($resumo) ?: 'Cliente pediu atendimento pelo WhatsApp.', 1500)."\n\n(Aberto pelo Pedro, suporte no WhatsApp — {$solicitante}, {$c->telefoneLegivel()}.)",
            'solicitante' => Str::limit($solicitante, 120, ''), 'telefone' => $c->telefone]);
    }

    /** A máquina gravou (ou não) no Gestor: avisa o cliente e a equipe; se falhou, a conversa vai a um atendente (T-488). */
    public function concluirNoGestor(SuporteGestorAbertura $a, ?string $numero, ?string $erro, CanalWhatsApp $canal): void
    {
        $c = $a->conversa;
        if ($numero) {
            // Já tinha saído o aviso de "sem confirmação" (T-494): alguém pode ter lançado à mão nesse meio-tempo.
            $atrasado = str_starts_with((string) $a->erro, Pedro::SEM_RETORNO);
            $a->update(['situacao' => 'feito', 'numero' => mb_substr($numero, 0, 30), 'erro' => null]);
            if (! $a->pedido_por) {
                $c->update(['gestor_atendimento' => $a->numero]);
            }
            $g = app(DiretorioGestor::class)->cliente((int) $a->gestor_cliente_id);
            $nome = $g['fantasia'] ?? $g['nome'] ?? (($a->novo_pre['nome'] ?? null) ? $a->novo_pre['nome'].' (pré-cliente criado agora)' : 'cliente do Gestor');
            $dobro = $atrasado ? ' (gravado depois do aviso de demora: confira se não foi lançado em dobro)' : '';
            foreach ($this->responsaveis() as $u) {
                Notificacao::create(['destinatario_id' => $u->id, 'tipo' => 'direcionamento', 'nivel' => 'atencao', 'icone' => 'balao',
                    'titulo' => Notificacao::caber("Gestor nº {$a->numero}{$dobro}: {$nome} — ".Str::before($a->descricao, "\n\n")), 'meta' => 'Suporte WhatsApp', 'rota' => route('suporte.conversas', $c->id)]);
            }
            if ($this->telegram->configurado()) {
                $this->telegram->enviar('📞 <b>Gestor nº '.e($a->numero).'</b>'.e($dobro).': '.e($nome)."\n".e(Str::before($a->descricao, "\n\n"))."\n".e(route('suporte.conversas', $c->id)));
            }
            // A informação nova chegou ao chamado, e a equipe foi avisada acima; a frase é que não se repete
            // (03/11/2026: a mesma, cinco vezes em dois minutos, enquanto reclamava da demora).
            if (! $a->pedido_por && ! $atrasado && $a->modo === 'vincular' && $this->jaOuviuDoChamado($a)) {
                return;
            }
            // O número sempre volta para quem pediu (Felipe, 21/10/2026), dizendo o que foi feito.
            // Menos para quem não escreve do cadastro (31/10/2026): o chamado que já existia é
            // histórico do cliente, e dizer o número dele confirmaria o que o Pedro não pode
            // confirmar. A pessoa ouve que a informação chegou à equipe, e só.
            $texto = match (true) {
                $a->modo !== 'novo' && ! $a->pedido_por && app(Identificacao::class)->nivel($c) !== Identificacao::CADASTRO => 'Registrei as informações que você me passou.',
                $a->modo === 'vincular' => "Verifiquei que já existe um chamado aberto sobre esse assunto, o nº {$a->numero}, e acrescentei a ele as informações que você me passou.",
                $a->modo === 'reabrir' => "Esse problema já tinha um chamado, o nº {$a->numero}, e eu o reabri para que a equipe analise novamente.",
                default => "Abri o seu chamado, de nº {$a->numero}.",
            };
            // Quem é da casa recebe o texto de registro, seco de propósito; o cliente, o de uma pessoa da equipe (T-478).
            $texto = $a->pedido_por ? match ($a->modo) {
                'vincular' => "Registrei no atendimento nº {$a->numero}, que já estava aberto para isso.",
                'reabrir' => "Reabri o atendimento nº {$a->numero}, do mesmo assunto.",
                default => "O atendimento é o nº {$a->numero}.",
            }." Cliente: {$nome}, no Gestor.".$this->linhaDaAgenda($a) : $texto.' A equipe técnica retornará o contato por aqui.';
            if ($atrasado && $a->pedido_por) {
                $texto .= "\nA confirmação chegou depois do aviso de demora: se você já lançou à mão, cancele um dos dois no Gestor.";
            }
            try {
                $canal->enviar($c, $texto, 'pedro');
            } catch (\Illuminate\Validation\ValidationException) {
                // Fora da janela: a equipe já foi avisada.
            }

            return;
        }
        $a->update(['situacao' => 'falhou', 'erro' => mb_substr($erro ?: 'a ponte não devolveu o número', 0, 255)]);
        $pedido = Str::before($a->descricao, "\n\n");
        $nota = $this->notaDoGestor($c, $pedido, $a->assunto_id, $a->gestor_cliente_id ? (int) $a->gestor_cliente_id : null);
        // Quem é da casa pediu: a resposta é para ele mesmo lançar, e a conversa dele não vai à fila.
        $texto = $a->pedido_por
            ? "Não consegui gravar no Gestor ({$a->erro}). Lance à mão, por favor: ".Str::after($nota, 'LANÇAR NO GESTOR: ')
            : $this->paraAtendente($c, 'o Gestor não gravou: '.$a->erro, $pedido, $a->assunto_id)['texto'];
        try {
            $canal->enviar($c, $texto, 'pedro');
        } catch (\Illuminate\Validation\ValidationException) {
            // Fora da janela: a conversa já está na fila da equipe.
        }
    }

    /** Esta conversa já ouviu deste chamado há pouco? */
    private function jaOuviuDoChamado(SuporteGestorAbertura $a): bool
    {
        return SuporteGestorAbertura::where('conversa_id', $a->conversa_id)->whereKeyNot($a->id)->whereNull('pedido_por')->where('situacao', 'feito')->where('numero', $a->numero)
            ->where('updated_at', '>=', now()->subHours(self::CONVERSA_DE_AGORA_HORAS))->exists();
    }

    /**
     * A máquina reservou e o Gestor não confirmou (T-494): pode ter gravado, então nada de "lance à mão".
     * Quem é da casa ouve para conferir antes; o cliente vai a um atendente com a mesma ressalva na nota.
     */
    public function semRetornoDoGestor(SuporteGestorAbertura $a, CanalWhatsApp $canal): void
    {
        $c = $a->conversa;
        $desde = $a->reservado_em->setTimezone(config('app.timezone'))->format('H:i');
        $pedido = Str::before($a->descricao, "\n\n");
        $nota = Str::after($this->notaDoGestor($c, $pedido, $a->assunto_id, $a->gestor_cliente_id ? (int) $a->gestor_cliente_id : null), 'LANÇAR NO GESTOR: ');
        // A ressalva vem antes da nota: o motivo da fila corta em 250 caracteres.
        $texto = $a->pedido_por
            ? "O Gestor ainda não confirmou o atendimento que comecei a gravar às {$desde}. Ele pode já estar lá: procure no Gestor antes de lançar à mão ({$nota}). Quando o número chegar, eu aviso aqui."
            : app(Transferencia::class)->transferir($c, null, "CONFERIR NO GESTOR ANTES DE LANÇAR (gravação sem confirmação desde {$desde}; pode já existir): {$nota}")['texto'];
        try {
            $canal->enviar($c, $texto, 'pedro');
        } catch (\Illuminate\Validation\ValidationException) {
            // Fora da janela: a conversa já está na fila da equipe, com a ressalva.
        }
    }

    /**
     * Atendimento pedido por quem é da casa (acesso-interno.md, FR-A7): para um cliente
     * do Gestor, em modo novo, vincular ou reabrir, com responsável e data. Vai pela máquina
     * como o do cliente; com a gravação desligada, a resposta diz o que lançar no Gestor —
     * e nada vai ao quadro (T-488). A conversa da pessoa não fica presa a ela:
     * quem é da casa registra quantos precisar.
     *
     * @param  array{nome: string, perfil: string}  $acesso
     * @param  array  $cliente  o cliente do retrato do Gestor
     * @return string|null o que vai na resposta, ou null se nada foi registrado
     */
    public function registrarPorDentro(SuporteConversa $c, array $acesso, ?array $cliente, array $bloco): ?string
    {
        $d = app(DiretorioGestor::class);
        // Sem cliente da lista: só com pré-cliente NOVO pedido (nome e cidade), que nasce no Gestor junto do atendimento.
        $novoPre = $cliente ? null : ($bloco['novo_pre'] ?? null);
        if (! $cliente && ! $novoPre) {
            return null;
        }
        $nomeCliente = $cliente ? trim(($cliente['fantasia'] ?? '') ?: ($cliente['nome'] ?? 'cliente')) : $novoPre['nome'].' (pré-cliente novo)';
        $atendimento = $cliente && $bloco['atendimento'] ? $d->atendimentoPorNumero($bloco['atendimento']) : null;
        // Vincular ou reabrir só um atendimento DESTE cliente; fora disso, é um novo.
        $modo = in_array($bloco['modo'], ['vincular', 'reabrir'], true) && $atendimento && (int) $atendimento['cliente_id'] === (int) $cliente['id'] ? $bloco['modo'] : 'novo';
        $data = $bloco['data'] ? \Carbon\CarbonImmutable::parse($bloco['data']) : null;
        $tecnico = $bloco['tecnico_id'] ? collect($d->retrato()['equipe'] ?? [])->firstWhere('id', $bloco['tecnico_id']) : null;
        // Toda agenda precisa de técnico e de horário de início e de fim (Felipe, 22/10/2026): sem eles, não agenda —
        // e não registra, para o Pedro perguntar de novo em vez de abrir pela metade.
        $inicio = $bloco['hora_inicio'] ?? null;
        $fim = $bloco['hora_fim'] ?? null;
        if ($bloco['agendar']) {
            // Dia que já passou também vale, até 30 dias (23/10/2026: "lance na agenda de ontem" era recusado
            // como se faltasse a data); a visita entra agendada e o Gestor a finaliza às 23:55.
            $falta = array_filter([! $tecnico ? 'do técnico' : null, ! $data || $data->isBefore(today()->subDays(30)) ? 'da data (até 30 dias para trás)' : null,
                ! $inicio ? 'do horário de início' : null, ! $fim || ($inicio && $fim <= $inicio) ? 'do horário de término' : null]);
            if ($falta) {
                return 'Ainda não registrei: para agendar preciso '.implode(', ', $falta).'. Me diga e eu mando o resumo de novo.';
            }
        }
        $agendar = (bool) $bloco['agendar'];
        $empresas = app(AcessoInterno::class)->empresas();
        $empresaId = isset($empresas[$bloco['empresa_id']]) ? (int) $bloco['empresa_id'] : ($cliente['empresa_id'] ?? null);
        // O assunto tem de ser da empresa escolhida (cada uma tem os seus no Gestor).
        $assunto = collect($d->assuntosPara(['id' => (int) ($cliente['id'] ?? 0), 'empresa_id' => $empresaId]))->firstWhere('id', $bloco['assunto_id']);
        $detalhes = array_filter([
            $tecnico ? 'Técnico: '.$tecnico['nome'].'.' : ($bloco['responsavel'] ? 'Responsável: '.$bloco['responsavel'].'.' : null),
            $agendar ? 'Agendado para '.$data->format('d/m/Y')." das {$inicio} às {$fim}." : ($data ? 'Para: '.$data->format('d/m/Y').'.' : null),
        ]);
        $quem = "{$acesso['nome']} ({$c->telefoneLegivel()})";
        $resumo = trim((string) $bloco['resumo']) ?: 'Atendimento pedido pelo WhatsApp.';
        $titulo = $bloco['titulo'] ?? null;
        $texto = ($titulo ? $titulo."\n\n" : '').$resumo;

        if (config('services.suporte_pedro.gestor_gravar')) {
            // Novo sem assunto válido fica com o que a empresa mais usa (como no pedido do cliente).
            $assunto ??= $d->assuntosPara(['id' => (int) ($cliente['id'] ?? 0), 'empresa_id' => $empresaId])[0] ?? null;
            if ($modo === 'novo' && ! $assunto) {
                return null;
            }
            SuporteGestorAbertura::create(['conversa_id' => $c->id, 'gestor_cliente_id' => $cliente ? (int) $cliente['id'] : null, 'novo_pre' => $novoPre,
                'assunto_id' => $assunto['id'] ?? (int) ($atendimento['assunto_id'] ?? 0), 'empresa_id' => $empresaId, 'titulo' => $titulo,
                'funcionario_id' => $tecnico['id'] ?? null, 'agendar_data' => $agendar ? $data->toDateString() : null,
                'hora_inicio' => $agendar ? $inicio : null, 'hora_fim' => $agendar ? $fim : null,
                'modo' => $modo, 'atendimento_numero' => $modo === 'novo' ? null : (string) $atendimento['numero'], 'pedido_por' => Str::limit($acesso['nome'], 120, ''),
                'descricao' => Str::limit($texto.($detalhes ? "\n\n".implode(' ', $detalhes) : ''), 1500)."\n\n(Registrado pelo Pedro a pedido de {$quem}.)",
                'solicitante' => Str::limit($acesso['nome'], 120, ''), 'telefone' => $c->telefone]);

            return 'Enviei para o Gestor; o número do atendimento chega em seguida.';
        }
        if (! $cliente) {
            return null;
        }
        $acao = match ($modo) {
            'vincular' => 'vincular ao atendimento nº '.$atendimento['numero'].' (em aberto)',
            'reabrir' => 'reabrir o atendimento nº '.$atendimento['numero'],
            default => 'abrir atendimento novo',
        };

        return "Não registrei: a gravação no Gestor está desligada. Lance lá, por favor: {$acao} — cliente nº {$cliente['id']} ({$nomeCliente})"
            .($assunto ? ", assunto {$assunto['id']} {$assunto['nome']}" : '').'. '.$resumo.($detalhes ? ' '.implode(' ', $detalhes) : '');
    }

    /** A agenda do atendimento, para quem é da casa: agendado, recusado pela agenda ou sem agendamento. */
    private function linhaDaAgenda(SuporteGestorAbertura $a): string
    {
        $tecnico = $a->funcionario_id ? (string) (collect(app(DiretorioGestor::class)->retrato()['equipe'] ?? [])->firstWhere('id', $a->funcionario_id)['nome'] ?? '') : '';
        if (! $a->agendar_data) {
            return ($tecnico !== '' ? "\nTécnico responsável: {$tecnico}." : '').' Sem agendamento.';
        }
        $quando = $a->agendar_data->format('d/m/Y').', '.($a->hora_inicio ? "das {$a->hora_inicio} às {$a->hora_fim}" : (self::PERIODOS[$a->agendar_periodo] ?? $a->agendar_periodo));

        return $a->agendamento === 'agendado'
            ? "\nAgendado: {$tecnico}, {$quando}."
            : "\nNão consegui agendar ({$tecnico}, {$quando}): ".Str::after((string) $a->agendamento, 'não agendado: ').'. O atendimento ficou aberto sem agenda.';
    }

    /** Os períodos da agenda técnica do Gestor (AgendaTecnicaService::PERIODOS), como a pessoa diz. */
    public const PERIODOS = ['manha' => 'manhã (08h às 12h)', 'tarde' => 'tarde (13h às 18h)', 'dia_todo' => 'dia todo (08h às 18h)', 'noite' => 'noite (18h às 22h)'];

    /** @return \Illuminate\Support\Collection<int, User> */
    private function responsaveis()
    {
        return User::whereIn('email', (array) config('services.suporte_pedro.responsaveis'))->where('ativo', true)->get();
    }
}
