<?php

namespace App\Models;

use App\Support\PhoneNumber;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @mixin IdeHelperUnitAddress
 */
class UnitAddress extends Model
{
    use HasFactory;

    protected $fillable = [
        'company_id',
        'unit_name',
        'street',
        'number',
        'complementary',
        'neighborhood',
        'city',
        'state',
        'zip_code',
        'confirmation_address',
        'confirmation_note',
        'waha_session_name',
        'bot_paused',
        'bot_paused_until',
        'bot_test_phones',
    ];

    protected $casts = [
        'bot_paused'       => 'boolean',
        'bot_paused_until' => 'datetime',
    ];

    /**
     * Pausa vale enquanto `bot_paused` estiver ligado e, se houver prazo, ele ainda
     * não tiver vencido — a retomada por prazo é calculada na leitura, sem job.
     */
    public function isBotPaused(): bool
    {
        return $this->bot_paused
            && ($this->bot_paused_until === null || $this->bot_paused_until->isFuture());
    }

    /**
     * Endereço por extenso para o paciente. `confirmation_address` é a versão escrita à mão
     * (com referências, torre, sala); sem ela, monta a partir dos campos soltos.
     */
    public function fullAddress(): string
    {
        if (filled($this->confirmation_address)) {
            return trim($this->confirmation_address);
        }

        $streetAndNumber = filled($this->number)
            ? trim(($this->street ?? '') . ', ' . $this->number)
            : trim($this->street ?? '');

        $parts = [
            $streetAndNumber,
            $this->complementary,
            $this->neighborhood,
            $this->city,
            $this->state,
        ];

        return implode(' - ', array_filter($parts, fn ($part) => filled($part)));
    }

    /**
     * Horário de funcionamento normalizado, um item por dia cadastrado, de domingo a sábado.
     */
    public function businessHoursPayload(): array
    {
        return $this->businessHours
            ->sortBy('day_of_week')
            ->map(fn (UnitBusinessHour $hour) => [
                'day_of_week' => $hour->day_of_week,
                'start_time'  => self::formatTime($hour->start_time),
                'end_time'    => self::formatTime($hour->end_time),
                'is_closed'   => $hour->is_closed || blank($hour->start_time) || blank($hour->end_time),
            ])
            ->values()
            ->all();
    }

    /**
     * Resumo legível do horário, agrupando dias seguidos com o mesmo intervalo.
     * Ex.: "Seg a Sex: 8h às 20h | Sáb: 8h às 14h".
     */
    public function businessHoursText(): string
    {
        $labels = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
        $groups = [];

        foreach ($this->businessHoursPayload() as $day) {
            if ($day['is_closed']) {
                continue;
            }

            $range = self::humanTime($day['start_time']) . ' às ' . self::humanTime($day['end_time']);
            $last  = $groups === [] ? null : array_key_last($groups);

            // Dia seguinte com o mesmo intervalo entra no grupo anterior em vez de abrir outro.
            if ($last !== null && $groups[$last]['range'] === $range && $groups[$last]['end'] === $day['day_of_week'] - 1) {
                $groups[$last]['end'] = $day['day_of_week'];
                continue;
            }

            $groups[] = ['start' => $day['day_of_week'], 'end' => $day['day_of_week'], 'range' => $range];
        }

        $pieces = [];

        foreach ($groups as $group) {
            $days = $group['start'] === $group['end']
                ? $labels[$group['start']]
                : $labels[$group['start']] . ' a ' . $labels[$group['end']];

            $pieces[] = $days . ': ' . $group['range'];
        }

        return implode(' | ', $pieces);
    }

    /**
     * A unidade está aberta no instante informado? Dia sem cadastro conta como fechado.
     * Feriado ainda não é considerado — quando entrar, é aqui que deve ser tratado.
     */
    public function isOpenAt(CarbonInterface $at): bool
    {
        $hours = $this->businessHours->firstWhere('day_of_week', $at->dayOfWeek);

        if ($hours === null || $hours->is_closed || blank($hours->start_time) || blank($hours->end_time)) {
            return false;
        }

        $minutes = $at->hour * 60 + $at->minute;

        return $minutes >= self::toMinutes($hours->start_time)
            && $minutes < self::toMinutes($hours->end_time);
    }

    private static function formatTime(?string $time): ?string
    {
        return blank($time) ? null : substr($time, 0, 5);
    }

    private static function humanTime(string $time): string
    {
        [$hour, $minute] = array_pad(explode(':', $time), 2, '00');

        return $minute === '00' ? ((int) $hour) . 'h' : ((int) $hour) . 'h' . $minute;
    }

    private static function toMinutes(string $time): int
    {
        [$hour, $minute] = array_pad(explode(':', $time), 2, '00');

        return ((int) $hour) * 60 + (int) $minute;
    }

    /**
     * Números do modo de teste, em 55DDD+número. Lista vazia = bot atende todo mundo.
     */
    public function botTestPhones(): array
    {
        if (blank($this->bot_test_phones)) {
            return [];
        }

        $phones = array_map(
            fn (string $phone) => PhoneNumber::forWhatsapp($phone),
            explode(',', $this->bot_test_phones)
        );

        return array_values(array_unique(array_filter($phones)));
    }

    /**
     * Com o modo de teste ligado, o bot só responde aos números cadastrados.
     */
    public function isBotInTestMode(): bool
    {
        return $this->botTestPhones() !== [];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function doctors(): HasMany
    {
        return $this->hasMany(Doctor::class);
    }

    public function businessHours(): HasMany
    {
        return $this->hasMany(UnitBusinessHour::class);
    }

    public function rooms(): HasMany
    {
        return $this->hasMany(UnitRoom::class);
    }
}
