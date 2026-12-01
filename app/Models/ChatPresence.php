<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Último sinal de "painel aberto" de um usuário, usado pelo chat para saber quem está online.
 */
class ChatPresence extends Model
{
    // O painel manda sinal a cada 25 s, mas Chrome/Edge seguram timers de aba em segundo plano
    // em uma vez por minuto. Com folga para isso (e para a requisição), sem sinal por mais que
    // isso o usuário está offline. Com 60 s a presença piscava online/offline.
    public const ONLINE_SECONDS = 150;

    protected $primaryKey = 'user_id';
    public $incrementing = false;
    public $timestamps = false;

    protected $fillable = ['user_id', 'last_seen_at'];

    protected $casts = ['last_seen_at' => 'datetime'];
}
