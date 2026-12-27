<?php

namespace DnsManager\Exception;

/** The client cannot have a zone of this name, see Zones::refusal(). */
class NameTaken extends DnsException
{
}
