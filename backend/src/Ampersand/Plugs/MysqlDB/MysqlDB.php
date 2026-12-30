<?php

/*
 * This file is part of the Ampersand backend framework.
 *
 */

namespace Ampersand\Plugs\MysqlDB;

use DateTime;
use Exception;
use DateTimeZone;
use Ampersand\Model;
use Ampersand\Core\Atom;
use Ampersand\Core\Link;
use Ampersand\Core\Concept;
use Ampersand\Core\Relation;
use Ampersand\Core\SrcOrTgt;
use Ampersand\Core\TType;
use Ampersand\Exception\BadRequestException;
use Ampersand\Exception\FatalException;
use Ampersand\Exception\InvalidConfigurationException;
use Ampersand\Exception\InvalidOptionException;
use Ampersand\Exception\MetaModelException;
use Ampersand\Interfacing\ViewSegment;
use Ampersand\Interfacing\InterfaceExprObject;
use Ampersand\Plugs\ConceptPlugInterface;
use Ampersand\Plugs\IfcPlugInterface;
use Ampersand\Plugs\RelationPlugInterface;
use Ampersand\Plugs\ViewPlugInterface;
use Ampersand\Transaction;
use Psr\Log\LoggerInterface;
use Ampersand\Exception\NotInstalledException;
use Ampersand\Plugs\MysqlDB\Exception\DatabaseGuardException;
use Ampersand\Plugs\MysqlDB\Exception\DuplicateIdentityException;
use Ampersand\Rule\Violation;
use Ampersand\Plugs\MysqlDB\Exception\MysqlConnectionException;
use Ampersand\Plugs\MysqlDB\Exception\MysqlDeadlockException;
use Ampersand\Plugs\MysqlDB\Exception\MysqlQueryException;

/**
 *
 * @author Michiel Stornebrink (https://github.com/Michiel-s)
 *
 */
class MysqlDB implements ConceptPlugInterface, RelationPlugInterface, IfcPlugInterface, ViewPlugInterface
{
    /**
     * Logger
     */
    private LoggerInterface $logger;
    
    /**
     * A connection to the mysql database
     */
    protected \mysqli $dbLink;
    
    /**
     * Host/server of mysql database
     */
    protected string $dbHost;
    
    /**
     * Username for mysql database
     */
    protected string $dbUser;
    
    /**
     * Password for mysql database
     */
    protected string $dbPass;
    
    /**
     * Database name
     */
    protected string $dbName;
    
    /**
     * Specifies if database transaction is active
     */
    protected bool $dbTransactionActive = false;

    /**
     * Specifies if this object is in debug mode
     *
     * Affects the database exception-/error messages that are returned for errors in queries
     */
    protected bool $debugMode = false;

    /**
     * Specifies if this object is in production mode
     * Affects the database exception-/error messages that are returned for errors in schema constructs (database, tables, columns, etc)
     */
    protected bool $productionMode = false;

    /**
     * Contains the last executed query
     */
    protected ?string $lastQuery = null;

    /**
     * Number of queries executed within a transaction
     *
     * Attribute is reset to 0 on start of (new) transaction
     */
    protected int $queryCount = 0;

    /**
     * Specifies if touched pairs are recorded in the relations' delta tables
     * (delta-scoped re-evaluation, issue Ampersand#1684). Enabled from
     * bootstrap when transactions.deltaConjunctMaintenance is not 'off'.
     */
    protected bool $deltaTracking = false;

    /**
     * Number of pair tables made by materializePairs() on this connection, for unique names
     */
    protected int $pairTableCount = 0;

    /**
     * Pairs recorded in delta tables within the open transaction, keyed by
     * delta table name; per table a map "src|tgt" => [src, tgt] (DB
     * representation). Used to dedupe inserts and to remove exactly these rows
     * before commit, so concurrent transactions never touch each other's rows.
     *
     * @var array<string, array<string, array{0: string, 1: string}>>
     */
    protected array $deltaRecordedPairs = [];

    /**
     * Touched relations within the open transaction: signature => delta table
     *
     * @var array<string, string>
     */
    protected array $deltaTouchedRelations = [];

    /**
     * Relations that underwent a bulk mutation (deleteAllLinks/emptyRelation)
     * in the open transaction; their conjuncts need full re-evaluation because
     * the removed pairs are not individually recorded.
     *
     * @var array<string, true>
     */
    protected array $deltaBulkMutated = [];

    /**
     * The databases of the other contexts that this context reaches, by the name the compiler gives them
     *
     * In a system of contexts the contexts are spread over databases. The compiler names each database
     * in the model and writes the placeholder "{{db:<name>}}" where the name of that database on the
     * server belongs. The name on the server is a fact of the deployment, so it is configured here.
     *
     * @var array<string,string> name in the model => database name on the server
     */
    protected array $contextDatabases = [];

    /**
     * The tables in this database that are views on a table in the database of another context,
     * in lower case; null until isTableOfOtherContext reads them
     *
     * @var array<string,true>|null
     */
    protected ?array $viewsOnOtherContexts = null;
    
    /**
     * Constructor
     *
     * Constructor of StorageInterface implementation MUST not throw Errors/Exceptions
     * when application is not installed (yet).
     */
    public function __construct(string $dbHost, string $dbUser, string $dbPass, string $dbName, LoggerInterface $logger, bool $debugMode = false, bool $productionMode = false)
    {
        $this->logger = $logger;

        $this->dbHost = $dbHost;
        $this->dbUser = $dbUser;
        $this->dbPass = $dbPass;
        $this->dbName = $dbName;

        $this->debugMode = $debugMode;
        $this->productionMode = $productionMode;
        
        try {
            // Enable mysqli errors to be thrown as Exceptions
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            
            // Connect to MYSQL database
            $this->dbLink = mysqli_init();
            
            // Flag MYSQLI_CLIENT_FOUND_ROWS -> https://www.codepuppet.com/2014/02/16/mysql-affected-rows-vs-rows-matched/
            $this->dbLink->real_connect($this->dbHost, $this->dbUser, $this->dbPass, '', 0, '', MYSQLI_CLIENT_FOUND_ROWS);
            $this->dbLink->set_charset("utf8mb4");
            
            // Set sql_mode to ANSI
            $this->dbLink->query("SET SESSION sql_mode = 'ANSI,TRADITIONAL'");

            // Keep the write semantics of MariaDB 10.6 (DesignChoices OK-36). From MariaDB 11.6 on,
            // innodb_snapshot_isolation is ON by default: a transaction that writes a row which another
            // transaction changed after its snapshot gets error 1020. Concurrent requests rewrite the
            // same rows of the violation cache, so under ON they fail with a 500 (test/session-gc).
            try {
                $this->dbLink->query("SET SESSION innodb_snapshot_isolation = OFF");
            } catch (\mysqli_sql_exception $e) {
                // 1193: unknown system variable. A server without it already behaves as OFF.
                if ($e->getCode() !== 1193) {
                    throw $e;
                }
            }
        } catch (Exception $e) {
            // Catch mysqli_sql_exceptions
            throw new MysqlConnectionException("Cannot connect to the database: {$e->getMessage()}", previous: $e);
        }
    }

