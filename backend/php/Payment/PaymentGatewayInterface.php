<?php
declare(strict_types=1);

namespace Denavand\Payment;

/**
 * Contract that every Iranian (or future international) payment provider adapter implements.
 * Adding a new PSP requires only creating a class implementing this interface and registering
 * it inside PaymentGatewayRegistry.
 */
interface PaymentGatewayInterface
{
    public function getProviderKey(): string;

    /**
     * Public provider metadata (safe to send to Admin UI).
     *
     * @return array{
     *   key: string,
     *   name: string,
     *   region: string,
     *   description: string,
     *   supportsSandbox: bool,
     *   supportsConnectionTest: bool,
     *   allowedRedirectHosts: string[],
     *   credentialFields: array<int, array{
     *     name: string,
     *     label: string,
     *     required: bool,
     *     secret: bool,
     *     placeholder: string
     *   }>
     * }
     */
    public function getMetadata(): array;

    /**
     * Validates decrypted configuration fields without performing network I/O.
     *
     * @param array<string, string> $credentials
     * @return array{ok: bool, errors: array<string, string>}
     */
    public function validateCredentials(array $credentials, string $environment): array;

    /**
     * Tests connectivity against the provider API when supported.
     * Adapters without real integration yet MUST return supported=false, ok=false.
     *
     * @param array<string, string> $credentials
     * @return array{supported: bool, ok: bool, status: string, message: string}
     */
    public function testConnection(array $credentials, string $environment): array;

    /**
     * Requests a payment session/authority from the provider server-to-server.
     *
     * @param array<string, mixed> $context  orderId, amountIrr, amountToman, callbackUrl, mobile, description, idempotencyKey
     * @param array<string, string> $credentials
     * @return array{
     *   ok: bool,
     *   authority?: string,
     *   redirectUrl?: string,
     *   gatewayStatusCode?: string,
     *   errorMessage?: string
     * }
     */
    public function initiatePayment(array $context, array $credentials, string $environment): array;

    /**
     * Performs independent server-to-server verification of a returning callback.
     * Implementations MUST verify amount and authority/reference directly with the PSP API
     * and MUST NEVER rely solely on browser query parameters.
     *
     * @param array<string, mixed> $transaction   Stored DB transaction row
     * @param array<string, mixed> $callbackQuery Incoming GET/POST callback parameters
     * @param array<string, string> $credentials
     * @return array{
     *   verified: bool,
     *   status: string,
     *   referenceId?: string,
     *   verifiedAmountIrr?: int,
     *   cardPanMasked?: string,
     *   gatewayStatusCode?: string,
     *   sanitizedMeta?: array<string, mixed>,
     *   errorMessage?: string
     * }
     */
    public function verifyCallback(
        array $transaction,
        array $callbackQuery,
        array $credentials,
        string $environment
    ): array;
}
