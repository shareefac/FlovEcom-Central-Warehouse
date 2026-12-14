<?php

declare(strict_types=1);

namespace CW\Tests\Support;

/**
 * A PDO statement that calls a hook after each statement it executes, with the statement's SQL (CW-1211 final review, C1: something another
 * process commits at an exact moment of a build, between two of its reads). Used on an extra connection only
 * (setAttribute(PDO::ATTR_STATEMENT_CLASS, [HookStatement::class, []])); never on the test's own. The hook writes through another connection.
 */
final class HookStatement extends \PDOStatement
{
    /** @var (\Closure(string): void)|null called after each statement executed on the connection (null: none) */
    public static ?\Closure $hook = null;

    protected function __construct()
    {
    }

    public function execute(?array $params = null): bool
    {
        $ok = parent::execute($params);
        if (self::$hook !== null) {
            (self::$hook)((string) $this->queryString);
        }
        return $ok;
    }
}
