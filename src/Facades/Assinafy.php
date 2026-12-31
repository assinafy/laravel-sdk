<?php

declare(strict_types=1);

namespace Assinafy\Laravel\Facades;

use Assinafy\SDK\AssinafyClient;
use Illuminate\Support\Facades\Facade;

/**
 * Calls the {@see \Assinafy\Laravel\Assinafy} manager, which forwards everything it does not
 * define to the configured workspace client: `Assinafy::documents()->get('document-id')`.
 *
 * @mixin \Assinafy\Laravel\Assinafy
 *
 * @see \Assinafy\Laravel\Assinafy
 * @see AssinafyClient
 */
class Assinafy extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Assinafy\Laravel\Assinafy::class;
    }
}
