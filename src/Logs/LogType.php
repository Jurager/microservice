<?php

declare(strict_types=1);

namespace Jurager\Microservice\Logs;

/**
 * The kinds of records kept in the log store, one list per kind.
 */
enum LogType: string
{
    case Laravel = 'laravel';
    case Query = 'query';
    case Microservice = 'microservice';
    case Queue = 'queue';
    case Schedule = 'schedule';
}
