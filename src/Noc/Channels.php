<?php

declare(strict_types=1);

require_once __DIR__ . '/Env.php';
require_once __DIR__ . '/Notifier.php';

/** NOC v2 - monta os canais de envio a partir de variaveis de ambiente (segredos nunca ficam em arquivo). */
final class NocChannels
{
    /** @return list<NocChannel> */
    public static function fromEnv(): array
    {
        $channels = [];

        $url = noc_env('NOC_EVOLUTION_URL');
        $instance = noc_env('NOC_EVOLUTION_INSTANCE');
        $key = noc_env('NOC_EVOLUTION_APIKEY');
        $to = noc_env('NOC_WA_TO');
        if ($url !== null && $instance !== null && $key !== null && $to !== null) {
            $numbers = [];
            foreach (explode(',', $to) as $n) {
                $digits = preg_replace('/\D+/', '', $n) ?? '';
                if ($digits !== '') {
                    $numbers[] = $digits;
                }
            }
            if ($numbers !== []) {
                $channels[] = new NocWhatsappChannel($url, $instance, $key, $numbers);
            }
        }

        $fallback = noc_env('NOC_FALLBACK_WEBHOOK_URL');
        if ($fallback !== null) {
            $channels[] = new NocWebhookChannel($fallback, 'fallback-webhook');
        }

        return $channels;
    }
}
