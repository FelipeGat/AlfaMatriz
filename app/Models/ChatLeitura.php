<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Até onde uma pessoa recebeu e leu a conversa de uma tarefa (T-715).
 *
 * É o que o chat usa para o "N novas" e para os tiques de quem escreveu. Sem
 * auditoria: é estado de leitura, e auditar cada vez que alguém abre uma
 * conversa encheria o histórico de ruído.
 */
class ChatLeitura extends Model
{
    protected $table = 'chat_leituras';

    protected $fillable = ['user_id', 'tarefa_id', 'entregue_ate_id', 'lido_ate_id'];
}
