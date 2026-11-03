<?php

namespace App\Http\Controllers;

use App\Events\ChatUpdated;
use App\Models\ChatMessage;
use App\Models\Doctor;
use App\Models\Employee;
use App\Models\UnitAddress;
use App\Models\User;
use App\Services\ChatService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Chat particular entre o médico e um atendente da unidade dele.
 *
 * Regras: cada conversa é de um médico com um atendente; ninguém mais a vê. O médico escolhe entre
 * os atendentes da unidade do cadastro dele; o atendente conversa com os médicos das unidades em
 * que atende. Só se envia mensagem com o outro lado online. Mensagens com mais de 7 dias somem.
 */
class ChatController extends Controller
{
    public function __construct(private readonly ChatService $chat)
    {
    }

    /**
     * Sinal de "painel aberto" (a cada ~25 s) e o estado do chat para quem chamou.
     */
    public function heartbeat(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->chat->touch($user);

        if ($doctor = $this->chat->doctorFor($user)) {
            $unit = $doctor->unitAddress;

            return response()->json([
                'role'             => ChatMessage::SENDER_DOCTOR,
                'doctor_id'        => $doctor->id,
                'unit'             => $unit ? ['id' => $unit->id, 'name' => $unit->unit_name] : null,
                'reception_online' => $unit ? $this->chat->receptionOnline($unit->id) : false,
                'unread'           => $unit
                    ? $this->doctorMessages($doctor)->where('sender', ChatMessage::SENDER_RECEPTION)->whereNull('read_at')->count()
                    : 0,
            ]);
        }

        $unitIds = $this->chat->unitIdsFor($user);

        if ($unitIds->isNotEmpty()) {
            return response()->json([
                'role'        => ChatMessage::SENDER_RECEPTION,
                'employee_id' => (int) $user->profile_id,
                'units'       => UnitAddress::whereIn('id', $unitIds)->orderBy('unit_name')->get()
                    ->map(fn (UnitAddress $u) => ['id' => $u->id, 'name' => $u->unit_name]),
                'unread'      => ChatMessage::recent()
                    ->where('employee_id', $user->profile_id)
                    ->whereIn('unit_address_id', $unitIds)
                    ->where('sender', ChatMessage::SENDER_DOCTOR)
                    ->whereNull('read_at')
                    ->count(),
            ]);
        }

        // Atendente sem unidade (ou outro tipo de usuário): sem chat.
        return response()->json(['role' => null]);
    }

    /**
     * Com quem dá para conversar: para o médico, os atendentes da unidade dele; para o atendente,
     * os médicos das suas unidades. Aparece quem está online ou conversou nos últimos 7 dias.
     */
    public function conversations(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($doctor = $this->chat->doctorFor($user)) {
            return response()->json(['data' => $this->doctorConversations($doctor)]);
        }

        $unitIds = $this->chat->unitIdsFor($user);

        if ($unitIds->isEmpty()) {
            abort(403, 'Você não está vinculado a nenhuma unidade.');
        }

        return response()->json(['data' => $this->receptionConversations((int) $user->profile_id, $unitIds)]);
    }

    // Atendente ↔ médico (rotas /chat/doctors/{doctor}/...).

    public function messagesWithDoctor(Request $request, Doctor $doctor): JsonResponse
    {
        return $this->messages($this->threadWithDoctor($request->user(), $doctor));
    }

    public function sendToDoctor(Request $request, Doctor $doctor): JsonResponse
    {
        return $this->send($request, $this->threadWithDoctor($request->user(), $doctor));
    }

    public function readDoctor(Request $request, Doctor $doctor): JsonResponse
    {
        return $this->markRead($this->threadWithDoctor($request->user(), $doctor));
    }

    // Médico ↔ atendente (rotas /chat/attendants/{employee}/...).

    public function messagesWithAttendant(Request $request, Employee $employee): JsonResponse
    {
        return $this->messages($this->threadWithAttendant($request->user(), $employee));
    }

    public function sendToAttendant(Request $request, Employee $employee): JsonResponse
    {
        return $this->send($request, $this->threadWithAttendant($request->user(), $employee));
    }

    public function readAttendant(Request $request, Employee $employee): JsonResponse
    {
        return $this->markRead($this->threadWithAttendant($request->user(), $employee));
    }

