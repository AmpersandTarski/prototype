<?php

/*
 * This file is part of the Ampersand backend framework.
 *
 */

namespace Ampersand;

use Exception;
use Ampersand\Plugs\MysqlDB\MysqlDB;
use Ampersand\Core\Concept;
use Ampersand\Core\Relation;
use Ampersand\Plugs\MysqlConjunctCache\MysqlConjunctCache;
use Ampersand\Plugs\StorageInterface;
use Ampersand\Rule\Conjunct;
use Ampersand\Rule\RuleEngine;
use Ampersand\Rule\ExecEngine;
use Ampersand\Rule\Rule;
use Ampersand\Rule\Violation;
use Ampersand\AmpersandApp;
use Ampersand\Event\TransactionEvent;
use Ampersand\Exception\FatalException;
use Ampersand\Exception\InvalidOptionException;
use Ampersand\Misc\Otel;
use Psr\Log\LoggerInterface;
use Ampersand\Log\Logger;

/**
 *
 * @author Michiel Stornebrink (https://github.com/Michiel-s)
 *
 */
class Transaction
{
    /**
     * Points to the current open transaction
     */
    private static ?Transaction $currentTransaction = null;
    
    /**
     * Transaction number (random int)
     */
    private int $id;
    
    /**
     * Logger
     */
    private LoggerInterface $logger;

    /**
     * Reference to Ampersand app for which this transaction is instantiated
     */
    protected AmpersandApp $app;
    
    /**
     * Contains all affected Concepts during a transaction
     *
     * @var \Ampersand\Core\Concept[]
     */
    private array $affectedConcepts = [];
    
    /**
     * Contains all affected relations during a transaction
     *
     * @var \Ampersand\Core\Relation[]
     */
    private array $affectedRelations = [];
    
    /**
     * Conjuncts whose cache rows were maintained by the delta protocol in
     * this transaction (issue Ampersand#1684)
     *
     * @var \Ampersand\Rule\Conjunct[]
     */
    private array $deltaMaintainedConjuncts = [];

    /**
     * Specifies if invariant rules hold
     *
     * Null if no transaction has occurred (yet)
     */
    private ?bool $invariantRulesHold = null;

    /**
     * Bulk-load mode: when true this transaction commits its data WITHOUT evaluating
     * affected conjuncts (invariant checking is deferred to a single later pass, e.g.
     * GET /admin/ruleengine/evaluate/all). Turns a record-by-record import from O(n²)
     * into O(n). See DesignChoices OK-07.
     */
    private bool $conjunctsDeferred = false;

    /**
     * The writes that the database refused because they break the identity of a product type
     * (prototype#631), as violations of its identity rule. The database cannot hold such a write,
     * so a transaction with one never commits.
     *
     * @var \Ampersand\Rule\Violation[]
     */
    private array $refusedWrites = [];
    
    /**
     * Specifies if the transaction is committed or rolled back
     *
     * Null if transaction is still open (i.e. not committed nor rolled back)
     */
    private ?bool $isCommitted = null;
    
    /**
     * List with storages that are affected in this transaction
     *
     * Used to commit/rollback all storages when this transaction is closed
     *
     * @var \Ampersand\Plugs\StorageInterface[] $storages
     */
    private array $storages = [];

    /**
     * List of exec engines
     *
     * @var \Ampersand\Rule\ExecEngine[]
     */
    protected array $execEngines = [];

    /**
     * List of services (i.e. role names) for which a run is requested
     *
     * @var string[]
     */
    protected array $requestedServiceIds = [];

    /**
     * Counts every mutation registered in this transaction (link add/delete, atom add/delete,
     * set-level deletes). Together with $conjunctEvalStamps this tells whether a conjunct's
     * in-memory evaluation is still current: a conjunct whose stamp equals the current counter
     * was evaluated after the last mutation, so re-evaluating it must return the same result
     * (a violation query is a deterministic function of the database state, and within one
     * SQL transaction on one connection no other writer can intervene). See issue #443.
     */
    protected int $mutationCount = 0;

