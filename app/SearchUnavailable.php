<?php

namespace App;

use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

final class SearchUnavailable extends HttpException
{
    public function __construct(Throwable $previous)
    {
        parent::__construct(503, 'The search does not work at the moment.', $previous);
    }
}
