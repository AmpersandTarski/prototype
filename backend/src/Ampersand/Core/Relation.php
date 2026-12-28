<?php

/*
 * This file is part of the Ampersand backend framework.
 *
 */

namespace Ampersand\Core;

use Ampersand\Plugs\MysqlDB\MysqlDBTableCol;
use Ampersand\Plugs\MysqlDB\MysqlDBRelationTable;
use Ampersand\Core\Concept;
use Ampersand\Plugs\RelationPlugInterface;
use Ampersand\Plugs\MysqlDB\MysqlDB;
use Psr\Log\LoggerInterface;
use Ampersand\AmpersandApp;
use Ampersand\Event\LinkEvent;
use Ampersand\Plugs\MysqlDB\TableType;
use Ampersand\Core\SrcOrTgt;
use Ampersand\Exception\AmpersandException;
use Ampersand\Exception\BadRequestException;
use Ampersand\Exception\NotDefined\NotDefinedException;

/**
 *
 * @author Michiel Stornebrink (https://github.com/Michiel-s)
 *
 */
class Relation
{
    
    /**
     * Logger
     */
    private LoggerInterface $logger;

    /**
     * Reference to Ampersand app for which this relation is defined
     */
    protected AmpersandApp $app;
    
    /**
     * Dependency injection of plug implementation
     *
     * There must at least be one plug for every relation
     *
     * @var \Ampersand\Plugs\RelationPlugInterface[]
     */
    protected array $plugs = [];
    
    /**
     * Primairy implementation of RelationPlug
     *
     * This is e.g. where link existance check is done
     */
    protected RelationPlugInterface $primaryPlug;
    
    /**
     * Relation signature with format: 'r[A*B]'
     */
    public string $signature;
    
    /**
     * Relation name
     */
    public string $name;
    
    /**
     * Src concept of relation
     */
    public Concept $srcConcept;
    
    /**
     * Tgt concept of relation
     */
    public Concept $tgtConcept;
    
    public bool $isUni;
    public bool $isTot;
    public bool $isInj;
    public bool $isSur;
    public bool $isProp;
    
    /**
     * List of conjuncts that are affected by adding or removing a link in this relation
     *
     * @var \Ampersand\Rule\Conjunct[]
     */
    protected array $relatedConjuncts = [];

    /**
     * List of default SRC atom values that is populated for this relation when a new TGT atom is created
     * The value can start with '{php}' to indicate that it is a php function that needs to be evaluated
     * @var string[]
     */
    protected array $defaultSrc = [];

    /**
     * List of default TGT atom values that is populated for this relation when a new SRC atom is created
     * The value can start with '{php}' to indicate that it is a php function that needs to be evaluated
     * @var string[]
     */
    protected array $defaultTgt = [];
    
    /**
     * Contains information about mysql table and columns in which this relation is administrated
     */
    private MysqlDBRelationTable $mysqlTable;

    /**
     * Every table that stores a part of this relation (compiler field `mysqlTables`,
     * Ampersand issue #1716). One table for every relation, except one declared on a
     * MULTITABLE union concept: that one has a column in the table of each member, and
     * a pair is written in the table that holds the atom.
     *
     * @var \Ampersand\Plugs\MysqlDB\MysqlDBRelationTable[]
     */
    private array $mysqlTables = [];

    /**
     * Name of the table that holds this relation's touched pairs during a
     * transaction, for delta-scoped re-evaluation (issue Ampersand#1684).
     * Null when the compiler did not emit one.
     */
    protected ?string $deltaTable = null;

    /**
     * True when the compiler generated this relation as a database view on its defining
     * term (`ENFORCE r := term` with `--derived-views`, issue Ampersand#1744). A view is read
     * like a table and cannot be written: nothing maintains it, and the database refuses a
     * write. The compiler says so in the field `storage` of relations.json; a compiler
     * without that field generated a table.
     */
    protected bool $isView = false;

    /**
     * True when the relation is the left-hand side of an ENFORCE statement: its population
     * is computed, by the ExecEngine or, for a view, by the database (Ampersand issue #1695).
     * A compiler before v6.2.0 does not say so; the field is then false.
     */
    public bool $maintainedByEnforce = false;

