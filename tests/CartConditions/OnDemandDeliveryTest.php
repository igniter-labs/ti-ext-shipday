<?php

declare(strict_types=1);

namespace IgniterLabs\Shipday\Tests\CartConditions;

use Igniter\Cart\Facades\Cart;
use Igniter\Local\Classes\CoveredArea;
use Igniter\Local\Facades\Location;
use Igniter\Local\Models\Location as LocationModel;
use IgniterLabs\Shipday\CartConditions\OnDemandDelivery;
use IgniterLabs\Shipday\Models\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function(): void {
    OnDemandDelivery::clearInternalCache();
});

it('returns null delivery service when not set', function(): void {
    expect(OnDemandDelivery::getDeliveryService())->toBeNull();
});

it('does not apply when on-demand delivery is not supported', function(): void {
    Settings::set([
        'delivery_type' => 'in_house',
        'api_key' => null,
    ]);

    $condition = new OnDemandDelivery;

    expect($condition->beforeApply())->toBeFalse();
});

it('does not apply when order type is not delivery', function(): void {
    Settings::set([
        'delivery_type' => 'on_demand',
        'api_key' => 'test-key',
    ]);
    Location::shouldReceive('orderType')->andReturn('collection');

    $condition = new OnDemandDelivery;

    expect($condition->beforeApply())->toBeFalse();
});

it('does not apply when delivery address is empty', function(): void {
    Settings::set([
        'delivery_type' => 'on_demand',
        'api_key' => 'test-key',
    ]);
    $location = LocationModel::factory()->make();
    Location::shouldReceive('orderType')->andReturn(LocationModel::DELIVERY);
    Location::shouldReceive('current')->andReturn($location);
    Location::shouldReceive('userPosition')->andReturn(\Igniter\Flame\Geolite\Model\Location::createFromArray([]));
    Location::shouldReceive('orderDateTime')->andReturn(now());

    $condition = new OnDemandDelivery;

    expect($condition->beforeApply())->toBeFalse();
});

it('throws exception when pickup address is empty', function(): void {
    Settings::set([
        'delivery_type' => 'on_demand',
        'api_key' => 'test-key',
    ]);
    $location = new LocationModel;
    Location::shouldReceive('orderType')->andReturn(LocationModel::DELIVERY);
    Location::shouldReceive('current')->andReturn($location);
    $userLocationMock = mock(\Igniter\Flame\Geolite\Model\Location::class, function($mock): void {
        $mock->shouldReceive('isValid')->andReturn(true);
        $mock->shouldReceive('getFormattedAddress')->andReturn('456 Customer St');
    });
    Location::shouldReceive('userPosition')->andReturn($userLocationMock);
    Http::fake([
        'https://api.shipday.com/on-demand/services/availability' => Http::response([], 500),
    ]);

    $condition = new OnDemandDelivery;
    $condition->beforeApply();

    expect(flash()->messages()->first())->level->toBe('info');
});

it('applies condition successfully when service is available with fee', function(): void {
    Settings::set([
        'delivery_type' => 'on_demand',
        'api_key' => 'test-key',
        'on_demand_type_option' => 'auto_select_lowest_fee',
    ]);
    Location::shouldReceive('orderType')->andReturn(LocationModel::DELIVERY);
    $location = LocationModel::factory()->make();
    Location::shouldReceive('current')->andReturn($location);
    $userLocationMock = mock(\Igniter\Flame\Geolite\Model\Location::class, function($mock): void {
        $mock->shouldReceive('isValid')->andReturn(true);
        $mock->shouldReceive('getFormattedAddress')->andReturn('456 Customer St');
    });
    Location::shouldReceive('userPosition')->andReturn($userLocationMock);
    Location::shouldReceive('orderDateTime')->andReturn(now());
    Http::fake([
        'https://api.shipday.com/on-demand/services/availability' => Http::response([
            ['name' => 'DoorDash', 'fee' => 3.50, 'error' => false],
        ]),
    ]);

    $condition = new OnDemandDelivery;
    $result = $condition->beforeApply();

    expect($result)->toBeTrue()
        ->and($condition->getRules())->toBe(['3.5 >= 0'])
        ->and($condition->getActions())->toBe([['value' => '+3.5']])
        ->and(OnDemandDelivery::getDeliveryService())->toBeArray()
        ->and(OnDemandDelivery::getDeliveryService()['name'])->toBe('DoorDash');
});

