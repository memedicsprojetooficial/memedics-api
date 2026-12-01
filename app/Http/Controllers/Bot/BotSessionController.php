<?php

namespace App\Http\Controllers\Bot;

use App\Http\Controllers\Controller;
use App\Models\WhatsappSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class BotSessionController extends Controller
{
    /**
     * Retorna a sessão do número. Cria automaticamente se não existir.
     */
    public function get(string $phone): JsonResponse
    {
        $session = WhatsappSession::firstOrCreate(
            ['phone' => $this->normalize($phone)],
            ['step' => 'idle', 'mode' => WhatsappSession::MODE_BOT, 'data' => [], 'history' => []]
        );

        return response()->json($this->expireHumanMode($session));
    }

    /**
     * Devolve a conversa ao bot quando o prazo com o atendente venceu. Feito na leitura,
     * sem job: é o n8n consultando a sessão a cada mensagem que dispara a volta.
     */
    private function expireHumanMode(WhatsappSession $session): WhatsappSession
    {
        if ($session->mode !== WhatsappSession::MODE_HUMAN || $session->isInHumanMode()) {
            return $session;
        }

        $session->update([
            'mode'        => WhatsappSession::MODE_BOT,
            'human_until' => null,
        ]);

        return $session->fresh();
    }

    /**
     * Atualiza campos da sessão (step, mode, data, history).
     * Aceita atualização parcial — só sobrescreve o que for enviado.
     * Para data/history usa merge quando o campo 'merge' = true.
     */
    public function update(Request $request, string $phone): JsonResponse
    {
        $input = $request->validate([
            'step'    => ['sometimes', 'string', 'max:100'],
            'mode'    => ['sometimes', 'string', 'in:bot,human'],
            'data'    => ['sometimes', 'array'],
            'history' => ['sometimes', 'array'],
            // quando true, faz merge de 'data' com o existente em vez de substituir
            'merge'   => ['sometimes', 'boolean'],
            // horas com o atendente; sem isso vale WhatsappSession::HUMAN_MODE_HOURS
            'human_hours' => ['sometimes', 'integer', 'min:1', 'max:72'],
        ]);

        $session = WhatsappSession::firstOrCreate(
            ['phone' => $this->normalize($phone)],
            ['step' => 'idle', 'mode' => WhatsappSession::MODE_BOT, 'data' => [], 'history' => []]
        );

        $merge = $input['merge'] ?? false;
        $humanHours = $input['human_hours'] ?? WhatsappSession::HUMAN_MODE_HOURS;
        unset($input['merge'], $input['human_hours']);

        // O prazo acompanha a troca de modo: escalar marca quando volta, voltar ao bot limpa.
        if (isset($input['mode'])) {
            $input['human_until'] = $input['mode'] === WhatsappSession::MODE_HUMAN
                ? Carbon::now()->addHours((int) $humanHours)
                : null;
        }

        if ($merge && isset($input['data'])) {
            $input['data'] = array_merge($session->data ?? [], $input['data']);
        }

        if ($merge && isset($input['history'])) {
            $input['history'] = array_merge($session->history ?? [], $input['history']);
        }

        $session->update($input);

        return response()->json($session->fresh());
    }

    /**
     * Reseta a sessão para o estado inicial (volta ao bot, limpa dados).
     */
    public function reset(string $phone): JsonResponse
    {
        $session = WhatsappSession::where('phone', $this->normalize($phone))->first();

        if ($session) {
            $session->update([
                'step'        => 'idle',
                'mode'        => WhatsappSession::MODE_BOT,
                'human_until' => null,
                'data'        => [],
                'history'     => [],
            ]);
        }

        return response()->json(['reset' => true]);
    }

    /**
     * Remove dígitos não numéricos do telefone para normalização.
     */
    private function normalize(string $phone): string
    {
        return preg_replace('/\D+/', '', $phone);
    }
}
