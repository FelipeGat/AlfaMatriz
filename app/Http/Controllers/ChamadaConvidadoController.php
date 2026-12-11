<?php

namespace App\Http\Controllers;

use App\Models\Chamada;
use App\Models\ChamadaParticipante;
use App\Models\Notificacao;
use App\Services\AlfaRoom\LiveKit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Room, o lado do cliente. Abre pelo link, sem login e sem instalar nada; a
 * única coisa que se pede é o nome, que é como ele aparece para quem atende.
 * O código do link é a chave: vale enquanto a sala está aberta e para de dar
 * passe no instante em que ela acaba. As salas da equipe não têm esta porta.
 *
 * Antes de entrar, o cliente vê quem vai atender e se essa pessoa já está na
 * sala (`estado`); dentro, se ela ainda não chegou, vê o "aguardando" e o
 * recado dela. E quem atende fica sabendo que ele chegou (o sino).
 */
class ChamadaConvidadoController extends Controller
{
    public function show(string $codigo): View
    {
        $chamada = $this->daPorta($codigo);

        return view('alfaroom.convidado', [
            'chamada' => $chamada,
            'aberta' => $chamada?->estaAberta() && LiveKit::configurado(),
            'atendente' => $chamada?->criadaPor?->name,
        ]);
    }

    /** O que a tela de antes de entrar mostra: se quem atende já está lá. */
    public function estado(string $codigo): JsonResponse
    {
        $chamada = $this->daPorta($codigo);

        if (! $chamada || ! $chamada->estaAberta()) {
            return response()->json(['aberta' => false]);
        }

        return response()->json($this->situacao($chamada) + ['aberta' => true]);
    }

    public function entrada(Request $request, string $codigo): JsonResponse
    {
        $chamada = $this->daPorta($codigo);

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

        $jaDentro = $chamada->presentes()->get();
        [, $chave] = ChamadaParticipante::abrir($chamada, null, $nome, $identidade);
        $this->avisarQuemAtende($chamada, $nome, $jaDentro);

        return response()->json([
            'url' => LiveKit::url(),
            'passe' => LiveKit::passe($chamada, $identidade, $nome, true),
            'chave' => $chave,
        ]);
    }

    /** "Continuo na sala" / "saí", do navegador do cliente. Devolve o recado de quem atende. */
    public function presenca(Request $request, string $codigo): JsonResponse
    {
        $chamada = $this->daPorta($codigo);
        $p = $chamada ? ChamadaParticipante::daChave($chamada, $request->input('chave')) : null;

        if (! $p) {
            return response()->json(['message' => 'Entrada não encontrada.'], 404);
        }

        $p->sinal($request->boolean('saindo'));

        return response()->json($this->situacao($chamada));
    }

    private function situacao(Chamada $chamada): array
    {
        return [
            'equipe_dentro' => $chamada->presentes()->whereNotNull('user_id')->exists(),
            'recado' => $chamada->recadoAtual(),
        ];
    }

    /**
     * O cliente chegou e ninguém da Alfa está na sala: avisa quem criou, pelo
     * sino, com som (dono, 10/12/2026). Só o primeiro a chegar avisa — o
     * segundo cliente, ou o mesmo voltando, não repete o toque. O card
     * flutuante não volta por isto: ele saiu do Matriz em 03/12/2026 a pedido
     * do dono; o aviso é o sino pulsando, o som e a lista de Salas.
     */
    private function avisarQuemAtende(Chamada $chamada, string $nome, $jaDentro): void
    {
        if ($jaDentro->isNotEmpty()) {
            return;
        }

        Notificacao::avisar($chamada->criada_por_id, null, [
            'tipo' => 'room',
            'nivel' => 'atencao',
            'sonora' => true,
            'icone' => 'video-camera',
            'titulo' => Notificacao::caber($nome.' entrou e está esperando'),
            'meta' => Notificacao::caber($chamada->titulo().' · '.$chamada->rotuloTipo()),
            'rota' => route('alfaroom.chamadas.sala', ['chamada' => $chamada, 'entrar' => 1]),
        ]);
    }

    /** A sala pelo código do link; as da equipe não abrem por fora. */
    private function daPorta(string $codigo): ?Chamada
    {
        return Chamada::comClientes()->where('codigo', $codigo)->first();
    }
}
