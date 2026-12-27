<?php

namespace App\Services\Suporte;

use App\Models\SuporteAvaliacao;
use App\Models\SuporteConversa;
use App\Models\SuporteMensagem;
use App\Models\SuportePedido;
use App\Models\SuporteTutorialEnvio;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * O Pedro responde dúvida de uso com o passo a passo e o vídeo do tutorial (docs/specs/pedro-tutoriais-em-video).
 *
 * Quem lê o catálogo e o vídeo é a máquina do Pedro, na pasta do OneDrive, a cada pedido (FR-017): o
 * servidor não enxerga a pasta, e ler na hora faz a mudança no catálogo valer na pergunta seguinte
 * (FR-018). Aqui fica a autoridade: quem pode receber, se a escolha da IA vale, o registro do envio e
 * os prazos. A regra mora num serviço próprio, e não no Pedro e no Contexto, que só a chamam.
 */
class TutoriaisDoPedro
{
    /**
     * O código do tutorial no catálogo: "GYM-004", "JOR-001" e os do app do aluno, "GYM-M01". A forma
     * do plano (três dígitos) deixava de fora os 17 do app (catálogo do AlfaGym, lido em 26/12/2026).
     */
    public const CODIGO = '/^[A-Z]{2,5}-[A-Z0-9]{3}$/';

    /** O que pode ser enviado (FR-005); "aguardando_versao_do_app" nunca (FR-006). */
    public const STATUS_EM_USO = ['aprovado', 'rascunho'];

    /**
     * O que a equipe pode pedir (FR-023): também o que espera a versão do app, porque ela precisa conferir
     * esses vídeos antes de o cliente vê-los. O texto diz o status (regra do Contexto::TUTORIAIS_DA_CASA).
     */
    public const STATUS_DA_CASA = ['aprovado', 'rascunho', 'aguardando_versao_do_app'];

    /**
     * Quantas mensagens da equipe entram na escolha: as mesmas 4 que o pedido interno já lê
     * (Contexto::promptInterno). A conversa da casa quase nunca se encerra, e o pedido de dias atrás
     * puxaria o tutorial de outro assunto.
     */
    public const CONSULTA_DA_CASA = 4;

    /**
     * O maior vídeo que passa (KB): o `upload_max_filesize = 12M` do Matriz em produção
     * (deploy/php-alfamatriz.ini), abaixo dos 16 MB do Gestor. O maior tutorial-whatsapp.mp4 tinha
     * 964.471 bytes em 26/12/2026. A máquina confere antes de mandar (tutoriais.mjs, ARQUIVO_MAXIMO).
     */
    public const ARQUIVO_MAXIMO_KB = 12 * 1024;

    /** As mensagens do cliente que vão à máquina para escolher os candidatos (contrato runner-tutoriais §1). */
    public const CONSULTA_MAXIMA = 2000;

    /**
     * O que o cliente ouve quando o vídeo não sai (FR-014). O passo a passo já foi, e ele não pode
     * ficar esperando um vídeo que não vem. No jeito do Pedro (Contexto::HUMANO): curto e formal.
     */
    public const NAO_ENVIADO = 'Não consegui enviar o vídeo agora, mas o passo a passo acima mostra o mesmo caminho.';

    /**
     * A mesma falha, para a equipe (FR-023): o código e o motivo, que dizem o que acertar no catálogo, e
     * onde o arquivo está, para ela não ficar sem o vídeo.
     */
    public const NAO_ENVIADO_A_CASA = 'Não consegui enviar o vídeo do %s agora (%s). Ele está na pasta VIDEOS TUTORIAIS do OneDrive, em %s.';

    /** Pendente que nenhuma máquina pegou: o cliente fica sabendo (Decision 5). */
    public const SEM_MAQUINA = 'nenhuma máquina pegou o envio';

    /** Reservado sem resultado: o vídeo pode ter saído antes de a máquina cair, então o cliente não ouve nada. */
    public const SEM_RETORNO = 'sem retorno da máquina';

