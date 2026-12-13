<?php

/*
 * This file is part of the Ampersand backend framework.
 *
 */

namespace Ampersand;

use Exception;
use Ampersand\Core\Atom;
use Ampersand\Interfacing\InterfaceExprObject;
use Ampersand\Exception\NotDefined\NotDefinedException;
use Psr\Log\LoggerInterface;
use Ampersand\Core\Link;
use Ampersand\Interfacing\Options;
use Ampersand\Interfacing\ResourceList;
use Ampersand\AmpersandApp;
use Ampersand\Exception\AtomNotFoundException;
use Ampersand\Exception\BadRequestException;
use Ampersand\Exception\InvalidConfigurationException;
use Ampersand\Exception\MetaModelException;
use Ampersand\Exception\NotDefined\RelationNotDefined;
use Ampersand\Exception\SessionExpiredException;
use Ampersand\Log\Logger;
use Ampersand\Misc\Door;
use Ampersand\Misc\DoorKeySet;
use Ampersand\Misc\ProtoContext;
use Ampersand\Misc\Settings;
use Ampersand\Plugs\MysqlDB\Exception\MysqlDeadlockException;

/**
 * Class of session objects
 * @author Michiel Stornebrink (https://github.com/Michiel-s)
 *
 */
class Session
{
    
    /**
     * Logger
     */
    private LoggerInterface $logger;

    /**
     * Reference to Ampersand app for which this session is defined
     */
    protected AmpersandApp $ampersandApp;

    /**
     * Reference to Ampersand app settings object
     */
    protected Settings $settings;
    
    /**
     * Session identifier
     */
    protected string $id;
    
    /**
     * Reference to corresponding session object (Atom) in &-domain
     */
    protected Atom $sessionAtom;
    
    /**
     * Constructor
     */
    public function __construct(LoggerInterface $logger, AmpersandApp $app)
    {
        $this->logger = $logger;
        $this->ampersandApp = $app;
        $this->settings = $app->getSettings(); // shortcut to settings object
       
        $this->setId();
    }

    /**
     * Get session identifier
     */
    public function getId(): string
    {
        return $this->id;
    }

    private function setId(): void
    {
        $this->id = session_id();
        $this->logger->debug("Session id set to: {$this->id}");
    }
    