    /**
     * Mutation counter value at the time each conjunct was last evaluated in this transaction
     *
     * @var array<string, int> conjunct id => mutation counter value
     */
    protected array $conjunctEvalStamps = [];

    /**
     * Return the current open transaction, or null when no transaction is open
     *
     * Unlike AmpersandApp::getCurrentTransaction() this never opens a new transaction
     */
    public static function getCurrent(): ?Transaction
    {
        return self::$currentTransaction;
    }

    /**
     * Constructor
     *
     * Note! Don't use this constructor. Use AmpersandApp::newTransaction of AmpersandApp::getCurrentTransaction instead
     */
    public function __construct(AmpersandApp $app, LoggerInterface $logger)
    {
        $this->logger = $logger;
        $this->app = $app;

        // Check to ensure only a single open transaction. AmpersandApp class is responsible for this.
        if (!is_null(self::$currentTransaction)) {
            throw new FatalException("Something is wrong in the code. Only a single open transaction is allowed.");
        } else {
            self::$currentTransaction = $this;
        }

        $this->id = rand();
        $this->logger->info("Opening transaction: {$this->id}");
        $this->initExecEngines();
    }

    /**
     * Function is called when object is treated as a string
     */
    public function __toString(): string
    {
        return 'Transaction ' . $this->id;
    }

    protected function initExecEngines(): void
    {
        $execEngineRoleNames = $this->app->getSettings()->get('execengine.execEngineRoleNames');
        foreach ((array) $execEngineRoleNames as $roleName) {
            try {
                $role = $this->app->getModel()->getRoleByName($roleName);
                $this->execEngines[] = new ExecEngine($role, $this, $this->app, Logger::getLogger('EXECENGINE'));
            } catch (Exception $e) {
                $this->logger->warning("ExecEngine role '{$roleName}' configured, but role is not used/defined in &-script");
            }
        }
    }

    /**
     * Run exec engines
     *
     * CheckAllRules specifies if all rules must be evaluated (true) or only the affected rules in this transaction (false)
     */
    public function runExecEngine(bool $checkAllRules = false): Transaction
    {
        return Otel::span('execengine run', fn () => $this->doRunExecEngine($checkAllRules));
    }

    protected function doRunExecEngine(bool $checkAllRules = false): Transaction
    {
        $logger = Logger::getLogger('EXECENGINE');
        $logger->info("ExecEngine started");

        // Initial values
        $maxRunCount = $this->app->getSettings()->get('execengine.maxRunCount');
        $autoRerun = $this->app->getSettings()->get('execengine.autoRerun');
        $doRun = true;
        $runCounter = 0;

        // A transaction with a refused write rolls back, so its rules need no repair (OK-46)
        if (!empty($this->refusedWrites)) {
            $logger->info("ExecEngine skipped, because the database refused a write");
            return $this;
        }

        // Classifications across contexts are restored first, because they add atoms that rules depend on
        $this->restoreClassifications();

        // Rules to check
        $rulesToCheck = $checkAllRules ? $this->app->getModel()->getAllRules() : $this->getAffectedRules();

        // Do run exec engines while there is work to do
        do {
            $runCounter++;
            $logger->info("ExecEngine run #{$this->id}-{$runCounter} (auto rerun: " . var_export($autoRerun, true) . ")");
            
            // Run all exec engines
            $rulesFixed = [];
            foreach ($this->execEngines as $ee) {
                $logger->debug("Select exec engine '{{$ee->getId()}}'");
                $rulesFixed = array_merge($rulesFixed, $ee->checkFixRules($rulesToCheck));
            }

            // Run all requested services
            foreach ($this->requestedServiceIds as $serviceId) {
                $logger->debug("Select service '{{$serviceId}}'");
                $rulesFixed = array_merge($rulesFixed, $this->runService($serviceId));
            }
            $this->requestedServiceIds = []; // Empty list of requested services

            // If no rules fixed (i.e. no violations) in this loop, or a write was refused: stop exec engine
            if (empty($rulesFixed) || !empty($this->refusedWrites)) {
                $doRun = false;
            }

            // Prevent infinite loop in exec engine reruns
            if ($runCounter >= $maxRunCount && $doRun) {
                $logger->error("Maximum reruns exceeded. Rules fixed in last run:" . implode(', ', $rulesFixed) . ")");
                $this->app->userLog()->error("Maximum reruns exceeded for ExecEngine", ['Rules fixed in last run' => $rulesFixed]);
                $doRun = false;
            }
            $logger->debug("Exec engine run finished");
            $rulesToCheck = $this->getAffectedRules(); // next run only affected rules need to be checked
        } while ($doRun && $autoRerun);

        $logger->info("ExecEngine finished");
        
        return $this;
    }

