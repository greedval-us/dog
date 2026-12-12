<?php

namespace App\Modules\Telegram\Queries;

use DefStudio\Telegraph\Models\TelegraphBot;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

final class GetTelegramBotUrl
{
    public function handle(TelegraphBot $bot, bool $refresh = false): ?string
    {
        if (! $bot->exists) {
            return null;
        }
        $key = 'telegram-bot-url:'.$bot->id.':'.hash('sha256', $bot->token);
        if ($refresh) {
            Cache::forget($key);
        }

        $url = Cache::remember(
            $key,
            static fn (string|false $url): int => Config::integer($url === false
                ? 'doglive_telegram.bot_failure_ttl_seconds'
                : 'doglive_telegram.bot_url_ttl_seconds'),
            fn (): string|false => $this->fetchUrl($bot),
        );

        return $url === false ? null : $url;
    }

    private function fetchUrl(TelegraphBot $bot): string|false
    {
        try {
            $url = $bot->url();
        } catch (Exception $exception) {
            Log::notice('Telegram bot identity is unavailable.', ['bot_id' => $bot->id, 'exception' => $exception::class]);

            return false;
        }

        return preg_match('~^https://t\.me/[a-zA-Z0-9_]+$~D', $url) === 1 ? $url : false;
    }
}