    public function initSessionAtom(): void
    {
        // With the door on, the request decides the roles (OK-32). They are determined before
        // anything is written, so that a refused token leaves no session behind.
        $doorRoles = Door::isEnabled($this->settings) ? $this->rolesAtTheDoor() : null;
        $doorVisitor = $doorRoles !== null ? $this->visitorAtTheDoor() : null;

        $this->sessionAtom = $this->ampersandApp->getModel()->getSessionConcept()->makeAtom($this->id);
        $now = time();

        // Create a new Ampersand session atom if not yet in SESSION table (i.e. new php session)
        if (!$this->sessionAtom->exists()) {
            // Garbage collect expired sessions. Doing this only when a new session starts bounds
            // the overhead to one scan per new visitor, while keeping I[SESSION] limited to
            // sessions that were active within session.expirationTime.
            self::deleteExpiredSessions($this->ampersandApp);

            $this->sessionAtom->add();

            // If login functionality is not enabled, add all defined roles as allowed roles
            if (!$this->settings->get('session.loginEnabled') && $doorRoles === null) {
                foreach ($this->ampersandApp->getModel()->getRoleConcept()->getAllAtomObjects() as $roleAtom) {
                    // "Any" is a wildcard role (it stands for 'every authenticated role'), not a
                    // role a session can hold or activate. Skip it so it never becomes an allowed/
                    // active role. Access to its (role-less) interfaces is granted separately, based
                    // on the session holding an authenticated role (see AmpersandApp::setAccessibleInterfaces).
                    if ($roleAtom->getId() === ProtoContext::ROLE_ANY) {
                        continue;
                    }
                    $this->sessionAtom->link($roleAtom, ProtoContext::REL_SESSION_ALLOWED_ROLES)->add();
                    // Activate all allowed roles by default
                    $this->toggleActiveRole($roleAtom, true);
                }
            }
        // When session atom already exists check if session is expired
        } else {
            $experationTimeStamp = $now - $this->settings->get('session.expirationTime');
            
            $links = $this->sessionAtom->getLinks(ProtoContext::REL_SESSION_LAST_ACCESS);
            foreach ($links as $link) {
                if (strtotime($link->tgt()->getId()) < $experationTimeStamp) {
                    $this->logger->debug("Session expired");
                    // $this->deleteSessionAtom();
                    throw new SessionExpiredException("Your session has expired");
                }
            }
        }
        
        /**
         * We use the database to lookup last access timestamp of a session. This is because in a containerized application
         * landscape, the user isn't redirected to the same container for every request. Php session records are stored locally,
         * so we cannot use these (anymore).
         * Further more, a container restart would "logout" every user by removing the session records, which is unwanted behaviour.
         *
         * NOTE! Comment below is not applicable anymore because we've changed the 'session.use_strict_mode' to 0.
         * That means, if a user provides a php session id which is uninitialized for this php server, it is assigned that session id anyway.
         *
         * OLD COMMENT:
         * Update session variable. This is needed because windows platform doesn't seem to update the read time of the session file
         * which will cause a php session timeout after the default timeout of (24min), regardless of user activity. By updating the
         * session file (updating 'lastAccess' variable) we ensure the the session file timestamps are updated on every request.
         */
        // $_SESSION['lastAccess'] = $now;
        
        // Update lastAccess time also in plug/database to allow to use this aspect in Ampersand models
        // We set 'trackAffected' to false for this relation, because it will significantly reduce the rule evaluation overhead
        // for every session interaction. We can safely do this, because no new Session atom is implicitly created here nor does
        // the DateTime atom is reused elsewhere
        $this->sessionAtom->link(date(DATE_ATOM, $now), ProtoContext::REL_SESSION_LAST_ACCESS, false)->add(trackAffected: false);

        if ($doorRoles !== null) {
            $this->holdOnlyRoles($doorRoles);
            $this->holdActor($doorVisitor, $doorRoles);
        }
    }

    /**
     * The visitor that this request presents at the door: its subject and its claims (OK-41).
     *
     * @return array{subject: string, claims: array<string, string[]>}|null
     */
    private function visitorAtTheDoor(): ?array
    {
        $issuer = $this->settings->get(Door::SETTING_TOKEN_ISSUER);
        $keySet = is_string($issuer) && trim($issuer) !== '' ? DoorKeySet::forIssuer($issuer, $this->logger) : null;

        return Door::visitorFromRequest($this->settings, $_SERVER, $keySet, $this->logger);
    }

