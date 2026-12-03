<?php

/*
 * This file is part of the Ampersand backend framework.
 *
 */

namespace Ampersand\Rule;

use Ampersand\Role;
use Ampersand\Log\Logger;
use Ampersand\Rule\Violation;
use Ampersand\Core\Atom;
use Psr\Log\LoggerInterface;
use Psr\Log\LoggerTrait;
use Closure;
use Ampersand\AmpersandApp;
use Ampersand\Exception\InvalidConfigurationException;
use Ampersand\Exception\InvalidExecEngineCallException;
use Ampersand\Transaction;
use Throwable;

class ExecEngine extends RuleEngine
{
    use LoggerTrait;

    /**
     * List of closures (functions) that can used by the ExecEngine
     *
     * @var \Closure[]
     */
    protected static array $closures = [];

    /**
     * Logger
     */
    protected LoggerInterface $logger;

    /**
     * Identifier (role id) of this exec engine
     */
    protected string $id;

    /**
     * Rules this ExecEngine maintains
     *
     * @var \Ampersand\Rule\Rule[]
     */
    protected array $maintainsRules;

    /**
     * Reference to the Transaction for which this ExecEngine is instantiated
     */
    protected Transaction $transaction;

    /**
     * Reference to Ampersand app for which this ExecEngine is instantiated
     */
    protected AmpersandApp $ampersandApp;

    /**
     * Number of runs this exec engine is called (i.e. the checkFixRules() method)
     */
    protected int $runCount = 0;
    
    /**
     * Specifies latest atom created by a Newstruct/InsAtom function call
     *
     * Can be (re)used within the scope of one violation statement
     */
    protected ?Atom $newAtom = null;

    /**
     * Specifies is this exec engine is terminated (i.e. it won't check-fix rules anymore)
     */
    protected bool $isTerminated = false;