    /**
     * Configure the databases of the other contexts that this context reaches
     *
     * @param string $config list of <name in the model>=<database name on the server>, separated by ';' or ','
     */
    public function setContextDatabases(string $config): void
    {
        $this->contextDatabases = [];
        foreach (preg_split('/[;,]/', $config, -1, PREG_SPLIT_NO_EMPTY) as $entry) {
            $parts = array_map('trim', explode('=', $entry, 2));
            if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
                throw new InvalidConfigurationException("Cannot read '{$entry}' in the setting mysql.contextDatabases. Write <name in the model>=<database name on the server>, separated by ';'");
            }
            if (!preg_match('/^[0-9A-Za-z_$]+$/', $parts[1])) {
                throw new InvalidConfigurationException("The database name '{$parts[1]}' for '{$parts[0]}' does not comply with the MariaDB identifier rules");
            }
            $this->contextDatabases[$parts[0]] = $parts[1];
        }
    }

    /**
     * Fill in the names of the databases of other contexts in the structure queries of the compiler
     */
    protected function resolveContextDatabases(string $queries): string
    {
        return preg_replace_callback(
            '/"\{\{db:([^}"]+)\}\}"/',
            function (array $matches): string {
                $name = $matches[1];
                if (!array_key_exists($name, $this->contextDatabases)) {
                    throw new InvalidConfigurationException("This application reads the database '{$name}' of another context, and no database on the server is configured for it. Set AMPERSAND_CONTEXT_DBNAMES, for example to '{$name}=<database name>'");
                }
                return '"' . $this->contextDatabases[$name] . '"';
            },
            $queries
        );
    }

    public function init(): void
    {
        $this->selectDB();
    }

    protected function selectDB(): void
    {
        try {
            $this->dbLink->select_db($this->dbName);
        } catch (Exception $e) {
            switch ($e->getCode()) {
                case 1049: // Error: 1049 SQLSTATE: 42000 (ER_BAD_DB_ERROR)
                    throw new NotInstalledException("Database '{$this->dbName}' does not exist (yet)", previous: $e);
                default:
                    throw new MysqlConnectionException("Cannot connect to the databse: {$e->getMessage()}", previous: $e);
            }
        }
    }
    
    /**
     * Function to create new database. Drops database (and loose all data) if already exists
     */
    protected function createDB(): void
    {
        // Drop database
        $this->logger->info("Drop database if exists: '{$this->dbName}'");
        $this->doQuery("DROP DATABASE IF EXISTS {$this->dbName}");
        
        // Create new database
        $this->logger->info("Create new database: '{$this->dbName}'");
        $this->doQuery("CREATE DATABASE {$this->dbName} DEFAULT CHARACTER SET UTF8MB4 COLLATE UTF8MB4_NOPAD_BIN");

        $this->dbLink->select_db($this->dbName);
    }

    /**
     * Have the database measure its tables again (OK-43).
     *
     * MariaDB plans a query with the statistics a table had when it was opened. The installer opens
     * every table empty and fills it in one transaction, so until the table is analysed or opened
     * again, a join between two filled tables is planned as a join with an empty one: without an index.
     */
    public function refreshStatistics(): void
    {
        $tables = [];
        foreach ($this->execute("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'") as $row) {
            $tables[] = '`' . str_replace('`', '``', (string) reset($row)) . '`';
        }
        if (empty($tables)) {
            return;
        }
        $this->logger->info("Refresh the statistics of " . count($tables) . " tables");
        try {
            $this->execute("ANALYZE TABLE " . implode(', ', $tables));
        } catch (\Throwable $e) {
            // Fresh statistics make the first transactions faster; an installation does not depend on them
            $this->logger->warning("The statistics of the tables were not refreshed: {$e->getMessage()}");
        }
    }

    /**
     * The database is dropped, created again and all tables are created
     */
    public function reinstallStorage(Model $model): void
    {
        $this->createDB();
        $this->viewsOnOtherContexts = null;
        // A table of another context is a view on that table in the database of its owner
        $structure = $this->resolveContextDatabases(file_get_contents($model->getFolder() . '/database.sql'));
        $this->logger->info("Execute database structure queries");
        $this->doQuery($structure, true);

        // Perform static (i.e. project independent) database structure queries
        // e.g. adds table to cache conjunct violations
        $queries = file_get_contents(__DIR__ . DIRECTORY_SEPARATOR . 'DBStructureQueries.sql');
        $this->doQuery($queries, true);
    }

    public function addToModelVersionHistory(Model $model): void
    {
        $this->doQuery("INSERT INTO \"__ampersand_model_history__\" (\"compilerVersion\", \"checksum\") VALUES ('{$model->compilerVersion}', '{$model->checksum}')");
    }

    public function getInstalledModelHash(): string
    {
        $result = $this->execute("SELECT * FROM \"__ampersand_model_history__\" ORDER BY \"id\" DESC LIMIT 1");
        if (!is_array($result) || empty($result)) {
            throw new NotInstalledException("Cannot determine latest installed model version in {$this->getLabel()}");
        }

        return current($result)['checksum'];
    }
    
    /**
     * Return escaped mysql representation of Atom (identifier) according to Ampersand technical types (TTypes)
     *
     * @throws Exception when technical type is not (yet) supported
     */
    protected function getDBRepresentation(Atom $atom): mixed
    {
        if (is_null($atom->getId())) {
            throw new InvalidOptionException("Atom identifier MUST NOT be NULL");
        }
        
        switch ($atom->concept->type) {
            case TType::ALPHANUMERIC:
            case TType::BIGALPHANUMERIC:
            case TType::HUGEALPHANUMERIC:
            case TType::PASSWORD:
            case TType::TYPEOFONE:
                return (string) $this->escape($atom->getId());
            case TType::BOOLEAN:
                // Booleans are stored as tinyint(1) in the database. False = 0, True = 1
                switch ($atom->getId()) {
                    case "True":
                        return 1;
                    case "False":
                        return 0;
                    default:
                        throw new BadRequestException("Unsupported string boolean value '{$atom->getId()}'. Supported are 'True', 'False'");
                }
                break;
            case TType::DATE:
                $datetime = new DateTime($atom->getId());
                return $datetime->format('Y-m-d'); // format to store in database
            case TType::DATETIME:
                // DateTime atom(s) may contain a timezone, otherwise UTC is asumed.
                $datetime = new DateTime($atom->getId());
                $datetime->setTimezone(new DateTimeZone('UTC')); // convert to UTC to store in database
                return $datetime->format('Y-m-d H:i:s'); // format to store in database (UTC)
            case TType::FLOAT:
                return (float) $atom->getId();
            case TType::INTEGER:
                return (int) $atom->getId();
            case TType::OBJECT:
            case TType::MULTITABLE:
                return $this->escape($atom->getId());
            default:
                throw new MetaModelException("Unknown/unsupported ttype '{$atom->concept->type->value}' for concept '[{$atom->concept}]'");
        }
    }
    
    /**
     * Execute query on database. Function replaces reserved words by their corresponding value (e.g. _SESSION)
     *
     * TODO:
     * Create private equivalent that is used by addAtom(), addLink(), deleteLink() and deleteAtom() functions, to perform any INSERT, UPDATE, DELETE
     * The public version should be allowed to only do SELECT queries.
     * This is needed to prevent Extensions or ExecEngine functions to go around the functions in this class that keep track of the affectedConjuncts.
     */
    public function execute(string $query): bool|array
    {
        $this->logger->debug($query);
        $result = $this->doQuery($query);

        if ($result === false) {
            return false;
        } elseif ($result === true) {
            return true;
        }
        
        $arr = [];
        while ($row = mysqli_fetch_assoc($result)) {
            $arr[] = $row;
        }
        return $arr;
    }

    public function prepare(string $query): \mysqli_stmt
    {
        $statement = $this->dbLink->prepare($query);

        if ($statement === false) {
            throw new MysqlQueryException("Incorrect prepared statement in query: {$query}");
        }

        return $statement;
    }
    
    /**
     * Execute query on database.
     * Set multiQuery if query is a single command or multiple commands concatenated by a semicolon
     */
    protected function doQuery(string $query, bool $multiQuery = false): mixed
    {
        $this->lastQuery = $query;
        try {
            $this->queryCount++; // multi queries are counted as 1
            
            if ($multiQuery) {
                // MYSQLI_REPORT_STRICT mode doesn't throw Exceptions for multi_query execution,
                // therefore we throw exceptions

                $i = 1;
                // Execute multi query
                if ($this->dbLink->multi_query($query) === false) { // when first query errors
                    throw new MysqlQueryException("Error in query {$i}: {$this->dbLink->error}");
                }

                // Flush results, otherwise a connection stays open
                do {
                    $i++;
                    if ($res = $this->dbLink->store_result()) {
                        $res->free();
                    }
                } while ($this->dbLink->more_results() && $next = $this->dbLink->next_result());

                // Return result
                if ($next === false) { // when subsequent query errors
                    throw new MysqlQueryException("Error in query {$i}: {$this->dbLink->error}");
                } else {
                    return true;
                }
            } else {
                // MYSQLI_REPORT_STRICT mode automatically throws Exceptions for query execution
                return $this->dbLink->query($query);
            }
        } catch (Exception $e) {
            // Convert mysqli_sql_exceptions
            switch ($e->getCode()) {
                case 1102: // Error: 1102 Incorrect database name
                    throw new InvalidConfigurationException("Configured MYSQL database name '{$this->dbName}' does not comply with the MariaDB identifier rules. If not configured the Ampersand CONTEXT name is used by default", previous: $e);
                case 1146: // Error: 1146 SQLSTATE: 42S02 (ER_NO_SUCH_TABLE)
                case 1054: // Error: 1054 SQLSTATE: 42S22 (ER_BAD_FIELD_ERROR)
                    throw new NotInstalledException("{$e->getMessage()}", previous: $e);
                case 1406: // Error: 1406 Data too long
                    throw new BadRequestException("Data entry is too long", previous: $e);
                case 1213: // Error: 1213 SQLSTATE: 40001 (ER_LOCK_DEADLOCK)
                    throw new MysqlDeadlockException("MYSQL err{$e->getCode()}: '{$e->getMessage()}' in query: {$query}", previous: $e);
                case 1451: // Error: 1451 SQLSTATE: 23000 (ER_ROW_IS_REFERENCED_2), a foreign key of --foreign-keys
                case 1452: // Error: 1452 SQLSTATE: 23000 (ER_NO_REFERENCED_ROW_2), a foreign key of --foreign-keys
                    throw new DatabaseGuardException("The database guard refused a write. MYSQL err{$e->getCode()}: '{$e->getMessage()}' in query: {$query}", previous: $e);
                case 1062: // Error: 1062 SQLSTATE: 23000 (ER_DUP_ENTRY), here only the index over the components of a product type
                    if (preg_match("/for key '(?:[^']*\\.)?(identity_[^']+)'/", $e->getMessage(), $match)) {
                        throw new DuplicateIdentityException($match[1], "MYSQL err{$e->getCode()}: '{$e->getMessage()}' in query: {$query}", $e);
                    }
                    throw new MysqlQueryException("MYSQL err{$e->getCode()}: '{$e->getMessage()}' in query: {$query}", previous: $e);
                default:
                    throw new MysqlQueryException("MYSQL err{$e->getCode()}: '{$e->getMessage()}' in query: {$query}", previous: $e);
            }
        }
    }
    
    /**
     * Escape identifier for use in database queries
     *
     * http://php.net/manual/en/language.types.string.php#language.types.string.parsing
     * http://php.net/manual/en/mysqli.real-escape-string.php
     */
    public function escape(string $escapestr): ?string
    {
        if (is_null($escapestr)) {
            return null;
        } else {
            return $this->dbLink->real_escape_string($escapestr);
        }
    }

