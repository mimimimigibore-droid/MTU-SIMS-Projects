<?php
declare(strict_types=1);

/**
 * Thin mysqli wrapper.
 *
 * Every query in the application goes through a prepared statement here, which
 * keeps SQL injection out of the endpoint code and gives us one place to fix
 * connection and error handling behaviour.
 */
final class Database
{
    public mysqli $conn;
    public string $name;

    /** @var array<string, Database> */
    private static array $instances = [];

    public function __construct(
        string $database,
        ?string $host = null,
        ?int $port = null,
        ?string $user = null,
        ?string $pass = null
    ) {
        $this->name = $database;

        $host = $host ?? DB_HOST;
        $port = $port ?? DB_PORT;
        $user = $user ?? DB_USER;
        $pass = $pass ?? DB_PASS;

        mysqli_report(MYSQLI_REPORT_OFF);

        try {
            $this->conn = new mysqli($host, $user, $pass, $database, $port);
        } catch (Throwable $e) {
            throw new RuntimeException(
                sprintf('Cannot connect to MySQL at %s:%d: %s', $host, $port, $e->getMessage()),
                0,
                $e
            );
        }

        if ($this->conn->connect_errno) {
            $hint = str_contains($this->conn->connect_error, 'Unknown database')
                ? ' Run install.php to create the schema.'
                : ' Make sure MySQL is running in the XAMPP control panel.';
            throw new RuntimeException('Database error: ' . $this->conn->connect_error . $hint);
        }

        $this->conn->set_charset('utf8mb4');
    }

    /**
     * Shared connection per database name, so one request only opens one socket.
     */
    public static function instance(string $database): self
    {
        if (!isset(self::$instances[$database])) {
            self::$instances[$database] = new self($database);
        }

        return self::$instances[$database];
    }

    public static function forget(): void
    {
        foreach (self::$instances as $instance) {
            $instance->conn->close();
        }
        self::$instances = [];
    }

    public function prepare(string $sql): mysqli_stmt
    {
        $stmt = $this->conn->prepare($sql);
        if ($stmt === false) {
            throw new RuntimeException('SQL prepare failed: ' . $this->conn->error);
        }

        return $stmt;
    }

    public function all(string $sql, array $params = []): array
    {
        $stmt = $this->prepare($sql);
        $this->bind($stmt, $params);
        $this->run($stmt);

        $result = $stmt->get_result();
        $rows = $result instanceof mysqli_result ? $result->fetch_all(MYSQLI_ASSOC) : [];

        $stmt->close();

        return $rows;
    }

    public function one(string $sql, array $params = []): ?array
    {
        $rows = $this->all($sql, $params);

        return $rows[0] ?? null;
    }

    /**
     * First column of the first row, or $default when nothing matches.
     */
    public function value(string $sql, array $params = [], mixed $default = null): mixed
    {
        $row = $this->one($sql, $params);
        if ($row === null) {
            return $default;
        }

        return array_values($row)[0] ?? $default;
    }

    /**
     * Run a statement that does not return rows. Returns affected row count.
     */
    public function exec(string $sql, array $params = []): int
    {
        $stmt = $this->prepare($sql);
        $this->bind($stmt, $params);
        $this->run($stmt);

        $affected = $stmt->affected_rows;
        $stmt->close();

        return $affected;
    }

    /**
     * Insert helper returning the generated primary key.
     */
    public function insert(string $sql, array $params = []): int
    {
        $this->exec($sql, $params);

        return (int) $this->conn->insert_id;
    }

    public function lastId(): int
    {
        return (int) $this->conn->insert_id;
    }

    /**
     * Run $callback inside a transaction, rolling back on any exception.
     *
     * @template T
     * @param callable(self): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $this->conn->begin_transaction();

        try {
            $result = $callback($this);
            $this->conn->commit();

            return $result;
        } catch (Throwable $e) {
            $this->conn->rollback();
            throw $e;
        }
    }

    public function tableExists(string $table): bool
    {
        $found = $this->value(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?',
            [$this->name, $table],
            0
        );

        return (int) $found > 0;
    }

    public function columnExists(string $table, string $column): bool
    {
        $found = $this->value(
            'SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = ? AND table_name = ? AND column_name = ?',
            [$this->name, $table, $column],
            0
        );

        return (int) $found > 0;
    }

    public function indexExists(string $table, string $index): bool
    {
        $found = $this->value(
            'SELECT COUNT(*) FROM information_schema.statistics
             WHERE table_schema = ? AND table_name = ? AND index_name = ?',
            [$this->name, $table, $index],
            0
        );

        return (int) $found > 0;
    }

    public function close(): void
    {
        $this->conn->close();
        unset(self::$instances[$this->name]);
    }

    private function run(mysqli_stmt $stmt): void
    {
        if (!$stmt->execute()) {
            throw new RuntimeException('SQL execution failed: ' . $stmt->error);
        }
    }

    private function bind(mysqli_stmt $stmt, array $params): void
    {
        if ($params === []) {
            return;
        }

        $types = '';
        foreach ($params as $value) {
            if (is_int($value) || is_bool($value)) {
                $types .= 'i';
            } elseif (is_float($value)) {
                $types .= 'd';
            } else {
                $types .= 's';
            }
        }

        $values = array_values($params);
        $references = [];
        foreach ($values as $index => $value) {
            $references[$index] = &$values[$index];
        }
        array_unshift($references, $types);

        if (!call_user_func_array([$stmt, 'bind_param'], $references)) {
            throw new RuntimeException('Failed to bind SQL parameters.');
        }
    }
}

function db(): Database
{
    return Database::instance(DB_NAME);
}

function portal_db(): Database
{
    return Database::instance(PORTAL_DB_NAME);
}
