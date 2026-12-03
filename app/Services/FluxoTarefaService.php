<?php

namespace App\Services;

use App\Models\ChatParticipante;
use App\Models\Notificacao;
use App\Models\Tarefa;
use App\Models\TarefaComentario;
use App\Models\TarefaEvento;
use App\Models\TarefaRelatorioTeste;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * O motor do fluxo do quadro: só deixa a tarefa se mover entre etapas que o
 * fluxo DO TIPO DELA permite, cobra o que cada transição exige (responsável,
 * motivo, entrega para a revisão, relatório de teste aprovado) e fecha o evento de etapa aberto e abre
 * o próximo a cada mudança — é o tempo por etapa (US-038) sendo registrado.
 *
 * O princípio dos mapas abaixo: **restringir o avanço, liberar o recuo**.
 * Avançar pula trabalho, e é por isso que avançar se guarda. Recuar é admitir
 * o que já aconteceu, e admitir a realidade nunca precisa de permissão — um
 * quadro que recusa a volta não impede o erro, ensina a mentir para ele: o card
 * é arrastado por uma etapa que ninguém fez, só para chegar onde a realidade já
 * está. E como cada etapa é cronometrada, a mentira não fica na tela — ela
 * contamina o número.
 *
 * O mapa manda em quem EXECUTA. Quem faz triagem move livre (US-079): quem
 * organiza o quadro é quem o conserta quando ele e a realidade divergem, e a
 * correção não pode depender de arrastar o card por etapas que ninguém fez.
 * Só o mapa afrouxa — as exigências de chegada valem para todos.
 */
class FluxoTarefaService
{
    /**
     * Para onde cada etapa pode ir, por tipo de tarefa.
     *
     * A tarefa de DESENVOLVIMENTO passa pelo ciclo inteiro e só fecha com teste
     * aprovado. A OPERACIONAL — "entrar em contato com o fabricante", "renovar
     * o certificado" — não é desenvolvida nem testada: ela fecha direto de Em
     * andamento, porque exigir teste de um telefonema só ensinaria a marcar
     * como testado o que não foi.
     *
     * As duas compartilham o começo (a fila de triagem e o direcionamento), a
     * parada (Bloqueada) e o cancelamento. O que muda é o miolo.
     */
    public const FLUXOS = [
        'desenvolvimento' => [
            'aberta' => ['backlog', 'cancelada'],
            'backlog' => ['aberta', 'em_desenvolvimento', 'cancelada'],
            'em_desenvolvimento' => ['em_revisao', 'backlog', 'cancelada'],
            // Reprovar em qualquer portão devolve para Em andamento e carimba
            // de onde a tarefa voltou. Não há coluna intermediária: a antiga
            // Ajustes tinha uma saída só, com o mesmo dono, e por isso nunca
            // respondeu à pergunta que uma coluna existe para responder — quem
            // está segurando a tarefa.
            'em_revisao' => ['em_staging', 'em_desenvolvimento', 'cancelada'],
            // Em staging faz as duas coisas, como Em produção faz do outro
            // lado: o código sobe, é testado, e espera a tag ali mesmo. A fila
            // do admin já foi coluna própria e saiu — ela separava a subida do
            // teste só de um dos lados, e punha duas colunas com "produção" no
            // nome dizendo coisas opostas sobre estar no ar.
            'em_staging' => ['em_producao', 'em_desenvolvimento', 'cancelada'],
            // Concluída não vem daqui. Subir a tag não é entregar: entre o
            // deploy e a entrega existe alguém conferindo no ar, e enquanto esse
            // passo não tinha coluna a tarefa era dada por pronta no instante em
            // que o vigia aplicou — quem esperava a conferência não tinha onde
            // registrar a espera, e o quadro afirmava uma entrega que ninguém
            // tinha checado.
            //
            // Reprovar no ar tem DOIS destinos, e eles são fatos diferentes: o
            // defeito é do código (volta para a bancada) ou a subida é que deu
            // errado (volta para o staging, que é de onde a tag sai). Um destino
            // só obrigaria a mentir num dos dois casos.
            'em_producao' => ['concluida', 'em_staging', 'em_desenvolvimento', 'cancelada'],
            // Reabrir é reprovação de quem usou o que subiu: cobra motivo e
            // carimba o retorno, como os portões (`ehRetornoParaBancada`).
            'concluida' => ['em_desenvolvimento'],
            'cancelada' => ['aberta'],
        ],
        'operacional' => [
            'aberta' => ['backlog', 'cancelada'],
            'backlog' => ['aberta', 'em_desenvolvimento', 'cancelada'],
            'em_desenvolvimento' => ['concluida', 'backlog', 'cancelada'],
            // Etapas do ciclo de desenvolvimento: a tarefa operacional não
            // CHEGA nelas — nenhuma etapa dela oferece esse destino. Elas estão
            // aqui como saída de emergência para o caso de alguém trocar o tipo
            // de uma tarefa que já estava num portão: sem isso, o card ficaria
            // preso numa coluna sem nenhum caminho de volta.
            'em_revisao' => ['em_desenvolvimento', 'concluida', 'cancelada'],
            'em_staging' => ['em_desenvolvimento', 'concluida', 'cancelada'],
            'em_producao' => ['em_desenvolvimento', 'concluida', 'cancelada'],
            'concluida' => ['em_desenvolvimento'],
            'cancelada' => ['aberta'],
        ],
    ];

    /**
     * Os destinos que a tarefa oferece agora — o que o menu "Mover ▾" lista.
     *
     * Existe porque o fluxo deixou de ser um mapa só: quem pergunta "para onde
     * este card pode ir" precisa perguntar sobre O CARD, não sobre o status.
     *
     * @return list<string>
     */
    public static function transicoesDe(Tarefa $tarefa): array
    {
        // O Bug anda pelo mapa do desenvolvimento (`Tarefa::TIPOS_COM_PORTOES`):
        // corrigir é escrever código, e o código passa pelos mesmos portões.
        // Dito aqui, e não só pelo `??`, para que um terceiro tipo não caia no
        // mapa dos portões por acidente de fallback sem ninguém ter decidido.
        $fluxo = $tarefa->passaPelosPortoes()
            ? self::FLUXOS['desenvolvimento']
            : self::FLUXOS[$tarefa->tipo] ?? self::FLUXOS['desenvolvimento'];

        return $fluxo[$tarefa->status] ?? [];
    }