    /**
     * O que vai no pedido à máquina para ela escolher os candidatos (contrato runner-tutoriais §1), ou
     * null: quem ainda não disse quem é não recebe tutorial (FR-003, US2 cenário 7). Os sistemas só com
     * o número do cadastro, como o resto do que o cliente tem (Identificacao); quem só disse o nome vai
     * sem eles, e a regra do pedido manda perguntar o sistema na dúvida. Cadastro sem sistema ativo
     * também vai sem: "quando o cadastro não diz, vale o que a pessoa disser" (FR-003).
     *
     * @return array{sistemas: list<string>|null, consulta: string, contexto: string}|null
     */
    public function paraOPedido(SuporteConversa $c): ?array
    {
        $nivel = app(Identificacao::class)->nivel($c);
        if ($nivel === Identificacao::DESCONHECIDO) {
            return null;
        }
        $sistemas = null;
        if ($nivel === Identificacao::CADASTRO && $c->cliente) {
            $c->loadMissing('cliente.sistemas');
            $sistemas = $c->cliente->sistemas->filter(fn ($s) => (bool) $s->pivot->ativo)->pluck('nome')->map(fn ($n) => (string) $n)->values()->all() ?: null;
        }

        $casa = $nivel === Identificacao::INTERNO;

        return ['sistemas' => $sistemas, 'consulta' => $this->consulta($c, $casa), 'contexto' => $casa ? 'casa' : 'cliente'];
    }

    /** As mensagens do cliente no atendimento de agora, as mais recentes primeiro, com o áudio transcrito no lugar. */
    private function consulta(SuporteConversa $c, bool $casa = false): string
    {
        $texto = '';
        foreach ($c->mensagensDoAtendimento()->reorder()->where('direcao', 'entrada')->orderByDesc('id')->limit($casa ? self::CONSULTA_DA_CASA : 30)->get() as $m) {
            $linha = trim((string) ($m->transcricao ?: $m->texto));
            if ($linha === '') {
                continue;
            }
            $texto .= ($texto === '' ? '' : "\n").$linha;
            if (mb_strlen($texto) >= self::CONSULTA_MAXIMA) {
                break;
            }
        }

        return mb_substr($texto, 0, self::CONSULTA_MAXIMA);
    }

    /**
     * A escolha da IA vira envio pendente, ou nada. Só depois de o texto sair (o vídeo vem DEPOIS do passo
     * a passo, FR-005), só de um código da lista que a máquina ofereceu (FR-016: a IA não inventa
     * tutorial), só para conversa identificada, e só numa resposta que é atendimento: a casa pede o vídeo
     * conversando (FR-019); o cliente, também quando o chamado nasce na mesma resposta (FR-021).
     *
     * O mesmo vídeo não sai duas vezes no atendimento (FR-009) — nem depois de uma falha, que o Pedro não
     * tenta de novo sozinho (edge case "falha no envio") — a não ser que o cliente peça, e aí o registro
     * diz que foi a pedido. Envio ainda a caminho nunca ganha um segundo.
     *
     * A equipe (FR-023) só recebe quando pede, então todo envio dela é a pedido e pode repetir; também sai o
     * que espera a versão do app. O envio fica marcado como da casa, fora da conta do cliente (SC-006).
     *
     * @param  array{tutorial?: ?string, reenviar_video?: bool, acao?: string}  $bloco
     * @param  list<array{sistema: string, codigo: string, titulo: string, status: string}>  $oferecidos
     */
    public function aceitar(SuporteConversa $c, ?SuportePedido $pedido, array $bloco, array $oferecidos, bool $textoSaiu, ?int $aberturaId = null): ?SuporteTutorialEnvio
    {
        $codigo = (string) ($bloco['tutorial'] ?? '');
        if (! $textoSaiu || ! preg_match(self::CODIGO, $codigo)) {
            return null;
        }
        $nivel = app(Identificacao::class)->nivel($c);
        $casa = $nivel === Identificacao::INTERNO;
        $acoes = $casa ? ['responder'] : ['responder', 'abrir_atendimento'];
        if ($nivel === Identificacao::DESCONHECIDO || ! in_array($bloco['acao'] ?? null, $acoes, true)) {
            return null;
        }
        $t = collect($oferecidos)->first(fn ($o) => ($o['codigo'] ?? null) === $codigo);
        if (! $t || ! in_array($t['status'] ?? null, $casa ? self::STATUS_DA_CASA : self::STATUS_EM_USO, true)) {
            return null;
        }
        $doAtendimento = $this->doAtendimento($c)->where('codigo', $codigo);
        $aPedido = $casa || ! empty($bloco['reenviar_video']);
        if ((clone $doAtendimento)->whereIn('situacao', ['pendente', 'reservado'])->exists() || (! $aPedido && $doAtendimento->exists())) {
            return null;
        }

        return SuporteTutorialEnvio::create(['conversa_id' => $c->id, 'pedido_id' => $pedido?->id, 'abertura_id' => $aberturaId,
            'sistema' => mb_substr((string) $t['sistema'], 0, 40), 'codigo' => $codigo, 'titulo' => mb_substr((string) $t['titulo'], 0, 160),
            'status_no_catalogo' => (string) $t['status'], 'a_pedido' => $aPedido, 'da_casa' => $casa, 'situacao' => 'pendente']);
    }

