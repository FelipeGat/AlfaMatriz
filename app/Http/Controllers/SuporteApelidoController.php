<?php

namespace App\Http\Controllers;

use App\Models\Auditoria;
use App\Models\SuporteClienteApelido;
use App\Services\Suporte\AcessoInterno;
use App\Services\Suporte\DiretorioGestor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Suporte › Apelidos (docs/specs/apelido-de-cliente): o nome pelo qual o cliente é chamado e o cadastro não
 * tem. Quem tem `suporte` vê; só quem administra o Pedro muda, como a lista de acesso interno: um apelido
 * errado faz o Pedro confirmar o cliente errado.
 */
class SuporteApelidoController extends Controller
{
    public function index(Request $request, DiretorioGestor $diretorio): View
    {
        return view('suporte.apelidos', [
            'apelidos' => SuporteClienteApelido::orderBy('gestor_cliente_id')->orderBy('apelido')->get()
                ->map(fn ($a) => ['modelo' => $a, 'cliente' => $diretorio->cliente((int) $a->gestor_cliente_id)]),
            'podeEditar' => AcessoInterno::administra($request->user()),
        ]);
    }

    public function criar(Request $request, DiretorioGestor $diretorio): RedirectResponse
    {
        abort_unless(AcessoInterno::administra($request->user()), 403);
        $d = $this->validar($request, $diretorio);
        $a = SuporteClienteApelido::create($d);
        Auditoria::registrar(recurso: 'suporte', acao: 'criou', descricao: "Apelido de cliente do Pedro: {$a->apelido}", alteracoes: ['apelido' => ['de' => null, 'para' => $d]]);

        return back()->with('status', 'Apelido salvo: vale a partir da próxima mensagem.');
    }

    public function salvar(Request $request, SuporteClienteApelido $apelido, DiretorioGestor $diretorio): RedirectResponse
    {
        abort_unless(AcessoInterno::administra($request->user()), 403);
        $antes = $apelido->only(['gestor_cliente_id', 'apelido', 'complemento']);
        $apelido->update($this->validar($request, $diretorio, $apelido));
        Auditoria::registrar(recurso: 'suporte', acao: 'alterou', descricao: "Apelido de cliente do Pedro: {$apelido->apelido}",
            alteracoes: ['apelido' => ['de' => $antes, 'para' => $apelido->only(['gestor_cliente_id', 'apelido', 'complemento'])]]);

        return back()->with('status', 'Apelido salvo.');
    }

    public function apagar(Request $request, SuporteClienteApelido $apelido): RedirectResponse
    {
        abort_unless(AcessoInterno::administra($request->user()), 403);
        Auditoria::registrar(recurso: 'suporte', acao: 'apagou', descricao: "Apelido de cliente do Pedro: {$apelido->apelido}",
            alteracoes: ['apelido' => ['de' => $apelido->only(['gestor_cliente_id', 'apelido', 'complemento']), 'para' => null]]);
        $apelido->delete();

        return back()->with('status', 'Apelido apagado.');
    }

    /** @return array{gestor_cliente_id: int, apelido: string, complemento: ?string} */
    private function validar(Request $request, DiretorioGestor $diretorio, ?SuporteClienteApelido $atual = null): array
    {
        $d = $request->validate([
            'gestor_cliente_id' => ['required', 'integer', 'min:1'],
            'apelido' => ['required', 'string', 'max:120'],
            'complemento' => ['nullable', 'string', 'max:120'],
        ]);
        abort_unless($diretorio->cliente((int) $d['gestor_cliente_id']), 422, 'Esse cliente não está no retrato do Gestor.');
        // A chave única já recusa no banco; aqui a frase é a que a tela mostra.
        $existe = SuporteClienteApelido::where('apelido_chave', SuporteClienteApelido::chave($d['apelido']))->when($atual, fn ($q) => $q->whereKeyNot($atual->id))->exists();
        if ($existe) {
            throw \Illuminate\Validation\ValidationException::withMessages(['apelido' => 'Esse apelido já existe: o mesmo texto não pode apontar para dois clientes.']);
        }

        return ['gestor_cliente_id' => (int) $d['gestor_cliente_id'], 'apelido' => trim($d['apelido']), 'complemento' => filled($d['complemento'] ?? null) ? trim($d['complemento']) : null];
    }
}