    /**
     * Os destinos do movimento LIVRE: o quadro inteiro, menos onde o card está.
     *
     * É o que quem faz triagem enxerga (US-079). O mapa educa quem executa;
     * quem organiza precisa exatamente do movimento que o mapa recusa —
     * devolver à coluna certa o card que a realidade já desmentiu. De quebra,
     * é a saída da tarefa parada numa etapa aposentada, que não está em mapa
     * nenhum e para todo mundo mais não tem destino algum.
     *
     * A operacional continua sem entrar nos portões, mesmo livre: eles
     * examinam código, e um telefonema numa coluna chamada "Em revisão · PR"
     * faria a coluna mentir. Livre é sobre a ordem das etapas, não sobre o
     * vocabulário do tipo.
     *
     * @return list<string>
     */
    public static function transicoesLivres(Tarefa $tarefa): array
    {
        $etapas = array_keys(Tarefa::STATUS);

        if ($tarefa->tipo === 'operacional') {
            $etapas = array_diff($etapas, Tarefa::PORTOES);
        }

        return array_values(array_diff($etapas, [$tarefa->status]));
    }

    /**
     * Move a tarefa para o novo status, recusando transições fora do fluxo e
     * cobrando o que cada uma exige, e registra a mudança de etapa.
     *
     * `$livre` troca o mapa do tipo pelo quadro inteiro (`transicoesLivres`) —
     * o movimento de quem faz triagem (US-079). Só o mapa afrouxa: as
     * exigências de chegada continuam, porque elas não guardam a ordem das
     * etapas — guardam a informação que cada chegada registra, e um
     * cancelamento sem motivo mente igual venha de quem vier.
     *
     * @param  array{motivo?: ?string, versao_producao?: ?string, interlocutor_id?: int|string|null, o_que_foi_feito?: ?string, como_testar?: ?string, pr_commits?: ?string}  $dados
     */
    public function mover(Tarefa $tarefa, string $novoStatus, array $dados = [], bool $livre = false): Tarefa
    {
        $statusAtual = $tarefa->status;

        // No motor, e não só na permissão de quem move: o portão do deploy
        // move sem autor, e não pode andar com o card que alguém tirou do
        // quadro (#208).
        if ($tarefa->estaArquivada()) {
            throw new \RuntimeException('A tarefa '.$tarefa->codigo().' está arquivada. Desarquive antes de mover.');
        }

        $this->assertTransicaoPermitida($tarefa, $novoStatus, $livre);
        $this->assertExigenciasAtendidas($tarefa, $novoStatus, $dados);

        $ehRetorno = $this->ehRetorno($statusAtual, $novoStatus);

        return DB::transaction(function () use ($tarefa, $statusAtual, $novoStatus, $dados, $ehRetorno) {
            $agora = now();

            $this->fecharEventoAberto($tarefa, $agora);

            // A posição manual é DENTRO de uma coluna: levá-la junto faria o
            // card chegar na coluna nova já encaixado num lugar que ninguém
            // escolheu para ele ali. Sem posição, ele entra no fim, esperando.
            $atualizacao = ['status' => $novoStatus, 'ordem' => null];

            // Entrar em Aberta solta o responsável, venha de onde vier: Aberta é
            // a fila do que ainda não tem dono (AC-130), e um card com nome
            // dentro dela seria a coluna contradizendo o próprio significado.
            // Valia só para o recuo do Backlog (AC-124); agora vale também para
            // a tarefa que volta de um cancelamento, que é justamente a que mais
            // provavelmente será entregue a outra pessoa.
            if ($novoStatus === 'aberta') {
                $atualizacao['responsavel_id'] = null;
            }

            $tarefa->update($atualizacao);

            // Reabrir a duplicada desfaz a duplicidade (#205): quem a devolve
            // ao quadro decidiu que ela NÃO era o mesmo pedido, e a original
            // continuaria listando como sua cópia uma tarefa viva.
            if ($statusAtual === 'cancelada' && $tarefa->duplicada_de_id !== null) {
                $tarefa->forceFill(['duplicada_de_id' => null])->save();
            }

            // Mudar de etapa destrava. O bloqueio é sempre sobre o trabalho de
            // uma etapa — "esperando o cliente validar" é uma frase sobre a
            // etapa em que foi dita —, e carregá-lo para a etapa seguinte faria
            // o card anunciar um impedimento que não vale mais. Quem moveu, agiu.
            if ($tarefa->bloqueado_em !== null) {
                $tarefa->forceFill(['bloqueado_em' => null, 'bloqueio_motivo' => null])->save();
            }

            $this->reposicionarMarcas($tarefa, $novoStatus, $statusAtual, $dados, $ehRetorno);

            // O apontado fica sabendo que a bola chegou nele — pelo sino, não
            // pelo chip de perguntas: apontar não cobra resposta em texto,
            // cobra o exame. `avisar` cala quando quem moveu apontou a si
            // mesmo.
            $apontado = $dados['interlocutor_id'] ?? null;

            if ($apontado && $this->entradaEmPortaoDeExame($tarefa, $novoStatus, $statusAtual)) {
                Notificacao::avisar((int) $apontado, auth()->id(), [
                    'tipo' => 'apontamento',
                    'nivel' => 'atencao',
                    'icone' => 'eye',
                    'titulo' => '«'.$tarefa->titulo.'» está com você',
                    'meta' => 'Entrou em '.Tarefa::rotuloDaEtapa($novoStatus).' · apontada para você',
                    'rota' => route('tarefas.index'),
                    'tarefa_id' => $tarefa->id,
                ]);
            }

            // Ser devolvido é a notícia que menos pode esperar alguém abrir o
            // quadro: a tarefa voltou para a bancada e o trabalho recomeça.
            if ($ehRetorno) {
                Notificacao::avisar($tarefa->responsavel_id, auth()->id(), [
                    'tipo' => 'retorno',
                    'nivel' => 'atencao',
                    'icone' => 'arrow-uturn-left',
                    // "Correção" é a bancada; a volta para a revisão devolve o
                    // PR ao exame, e anunciá-la como correção mandaria o dev
                    // reabrir um código que ninguém devolveu a ele. A terceira é
                    // o rollback, em que ninguém precisa tocar no código: dizer
                    // "correção" ali mandaria o dev procurar um defeito que pode
                    // não existir.
                    'titulo' => '"'.$tarefa->titulo.'"'.match ($novoStatus) {
                        'em_desenvolvimento' => ' voltou para correção',
                        'em_staging' => ' voltou para o staging',
                        default => ' voltou para revisão',
                    },
                    'meta' => $tarefa->rotuloDoRetornoVindoDe($statusAtual),
                    'rota' => route('tarefas.index'),
                    'tarefa_id' => $tarefa->id,
                ]);
            }

            // Encerrar fala com quem PEDIU e com quem FEZ: o criador quer saber
            // que a tarefa chegou — ou que não vai chegar —, e o responsável,
            // quando outra pessoa encerra o trabalho dele. É o par que falta no
            // ciclo: a devolução já avisa, e sem isto a notícia boa era a única
            // que dependia de abrir o quadro.
            if (in_array($novoStatus, Tarefa::STATUS_TERMINAIS, true)) {
                $this->avisarEncerramento($tarefa, $novoStatus, $dados);
            }

            $evento = TarefaEvento::create([
                'tarefa_id' => $tarefa->id,
                // Quem moveu (AC-301). Nulo quando não há ninguém logado — a
                // rotina que mover tarefa sem sessão registra movimento sem
                // autor, que é o que de fato aconteceu.
                'user_id' => auth()->id(),
                // O apontado vive na PASSAGEM, e não só no `interlocutor_id`,
                // que a conversa reescreve: é daqui que a trava do veredito
                // lê quem pode validar (`Tarefa::motivoParaNaoValidar`).
                'apontado_id' => $this->entradaEmPortaoDeExame($tarefa, $novoStatus, $statusAtual)
                    ? ($dados['interlocutor_id'] ?? null)
                    : null,
                'de_status' => $statusAtual,
                'para_status' => $novoStatus,
                'motivo' => $dados['motivo'] ?? null,
                'entrou_em' => $agora,
            ]);

            // A entrega nasce presa ao evento que ACABOU de abrir — o da
            // chegada à revisão —, dentro da mesma transação: um movimento sem
            // a entrega, ou uma entrega sem o movimento, seria o quadro
            // afirmando metade do que aconteceu.
            if ($this->chegadaComEntrega($tarefa, $statusAtual, $novoStatus)) {
                $tarefa->entregas()->create([
                    'user_id' => auth()->id(),
                    'tarefa_evento_id' => $evento->id,
                    'o_que_foi_feito' => trim((string) $dados['o_que_foi_feito']),
                    'como_testar' => trim((string) $dados['como_testar']),
                    'pr_commits' => filled(trim((string) ($dados['pr_commits'] ?? '')))
                        ? trim((string) $dados['pr_commits'])
                        : null,
                ]);
            }

            return $tarefa->refresh();
        });
    }

