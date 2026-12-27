<?php

namespace DnsManager\Exception;

/** Base of everything this module throws on purpose. */
class DnsException extends \RuntimeException
{
    /** A change too large for one request was made in part before this happened. */
    public bool $partly = false;
}
