<?php

namespace App\Controller;

use App\Service\SchemaSimplifierService;
use App\Service\SchemaValidatorService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/schema', name: 'api_schema_')]
class SchemaController extends AbstractController
{
    public function __construct(
        private readonly SchemaSimplifierService $simplifier,
        private readonly SchemaValidatorService  $validator,
    ) {}

    #[Route('/', name: 'home')]
    public function home(): Response
    {
        return $this->render('home/index.html.twig');
    }

    // ─── POST /api/schema/simplify ─────────────────────────
    /**
     * Converts a complex allOf schema into a human-readable structure.
     *
     * Request body (JSON):
     * {
     *   "allOf": [ { "if": {...}, "then": {...} }, ... ]
     * }
     * — OR —
     * [ { "if": {...}, "then": {...} }, ... ]
     *
     * Response:
     * {
     *   "success": true,
     *   "total_rules": 19,
     *   "rules": [ { "rule": 1, "type": "conditional", "if": "...", "then": [...] }, ... ]
     * }
     */
    #[Route('/simplify', name: 'simplify', methods: ['POST'])]
    public function simplify(Request $request): JsonResponse
    {
        $body = $this->parseJsonBody($request);
        if ($body instanceof JsonResponse) return $body;   // error response

        $allOf = $this->extractAllOf($body);
        if ($allOf instanceof JsonResponse) return $allOf; // error response

        $rules = $this->simplifier->simplifyAllOf($allOf);

        return $this->json([
            'success'     => true,
            'total_rules' => count($rules),
            'rules'       => $rules,
        ]);
    }

    // ─── POST /api/schema/validate ─────────────────────────
    /**
     * Validates a product payload against allOf schema rules.
     *
     * Request body (JSON):
     * {
     *   "schema": [ { "if": {...}, "then": {...} }, ... ],
     *   "payload": {
     *     "attributes": {
     *       "age_range_description": [...],
     *       "headwear_size": [...],
     *       ...
     *     }
     *   }
     * }
     *
     * Response:
     * {
     *   "success": true,
     *   "summary": { "total_rules_evaluated": 19, "missing_count": 2, ... },
     *   "all_required_fields": ["age_range_description", ...],
     *   "missing_required_fields": ["headwear_size", ...],
     *   "forbidden_field_violations": [],
     *   "active_constraints": [],
     *   "rule_trace": { "headwear_size": ["IF ... → REQUIRE headwear_size"] }
     * }
     */
    #[Route('/validate', name: 'validate', methods: ['POST'])]
    public function validate(Request $request): JsonResponse
    {
        $body = $this->parseJsonBody($request);
        if ($body instanceof JsonResponse) return $body;

        // Extract schema (allOf)
        if (!isset($body['schema'])) {
            return $this->errorResponse('Missing "schema" key in request body.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $allOf = $this->extractAllOf($body['schema']);
        if ($allOf instanceof JsonResponse) return $allOf;

        // Extract payload
        if (!isset($body['payload'])) {
            return $this->errorResponse('Missing "payload" key in request body.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $payload = $body['payload'];
        if (!is_array($payload)) {
            return $this->errorResponse('"payload" must be a JSON object.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $result = $this->validator->validate($allOf, $payload);

        return $this->json(array_merge(['success' => true], $result));
    }

    // ─── Helpers ───────────────────────────────────────────

    /**
     * Decode JSON request body and return array or error JsonResponse.
     */
    private function parseJsonBody(Request $request): array|JsonResponse
    {
        $content = $request->getContent();

        if (empty($content)) {
            return $this->errorResponse('Request body is empty.', Response::HTTP_BAD_REQUEST);
        }

        $data = json_decode($content, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return $this->errorResponse(
                'Invalid JSON: ' . json_last_error_msg(),
                Response::HTTP_BAD_REQUEST
            );
        }

        if (!is_array($data)) {
            return $this->errorResponse('Request body must be a JSON object or array.', Response::HTTP_BAD_REQUEST);
        }

        return $data;
    }

    /**
     * Extract allOf array from either:
     *   - bare array:         [ {...}, {...} ]
     *   - object with key:    { "allOf": [ {...} ] }
     */
    private function extractAllOf(mixed $input): array|JsonResponse
    {
        if (is_array($input) && isset($input['allOf'])) {
            $allOf = $input['allOf'];
        } elseif (is_array($input) && (empty($input) || array_is_list($input))) {
            $allOf = $input;
        } else {
            return $this->errorResponse(
                'Schema must be a JSON array or an object with an "allOf" key.',
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        if (!is_array($allOf)) {
            return $this->errorResponse('"allOf" must be an array.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $allOf;
    }

    private function errorResponse(string $message, int $status = Response::HTTP_BAD_REQUEST): JsonResponse
    {
        return $this->json([
            'success' => false,
            'error'   => $message,
        ], $status);
    }
}