    /**
     * Voltar de mais adiante — para a bancada, para a revisão ou para a fila
     * da produção — é reprovação, e não recuo qualquer.
     *
     * A reabertura entra na mesma regra porque é o exame mais duro dos
     * cinco: quem reprova aqui é quem usou o que subiu. Ela já foi volta
     * livre, e o card aterrissava em Em andamento indistinguível de trabalho
     * novo — quem o recebia não tinha como saber POR QUE a tarefa voltou.
     *
     * A volta para a REVISÃO só existe no movimento livre (US-079), e foi por
     * ele que escapou da regra: o admin devolvia do staging ou da produção
     * para o exame sem dizer por quê, e o card chegava ao revisor
     * indistinguível de um PR novo. A exigência de chegada vale para todos —
     * inclusive na chegada que só quem triaga alcança.
     */
    private function ehRetorno(string $statusAtual, string $novoStatus): bool
    {
        if ($novoStatus === 'em_desenvolvimento') {
            return $statusAtual === 'concluida' || in_array($statusAtual, Tarefa::PORTOES, true);
        }

        // Só as etapas À FRENTE da revisão devolvem para ela. A tarefa
        // resgatada de uma etapa aposentada (`em_testes`) fica de fora: ela
        // não está voltando de exame nenhum, está sendo devolvida ao quadro.
        if ($novoStatus === 'em_revisao') {
            return $statusAtual === 'concluida'
                || in_array($statusAtual, ['em_staging', 'em_producao'], true);
        }

        // A volta de Em produção para o staging é o rollback: reverter ou
        // refazer a tag. Não é a bancada, e mesmo assim é reprovação — quem vai
        // mexer na tag precisa saber o que apareceu no ar tanto quanto o dev que
        // recebe o card de volta. Sem esta linha, o único recuo do fluxo que
        // muda o que está EM PRODUÇÃO seria também o único que não pede
        // explicação nenhuma.
        //
        // A checagem é sobre a ORIGEM, e não sobre o destino: Em revisão →
        // Em staging é o avanço normal e continua sem cobrar motivo.
        if ($novoStatus === 'em_staging') {
            return $statusAtual === 'em_producao';
        }

        return false;
    }

    /**
     * O aviso da chegada a uma etapa terminal — concluída ou cancelada.
     *
     * `avisar` cala para quem moveu, e o `unique` cobre o criador que também é
     * o responsável. A meta carrega a informação que cada encerramento tem de
     * único: a versão que subiu, no caso da conclusão; o motivo, no do
     * cancelamento — que o motor já cobrou na chegada.
     *
     * @param  array{motivo?: ?string}  $dados
     */
    private function avisarEncerramento(Tarefa $tarefa, string $novoStatus, array $dados): void
    {
        $concluiu = $novoStatus === 'concluida';

        $destinatarios = collect([$tarefa->criado_por_id, $tarefa->responsavel_id])
            ->filter()
            ->unique();

        foreach ($destinatarios as $destinatarioId) {
            Notificacao::avisar((int) $destinatarioId, auth()->id(), [
                'tipo' => $concluiu ? 'conclusao' : 'cancelamento',
                'nivel' => $concluiu ? 'marca' : 'atencao',
                'icone' => $concluiu ? 'check-circle' : 'x-mark',
                'titulo' => '«'.$tarefa->titulo.'» foi '.($concluiu ? 'concluída' : 'cancelada'),
                'meta' => $concluiu
                    ? ($tarefa->versao_producao ? 'Em produção · '.$tarefa->versao_producao : null)
                    : Str::limit(trim((string) ($dados['motivo'] ?? '')), 120),
                'rota' => route('tarefas.index'),
                'tarefa_id' => $tarefa->id,
            ]);
        }
    }

