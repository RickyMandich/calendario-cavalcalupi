<?php

namespace App\Http\Controllers;

use App\Telegram\BotHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Webhook chiamato da Telegram. Protetto dal segreto impostato con `telegram:set-webhook`
 * (header X-Telegram-Bot-Api-Secret-Token): senza segreto configurato risponde sempre 403.
 * Risponde sempre 200 agli aggiornamenti validi, anche se la gestione fallisce (l'errore va nei log),
 * altrimenti Telegram riprova all'infinito lo stesso aggiornamento.
 */
class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request, BotHandler $handler): JsonResponse
    {
        $secret = config('services.telegram.webhook_secret');

        abort_unless(
            filled($secret) && hash_equals((string) $secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token')),
            403
        );

        $update = $request->json()->all();

        // Telegram può consegnare due volte lo stesso aggiornamento: il secondo si scarta.
        $id = $update['update_id'] ?? null;
        if ($id !== null && ! Cache::add("telegram:update:{$id}", 1, now()->addHour())) {
            return response()->json(['ok' => true]);
        }

        try {
            $handler->handle($update);
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['ok' => true]);
    }
}
