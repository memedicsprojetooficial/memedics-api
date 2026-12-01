<?php

namespace App\Http\Controllers;

use App\Models\UnitAddress;
use App\Support\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pausa e retomada do bot de WhatsApp de uma unidade. Com o bot pausado, o fluxo do
 * n8n não responde aos pacientes, e o atendente conversa direto pelo WhatsApp.
 */
class UnitBotController extends Controller
{
    public function pause(Request $request, UnitAddress $unit): JsonResponse
    {
        $data = $request->validate([
            // Ausente/nulo = pausa até alguém retomar manualmente.
            'hours' => 'nullable|integer|min:1|max:72',
        ]);

        $unit->update([
            'bot_paused'       => true,
            'bot_paused_until' => isset($data['hours']) ? now()->addHours($data['hours']) : null,
        ]);

        return $this->state($unit);
    }

    public function resume(UnitAddress $unit): JsonResponse
    {
        $unit->update([
            'bot_paused'       => false,
            'bot_paused_until' => null,
        ]);

        return $this->state($unit);
    }

    /**
     * Liga o modo de teste: o bot passa a responder só aos números informados e ignora
     * os demais pacientes, sem precisar pausar a unidade.
     */
    public function startTestMode(Request $request, UnitAddress $unit): JsonResponse
    {
        $data = $request->validate([
            'phones'   => ['required', 'array', 'min:1', 'max:10'],
            'phones.*' => ['required', 'string'],
        ]);

        $phones = [];

        foreach ($data['phones'] as $phone) {
            $whatsapp = PhoneNumber::forWhatsapp($phone);

            if (!PhoneNumber::isComplete($whatsapp)) {
                return response()->json([
                    'message' => "Telefone inválido: {$phone}. Informe DDD e número.",
                ], 422);
            }

            $phones[] = $whatsapp;
        }

        $unit->update(['bot_test_phones' => implode(',', array_unique($phones))]);

        return $this->state($unit);
    }

    /**
     * Desliga o modo de teste e devolve o bot ao atendimento de todos os pacientes.
     */
    public function stopTestMode(UnitAddress $unit): JsonResponse
    {
        $unit->update(['bot_test_phones' => null]);

        return $this->state($unit);
    }

    private function state(UnitAddress $unit): JsonResponse
    {
        return response()->json([
            'bot_paused'       => $unit->isBotPaused(),
            'bot_paused_until' => $unit->isBotPaused() ? $unit->bot_paused_until : null,
            'bot_test_mode'    => $unit->isBotInTestMode(),
            'bot_test_phones'  => $unit->botTestPhones(),
        ]);
    }
}
