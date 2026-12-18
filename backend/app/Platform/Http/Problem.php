<?php

declare(strict_types=1);

namespace App\Platform\Http;

use Illuminate\Http\JsonResponse;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * An API error, thrown anywhere and rendered as `application/problem+json` (RFC 9457):
 * `{"type": "about:blank", "title", "status", "code", "detail", "errors"?}` plus any extra members.
 * `code` must be one of ProblemCodes; `detail` is its translation, its `:placeholders` filled from $replace; or, with
 * $detailKey, that key's translation instead, for words under the same code that only this caller may read.
 */
final class Problem extends HttpException
{
    /**
     * @param  array<string, list<string>>|null  $errors  field => messages, for validation.failed
     * @param  array<string, mixed>  $extra  additional members (e.g. min_version)
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $replace  the detail's placeholders (`:date`), nothing another family may not see
     * @param  string|null  $detailKey  the detail's translation key, when not the code's own
     */
    public function __construct(
        int $status,
        public readonly string $problemCode,
        public readonly ?array $errors = null,
        public readonly array $extra = [],
        array $headers = [],
        public readonly array $replace = [],
        public readonly ?string $detailKey = null,
    ) {
        if (! in_array($problemCode, ProblemCodes::ALL, true)) {
            throw new LogicException("[{$problemCode}] is not listed in ProblemCodes.");
        }

        parent::__construct($status, $problemCode, null, $headers);
    }

    public function toResponse(): JsonResponse
    {
        $status = $this->getStatusCode();

        $body = [
            'type' => 'about:blank',
            'title' => Response::$statusTexts[$status] ?? 'Error',
            'status' => $status,
            'code' => $this->problemCode,
            'detail' => __($this->detailKey ?? $this->problemCode, $this->replace),
        ];

        if ($this->errors !== null) {
            $body['errors'] = $this->errors;
        }

        return new JsonResponse(
            $body + $this->extra,
            $status,
            ['Content-Type' => 'application/problem+json', ...$this->getHeaders()],
        );
    }
}
