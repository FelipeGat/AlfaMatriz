<?php

namespace App\Http\Controllers;

use App\Models\Chamada;
use App\Models\ChamadaParticipante;
use App\Models\Cliente;
use App\Models\SuporteConversa;
use App\Models\User;
use App\Services\AlfaRoom\LiveKit;
use App\Services\Suporte\CanalWhatsApp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Room (ex-AlfaRoom), o lado da Alfa: as salas da equipe, a sala com cliente
 * (criar e já entrar), quem está dentro agora, o convite e o fim. O lado do
 * cliente, sem login, é o {@see ChamadaConvidadoController}.
 *
 * Segunda rodada (dono, 10/12/2026: "quando a pessoa aceita o convite não dá
 * para saber se já entrou ou não"): cada navegador dá sinal a cada 20 s
 * (`presenca`), e a lista, o aviso no sino e a tela do cliente leem daí.
 */
class ChamadaController extends Controller
{
    public function index(Request $request): View
    {
        $this->soDaAlfa();

        return view('alfaroom.chamadas', $this->agoraDados($request->user()) + [
            'configurado' => LiveKit::configurado(),
            'clientes' => Cliente::where('ativo', true)->orderBy('nome')->get(['id', 'nome', 'nome_fantasia', 'razao_social', 'tipo_pessoa']),
            'podeIncluir' => $request->user()->canPermissao('chamadas', 'incluir'),
        ]);
    }

    /** O pedaço "ao vivo" da tela de Salas, que ela busca a cada 10 s. */
    public function agora(Request $request): View
    {
        $this->soDaAlfa();

        return view('alfaroom._agora', $this->agoraDados($request->user()));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->soDaAlfa();

        $dados = $request->validate([
            'cliente_id' => ['required', Rule::exists('clientes', 'id')->whereNull('deleted_at')],
            'tipo' => ['required', Rule::in(array_keys(Chamada::TIPOS))],
            'abrir_acesso' => ['nullable', 'boolean'],
        ], [], ['cliente_id' => 'cliente']);

        $chamada = Chamada::create([
            'codigo' => Chamada::novoCodigo(),
            'cliente_id' => $dados['cliente_id'],
            'tipo' => $dados['tipo'],
            // O acesso remoto anda com o suporte; nos outros tipos não há cartão dele.
            'abrir_acesso' => $dados['tipo'] === 'suporte' && (bool) ($dados['abrir_acesso'] ?? false),
            'criada_por_id' => $request->user()->id,
            'iniciada_em' => now(),
        ]);

        // "Criar e entrar": quem atende chega antes do cliente, e o convite sai de dentro da sala.
        return redirect()->route('alfaroom.chamadas.sala', ['chamada' => $chamada, 'entrar' => 1]);
    }

    /** A sala fixa da equipe, criada no primeiro clique. */
    public function fixa(Request $request, string $fixa): RedirectResponse
    {
        $this->soDaAlfa();

        return redirect()->route('alfaroom.chamadas.sala', ['chamada' => Chamada::fixa($fixa, $request->user()), 'entrar' => 1]);
    }

    public function sala(Request $request, Chamada $chamada): View|RedirectResponse
    {
        $this->soDaAlfa();

        if (! $chamada->estaAberta()) {
            return redirect()->route('alfaroom.chamadas')->with('status', 'Essa sala já foi encerrada.');
        }

        $chamada->load('cliente.computadores', 'cliente.telefones');
        $usuario = $request->user();
        $computadores = $chamada->tipo === 'suporte' && $usuario->canPermissao('acesso_remoto', 'editar')
            ? ($chamada->cliente?->computadores ?? collect())
            : collect();

        return view('alfaroom.sala', [
            'chamada' => $chamada,
            'computadores' => $computadores,
            'whatsapp' => $chamada->ehFixa() ? null : self::whatsapp($chamada),
            'conversa' => $this->conversaDoSuporte($chamada, $usuario),
            'podeEncerrar' => ! $chamada->ehFixa() && $usuario->canPermissao('chamadas', 'editar'),
            'configurado' => LiveKit::configurado(),
            'entrarJa' => $request->boolean('entrar'),
        ]);
    }

    /** O passe de quem é da Alfa. Registra a entrada: é o que fica da sala. */
    public function entrada(Request $request, Chamada $chamada): JsonResponse
    {
        $this->soDaAlfa();

        if (! $chamada->estaAberta()) {
            return response()->json(['message' => 'Essa sala já foi encerrada.'], 410);
        }

        if (! LiveKit::configurado()) {
            return response()->json(['message' => 'O servidor de chamada ainda não está configurado.'], 503);
        }

        $usuario = $request->user();
        $identidade = 'u'.$usuario->id;
        [, $chave] = ChamadaParticipante::abrir($chamada, $usuario, $usuario->name, $identidade);

        return response()->json([
            'url' => LiveKit::url(),
            'passe' => LiveKit::passe($chamada, $identidade, $usuario->name, false),
            'chave' => $chave,
        ]);
    }

    /** "Continuo na sala" / "saí", do navegador de quem atende. */
    public function presenca(Request $request, Chamada $chamada): JsonResponse
    {
        $this->soDaAlfa();

        $p = ChamadaParticipante::daChave($chamada, $request->input('chave'));
        abort_if(! $p || $p->user_id !== $request->user()->id, 404);
        $p->sinal($request->boolean('saindo'));

        return response()->json(['ok' => true]);
    }

    /** "Avisar que já vou": aparece na tela de espera do cliente. */
    public function recado(Request $request, Chamada $chamada): RedirectResponse
    {
        $this->soDaAlfa();
        abort_if($chamada->ehFixa() || ! $chamada->estaAberta(), 404);

        $primeiro = strtok(trim($request->user()->name), ' ') ?: $request->user()->name;
        $chamada->update(['recado' => mb_substr($primeiro.': “Já vou, um minuto.”', 0, 160), 'recado_em' => now()]);

        return back()->with('status', 'Avisado: o cliente vê que você já vai entrar.');
    }

    /**
     * O convite pelo número de suporte, na conversa que o cliente já tem com
     * ele (dono, 10/12/2026). Fica registrado na conversa como qualquer
     * resposta. Fora da janela de 24 h o WhatsApp oficial só aceita modelo
     * aprovado: aí a tela oferece o WhatsApp de quem atende, como antes.
     */
    public function convidarPeloSuporte(Request $request, Chamada $chamada, CanalWhatsApp $canal): JsonResponse
    {
        $this->soDaAlfa();
        abort_if($chamada->ehFixa() || ! $chamada->estaAberta(), 404);

        $conversa = $this->conversaDoSuporte($chamada, $request->user());
        if (! $conversa || ! $conversa->janelaAberta()) {
            return response()->json(['message' => 'Este cliente não escreveu no WhatsApp do suporte nas últimas 24 h. Use o seu WhatsApp.'], 422);
        }

        try {
            $canal->enviar($conversa, self::textoDoConvite($chamada), 'humano_matriz', $request->user());
        } catch (ValidationException $e) {
            return response()->json(['message' => (string) collect($e->errors())->flatten()->first()], 422);
        }

        // Como responder pela tela do Suporte: quem mandou fica com a conversa, e o Pedro não fala por cima.
        $conversa->update(['situacao' => 'humano', 'humano_id' => $request->user()->id, 'humano_ate' => now()->addHours(SuporteConversa::HUMANO_HORAS)]);

        return response()->json(['message' => 'Convite enviado pelo WhatsApp do suporte.']);
    }

    public function encerrar(Chamada $chamada): RedirectResponse
    {
        $this->soDaAlfa();

        if ($chamada->ehFixa()) {
            return redirect()->route('alfaroom.chamadas')->withErrors(['sala' => 'As salas da equipe ficam sempre abertas.']);
        }

        if ($chamada->estaAberta()) {
            $chamada->update(['encerrada_em' => now()]);
            $chamada->participantes()->whereNull('saiu_em')->update(['saiu_em' => now()]);
            LiveKit::encerrarSala($chamada);
        }

        return redirect()->route('alfaroom.chamadas')->with('status', 'Sala encerrada. O link não abre mais.');
    }

    public static function textoDoConvite(Chamada $chamada): string
    {
        return "Olá! Para a chamada com a Alfa, abra este link no navegador: {$chamada->link()}";
    }

    /**
     * "Enviar no meu WhatsApp": a conversa com o cliente já com o link escrito.
     * Com o telefone principal do cadastro, abre direto nele; sem, o WhatsApp
     * pergunta para quem mandar.
     */
    public static function whatsapp(Chamada $chamada): string
    {
        $fone = preg_replace('/\D/', '', (string) $chamada->cliente?->telefonePrincipal()?->telefone);

        if (in_array(strlen($fone), [10, 11], true)) {
            $fone = '55'.$fone;
        }

        return 'https://wa.me/'.(strlen($fone) >= 12 ? $fone : '').'?text='.rawurlencode(self::textoDoConvite($chamada));
    }

    /** As salas da equipe e as de clientes (de hoje ou ainda abertas), com quem está dentro agora. */
    private function agoraDados(User $usuario): array
    {
        $fixas = collect(array_keys(Chamada::FIXAS))
            ->map(fn ($k) => Chamada::fixa($k, $usuario)->load('presentes'));

        $chamadas = Chamada::comClientes()->with(['cliente', 'participantes', 'presentes'])
            ->where(fn ($q) => $q->whereDate('iniciada_em', today())->orWhereNull('encerrada_em'))
            ->orderByRaw('encerrada_em is not null')
            ->orderByDesc('iniciada_em')
            ->get();

        return ['fixas' => $fixas, 'chamadas' => $chamadas];
    }

    /** A conversa do cliente no WhatsApp do suporte, para quem pode responder por ele. */
    private function conversaDoSuporte(Chamada $chamada, User $usuario): ?SuporteConversa
    {
        if ($chamada->ehFixa() || ! $chamada->cliente_id
            || ! $usuario->canPermissao('suporte', 'editar')
            || ! app(CanalWhatsApp::class)->configurado()) {
            return null;
        }

        return SuporteConversa::where('cliente_id', $chamada->cliente_id)
            ->orderByDesc('ultima_entrada_em')
            ->first();
    }

    /** Mesmo critério do acesso remoto: chamar cliente é operação da Alfa, não de revenda. */
    private function soDaAlfa(): void
    {
        abort_if(auth()->user()->temEscopoDeRevenda(), 403);
    }
}
