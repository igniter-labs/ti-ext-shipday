<?php

declare(strict_types=1);

namespace IgniterLabs\Shipday\CartConditions;

use Exception;
use Igniter\Cart\CartCondition;
use Igniter\Cart\Facades\Cart;
use Igniter\Local\Facades\Location;
use Igniter\Local\Models\Location as LocationModel;
use IgniterLabs\Shipday\Classes\Client;
use IgniterLabs\Shipday\Models\Settings;
use Override;

class OnDemandDelivery extends CartCondition
{
    public ?int $priority = 200;

    protected float $deliveryCharge = 0;

    /** Request attribute holding this request's quote, with the estimate it was made for. */
    protected const string QUOTE_ATTRIBUTE = 'igniterlabs.shipday.delivery_service';

    /** Request attribute set once this request has shown a quote error. */
    protected const string ERROR_ATTRIBUTE = 'igniterlabs.shipday.has_errors';

    /**
     * The delivery service quoted during this request. Kept on the request: a cart condition
     * class lives as long as the process, which in long-running workers such as Octane serves
     * many customers.
     */
    public static function getDeliveryService(): ?array
    {
        return (request()->attributes->get(self::QUOTE_ATTRIBUTE)['service'] ?? null) ?: null;
    }

    public static function clearInternalCache(): void
    {
        request()->attributes->remove(self::QUOTE_ATTRIBUTE);
        request()->attributes->remove(self::ERROR_ATTRIBUTE);
    }

    /**
     * The quote for the estimate, asking Shipday only when this request has no quote for it yet.
     */
    protected function quoteFor(array $estimateParams): ?array
    {
        $attributes = request()->attributes;
        $key = md5((string)json_encode($estimateParams));
        $quote = $attributes->get(self::QUOTE_ATTRIBUTE);

        if (($quote['key'] ?? null) !== $key) {
            $quote = ['key' => $key, 'service' => resolve(Client::class)->getAvailableService($estimateParams)];
            $attributes->set(self::QUOTE_ATTRIBUTE, $quote);
        }

        return $quote['service'];
    }

    #[Override]
    public function getRules(): array
    {
        return [
            $this->deliveryCharge.' >= 0',
        ];
    }

    #[Override]
    public function beforeApply(): bool
    {
        // Do not apply condition when extension settings are not configured
        if (!Settings::supportsOnDemandDelivery()) {
            return false;
        }

        // Do not apply condition when orderType is not delivery
        if (Location::orderType() !== LocationModel::DELIVERY) {
            return false;
        }

        if (!Location::userPosition()->isValid()) {
            return false;
        }

        try {
            $deliveryService = $this->quoteFor($this->prepareEstimateRequest());

            $this->deliveryCharge = $deliveryService['fee']
                ?? Location::coveredArea()->deliveryAmount(Cart::subtotal());
        } catch (Exception $exception) {
            if (!request()->attributes->get(self::ERROR_ATTRIBUTE)) {
                flash()->alert($exception->getMessage())->now();
            }

            request()->attributes->set(self::ERROR_ATTRIBUTE, true);

            return false;
        }

        return true;
    }

    #[Override]
    public function getActions(): array
    {
        return [
            ['value' => '+'.$this->deliveryCharge],
        ];
    }

    #[Override]
    public function getValue()
    {
        return $this->calculatedValue > 0 ? $this->calculatedValue : lang('igniter::main.text_free');
    }

    protected function prepareEstimateRequest(): array
    {
        return [
            'pickup_address' => format_address(Location::current()->getAddress(), false),
            'delivery_address' => Location::userPosition()->getFormattedAddress() ?? '',
            'pickup_time' => Location::orderDateTime()->toIso8601String(),
        ];
    }
}
