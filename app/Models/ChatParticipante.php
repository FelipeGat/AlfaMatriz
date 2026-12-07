<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Pessoa chamada para a conversa de uma tarefa (T-715), além de quem já é dela
 * pela tarefa (quem abriu, responsável, validador, perguntado).
 *
 * Sem auditoria: é convite de conversa, não mudança da tarefa.
 */
class ChatParticipante extends Model
{
    protected $table = 'chat_participantes';

    protected $fillable = ['tarefa_id', 'user_id', 'adicionado_por_id'];
}
