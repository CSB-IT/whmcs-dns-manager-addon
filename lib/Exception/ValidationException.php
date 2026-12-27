<?php

namespace DnsManager\Exception;

/** Wrong input. The reason is a stable code for translations, the message is English. */
class ValidationException extends DnsException
{
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly string $field = 'content',
        /** Of the zone file it is about. */
        public readonly ?int $inputLine = null,
    ) {
        parent::__construct($message);
    }
}
