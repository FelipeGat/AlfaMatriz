<?php

namespace App\Http\Controllers;

use App\Models\Chamada;
use App\Models\ChamadaParticipante;
use App\Models\Cliente;
use App\Services\AlfaRoom\LiveKit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * AlfaRoom, chamada (10/12/2026): o lado da Alfa. Gera o link que vai ao
 * cliente pelo WhatsApp, abre a sala e encerra. O lado do cliente, sem login,
 * é o {@see ChamadaConvidadoController}.
 */
class ChamadaController extends Controller
{
    public function index(Request $request): View
    {
        $this->soDaAlfa();

        $chamadas = Chamada::with(['cliente', 'participantes'])
            ->where(fn ($q) => $q->whereDate('iniciada_em', today())->orWhereNull('encerrada_em'))
            ->orderByRaw('encerrada_em is not null')
            ->orderByDesc('iniciada_em')
            ->get();

        $nova = session('chamada_nova')
            ? Chamada::with('cliente.telefones')->where('codigo', session('chamada_nova'))->first()
            : null;

        return view('alfaroom.chamadas', [
            'chamadas' => $chamadas,
            'nova' => $nova,
            'whatsapp' => $nova ? self::whatsapp($nova) : null,
            'configurado' => LiveKit::configurado(),
            'clientes' => Cliente::where('ativo', true)->orderBy('nome')->get(['id', 'nome', 'nome_fantasia', 'razao_social', 'tipo_pessoa']),
            'podeIncluir' => $request->user()->canPermissao('chamadas', 'incluir'),
        ]);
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
            'abrir_acesso' => (bool) ($dados['abrir_acesso'] ?? false),
            'criada_por_id' => $request->user()->id,
            'iniciada_em' => now(),
        ]);

        return redirect()->route('alfaroom.chamadas')->with('chamada_nova', $chamada->codigo);
    }

    public function sala(Request $request, Chamada $chamada): View|RedirectResponse
    {
        $this->soDaAlfa();

        if (! $chamada->estaAberta()) {
            return redirect()->route('alfaroom.chamadas')->with('status', 'Essa chamada já foi encerrada.');
        }

        $chamada->load('cliente.computadores', 'cliente.telefones');
        $usuario = $request->user();
        $computadores = $usuario->canPermissao('acesso_remoto', 'editar')
            ? ($chamada->cliente?->computadores ?? collect())
            : collect();

        return view('alfaroom.sala', [
            'chamada' => $chamada,
            'computadores' => $computadores,
            'whatsapp' => self::whatsapp($chamada),
            'podeEncerrar' => $usuario->canPermissao('chamadas', 'editar'),
            'configurado' => LiveKit::configurado(),
        ]);
    }

    /** O passe de quem é da Alfa. Registra a entrada: é o que fica da chamada. */
    public function entrada(Request $request, Chamada $chamada): JsonResponse
    {
        $this->soDaAlfa();

        if (! $chamada->estaAberta()) {
            return response()->json(['message' => 'Essa chamada já foi encerrada.'], 410);
        }

        if (! LiveKit::configurado()) {
            return response()->json(['message' => 'O servidor de chamada ainda não está configurado.'], 503);
        }

        $usuario = $request->user();
        $identidade = 'u'.$usuario->id;

        ChamadaParticipante::create([
            'chamada_id' => $chamada->id,
            'user_id' => $usuario->id,
            'nome' => mb_substr($usuario->name, 0, 60),
            'identidade' => $identidade,
            'entrou_em' => now(),
        ]);

        return response()->json([
            'url' => LiveKit::url(),
            'passe' => LiveKit::passe($chamada, $identidade, $usuario->name, false),
        ]);
    }

    public function encerrar(Chamada $chamada): RedirectResponse
    {
        $this->soDaAlfa();

        if ($chamada->estaAberta()) {
            $chamada->update(['encerrada_em' => now()]);
            LiveKit::encerrarSala($chamada);
        }

        return redirect()->route('alfaroom.chamadas')->with('status', 'Chamada encerrada. O link não abre mais.');
    }

    /**
     * "Enviar no WhatsApp": a conversa com o cliente já com o link escrito. Com
     * o telefone principal do cadastro, abre direto nele; sem, o WhatsApp
     * pergunta para quem mandar.
     */
    public static function whatsapp(Chamada $chamada): string
    {
        $texto = "Olá! Para a chamada com a Alfa, abra este link no navegador: {$chamada->link()}";
        $fone = preg_replace('/\D/', '', (string) $chamada->cliente?->telefonePrincipal()?->telefone);

        if (in_array(strlen($fone), [10, 11], true)) {
            $fone = '55'.$fone;
        }

        return 'https://wa.me/'.(strlen($fone) >= 12 ? $fone : '').'?text='.rawurlencode($texto);
    }

    /** Mesmo critério do acesso remoto: chamar cliente é operação da Alfa, não de revenda. */
    private function soDaAlfa(): void
    {
        abort_if(auth()->user()->temEscopoDeRevenda(), 403);
    }
}