    /**
     * Constructor
     */
    public function __construct(Role $role, Transaction $transaction, AmpersandApp $app, LoggerInterface $logger)
    {
        $this->logger = $logger;
        $this->id = $role->getLabel();
        $this->maintainsRules = $role->maintains();
        $this->transaction = $transaction;
        $this->ampersandApp = $app;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getApp(): AmpersandApp
    {
        return $this->ampersandApp;
    }

    public function getLogger(): LoggerInterface
    {
        return $this->logger;
    }

    /**
     * Logs with an arbitrary level.
     */
    public function log($level, $message, array $context = [])
    {
        $this->logger->log($level, $message, $context);
    }

    public function userLog(): LoggerInterface
    {
        return $this->ampersandApp->userLog();
    }

    /**
     * Get created atom by other ExecEngine function
     *
     * Only is available within the same violation: $newAtom is set to null at the start of each fixViolation run
     */
    public function getCreatedAtom(): Atom
    {
        if (is_null($this->newAtom)) {
            throw new InvalidExecEngineCallException("No newly created atom (_NEW) available. To fix: first execute function InsAtom.");
        }
        return $this->newAtom;
    }

    /**
     * Set created atom so it can be (re)used within the scope of one violation statement
     */
    public function setCreatedAtom(Atom $atom): Atom
    {
        return $this->newAtom = $atom;
    }

    public function getRunCount(): int
    {
        return $this->runCount;
    }
    
    /**
     * Perform single run for this exec engine
     *
     * @param \Ampersand\Rule\Rule[] $affectedRules
     * @return \Ampersand\Rule\Rule[] $rulesFixed
     */
    public function checkFixRules(array $affectedRules): array
    {
        // Quit immediately when ExecEngine is terminated
        if ($this->isTerminated) {
            $this->debug("Skipping run for '{$this->id}', because it is terminated");
            return [];
        }

        $this->runCount++;

        // Filter rules that are maintained by this exec engine
        $rulesToCheck = array_filter($this->maintainsRules, function (Rule $rule) use ($affectedRules) {
            return in_array($rule, $affectedRules);
        });

        $setBased = $this->ampersandApp->getSettings()->get('execengine.setBasedEnforce') ?? true;

        $rulesFixed = [];
        foreach ($rulesToCheck as $rule) {
            // A rule of an ENFORCE statement is repaired at once (Ampersand issue #1762)
            if ($setBased && !is_null($fixed = $this->fixEnforceRuleSetBased($rule))) {
                if ($fixed > 0) {
                    $rulesFixed[] = $rule;
                    $this->notice("ExecEngine fixed {$fixed} violations for rule '{$rule}' in one statement per table");
                }
                continue;
            }

            if ($this->fixRulePairByPair($rule)) {
                $rulesFixed[] = $rule;
            }
            if ($this->isTerminated) {
                break; // a violation terminated the exec engine
            }
        }

        return $rulesFixed;
    }

    /**
     * Repair the violations of a rule one by one, with the function that the rule's violation text names
     *
     * @return bool true when the rule had violations and every one of them was repaired; false when it had none,
     *              or when a repair terminated the exec engine
     */
    protected function fixRulePairByPair(Rule $rule): bool
    {
        $violations = $rule->checkRule(true); // param true to force (re)evaluation of conjuncts
        if (empty($violations)) {
            return false;
        }

        $total = count($violations);
        $this->info("ExecEngine fixing {$total} violations for rule '{$rule}'");
        foreach ($violations as $key => $violation) {
            $num = $key + 1;
            $this->info("Fixing violation {$num}/{$total}: ({$violation})");
            $this->fixViolation($violation);

            if ($this->isTerminated) {
                $this->debug("Aborting run for '{$this->id}', because it is terminated");
                return false;
            }
        }
        $this->notice("ExecEngine fixed {$total} violations for rule '{$rule}'");
        return true;
    }
    
    /**
     * Repair all violations of a rule that an ENFORCE statement generated, with set-based statements
     *
     * The violations of the rule `t |- r` are the pairs that r lacks, and those of `r |- t` are the pairs
     * that r has too many. Instead of one InsPair or DelPair per violation, the violation queries of the
     * rule's conjuncts feed one statement per table of r, so that the work is that of the queries and not
     * of the number of pairs (Ampersand issue #1762). No violation text is parsed, so a ';' in an atom
     * does no harm.
     *
     * @return int|null the number of violations repaired, or null when the rule is not an ENFORCE rule
     *                  or its relation cannot be changed this way; the caller then repairs pair by pair
     */
    protected function fixEnforceRuleSetBased(Rule $rule): ?int
    {
        $relation = $rule->getEnforcedRelation();
        if (is_null($relation)) {
            return null;
        }
        $queries = array_map(fn (Conjunct $conjunct) => $conjunct->getQuery(), $rule->getConjuncts());
        return $rule->enforceInserts()
            ? $relation->addLinksFromQueries($queries)
            : $relation->deleteLinksFromQueries($queries);
    }

    /**
     * Fix violation
     */
    protected function fixViolation(Violation $violation): void
    {
        // Reset reference to newly created atom (e.g. by NewStruct/InsAtom function)
        // See function getCreatedAtom() above
        $this->newAtom = null;

        // Determine actions/functions to be taken
        $actions = explode('{EX}', $violation->getExecEngineViolationMessage());
        
        // Execute actions/functions to fix this violation
        foreach ($actions as $action) {
            if (empty($action)) {
                continue; // skips to the next iteration if $action is empty. This is the case when violation text starts with delimiter {EX}
            }
            
            // Determine delimiter
            if (substr($action, 0, 2) === '_;') {
                $delimiter = '_;';
                $action = substr($action, 2);
            } else {
                $delimiter = ';';
            }
            
            // Split off variables
            $params = explode($delimiter, $action);
            //$params = array_map('trim', $params); // trim all params // commented out, because atoms can have spaces in them
            
            // Evaluate php statement if provided as param
            $params = array_map(function ($param) {
                // If php function is provided, evaluate this.
                // Limited security issue, because '{php}' can only be specified in &-script. '{php}' in user input is filtered out when getting violation message
                // Only 1 php statement can be executed, due to semicolon issue: PHP statements must be properly terminated using a semicolon, but the semicolon is already used to seperate the parameters
                // e.g. {php}date(DATE_ISO8601) returns the current datetime in ISO 8601 date format
                if (substr($param, 0, 5) === '{php}') {
                    $code = 'return('.substr($param, 5).');';
                    $param = eval($code);
                }
                return $param;
            }, $params);
            
            $functionName = trim(array_shift($params)); // first parameter is function name
            $closure = self::getFunction($functionName);
            $fnStr = "";  // pre-declared; assigned before use inside try, but catch references it
            try {
                $fnStr = "{$functionName}(" . implode(',', $params) . ")";
                $this->info($fnStr);
                $closure->call($this, ...$params);
            } catch (Throwable $e) { // We also catch php Errors here because 
                throw new InvalidExecEngineCallException("Invalid exec engine function call as defined in {$violation->getRule()->getOrigin()}. Function call '{$fnStr}'. {$e->getMessage()}", previous: $e);
            }
        }
    }

    /**
     * Terminate this exec engine
     *
     * It won't check-fix rules anymore (within the transaction the exec engine is instantiated)
     */
    public function terminate(): void
    {
        $this->isTerminated = true;
    }

    /**
     * Trigger a run for a specific service
     *
     * This method allows an ExecEngine function to trigger a service run
     */
    public function triggerService(string $serviceId): void
    {
        $this->transaction->requestServiceRun($serviceId);
    }

    /**********************************************************************************************
     * STATIC METHODS
     *********************************************************************************************/

    /**
     * Get registered ExecEngine function
     */
    public static function getFunction(string $functionName): Closure
    {
        if (array_key_exists($functionName, self::$closures)) {
            return self::$closures[$functionName];
        } else {
            throw new InvalidExecEngineCallException("Function '{$functionName}' does not exist. Register ExecEngine function");
        }
    }

    /**
     * Register functions that can be used by the ExecEngine to fix violations
     */
    public static function registerFunction(string $name, Closure $closure): void
    {
        if (empty($name)) {
            throw new InvalidConfigurationException("ExecEngine function must be given a name. Empty string/0/null provided");
        }
        if (array_key_exists($name, self::$closures)) {
            throw new InvalidConfigurationException("ExecEngine function '{$name}' already exists");
        }
        self::$closures[$name] = $closure;
        Logger::getLogger('EXECENGINE')->debug("ExecEngine function '{$name}' registered");
    }
}