    /**
     * Link this session to the actor of its visitor, for a script that uses the concept ACTOR (OK-41).
     *
     * The compiler adds `sessionActor[SESSION*ACTOR]` and the relations that say who is a user and
     * which roles a user may take to a script that names ACTOR or VIOLATION (Ampersand#1802). A
     * script without them has no actors, and this function does nothing.
     *
     * The atom of the actor is derived from the subject of the visitor, so every visit of the same
     * visitor gives the same atom. A visitor who presents no subject, or no role that the script
     * declares, has no actor in this session: the session is anonymous. The roles of the actor are
     * set on every request, because a rule of the script moves the work of a user who lost a role
     * back to a work basket. The claims of the visitor are imported when the session gets its actor.
     *
     * @param array{subject: string, claims: array<string, string[]>}|null $visitor
     * @param string[] $roleNames the roles that the request presents
     */
    private function holdActor(?array $visitor, array $roleNames): void
    {
        $model = $this->ampersandApp->getModel();
        try {
            $actorConcept = $model->getConcept(ProtoContext::CPT_ACTOR);
            $sessionActor = $this->ampersandApp->getRelation(ProtoContext::REL_SESSION_ACTOR);
            $isUser = $this->ampersandApp->getRelation(ProtoContext::REL_ACTOR_IS_USER);
            $actorRoles = $this->ampersandApp->getRelation(ProtoContext::REL_ACTOR_ROLES);
        } catch (NotDefinedException $e) {
            return; // the script does not use actors
        }

        $roleNames = array_values(array_diff($roleNames, [ProtoContext::ROLE_ANONYMOUS]));
        $actorAtom = $visitor === null ? null : $actorConcept->makeAtom(Door::actorId($visitor['subject']));
        $loggedIn = $actorAtom !== null && !empty($roleNames);

        // The actor of the session
        $alreadyLinked = false;
        foreach ($this->sessionAtom->getLinks($sessionActor) as $link) {
            if ($loggedIn && $link->tgt()->getId() === $actorAtom->getId()) {
                $alreadyLinked = true;
            } else {
                $link->delete();
            }
        }
        // A script with a token sends no cookie, so each of its requests starts a session and comes
        // here. Writing a pair that is already stored would lock the row of the actor until the
        // transaction ends, and concurrent requests of one client would deadlock on it (prototype#600).
        // So only what differs is written; replaceBySystem compares the claims in the same way.
        if ($loggedIn && !$alreadyLinked) {
            $actorAtom->add(); // writes nothing for an actor that exists
            $isUserLink = $actorAtom->link($actorAtom, $isUser);
            if (!$isUserLink->exists()) {
                $isUserLink->add();
            }
            $this->sessionAtom->link($actorAtom, $sessionActor)->add();
            $this->importClaims($actorAtom, $visitor['claims']);
        }

        // The roles that the actor may take: the roles of this request
        if ($actorAtom === null || !$actorAtom->exists()) {
            return;
        }
        $wanted = array_flip($roleNames);
        foreach ($actorAtom->getLinks($actorRoles) as $link) {
            $roleName = $link->tgt()->getId();
            if (isset($wanted[$roleName])) {
                unset($wanted[$roleName]);
            } else {
                $link->delete();
            }
        }
        foreach (array_keys($wanted) as $roleName) {
            $actorAtom->link($model->getRoleConcept()->makeAtom((string) $roleName), $actorRoles)->add();
        }
    }

    /**
     * Import the claims of a visitor through the API `ActorClaims`, if the script has one (OK-41).
     *
     * The API has `I[ACTOR]` as its term. Each field whose label is the name of a claim gets the
     * values of that claim; a field of a claim that the visitor does not present is emptied.
     *
     * @param array<string, string[]> $claims
     */
    private function importClaims(Atom $actorAtom, array $claims): void
    {
        $model = $this->ampersandApp->getModel();
        if (!$model->interfaceExists(ProtoContext::IFC_ACTOR_CLAIMS)) {
            return;
        }
        $ifc = $model->getInterface(ProtoContext::IFC_ACTOR_CLAIMS);
        if ($ifc->getSrcConcept()->name !== ProtoContext::CPT_ACTOR) {
            $this->logger->warning("Door: the API ActorClaims does not start at ACTOR; no claims imported");
            return;
        }
        foreach ($ifc->getIfcObject()->getSubinterfaces() as $field) {
            if (!($field instanceof InterfaceExprObject)) {
                continue;
            }
            try {
                $field->replaceBySystem($actorAtom, $claims[$field->getIfcLabel()] ?? []);
            } catch (\Throwable $e) {
                $this->logger->warning("Door: claim '{$field->getIfcLabel()}' not imported: {$e->getMessage()}");
            }
        }
    }