    /**
     * Constructor
     */
    public function __construct(array $relationDef, LoggerInterface $logger, AmpersandApp $app)
    {
        $this->logger = $logger;
        $this->app = $app;

        $this->deltaTable = $relationDef['deltaTable'] ?? null;
        $this->isView = ($relationDef['storage'] ?? 'table') === 'view';
        $this->maintainedByEnforce = $relationDef['maintainedByEnforce'] ?? false;

        $this->name = $relationDef['name'];
        $this->srcConcept = $app->getModel()->getConcept($relationDef['srcConceptName']);
        $this->tgtConcept = $app->getModel()->getConcept($relationDef['tgtConceptName']);
        
        $this->signature = $relationDef['signature'];
        
        $this->isUni = $relationDef['uni'];
        $this->isTot = $relationDef['tot'];
        $this->isInj = $relationDef['inj'];
        $this->isSur = $relationDef['sur'];
        $this->isProp = $relationDef['prop'];

        $this->defaultSrc = $relationDef['defaultSrc'];
        $this->defaultTgt = $relationDef['defaultTgt'];
        
        foreach ((array)$relationDef['affectedConjuncts'] as $conjId) {
            $conj = $app->getModel()->getConjunct($conjId);
            $this->relatedConjuncts[] = $conj;
        }

        // Specify mysql table information
        $this->mysqlTable = new MysqlDBRelationTable(
            $relationDef['mysqlTable']['name'],
            TableType::fromCompiler($relationDef['mysqlTable']['tableOf'], $this->name)
        );
        
        $srcCol = $relationDef['mysqlTable']['srcCol'];
        $tgtCol = $relationDef['mysqlTable']['tgtCol'];
        
        $this->mysqlTable->addSrcCol(new MysqlDBTableCol($srcCol['name'], $srcCol['null'], $srcCol['unique']));
        $this->mysqlTable->addTgtCol(new MysqlDBTableCol($tgtCol['name'], $tgtCol['null'], $tgtCol['unique']));

        // A compiler from v5.10.0 on lists every table that stores a part of this
        // relation (issue #1716); an older compiler lists only the one table.
        foreach ((array)($relationDef['mysqlTables'] ?? []) as $tableDef) {
            $table = new MysqlDBRelationTable(
                $tableDef['name'],
                TableType::fromCompiler($tableDef['tableOf'], $this->name)
            );
            $table->addSrcCol(new MysqlDBTableCol($tableDef['srcCol']['name'], $tableDef['srcCol']['null'], $tableDef['srcCol']['unique']));
            $table->addTgtCol(new MysqlDBTableCol($tableDef['tgtCol']['name'], $tableDef['tgtCol']['null'], $tableDef['tgtCol']['unique']));
            $this->mysqlTables[] = $table;
        }
        if (empty($this->mysqlTables)) {
            $this->mysqlTables[] = $this->mysqlTable;
        }
    }
    
    /**
     * Function is called when object is treated as a string
     */
    public function __toString(): string
    {
        // For a message to a reader: the concepts by their labels. It does not identify the relation.
        return "{$this->name}[{$this->srcConcept}*{$this->tgtConcept}]";
    }

    /**
     * Return signature of relation (format: relName[srcConceptName*tgtConceptName])
     *
     * This is the signature the compiler wrote, with the names of the concepts. It identifies the relation,
     * so it is the form to compare with, for instance with the constants of ProtoContext (prototype#625).
     */
    public function getSignature(): string
    {
        return $this->signature;
    }
    
    /**
     * Returns array with signal conjuncts that are affected by updating this Relation
     *
     * @return \Ampersand\Rule\Conjunct[]
     */
    public function getRelatedConjuncts(): array
    {
        return $this->relatedConjuncts;
    }
    
    public function getMysqlTable(): MysqlDBRelationTable
    {
        return $this->mysqlTable;
    }

    /**
     * Every table that stores a part of this relation (Ampersand issue #1716).
     * See $mysqlTables.
     *
     * @return \Ampersand\Plugs\MysqlDB\MysqlDBRelationTable[]
     */
    public function getMysqlTables(): array
    {
        return $this->mysqlTables;
    }

    /**
     * Delta table for this relation, or null when the compiler did not emit one
     */
    public function getDeltaTable(): ?string
    {
        return $this->deltaTable;
    }

    /**
     * True when this relation is a database view on its defining term (issue Ampersand#1744).
     * Such a relation is read like any other and cannot be written.
     */
    public function isView(): bool
    {
        return $this->isView;
    }