/**************************************************************************************************
 *
 * Implementation of StorageInterface methods (incl. database transaction handling)
 *
 *************************************************************************************************/
    
    /**
     * Returns name of storage implementation
     */
    public function getLabel(): string
    {
        return "MySQL database {$this->dbHost} - {$this->dbName}";
    }
    
    /**
     * Function to start/open a database transaction to track of all changes and be able to rollback
     */
    public function startTransaction(Transaction $transaction): void
    {
        if (!$this->dbTransactionActive) {
            $this->logger->info("Start mysql database transaction for {$transaction}");
            $this->queryCount = 0;
            $this->execute("START TRANSACTION");
            $this->dbTransactionActive = true; // set flag dbTransactionActive
        }
    }
    
    /**
     * Function to commit the open database transaction
     */
    public function commitTransaction(Transaction $transaction): void
    {
        $this->logger->info("Commit mysql database transaction for {$transaction}");
        $this->cleanupDeltaTables(); // remove this transaction's delta rows before COMMIT, so they never leak
        $this->execute("COMMIT");
        $this->dbTransactionActive = false;
        $this->logger->info("{$this->queryCount} queries executed in this transaction");
    }

    /**
     * Function to rollback changes made in the open database transaction
     */
    public function rollbackTransaction(Transaction $transaction): void
    {
        $this->logger->info("Rollback mysql database transaction for {$transaction}");
        $this->execute("ROLLBACK");
        $this->dbTransactionActive = false;
        $this->clearDeltaAdministration(); // delta rows are rolled back with the transaction
        $this->logger->info("{$this->queryCount} queries executed in this transaction");
    }

    /**
     * Enable/disable recording of touched pairs in delta tables
     */
    public function setDeltaTracking(bool $enabled): void
    {
        $this->deltaTracking = $enabled;
    }

    /**
     * Record a touched pair in the relation's delta table (inside the open
     * transaction). Deduplicated per transaction; the exact rows are removed
     * again in cleanupDeltaTables() before commit.
     */
    protected function recordDeltaPair(Relation $relation, string $srcAtomId, string $tgtAtomId): void
    {
        if (!$this->deltaTracking) {
            return;
        }
        // Only record inside an open DB transaction: a write in autocommit mode
        // (e.g. the session's lastAccess update) commits immediately, so its
        // delta row would outlive the request — the pre-commit cleanup never
        // runs for it. Conjunct evaluation of such writes does not go through
        // Transaction::close anyway.
        if (!$this->dbTransactionActive) {
            return;
        }
        $deltaTable = $relation->getDeltaTable();
        if ($deltaTable === null) {
            return;
        }
        $key = "{$srcAtomId}|{$tgtAtomId}";
        if (isset($this->deltaRecordedPairs[$deltaTable][$key])) {
            return;
        }
        $this->deltaRecordedPairs[$deltaTable][$key] = [$srcAtomId, $tgtAtomId];
        $this->deltaTouchedRelations[$relation->signature] = $deltaTable;
        // INSERT IGNORE: a leftover row (from an aborted run) only widens the
        // candidate set, which stays correct; it must not break the insert.
        $this->execute("INSERT IGNORE INTO \"{$deltaTable}\" (\"src\", \"tgt\") VALUES ('{$srcAtomId}', '{$tgtAtomId}')");
    }

    /**
     * Mark a relation as bulk-mutated in the open transaction (its removed
     * pairs are not individually recorded)
     */
    protected function markDeltaBulkMutated(Relation $relation): void
    {
        if (!$this->deltaTracking) {
            return;
        }
        $this->deltaBulkMutated[$relation->signature] = true;
    }

    /**
     * Touched relations of the open transaction: signature => delta table name
     *
     * @return array<string, string>
     */
    public function getDeltaTouchedRelations(): array
    {
        return $this->deltaTouchedRelations;
    }

    /**
     * True when the relation underwent a bulk mutation in the open transaction
     */
    public function isDeltaBulkMutated(string $relationSignature): bool
    {
        return isset($this->deltaBulkMutated[$relationSignature]);
    }

    /**
     * Remove exactly the delta rows this transaction inserted, then forget the
     * administration. Runs inside the open transaction (before COMMIT).
     */
    protected function cleanupDeltaTables(): void
    {
        foreach ($this->deltaRecordedPairs as $deltaTable => $pairs) {
            foreach ($pairs as [$srcAtomId, $tgtAtomId]) {
                $this->execute("DELETE FROM \"{$deltaTable}\" WHERE \"src\" = '{$srcAtomId}' AND \"tgt\" = '{$tgtAtomId}'");
            }
        }
        $this->clearDeltaAdministration();
    }

    /**
     * Forget the per-transaction delta administration
     */
    protected function clearDeltaAdministration(): void
    {
        $this->deltaRecordedPairs = [];
        $this->deltaTouchedRelations = [];
        $this->deltaBulkMutated = [];
    }
    