it('uses covered area delivery amount when service fee is not available', function(): void {
    Settings::set([
        'delivery_type' => 'on_demand',
        'api_key' => 'test-key',
        'on_demand_type_option' => 'auto_select_lowest_fee',
    ]);
    Location::shouldReceive('orderType')->andReturn(LocationModel::DELIVERY);
    $location = LocationModel::factory()->make();
    Location::shouldReceive('current')->andReturn($location);
    $userLocationMock = mock(\Igniter\Flame\Geolite\Model\Location::class, function($mock): void {
        $mock->shouldReceive('isValid')->andReturn(true);
        $mock->shouldReceive('getFormattedAddress')->andReturn('456 Customer St');
    });
    Location::shouldReceive('userPosition')->andReturn($userLocationMock);
    Location::shouldReceive('orderDateTime')->andReturn(now());
    $coveredArea = mock(CoveredArea::class, function($mock): void {
        $mock->shouldReceive('deliveryAmount')->andReturn(5.00);
    });
    Location::shouldReceive('coveredArea')->andReturn($coveredArea);
    Cart::shouldReceive('subtotal')->andReturn(25.00);
    Http::fake([
        'https://api.shipday.com/on-demand/services/availability' => Http::response([
            ['name' => 'DoorDash', 'error' => false], // No fee in response
        ]),
    ]);

    $condition = new OnDemandDelivery;
    $result = $condition->beforeApply();

    expect($result)->toBeTrue()
        ->and($condition->getActions())->toBe([['value' => '+5']])
        ->and($condition->getValue())->toBe('Free');
});

it('handles exception when getting available service fails', function(): void {
    Settings::set([
        'delivery_type' => 'on_demand',
        'api_key' => 'test-key',
    ]);
    Location::shouldReceive('orderType')->andReturn(LocationModel::DELIVERY);
    $location = LocationModel::factory()->make();
    Location::shouldReceive('current')->andReturn($location);
    Location::shouldReceive('userPosition')->andReturn(\Igniter\Flame\Geolite\Model\Location::createFromArray([
        'formattedAddress' => '456 Customer St',
    ]));
    Location::shouldReceive('orderDateTime')->andReturn(now());
    Http::fake([
        'https://api.shipday.com/on-demand/services/availability' => Http::response(['error' => 'Service unavailable'], 500),
    ]);

    $condition = new OnDemandDelivery;
    $result = $condition->beforeApply();

    expect($result)->toBeFalse();
});

it('does not show error alert twice when exception occurs multiple times', function(): void {
    Settings::set([
        'delivery_type' => 'on_demand',
        'api_key' => 'test-key',
    ]);
    Location::shouldReceive('orderType')->andReturn(LocationModel::DELIVERY);
    $location = LocationModel::factory()->make();
    Location::shouldReceive('current')->andReturn($location);
    Location::shouldReceive('userPosition')->andReturn(\Igniter\Flame\Geolite\Model\Location::createFromArray([
        'formattedAddress' => '456 Customer St',
    ]));
    Location::shouldReceive('orderDateTime')->andReturn(now());
    Http::fake([
        'https://api.shipday.com/on-demand/services/availability' => Http::response(['error' => 'Service unavailable'], 500),
    ]);

    $condition1 = new OnDemandDelivery;
    $condition1->beforeApply();

    $condition2 = new OnDemandDelivery;
    $condition2->beforeApply();

    expect($condition2->beforeApply())->toBeFalse();
});

