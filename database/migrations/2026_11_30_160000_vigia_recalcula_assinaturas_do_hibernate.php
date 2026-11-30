<?php

use App\Services\Vigia\AssinaturaDeErro;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * T-698: a assinatura passou a guardar o código do "SQL Error: N, SQLState: S"
 * do Hibernate. Sem recalcular as linhas já gravadas, a próxima ocorrência de
 * cada uma chegaria com hash novo e abriria "Erro novo" no quadro, solta da
 * tarefa que já cuida dela (decisão do Rossini, 30/11/2026: recalcular).
 *
 * O recálculo parte da mensagem guardada, que é a da PRIMEIRA ocorrência: a
 * linha do AlfaJornada que juntava 1452 e 1062 fica como o 1452, ligada à
 * T-695 de lá; o próximo 1062 abre tarefa própria, como devia ter sido.
 *
 * Só linhas desse formato: as do Laravel ("SQLSTATE[23000]: …") não mudam de
 * assinatura com a regra nova, e mexer nelas não teria efeito.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->recalcular(fn (object $erro) => new AssinaturaDeErro($erro->mensagem, $erro->excecao, $erro->trecho));
    }

    /**
     * Volta ao padrão antigo, com os códigos trocados por {n}, e ao hash que a
     * regra antiga dava: o código da versão anterior volta a achar as linhas.
     */
    public function down(): void
    {
        $this->recalcular(function (object $erro) {
            $nova = new AssinaturaDeErro($erro->mensagem, $erro->excecao, $erro->trecho);
            $padrao = preg_replace('/\d+/', '{n}', $nova->padrao);

            return (object) [
                'padrao' => $padrao,
                'hash' => hash('sha256', implode("\n", [$nova->excecao ?? '', $padrao, $nova->quadro ?? ''])),
            ];
        });
    }

    private function recalcular(callable $assinatura): void
    {
        DB::table('vigia_erros')
            ->where('mensagem', 'like', '%SQL Error:%SQLState:%')
            ->orderBy('id')
            ->get(['id', 'sistema_id', 'ambiente', 'mensagem', 'excecao', 'trecho'])
            ->each(function (object $erro) use ($assinatura) {
                $nova = $assinatura($erro);

                // Duas linhas que a regra nova junta (ou a antiga, na volta):
                // a segunda fica como está, em vez de esbarrar no índice único.
                $ocupada = DB::table('vigia_erros')
                    ->where('sistema_id', $erro->sistema_id)
                    ->where('ambiente', $erro->ambiente)
                    ->where('assinatura', $nova->hash)
                    ->where('id', '!=', $erro->id)
                    ->exists();

                if (! $ocupada) {
                    DB::table('vigia_erros')->where('id', $erro->id)
                        ->update(['assinatura' => $nova->hash, 'padrao' => mb_substr($nova->padrao, 0, 500)]);
                }
            });
    }
};