/**************************************************************************************************
 *
 * Implementation of ConceptPlugInterface methods
 *
 *************************************************************************************************/

    /**
    * Check if atom exists in database
    */
    public function atomExists(Atom $atom): bool
    {
        $atomId = $this->getDBRepresentation($atom);

        if (!$atom->concept->hasConceptTable()) {
            // A union concept without a table of its own (Ampersand issue #1716)
            $query = "SELECT \"atomId\" FROM ({$atom->concept->getAllAtomsQuery()}) AS \"members\" WHERE \"atomId\" = '{$atomId}'";
            return !empty($this->execute($query));
        }

        $tableInfo = $atom->concept->getConceptTableInfo();
        $firstCol = current($tableInfo->getCols());

        $query = "SELECT \"{$firstCol->getName()}\" FROM \"{$tableInfo->getName()}\" WHERE \"{$firstCol->getName()}\" = '{$atomId}'";
        $result = $this->execute($query);
        
        if (empty($result)) {
            return false;
        } else {
            return true;
        }
    }
    
    /**
     * Get all atoms for given concept
     *
     * @return \Ampersand\Core\Atom[]
     */
    public function getAllAtoms(Concept $concept): array
    {
        if (!$concept->hasConceptTable()) {
            // A union concept without a table of its own (Ampersand issue #1716)
            $query = $concept->getAllAtomsQuery();
            $arr = [];
            foreach ((array)$this->execute($query) as $row) {
                $tgtAtom = new Atom($row['atomId'], $concept);
                $tgtAtom->setQueryData($row);
                $arr[] = $tgtAtom;
            }
            return $arr;
        }

        $tableInfo = $concept->getConceptTableInfo();

        // Query all atoms in table
        if (isset($tableInfo->allAtomsQuery)) {
            $query = $tableInfo->allAtomsQuery;
        } else {
            $firstCol = current($tableInfo->getCols()); // We can query an arbitrary concept col for checking the existence of an atom
            $query = "SELECT DISTINCT \"{$firstCol->getName()}\" as \"atomId\" FROM \"{$tableInfo->getName()}\" WHERE \"{$firstCol->getName()}\" IS NOT NULL";
        }
        
        $arr = [];
        foreach ((array)$this->execute($query) as $row) {
            $tgtAtom = new Atom($row['atomId'], $concept);
            $tgtAtom->setQueryData($row);
            $arr[] = $tgtAtom;
        }
        return $arr;
    }
    
    /**
     * Add atom to database
     */
    public function addAtom(Atom $atom): void
    {
        $atomId = $this->getDBRepresentation($atom);

        // The own table first; an atom of a union concept without a table of its own
        // (MULTITABLE, Ampersand issue #1716) exists through its members and is not inserted.
        if (!$atom->concept->hasConceptTable()) {
            return;
        }
        $conceptTableInfo = $atom->concept->getConceptTableInfo();
        $this->insertAtomInTable($conceptTableInfo, $atomId);
        
        // Check if query resulted in an affected row
        $this->checkForAffectedRows();
        $done = [$conceptTableInfo->getName() => true];

        // A generalisation stored apart in this context (MULTITABLE, Ampersand issue #1716)
        // has a table of its own, listed under conceptTables; the atom gets a row there too.
        // That table may already hold the row when an existing atom is added to a specialisation.
        foreach ($atom->concept->getConceptTables() as $table) {
            if (isset($done[$table->getName()])) {
                continue;
            }
            $this->insertAtomInTable($table, $atomId);
            $done[$table->getName()] = true;
        }

        // A generalization can have a table of its own: that is the case when another context owns it,
        // because the population of a concept is stored in the database of its owner.
        // Every atom of a concept is an atom of its generalizations, so the atom is stored there as well,
        // in the tables of the generalizations that this application restores (OK-38).
        foreach ($this->tablesOfOtherConcepts($atom->concept->getRestoredGeneralizations(), $conceptTableInfo) as $table) {
            if (isset($done[$table->getName()])) {
                continue;
            }
            $firstCol = $table->getFirstCol()->getName();
            $found = $this->execute("SELECT \"{$firstCol}\" FROM \"{$table->getName()}\" WHERE \"{$firstCol}\" = '{$atomId}'");
            if (empty($found)) {
                $this->insertAtomInTable($table, $atomId);
            }
        }
    }

    /**
     * Insert an atom in every concept column of a concept table
     *
     * A concept is registered in multiple cols in case of specializations. We insert the new atom in every column.
     */
    protected function insertAtomInTable(MysqlDBTable $table, string $atomId): void
    {
        $this->insertAtomsInTable($table, [$atomId]);
    }

    /**
     * Insert atoms in every concept column of a concept table, with one statement
     *
     * A row that the table holds already keeps its place: the statement sets its concept columns to the atom again.
     *
     * @param string[] $atomIds the database representation of the atoms, escaped
     */
    protected function insertAtomsInTable(MysqlDBTable $table, array $atomIds): void
    {
        $colNames = array_keys($table->getCols()); // getCols() refuses a table without columns

        // Create query string: "<col1>", "<col2>", etc
        $allConceptCols = '"' . implode('", "', $colNames) . '"';

        // Create query string per atom: ('<newAtom>', '<newAtom>', etc)
        $rows = array_map(
            fn (string $atomId) => "('" . implode("', '", array_fill(0, count($colNames), $atomId)) . "')",
            $atomIds
        );

        $duplicateStatement = implode(", ", array_map(fn (string $col) => "\"{$col}\" = VALUES(\"{$col}\")", $colNames));

        $this->execute("INSERT INTO \"{$table->getName()}\" ($allConceptCols) VALUES " . implode(", ", $rows)
                  ." ON DUPLICATE KEY UPDATE $duplicateStatement");
    }

    /**
     * Store the atoms of a concept in the table of a generalization that has a table of its own
     *
     * A classification that relates concepts of two contexts is a rule that this context restores:
     * every atom of the specific concept has to be an atom of the generic concept, and the generic
     * concept is stored in the database of its owner. Another application can add an atom to the
     * specific concept without knowing of this classification.
     *
     * The missing atoms are read with a plain SELECT, which InnoDB answers from the snapshot of the
     * transaction without locks, and are then inserted by value. Every request restores the
     * classifications when it sets up its session, also a request that only reads. Under
     * REPEATABLE READ an `INSERT … SELECT` puts a shared lock on every row it reads, so it waited for
     * a transaction of another request that had added an atom of the specific concept and was still
     * open: the reader answered when that transaction ended, or with error 1205 after the lock wait
     * timeout (prototype#621). In the snapshot the atom of an open transaction does not exist; the
     * request that adds it stores it in the generalization itself (see addAtom).
     *
     * @return int the number of atoms that were added to the generalization
     */
    public function copyAtomsToGeneralization(Concept $specific, Concept $generic): int
    {
        if (!$specific->hasConceptTable() || !$generic->hasConceptTable()) {
            return 0;
        }
        $from = $specific->getConceptTableInfo();
        $to = $generic->getConceptTableInfo();
        if ($from->getName() === $to->getName()) {
            return 0; // one table holds both concepts
        }
        $fromCol = $from->getFirstCol()->getName();
        $toCol = $to->getFirstCol()->getName();

        $missing = array_column((array) $this->execute(
            "SELECT s.\"{$fromCol}\" AS \"atomId\" FROM \"{$from->getName()}\" AS s"
            . " WHERE s.\"{$fromCol}\" IS NOT NULL"
            . " AND s.\"{$fromCol}\" NOT IN (SELECT g.\"{$toCol}\" FROM \"{$to->getName()}\" AS g WHERE g.\"{$toCol}\" IS NOT NULL)"
        ), 'atomId');

        foreach (array_chunk($missing, 500) as $chunk) {
            $this->insertAtomsInTable($to, array_map(fn (mixed $atomId) => (string) $this->escape((string) $atomId), $chunk));
        }
        return count($missing);
    }

    /**
     * The concept tables of the given concepts, apart from the given table
     *
     * @param \Ampersand\Core\Concept[] $concepts
     * @return \Ampersand\Plugs\MysqlDB\MysqlDBTable[]
     */
    protected function tablesOfOtherConcepts(array $concepts, MysqlDBTable $own): array
    {
        $tables = [];
        foreach ($concepts as $concept) {
            if (!$concept->hasConceptTable()) {
                continue;
            }
            $table = $concept->getConceptTableInfo();
            if ($table->getName() !== $own->getName()) {
                $tables[$table->getName()] ??= $table;
            }
        }
        return array_values($tables);
    }
    
    /**
     * Removing an atom as member from a concept set
     */
    public function removeAtom(Atom $atom): void
    {
        $atomId = $this->getDBRepresentation($atom);

        // A union concept without a table of its own (Ampersand issue #1716): the atom
        // stops being a member of every specialisation, so its rows there go.
        if (!$atom->concept->hasConceptTable()) {
            $this->deleteFromSpecializationTables($atom, $atomId, []);
            return;
        }

        // Get table and col for WHERE clause
        $conceptTable = $atom->concept->getConceptTableInfo();
        $conceptCol = $atom->concept->getConceptTableInfo()->getFirstCol();

        // A specialisation stored in a table of its own (MULTITABLE, Ampersand issue
        // #1716) loses its row there; a specialisation that shares the table of the
        // concept loses its column value, as before.
        $colNames = [];
        $colNames[] = $conceptCol->getName(); // also update the concept col itself
        $tablesToDeleteFrom = [];
        foreach ($atom->concept->getSpecializations() as $specConcept) {
            if (!$specConcept->hasConceptTable()) {
                continue;
            }
            $specTable = $specConcept->getConceptTableInfo();
            if ($specTable->getName() === $conceptTable->getName()) {
                $colNames[] = $specTable->getFirstCol()->getName();
            } else {
                $tablesToDeleteFrom[$specTable->getName()] = $specTable;
            }
        }
        foreach ($tablesToDeleteFrom as $specTable) {
            // every row of a table names its atom in the table's key column
            $keyCol = current($specTable->getCols())->getName();
            $this->execute("DELETE FROM \"{$specTable->getName()}\" WHERE \"{$keyCol}\" = '{$atomId}' LIMIT 1");
        }

        // Create query string: "<col1>" = '<atom>', "<col2>" = '<atom>', etc
        $queryString = "\"" . implode("\" = NULL, \"", $colNames) . "\" = NULL";

        if (count($conceptTable->getCols()) === 1) {
            // The concept has a table of its own, apart from its generalizations (they are stored
            // apart by MULTITABLE, Ampersand issue #1716, or they belong to another context).
            // Then the atom leaves the concept by leaving that table; its rows in the tables of
            // the generalizations stay, so it keeps existing there.
            $this->execute("DELETE FROM \"{$conceptTable->getName()}\" WHERE \"{$conceptCol->getName()}\" = '{$atomId}'");
        } else {
            $this->execute("UPDATE \"{$conceptTable->getName()}\" SET $queryString WHERE \"{$conceptCol->getName()}\" = '{$atomId}'");
        }

        // Check if query resulted in an affected row
        $this->checkForAffectedRows();
    }
    
    /**
     * Delete atom from concept table in the database
     */
    public function deleteAtom(Atom $atom): void
    {
        $atomId = $this->getDBRepresentation($atom);
        $ownTable = null;

        if ($atom->concept->hasConceptTable()) {
            // Delete atom from concept table
            $conceptTable = $atom->concept->getConceptTableInfo();
            $ownTable = $conceptTable->getName();
            $query = "DELETE FROM \"{$conceptTable->getName()}\" WHERE \"{$conceptTable->getFirstCol()->getName()}\" = '{$atomId}' LIMIT 1";
            $this->execute($query);

            // Deleting an atom is idempotent: 0 affected rows means a concurrent transaction already
            // deleted it (e.g. two requests garbage collecting the same expired session). The desired
            // end state is reached either way, so this is not an error condition.
            if ($this->dbLink->affected_rows == 0) {
                $this->logger->info("Atom '{$atom}' already deleted by concurrent transaction: {$this->lastQuery}");
            }
        }

        // The atom's rows in the tables of generalisations and specialisations that are
        // stored apart (MULTITABLE, Ampersand issue #1716) go too: the atom ceases to
        // exist in every concept, as it did when all of them shared one row. A union
        // concept without a table of its own has only those rows.
        $this->deleteFromSpecializationTables($atom, $atomId, is_null($ownTable) ? [] : [$ownTable]);
    }

    /**
     * Delete the atom's row from the table of every generalisation and every
     * specialisation of its concept, except the tables named in $skip
     * (Ampersand issue #1716). Every row of a table names its atom in each of
     * its concept columns, so the first column of the concept's own table finds it.
     *
     * @param string[] $skip names of tables to leave alone
     */
    protected function deleteFromSpecializationTables(Atom $atom, string $atomId, array $skip): void
    {
        $tables = [];
        // the tables of generalisations stored apart in this context (conceptTables)
        foreach ($atom->concept->getConceptTables() as $table) {
            $tables[$table->getName()] = [$table->getName(), $table->getFirstCol()->getName()];
        }
        // the tables of generalizations that another context owns (see addAtom): the atom leaves them too,
        // where this application restores the classification (OK-38)
        foreach ($atom->concept->getRestoredGeneralizations() as $genConcept) {
            if ($genConcept->hasConceptTable()) {
                $genTable = $genConcept->getConceptTableInfo();
                $tables[$genTable->getName()] ??= [$genTable->getName(), $genTable->getFirstCol()->getName()];
            }
        }
        // the tables of specialisations stored apart in this context (MULTITABLE). A specialization
        // with a table of its own that belongs to another context keeps its atom: a context writes the
        // database of a generic concept of a classification, and never that of the specific one.
        foreach ($atom->concept->getSpecializations() as $specConcept) {
            if ($specConcept->hasConceptTable()) {
                $specTable = $specConcept->getConceptTableInfo();
                if ($this->isTableOfOtherContext($specTable->getName())) {
                    continue;
                }
                $tables[$specTable->getName() . '/' . $specConcept->name] = [$specTable->getName(), $specTable->getFirstCol()->getName()];
            }
        }
        $done = $skip;
        foreach ($tables as [$tableName, $keyCol]) {
            if (in_array($tableName, $done, true)) {
                continue;
            }
            $this->execute("DELETE FROM \"{$tableName}\" WHERE \"{$keyCol}\" = '{$atomId}' LIMIT 1");
            $done[] = $tableName;
        }
    }

    /**
     * True when the table belongs to the database of another context
     *
     * Such a table is a view on the table in the database of its owner (see reinstallStorage),
     * and no other table of the compiler is a view. The name of the table says nothing about it:
     * contexts that share a database have their tables there as base tables, whatever their names.
     * The server stores the names in lower case (--lower-case-table-names=1).
     */
    protected function isTableOfOtherContext(string $tableName): bool
    {
        if (is_null($this->viewsOnOtherContexts)) {
            $this->viewsOnOtherContexts = [];
            $views = $this->execute("SELECT \"TABLE_NAME\" FROM information_schema.\"TABLES\" WHERE \"TABLE_SCHEMA\" = DATABASE() AND \"TABLE_TYPE\" = 'VIEW'");
            foreach (is_array($views) ? $views : [] as $row) {
                $this->viewsOnOtherContexts[strtolower($row['TABLE_NAME'])] = true;
            }
        }
        return isset($this->viewsOnOtherContexts[strtolower($tableName)]);
    }

    public function executeCustomSQLQuery(string $query): bool|array
    {
        return $this->execute($query);
    }

    /**
     * Try to acquire a named, database-scoped advisory lock (non-blocking)
     *
     * Returns true when the lock is acquired. The lock is held by this database connection
     * until releaseLock() is called or the connection closes. Use this to ensure that at
     * most one request at a time performs a certain task (e.g. session garbage collection).
     */
    public function tryLock(string $name): bool
    {
        // Advisory locks are server-wide; prefix with a hash of the database name so
        // prototypes sharing a database server don't contend for each other's locks.
        // (GET_LOCK names are limited to 64 characters, so don't use the db name itself.)
        $lockName = md5($this->dbName) . "_{$name}";
        $result = (array) $this->execute("SELECT GET_LOCK('{$lockName}', 0) AS \"acquired\"");
        return (bool) (current($result)['acquired'] ?? false);
    }

    /**
     * Release an advisory lock acquired with tryLock()
     */
    public function releaseLock(string $name): void
    {
        $lockName = md5($this->dbName) . "_{$name}";
        $this->execute("SELECT RELEASE_LOCK('{$lockName}')");
    }
    
