<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Impostazioni del bot scelte da Telegram, in forma chiave/valore.
 */
class TelegramSetting extends Model
{
    /** Id della chat del gruppo dell'associazione (negativo). */
    public const GROUP_CHAT = 'group_chat_id';

    /** Id del topic «presenza» (message_thread_id). Stringa vuota = gruppo senza topic. */
    public const TOPIC = 'topic_id';

    protected $fillable = ['key', 'value'];

    public static function get(string $key, ?string $default = null): ?string
    {
        return static::where('key', $key)->value('value') ?? $default;
    }

    public static function put(string $key, ?string $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
    }

    public static function forget(string $key): void
    {
        static::where('key', $key)->delete();
    }
}