    /**
     * Restore the classifications that relate concepts with tables of their own
     *
     * In a system of contexts a concept is stored in the database of the context that owns it.
     * A classification 'CLASSIFY S ISA G' that relates concepts of two contexts therefore cannot be
     * kept by storing S and G in one table. This application keeps it instead: it stores every atom
     * of S in the table of G as well. The application that owns S does not know of the classification,
     * so its new atoms are brought across here, before the rules are evaluated.
     *
     * Only the application of the database of the context that states the classification keeps it
     * (OK-38): a context that merely reads the databases of S and G leaves it to that application,
     * and may lack the right to write there.
     */
    protected function restoreClassifications(): void
    {
        foreach ($this->app->getModel()->getAllConcepts() as $specific) {
            if (!$specific->hasConceptTable()) {
                continue;
            }
            foreach ($specific->getRestoredGeneralizations() as $generic) {
                if (!$generic->hasConceptTable()
                    || $generic->getConceptTableInfo()->getName() === $specific->getConceptTableInfo()->getName()
                ) {
                    continue;
                }
                foreach ($generic->getPlugs() as $plug) {
                    if ($plug instanceof MysqlDB) {
                        $this->addAffectedStorage($plug);
                        $plug->startTransaction($this);
                        if ($plug->copyAtomsToGeneralization($specific, $generic) > 0) {
                            $this->addAffectedConcept($generic);
                        }
                    }
                }
            }
        }
    }

    /**
     * Run exec engine for affected rules in this transaction
     */
    public function singleRunForExecEngine(string $id): Transaction
    {
        // Find/run specific exec engine
        foreach ($this->execEngines as $ee) {
            if ($ee->getId() == $id) {
                $ee->checkFixRules($this->getAffectedRules());
            }
        }

        return $this;
    }

    /**********************************************************************************************
     * SERVICES
     *********************************************************************************************/

    public function requestServiceRun(string $serviceId): void
    {
        if (!in_array($serviceId, $this->requestedServiceIds)) {
            $this->requestedServiceIds[] = $serviceId;
        }
    }

    /**
     * Single run of a specific service
     * A service is a collection of RULES that are evaluated and fixed the same way as with ExecEngine roles
     *
     * @param string $serviceId identifier of the service (i.e. name of ROLE)
     * @return \Ampersand\Rule\Rule[] $rulesFixed by this service
     */
    protected function runService(string $serviceId): array
    {
        try {
            $role = $this->app->getModel()->getRoleByName($serviceId);
        } catch (Exception $e) {
            $this->logger->warning("Transaction::runService is called with role '{$serviceId}', but this role is not used/defined in &-script");
        }

        if (isset($role)) {
            $service = new ExecEngine($role, $this, $this->app, Logger::getLogger('EXECENGINE'));
            return $service->checkFixRules($role->maintains()); // check all rules of this service
        } else {
            return [];
        }
    }

    /**********************************************************************************************
     * CLOSING THE TRANSACTION (leading to a commit or rollback)
     *********************************************************************************************/

    /**
     * Cancel (i.e. rollback) the transaction
     */
    public function cancel(): Transaction
    {
        $this->logger->info("Request to cancel transaction: {$this->id}");

        if ($this->isClosed()) {
            throw new InvalidOptionException("Cannot cancel transaction, because transaction is already closed");
        }

        $this->rollback();

        self::$currentTransaction = null; // unset currentTransaction
        return $this;
    }