    /**
     * Refuse a write to a relation that is a view, with a message that names the relation
     * and the way out: a view is kept equal to its definition by the database itself, so a
     * pair is added or removed by changing the relations the definition reads.
     */
    protected function refuseWriteToView(string $what): void
    {
        if ($this->isView) {
            throw new BadRequestException("Cannot {$what} in relation '{$this}': it is a derived relation that the database computes as a view. Change the relations its definition reads instead, or compile without --derived-views (or with --materialize) to store it.");
        }
    }

    /**
     * Get registered plugs for this relation
     *
     * @return \Ampersand\Plugs\RelationPlugInterface[]
     */
    public function getPlugs(): array
    {
        if (empty($this->plugs)) {
            throw new NotDefinedException("No plug(s) provided for relation {$this->getSignature()}");
        }
        return $this->plugs;
    }

    /**
     * Add plug for this relation
     */
    public function addPlug(RelationPlugInterface $plug): void
    {
        if (!in_array($plug, $this->plugs)) {
            $this->plugs[] = $plug;
        }
        if (count($this->plugs) === 1) {
            $this->primaryPlug = $plug;
        }
    }

    /**
     * Instantiate new Link object for this relation
     */
    public function makeLink(string $srcId, string $tgtId): Link
    {
        return new Link($this, new Atom($srcId, $this->srcConcept), new Atom($tgtId, $this->tgtConcept));
    }
    
    /**
     * Check if link (tuple of src and tgt atom) exists in this relation
     */
    public function linkExists(Link $link): bool
    {
        $this->logger->debug("Checking if link {$link} exists in plug");
        
        return $this->primaryPlug->linkExists($link);
    }
    
    /**
    * Get all links for this relation
    *
    * If src and/or tgt atom is specified only links are returned with these atoms
    * @return \Ampersand\Core\Link[]
    */
    public function getAllLinks(?Atom $srcAtom = null, ?Atom $tgtAtom = null): array
    {
        return $this->primaryPlug->getAllLinks($this, $srcAtom, $tgtAtom);
    }
    
    /**
     * Add link to this relation
     */
    public function addLink(Link $link, bool $trackAffected = true): void
    {
        $this->refuseWriteToView("add link {$link}");
        $this->logger->debug("Add link {$link} to plug");
        $transaction = $this->app->getCurrentTransaction();

        if ($trackAffected) {
            // Add relation to affected relations. Needed for conjunct evaluation and transaction management
            $transaction->addAffectedRelations($this);
        } else {
            // Even a mutation that bypasses affected-tracking invalidates the
            // clean-since-evaluation status of conjuncts evaluated earlier (issue #443)
            $transaction->registerMutation();
        }
        
        // Ensure that atoms exist in their concept tables
        $link->src()->add(false, $trackAffected); // TODO: remove when we know for sure that this is guaranteed by calling functions
        $link->tgt()->add(false, $trackAffected); // TODO: remove when we know for sure that this is guaranteed by calling functions
        
        foreach ($this->getPlugs() as $plug) {
            $plug->addLink($link);
        }

        $this->app->eventDispatcher()->dispatch(new LinkEvent($link, $transaction), LinkEvent::ADDED);
        $this->logger->info("Link added to relation: {$link}");
    }
    
    /**
     * Delete link from this relation
     */
    public function deleteLink(Link $link): void
    {
        $this->refuseWriteToView("delete link {$link}");
        $this->logger->debug("Delete link {$link} from plug");
        $transaction = $this->app->getCurrentTransaction();
        $transaction->addAffectedRelations($this); // Add relation to affected relations. Needed for conjunct evaluation and transaction management
        
        foreach ($this->getPlugs() as $plug) {
            $plug->deleteLink($link);
        }

        $this->app->eventDispatcher()->dispatch(new LinkEvent($link, $transaction), LinkEvent::DELETED);
        $this->logger->info("Link deleted: {$link}");
    }
    
    /**
     * Delete all links where specified atom is used
     *
     * SrcOrTgt specifies to delete all links with atom as src or tgt
     */
    public function deleteAllLinks(Atom $atom, SrcOrTgt $srcOrTgt): void
    {
        // A view holds no links of its own: the links of the atom disappear from it as soon
        // as they disappear from the relations the definition reads, which the deletion of
        // the atom takes care of (issue Ampersand#1744). Nothing to do here.
        if ($this->isView) {
            $this->logger->debug("Relation '{$this}' is a view; its links with '{$atom}' follow its definition");
            return;
        }
        $this->logger->debug("Deleting all links in relation '{$this}' with {$srcOrTgt->value} '{$atom}'");

        // Add relation to affected relations. Needed for conjunct evaluation and transaction management
        $this->app->getCurrentTransaction()->addAffectedRelations($this);

        foreach ($this->getPlugs() as $plug) {
            $plug->deleteAllLinks($this, $atom, $srcOrTgt);
        }
        $this->logger->info("Deleted all links in relation '{$this}' where atom '{$atom}' is used as '{$srcOrTgt->value}'");
    }

