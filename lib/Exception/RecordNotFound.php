<?php

namespace DnsManager\Exception;

/** The record is not in the zone (any more): somebody may have changed it since it was read. */
class RecordNotFound extends DnsException
{
}
