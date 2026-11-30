<?php

declare(strict_types=1);

namespace App\Controller;

use App\ProductMetrics\IntakeFailure;
use App\ProductMetrics\IntakePayload;
use App\ProductMetrics\ProductMetricsStore;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class ProductMetricsIntakeController
{
    #[Route('/api/v1/product-metrics', name: 'app_product_metrics_intake', methods: ['POST'])]
    public function __invoke(Request $request, ProductMetricsStore $store): JsonResponse
    {
        try {
            $authorization = $request->headers->get('Authorization', '');
            if (!preg_match('/\A(?i:Bearer) (pi_pm_[a-f0-9]{64})\z/', $authorization, $matches)) {
                throw new IntakeFailure(401, 'unauthorized');
            }
            $result = $store->receive($matches[1], $request->headers->get('Idempotency-Key', ''), static fn () => self::payload($request));

            return new JsonResponse([
                'snapshot_id' => $result['id'], 'revision' => $result['revision'],
            ], $result['created'] ? 201 : 200);
        } catch (IntakeFailure $failure) {
            $headers = $failure->status === 401 ? ['WWW-Authenticate' => 'Bearer realm="product-metrics"'] : [];

            return new JsonResponse(['error' => $failure->getMessage()], $failure->status, $headers);
        }
    }

    private static function payload(Request $request): IntakePayload
    {
        $contentType = explode(';', $request->headers->get('Content-Type', ''), 2)[0];
        if (strtolower(trim($contentType)) !== 'application/json') {
            throw new IntakeFailure(415, 'unsupported_media_type');
        }
        $stream = $request->getContent(true);
        $json = stream_get_contents($stream, IntakePayload::MAX_BYTES + 1);
        fclose($stream);
        if ($json === false) {
            throw new IntakeFailure(400, 'invalid_json');
        }
        if (strlen($json) > IntakePayload::MAX_BYTES) {
            throw new IntakeFailure(413, 'payload_too_large');
        }

        return IntakePayload::parse($json);
    }
}
