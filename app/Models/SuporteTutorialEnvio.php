<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Um vídeo tutorial que o Pedro decidiu mandar numa conversa (docs/specs/pedro-tutoriais-em-video).
 * O vídeo não mora aqui (FR-017): este é só o registro do envio, que a máquina do Pedro faz.
 */
class SuporteTutorialEnvio extends Model
{
    /** pendente → reservado (a máquina pegou) → enviado, falhou ou nao_enviado (data-model.md). */
    public const SITUACOES = ['pendente', 'reservado', 'enviado', 'falhou', 'nao_enviado'];

    /** O que a resposta do cliente diz do vídeo (FR-012). "Sem retorno" e "aguardando" são calculados. */
    public const DESFECHOS = ['resolveu', 'nao_resolveu'];

    protected $table = 'suporte_tutorial_envios';

    protected $fillable = ['conversa_id', 'pedido_id', 'abertura_id', 'sistema', 'codigo', 'titulo', 'status_no_catalogo', 'a_pedido', 'da_casa',
        'situacao', 'motivo', 'maquina', 'reservado_em', 'enviado_em', 'mensagem_id', 'desfecho', 'desfecho_em'];

    protected function casts(): array
    {
        return ['a_pedido' => 'boolean', 'da_casa' => 'boolean', 'reservado_em' => 'datetime', 'enviado_em' => 'datetime', 'desfecho_em' => 'datetime'];
    }

    public function conversa(): BelongsTo
    {
        return $this->belongsTo(SuporteConversa::class, 'conversa_id');
    }

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(SuportePedido::class, 'pedido_id');
    }

    public function abertura(): BelongsTo
    {
        return $this->belongsTo(SuporteGestorAbertura::class, 'abertura_id');
    }

    public function mensagem(): BelongsTo
    {
        return $this->belongsTo(SuporteMensagem::class, 'mensagem_id');
    }
}
