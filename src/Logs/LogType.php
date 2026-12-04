<?php

declare(strict_types=1);

namespace Jurager\Microservice\Logs;

/**
 * The kinds of records kept in a container's log files, one file per kind and day.
 */
enum LogType: string
{
    case Laravel = 'laravel';
    case Query = 'query';
    case Microservice = 'microservice';
    case Queue = 'queue';
    case Schedule = 'schedule';
}