    /** Os envios do atendimento em curso: desde o último encerramento, a marca de SuporteConversa::fimDoAtendimentoAnterior. */
    private function doAtendimento(SuporteConversa $c)
    {
        $encerrou = SuporteAvaliacao::where('conversa_id', $c->id)->max('created_at');

        return SuporteTutorialEnvio::where('conversa_id', $c->id)->when($encerrou, fn ($q) => $q->where('created_at', '>', $encerrou));
    }

    /**
     * A linha que vai no fim da descrição do chamado (FR-021, research Decision 8). O resultado do envio
     * fica no registro daqui: a abertura vai à máquina antes de o vídeo sair.
     */
    public static function linhaDoChamado(string $codigo, string $titulo): string
    {
        return "Tutorial indicado: {$codigo} — {$titulo} (passo a passo e vídeo pelo WhatsApp).";
    }

    /** O que o cliente respondeu sobre o vídeo (FR-012): vale para o último enviado ainda sem desfecho. */
    public function desfecho(SuporteConversa $c, ?string $desfecho): ?SuporteTutorialEnvio
    {
        if (! in_array($desfecho, SuporteTutorialEnvio::DESFECHOS, true)) {
            return null;
        }
        $e = SuporteTutorialEnvio::where('conversa_id', $c->id)->where('situacao', 'enviado')->whereNull('desfecho')->orderByDesc('id')->first();
        $e?->update(['desfecho' => $desfecho, 'desfecho_em' => now()]);

        return $e;
    }

    /**
     * O desfecho para o registro (FR-011, SC-006): o que o cliente disse; "sem_retorno" quando o atendimento
     * encerrou depois do envio sem resposta sobre o vídeo; "aguardando" enquanto não encerrou. Calculado,
     * e não gravado, para não precisar de rotina agendada (research Decision 6). Vídeo que não saiu não tem.
     */
    public static function desfechoDe(SuporteTutorialEnvio $e): ?string
    {
        if ($e->situacao !== 'enviado') {
            return null;
        }
        if ($e->desfecho) {
            return $e->desfecho;
        }

        return SuporteAvaliacao::where('conversa_id', $e->conversa_id)->where('created_at', '>', $e->enviado_em ?? $e->created_at)->exists() ? 'sem_retorno' : 'aguardando';
    }

    /** Até 3 envios pendentes, reservados para esta máquina (contrato runner-tutoriais §3), como as aberturas. */
    public function reservar(string $maquina): Collection
    {
        return DB::transaction(function () use ($maquina) {
            $lista = SuporteTutorialEnvio::where('situacao', 'pendente')->orderBy('id')->lockForUpdate()->limit(3)->get();
            foreach ($lista as $e) {
                $e->update(['situacao' => 'reservado', 'maquina' => $maquina, 'reservado_em' => now()]);
            }

            return $lista;
        });
    }

