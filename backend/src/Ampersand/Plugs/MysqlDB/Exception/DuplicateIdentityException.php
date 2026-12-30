<?php

namespace Ampersand\Plugs\MysqlDB\Exception;

use Ampersand\Exception\FatalException;
use Throwable;

/**
 * The database refused a write because it gives a row the same components as another row of a
 * product type (prototype#631): MariaDB error 1062 on the unique index `identity_<table>` that
 * the compiler puts over the components. MysqlDB::addLink reports such a refusal to the
 * transaction as a violation of the identity rule; this exception only reaches the user when
 * that report cannot be made.
 */
class DuplicateIdentityException extends FatalException
{
    public function __construct(public readonly string $indexName, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }
}