    /**
     * Alias for closing the transaction with the intention to rollback
     *
     * Affected conjuncts are evaluated and invariant rule violations are reported
     */
    public function dryRun(): Transaction
    {
        return $this->close(true);
    }
    
    /**
     * Close transaction
     */
    public function close(bool $dryRun = false, bool $ignoreInvariantViolations = false, bool $deferConjuncts = false): self
    {
        return Otel::span('transaction close', fn () => $this->doClose($dryRun, $ignoreInvariantViolations, $deferConjuncts));
    }

    protected function doClose(bool $dryRun, bool $ignoreInvariantViolations, bool $deferConjuncts): self
    {
        $this->logger->info("Request to close transaction: {$this->id}");

        if ($this->isClosed()) {
            throw new InvalidOptionException("Cannot close transaction, because transaction is already closed");
        }

        // Bulk-load mode (OK-07): commit the data without evaluating conjuncts or checking
        // invariants now. Validation is deferred to a single later pass over the whole result
        // (e.g. GET /admin/ruleengine/evaluate/all). This keeps a record-by-record import at
        // O(n) instead of O(n²). A dry run never defers (it exists to check invariants).
        if ($deferConjuncts && !$dryRun && empty($this->refusedWrites)) {
            $this->conjunctsDeferred = true;
            $this->invariantRulesHold = null; // not checked in this transaction
            $this->logger->info("Commit transaction {$this->id} with deferred conjunct evaluation");
            $this->commit();
            self::$currentTransaction = null;
            return $this;
        }

        // (Re)evaluate affected conjuncts, unless a refused write makes the transaction roll back (OK-46)
        $deltaMode = $this->app->getSettings()->get('transactions.deltaConjunctMaintenance', 'off');
        if (!empty($this->refusedWrites)) {
            $this->logger->info("Conjuncts not evaluated, because the database refused a write");
        } elseif ($deltaMode === 'off') {
            foreach ($this->getAffectedConjuncts() as $conj) {
                if ($this->isSkippableCleanConjunct($conj)) {
                    continue;
                }
                $conj->evaluate(); // violations are persisted below, only when transaction is committed
            }
        } else {
            $this->evaluateAffectedConjunctsWithDelta($deltaMode === 'shadow');
        }

        // Check invariant rules
        $this->invariantRulesHold = $this->checkInvariantRules();
        
        // Decide action (commit or rollback)
        if ($dryRun) {
            $this->logger->info("Rollback transaction, because dry run was requested");
            $this->rollback();
        } else {
            if ($this->invariantRulesHold) {
                $this->logger->info("Commit transaction: {$this->id}");
                $this->commit();
            } elseif (empty($this->refusedWrites) && ($this->app->getSettings()->get('transactions.ignoreInvariantViolations') || $ignoreInvariantViolations)) {
                $this->logger->warning("Commit transaction {$this->id} with invariant violations");
                $this->commit();
            } else {
                $this->logger->info("Rollback transaction {$this->id}, because invariant rules do not hold");
                $this->rollback();
            }
        }
        
        self::$currentTransaction = null; // unset currentTransaction

        // Reset the per-transaction delta administration of the conjuncts.
        // Must happen after commit()/rollback(): commit's persistCacheItem
        // consults the maintainedByDelta flag.
        foreach ($this->deltaMaintainedConjuncts as $conj) {
            $conj->resetDeltaMaintained();
        }
        $this->deltaMaintainedConjuncts = [];

        return $this;
    }

    /**
     * True when transactions.skipCleanConjuncts allows keeping the conjunct's in-memory result:
     * it was evaluated in this transaction (typically by the ExecEngine's last fixpoint
     * iteration) with no mutation registered afterwards, so it would evaluate to the same
     * result; the in-memory result already serves the invariant check and the cache persist
     * at commit. See issue #443.
     */
    protected function isSkippableCleanConjunct(Conjunct $conj): bool
    {
        if (!$this->app->getSettings()->get('transactions.skipCleanConjuncts', false)
            || !$this->isCleanSinceEvaluation($conj)) {
            return false;
        }
        $this->logger->debug("Skip evaluation of conjunct '{$conj}': evaluated in this transaction with no mutations afterwards");
        return true;
    }

