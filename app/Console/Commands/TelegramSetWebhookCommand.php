<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\TelegramException;
use Illuminate\Console\Command;

class TelegramSetWebhookCommand extends Command
{
    protected $signature = 'telegram:set-webhook {--delete : Rimuove il webhook invece di impostarlo} {--info : Mostra lo stato attuale del webhook}';

    protected $description = 'Registra su Telegram il webhook del bot (da lanciare una volta dopo il primo deploy o se cambia APP_URL)';

    public function handle(TelegramClient $client): int
    {
        if (! $client->isConfigured()) {
            $this->error('TELEGRAM_BOT_TOKEN non è impostato nel .env.');

            return self::FAILURE;
        }

        try {
            if ($this->option('info')) {
                $this->line(json_encode($client->getWebhookInfo(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                return self::SUCCESS;
            }

            if ($this->option('delete')) {
                $client->deleteWebhook();
                $this->info('Webhook rimosso.');

                return self::SUCCESS;
            }

            $secret = config('services.telegram.webhook_secret');
            if (blank($secret)) {
                $this->error('TELEGRAM_WEBHOOK_SECRET non è impostato nel .env: senza segreto il webhook risponderebbe sempre 403.');

                return self::FAILURE;
            }

            $url = route('telegram.webhook');
            if (! str_starts_with($url, 'https://')) {
                $this->error("Telegram accetta solo URL https (APP_URL attuale: {$url}). In sviluppo usa `php artisan telegram:poll`.");

                return self::FAILURE;
            }

            $client->setWebhook($url, $secret, ['message', 'callback_query', 'my_chat_member']);
            $this->info("Webhook impostato su {$url}");
        } catch (TelegramException $e) {
            $this->error('Telegram ha risposto con un errore: '.$e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
