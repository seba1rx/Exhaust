<?php

declare(strict_types=1);

namespace Exhaust\Support;

/**
 * Registry of named drivers/adapters built lazily, optionally bound to a contract.
 *
 *   $platforms = new DriverManager(DeliveryPlatform::class);
 *   $platforms->extend('uber', fn () => new UberEatsAdapter(Http::client()->...));
 *   $platforms->extend('pedidosya', fn () => new PedidosYaAdapter(...));
 *
 *   $platforms->driver('uber')->acceptOrder($orderId);
 *
 * Each driver is built once and reused.
 *
 * @template T of object
 */
class DriverManager
{
    /**
     * Factories by name
     * @var array<string, callable(DriverManager): T>
     */
    private array $factories = [];

    /**
     * Built drivers by name
     * @var array<string, T>
     */
    private array $drivers = [];

    /**
     * @param class-string<T>|null $contract interface every driver must implement
     * @param string|null $default driver returned by driver() without a name
     */
    public function __construct(private readonly ?string $contract = null, private ?string $default = null)
    {
    }

    /**
     * Registers (or replaces) a driver factory.
     *
     * @param string $name
     * @param callable(DriverManager): T $factory
     * @return static
     */
    public function extend(string $name, callable $factory): static
    {
        $this->factories[$name] = $factory;
        unset($this->drivers[$name]);
        return $this;
    }

    /**
     * Returns a driver, building it on first use.
     *
     * @param string|null $name null for the default driver
     * @return T
     * @throws \InvalidArgumentException when the driver is unknown or breaks the contract
     */
    public function driver(?string $name = null): object
    {
        $name ??= $this->default ?? throw new \InvalidArgumentException('No driver name given and no default driver set');

        if (isset($this->drivers[$name])) {
            return $this->drivers[$name];
        }
        if (!isset($this->factories[$name])) {
            throw new \InvalidArgumentException("Driver '{$name}' is not registered");
        }

        $driver = ($this->factories[$name])($this);
        if (!is_object($driver) || ($this->contract !== null && !$driver instanceof $this->contract)) {
            throw new \InvalidArgumentException("Driver '{$name}' must be an instance of " . ($this->contract ?? 'object'));
        }
        return $this->drivers[$name] = $driver;
    }

    /**
     * Tells whether a driver is registered.
     *
     * @param string $name
     * @return bool
     */
    public function has(string $name): bool
    {
        return isset($this->factories[$name]);
    }

    /**
     * Lists the registered driver names.
     *
     * @return array<int, string>
     */
    public function names(): array
    {
        return array_keys($this->factories);
    }

    /**
     * Sets the default driver.
     *
     * @param string $name
     * @return static
     */
    public function setDefault(string $name): static
    {
        $this->default = $name;
        return $this;
    }

    /**
     * Drops built drivers so they are rebuilt (e.g. after credentials change).
     *
     * @param string|null $name null for all
     * @return void the next driver() call rebuilds them
     */
    public function forget(?string $name = null): void
    {
        if ($name === null) {
            $this->drivers = [];
            return;
        }
        unset($this->drivers[$name]);
    }
}
