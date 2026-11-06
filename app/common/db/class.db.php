<?php
/**
 * Purpose: Provides the shared OCI8 database gateway with safe named binding, exception conversion, and transaction control.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

/**
 * Raised when Oracle reports an OCI8-level failure.
 *
 * The exception message is suitable for server-side logging. A web controller
 * should show a generic error page instead of returning it directly to users.
 */
final class OracleDatabaseException extends RuntimeException
{
}

/**
 * Small, framework-free Oracle database wrapper for IntelliFlow Hub.
 *
 * Values always travel through named bind variables. Oracle identifiers such as
 * table, column, and sequence names cannot be bound; keep them constant in
 * reviewed source code and never build them from request input.
 */
final class OracleDatabase
{
    /** @var resource|OCI\Connection */
    private $connection;

    private bool $inTransaction = false;

    public function __construct(
        string $username,
        string $password,
        string $connectionString,
        string $characterSet = 'AL32UTF8'
    ) {
        if (!extension_loaded('oci8')) {
            throw new OracleDatabaseException(
                'The OCI8 extension is not enabled. Install and enable OCI8 before starting IntelliFlow Hub.'
            );
        }

        $connection = @oci_connect($username, $password, $connectionString, $characterSet);
        if ($connection === false) {
            $this->throwOciException('Connecting to Oracle');
        }

        $this->connection = $connection;
    }

    /**
     * Executes a SELECT or WITH query and returns associative rows.
     *
     * @param array<string, scalar|null|DateTimeInterface> $parameters
     * @return list<array<string, mixed>>
     */
    public function select(string $sql, array $parameters = []): array
    {
        if (!preg_match('/^\s*(SELECT|WITH)\b/i', $sql)) {
            throw new InvalidArgumentException('OracleDatabase::select() accepts SELECT or WITH queries only.');
        }

        $statement = $this->parse($sql);

        try {
            $this->bindAndExecute($statement, $sql, $parameters, OCI_NO_AUTO_COMMIT);

            $rows = [];
            $result = @oci_fetch_all(
                $statement,
                $rows,
                0,
                -1,
                OCI_FETCHSTATEMENT_BY_ROW | OCI_ASSOC | OCI_RETURN_NULLS | OCI_RETURN_LOBS
            );

            if ($result === false) {
                $this->throwOciException('Fetching Oracle query results', $statement);
            }

            return $rows;
        } finally {
            @oci_free_statement($statement);
        }
    }

    /**
     * Returns the first matching row, or null when no row exists.
     *
     * @param array<string, scalar|null|DateTimeInterface> $parameters
     * @return array<string, mixed>|null
     */
    public function selectOne(string $sql, array $parameters = []): ?array
    {
        $rows = $this->select($sql, $parameters);

        return $rows[0] ?? null;
    }

    /**
     * Executes INSERT, UPDATE, DELETE, DDL, or a PL/SQL block.
     *
     * Outside an explicit transaction, a successful statement commits itself.
     * Inside beginTransaction()/commit(), changes remain pending until commit.
     *
     * @param array<string, scalar|null|DateTimeInterface> $parameters
     */
    public function execute(string $sql, array $parameters = []): int
    {
        if (preg_match('/^\s*(SELECT|WITH)\b/i', $sql)) {
            throw new InvalidArgumentException('Use OracleDatabase::select() for SELECT or WITH queries.');
        }

        $statement = $this->parse($sql);

        try {
            $mode = $this->inTransaction ? OCI_NO_AUTO_COMMIT : OCI_COMMIT_ON_SUCCESS;
            $this->bindAndExecute($statement, $sql, $parameters, $mode);

            return oci_num_rows($statement);
        } finally {
            @oci_free_statement($statement);
        }
    }

    /**
     * Marks subsequent execute() calls as one Oracle transaction.
     *
     * Oracle begins the actual transaction at the first DML statement. Keeping
     * the state here prevents accidental auto-commits between workflow steps.
     */
    public function beginTransaction(): void
    {
        if ($this->inTransaction) {
            throw new LogicException('An Oracle transaction is already active on this connection.');
        }

        $this->inTransaction = true;
    }

    /**
     * Commits the active transaction.
     */
    public function commit(): void
    {
        if (!$this->inTransaction) {
            throw new LogicException('Cannot commit because no Oracle transaction is active.');
        }

        if (!@oci_commit($this->connection)) {
            $this->throwOciException('Committing Oracle transaction');
        }

        $this->inTransaction = false;
    }