/**************************************************************************************************
 *
 * Implementation of RelationPlugInterface methods
 *
 *************************************************************************************************/
    
    /**
    * Check if link exists in database
    */
    public function linkExists(Link $link): bool
    {
        $srcAtomId = $this->getDBRepresentation($link->src());
        $tgtAtomId = $this->getDBRepresentation($link->tgt());

        // A relation declared on a MULTITABLE union concept has a column in the table
        // of each member (Ampersand issue #1716); the pair is in one of them.
        foreach ($link->relation()->getMysqlTables() as $relTable) {
            $result = $this->execute("SELECT * FROM \"{$relTable->getName()}\" WHERE \"{$relTable->srcCol()->getName()}\" = '{$srcAtomId}' AND \"{$relTable->tgtCol()->getName()}\" = '{$tgtAtomId}'");
            if (!empty($result)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The table of the relation that holds (or must hold) the pair (srcAtomId, tgtAtomId).
     *
     * A relation in one table: that table. A relation stored in several tables
     * (declared on a MULTITABLE union concept, Ampersand issue #1716): the table
     * whose key column holds the atom of the union concept, which is the source
     * for a relation stored in the table of its source and the target for one
     * stored in the table of its target.
     */
    protected function relationTableHolding(Relation $relation, string $srcAtomId, string $tgtAtomId): MysqlDBRelationTable
    {
        $tables = $relation->getMysqlTables();
        if (count($tables) === 1) {
            return current($tables);
        }
        foreach ($tables as $relTable) {
            $keyCol = match ($relTable->inTableOf()) {
                TableType::Src => $relTable->srcCol()->getName(),
                TableType::Tgt => $relTable->tgtCol()->getName(),
                default => throw new FatalException("A relation stored in several tables must be stored in concept tables; relation '{$relation}'"),
            };
            $keyAtomId = $relTable->inTableOf() === TableType::Src ? $srcAtomId : $tgtAtomId;
            $result = $this->execute("SELECT \"{$keyCol}\" FROM \"{$relTable->getName()}\" WHERE \"{$keyCol}\" = '{$keyAtomId}'");
            if (!empty($result)) {
                return $relTable;
            }
        }
        throw new FatalException("None of the tables of relation '{$relation}' holds the atom of the pair ('{$srcAtomId}', '{$tgtAtomId}')");
    }
    
    /**
    * Get all links given a relation
    *
    * If src and/or tgt atom is specified only links are returned with these atoms
    * @return \Ampersand\Core\Link[]
    */
    public function getAllLinks(Relation $relation, ?Atom $srcAtom = null, ?Atom $tgtAtom = null): array
    {
        $links = [];
        // A relation stored in several tables (Ampersand issue #1716) is the union of its parts
        foreach ($relation->getMysqlTables() as $relTable) {
            // Query all atoms in table. A view of a derived relation (Ampersand#1744) leaves out
            // DISTINCT so that the database can merge it into a query; reading it, we add it.
            $distinct = $relation->isView() ? "DISTINCT " : "";
            $query = "SELECT {$distinct}\"{$relTable->srcCol()->getName()}\" as \"src\", \"{$relTable->tgtCol()->getName()}\" as \"tgt\" FROM \"{$relTable->getName()}\"";

            // Construct WHERE-clause if applicable
            if (isset($srcAtom)) {
                $query .= " WHERE \"{$relTable->srcCol()->getName()}\" = '{$this->getDBRepresentation($srcAtom)}'";
            } else {
                $query .= " WHERE \"{$relTable->srcCol()->getName()}\" IS NOT NULL";
            }

            if (isset($tgtAtom)) {
                $query .= " AND \"{$relTable->tgtCol()->getName()}\" = '{$this->getDBRepresentation($tgtAtom)}'";
            } else {
                $query .= " AND \"{$relTable->tgtCol()->getName()}\" IS NOT NULL";
            }

            foreach ((array)$this->execute($query) as $row) {
                $links[] = new Link($relation, new Atom($row['src'], $relation->srcConcept), new Atom($row['tgt'], $relation->tgtConcept));
            }
        }

        return $links;
    }
    
    /**
     * Add link (srcAtom,tgtAtom) into database table for relation r
     */
    public function addLink(Link $link): void
    {
        $relation = $link->relation();
        $srcAtomId = $this->getDBRepresentation($link->src());
        $tgtAtomId = $this->getDBRepresentation($link->tgt());

        $relTable = $this->relationTableHolding($relation, $srcAtomId, $tgtAtomId);
        $table = $relTable->getName();
        $srcCol = $relTable->srcCol()->getName();
        $tgtCol = $relTable->tgtCol()->getName();

        try {
            switch ($relTable->inTableOf()) {
                case TableType::Binary: // Relation is administrated in n-n table
                    $this->execute("REPLACE INTO \"{$table}\" (\"{$srcCol}\", \"{$tgtCol}\") VALUES ('{$srcAtomId}', '{$tgtAtomId}')");
                    break;
                case TableType::Src: // Relation is administrated in concept table (wide) of source of relation
                    $this->execute("UPDATE \"{$table}\" SET \"{$tgtCol}\" = '{$tgtAtomId}' WHERE \"{$srcCol}\" = '{$srcAtomId}'");
                    break;
                case TableType::Tgt: //  Relation is administrated in concept table (wide) of target of relation
                    $this->execute("UPDATE \"{$table}\" SET \"{$srcCol}\" = '{$srcAtomId}' WHERE \"{$tgtCol}\" = '{$tgtAtomId}'");
                    break;
                default:
                    throw new FatalException("Unsupported TableType '{$relTable->inTableOf()->value}' to addLink for for relation '{$relation}'");
            }
        } catch (DuplicateIdentityException $e) {
            $this->refuseDuplicate($relation, $relTable, $srcAtomId, $tgtAtomId, $e);
            return;
        }

        // Check if query resulted in an affected row
        $this->checkForAffectedRows();

        $this->recordDeltaPair($relation, $srcAtomId, $tgtAtomId);
    }
    
    /**
     * Report a link that the database refused, because it gives an atom of a product type the
     * components of another atom (prototype#631), as a violation of the identity rule.
     *
     * The unique index over the components refuses the write at once, where the identity rule is
     * only checked when the transaction closes. So the write is left out, and the transaction gets
     * the pair of the two atoms with the same components: it reports that violation as it reports a
     * broken invariant, and rolls back. Without an identity rule or an open transaction to report
     * to, the refusal stays the error of the database.
     */
    protected function refuseDuplicate(Relation $relation, MysqlDBRelationTable $relTable, string $srcAtomId, string $tgtAtomId, DuplicateIdentityException $e): void
    {
        $inSrc = $relTable->inTableOf() === TableType::Src;
        $concept = $inSrc ? $relation->srcConcept : $relation->tgtConcept;
        $rule = $concept->getIdentityRule();
        $transaction = Transaction::getCurrent();
        if (is_null($rule) || is_null($transaction) || $relTable->inTableOf() === TableType::Binary) {
            throw $e;
        }

        // The other atom: the one whose components equal those of this atom after the write
        $table = $relTable->getName();
        $keyCol = ($inSrc ? $relTable->srcCol() : $relTable->tgtCol())->getName();
        $setCol = ($inSrc ? $relTable->tgtCol() : $relTable->srcCol())->getName();
        $atomId = $inSrc ? $srcAtomId : $tgtAtomId;
        $value = $inSrc ? $tgtAtomId : $srcAtomId;
        $same = ["o.\"{$setCol}\" = '{$value}'", ...$this->sameComponents($concept, $table, $setCol)];
        $result = $this->execute(
            "SELECT o.\"{$keyCol}\" AS \"other\" FROM \"{$table}\" o JOIN \"{$table}\" s ON s.\"{$keyCol}\" = '{$atomId}'"
            . " WHERE o.\"{$keyCol}\" <> '{$atomId}' AND " . implode(' AND ', $same) . " LOCK IN SHARE MODE"
        );
        $other = is_array($result) ? ($result[0]['other'] ?? null) : null;
        if (is_null($other)) {
            throw $e;
        }

        $this->logger->info("The index {$e->indexName} refused a duplicate of {$other}; reported as a violation of {$rule}");
        $transaction->refuseWrite(new Violation($rule, $atomId, $other));
    }

    /**
     * The conditions that the other atom o has the same components as the atom s, for each component
     * of the product type in the given table, other than the column of the refused write.
     *
     * @return string[]
     */
    private function sameComponents(Concept $concept, string $table, string $setCol): array
    {
        $same = [];
        foreach ($concept->getComponentRelations() as $component) {
            foreach ($component->getMysqlTables() as $componentTable) {
                $type = $componentTable->inTableOf();
                if ($componentTable->getName() !== $table || $type === TableType::Binary) {
                    continue;
                }
                $col = ($type === TableType::Src ? $componentTable->tgtCol() : $componentTable->srcCol())->getName();
                if ($col !== $setCol) {
                    $same[] = "o.\"{$col}\" = s.\"{$col}\"";
                }
            }
        }
        return $same;
    }

    /**
     * Delete link (srcAtom,tgtAtom) into database table for relation r
     */
    public function deleteLink(Link $link): void
    {
        $relation = $link->relation();
        $srcAtomId = $this->getDBRepresentation($link->src());
        $tgtAtomId = $this->getDBRepresentation($link->tgt());

        $relTable = $this->relationTableHolding($relation, $srcAtomId, $tgtAtomId);
        $table = $relTable->getName();
        $srcCol = $relTable->srcCol()->getName();
        $tgtCol = $relTable->tgtCol()->getName();
         
        switch ($relTable->inTableOf()) {
            case TableType::Binary: // Relation is administrated in n-n table
                $this->execute("DELETE FROM \"{$table}\" WHERE \"{$srcCol}\" = '{$srcAtomId}' AND \"{$tgtCol}\" = '{$tgtAtomId}'");
                break;
            case TableType::Src: // Relation is administrated in concept table (wide) of source of relation
                if (!$relTable->tgtCol()->nullAllowed()) {
                    throw new FatalException("Cannot delete link {$link} because target column '{$tgtCol}' in table '{$table}' may not be set to null");
                }
                // Source atom can be used in WHERE statement
                $this->execute("UPDATE \"{$table}\" SET \"{$tgtCol}\" = NULL WHERE \"{$srcCol}\" = '{$srcAtomId}'");
                break;
            case TableType::Tgt: //  Relation is administrated in concept table (wide) of target of relation
                if (!$relTable->srcCol()->nullAllowed()) {
                    throw new FatalException("Cannot delete link {$link} because source column '{$srcCol}' in table '{$table}' may not be set to null");
                }
                // Target atom can be used in WHERE statement
                $this->execute("UPDATE \"{$table}\" SET \"{$srcCol}\" = NULL WHERE \"{$tgtCol}\" = '{$tgtAtomId}'");
                break;
            default:
                throw new FatalException("Unsupported TableType '{$relTable->inTableOf()->value}' to deleteLink for for relation '{$relation}'");
        }

        $this->checkForAffectedRows(); // Check if query resulted in an affected row

        $this->recordDeltaPair($relation, $srcAtomId, $tgtAtomId);
    }
    
    /**
     * Undocumented function
     *
     * @param \Ampersand\Core\Relation $relation relation from which to delete all links
     * @param \Ampersand\Core\Atom $atom atom for which to delete all links
     * @param \Ampersand\Core\SrcOrTgt $srcOrTgt specifies to delete all link with $atom as src or tgt
     */
    public function deleteAllLinks(Relation $relation, Atom $atom, SrcOrTgt $srcOrTgt): void
    {
        $atomId = $this->getDBRepresentation($atom);

        // A relation stored in several tables (Ampersand issue #1716) loses the atom's pairs in each of them
        foreach ($relation->getMysqlTables() as $relationTable) {
            $whereCol = match ($srcOrTgt) {
                SrcOrTgt::SRC => $relationTable->srcCol(),
                SrcOrTgt::TGT => $relationTable->tgtCol()
            };

            switch ($relationTable->inTableOf()) {
                case TableType::Binary: // n-n table -> remove entire row
                    $query = "DELETE FROM \"{$relationTable->getName()}\" WHERE \"{$whereCol->getName()}\" = '{$atomId}'";
                    break;
                case TableType::Src: // administrated in table of src
                    $setCol = $relationTable->tgtCol();
                    $query = "UPDATE \"{$relationTable->getName()}\" SET \"{$setCol->getName()}\" = NULL WHERE \"{$whereCol->getName()}\" = '{$atomId}'";
                    break;
                case TableType::Tgt: // adminsitrated in table of tgt
                    $setCol = $relationTable->srcCol();
                    $query = "UPDATE \"{$relationTable->getName()}\" SET \"{$setCol->getName()}\" = NULL WHERE \"{$whereCol->getName()}\" = '{$atomId}'";
                    break;
                default:
                    throw new FatalException("Unsupported TableType '{$relationTable->inTableOf()->value}' to deleteAllLinks for for relation '{$relation}'");
            }

            $this->execute($query);
        }

        // The removed pairs are not individually recorded; conjuncts on this
        // relation need full re-evaluation this transaction.
        $this->markDeltaBulkMutated($relation);
    }

    /**
     * Store the pairs of a query in a temporary table, without duplicates (Ampersand issue #1762)
     *
     * The query yields the columns "src" and "tgt", as a violation query of a conjunct does.
     * The set-based statements below read the pairs from this table, so that the query runs
     * once and no statement reads the table it writes.
     *
     * The query runs as a plain SELECT, which InnoDB answers from the snapshot of the transaction
     * without locks, and PHP writes its pairs in the table. Under REPEATABLE READ a
     * `CREATE TABLE … AS SELECT` would put a shared lock on every row it reads. The built-in
     * ENFORCE that allows Anonymous reads every row of SESSION, while each request that starts a
     * session holds a lock on its own row, so concurrent requests without a cookie deadlocked
     * (prototype#600).
     *
     * @param string[] $pairsQueries queries whose union is the set of pairs
     * @return string the name of the temporary table
     */
    public function materializePairs(array $pairsQueries): string
    {
        $name = "enforce_pairs_" . (++$this->pairTableCount);
        $selects = array_map(
            fn (string $query, int $i) => "SELECT \"src\", \"tgt\" FROM ({$query}) AS \"p{$i}\" WHERE \"src\" IS NOT NULL AND \"tgt\" IS NOT NULL",
            array_values($pairsQueries),
            array_keys(array_values($pairsQueries))
        );
        // UNION leaves out the duplicates, also those between the queries
        $union = implode(" UNION ", $selects);
        // LIMIT 0 gives the table the column types of the query, and reads no row
        $this->execute("CREATE TEMPORARY TABLE \"{$name}\" AS SELECT * FROM ({$union}) AS \"pairs\" LIMIT 0");
        foreach (array_chunk((array) $this->execute($union), 500) as $chunk) {
            $values = array_map(
                fn (array $row) => "('{$this->escape((string) $row['src'])}', '{$this->escape((string) $row['tgt'])}')",
                $chunk
            );
            $this->execute("INSERT INTO \"{$name}\" (\"src\", \"tgt\") VALUES " . implode(", ", $values));
        }
        return $name;
    }

    /**
     * The number of pairs in a table made by materializePairs()
     */
    public function countPairs(string $pairTable): int
    {
        $result = $this->execute("SELECT COUNT(*) AS \"n\" FROM \"{$pairTable}\"");
        return (int) ($result[0]['n'] ?? 0);
    }

    /**
     * Drop a table made by materializePairs()
     */
    public function dropPairs(string $pairTable): void
    {
        $this->execute("DROP TEMPORARY TABLE IF EXISTS \"{$pairTable}\"");
    }

    /**
     * The atoms in a column of a pair table that the concept does not hold yet
     *
     * A concept without a table of its own and without an all-atoms query stores no atoms,
     * so nothing is missing there.
     *
     * @param string $col "src" or "tgt"
     * @return string[] the database representation of the missing atoms
     */
    public function missingAtomIds(string $pairTable, string $col, Concept $concept): array
    {
        if ($concept->hasConceptTable()) {
            $table = $concept->getConceptTableInfo();
            $firstCol = $table->getFirstCol()->getName();
            $query = "SELECT DISTINCT p.\"{$col}\" AS \"atomId\" FROM \"{$pairTable}\" AS p"
                . " WHERE NOT EXISTS (SELECT 1 FROM \"{$table->getName()}\" AS a WHERE a.\"{$firstCol}\" = p.\"{$col}\")";
        } elseif ($concept->hasAllAtomsQuery()) {
            $query = "SELECT DISTINCT p.\"{$col}\" AS \"atomId\" FROM \"{$pairTable}\" AS p"
                . " WHERE p.\"{$col}\" NOT IN (SELECT \"atomId\" FROM ({$concept->getAllAtomsQuery()}) AS \"members\")";
        } else {
            return [];
        }
        return array_column((array) $this->execute($query), 'atomId');
    }

    /**
     * Add the pairs of a pair table to a relation, with one statement per table of the relation
     *
     * The atoms of the pairs exist already (Relation::addLinksFromQuery adds the missing ones),
     * because a relation stored in a concept table writes its pair in the row of an atom.
     * A relation stored in several tables (MULTITABLE, Ampersand issue #1716) gets each pair
     * in the table that holds the row of its atom, because the join finds the row there only.
     */
    public function addLinksFromTable(Relation $relation, string $pairTable): void
    {
        foreach ($relation->getMysqlTables() as $relTable) {
            $table = $relTable->getName();
            $srcCol = $relTable->srcCol()->getName();
            $tgtCol = $relTable->tgtCol()->getName();
            $query = match ($relTable->inTableOf()) {
                // The pairs of a violation query are not in the relation yet; the guard keeps the
                // statement idempotent, as REPLACE INTO is in addLink(), without INSERT IGNORE,
                // which would turn every error into a warning
                TableType::Binary => "INSERT INTO \"{$table}\" (\"{$srcCol}\", \"{$tgtCol}\") SELECT p.\"src\", p.\"tgt\" FROM \"{$pairTable}\" AS p"
                    . " WHERE NOT EXISTS (SELECT 1 FROM \"{$table}\" AS r WHERE r.\"{$srcCol}\" = p.\"src\" AND r.\"{$tgtCol}\" = p.\"tgt\")",
                TableType::Src => "UPDATE \"{$table}\" AS t JOIN \"{$pairTable}\" AS p ON t.\"{$srcCol}\" = p.\"src\" SET t.\"{$tgtCol}\" = p.\"tgt\"",
                TableType::Tgt => "UPDATE \"{$table}\" AS t JOIN \"{$pairTable}\" AS p ON t.\"{$tgtCol}\" = p.\"tgt\" SET t.\"{$srcCol}\" = p.\"src\"",
                default => throw new FatalException("Unsupported TableType '{$relTable->inTableOf()->value}' to add links for relation '{$relation}'"),
            };
            $this->execute($query);
        }
        // The added pairs are not individually recorded; conjuncts on this
        // relation need full re-evaluation this transaction.
        $this->markDeltaBulkMutated($relation);
    }

    /**
     * Remove the pairs of a pair table from a relation, with one statement per table of the relation
     */
    public function deleteLinksFromTable(Relation $relation, string $pairTable): void
    {
        foreach ($relation->getMysqlTables() as $relTable) {
            $table = $relTable->getName();
            $srcCol = $relTable->srcCol()->getName();
            $tgtCol = $relTable->tgtCol()->getName();
            $join = "JOIN \"{$pairTable}\" AS p ON t.\"{$srcCol}\" = p.\"src\" AND t.\"{$tgtCol}\" = p.\"tgt\"";
            switch ($relTable->inTableOf()) {
                case TableType::Binary:
                    $query = "DELETE t FROM \"{$table}\" AS t {$join}";
                    break;
                case TableType::Src:
                    if (!$relTable->tgtCol()->nullAllowed()) {
                        throw new FatalException("Cannot delete links of relation '{$relation}' because target column '{$tgtCol}' in table '{$table}' may not be set to null");
                    }
                    $query = "UPDATE \"{$table}\" AS t {$join} SET t.\"{$tgtCol}\" = NULL";
                    break;
                case TableType::Tgt:
                    if (!$relTable->srcCol()->nullAllowed()) {
                        throw new FatalException("Cannot delete links of relation '{$relation}' because source column '{$srcCol}' in table '{$table}' may not be set to null");
                    }
                    $query = "UPDATE \"{$table}\" AS t {$join} SET t.\"{$srcCol}\" = NULL";
                    break;
                default:
                    throw new FatalException("Unsupported TableType '{$relTable->inTableOf()->value}' to delete links for relation '{$relation}'");
            }
            $this->execute($query);
        }
        $this->markDeltaBulkMutated($relation);
    }

    /**
     * Delete all links in a relation
     */
    public function emptyRelation(Relation $relation): void
    {
        // A relation stored in several tables (Ampersand issue #1716) is emptied in each of them
        foreach ($relation->getMysqlTables() as $relationTable) {
            switch ($relationTable->inTableOf()) {
                case TableType::Binary: // If n-n table, remove all rows
                    $this->execute("DELETE FROM \"{$relationTable->getName()}\"");
                    break;
                case TableType::Src: // If in table of src concept, set tgt col to null
                    $this->execute("UPDATE \"{$relationTable->getName()}\" SET \"{$relationTable->tgtCol()->getName()}\" = NULL");
                    break;
                case TableType::Tgt: // If in table of tgt concept, set src col to null
                    $this->execute("UPDATE \"{$relationTable->getName()}\" SET \"{$relationTable->srcCol()->getName()}\" = NULL");
                    break;
                default:
                    throw new FatalException("Unknown 'tableOf' option for relation '{$relation}'");
            }
        }

        // The removed pairs are not individually recorded; conjuncts on this
        // relation need full re-evaluation this transaction.
        $this->markDeltaBulkMutated($relation);
    }
    
/**************************************************************************************************
 *
 * Implementation of PlugInterface methods
 *
 *************************************************************************************************/
    
    /**
     * Execute query for given interface expression and source atom
     */
    public function executeIfcExpression(InterfaceExprObject $ifc, Atom $srcAtom): mixed
    {
        $srcAtomId = $this->getDBRepresentation($srcAtom);
        $query = $ifc->getQuery();

        if (strpos($query, '_SRCATOM') !== false) {
            $query = str_replace('_SRCATOM', $srcAtomId, $query);
        } else {
            $query = "SELECT DISTINCT * FROM ({$query}) AS \"results\" WHERE \"src\" = '{$srcAtomId}' AND \"tgt\" IS NOT NULL";
        }
        return $this->execute($query);
    }
    
    /**
     * Execute query for giver view segement and source atom
     */
    public function executeViewExpression(ViewSegment $view, Atom $srcAtom): array
    {
        $srcAtomId = $this->getDBRepresentation($srcAtom);
        $viewSQL = $view->getQuery();
        
        if (strpos($viewSQL, '_SRCATOM') !== false) {
            $query = str_replace('_SRCATOM', $srcAtomId, $viewSQL);
        } else {
            $query = "SELECT DISTINCT \"tgt\" FROM ({$viewSQL}) AS \"results\" WHERE \"src\" = '{$srcAtomId}' AND \"tgt\" IS NOT NULL";
        }
        
        return array_column((array) $this->execute($query), 'tgt');
    }
    
/**************************************************************************************************
 *
 * Helper functions
 *
 *************************************************************************************************/
    
    /**
     * Check if insert/update/delete function resulted in updated record(s)
     * If not, report warning (or throw exception) to indicate that something is going wrong
     *
     * @throws \Exception when no records are affected and application is not in production mode
     */
    protected function checkForAffectedRows(): void
    {
        if ($this->dbLink->affected_rows == 0) {
            if ($this->debugMode) {
                throw new MysqlQueryException("Oops.. something went wrong. No records affected in database with query: {$this->lastQuery}");
            } else { // silent + warning in log
                $this->logger->warning("No recors affected with query: {$this->lastQuery}");
            }
        }
    }
}