    /**
     * Esta passagem leva o código da bancada para a revisão — e por isso
     * carrega a entrega (#210)?
     *
     * Toda chegada à revisão vinda de ANTES dela — a saída de Em andamento e
     * também o atalho da triagem a partir da fila (decisão do dono do produto
     * em 02/10/2026: ninguém pula a entrega, nem quem organiza o quadro). As
     * voltas de mais adiante (staging, produção ou a reabertura da concluída
     * → revisão) são reexame do MESMO código, já entregue, e cobram motivo,
     * não entrega. A operacional
     * não passa pelos portões, e não tem o que entregar a eles.
     */
    // As aposentadas de depois da revisão (`em_testes`, `pronta_producao`)
    // também: o código de quem está presa nelas já foi entregue.
    private const VOLTAS_PARA_A_REVISAO = ['em_staging', 'em_producao', 'concluida', 'em_testes', 'pronta_producao'];

    private function chegadaComEntrega(Tarefa $tarefa, string $statusAtual, string $novoStatus): bool
    {
        return $tarefa->passaPelosPortoes()
            && $novoStatus === 'em_revisao'
            && $statusAtual !== 'em_revisao'
            && ! in_array($statusAtual, self::VOLTAS_PARA_A_REVISAO, true);
    }

    /**
     * Esta passagem é uma ENTRADA num portão de exame?
     *
     * Só a tarefa de desenvolvimento entra de verdade — a operacional que
     * encalha num portão (a saída de emergência da troca de tipo) não tem
     * exame acontecendo, e recomeçar a conversa dela seria mexer no que o
     * movimento não tocou.
     */
    private function entradaEmPortaoDeExame(Tarefa $tarefa, string $novoStatus, string $statusAtual): bool
    {
        return $tarefa->passaPelosPortoes()
            && $novoStatus !== $statusAtual
            && in_array($novoStatus, Tarefa::PORTOES_DE_EXAME, true);
    }

    /**
     * Onde as marcas do card ficam depois de a tarefa mudar de etapa.
     *
     * O retorno é a única que NASCE de um movimento; as outras duas só morrem
     * nele. A ordem importa: a mesma passagem que carimba o retorno não pode
     * apagá-lo em seguida, e é por isso que a limpeza é o ramo `else` e não uma
     * linha solta antes.
     *
     * @param  array{motivo?: ?string, versao_producao?: ?string, interlocutor_id?: int|string|null}  $dados
     */
    private function reposicionarMarcas(
        Tarefa $tarefa,
        string $novoStatus,
        string $statusAtual,
        array $dados,
        bool $ehRetorno,
    ): void {
        $marcas = [];

        if ($ehRetorno) {
            $marcas['retorno_de'] = $statusAtual;
            $marcas['retorno_motivo'] = trim((string) ($dados['motivo'] ?? ''));

            // As imagens DESTA devolução entram depois, pelo controller — o
            // arquivo só toca o disco com o movimento já aceito. O que se
            // apaga aqui é a lista da devolução anterior, que falava de outra
            // reprovação e ficaria colada no motivo novo.
            $marcas['retorno_anexo_ids'] = null;

            // A conversa que empacou foi resolvida pela própria devolução — é
            // exatamente o que o alerta de terceira rodada sugere fazer. Manter
            // a contagem deixaria o card vermelho para sempre, avisando sobre
            // um impasse que já foi tratado.
            $marcas['rodadas'] = 0;

            // Sair do ar para trás devolve o trabalho, não a versão: com ela
            // guardada, a próxima subida passava no portão apoiada na tag do
            // ciclo anterior — o mesmo vazamento que `testeDestaPassagem`
            // fechou para o relatório de teste.
            //
            // Vale para as DUAS saídas do ar, e não só para a reabertura: o
            // card reprovado em Em produção volta para a bancada ou para a fila
            // da tag, e nos dois casos a tag vai ser revertida ou refeita. A
            // versão velha sobrevivendo faria a coluna anunciar como no ar uma
            // tag que já não está.
            if (in_array($statusAtual, ['concluida', 'em_producao'], true)) {
                $marcas['versao_producao'] = null;
            }
        } else {
            // Andar para frente apaga a tarja: ela descreve de onde a tarefa
            // voltou da última vez, e uma tarefa que já saiu da bancada não
            // está mais voltando de lugar nenhum. A lista de imagens sai
            // junto — os ANEXOS ficam, porque são prova da tarefa; o que
            // morre é só o vínculo com a tarja que acabou de morrer.
            $marcas['retorno_de'] = null;
            $marcas['retorno_motivo'] = null;
            $marcas['retorno_anexo_ids'] = null;
        }

        // A pergunta é sobre o trabalho de uma etapa, como o bloqueio: uma
        // dúvida sobre o PR não sobrevive à tarefa sair da revisão. O que
        // sobrevive é `interlocutor_id` — perder com quem se estava falando é
        // justamente o que persistir esse campo existe para evitar.
        if ($novoStatus !== $statusAtual) {
            $marcas['pergunta_de_id'] = null;
            $marcas['pergunta_para_id'] = null;
            $marcas['pergunta_em'] = null;
        }

        // A exceção da sobrevivência: cada portão de exame RECOMEÇA a conversa
        // (Q-037). Quem entra na revisão ou no staging fala com o examinador
        // desta passagem — sem o recomeço, a pergunta do staging apontava para
        // o revisor de ontem, e não havia como apontar o testador. As rodadas
        // zeram junto (ASM-079): o alerta de 3ª rodada é sobre a conversa
        // atual, e herdar a contagem acenderia o aviso de um impasse que já
        // acabou. O apontado, quando houver, já entra como o outro lado.
        if ($this->entradaEmPortaoDeExame($tarefa, $novoStatus, $statusAtual)) {
            $marcas['interlocutor_id'] = $dados['interlocutor_id'] ?? null;
            $marcas['rodadas'] = 0;
        }

        if (isset($dados['versao_producao']) && trim((string) $dados['versao_producao']) !== '') {
            $marcas['versao_producao'] = trim((string) $dados['versao_producao']);
        }

        $tarefa->forceFill($marcas)->save();
    }