    /**
     * Add the pairs that the queries yield, with set-based statements (Ampersand issue #1762)
     *
     * This is what InsPair does for every violation of a rule that an ENFORCE statement
     * generates, done at once: the atoms that do not exist yet are added first, as addLink()
     * does, and then every table of the relation gets its pairs in one statement.
     *
     * @param string[] $pairsQueries queries with the columns "src" and "tgt", whose union is the set of pairs
     * @return int|null the number of pairs, or null when a plug of this relation cannot do this,
     *                  so that the caller adds the pairs one by one
     */
    public function addLinksFromQueries(array $pairsQueries): ?int
    {
        return $this->changeLinksFromQueries($pairsQueries, true);
    }

    /**
     * Remove the pairs that the queries yield, with set-based statements (Ampersand issue #1762)
     *
     * @param string[] $pairsQueries queries with the columns "src" and "tgt", whose union is the set of pairs
     * @return int|null the number of pairs, or null when a plug of this relation cannot do this
     */
    public function deleteLinksFromQueries(array $pairsQueries): ?int
    {
        return $this->changeLinksFromQueries($pairsQueries, false);
    }

    protected function changeLinksFromQueries(array $pairsQueries, bool $add): ?int
    {
        $plugs = $this->getPlugs();
        if (count($plugs) !== 1 || !($plugs[0] instanceof MysqlDB) || empty($pairsQueries)) {
            return null;
        }
        $db = $plugs[0];
        $this->refuseWriteToView(($add ? "add" : "delete") . " links");

        $pairTable = $db->materializePairs($pairsQueries);
        try {
            $count = $db->countPairs($pairTable);
            if ($count === 0) {
                return 0; // nothing changes, so the relation is not affected
            }

            // Add relation to affected relations. Needed for conjunct evaluation and transaction management
            $this->app->getCurrentTransaction()->addAffectedRelations($this);

            if ($add) {
                // Ensure that atoms exist in their concept tables, as addLink() does. Usually all of them
                // exist, because the pairs come from a term over the population; a singleton in the term
                // can bring a new one.
                foreach (['src' => $this->srcConcept, 'tgt' => $this->tgtConcept] as $col => $concept) {
                    foreach ($db->missingAtomIds($pairTable, $col, $concept) as $atomId) {
                        (new Atom((string) $atomId, $concept))->add(false);
                    }
                }
                $db->addLinksFromTable($this, $pairTable);
            } else {
                $db->deleteLinksFromTable($this, $pairTable);
            }
            $this->logger->info(($add ? "Added" : "Deleted") . " {$count} links " . ($add ? "to" : "from") . " relation {$this} in one statement per table");
            return $count;
        } finally {
            $db->dropPairs($pairTable);
        }
    }

    /**
     * Empty relation (i.e. delete all links)
     */
    public function empty(): void
    {
        $this->refuseWriteToView("delete all links");
        $this->logger->debug("Deleting all links in relation {$this}");

        // Add relation to affected relations. Needed for conjunct evaluation and transaction management
        $this->app->getCurrentTransaction()->addAffectedRelations($this);

        foreach ($this->getPlugs() as $plug) {
            $plug->emptyRelation($this);
        }
        $this->logger->info("Deleted all links in relation: {$this}");
    }

    public function hasDefaultSrcValues(): bool
    {
        return !empty($this->defaultSrc);
    }

    public function hasDefaultTgtValues(): bool
    {
        return !empty($this->defaultTgt);
    }

    public function getDefaultSrcValues(): array
    {
        return array_map([self::class, 'resolveDefaultValue'], $this->defaultSrc);
    }

    public function getDefaultTgtValues(): array
    {
        return array_map([self::class, 'resolveDefaultValue'], $this->defaultTgt);
    }

    protected static function resolveDefaultValue(string $value): string
    {
        if (substr($value, 0, 5) === '{php}') {
            $code = 'return('.substr($value, 5).');';
            $result = eval($code);
            if (!is_scalar($result)) {
                throw new AmpersandException("Evaluation of '{$value}' does not resolve to a scalar");
            }
            return (string) $result;
        }
        return $value;
    }
}
