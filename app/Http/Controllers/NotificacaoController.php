<?php

namespace App\Http\Controllers;

use App\Models\Notificacao;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * O sino. Uma ação só: dar por lido.
 *
 * Não há rota de listagem porque o painel não é uma tela — ele é servido junto
 * de todas as outras, pelo `ComporSino`, e abre sem ida ao servidor. Uma rota
 * de listar existiria só para ser chamada por um endereço que ninguém digita.
 */
class NotificacaoController extends Controller
{
    /**
     * Abre o aviso: dá por lido e leva para a tela onde a coisa se resolve (Felipe,
     * 22/10/2026: "preciso clicar nelas para resolver"). Só o aviso da própria pessoa.
     * O endereço sai de `destino()`: a tarefa, e não o quadro inteiro (07/11/2026).
     */
    public function abrir(Request $request, int $notificacao)
    {
        $n = Notificacao::where('destinatario_id', $request->user()->id)->findOrFail($notificacao);
        if ($n->naoLida()) {
            $n->forceFill(['lida_em' => now()])->save();
        }

        return redirect($n->destino() ?? url('/'));
    }

    /** Marca UM aviso como lido, sem sair da tela (o botão de cada linha do sino). */
    public function marcarLida(Request $request, int $notificacao)
    {
        $n = Notificacao::where('destinatario_id', $request->user()->id)->findOrFail($notificacao);
        if ($n->naoLida()) {
            $n->forceFill(['lida_em' => now()])->save();
        }

        return response()->json(['nao_lidas' => Notificacao::naoLidasDe($request->user()->id)->count()]);
    }

    /**
     * Devolve UM aviso para "a tratar" — o Desfazer e o "Voltar a tratar" de
     * Acompanhamentos (07/11/2026). Tratar é um toque só, sem confirmação, e o
     * "Marcar lidas" do sino trata o painel inteiro de uma vez: sem volta, um
     * toque errado sumiria com o aviso de todas as listas.
     */
    public function marcarNaoLida(Request $request, int $notificacao)
    {
        Notificacao::where('destinatario_id', $request->user()->id)->findOrFail($notificacao)
            ->forceFill(['lida_em' => null])->save();

        return response()->json(['nao_lidas' => Notificacao::naoLidasDe($request->user()->id)->count()]);
    }

    /**
     * Marca lidas: o botão do cabeçalho, para o painel inteiro. Uma a uma é pelo botão
     * da linha ou abrindo o aviso.
     */
    /**
     * O contador do sino e o id da notificação mais recente — em JSON, leve.
     *
     * É o que o poll do shell busca a cada ~15s (60s com a aba escondida) para o sino se atualizar sozinho
     * sem recarregar a página. Duas coisas, e as duas importam: `nao_lidas` é o
     * número da bolinha; `ultimo_id` é como o navegador percebe que CHEGOU algo
     * novo — quando ele passa do que a página conhecia, o sino pulsa e o aviso
     * flutuante aparece. Sem o id, o poll saberia "há não lidas", mas não
     * "acabou de chegar", e um contador que já estava em 3 não alertaria de um
     * quarto aviso.
     *
     * Duas contagens rasas por chamada, sem carregar linha nenhuma: o poll é
     * frequente, e trazer as notificações aqui seria pagar o painel inteiro a
     * cada 15 segundos por uma bolinha.
     */
    public function resumo(Request $request)
    {
        $id = $request->user()->id;
        $ultima = Notificacao::where('destinatario_id', $id)->latest('id')->first();

        return response()->json([
            'nao_lidas' => Notificacao::naoLidasDe($id)->count(),
            'ultimo_id' => (int) ($ultima?->id ?? 0),
            // O maior id que toca som (#312). Separado do `ultimo_id` porque o
            // aviso mudo que chega DEPOIS de um sonoro não pode engolir o som:
            // o navegador toca quando ESTE passa do que a aba já conhecia.
            'ultimo_sonoro_id' => (int) Notificacao::where('destinatario_id', $id)->where('sonora', true)->max('id'),
            // A mais recente, já pronta para o card flutuante mostrar título e
            // prévia — em vez de só "N novas". O `tom` sai do mesmo mapa do
            // painel (`Notificacao::tom`), para o card não pintar o aviso de
            // uma cor e a lista de outra.
            'ultima' => $ultima ? [
                'titulo' => $ultima->titulo,
                'meta' => $ultima->meta,
                'tom' => $ultima->tom(),
            ] : null,
        ]);
    }

    /**
     * Liga ou desliga o som do sino — da CONTA, não do navegador (#312).
     *
     * Quem desliga no notebook não quer o som voltando no computador do
     * escritório. JSON porque o botão mora no painel do sino e não recarrega a
     * página: o shell já trocou o ícone e só precisa que o servidor guarde.
     */
    public function som(Request $request)
    {
        $dados = $request->validate(['ligado' => 'required|boolean']);

        $request->user()->forceFill(['aviso_sonoro' => (bool) $dados['ligado']])->save();

        return response()->json(['ligado' => (bool) $request->user()->aviso_sonoro]);
    }

    /** O tutorial das novidades já apareceu para esta pessoa (T-715). */
    public function tutorialVisto(Request $request)
    {
        $request->user()->forceFill(['tutorial_visto' => User::TUTORIAL])->save();

        return response()->noContent();
    }

    /**
     * A lista do painel, renderizada — o que o poll injeta quando algo chega.
     *
     * Devolve o MESMO partial que o painel usa na primeira carga, então a linha
     * é idêntica venha de onde vier. É HTML e não JSON de propósito: a marcação
     * (a barra da não lida, o tom por nível, o tempo relativo) já existe no
     * Blade, e reconstruí-la no navegador seria uma segunda cópia para
     * divergir.
     */
    public function lista(Request $request)
    {
        return view('layouts._notificacoes-lista', [
            'notificacoes' => Notificacao::where('destinatario_id', $request->user()->id)
                ->latest('id')->limit(12)->get(),
        ]);
    }

    public function marcarLidas(Request $request)
    {
        Notificacao::where('destinatario_id', $request->user()->id)
            ->whereNull('lida_em')
            ->update(['lida_em' => now()]);

        return back();
    }
}
