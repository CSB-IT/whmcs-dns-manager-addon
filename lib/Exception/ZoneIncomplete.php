<?php

namespace DnsManager\Exception;

/** The backend has created the zone, but its records are not known to be written: a new try finds the zone there. */
final class ZoneIncomplete extends BackendUnavailable
{
}
