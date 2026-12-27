<?php

declare(strict_types=1);

namespace FirebirdPure\Dbal;

use Doctrine\DBAL\Driver\API\ExceptionConverter as ExceptionConverterInterface;
use Doctrine\DBAL\Driver\Exception as DriverExceptionInterface;
use Doctrine\DBAL\Exception as E;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Query;

/**
 * Turns server errors into DBAL's exceptions by their ISC status codes, which this library has (the extensions give
 * only the SQLCODE and the text).
 */
final class ExceptionConverter implements ExceptionConverterInterface
{
    /** @var array<int,class-string<DriverException>> */
    private const BY_CODE = [
        335544665 => E\UniqueConstraintViolationException::class, // violation of PRIMARY or UNIQUE KEY constraint
        335544349 => E\UniqueConstraintViolationException::class, // attempt to store duplicate value in unique index
        335544466 => E\ForeignKeyConstraintViolationException::class, // violation of FOREIGN KEY constraint
        335544838 => E\ForeignKeyConstraintViolationException::class, // Foreign key reference target does not exist
        335544839 => E\ForeignKeyConstraintViolationException::class, // Foreign key references are present for the record
        335544558 => E\ConstraintViolationException::class, // Operation violates CHECK constraint
        335544580 => E\TableNotFoundException::class, // Table unknown
        336068914 => E\TableNotFoundException::class, // Table @1 does not exist
        336397206 => E\TableNotFoundException::class, // Table @1 does not exist
        336068849 => E\TableNotFoundException::class, // Table @1 not found
        336068740 => E\TableExistsException::class, // Table @1 already exists
        335544578 => E\InvalidFieldNameException::class, // Column unknown
        336003085 => E\NonUniqueFieldNameException::class, // Ambiguous field name between @1 and @2
        335544634 => E\SyntaxErrorException::class, // Token unknown - line @1, column @2
        335544612 => E\SyntaxErrorException::class, // Token unknown
        335544336 => E\DeadlockException::class, // deadlock
        335544510 => E\LockWaitTimeoutException::class, // lock time-out on wait transaction
        335544345 => E\LockWaitTimeoutException::class, // lock conflict on no wait transaction
        336068822 => E\DatabaseObjectNotFoundException::class, // Sequence @1 not found
        336068916 => E\DatabaseObjectNotFoundException::class, // Generator/Sequence @1 does not exist
        336068662 => E\DatabaseObjectNotFoundException::class, // View @1 not found
        336068913 => E\DatabaseObjectNotFoundException::class, // View @1 does not exist
        336397207 => E\DatabaseObjectNotFoundException::class, // View @1 does not exist
        336068859 => E\DatabaseObjectExistsException::class, // Index @1 already exists
        336068862 => E\DatabaseObjectExistsException::class, // Sequence @1 already exists
        335544721 => E\ConnectionException::class, // Unable to complete network request to host
        335544727 => E\ConnectionLost::class, // Error writing data to the connection
        335544741 => E\ConnectionLost::class, // connection lost to database
        335544856 => E\ConnectionLost::class, // connection shutdown
        335544421 => E\ConnectionException::class, // connection rejected by remote interface
        335544472 => E\ConnectionException::class, // Your user name and password are not defined
    ];

    public function convert(DriverExceptionInterface $exception, ?Query $query): DriverException
    {
        $codes = $exception instanceof Exception ? $exception->gdsCodes : [];
        // the most specific code decides: Firebird puts the general ones first
        foreach (array_reverse($codes) as $code) {
            if ($code === 335544347) { // validation error for column @1, value "@2"
                if (str_contains($exception->getMessage(), '*** null ***')) {
                    return new E\NotNullConstraintViolationException($exception, $query);
                }
                continue;
            }
            if (isset(self::BY_CODE[$code])) {
                $class = self::BY_CODE[$code];
                return new $class($exception, $query);
            }
        }
        return new DriverException($exception, $query);
    }
}