it('returns correct actions with delivery charge', function(): void {
    Settings::set([
        'delivery_type' => 'on_demand',
        'api_key' => 'test-key',
        'on_demand_type_option' => 'auto_select_lowest_fee',
    ]);
    Location::shouldReceive('orderType')->andReturn(LocationModel::DELIVERY);
    $location = LocationModel::factory()->make();
    Location::shouldReceive('current')->andReturn($location);
    $userLocationMock = mock(\Igniter\Flame\Geolite\Model\Location::class, function($mock): void {
        $mock->shouldReceive('isValid')->andReturn(true);
        $mock->shouldReceive('getFormattedAddress')->andReturn('456 Customer St');
    });
    Location::shouldReceive('userPosition')->andReturn($userLocationMock);
    Location::shouldReceive('orderDateTime')->andReturn(now());
    Http::fake([
        'https://api.shipday.com/on-demand/services/availability' => Http::response([
            ['name' => 'DoorDash', 'fee' => 7.25, 'error' => false],
        ]),
    ]);

    $condition = new OnDemandDelivery;
    $condition->beforeApply();

    expect($condition->getActions())->toBe([['value' => '+7.25']]);
});

it('clears internal cache', function(): void {
    OnDemandDelivery::clearInternalCache();

    expect(OnDemandDelivery::getDeliveryService())->toBeNull();
});

/** Sets the storefront up for an on-demand quote to the address held in $address. */
function quoteToAddress(string &$address): void
{
    Settings::set([
        'delivery_type' => 'on_demand',
        'api_key' => 'test-key',
        'on_demand_type_option' => 'auto_select_lowest_fee',
    ]);

    Location::shouldReceive('orderType')->andReturn(LocationModel::DELIVERY);
    Location::shouldReceive('current')->andReturn(LocationModel::factory()->make());
    Location::shouldReceive('userPosition')->andReturn(mock(\Igniter\Flame\Geolite\Model\Location::class, function($mock) use (&$address): void {
        $mock->shouldReceive('isValid')->andReturn(true);
        $mock->shouldReceive('getFormattedAddress')->andReturnUsing(function() use (&$address): string {
            return $address;
        });
    }));
    Location::shouldReceive('orderDateTime')->andReturn(now()->startOfMinute());
}

it('quotes each customer their own delivery', function(): void {
    $address = '1 First St';
    quoteToAddress($address);
    Http::fakeSequence('https://api.shipday.com/on-demand/services/availability')
        ->push([['name' => 'DoorDash', 'fee' => 3.50, 'error' => false]])
        ->push([['name' => 'DoorDash', 'fee' => 9.00, 'error' => false]]);

    $condition = new OnDemandDelivery;
    expect($condition->beforeApply())->toBeTrue()
        ->and($condition->getActions())->toBe([['value' => '+3.5']]);

    // The cart applies conditions several times a request: one quote per estimate.
    expect((new OnDemandDelivery)->beforeApply())->toBeTrue();
    Http::assertSentCount(1);

    // A later request, from another customer, in the same long-running worker.
    app()->instance('request', Request::create('/checkout'));
    $address = '99 Second Ave';

    $condition = new OnDemandDelivery;
    expect($condition->beforeApply())->toBeTrue()
        ->and($condition->getActions())->toBe([['value' => '+9']])
        ->and(OnDemandDelivery::getDeliveryService()['fee'])->toBe(9);
    Http::assertSentCount(2);
});

it('quotes again within a request when the delivery address changes', function(): void {
    $address = '1 First St';
    quoteToAddress($address);
    Http::fakeSequence('https://api.shipday.com/on-demand/services/availability')
        ->push([['name' => 'DoorDash', 'fee' => 3.50, 'error' => false]])
        ->push([['name' => 'DoorDash', 'fee' => 9.00, 'error' => false]]);

    expect((new OnDemandDelivery)->beforeApply())->toBeTrue();

    $address = '99 Second Ave';
    $condition = new OnDemandDelivery;

    expect($condition->beforeApply())->toBeTrue()
        ->and($condition->getActions())->toBe([['value' => '+9']]);
});

it("starts each request without the previous request's error", function(): void {
    $address = '1 First St';
    quoteToAddress($address);
    Http::fake(['https://api.shipday.com/on-demand/services/availability' => Http::response([], 500)]);

    expect((new OnDemandDelivery)->beforeApply())->toBeFalse()
        ->and(flash()->messages())->toHaveCount(1);
    expect((new OnDemandDelivery)->beforeApply())->toBeFalse()
        ->and(flash()->messages())->toHaveCount(1);

    app()->instance('request', Request::create('/checkout'));
    flash()->clear();

    expect((new OnDemandDelivery)->beforeApply())->toBeFalse()
        ->and(flash()->messages())->toHaveCount(1);
});

