<?php

declare(strict_types=1);

namespace App\Agent\Infrastructure\Billing;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

/** A separate runtime-role connection keeps charges independent of job rollbacks. */
final class UsageLedgerConnectionFactory
{
    public static function create(Connection $connection): Connection
    {
        /** @var array{dbname?: string, url?: string} $params */
        $params = $connection->getParams();

        return DriverManager::getConnection($params);
    }
}
