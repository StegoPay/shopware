<?php declare(strict_types=1);

namespace StegoPay\Shopware\Service;

/**
 * The plugin's settings (Extensions > My extensions > StegoPay > Configure), named as the shared logic expects them.
 * One set for the whole shop: webhooks can't tell which sales channel they belong to before the payment is read.
 */
final class Settings
{
    public const PREFIX = 'StegoPayPayments.config.';

    /** @param object $config Shopware\Core\System\SystemConfig\SystemConfigService */
    public static function options($config): array
    {
        $get = static function (string $k) use ($config) {
            return $config->get(self::PREFIX . $k);
        };
        return [
            'live_api_key' => (string) ($get('liveApiKey') ?? ''),
            'live_webhook_secret' => (string) ($get('liveWebhookSecret') ?? ''),
            'test_mode' => $get('testMode') ?? false,
            'test_api_key' => (string) ($get('testApiKey') ?? ''),
            'test_webhook_secret' => (string) ($get('testWebhookSecret') ?? ''),
            'accept_late' => $get('acceptLate') ?? true,
            'powered_by' => $get('poweredBy') ?? true,   // shown by the storefront template
            // not in the settings page: local tests only (see Logic::settings)
            'api_base' => (string) ($get('apiBase') ?? ''),
        ];
    }
}