    /**
     * The roles that this request presents at the door (OK-32).
     *
     * @return string[]
     */
    private function rolesAtTheDoor(): array
    {
        $issuer = $this->settings->get(Door::SETTING_TOKEN_ISSUER);
        $keySet = is_string($issuer) && trim($issuer) !== '' ? DoorKeySet::forIssuer($issuer, $this->logger) : null;
        $declaredRoles = array_keys($this->ampersandApp->getModel()->getAllRoles());

        return Door::rolesFromRequest($this->settings, $_SERVER, $declaredRoles, $keySet, $this->logger);
    }

    /**
     * Make the allowed roles of this session exactly the given roles, with one of them active.
     *
     * Every request does this, so a role that the identity service takes away is gone at the next
     * request. A session has at most one active role (`sessionActiveRoles` is UNI in the
     * PrototypeContext of the compiler); the visitor switches between his allowed roles in the role
     * menu. An active role that is still allowed therefore stays active, and otherwise the first
     * role of the request becomes active. Roles are removed active-first and added allowed-first,
     * because the invariant `sessionActiveRole |- sessionAllowedRole` holds after every step.
     * Anonymous stays allowed: the PrototypeContext of the compiler allows it to every session with
     * an ENFORCE, which would put it back after every request.
     * A role that the script declares only with MAINTAINS has no atom in the metapopulation (the
     * compiler populates PrototypeContext.Role with the roles of FOR-clauses and its own roles, while
     * roles.json lists them all; measured with compiler v5.15.0). The door adds such an atom, so that
     * a person in that group gets the role and its signals. The names are declared roles already.
     *
     * @param string[] $roleNames
     */
    private function holdOnlyRoles(array $roleNames): void
    {
        $wanted = array_flip($roleNames);
        $keepAllowed = $wanted + [ProtoContext::ROLE_ANONYMOUS => true];

        $activeStays = false;
        foreach ($this->getSessionActiveRoles() as $roleAtom) {
            if (isset($wanted[$roleAtom->getId()])) {
                $activeStays = true;
            } else {
                $this->toggleActiveRole($roleAtom, false);
            }
        }
        $allowed = [];
        foreach ($this->getSessionAllowedRoles() as $roleAtom) {
            if (isset($keepAllowed[$roleAtom->getId()])) {
                $allowed[$roleAtom->getId()] = true;
            } else {
                $this->sessionAtom->link($roleAtom, ProtoContext::REL_SESSION_ALLOWED_ROLES)->delete();
            }
        }

        foreach ($roleNames as $roleName) {
            $roleAtom = $this->ampersandApp->getModel()->getRoleConcept()->makeAtom($roleName);
            if (!$roleAtom->exists()) {
                $this->logger->notice("Door: role '{$roleName}' is declared, but had no atom in the metapopulation; added it");
                $roleAtom->add();
            }
            if (!isset($allowed[$roleName])) {
                $this->sessionAtom->link($roleAtom, ProtoContext::REL_SESSION_ALLOWED_ROLES)->add();
            }
            if (!$activeStays) {
                $this->toggleActiveRole($roleAtom, true);
                $activeStays = true;
            }
        }
    }

    /**
     * Get ampersand atom representation of this session object
     */
    public function getSessionAtom(): Atom
    {
        return $this->sessionAtom;
    }

    /**
     * Delete Ampersand representation of session
     */
    public function deleteSessionAtom(): void
    {
        $this->sessionAtom->delete();
    }

    /**
     * (De)activate a session role
     *
     * This function to (de)activate roles depends on the invariant as defined in SystemContext.adl
     * RULE sessionActiveRole |- sessionAllowedRole
     */
    public function toggleActiveRole(Atom $roleAtom, ?bool $setActive = null): Atom
    {
        // Check/prevent unexisting role atoms
        if (!$roleAtom->exists()) {
            throw new BadRequestException("Role {$roleAtom} is not defined");
        }

        $link = $this->sessionAtom->link($roleAtom, ProtoContext::REL_SESSION_ACTIVE_ROLES);
        switch ($setActive) {
            case true:
                $link->add();
                break;
            case false:
                if ($link->exists()) {
                    $link->delete();
                }
                break;
            case null:
                if ($link->exists()) {
                    $link->delete();
                } else {
                    $link->add();
                }
                break;
        }

        return $roleAtom;
    }
    