    /**
     * Registra uma pergunta e passa a bola para quem foi escolhido — ou, sem
     * escolha, para o outro lado.
     *
     * A escolha VENCE o outro lado, em qualquer etapa (decisão do dono em
     * 09/10/2026, T-323). Antes era o contrário, sob a ideia de que "numa
     * revisão só há dois lados" — e a pergunta da #194, que era para quem
     * abriu a tarefa, foi parar no interlocutor e precisou ser corrigida no
     * banco. A conversa tem mais gente que os dois lados: quem abriu, quem
     * conhece o cliente. E perguntar a um terceiro no portão não troca quem
     * valida: o validador é o apontado da passagem (`apontadoDestaPassagem`),
     * e não o interlocutor que esta pergunta reescreve.
     *
     * A tarefa NÃO sai da etapa e NÃO sai do WIP — responder é rápido, e fingir
     * que ela saiu de circulação seria mentira. Também não conta como travada:
     * uma dúvida de vinte minutos diluiria o sinal de um bloqueio de seis dias.
     */
    public function perguntar(
        Tarefa $tarefa,
        User $quemPergunta,
        ?string $corpo,
        ?int $paraEscolhido = null,
    ): TarefaComentario {
        if (trim((string) $corpo) === '') {
            throw new \RuntimeException('É preciso escrever a pergunta.');
        }

        if (in_array($tarefa->status, Tarefa::STATUS_TERMINAIS, true)) {
            throw new \RuntimeException('Tarefa encerrada não tem conversa em aberto.');
        }

        // O outro lado é só a SUGESTÃO: vale quando ninguém escolheu.
        $outroLado = $tarefa->outroLadoDe($quemPergunta);
        $paraId = $paraEscolhido ?? $outroLado;

        if ($paraId === null) {
            throw new \RuntimeException('Escolha para quem vai a pergunta.');
        }

        if ($paraId === $quemPergunta->id) {
            throw new \RuntimeException('A pergunta precisa ir para outra pessoa.');
        }

        // Escolha livre abre a porta a quem não pode responder: conta
        // desativada não entra no sistema, e a bola ficaria com ninguém. O
        // outro lado fica de fora da conferência — ele já recebia antes da
        // T-323, e a tela o manda marcado; recusá-lo agora faria a pergunta
        // de sempre parar de funcionar.
        if ($paraId !== $outroLado && ! User::whereKey($paraId)->where('ativo', true)->exists()) {
            throw new \RuntimeException('Essa pessoa não está ativa no sistema; escolha outra.');
        }

        return DB::transaction(function () use ($tarefa, $quemPergunta, $corpo, $paraId) {
            $comentario = $tarefa->comentarios()->create([
                'autor_id' => $quemPergunta->id,
                'corpo' => trim((string) $corpo),
                'pergunta' => true,
            ]);

            $this->manterNaConversa($tarefa, $quemPergunta, [
                $tarefa->interlocutor_id, $tarefa->pergunta_para_id, $quemPergunta->id, $paraId,
            ]);

            $tarefa->forceFill([
                'rodadas' => $tarefa->rodadas + ($this->abreRodadaNova($tarefa, $quemPergunta) ? 1 : 0),
                'interlocutor_id' => $paraId,
                'pergunta_de_id' => $quemPergunta->id,
                'pergunta_para_id' => $paraId,
                'pergunta_em' => now(),
            ])->save();

            // A meta diz a RODADA e o relógio: "perguntou" sozinho não separa a
            // primeira dúvida da terceira, e é a terceira que pede outra ação.
            Notificacao::avisar($paraId, $quemPergunta->id, [
                'tipo' => 'pergunta',
                'nivel' => $tarefa->conversaEmpacada() ? 'critico' : 'atencao',
                'icone' => 'duvida',
                'titulo' => $quemPergunta->name.' perguntou em «'.$tarefa->titulo.'»',
                'meta' => max(1, $tarefa->rodadas).'ª rodada · aguardando sua resposta',
                'rota' => route('tarefas.index', ['esperando' => '1']),
                'tarefa_id' => $tarefa->id,
            ]);

            return $comentario;
        });
    }

    /**
     * A rodada só anda quando a bola estava com quem pergunta.
     *
     * Cinco dúvidas mandadas de uma vez são uma rodada, e insistir sem ter
     * recebido resposta é a MESMA rodada — senão quem cobra retorno inflaria
     * sozinho um contador que existe para medir idas E voltas. Sem pergunta
     * aberta, a bola é de quem fala: ninguém deve nada a ninguém.
     */
    private function abreRodadaNova(Tarefa $tarefa, User $quemPergunta): bool
    {
        if (! $tarefa->temPergunta()) {
            return true;
        }

        return $tarefa->pergunta_para_id === $quemPergunta->id;
    }

    /**
     * Quem entrou na conversa por uma pergunta fica nela (T-715).
     *
     * A tarefa guarda UM interlocutor e UMA pergunta por vez, e cada pergunta
     * nova troca os dois: sem este registro, perguntar ao Caio tirava a Bia do
     * chat, e responder tirava quem respondeu. Quem abriu e o responsável ficam
     * de fora de propósito: eles são da conversa pela tarefa, e quem deixa de
     * ser responsável passa a só ler.
     *
     * @param  array<int, int|null>  $ids
     */
    private function manterNaConversa(Tarefa $tarefa, User $quem, array $ids): void
    {
        collect($ids)->filter()->unique()
            ->diff([$tarefa->criado_por_id, $tarefa->responsavel_id])
            ->each(fn ($id) => ChatParticipante::firstOrCreate(
                ['tarefa_id' => $tarefa->id, 'user_id' => $id],
                ['adicionado_por_id' => $quem->id],
            ));
    }

