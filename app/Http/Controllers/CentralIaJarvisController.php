<?php

namespace App\Http\Controllers;

use App\Models\CentralIaTarefa;
use App\Services\CentralIa\PedidosDoJarvis;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A entrada do JARVIS na Central (docs/specs/central-ia-jarvis): ver `routes/central-ia-jarvis.php`. */
class CentralIaJarvisController extends Controller
{
    public function __construct(private PedidosDoJarvis $pedidos) {}

    public function assuntos(Request $request): JsonResponse
    {
        return $this->semCache([
            'assuntos' => $this->pedidos->assuntos($request->user())->map(fn (CentralIaTarefa $t) => ['id' => $t->id, 'titulo' => $t->titulo])->values(),
            'maquina_online' => $this->pedidos->maquinaOnline($request->user()),
        ]);
    }

    public function pedir(Request $request): JsonResponse
    {
        $dados = $request->validate([
            'assunto_id' => ['required', 'integer'],
            'texto' => ['required', 'string', 'max:'.config('central_ia.max_texto')],
            'client_id' => ['required', 'uuid'],
            'resposta_de' => ['nullable', 'uuid', 'different:client_id'],
        ]);
        [, $nova] = $this->pedidos->pedir($request->user(), (int) $dados['assunto_id'], $dados['texto'], $dados['client_id'], $dados['resposta_de'] ?? null);

        return $this->semCache(['client_id' => $dados['client_id'], 'maquina_online' => $this->pedidos->maquinaOnline($request->user())], $nova ? 201 : 200);
    }

    public function situacao(Request $request, string $cliente): JsonResponse
    {
        return $this->semCache($this->pedidos->situacao($request->user(), $cliente) + ['maquina_online' => $this->pedidos->maquinaOnline($request->user())]);
    }

    private function semCache(array $dados, int $status = 200): JsonResponse
    {
        return response()->json($dados, $status)->header('Cache-Control', 'no-store, private');
    }
}