    /**
     * Get allowed roles for this session
     *
     * @return \Ampersand\Core\Atom[]
     */
    public function getSessionAllowedRoles(): array
    {
        return array_map(function (Link $link) {
            return $link->tgt();
        }, $this->sessionAtom->getLinks(ProtoContext::REL_SESSION_ALLOWED_ROLES));
    }

    /**
     * Get active roles for this session
     *
     * @return \Ampersand\Core\Atom[]
     */
    public function getSessionActiveRoles(): array
    {
        return array_map(function (Link $link) {
            return $link->tgt();
        }, $this->sessionAtom->getLinks(ProtoContext::REL_SESSION_ACTIVE_ROLES));
    }
    
    /**
     * Get session account or false
     *
     * Returns Ampersand account atom when there is a session account or false otherwise
     */
    public function getSessionAccount(): Atom|false
    {
        $this->logger->debug("Getting sessionAccount");

        if (!$this->settings->get('session.loginEnabled')) {
            $this->logger->debug("No session account, because login functionality is not enabled");
            return false;
        } else {
            try {
                $sessionAccounts = $this->sessionAtom->getLinks('sessionAccount[SESSION*Account]');
            } catch (RelationNotDefined $e) {
                throw new MetaModelException("Relation sessionAccount[SESSION*Account] is not defined. You SHOULD include the SIAM module to use the login functionality.", previous: $e);
            }
            
            // Relation sessionAccount is UNI
            if (empty($sessionAccounts)) {
                $this->logger->debug("No session account, because user is not logged in");
                return false;
            } else {
                $account = current($sessionAccounts);
                $this->logger->debug("Session account is: '{$account}'");
                return $account->tgt();
            }
        }
    }

    /**
     * Set session account and register login timestamps
     */
    public function setSessionAccount(Atom $accountAtom): Atom
    {
        try {
            if (!$accountAtom->exists()) {
                throw new AtomNotFoundException("Account '{$accountAtom}' does not exist");
            }

            $this->sessionAtom->link($accountAtom, 'sessionAccount[SESSION*Account]')->add();
            
            // Login timestamps
            $ts = date(DATE_ATOM);
            $accountAtom->link($ts, 'accMostRecentLogin[Account*DateTime]')->add();
            $accountAtom->link($ts, 'accLoginTimestamps[Account*DateTime]')->add();

            return $accountAtom;
        } catch (RelationNotDefined $e) {
            throw new MetaModelException("Required meta model for login functionality is not defined. You SHOULD include the SIAM module", previous: $e);
        }
    }
    
    /**
     * Determine is there is a loggedin user (account)
     */
    public function sessionUserLoggedIn(): bool
    {
        if (!$this->settings->get('session.loginEnabled')) {
            return false;
        } elseif ($this->getSessionAccount() !== false) {
            return true;
        } else {
            return false;
        }
    }
    
    /**
     * Get session variables (from 'SessionVars' interface)
     *
     * Returns session variables (if interface 'SessionVars' is defined in &-script) or false otherwise
     */
    public function getSessionVars(): mixed
    {
        if ($this->ampersandApp->getModel()->interfaceExists('SessionVars')) {
            try {
                $this->logger->debug("Getting interface 'SessionVars' for {$this->sessionAtom}");
                return ResourceList::makeFromInterface($this->id, 'SessionVars')->get(Options::INCLUDE_NOTHING);
            } catch (Exception $e) {
                $this->logger->error("Error while getting SessionVars interface: " . $e->getMessage());
                return false;
            }
        } else {
            return false;
        }
    }
    
    /**********************************************************************************************
     * Static functions
     *********************************************************************************************/