    /**
     * Responde e devolve a bola, apagando o ponteiro.
     *
     * `rodadas` e `interlocutor_id` ficam: eles vivem fora do ponteiro
     * exatamente para sobreviver a esta linha. Guardados dentro dele, toda
     * rodada nova recomeçaria do 1 e o alerta de terceira rodada nunca
     * dispararia.
     */
    public function responder(Tarefa $tarefa, User $quemResponde, ?string $corpo): TarefaComentario
    {
        if (trim((string) $corpo) === '') {
            throw new \RuntimeException('É preciso escrever a resposta.');
        }

        if (! $tarefa->temPergunta()) {
            throw new \RuntimeException('Não há pergunta aberta nesta tarefa.');
        }

        if ($tarefa->pergunta_para_id !== $quemResponde->id) {
            throw new \RuntimeException('Esta pergunta não é para você.');
        }

        return DB::transaction(function () use ($tarefa, $quemResponde, $corpo) {
            $comentario = $tarefa->comentarios()->create([
                'autor_id' => $quemResponde->id,
                'corpo' => trim((string) $corpo),
            ]);

            $perguntou = $tarefa->pergunta_de_id;
            $this->manterNaConversa($tarefa, $quemResponde, [$tarefa->interlocutor_id, $quemResponde->id]);

            $tarefa->forceFill([
                'interlocutor_id' => $perguntou,
                'pergunta_de_id' => null,
                'pergunta_para_id' => null,
                'pergunta_em' => null,
            ])->save();

            // Quem perguntou não fica olhando o card à espera: a resposta é o
            // evento que o traz de volta.
            Notificacao::avisar($perguntou, $quemResponde->id, [
                'tipo' => 'resposta',
                'nivel' => 'marca',
                'icone' => 'duvida',
                'titulo' => $quemResponde->name.' respondeu em «'.$tarefa->titulo.'»',
                'meta' => 'A bola voltou para você',
                'rota' => route('tarefas.index'),
                'tarefa_id' => $tarefa->id,
            ]);

            return $comentario;
        });
    }

    /**
     * Registra o veredito de um portão de exame — staging ou produção — sem
     * mover a tarefa.
     *
     * Quem testa não é necessariamente quem move: no processo do time, o
     * testador não é o responsável pela tarefa — e enquanto o carimbo da
     * validação só viajava no movimento para Pronta p/ produção, o teste dele
     * não tinha onde existir. Aqui o relatório nasce assinado e preso ao
     * evento aberto (a passagem atual), que é exatamente o que o portão
     * seguinte lê depois (`aprovadaNestaPassagem`).
     *
     * Serve às DUAS etapas porque o problema é o mesmo dos dois lados: quem
     * confere no ar nem sempre é o responsável, e nem sempre é quem testou no
     * staging. Amarrar o registro a quem pode mover o card faria o quadro
     * depender de o validador pedir a alguém que anote o veredito dele.
     *
     * A tarefa NÃO sai do lugar: registrar o teste é sobre o trabalho da
     * etapa, como a pergunta e o bloqueio — mover continua sendo gesto de quem
     * move, apoiado no veredito registrado.
     */
    public function registrarVeredito(
        Tarefa $tarefa,
        User $quemTestou,
        bool $aprovado,
        ?string $notas,
    ): TarefaRelatorioTeste {
        // Só a tarefa de desenvolvimento, e só nas etapas em que há algo
        // rodando para conferir. Registrar veredito fora daí criaria um
        // relatório solto que a etapa seguinte poderia ler como prova do que
        // ninguém validou.
        if (! $tarefa->passaPelosPortoes()
            || ! in_array($tarefa->status, Tarefa::PORTOES_DE_VEREDITO, true)) {
            throw new \RuntimeException('Só a tarefa em Em staging ou Em produção tem veredito para registrar.');
        }

        // A passagem com examinador apontado é dele (e do admin): o carimbo
        // de outra pessoa diria que a conferência pedida aconteceu sem ela
        // acontecer.
        if ($impedimento = $tarefa->motivoParaNaoValidar($quemTestou)) {
            throw new \RuntimeException($impedimento);
        }

        // Reprovar sem dizer o quê manda o dev abrir o ambiente e adivinhar —
        // a mesma regra do retorno de portão. Aprovar dispensa o texto: o
        // veredito é a informação inteira.
        if (! $aprovado && trim((string) $notas) === '') {
            throw new \RuntimeException('É preciso dizer o que reprovou no teste.');
        }

        $relatorio = $tarefa->relatoriosTeste()->create([
            'user_id' => $quemTestou->id,
            'aprovado' => $aprovado,
            'notas' => trim((string) $notas) !== '' ? trim((string) $notas) : null,
        ]);

        $this->avisarTesteRegistrado($tarefa, $quemTestou, $aprovado);

        return $relatorio;
    }

    /**
     * O responsável fica sabendo do veredito do teste do staging.
     *
     * Ele é quem age sobre o veredito — segue para a fila da produção ou volta
     * para a bancada — e não deveria descobri-lo por acaso. `avisar` já cala
     * quando quem testou é o próprio responsável.
     *
     * Público porque o relatório tem DUAS portas: o botão de validar
     * (`registrarVeredito`) e o carimbo do painel de mover, que grava o
     * relatório no controller. O aviso é o mesmo fato pelas duas — e uma cópia
     * do texto no controller divergiria na primeira mexida.
     */
    public function avisarTesteRegistrado(Tarefa $tarefa, User $quemTestou, bool $aprovado): void
    {
        // A conferência em produção não é o teste do staging: aprovar no ar
        // libera o encerramento, e reprovar significa que o defeito está com o
        // cliente agora. Dizer "staging" nas duas faria o responsável ler a
        // notícia mais grave do ciclo como a rotina de sempre.
        $naProducao = $tarefa->status === 'em_producao';

        Notificacao::avisar($tarefa->responsavel_id, $quemTestou->id, [
            // A CHAVE continua `teste_staging` de propósito: ela está gravada
            // nas notificações já enviadas, e renomeá-la para arrumar um rótulo
            // de tela reescreveria o que as pessoas já receberam.
            'tipo' => 'teste_staging',
            'nivel' => $aprovado ? 'marca' : 'atencao',
            // Só a reprovação toca (#312): ela devolve trabalho ao
            // responsável; a aprovação é notícia boa que pode esperar o sino.
            'sonora' => ! $aprovado,
            'icone' => $aprovado ? 'check-circle' : 'alert-triangle',
            'titulo' => $quemTestou->name.($aprovado ? ' aprovou' : ' reprovou')
                .($naProducao ? ' a produção de «' : ' o staging de «').$tarefa->titulo.'»',
            'meta' => match (true) {
                $naProducao && $aprovado => 'Validada no ar · pronta para encerrar',
                $naProducao => 'Reprovada na conferência em produção',
                $aprovado => 'Staging validado · pronta para seguir',
                default => 'Reprovada no teste do staging',
            },
            'rota' => route('tarefas.index'),
            'tarefa_id' => $tarefa->id,
        ]);
    }

