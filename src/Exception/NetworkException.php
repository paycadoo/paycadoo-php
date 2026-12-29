<?php

declare(strict_types=1);

namespace Paycadoo\Exception;

/** No response: DNS, TLS, a refused or broken connection. A write may still have been applied. */
class NetworkException extends PaycadooException
{
}
