<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

class WhatsappSession extends Model
{
    public const MODE_BOT = 'bot';

    public const MODE_HUMAN = 'human';

    /**
     * Quanto tempo a conversa fica com o atendente quando não é informado outro prazo.
     */
    public const HUMAN_MODE_HOURS = 4;

    protected $fillable = [
        'phone',
        'step',
        'mode',
        'human_until',
        'data',
        'history',
    ];

    protected $casts = [
        'data'        => 'array',
        'history'     => 'array',
        'human_until' => 'datetime',
    ];

    /**
     * Prazo em que a conversa volta ao bot. Sessões gravadas antes da coluna existir não
     * têm prazo: para elas vale a última mensagem mais o padrão, senão ficariam presas
     * no atendente para sempre.
     */
    public function humanModeDeadline(): ?CarbonInterface
    {
        if ($this->mode !== self::MODE_HUMAN) {
            return null;
        }

        return $this->human_until ?? $this->updated_at?->addHours(self::HUMAN_MODE_HOURS);
    }

    /**
     * A conversa está com o atendente agora? Prazo vencido conta como bot.
     */
    public function isInHumanMode(): bool
    {
        $deadline = $this->humanModeDeadline();

        return $deadline !== null && $deadline->isFuture();
    }
}