    /**
     * Marca a tarefa como travada, sem tirá-la da etapa.
     *
     * O bloqueio já foi etapa, e como etapa ele APAGAVA onde a tarefa estava —
     * o mapa de transições tinha de reconstruir isso na mão para não devolver à
     * bancada o código que estava em teste. Como marca, não há o que
     * reconstruir: a tarefa não saiu do lugar.
     *
     * Por isso também não nasce evento aqui. `tarefa_eventos` mede permanência
     * em ETAPA, e uma linha de bloqueio ali fecharia o evento da etapa atual —
     * o cronômetro passaria a contar duas passagens onde houve uma só.
     */
    public function bloquear(Tarefa $tarefa, ?string $motivo): Tarefa
    {
        if (trim((string) $motivo) === '') {
            throw new \RuntimeException('É preciso dizer o que está travando a tarefa.');
        }

        if ($tarefa->estaBloqueada()) {
            throw new \RuntimeException('Esta tarefa já está bloqueada.');
        }

        if (in_array($tarefa->status, Tarefa::STATUS_TERMINAIS, true)) {
            throw new \RuntimeException('Tarefa encerrada não tem trabalho para travar.');
        }

        // `forceFill` porque as duas colunas ficam fora do `fillable`: travar é
        // ação com regra própria, e um `update` vindo do formulário de cadastro
        // não deveria ser capaz de marcar tarefa como bloqueada de passagem.
        $tarefa->forceFill([
            'bloqueado_em' => now(),
            'bloqueio_motivo' => trim((string) $motivo),
        ])->save();

        $this->avisarBloqueio($tarefa);

        return $tarefa->refresh();
    }

    /**
     * O bloqueio é notícia para quem pode destravá-lo: o responsável (é o
     * trabalho dele que parou) e quem faz triagem (é quem vai atrás do
     * impedimento ou reorganiza o quadro). A tarja âmbar só aparece para quem
     * ABRE o quadro — e "staging quebrou" não pode esperar alguém abrir.
     *
     * Quem bloqueou não recebe (`avisar` cala para o autor), e o `unique`
     * garante um aviso só para o responsável que também triaga. Sem autor —
     * o bloqueio do portão do deploy roda sem sessão — todo mundo recebe,
     * que é o comportamento certo: ninguém ali agiu.
     */
    private function avisarBloqueio(Tarefa $tarefa): void
    {
        $destinatarios = User::idsDeQuemTriaTarefas()
            ->push($tarefa->responsavel_id)
            ->filter()
            ->unique();

        foreach ($destinatarios as $destinatarioId) {
            Notificacao::avisar($destinatarioId, auth()->id(), [
                'tipo' => 'bloqueio',
                'nivel' => 'atencao',
                'icone' => 'cadeado-fechado',
                'titulo' => '«'.$tarefa->titulo.'» foi bloqueada',
                // O motivo é a informação inteira do aviso, na régua curta da
                // coluna `meta` — o texto completo continua na tarja do card.
                'meta' => Str::limit((string) $tarefa->bloqueio_motivo, 120),
                'rota' => route('tarefas.index'),
                'tarefa_id' => $tarefa->id,
            ]);
        }
    }

    /**
     * Tira a marca de travada. A etapa não muda porque ela nunca mudou.
     *
     * O destravamento passou a avisar em 16/08/2026, revendo a decisão de
     * 15/08 ("o destravamento aparece no quadro"): com o quadro virando o
     * planejamento do time, o responsável cuja tarefa foi destravada por OUTRA
     * pessoa — ou pelo portão do staging que passou, que roda sem autor — só
     * descobria que podia retomar ao abrir o quadro. `avisar` cala no caso
     * comum, que é o próprio responsável destravar o que esperava.
     *
     * A tarefa que destrava DE PASSAGEM, num movimento de etapa, continua sem
     * aviso: aquele caminho não passa por aqui de propósito — quem moveu agiu,
     * e o movimento já é o sinal.
     */
    public function destravar(Tarefa $tarefa): Tarefa
    {
        if (! $tarefa->estaBloqueada()) {
            return $tarefa->refresh();
        }

        $motivo = (string) $tarefa->bloqueio_motivo;

        $tarefa->forceFill(['bloqueado_em' => null, 'bloqueio_motivo' => null])->save();

        Notificacao::avisar($tarefa->responsavel_id, auth()->id(), [
            'tipo' => 'destravamento',
            'nivel' => 'marca',
            'icone' => 'cadeado-aberto',
            'titulo' => '«'.$tarefa->titulo.'» foi destravada',
            // O que travava é o que diz se dá para retomar: "Resolvido: staging
            // não subiu" conta a história inteira na régua curta da meta.
            'meta' => Str::limit('Resolvido: '.$motivo, 120),
            'rota' => route('tarefas.index'),
            'tarefa_id' => $tarefa->id,
        ]);

        return $tarefa->refresh();
    }

    private function assertTransicaoPermitida(Tarefa $tarefa, string $novoStatus, bool $livre): void
    {
        $permitidas = $livre ? self::transicoesLivres($tarefa) : self::transicoesDe($tarefa);

        if (! in_array($novoStatus, $permitidas, true)) {
            // `rotuloDaEtapa` e não `STATUS`: a tarefa parada numa etapa
            // aposentada é justamente a que mais recebe esta recusa, e dizer
            // "não é possível mover de em_testes" devolveria a chave crua a
            // quem só queria saber por que o card não anda.
            $origem = Tarefa::rotuloDaEtapa($tarefa->status);
            $destino = Tarefa::rotuloDaEtapa($novoStatus);

            throw new \RuntimeException("Transição inválida: não é possível mover de {$origem} para {$destino}.");
        }
    }