    /**
     * Evaluate the affected conjuncts with delta-scoped re-evaluation where
     * possible (issue Ampersand#1684), full evaluation otherwise.
     *
     * A conjunct is maintained by the delta protocol only when the compiler
     * emitted candidate queries for it, it is not affected via a touched
     * concept (the candidate calculus covers relation changes only), and every
     * touched relation that affects it has a recorded delta and a candidate
     * query. Anything else keeps today's full evaluation — correctness never
     * depends on the delta path.
     *
     * In shadow mode the delta protocol runs first, then the conjunct is
     * evaluated in full as before; a difference between the two results is
     * logged as an error. The fully evaluated result remains authoritative
     * (it is persisted at commit, wholesale, exactly as without this feature).
     */
    protected function evaluateAffectedConjunctsWithDelta(bool $shadow): void
    {
        $pool = $this->app->getConjunctCache();
        if (!$pool instanceof MysqlConjunctCache) {
            $this->logger->warning("Delta conjunct maintenance requested, but no MySQL-backed conjunct cache is available; keeping full evaluation");
            foreach ($this->getAffectedConjuncts() as $conj) {
                if ($this->isSkippableCleanConjunct($conj)) {
                    continue;
                }
                $conj->evaluate();
            }
            return;
        }
        $db = $pool->getDatabase();
        $cacheTable = $pool->getTableName();
        $touched = $db->getDeltaTouchedRelations(); // relation signature => delta table name

        // Conjuncts affected via a touched concept keep full evaluation
        $conceptConjunctIds = [];
        foreach ($this->affectedConcepts as $concept) {
            foreach ($concept->getRelatedConjuncts() as $conj) {
                $conceptConjunctIds[$conj->getId()] = true;
            }
        }

        $countDelta = 0;
        $countFull = 0;
        $countSkipped = 0;
        foreach ($this->getAffectedConjuncts() as $conj) {
            // A clean conjunct (see isSkippableCleanConjunct) keeps its in-memory result,
            // which commit persists wholesale; neither evaluation nor delta maintenance needed.
            if ($this->isSkippableCleanConjunct($conj)) {
                $countSkipped++;
                continue;
            }
            $sigs = [];
            $eligible = $conj->hasDeltaQueries() && !isset($conceptConjunctIds[$conj->getId()]);
            if ($eligible) {
                foreach ($this->affectedRelations as $relation) {
                    if (!in_array($conj, $relation->getRelatedConjuncts())) {
                        continue;
                    }
                    $sig = $relation->signature;
                    if (!isset($touched[$sig]) || $db->isDeltaBulkMutated($sig) || !$conj->hasDeltaQueryFor($sig)) {
                        $eligible = false;
                        break;
                    }
                    $sigs[] = $sig;
                }
            }

            if (!$eligible || empty($sigs)) {
                $conj->evaluate();
                $countFull++;
                continue;
            }

            $conj->deltaMaintain($sigs, $cacheTable);
            $this->deltaMaintainedConjuncts[] = $conj;
            $countDelta++;

            if ($shadow) {
                $deltaRows = array_map(
                    fn (array $row): string => "{$row['src']}|{$row['tgt']}",
                    $conj->getViolationsFromDbCache($cacheTable)
                );
                sort($deltaRows);

                // Full evaluation stays authoritative: it refreshes the
                // in-memory item and is persisted at commit as before.
                $conj->resetDeltaMaintained();
                array_pop($this->deltaMaintainedConjuncts);
                $conj->evaluate();

                $fullRows = array_map(
                    fn (array $row): string => "{$row['src']}|{$row['tgt']}",
                    $conj->getViolations()
                );
                sort($fullRows);

                if ($deltaRows !== $fullRows) {
                    $this->logger->error(
                        "DELTA SHADOW MISMATCH in conjunct '{$conj->getId()}': "
                        . "delta " . count($deltaRows) . " rows, full " . count($fullRows) . " rows. "
                        . "delta-only: " . implode(', ', array_slice(array_diff($deltaRows, $fullRows), 0, 3)) . "; "
                        . "full-only: " . implode(', ', array_slice(array_diff($fullRows, $deltaRows), 0, 3))
                    );
                } else {
                    // Notice level: in a shadow run these lines are the evidence
                    // of the divergence-free period, so they must reach the log.
                    $this->logger->notice("Delta shadow check for conjunct '{$conj->getId()}': identical (" . count($fullRows) . " rows)");
                }
            }
        }
        $mode = $shadow ? 'shadow' : 'on';
        $this->logger->debug("Delta conjunct maintenance ('{$mode}'): {$countDelta} delta-maintained, {$countFull} evaluated in full, {$countSkipped} skipped as clean");
    }

