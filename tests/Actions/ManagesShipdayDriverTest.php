<?php

declare(strict_types=1);

namespace IgniterLabs\Shipday\Tests\Actions;

use Igniter\Flame\Exception\SystemException;
use Igniter\User\Models\User;
use IgniterLabs\Shipday\Classes\Client;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('returns shipday driver details when driver exists', function(): void {
    $carrier = User::factory()->create([
        'shipday_id' => 'driver123',
    ]);
    Http::fake([
        'https://api.shipday.com/carriers' => Http::response([['id' => 'abc1234', 'email' => $carrier->email]]),
    ]);

    $response = $carrier->createOrGetShipdayDriver();

    expect($response)->toBeArray()
        ->and($response['id'])->toEqual('abc1234')
        ->and($response['email'])->toEqual($carrier->email);
});

it('creates shipday driver successfully when conditions are met', function(): void {
    $carrier = User::factory()->create([
        'name' => 'Driver Name',
        'telephone' => '1234567890',
    ]);
    Http::fake([
        'https://api.shipday.com/carriers' => Http::sequence()
            ->push([])
            ->push([])
            ->push([
                ['id' => 'driver123', 'email' => $carrier->email],
            ]),
    ]);

    $response = $carrier->createAsShipdayDriver();

    expect($response)->toBeArray()
        ->and($response['id'])->toEqual('driver123')
        ->and($response['email'])->toEqual($carrier->email);
});

it('throws exception when creating shipday driver for existing driver', function(): void {
    $carrier = User::factory()->create([
        'name' => 'Driver Name',
        'shipday_id' => 'driver123',
    ]);

    expect(fn() => $carrier->createAsShipdayDriver())->toThrow(SystemException::class,
        'Driver Name is already a Shipday driver with ID driver123.',
    );
});

it('throws exception when creating shipday driver without telephone', function(): void {
    $carrier = User::factory()->create([
        'name' => 'Driver Name',
    ]);

    expect(fn() => $carrier->createAsShipdayDriver())->toThrow(SystemException::class,
        'Staff Driver Name must have a telephone number to create a Shipday driver.',
    );
});

it('throws exception when asserting shipday driver for non-existing driver', function(): void {
    $carrier = User::factory()->create([
        'name' => 'Driver Name',
    ]);
    expect(fn() => $carrier->assertShipdayDriver())->toThrow(SystemException::class,
        'Staff Driver Name is not a Shipday driver yet. See the createAsShipdayDriver method.',
    );
});

it('finds a driver it has just created, and creates it only once', function(): void {
    $driver = User::factory()->create(['name' => 'New Driver', 'telephone' => '1234567890']);
    $carriers = [['id' => 'existing', 'email' => 'existing@example.com']];
    $created = 0;
    Http::fake(['https://api.shipday.com/carriers' => function(Request $request) use (&$carriers, &$created) {
        if ($request->method() === 'POST') {
            $created++;
            $carriers[] = ['id' => 100 + $created, 'email' => $request['email']];

            return Http::response([]);
        }

        return Http::response($carriers);
    }]);

    expect($driver->createOrGetShipdayDriver()['id'] ?? null)->toEqual(101)
        ->and($driver->fresh()->shipday_id)->toEqual(101)
        ->and($driver->fresh()->createOrGetShipdayDriver()['id'])->toEqual(101)
        ->and($created)->toBe(1);
});

it('finds a driver added in Shipday after the driver list was first read', function(): void {
    Http::fake(['https://api.shipday.com/carriers' => Http::sequence()
        ->push([['id' => 'first', 'email' => 'first@example.com']])
        ->push([['id' => 'first', 'email' => 'first@example.com'], ['id' => 'second', 'email' => 'second@example.com']]),
    ]);

    expect(resolve(Client::class)->getCarrier('second@example.com'))->toBeNull()
        ->and(resolve(Client::class)->getCarrier('second@example.com')['id'])->toBe('second');
});
