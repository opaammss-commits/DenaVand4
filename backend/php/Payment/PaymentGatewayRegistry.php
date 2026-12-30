<?php
declare(strict_types=1);

namespace Denavand\Payment;

use Denavand\Payment\Adapters\IdpayAdapter;
use Denavand\Payment\Adapters\MellatBehpardakhtAdapter;
use Denavand\Payment\Adapters\ParsianAdapter;
use Denavand\Payment\Adapters\PayPingAdapter;
use Denavand\Payment\Adapters\SadadMelliAdapter;
use Denavand\Payment\Adapters\SamanSepAdapter;
use Denavand\Payment\Adapters\ZarinpalAdapter;
use Denavand\Payment\Adapters\ZibalAdapter;
use InvalidArgumentException;

/**
 * Extensible registry for Iranian payment gateway adapters.
 * To add a new PSP, implement PaymentGatewayInterface and call register().
 */
final class PaymentGatewayRegistry
{
    /** @var array<string, PaymentGatewayInterface> */
    private array $adapters = [];

    public function __construct(bool $registerDefaults = true)
    {
        if ($registerDefaults) {
            $this->register(new ZarinpalAdapter());
            $this->register(new ZibalAdapter());
            $this->register(new IdpayAdapter());
            $this->register(new SamanSepAdapter());
            $this->register(new MellatBehpardakhtAdapter());
            $this->register(new SadadMelliAdapter());
            $this->register(new ParsianAdapter());
            $this->register(new PayPingAdapter());
        }
    }

    public function register(PaymentGatewayInterface $adapter): void
    {
        $this->adapters[$adapter->getProviderKey()] = $adapter;
    }

    public function has(string $providerKey): bool
    {
        return isset($this->adapters[$providerKey]);
    }

    public function get(string $providerKey): PaymentGatewayInterface
    {
        if (!isset($this->adapters[$providerKey])) {
            throw new InvalidArgumentException('ارائه‌دهنده پرداخت انتخاب‌شده پشتیبانی نمی‌شود.');
        }
        return $this->adapters[$providerKey];
    }

    /**
     * Returns public-safe provider catalog metadata for the Admin UI.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listMetadata(): array
    {
        $out = [];
        foreach ($this->adapters as $adapter) {
            $out[] = $adapter->getMetadata();
        }
        return $out;
    }
}