    /**
     * Commit transaction
     */
    protected function commit(): void
    {
        // Cache conjuncts — but not in bulk-load mode: the affected conjuncts were not
        // evaluated, so persisting their (unevaluated) cache would record a stale "holds".
        // The deferred validation pass re-evaluates every conjunct and refreshes the cache.
        if (!$this->conjunctsDeferred) {
            foreach ($this->getAffectedConjuncts() as $conj) {
                $conj->persistCacheItem();
            }
        }

        // Commit transaction for each registered storage
        foreach ($this->storages as $storage) {
            $storage->commitTransaction($this);
        }

        $this->isCommitted = true;

        $this->app->eventDispatcher()->dispatch(new TransactionEvent($this), TransactionEvent::COMMITTED);
    }

    /**
     * Rollback transaction
     */
    protected function rollback(): void
    {
        // Rollback transaction for each registered storage
        foreach ($this->storages as $storage) {
            $storage->rollbackTransaction($this);
        }

        // Clear atom cache for affected concepts
        foreach ($this->affectedConcepts as $cpt) {
            $cpt->clearAtomCache();
        }

        $this->isCommitted = false;

        $this->app->eventDispatcher()->dispatch(new TransactionEvent($this), TransactionEvent::ROLLEDBACK);
    }
    
    /**
     * Add storage implementation to this transaction
     */
    private function addAffectedStorage(StorageInterface $storage): void
    {
        if (!in_array($storage, $this->storages)) {
            $this->logger->debug("Add storage: " . $storage->getLabel());
            $this->storages[] = $storage;
        }
    }

    /**********************************************************************************************
     * KEEPING TRACK OF AFFECTED CONCEPTS, RELATIONS, CONJUNCTS and RULES
     *********************************************************************************************/
    
    /**
     * Undocumented function
     *
     * @return \Ampersand\Core\Concept[]
     */
    public function getAffectedConcepts(): array
    {
        return $this->affectedConcepts;
    }
    
    /**
     * Undocumented function
     *
     * @return \Ampersand\Core\Relation[]
     */
    public function getAffectedRelations(): array
    {
        return $this->affectedRelations;
    }
    
    /**
     * Register that a mutation (link add/delete, atom add/delete, set-level delete) happened
     *
     * Called on every mutation, also when the concept/relation is already marked as affected
     * and also for mutations that deliberately bypass affected-tracking (trackAffected=false).
     * Invalidates the clean-since-evaluation status of all conjuncts evaluated so far.
     */
    public function registerMutation(): void
    {
        $this->mutationCount++;
    }

    /**
     * Record that a conjunct was evaluated at the current mutation counter value
     *
     * Called by Conjunct::evaluate() whenever a transaction is open
     */
    public function recordConjunctEvaluation(Conjunct $conjunct): void
    {
        $this->conjunctEvalStamps[$conjunct->getId()] = $this->mutationCount;
    }

    /**
     * Return whether a conjunct was evaluated in this transaction with no mutation registered afterwards
     */
    protected function isCleanSinceEvaluation(Conjunct $conjunct): bool
    {
        return isset($this->conjunctEvalStamps[$conjunct->getId()])
            && $this->conjunctEvalStamps[$conjunct->getId()] === $this->mutationCount;
    }