    /**
     * Rolls back the active transaction.
     */
    public function rollback(): void
    {
        if (!$this->inTransaction) {
            throw new LogicException('Cannot roll back because no Oracle transaction is active.');
        }

        if (!@oci_rollback($this->connection)) {
            $this->throwOciException('Rolling back Oracle transaction');
        }

        $this->inTransaction = false;
    }

    /**
     * Releases this request's Oracle connection after rolling back uncommitted work.
     */
    public function close(): void
    {
        if ($this->inTransaction) {
            @oci_rollback($this->connection);
            $this->inTransaction = false;
        }

        @oci_close($this->connection);
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * @return resource|OCI\Statement
     */
    private function parse(string $sql)
    {
        if (trim($sql) === '') {
            throw new InvalidArgumentException('Oracle SQL cannot be empty.');
        }

        $statement = @oci_parse($this->connection, $sql);
        if ($statement === false) {
            $this->throwOciException('Parsing Oracle SQL');
        }

        return $statement;
    }

    /**
     * @param resource|OCI\Statement $statement
     * @param array<string, scalar|null|DateTimeInterface> $parameters
     */
    private function bindAndExecute($statement, string $sql, array $parameters, int $mode): void
    {
        $expectedNames = $this->placeholderNames($sql);
        $providedNames = [];
        $boundValues = [];

        foreach ($parameters as $name => $value) {
            $bindName = $this->normalizeBindName($name);
            $providedNames[$bindName] = true;
            $boundValues[$bindName] = $this->normalizeBindValue($value);
        }

        $missingNames = array_diff_key($expectedNames, $providedNames);
        $unexpectedNames = array_diff_key($providedNames, $expectedNames);

        if ($missingNames !== [] || $unexpectedNames !== []) {
            $details = [];
            if ($missingNames !== []) {
                $details[] = 'missing ' . implode(', ', array_keys($missingNames));
            }
            if ($unexpectedNames !== []) {
                $details[] = 'unexpected ' . implode(', ', array_keys($unexpectedNames));
            }

            throw new InvalidArgumentException('Oracle bind parameter mismatch: ' . implode('; ', $details) . '.');
        }

        foreach ($boundValues as $bindName => &$value) {
            if (!@oci_bind_by_name($statement, $bindName, $value, -1)) {
                $this->throwOciException('Binding Oracle parameter ' . $bindName, $statement);
            }
        }
        unset($value);

        if (!@oci_execute($statement, $mode)) {
            $this->throwOciException('Executing Oracle SQL', $statement);
        }
    }

    /**
     * Finds named Oracle placeholders while ignoring simple quoted string literals.
     *
     * @return array<string, true>
     */
    private function placeholderNames(string $sql): array
    {
        $sqlWithoutStringLiterals = preg_replace("/'(?:''|[^'])*'/", "''", $sql);
        if ($sqlWithoutStringLiterals === null) {
            throw new InvalidArgumentException('Unable to inspect Oracle SQL bind placeholders.');
        }

        preg_match_all('/:[A-Za-z][A-Za-z0-9_$#]*/', $sqlWithoutStringLiterals, $matches);

        $names = [];
        foreach ($matches[0] as $match) {
            $names[strtoupper($match)] = true;
        }

        return $names;
    }

    /**
     * @param int|string $name
     */
    private function normalizeBindName($name): string
    {
        if (!is_string($name) && !is_int($name)) {
            throw new InvalidArgumentException('Oracle bind parameter names must be strings.');
        }

        $name = ltrim((string) $name, ':');
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_$#]*$/', $name)) {
            throw new InvalidArgumentException('Invalid Oracle bind parameter name: ' . $name . '.');
        }

        return ':' . strtoupper($name);
    }

    /**
     * @param scalar|null|DateTimeInterface $value
     * @return scalar|null
     */
    private function normalizeBindValue($value)
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        if ($value === null || is_scalar($value)) {
            return $value;
        }

        throw new InvalidArgumentException('Oracle bind values must be scalar, null, or DateTimeInterface values.');
    }

    /**
     * @param resource|OCI\Statement|null $statement
     */
    private function throwOciException(string $context, $statement = null): void
    {
        $error = $statement === null ? oci_error($this->connection) : oci_error($statement);
        if ($error === false) {
            $error = oci_error();
        }

        $code = is_array($error) && isset($error['code']) ? (int) $error['code'] : 0;
        $message = is_array($error) && isset($error['message'])
            ? trim((string) $error['message'])
            : 'Unknown OCI8 error.';

        throw new OracleDatabaseException(
            sprintf('%s failed (Oracle error %d): %s', $context, $code, $message),
            $code
        );
    }
}
