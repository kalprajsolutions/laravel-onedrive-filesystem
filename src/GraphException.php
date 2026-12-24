<?php

declare(strict_types=1);

namespace KalprajSolutions\LaravelOnedriveFilesystem;

use RuntimeException;
use Throwable;

class GraphException extends RuntimeException
{
    private int $statusCode;

    public function __construct(string $message, int $statusCode = 0, ?Throwable $previous = null)
    {
        parent::__construct($message, $statusCode, $previous);

        $this->statusCode = $statusCode;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function isNotFound(): bool
    {
        return $this->statusCode === 404;
    }
}
