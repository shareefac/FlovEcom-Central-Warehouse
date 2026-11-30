<?php

declare(strict_types=1);

namespace CW\Tests\Support;

/**
 * A PDO statement that records the SQL of every statement executed on its connection (CW-1198's Home test: which reads a request made). Used
 * on an extra connection only (setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class, []])); never on the test's own.
 */
final class RecordingStatement extends \PDOStatement
{
    /** @var list<string> the statements executed, in order */
    public static array $sql = [];

    protected function __construct()
    {
    }

    public function execute(?array $params = null): bool
    {
        self::$sql[] = (string) $this->queryString;
        return parent::execute($params);
    }
}
