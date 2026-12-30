<?php
declare(strict_types=1);

namespace Denavand\Http;

use Denavand\Payment\PaymentService;
use InvalidArgumentException;
use Throwable;

/**
 * REST Controller skeleton mapping DENAVAND's payment gateway endpoints to PaymentService.
 *
 * Attach your existing authentication/RBAC middleware and order repository callbacks:
 *  - GET    /api/admin/payment-gateways
 *  - POST   /api/admin/payment-gateways
 *  - PUT    /api/admin/payment-gateways/{id}
 *  - DELETE /api/admin/payment-gateways/{id}
 *  - POST   /api/admin/payment-gateways/{id}/test
 *  - GET    /api/checkout/payment-methods          (public-safe active gateway summary only)
 *  - POST   /api/checkout/payment
 *  - GET    /api/payment/callback/{provider}
 *  - GET    /api/checkout/payment-status
 */
final class PaymentController
{
    public function __construct(
        private PaymentService $service,
        private string $appBaseUrl
    ) {
    }

    /**
     * GET /api/admin/payment-gateways
     * Requires existing admin RBAC permission: `payment_gateways.manage`
     *
     * @param callable(): array{userId: int, ip: ?string} $requireAdminRbac
     */
    public function adminIndex(callable $requireAdminRbac): void
    {
        $requireAdminRbac();
        $this->sendJson(200, $this->service->listAdminGateways());
    }

    /**
     * POST /api/admin/payment-gateways
     *
     * @param callable(): array{userId: int, ip: ?string} $requireAdminRbac
     * @param callable(): void $verifyCsrfOrigin
     */
    public function adminStore(callable $requireAdminRbac, callable $verifyCsrfOrigin): void
    {
        $verifyCsrfOrigin();
        $actor = $requireAdminRbac();
        $body = $this->readJsonBody();

        try {
            $gateway = $this->service->createGateway($body, $actor['userId'], $actor['ip']);
            $this->sendJson(201, ['ok' => true, 'gateway' => $gateway]);
        } catch (InvalidArgumentException $e) {
            $this->sendJson(422, ['ok' => false, 'message' => $e->getMessage()]);
        } catch (Throwable) {
            $this->sendJson(500, ['ok' => false, 'message' => 'خطای داخلی سرور هنگام ذخیره درگاه پرداخت.']);
        }
    }

    /**
     * PUT /api/admin/payment-gateways/{id}
     *
     * @param callable(): array{userId: int, ip: ?string} $requireAdminRbac
     * @param callable(): void $verifyCsrfOrigin
     */
    public function adminUpdate(int $id, callable $requireAdminRbac, callable $verifyCsrfOrigin): void
    {
        $verifyCsrfOrigin();
        $actor = $requireAdminRbac();
        $body = $this->readJsonBody();

        try {
            $gateway = $this->service->updateGateway($id, $body, $actor['userId'], $actor['ip']);
            $this->sendJson(200, ['ok' => true, 'gateway' => $gateway]);
        } catch (InvalidArgumentException $e) {
            $this->sendJson(422, ['ok' => false, 'message' => $e->getMessage()]);
        } catch (Throwable) {
            $this->sendJson(500, ['ok' => false, 'message' => 'خطای داخلی سرور هنگام به‌روزرسانی درگاه.']);
        }
    }

    /**
     * DELETE /api/admin/payment-gateways/{id}
     *
     * @param callable(): array{userId: int, ip: ?string} $requireAdminRbac
     * @param callable(): void $verifyCsrfOrigin
     */
    public function adminDelete(int $id, callable $requireAdminRbac, callable $verifyCsrfOrigin): void
    {
        $verifyCsrfOrigin();
        $actor = $requireAdminRbac();

        try {
            $this->service->deleteGateway($id, $actor['userId'], $actor['ip']);
            $this->sendJson(200, ['ok' => true, 'message' => 'درگاه پرداخت حذف شد.']);
        } catch (InvalidArgumentException $e) {
            $this->sendJson(404, ['ok' => false, 'message' => $e->getMessage()]);
        } catch (Throwable) {
            $this->sendJson(500, ['ok' => false, 'message' => 'امکان حذف این درگاه به دلیل سوابق تراکنش یا خطای سرور وجود ندارد.']);
        }
    }

