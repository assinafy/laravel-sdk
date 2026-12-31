<?php

declare(strict_types=1);

namespace Assinafy\Laravel\Exceptions;

use Assinafy\SDK\Exceptions\AssinafyException;

/** The connection can no longer be renewed: send its owner through the OAuth flow again. */
class ReconnectRequiredException extends AssinafyException
{
}
