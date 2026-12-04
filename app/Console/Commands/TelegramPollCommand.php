<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\TelegramException;
use App\Telegram\BotHandler;
use Illuminate\Console\Command;

class TelegramPollCommand extends Command
{
    protected $signature = 'telegram:poll {--once : Controlla una sola volta ed esce}';

    protected $description = 'Sviluppo: riceve gli aggiornamenti del bot con il polling (senza webhook pubblico) e li gestisce come il webhook';

    public function handle(TelegramClient $client, BotHandler $handler): int
    {
        if (! $client->isConfigured()) {
            $this->error('TELEGRAM_BOT_TOKEN non è impostato nel .env.');

            return self::FAILURE;
        }

        try {
            // Con un webhook attivo Telegram non consegna gli aggiornamenti a getUpdates.
            $client->deleteWebhook();
        } catch (TelegramException $e) {
            $this->error('Impossibile rimuovere il webhook: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('In ascolto degli aggiornamenti del bot (Ctrl+C per fermare)...');

        $offset = 0;
        do {
            try {
                $updates = $client->getUpdates($offset, $this->option('once') ? 0 : 25);
            } catch (TelegramException $e) {
                $this->warn('Errore Telegram: '.$e->getMessage());
                sleep(3);

                continue;
            }

            foreach ($updates as $update) {
                $offset = max($offset, ((int) $update['update_id']) + 1);

                try {
                    $handler->handle($update);
                } catch (\Throwable $e) {
                    report($e);
                    $this->error('Errore nella gestione di un aggiornamento: '.$e->getMessage());
                }
            }
        } while (! $this->option('once'));

        return self::SUCCESS;
    }
}