    /**
     * Parameters of the session cookie, for session_set_cookie_params()
     *
     * HttpOnly keeps the cookie from scripts in the page, SameSite=Lax keeps it out of requests that
     * another site starts (except following a link), and Secure keeps it off plain HTTP. Lax, because
     * Strict drops the cookie on the first request after following a link from e-mail, so a
     * logged-in user would appear logged out.
     *
     * Secure follows the setting session.cookieSecure: true, false, or 'auto'. With 'auto' the cookie
     * is Secure when PHP sees HTTPS, or when a reverse proxy that terminates TLS says so in
     * X-Forwarded-Proto. A client that forges that header only makes its own browser withhold
     * its own cookie over HTTP. See docs/reference-material/cookies-and-browser-storage.md
     *
     * @param mixed $secureSetting value of session.cookieSecure
     * @param array<string,mixed> $server the $_SERVER array of the request
     * @return array{lifetime:int,path:string,secure:bool,httponly:bool,samesite:string}
     */
    public static function cookieParams(mixed $secureSetting, array $server): array
    {
        $secure = match (is_string($secureSetting) ? strtolower($secureSetting) : $secureSetting) {
            true, 'true', '1' => true,
            false, 'false', '0' => false,
            null, 'auto' => self::requestIsHttps($server),
            default => throw new InvalidConfigurationException("Setting session.cookieSecure must be 'auto', true or false"),
        };
        return ['lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax'];
    }

    /**
     * @param array<string,mixed> $server the $_SERVER array of the request
     */
    private static function requestIsHttps(array $server): bool
    {
        $https = (string) ($server['HTTPS'] ?? '');
        if ($https !== '' && strtolower($https) !== 'off') {
            return true;
        }
        // A chain of proxies lists one protocol per hop; the first is the one the client used
        $forwardedProto = explode(',', (string) ($server['HTTP_X_FORWARDED_PROTO'] ?? ''))[0];
        return strtolower(trim($forwardedProto)) === 'https';
    }

    public static function resetPhpSessionId(): void
    {
        session_regenerate_id(true);
    }
    
    public static function deleteExpiredSessions(AmpersandApp $ampersandApp): void
    {
        // Serialize garbage collection between concurrent requests. When another request
        // already holds the lock, skip: that request is collecting the same garbage.
        // Deletes that slip through anyway (lock released before its transaction commits)
        // are harmless, because deleting an atom is idempotent (see MysqlDB::deleteAtom).
        $storage = $ampersandApp->getDefaultStorage();
        if (!$storage->tryLock('session_gc')) {
            return;
        }

        try {
            $experationTimeStamp = time() - $ampersandApp->getSettings()->get('session.expirationTime');

            $links = $ampersandApp->getRelation(ProtoContext::REL_SESSION_LAST_ACCESS)->getAllLinks();
            foreach ($links as $link) {
                if (strtotime($link->tgt()->getId()) < $experationTimeStamp) {
                    try {
                        $link->src()->delete();
                        // Commit per session atom instead of collecting all deletes in the
                        // request transaction. Each commit releases the row/gap locks (e.g. on
                        // sessionAllowedRoles) within milliseconds, so concurrent requests that
                        // insert into the same tables can't build a lock cycle with a GC that
                        // holds locks on many atoms for the full request duration. A new
                        // transaction is opened automatically (see getCurrentTransaction).
                        $ampersandApp->getCurrentTransaction()->runExecEngine()->close();
                    } catch (MysqlDeadlockException $e) {
                        // A concurrent request holds locks on this session's records (e.g. the
                        // owning browser returning at this very moment). The database already
                        // rolled back our delete; leave this session for a next GC run.
                        $ampersandApp->getCurrentTransaction()->cancel();
                        Logger::getLogger('SESSION')->info("Session GC skips '{$link->src()}', concurrent transaction holds its records: {$e->getMessage()}");
                    }
                }
            }
        } finally {
            $storage->releaseLock('session_gc');
        }
    }
}
