<?php

namespace EcomManager\Sdk\Laravel;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \EcomManager\Sdk\Result order(array $order)
 * @method static \EcomManager\Sdk\Result event(string $name, array $data = [])
 * @method static void eventLater(string $name, array $data = [])
 * @method static \EcomManager\Sdk\Result custom(string $name, array $data = [], array $platforms = [])
 * @method static array context()
 *
 * @see \EcomManager\Sdk\Client
 */
final class EcomManager extends Facade {

	protected static function getFacadeAccessor(): string {
		return 'ecommanager';
	}
}
