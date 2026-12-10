<?php

namespace App\Http\Controllers;

use App\Models\AcessoRemoto;
use App\Models\Cliente;
use App\Models\ClienteComputador;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * AlfaRoom, acesso remoto (decisão do dono em 10/12/2026): o número do RustDesk
 * de cada computador do cliente, o botão que abre o RustDesk já nele, e o
 * registro de quem acessou, qual cliente e quando. Substitui o AnyDesk.
 */
class AcessoRemotoController extends Controller
{
    public function index(Request $request): View
    {
        $this->soDaAlfa();

        $busca = trim((string) $request->query('q', ''));
        $digitos = preg_replace('/\D/', '', $busca);

        $computadores = ClienteComputador::query()
            ->with(['cliente.sistemas', 'ultimoAcesso.usuario'])
            ->whereHas('cliente')
            ->when($busca !== '', fn ($q) => $q->where(function ($q) use ($busca, $digitos) {
                $q->where('apelido', 'like', "%{$busca}%")
                    ->orWhereHas('cliente', fn ($c) => $c->where('nome', 'like', "%{$busca}%")
                        ->orWhere('nome_fantasia', 'like', "%{$busca}%")
                        ->orWhere('razao_social', 'like', "%{$busca}%"));
                if ($digitos !== '') {
                    $q->orWhere('rustdesk_id', 'like', "%{$digitos}%");
                }
            }))
            ->get()
            // Pelo nome que a tela mostra; em SQL o nome de exibição não existe.
            ->sortBy(fn (ClienteComputador $c) => mb_strtolower($c->cliente->nome_exibicao.' '.$c->apelido))
            ->values();

        $hoje = AcessoRemoto::with(['usuario', 'cliente'])
            ->where(fn ($q) => $q->whereDate('iniciado_em', today())->orWhereNull('encerrado_em'))
            ->orderByDesc('iniciado_em')
            ->get();

        return view('alfaroom.acesso-remoto', [
            'computadores' => $computadores,
            'busca' => $busca,
            'registro' => $hoje,
            'numeros' => [
                'hoje' => $hoje->filter(fn ($a) => $a->iniciado_em->isToday())->count(),
                'andamento' => $hoje->filter->estaAberto()->count(),
                'clientes' => ClienteComputador::whereHas('cliente')->distinct()->count('cliente_id'),
            ],
            'clientes' => Cliente::where('ativo', true)->orderBy('nome')->get(['id', 'nome', 'nome_fantasia', 'razao_social', 'tipo_pessoa']),
            'podeIncluir' => $request->user()->canPermissao('acesso_remoto', 'incluir'),
            'podeEditar' => $request->user()->canPermissao('acesso_remoto', 'editar'),
            'podeExcluir' => $request->user()->canPermissao('acesso_remoto', 'excluir'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->soDaAlfa();

        $request->merge(['rustdesk_id' => preg_replace('/\D/', '', (string) $request->input('rustdesk_id'))]);

        $dados = $request->validate([
            'cliente_id' => ['required', Rule::exists('clientes', 'id')->whereNull('deleted_at')],
            'apelido' => ['required', 'string', 'max:60'],
            'rustdesk_id' => ['required', 'digits_between:6,12', Rule::unique('cliente_computadores', 'rustdesk_id')],
        ], [
            'rustdesk_id.unique' => 'Este número do RustDesk já está cadastrado em outro computador.',
            'rustdesk_id.digits_between' => 'O número do RustDesk tem de 6 a 12 dígitos.',
        ], ['rustdesk_id' => 'número do RustDesk', 'cliente_id' => 'cliente']);

        $computador = ClienteComputador::create($dados + ['criado_por_id' => $request->user()->id]);

        return back()->with('status', "RustDesk de {$computador->cliente->nome_exibicao} ({$computador->apelido}) cadastrado.");
    }

    public function update(Request $request, ClienteComputador $computador): RedirectResponse
    {
        $this->soDaAlfa();

        $request->merge(['rustdesk_id' => preg_replace('/\D/', '', (string) $request->input('rustdesk_id'))]);

        $dados = $request->validate([
            'apelido' => ['required', 'string', 'max:60'],
            'rustdesk_id' => ['required', 'digits_between:6,12', Rule::unique('cliente_computadores', 'rustdesk_id')->ignore($computador->id)],
        ], [
            'rustdesk_id.unique' => 'Este número do RustDesk já está cadastrado em outro computador.',
            'rustdesk_id.digits_between' => 'O número do RustDesk tem de 6 a 12 dígitos.',
        ], ['rustdesk_id' => 'número do RustDesk']);

        $computador->update($dados);

        return back()->with('status', 'Computador atualizado.');
    }

    public function destroy(ClienteComputador $computador): RedirectResponse
    {
        $this->soDaAlfa();

        $computador->delete();

        return back()->with('status', "Computador \"{$computador->apelido}\" removido. Os acessos já feitos continuam no registro.");
    }

    /**
     * Registra o acesso e manda a tela abrir o RustDesk. A abertura sai na volta
     * (o `abrir_rustdesk` da sessão), e não por JavaScript antes do envio: assim
     * não existe acesso aberto sem registro, e a lista já volta atualizada.
     */
    public function acessar(Request $request, ClienteComputador $computador): RedirectResponse|JsonResponse
    {
        $this->soDaAlfa();

        abort_unless($computador->cliente()->exists(), 404);

        $acesso = AcessoRemoto::iniciar($computador, $request->user());
        $mensagem = "Abrindo o RustDesk em {$computador->cliente->nome_exibicao} ({$computador->apelido}, {$computador->numero_legivel}). Ao terminar, clique em Encerrar.";

        // De dentro da chamada: recarregar a página derrubaria a chamada, então
        // a sala pede por fetch e abre o RustDesk ela mesma.
        if ($request->expectsJson()) {
            return response()->json([
                'url' => $computador->enderecoRustdesk(),
                'mensagem' => $mensagem,
                'encerrar' => route('alfaroom.acessos.encerrar', $acesso),
            ]);
        }

        return back()
            ->with('abrir_rustdesk', $computador->enderecoRustdesk())
            ->with('status', $mensagem);
    }

    public function encerrar(Request $request, AcessoRemoto $acesso): RedirectResponse|JsonResponse
    {
        $this->soDaAlfa();

        if ($acesso->estaAberto()) {
            $acesso->update(['encerrado_em' => now()]);
        }

        if ($request->expectsJson()) {
            return response()->json(['mensagem' => 'Acesso encerrado.']);
        }

        return back()->with('status', 'Acesso encerrado.');
    }

    /**
     * Entrar no computador do cliente é operação da Alfa: usuário de revenda não
     * passa, mesmo com perfil administrativo (o mesmo critério do `matriz` no menu).
     */
    private function soDaAlfa(): void
    {
        abort_if(auth()->user()->temEscopoDeRevenda(), 403);
    }
}