    /**
     * O que a máquina fez com um envio reservado (contrato runner-tutoriais §4). Só o reservado passa, e a
     * releitura é com trava: o mesmo resultado mandado duas vezes (a máquina caiu e repetiu) dá null — 404
     * para ela — e nada sai de novo (FR-015). O Gestor tem a segunda camada, a chave tut-{id}.
     */
    public function registrarResultado(int $envioId, ?UploadedFile $arquivo, ?string $naoEnviado, CanalWhatsApp $canal): ?SuporteTutorialEnvio
    {
        return DB::transaction(function () use ($envioId, $arquivo, $naoEnviado, $canal) {
            $e = SuporteTutorialEnvio::with('conversa')->whereKey($envioId)->where('situacao', 'reservado')->lockForUpdate()->first();
            if (! $e) {
                return null;
            }
            $c = $e->conversa;
            // Uma pessoa pegou a conversa entre o texto e o vídeo: o Pedro não fala mais ali, nem para avisar.
            if ($c->situacao === 'gestor' || $c->comHumano()) {
                $e->update(['situacao' => 'nao_enviado', 'motivo' => 'a conversa saiu do Pedro antes do vídeo']);

                return $e;
            }
            if ($arquivo === null) {
                return $this->naoSaiu($e, 'nao_enviado', (string) $naoEnviado, $canal);
            }
            if (! $canal->viaGestor()) {
                return $this->naoSaiu($e, 'nao_enviado', 'sem o Gestor', $canal);
            }
            try {
                $wamid = $canal->enviarVideo($c, $arquivo, 'Vídeo: '.$e->titulo, 'tut-'.$e->id);
            } catch (ValidationException $erro) {
                $motivo = (string) collect($erro->errors())->flatten()->first();

                // Janela fechada: a frase também seria recusada, e ficaria como mensagem falha na conversa.
                return $this->naoSaiu($e, 'falhou', $motivo, $canal, $motivo !== CanalWhatsApp::motivoDoGestor('janela_fechada'));
            }
            // A conversa mostra o vídeo como texto, com código e título (FR-013): não há cópia para tocar.
            $m = $c->mensagens()->create(['wamid' => $wamid, 'direcao' => 'pedro', 'tipo' => 'tutorial', 'texto' => "[vídeo do tutorial {$e->codigo}] {$e->titulo}",
                'status' => 'enviada', 'enviada_em' => now()]);
            $c->update(['ultima_mensagem_em' => now()]);
            $e->update(['situacao' => 'enviado', 'motivo' => null, 'enviado_em' => now(), 'mensagem_id' => $m->id]);

            return $e;
        });
    }

    /** O vídeo não saiu: o registro diz por quê, e o cliente recebe a frase curta, se a janela ainda deixa (FR-014). */
    private function naoSaiu(SuporteTutorialEnvio $e, string $situacao, string $motivo, CanalWhatsApp $canal, bool $avisar = true): SuporteTutorialEnvio
    {
        $e->update(['situacao' => $situacao, 'motivo' => mb_substr($motivo !== '' ? $motivo : 'sem motivo', 0, 255)]);
        if ($avisar) {
            $this->avisar($e, $canal);
        }

        return $e;
    }

    private function avisar(SuporteTutorialEnvio $e, CanalWhatsApp $canal): void
    {
        $c = $e->conversa->fresh();
        // A recusa do Gestor ainda grava a mensagem como falha na conversa: se ela já não é do Pedro, nem tenta.
        if ($c->situacao === 'gestor' || $c->comHumano()) {
            return;
        }
        try {
            $canal->enviar($c, $e->da_casa ? sprintf(self::NAO_ENVIADO_A_CASA, $e->codigo, $e->fresh()->motivo ?: 'sem motivo', $e->sistema) : self::NAO_ENVIADO, 'pedro');
        } catch (ValidationException) {
            // Fora da janela, canal desligado, ou a conversa já não é do Pedro no Gestor: fica o registro.
        }
    }

    /**
     * Os prazos (research Decision 5), os mesmos das gravações no Gestor: pendente que nenhuma máquina
     * pegou vira "não enviado" e o cliente fica sabendo; reservado sem resultado vira falha SEM frase,
     * porque o vídeo pode ter saído antes de a máquina cair. A troca é condicional, como no
     * Pedro::desistir: quem perde a corrida para a máquina não mexe em nada.
     */
    public function vencidos(CanalWhatsApp $canal): int
    {
        $n = 0;
        $semMaquina = now()->subSeconds((int) config('services.suporte_pedro.reserva_segundos', 120));
        foreach (SuporteTutorialEnvio::with('conversa')->where('situacao', 'pendente')->where('created_at', '<', $semMaquina)->get() as $e) {
            if (SuporteTutorialEnvio::whereKey($e->id)->where('situacao', 'pendente')->update(['situacao' => 'nao_enviado', 'motivo' => self::SEM_MAQUINA, 'updated_at' => now()])) {
                $this->avisar($e, $canal);
                $n++;
            }
        }
        $semRetorno = now()->subMinutes(max(1, (int) config('services.suporte_pedro.gravacao_sem_retorno_minutos', 10)));
        $n += SuporteTutorialEnvio::where('situacao', 'reservado')->where('reservado_em', '<', $semRetorno)
            ->update(['situacao' => 'falhou', 'motivo' => self::SEM_RETORNO, 'updated_at' => now()]);

        return $n;
    }
}
