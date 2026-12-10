<?php

namespace App\Http\Controllers;

use App\Models\Chamada;
use App\Models\ChamadaParticipante;
use App\Services\AlfaRoom\LiveKit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * AlfaRoom, chamada: o lado do cliente. Abre pelo link, sem login e sem
 * instalar nada; a única coisa que se pede é o nome, que é como ele aparece
 * para quem atende. O código do link é a chave: vale enquanto a chamada está
 * aberta e para de dar passe no instante em que ela acaba.
 */
class ChamadaConvidadoController extends Controller
{
    public function show(string $codigo): View
    {
        $chamada = Chamada::where('codigo', $codigo)->first();

        return view('alfaroom.convidado', [
            'chamada' => $chamada,
            'aberta' => $chamada?->estaAberta() && LiveKit::configurado(),
        ]);
    }

    public function entrada(Request $request, string $codigo): JsonResponse
    {
        $chamada = Chamada::where('codigo', $codigo)->first();

        if (! $chamada || ! $chamada->estaAberta()) {
            return response()->json(['message' => 'Essa chamada já terminou. Peça um link novo a quem te atende.'], 410);
        }

        if (! LiveKit::configurado()) {
            return response()->json(['message' => 'A chamada está fora do ar agora. Avise quem te atende.'], 503);
        }

        $dados = $request->validate(['nome' => ['required', 'string', 'max:60']], [
            'nome.required' => 'Escreva seu nome para entrar.',
        ]);

        $nome = trim(strip_tags($dados['nome']));
        // Uma por entrada: o mesmo nome em dois aparelhos não derruba o primeiro.
        $identidade = 'c'.Str::lower(Str::random(10));

        ChamadaParticipante::create([
            'chamada_id' => $chamada->id,
            'nome' => $nome,
            'identidade' => $identidade,
            'entrou_em' => now(),
        ]);

        return response()->json([
            'url' => LiveKit::url(),
            'passe' => LiveKit::passe($chamada, $identidade, $nome, true),
        ]);
    }
}
