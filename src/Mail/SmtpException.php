<?php
declare(strict_types=1);

namespace OpenGraph\Mail;

final class SmtpException extends \RuntimeException
{
    /** @param list<string> $transcript */
    public function __construct(string $message, public readonly array $transcript)
    {
        parent::__construct($message);
    }
}