    /**
     * @param  array{motivo?: ?string}  $dados
     */
    private function assertExigenciasAtendidas(Tarefa $tarefa, string $novoStatus, array $dados): void
    {
        if ($novoStatus === 'backlog' && ! $tarefa->responsavel_id) {
            throw new \RuntimeException('É preciso direcionar a tarefa para alguém antes de mover para o Backlog.');
        }

        // A mãe é guarda-chuva, e a recusa vem ANTES das outras: com filha
        // aberta, "falta a versão" mandaria preencher um campo que não é o
        // problema. Vale para as DUAS saídas do quadro — concluir afirma que o
        // trabalho acabou e cancelar afirma que ele não vai acontecer, e com
        // filha aberta as duas afirmações são falsas sobre parte do que esta
        // tarefa carrega. Cancelar a filha é a saída: ela sai da conta sem ser
        // feita, que é o destino honesto do bug que ninguém vai corrigir.
        if (in_array($novoStatus, Tarefa::STATUS_TERMINAIS, true)
            && ($impedimento = $tarefa->motivoParaNaoEncerrar())) {
            throw new \RuntimeException($impedimento);
        }

        // Reprovar sem dizer o que reprovou manda a pessoa que recebe o card
        // abrir o PR e adivinhar. Só o retorno vindo de mais adiante cobra o
        // texto: Backlog → Em andamento é só começar a trabalhar, e não tem
        // motivo a dar.
        if ($this->ehRetorno($tarefa->status, $novoStatus) && ! $this->motivoPreenchido($dados)) {
            throw new \RuntimeException('É preciso dizer o que precisa ser corrigido.');
        }

        if ($novoStatus === 'cancelada' && ! $this->motivoPreenchido($dados)) {
            throw new \RuntimeException('O motivo do cancelamento é obrigatório.');
        }

        // Suporte com destino Gestor (Felipe, 20/10/2026: "obrigar a quem atender
        // registrar o atendimento"): o Pedro só consulta o Gestor, então concluir
        // exige o nº do atendimento lançado lá. Cancelar continua livre, com motivo.
        if ($novoStatus === 'concluida' && \App\Models\SuporteAtendimento::where('tarefa_id', $tarefa->id)->where('destino', 'gestor')->whereNull('gestor_numero')->exists()) {
            throw new \RuntimeException('Atendimento do suporte: lance no Gestor e informe o número na conversa (Suporte WhatsApp) antes de concluir.');
        }

        // A entrega (#210) é exigência de CHEGADA, e por isso mora aqui e vale
        // para todos — a tela, o agente e quem faz triagem no movimento livre.
        // Quem revisa e quem testa no staging abria o card sem saber o que
        // mudou nem como conferir: o hash ficava no resumo, o PR no motivo de
        // um bloqueio, e os passos de teste em lugar nenhum. O PR é opcional
        // porque nem toda entrega tem um — o texto para quem testa, não.
        if ($this->chegadaComEntrega($tarefa, $tarefa->status, $novoStatus)
            && (trim((string) ($dados['o_que_foi_feito'] ?? '')) === ''
                || trim((string) ($dados['como_testar'] ?? '')) === '')) {
            throw new \RuntimeException('Para mandar para revisão, diga o que foi feito e como testar.');
        }

        // O portão do staging mudou de porta junto com as etapas: ele guardava
        // a entrada na fila do admin, e agora guarda a SUBIDA DA TAG. O lugar é
        // outro, o que ele protege é o mesmo — código não validado não vai para
        // o ar. Antes havia uma coluna entre uma coisa e outra; agora o gesto é
        // um só, e o portão foi junto com ele.
        if ($novoStatus === 'em_producao'
            && $tarefa->passaPelosPortoes()
            && ! $this->aprovadaNestaPassagem($tarefa)) {
            throw new \RuntimeException('Só é possível subir para produção depois de validar o staging.');
        }

        // O portão da ENTREGA, espelhando o do staging um passo adiante: quem
        // confere no ar carimba o veredito (`registrarVeredito`), e sem carimbo
        // aprovado desta passagem ninguém encerra — nem quem faz triagem. É o
        // que separa "a tag subiu" de "alguém conferiu que subiu funcionando",
        // e era exatamente o passo que o fluxo pulava: Concluída vinha direto da
        // fila do admin, então o deploy e a entrega eram o mesmo gesto.
        //
        // O carimbo entra SÓ pelo botão de validar, assinado por quem conferiu.
        // Se o painel da conclusão também o oferecesse, quem encerra carimbaria
        // por si mesmo e o portão viraria uma caixinha marcada por quem tem
        // pressa — que é o que ele existe para impedir.
        //
        // `aprovadaNestaPassagem` serve aos dois portões sem ambiguidade: lê o
        // relatório preso ao evento ABERTO, que aqui é o de Em produção. O
        // carimbo do staging ficou preso ao evento de Em staging e não vaza.
        if ($novoStatus === 'concluida'
            && $tarefa->passaPelosPortoes()
            && ! $this->aprovadaNestaPassagem($tarefa)) {
            throw new \RuntimeException('Só é possível concluir depois de validar em produção.');
        }

        // A versão é o que liga a tarefa à tag que subiu, e passou a ser cobrada
        // onde a tag SOBE: na entrada de Em produção. Cobrada só na conclusão,
        // ela deixava a coluna da conferência sem dizer o que está no ar — que é
        // a primeira coisa que quem vai conferir precisa saber.
        //
        // A conclusão continua cobrando. No caminho normal o valor já está
        // gravado e a guarda passa sozinha; ela existe pelo movimento livre, que
        // alcança Concluída direto de qualquer etapa e sem ela encerraria sem
        // versão nenhuma.
        if (in_array($novoStatus, ['em_producao', 'concluida'], true)
            && $tarefa->passaPelosPortoes()
            && trim((string) ($dados['versao_producao'] ?? $tarefa->versao_producao ?? '')) === '') {
            throw new \RuntimeException('É preciso registrar a versão que subiu para produção.');
        }
    }

    /**
     * @param  array{motivo?: ?string}  $dados
     */
    private function motivoPreenchido(array $dados): bool
    {
        return trim((string) ($dados['motivo'] ?? '')) !== '';
    }

    /**
     * A validação desta passagem — pelo staging ou pela produção — foi aprovada?
     *
     * "Desta passagem" é a correção de um vazamento: a checagem lia o último
     * relatório da tarefa INTEIRA, então uma tarefa concluída, reaberta,
     * remexida e reconcluída passava pelo portão apoiada no "aprovado" do
     * ciclo anterior. O recorte vive no modelo (`testeDestaPassagem`), porque
     * a tarja do teste na tela faz a mesma pergunta — aqui só se lê o
     * veredito.
     */
    private function aprovadaNestaPassagem(Tarefa $tarefa): bool
    {
        return (bool) $tarefa->testeDestaPassagem()?->aprovado;
    }

    private function fecharEventoAberto(Tarefa $tarefa, \DateTimeInterface $agora): void
    {
        $aberto = $tarefa->eventos()->whereNull('saiu_em')->latest('entrou_em')->first();

        if (! $aberto) {
            return;
        }

        $aberto->update([
            'saiu_em' => $agora,
            'duracao_segundos' => $aberto->entrou_em->diffInSeconds($agora),
        ]);
    }
}