    /**
     * Conversa do atendente logado com um médico de uma das suas unidades.
     */
    private function threadWithDoctor(User $user, Doctor $doctor): array
    {
        if (!$doctor->unit_addresses_id || !$this->chat->unitIdsFor($user)->contains((int) $doctor->unit_addresses_id)) {
            abort(403, 'Você não participa desta conversa.');
        }

        return [
            'doctor_id'   => $doctor->id,
            'employee_id' => (int) $user->profile_id,
            'unit_id'     => (int) $doctor->unit_addresses_id,
            'side'        => ChatMessage::SENDER_RECEPTION,
        ];
    }

    /**
     * Conversa do médico logado com um atendente da unidade dele.
     */
    private function threadWithAttendant(User $user, Employee $employee): array
    {
        $doctor = $this->chat->doctorFor($user);

        if (!$doctor) {
            abort(403, 'Você não participa desta conversa.');
        }

        if (!$doctor->unit_addresses_id) {
            abort(422, 'Seu cadastro não tem unidade. Peça para a clínica definir a sua unidade.');
        }

        if (!$this->chat->isAttendantOf($employee->id, (int) $doctor->unit_addresses_id)) {
            abort(403, 'Este atendente não atende na sua unidade.');
        }

        return [
            'doctor_id'   => $doctor->id,
            'employee_id' => $employee->id,
            'unit_id'     => (int) $doctor->unit_addresses_id,
            'side'        => ChatMessage::SENDER_DOCTOR,
        ];
    }

    private function messages(array $thread): JsonResponse
    {
        $messages = $this->threadQuery($thread)
            ->with('senderUser')
            ->orderBy('id')
            ->limit(500)
            ->get();

        return response()->json([
            'data'        => $messages->map(fn (ChatMessage $m) => $this->present($m)),
            // Para habilitar ou não o envio na tela.
            'peer_online' => $this->peerOnline($thread),
        ]);
    }

