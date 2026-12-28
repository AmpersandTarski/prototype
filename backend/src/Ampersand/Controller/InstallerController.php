<?php

namespace Ampersand\Controller;

use Ampersand\Exception\AccessDeniedException;
use Ampersand\Exception\MetaModelException;
use Slim\Http\Request;
use Slim\Http\Response;
use Ampersand\Misc\Installer;
use Ampersand\Log\Logger;
use Psr\Container\ContainerInterface;

class InstallerController extends AbstractController
{
    protected Installer $installer;

    public function __construct(ContainerInterface $container)
    {
        parent::__construct($container);
        $this->installer = new Installer(Logger::getLogger('APPLICATION'));
    }

    protected function guard(): void
    {
        $allowedRoles = $this->app->getSettings()->get('rbac.adminRoles');
        if (!$this->app->hasRole($allowedRoles)) {
            throw new AccessDeniedException("You do not have access to run the installer");
        }
    }

    public function install(Request $request, Response $response, array $args): Response
    {
        // $this->guard(); // skip generic access control check

        $this->preventProductionMode(); // Reinstalling the whole application is not allowed in production environment
        
        // Coalesce the query param BEFORE filter_var. With FILTER_NULL_ON_FAILURE an absent/null input
        // yields false (not null) in PHP 8.x, so a trailing `?? true` never applies the intended default.
        // The old code therefore defaulted defaultPop to false, skipping the initial population (roles +
        // ifcRoles) and leaving every interface inaccessible (403) after the documented install command.
        $defaultPop = filter_var($request->getQueryParam('defaultPop') ?? true, FILTER_VALIDATE_BOOLEAN);
        $ignoreInvariantRules = filter_var($request->getQueryParam('ignoreInvariantRules') ?? false, FILTER_VALIDATE_BOOLEAN);

        $this->app
            ->reinstall($defaultPop, $ignoreInvariantRules) // reinstall and initialize application
            ->setSession();

        // A fresh (re)install re-enters import-bootstrap mode: the data is new, so the app
        // must pass the check again before it unlocks. No-op when not in import mode (OK-09).
        $this->app->relockImportMode();

        return $this->success($response);
    }

    public function installMetaPopulation(Request $request, Response $response, array $args): Response
    {
        $this->guard();

        $transaction = $this->app->newTransaction();

        $this->installer->reinstallMetaPopulation($this->app->getModel());
        
        $transaction->runExecEngine()->close(false, false);
        if ($transaction->isRolledBack()) {
            throw new MetaModelException("Meta population does not satisfy invariant rules. See log files");
        }

        return $this->success($response);
    }

    public function installNavmenu(Request $request, Response $response, array $args): Response
    {
        $this->guard();

        $transaction = $this->app->newTransaction();

        $this->installer->reinstallNavigationMenus(
            $this->app->getModel(),
            $this->app->getSettings()->get('frontend.menuGrouping', Installer::MENU_GROUPING_NONE),
            $this->app->getSettings()->get('frontend.menuGroupingLabel', 'Lists')
        );

        $transaction->runExecEngine()->close(false, false);
        if ($transaction->isRolledBack()) {
            throw new MetaModelException("Nav menu population does not satisfy invariant rules. See log files");
        }

        return $this->success($response);
    }

    public function cleanupMetaPopulation(Request $request, Response $response, array $args): Response
    {
        $this->guard();

        $transaction = $this->app->newTransaction();

        $this->installer->cleanupMetaPopulation($this->app->getModel());

        $transaction->runExecEngine()->close(dryRun: false, ignoreInvariantViolations: false);
        // Without this check a rolled back cleanup answered success and left the old access in place (#599)
        if ($transaction->isRolledBack()) {
            throw new MetaModelException("Cleanup of meta population does not satisfy invariant rules. See log files");
        }

        return $this->success($response);
    }

    public function updateChecksum(Request $request, Response $response, array $args): Response
    {
        $this->guard();
        
        $this->app
            ->registerCurrentModelVersion()
            ->init()
            ->setSession();
        
        $this->app->userLog()->info('New model version registered. Checksum is updated');

        return $this->success($response);
    }
}