    /**
     * POST /api/admin/payment-gateways/{id}/test
     *
     * @param callable(): array{userId: int, ip: ?string} $requireAdminRbac
     * @param callable(): void $verifyCsrfOrigin
     */
    public function adminTestConnection(int $id, callable $requireAdminRbac, callable $verifyCsrfOrigin): void
    {
        $verifyCsrfOrigin();
        $actor = $requireAdminRbac();

        try {
            $res = $this->service->testGatewayConnection($id, $actor['userId'], $actor['ip']);
            $this->sendJson($res['supported'] ? 200 : 501, $res);
        } catch (InvalidArgumentException $e) {
            $this->sendJson(404, ['ok' => false, 'message' => $e->getMessage()]);
        } catch (Throwable) {
            $this->sendJson(500, ['ok' => false, 'message' => 'خطا در بررسی اتصال درگاه پرداخت.']);
        }
    }

    /**
     * GET /api/checkout/payment-methods
     * Public-safe endpoint returning active gateway labels only (zero secrets).
     */
    public function publicCheckoutMethods(): void
    {
        $this->sendJson(200, [
            'ok' => true,
            'methods' => $this->service->listPublicCheckoutMethods(),
        ]);
    }

    /**
     * POST /api/checkout/payment
     * `$createPendingOrder` MUST validate cart items, compute prices/discounts from MySQL,
     * and persist a pending order row BEFORE requesting the payment gateway session.
     *
     * @param callable(): void $verifyCsrfOrigin
     * @param callable(array<string, mixed>): array{orderId: string, amountToman: int, customerMobile: string, description: string, gatewayId?: int, idempotencyKey: string} $createPendingOrder
     */
    public function initiatePayment(callable $verifyCsrfOrigin, callable $createPendingOrder): void
    {
        $verifyCsrfOrigin();
        $body = $this->readJsonBody();

        try {
            $serverOrder = $createPendingOrder($body);
            $res = $this->service->initiateCheckoutPayment($serverOrder);
            $this->sendJson($res['ok'] ? 200 : 503, $res);
        } catch (InvalidArgumentException $e) {
            $this->sendJson(422, ['ok' => false, 'message' => $e->getMessage()]);
        } catch (Throwable) {
            $this->sendJson(500, ['ok' => false, 'message' => 'خطای داخلی سرور هنگام ایجاد تراکنش پرداخت.']);
        }
    }

    /**
     * GET /api/payment/callback/{provider}
     * Verifies server-to-server with provider FIRST, then redirects browser to checkout result view.
     * Redirect query params are strictly for display — frontend MUST re-query server status endpoint.
     *
     * @param callable(string, array<string, mixed>): void $markOrderPaid
     */
    public function handleCallback(string $providerKey, callable $markOrderPaid): void
    {
        // Different Iranian PSPs name the authority/token param differently (Authority, trackId, id, Token, RefId).
        $authority = trim((string) (
            $_GET['Authority']
            ?? $_GET['trackId']
            ?? $_GET['id']
            ?? $_POST['Token']
            ?? $_POST['RefId']
            ?? ''
        ));

        if ($authority === '') {
            $this->redirectToResult('invalid', '', 0);
            return;
        }

        try {
            $params = array_merge($_GET, $_POST);
            $result = $this->service->verifyCallback($providerKey, $authority, $params, $markOrderPaid);
            $this->redirectToResult(
                (string) ($result['status'] ?? 'failed'),
                (string) ($result['orderId'] ?? ''),
                (int) ($result['transactionId'] ?? 0)
            );
        } catch (Throwable) {
            $this->redirectToResult('error', '', 0);
        }
    }

    public function paymentStatus(): void
    {
        $orderId=trim((string)($_GET['orderId']??''));$txId=(int)($_GET['tx']??0);$authHeader=(string)($_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'');$token=preg_match('/^Bearer ([A-Za-z0-9_-]{40,128})$/',$authHeader,$m)?$m[1]:'';
        try{$result=$this->service->getPublicPaymentStatus($orderId,$txId,$token);$this->sendJson(200,['ok'=>true]+$result);}
        catch(InvalidArgumentException){$this->sendJson(401,['ok'=>false,'verifiedByServer'=>false,'status'=>'unverified','message'=>'مجوز استعلام وضعیت پرداخت معتبر نیست.']);}
        catch(Throwable){$this->sendJson(500,['ok'=>false,'verifiedByServer'=>false,'status'=>'unverified','message'=>'استعلام وضعیت پرداخت موقتاً ناموفق است.']);}
    }

    private function redirectToResult(string $status, string $orderId, int $txId): void
    {
        $query = http_build_query([
            'payment_result' => $status,
            'order' => $orderId,
            'tx' => $txId > 0 ? (string) $txId : '',
        ]);
        header('Location: ' . rtrim($this->appBaseUrl, '/') . '/pages/checkout.html?' . $query, true, 302);
        exit;
    }

    /**
     * @return array<string, mixed>
     */
    private function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('بدنه درخواست باید JSON معتبر باشد.');
        }
        return $decoded;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function sendJson(int $status, array $payload): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    }
}