    private function send(Request $request, array $thread): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']], [
            'body.required' => 'Escreva uma mensagem.',
            'body.max'      => 'A mensagem pode ter no máximo 2000 caracteres.',
        ]);
        $body = trim($data['body']);

        if ($body === '') {
            return response()->json(['message' => 'Escreva uma mensagem.'], 422);
        }

        if (!$this->peerOnline($thread)) {
            return response()->json([
                'message' => $thread['side'] === ChatMessage::SENDER_DOCTOR
                    ? 'Este atendente está offline no momento. Escolha um atendente online.'
                    : 'O médico está offline no momento.',
            ], 409);
        }

        // Quem envia está com o painel aberto.
        $this->chat->touch($request->user());

        $message = ChatMessage::create([
            'unit_address_id' => $thread['unit_id'],
            'doctor_id'       => $thread['doctor_id'],
            'employee_id'     => $thread['employee_id'],
            'sender'          => $thread['side'],
            'sender_user_id'  => $request->user()->id,
            'body'            => $body,
        ]);

        try {
            ChatMessage::pruneExpired();
        } catch (Throwable $e) {
            report($e);
        }

        $this->broadcast($thread, 'message');

        return response()->json(['data' => $this->present($message->load('senderUser'))], 201);
    }

    /**
     * Marca como lidas as mensagens do outro lado.
     */
    private function markRead(array $thread): JsonResponse
    {
        $other = $thread['side'] === ChatMessage::SENDER_DOCTOR ? ChatMessage::SENDER_RECEPTION : ChatMessage::SENDER_DOCTOR;

        $updated = $this->threadQuery($thread)
            ->where('sender', $other)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        if ($updated > 0) {
            $this->broadcast($thread, 'read');
        }

        return response()->json(['updated' => $updated]);
    }

    private function threadQuery(array $thread): Builder
    {
        return ChatMessage::recent()
            ->where('doctor_id', $thread['doctor_id'])
            ->where('employee_id', $thread['employee_id'])
            ->where('unit_address_id', $thread['unit_id']);
    }

    private function peerOnline(array $thread): bool
    {
        return $thread['side'] === ChatMessage::SENDER_DOCTOR
            ? $this->chat->employeeOnline($thread['employee_id'])
            : $this->chat->doctorOnline($thread['doctor_id']);
    }

    /**
     * Mensagens do médico com qualquer atendente, na unidade atual dele.
     */
    private function doctorMessages(Doctor $doctor): Builder
    {
        return ChatMessage::recent()
            ->where('doctor_id', $doctor->id)
            ->where('unit_address_id', $doctor->unit_addresses_id)
            ->whereNotNull('employee_id');
    }

    private function doctorConversations(Doctor $doctor): Collection
    {
        $unit = $doctor->unitAddress;

        if (!$unit) {
            return collect();
        }

        $attendants = $this->chat->attendantUsers($unit->id)->get(['profile_id', 'name']);
        $online = $this->chat->onlineEmployeeIds($attendants->pluck('profile_id'));
        $stats = $this->conversationStats($this->doctorMessages($doctor), 'employee_id', ChatMessage::SENDER_RECEPTION)
            ->keyBy('employee_id');
        $lastMessages = ChatMessage::whereIn('id', $stats->pluck('last_id'))->get()->keyBy('employee_id');

        $list = $attendants
            ->filter(fn (User $u) => $online->contains((int) $u->profile_id) || $stats->has($u->profile_id))
            ->map(fn (User $u) => $this->presentConversation(
                (int) $u->profile_id,
                $u->name,
                $unit,
                $online->contains((int) $u->profile_id),
                $stats->get($u->profile_id),
                $lastMessages->get($u->profile_id),
            ));

        return $this->sortConversations($list);
    }

    private function receptionConversations(int $employeeId, Collection $unitIds): Collection
    {
        $doctors = Doctor::with(['user', 'unitAddress'])->whereIn('unit_addresses_id', $unitIds)->get();
        $online = $this->chat->onlineDoctorIds($doctors->pluck('id'));

        $mine = ChatMessage::recent()->where('employee_id', $employeeId)->whereIn('unit_address_id', $unitIds);
        $stats = $this->conversationStats($mine, 'doctor_id', ChatMessage::SENDER_DOCTOR)
            // A conversa vale para a unidade atual do médico.
            ->filter(fn ($s) => (int) $s->unit_address_id === (int) $doctors->firstWhere('id', $s->doctor_id)?->unit_addresses_id)
            ->keyBy('doctor_id');
        $lastMessages = ChatMessage::whereIn('id', $stats->pluck('last_id'))->get()->keyBy('doctor_id');

        $list = $doctors
            ->filter(fn (Doctor $d) => $online->contains($d->id) || $stats->has($d->id))
            ->map(fn (Doctor $d) => $this->presentConversation(
                $d->id,
                $d->user?->name,
                $d->unitAddress,
                $online->contains($d->id),
                $stats->get($d->id),
                $lastMessages->get($d->id),
            ));

        return $this->sortConversations($list);
    }

    /**
     * Última mensagem e não lidas (vindas de $unreadFrom) de cada conversa, por $peerColumn e unidade.
     */
    private function conversationStats(Builder $messages, string $peerColumn, string $unreadFrom): Collection
    {
        return $messages
            ->select(
                $peerColumn,
                'unit_address_id',
                DB::raw('MAX(id) as last_id'),
                DB::raw('SUM(CASE WHEN sender = ? AND read_at IS NULL THEN 1 ELSE 0 END) as unread'),
            )
            ->addBinding($unreadFrom, 'select')
            ->groupBy($peerColumn, 'unit_address_id')
            ->get();
    }

    private function presentConversation(int $peerId, ?string $peerName, ?UnitAddress $unit, bool $online, $stats, ?ChatMessage $last): array
    {
        return [
            'peer_id'      => $peerId,
            'peer_name'    => $peerName,
            'unit_id'      => $unit?->id,
            'unit_name'    => $unit?->unit_name,
            'online'       => $online,
            'unread'       => (int) ($stats->unread ?? 0),
            'last_message' => $last ? [
                'body'       => $last->body,
                'sender'     => $last->sender,
                'created_at' => $last->created_at,
            ] : null,
        ];
    }

    /**
     * Não lidas primeiro, depois a conversa mais recente, depois quem está online, depois o nome.
     */
    private function sortConversations(Collection $list): Collection
    {
        return $list
            ->sortBy([
                fn ($a, $b) => ($b['unread'] > 0) <=> ($a['unread'] > 0),
                fn ($a, $b) => ($b['last_message']['created_at'] ?? null) <=> ($a['last_message']['created_at'] ?? null),
                fn ($a, $b) => $b['online'] <=> $a['online'],
                fn ($a, $b) => strcmp((string) $a['peer_name'], (string) $b['peer_name']),
            ])
            ->values();
    }

    private function broadcast(array $thread, string $type): void
    {
        // A mensagem já foi gravada; se o tempo real falhar, ela aparece na próxima atualização.
        try {
            ChatUpdated::dispatch($thread['doctor_id'], $thread['employee_id'], $type, $thread['side']);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function present(ChatMessage $m): array
    {
        return [
            'id'          => $m->id,
            'doctor_id'   => $m->doctor_id,
            'employee_id' => $m->employee_id,
            'sender'      => $m->sender,
            'sender_name' => $m->senderUser?->name,
            'body'        => $m->body,
            'read_at'     => $m->read_at,
            'created_at'  => $m->created_at,
        ];
    }
}
