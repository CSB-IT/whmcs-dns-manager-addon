<?php

namespace DnsManager\Exception;

/** The backend could not be asked, or gave no usable answer: nothing is known about the zone. Worth another try. */
class BackendUnavailable extends DnsException
{
}
