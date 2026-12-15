<?php
declare(strict_types=1);

namespace Amwal\Payments\Exception;

use RuntimeException;

/**
 * Thrown when a call to the Amwal API fails (HTTP >= 400, invalid response, ...).
 * The message comes from the gateway and must not be shown to customers.
 */
class AmwalApiException extends RuntimeException
{
    /**
     * @param array<mixed> $response Decoded response body, if any.
     */
    public function __construct(
        string $message,
        private readonly int $statusCode = 0,
        private readonly array $response = [],
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $statusCode, $previous);
    }

    /**
     * What Amwal answered, for the browser console of a merchant who switched on debug mode: whether an Amwal
     * call is behind the error, its HTTP status, Amwal's own message and body, and the first trace lines.
     * Nothing here is ever sent unless debug mode is on (see the controllers); the secret keys are never part
     * of an exception, only Amwal's reply.
     *
     * @return array<string, mixed>|null null when no Amwal API call is behind the error
     */
    public static function describe(\Throwable $error): ?array
    {
        for ($e = $error; $e !== null; $e = $e->getPrevious()) {
            if (!$e instanceof self) {
                continue;
            }

            return [
                'source' => 'amwal-api',
                'status' => $e->getStatusCode(),
                'message' => mb_substr($e->getMessage(), 0, 500),
                'response' => json_decode((string)json_encode($e->getResponse()), true),
                'trace' => array_slice(explode("\n", $e->getTraceAsString()), 0, 12),
            ];
        }

        return null;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * @return array<mixed>
     */
    public function getResponse(): array
    {
        return $this->response;
    }
}
