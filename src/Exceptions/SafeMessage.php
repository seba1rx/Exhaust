<?php

declare(strict_types=1);

namespace Exhaust\Exceptions;

/**
 * Describes an exception without leaking data, for logs and the console.
 *
 * A database error (Illuminate QueryException, PDOException) is reduced to its
 * SQLSTATE and the driver message with quoted values masked: never the SQL nor
 * its bindings, which can hold password hashes or personal data. Other
 * exceptions keep their message.
 *
 *   SafeMessage::of($e);   // "QueryException [23000]: Duplicate entry '?' for key 'users.email'"
 */
final class SafeMessage
{
    /**
     * Returns a one-line description that is safe to log or print.
     *
     * @param \Throwable $e
     * @return string "ShortClass: message" or "ShortClass [SQLSTATE]: driver message"
     */
    public static function of(\Throwable $e): string
    {
        $class = (new \ReflectionClass($e))->getShortName();
        $pdo = self::pdoCause($e);
        if ($pdo === null) {
            return $class . ': ' . $e->getMessage();
        }

        $info = $pdo->errorInfo ?? null;
        $state = is_array($info) && isset($info[0]) ? (string) $info[0] : (string) $pdo->getCode();
        $driver = is_array($info) && isset($info[2]) ? (string) $info[2] : self::withoutSql($pdo->getMessage());
        return sprintf('%s [%s]: %s', $class, $state, self::maskValues($driver));
    }

    /**
     * The message of a throwable, without SQL nor values when the database is behind it.
     * Unlike of(), it keeps the plain message of any other error.
     *
     * @param \Throwable $e
     * @return string
     */
    public static function message(\Throwable $e): string
    {
        return self::pdoCause($e) === null ? $e->getMessage() : self::of($e);
    }

    /**
     * Finds the PDOException behind a database error.
     *
     * @param \Throwable $e
     * @return \PDOException|null null when it is not a database error
     */
    private static function pdoCause(\Throwable $e): ?\PDOException
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof \PDOException) {
                return $current;
            }
        }
        return null;
    }

    /**
     * Cuts the "(SQL: ...)" / "(Connection: ..., SQL: ...)" suffix Illuminate appends.
     *
     * @param string $message
     * @return string
     */
    private static function withoutSql(string $message): string
    {
        return trim((string) preg_replace('/\s*\((?:Connection: [^,]*, )?SQL: .*$/s', '', $message));
    }

    /**
     * Replaces quoted values with ? ("Duplicate entry 'ana@x.cl'" → "Duplicate entry '?'").
     *
     * Identifiers such as key and column names are kept: MySQL quotes them after "key" or
     * "column", or with backticks.
     *
     * @param string $message
     * @return string
     */
    private static function maskValues(string $message): string
    {
        return (string) preg_replace_callback(
            "/(\\b(?:key|column|table|constraint|index|database)\\s+)?'((?:[^'\\\\]|\\\\.)*)'/i",
            static fn (array $m): string => $m[1] !== '' ? $m[0] : "'?'",
            $message
        );
    }
}
