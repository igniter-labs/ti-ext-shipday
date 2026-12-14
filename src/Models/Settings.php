<?php

declare(strict_types=1);

namespace IgniterLabs\Shipday\Models;

use Igniter\Flame\Database\Model;
use Igniter\Flame\Support\Facades\Igniter;
use Igniter\System\Actions\SettingsModel;
use IgniterLabs\Shipday\Classes\Client;
use Illuminate\Support\Collection;

/**
 * @method static mixed get(string $key, mixed $default = null)
 * @method static bool set(string|array $key, mixed $value = null)
 *
 * @mixin SettingsModel
 */
class Settings extends Model
{
    public array $implement = [SettingsModel::class];

    // A unique code
    public $settingsCode = 'igniterlabs_shipday_settings';

    // Reference to field configuration
    public $settingsFieldsConfig = 'settings';

    /** The on-demand services list is cached per API key, so changing the key reads it again */
    public const string DELIVERY_SERVICES_CACHE_KEY = 'igniterlabs.shipday.on_demand_services';

    protected static $apiKey;

    public static function isConnected(): bool
    {
        return Igniter::hasDatabase()
            && strlen((string) self::get('api_key'))
            && strlen((string) self::get('webhook_token'));
    }

    public static function validateWebhookToken(?string $token): bool
    {
        $webhookToken = (string)self::get('webhook_token');

        return $webhookToken !== '' && is_string($token) && hash_equals($webhookToken, $token);
    }

    public static function getApiKey(): ?string
    {
        return self::get('api_key');
    }

    public static function supportsOnDemandDelivery(): bool
    {
        return self::get('delivery_type') === 'on_demand' && self::getApiKey();
    }

    public static function getDeliveryService(): ?string
    {
        return self::get('delivery_service');
    }

    public static function getShipdayStatusOptions(): Collection
    {
        return collect([
            'NOT_ASSIGNED' => 'igniterlabs.shipday::default.label_not_assigned_status',
            'NOT_ACCEPTED' => 'igniterlabs.shipday::default.label_not_accepted_status',
            'NOT_STARTED_YET' => 'igniterlabs.shipday::default.label_not_started_yet_status',
            'STARTED' => 'igniterlabs.shipday::default.label_started_status',
            'PICKED_UP' => 'igniterlabs.shipday::default.label_picked_up_status',
            'READY_TO_DELIVER' => 'igniterlabs.shipday::default.label_ready_to_deliver_status',
            'ALREADY_DELIVERED' => 'igniterlabs.shipday::default.label_delivered_status',
            'INCOMPLETE' => 'igniterlabs.shipday::default.label_incomplete_status',
            'FAILED_DELIVERY' => 'igniterlabs.shipday::default.label_failed_delivery_status',
        ]);
    }

    public static function isShipdayDriverStaffGroup($groupId): bool
    {
        return (int)self::get('delivery_staff_group') === $groupId;
    }

    public static function isReadyForPickupOrderStatus($statusId): bool
    {
        return $statusId == self::getReadyForPickupStatusId();
    }

    public static function getReadyForPickupStatusId()
    {
        return self::get('ready_for_pickup_status_id');
    }

    public static function getShipdayStatusMap()
    {
        // Map legacy saved keys (webhook event names) to Shipday order statuses
        $legacyStatuses = [
            'ORDER_COMPLETED' => 'ALREADY_DELIVERED',
            'ORDER_ACCEPTED_AND_STARTED' => 'STARTED',
        ];

        return collect(self::get('status_map', []))
            ->map(function(array $item) use ($legacyStatuses): array {
                $shipdayStatus = array_get($item, 'shipday_status');
                if (is_string($shipdayStatus) && array_key_exists($shipdayStatus, $legacyStatuses)) {
                    $item['shipday_status'] = $legacyStatuses[$shipdayStatus];
                }

                return $item;
            })
            ->pluck('order_status', 'shipday_status');
    }

    public function getWebhookTokenAttribute()
    {
        if ($value = array_get($this->data, 'webhook_token')) {
            return $value;
        }

        self::set('webhook_token', $token = str_random(32));

        return $token;
    }

    public static function getDeliveryServiceOptions(): array
    {
        if (!$apiKey = (string)self::getApiKey()) {
            return [];
        }

        $cacheKey = self::DELIVERY_SERVICES_CACHE_KEY.'.'.md5($apiKey);
        if (is_array($services = cache()->get($cacheKey))) {
            return $services;
        }

        // An empty list (none offered, or the request failed) is not cached, so it is asked for again
        if ($services = resolve(Client::class)->getOnDemandServices()) {
            cache()->put($cacheKey, $services, now()->addMinutes(10));
        }

        return $services;
    }
}