    /**
     * Mark a concept as affected within the open transaction
     */
    public function addAffectedConcept(Concept $concept): void
    {
        $this->registerMutation();

        if (!in_array($concept, $this->affectedConcepts)) {
            $this->logger->debug("Mark concept '{$concept}' as affected concept");
            
            foreach ($concept->getPlugs() as $plug) {
                $this->addAffectedStorage($plug); // Register storage in this transaction
                $plug->startTransaction($this); // Start transaction for this storage
            }

            $this->affectedConcepts[] = $concept;
        }
    }
    
    /**
     * Mark a relation as affected within the open transaction
     */
    public function addAffectedRelations(Relation $relation): void
    {
        $this->registerMutation();

        if (!in_array($relation, $this->affectedRelations)) {
            $this->logger->debug("Mark relation '{$relation}' as affected relation");

            foreach ($relation->getPlugs() as $plug) {
                $this->addAffectedStorage($plug); // Register storage in this transaction
                $plug->startTransaction($this); // Start transaction for this storage
            }

            $this->affectedRelations[] = $relation;
        }
    }

    /**
     * Return list of affected conjuncts in this transaction
     *
     * @return \Ampersand\Rule\Conjunct[]
     */
    public function getAffectedConjuncts(): array
    {
        $affectedConjuncts = [];
        
        // Get conjuncts for affected concepts and relations
        foreach ($this->affectedConcepts as $concept) {
            $affectedConjuncts = array_merge($affectedConjuncts, $concept->getRelatedConjuncts());
        }
        foreach ($this->affectedRelations as $relation) {
            $affectedConjuncts = array_merge($affectedConjuncts, $relation->getRelatedConjuncts());
        }
        
        // Remove duplicates and return conjuncts
        return array_unique($affectedConjuncts);
    }

    /**
     * Get list of rules that are affected in this transaction
     *
     * @return \Ampersand\Rule\Rule[]
     */
    public function getAffectedRules(): array
    {
        $affectedRuleNames = [];
        foreach ($this->getAffectedConjuncts() as $conjunct) {
            $affectedRuleNames = array_merge($affectedRuleNames, $conjunct->getRuleNames());
        }
        $affectedRuleNames = array_unique($affectedRuleNames);

        return array_map(function (string $ruleName): Rule {
            return $this->app->getModel()->getRule($ruleName);
        }, $affectedRuleNames);
    }

    /**
     * Returns if invariant rules hold and notifies user of violations (if any)
     *
     * Note! Only checks affected invariant rules
     */
    public function checkInvariantRules(): bool
    {
        $this->logger->info("Checking invariant rules");

        // A refused write leaves the database in a state that nobody asked for, so the other rules are
        // not judged on it: the refusal is the one thing the user can change (OK-46).
        if (!empty($this->refusedWrites)) {
            foreach ($this->refusedWrites as $violation) {
                $this->app->userLog()->invariant($violation);
            }
            return false;
        }
        
        $affectedInvRules = array_filter($this->getAffectedRules(), function (Rule $rule) {
            return $rule->isInvariantRule();
        });

        $rulesHold = true;
        foreach (RuleEngine::getViolations($affectedInvRules) as $violation) {
            $rulesHold = false; // set to false if there is one or more violation
            $this->app->userLog()->invariant($violation); // notify user of broken invariant rules
        }

        return $rulesHold;
    }
    
    /**
     * Report a write that the database refused, as a violation of the identity rule it breaks (prototype#631)
     */
    public function refuseWrite(Violation $violation): void
    {
        $this->refusedWrites[] = $violation;
    }

    public function invariantRulesHold(): ?bool
    {
        return $this->invariantRulesHold;
    }
    
    public function isCommitted(): bool
    {
        return $this->isCommitted === true;
    }
    
    public function isRolledBack(): bool
    {
        return $this->isCommitted === false;
    }
    
    public function isOpen(): bool
    {
        return $this->isCommitted === null;
    }
    
    public function isClosed(): bool
    {
        return $this->isCommitted !== null;
    }
}
