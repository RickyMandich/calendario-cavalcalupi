<?php

namespace App\Observers;

use App\Models\SessionSwapRequest;
use App\Services\Telegram\MessageFormatter;
use App\Services\Telegram\TelegramNotifier;
use Illuminate\Support\Facades\DB;

/**
 * Notifica nel gruppo quando una richiesta di cambio giorno resta in attesa (giorno pieno): è il momento
 * in cui i gruppi si mettono d'accordo per uno scambio.
 */
class SessionSwapRequestTelegramObserver
{
    public function __construct(private TelegramNotifier $notifier)
    {
    }

    public function created(SessionSwapRequest $request): void
    {
        if (! $this->notifier->enabled() || TelegramNotifier::isMuted()) {
            return;
        }

        $id = $request->id;

        // A transazione conclusa si rilegge la richiesta: se nel frattempo è stata abbinata a una
        // richiesta speculare (scambio) non è più in attesa e non c'è nulla da annunciare.
        DB::afterCommit(function () use ($id) {
            $fresh = SessionSwapRequest::with(['event.group', 'group'])->find($id);

            if ($fresh && $fresh->status === 'pending') {
                $this->notifier->send(MessageFormatter::pendingRequest($fresh));
            }
        });
    }
}
