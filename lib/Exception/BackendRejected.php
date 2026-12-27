<?php

namespace DnsManager\Exception;

/** The backend understood the request and refused it. Trying again does not help. */
class BackendRejected extends DnsException
{
}
