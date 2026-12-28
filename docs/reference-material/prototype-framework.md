# The Prototype Framework

The prototype framework provides the [runtime environment for Ampersand applications](https://github.com/AmpersandTarski/Prototype## "Link to the GitHub repository"). 
This documentation is intended for developers of the framework and more advanced users of Ampersand. It explains the key concepts, classes and project setup.

Please take note that this part of the documentation is under construction.


## Configuration of the prototpye

#### Logging configuration
* The logging configuration is configured in framework.php

#### Project configuration
The prototype framework automatically loads the following configuration files, in the following order:
This order allows to have different environments with the same base project configuration
Configuration values overwrite each other, when specified in multiple files

1. `src/Ampersand/Misc/defaultSettings.yaml` -> framework default settings
2. `generics/settings.json` -> project specific settings from Ampersand compiler
3. `config/project.yaml` -> project specific framework settings

The configuration file has the following components:
* settings: a key/value pair list of config settings
* config: list of other config files that must be imported
* extensions: named list of extensions to be included, its bootstrapping and config files

#### Environment variables
Finally certain settings can be set using environment variables.
These are loaded last and overwrite previous set settings.
* AMPERSAND_DEBUG_MODE -> global.debugMode
* AMPERSAND_PRODUCTION_MODE -> global.productionEnv
* AMPERSAND_SERVER_URL -> global.serverURL
* AMPERSAND_DATA_DIR -> global.dataPath
* AMPERSAND_DBHOST -> mysql.dbHost
* AMPERSAND_DBNAME -> mysql.dbName
* AMPERSAND_DBUSER -> mysql.dbUser
* AMPERSAND_DBPASS -> mysql.dbPass
* AMPERSAND_SESSION_COOKIE_SECURE -> session.cookieSecure

#### Explanation of settings

* global.debugMode (env AMPERSAND_DEBUG_MODE)
  
  This setting determines how much debug information is provided to the user. When set to `true`, the detailed error message, including full stack trace is provided by the api and shown in the frontend. You can view the stack trace by opening (clicking on) the red error message.
  
  When you set the debug mode to `false`, error details are not displayed and the message states: `An error occured (debug information in server log files)`. The end user doesn't see what's wrong.

* global.productionEnv (env AMPERSAND_PRODUCTION_MODE)
  
  This setting determines which management functions are (not) allowed. Most important one is that in production mode `true` reinstalling the database is not allowed, never! This ensures that by accident all data is lost.
  
  This means that when you start the application in production mode `true`, and the database doesn't exist or is outdated (new tables/columns are needed), an exception is thrown. And you are stuck.

  The Ampersand compiler sets this value in `generics/settings.json` from its `--[no-]production` flag (a production build sets it to `true`, a development build to `false`). So the build target you pass to the compiler drives the framework's behaviour, including [OpenAPI publication](#openapi-publication). As always, `config/project.yaml` and the environment variable can still override it.

* session.cookieSecure (`auto` | `true` | `false`, default `auto`; env AMPERSAND_SESSION_COOKIE_SECURE)

  Whether the session cookie carries the `Secure` flag, which keeps the browser from sending it over plain HTTP. With `auto` the cookie is `Secure` when the request arrives over HTTPS: either PHP sees HTTPS itself, or a reverse proxy that terminates TLS sends `X-Forwarded-Proto: https`. Set `true` in production, so that the flag does not depend on the network in front of the application. The session cookie is always `HttpOnly` and `SameSite=Lax`. See [Cookies and browser storage](./cookies-and-browser-storage.md).

* frontend.menuGrouping (`none` | `byType`, default `none`)

  Controls the default navigation menu population that the installer writes (see [Navigation menu](#navigation-menu)). With `byType`, interfaces whose expression targets a domain concept (lists, expression ⊆ `V[SESSION*Concept]`) are grouped in one submenu; interfaces targeting `SESSION` (task screens, expression ⊆ `I[SESSION]`) stay top-level.

* frontend.menuGroupingLabel (default `Lists`)

  The label of the submenu that groups the list interfaces. Only used with `menuGrouping: byType`.

* frontend.menuMode (`static` | `overlay` | `horizontal`, default `static`)

  The default orientation of the navigation menu in the frontend: a vertical sidebar (`static`), a collapsible vertical sidebar (`overlay`), or a horizontal menu bar with dropdown submenus (`horizontal`). In horizontal mode, items that do not fit the viewport width move into a "More" dropdown at the end of the bar, so every item stays reachable. Below the desktop breakpoint (1200px, DesignChoices OK-23) the horizontal bar falls back to the mobile drawer.

* frontend.privacyStatementUrl (default `null`)

  The URL of the privacy statement of the organisation that deploys the application. When set, the footer of every screen links to it. See [Cookies and browser storage](./cookies-and-browser-storage.md) for what the prototype stores and why the statement should mention it.

## Navigation menu

The navigation menu is *population*, not code: `NavMenuItem` atoms in the `PrototypeContext` metamodel, with `label`, `ifc`, `seqNr`, `isVisible` and `isSubItemOf` (submenu trees of arbitrary depth). Role visibility is derived (`navItemRoles` via the `isSubItemOf` closure): a (sub)menu item shows exactly when the active role can reach one of the interfaces below it.

`Installer::reinstallNavigationMenus()` writes the default population:

* it first **clears** the current nav menu population, then rebuilds it — reinstalling the nav menu (or the whole application) is idempotent and re-applies the default, so manual edits are overwritten;
* with `frontend.menuGrouping: none` (default) every readable interface with source concept `SESSION` becomes a top-level item, in declaration order;
* with `frontend.menuGrouping: byType` the list interfaces group into one submenu item with the fixed id `_MainMenu_lists` and label `frontend.menuGroupingLabel`.

Menu structure is presentation, not semantics: the grouping is derived from *type* information only (the target concept of the interface expression) and adds no work for the modeler. A project that wants a different structure overrides it with its own population import or the `PrototypeContext.Editnavigationmenu` admin interface — keeping in mind that a reinstall re-applies the default.

The regression vehicle for this behavior is `test/projects/navmenu-grouping` with `test/regression/issue-406/test.mjs`.

## OpenAPI publication

The compiler generates an [OpenAPI](https://www.openapis.org/) 3.0 description of the prototype's REST API in `generics/openapi.json` (for a development build). When that file is present and the prototype is **not** in production mode, the framework publishes it:

* `GET /api/v1/openapi.json` — the machine-readable spec (CORS open, for Postman/codegen/Swagger tooling).
* `GET /api/v1/docs` — a Swagger UI (loaded from CDN) to browse and try the API.

Both routes are public (no session/checksum middleware). They are served by `OpenApiController` (`backend/src/Ampersand/Controller/OpenApiController.php`) and registered in `backend/bootstrap/api/openapi.php`.

Compiler and framework stay consistent through one switch: a production build (`ampersand proto --production`) omits `openapi.json` *and* sets `global.productionEnv = true`, so nothing is published; a development build does both. The compiler flag `--[no-]openapi` overrides whether the spec is generated. Because the spec describes the whole API surface, it is published in development only by default; expose it in production only deliberately (set `productionEnv = false`, or force the spec and serve it behind your own protection).

For the full wiring — routes, controller, path resolution and the production gate — see the reference page [OpenAPI publication](openapi-publication.md). For how to use the description, see the guide [Using the OpenAPI Description of Your Prototype](../guides/using-the-openapi-description.md).

## File System

#### Introduction
**Currently we have limited support for working with files**


#### Usage in Ampersand application and prototype
To work with files and uploads you need to add a FileObject model and view to your ADL script:
```adl
CONCEPT FileObject ""
IDENT FileObjectName : FileObject (filePath)

RELATION filePath[FileObject*FilePath]
RELATION originalFileName[FileObject*FileName]
REPRESENT FilePath TYPE ALPHANUMERIC
REPRESENT FileName TYPE ALPHANUMERIC

VIEW FileObject : FileObject DEFAULT {
    apiPath : TXT "api/v1/file",
    filePath : filePath,
    fileName : originalFileName
} HTML TEMPLATE "View-FILEOBJECT.html" ENDVIEW
```

The template `View-FILEOBJECT.html` is a built-in template, but you can substitute this with your own template.

#### The Flysystem component
In the prototype framework backend we've implemented the [Flysystem library](https://flysystem.thephpleague.com/v1/docs/ "link to the documentation of the Flysystem library"), which is a file system abstraction for PHP.

> "Flysystem is a filesystem abstraction library for PHP. By providing a unified interface for many different filesystems you’re able to swap out filesystems without application wide rewrites."

#### File system property of AmpersandApp object
A concrete implementation of a file system is set as property of the AmpersandApp object. You can access the file system like this to perform e.g. a read:

```php
<?php
/** @var AmpersandApp $app */
$fs = $app->fileSystem();
$fs->read('path/to/file.txt');
```

Other [methods](https://flysystem.thephpleague.com/v1/docs/usage/filesystem-api/## "Link to the API documentation of Flysystem") of the file system interface include `put()`, `has()`, `listContents()` and others. see: 

#### Using another file system implementation
By default a 'Local' file system adapter is added to the AmpersandApp. This read/writes files to the data directory.

If you want to use [another file system adapter](https://github.com/thephpleague/flysystem## "Link to more file system adapter implementations") you can use the setter method during bootstrap phase of the application. E.g. to use a SFTP file system:

```php
<?php

use League\Flysystem\Filesystem;
use League\Flysystem\Sftp\SftpAdapter;

$filesystem = new Filesystem(new SftpAdapter([
    'host' => 'example.com',
    'port' => 22,
    'username' => 'username',
    'password' => 'password',
    'privateKey' => 'path/to/or/contents/of/privatekey',
    'root' => '/path/to/root',
    'timeout' => 10,
]));

/** @var AmpersandApp $app */
$app->setFileSystem($filesystem);
```

## Event Dispatcher

#### Introduction
The prototype framework dispatches important events in order for other software projects to extend the framework. An example of such an event is the AtomEvent that is dispatched upon added and deleted atoms. 

The event dispatcher is the central object in the event dispatching system and is set as a property of the AmpersandApp class which is everywhere available in the codebase. You can access the event dispatcher like so:
```php
<?php
/** @var AmpersandApp $app */
$dispatcher = $app->eventDispatcher();
$dispatcher->dispatch();
```

#### The Symfony event dispatcher component
Currently we use the [Symfony event dispatcher](https://symfony.com/doc/master/components/event_dispatcher.html#introduction## "Link to the documentation of Symfony") component as implementatation.

> "The Symfony EventDispatcher component implements the Mediator and Observer design patterns to make all these things possible and to make your projects truly extensible."

#### Dispatched events
Below a list of dispatched events. More events will be added upon request. Please create an issue for that in the repository.

| Event class | Event name | Comment |
| ----------- | ---------- | ------- |
| AtomEvent   | ADDED | When a new (non-existing) atom is created
| AtomEvent   | DELETED | When an atom is deleted
| LinkEvent   | ADDED | When a new (non-existing) link is created
| LinkEvent   | DELETED | When a link is deleted
| TransactionEvent | STARTED | When a new Ampersand transaction is created/started
| TransactionEvent | COMMITTED | When an Ampersand transaction is committed (i.e. invariant rules hold)
| TransactionEvent | ROLLEDBACK | When an Ampersand transaction is rolled back (i.e. invariant rules do not hold)

The ExecEngine fills and empties the relations of `ENFORCE` statements with one SQL statement per table (Ampersand issue #1762), and dispatches no `LinkEvent` for the pairs it adds or removes there; an atom that it adds dispatches its `AtomEvent` as before. A project whose listener needs a `LinkEvent` for every pair of such a relation sets `execengine.setBasedEnforce: false`, which makes the ExecEngine repair those rules pair by pair again.

#### Adding a listener
You can easily [connect a listener](https://symfony.com/doc/master/components/event_dispatcher.html#connecting-listeners## "Link to the documentation of connecting listeners") to the dispatcher so that it can be notified/called when certain events are dispatched. A listener can be any valid [PHP callable](https://www.php.net/manual/en/language.types.callable.php).

Below two examples of connecting a listener to the atom added event
```php
<?php
// Listener class method example
class MyListener
{
    public function methodToCall(AtomEvent $event) {}
}

$listener = new MyListener();
$dispatcher->addListener(AtomEvent::ADDED, [$listener, 'methodToCall']);
```

```php
<?php
// Closure example (i.e. anonymous function)
$dispatcher->addListener(AtomEvent::ADDED, function (AtomEvent $event) {
    /* code here */
});
```



## Observability (OpenTelemetry)
The backend is instrumented with OpenTelemetry: one trace per API request, with spans for app/session initialization, conjunct evaluation, the ExecEngine, transaction close and every database query. It is disabled by default and enabled per deployment with environment variables. See the guide [Measuring performance with OpenTelemetry](../guides/measuring-performance-with-opentelemetry.md).

## Generics folder
A compiled Ampersand script results in different model files that configure the prototype framework and must be placed in a specific. This folder is historically called 'generics'.

:::tip

More about the Ampersand compiler can be found [here](#ampersand-compiler).

:::


#### Generated files by Ampersand compiler
The generated config and ampersand model files include:
* concepts.json
* conjuncts.json
* interfaces.json
* mysql-installer.json
* relations.json
* roles.json
* rules.json
* settings.json
* views.json

## Ampersand compiler
The prototype framework depends on a compatible [Ampersand compiler](https://github.com/AmpersandTarski/Ampersand) to takes your Ampersand script (ADL files) and transform it into model files for the backend and generate a UI for the frontend.

Backend model files are generated in the [generics folder](https://github.com/AmpersandTarski/prototype/tree/main/backend/generics). These are picked up by the backend implementation. See [README](https://github.com/AmpersandTarski/prototype/blob/main/backend/generics/README.md) for more information about which files are generated.

Frontend UI is generated using the HTML and TypeScript templates in the [.templates folder](https://github.com/AmpersandTarski/prototype/tree/main/frontend/src/app/generated/.templates). The resulting Angular components are put into the [generated folder](https://github.com/AmpersandTarski/prototype/tree/main/frontend/src/app/generated), next to the templates. These are picked up when the frontend application is built.

Together with the prototype framework, the backend model files and the generated frontend files provide for a complete prototype application.

#### Compiler version constraints
As of Ampersand compiler version 5.x, the compiler checks if its version is compatible with the deployed prototype framework. The prototype framework specifies the compatible compiler version(s) by means of semantic versioning constraints specified in [compiler-version.txt](https://github.com/AmpersandTarski/prototype/blob/main/backend/generics/compiler-version.txt).

The compiler uses Haskell package [Salve](https://hackage.haskell.org/package/salve) to check the constraints. See documentation of Salve to understand the contraint language.

#### On-board Ampersand compiler
The [Docker file](https://github.com/AmpersandTarski/prototype/blob/main/Dockerfile) of the prototype framework includes a compatible Ampersand compiler in the container. It copies a pre-compiled and released compiler from an image on Docker Hub, named by the build argument `COMPILER_IMAGE`:
> `ARG COMPILER_IMAGE=ampersandtarski/ampersand:v6.10.1`
> `COPY --from=compiler /bin/ampersand /usr/local/bin`

You can make use of this compiler when building your own prototype application, by extending the prototype-framework image and calling the compiler in `RUN` statements. The compiler runs twice: once for the frontend, with `--proto-dir` set to the folder of the generated Angular code, and once for the backend, with `--proto-dir` set to the backend folder. After that, the Angular frontend is built and copied to the folder that Apache serves:

```Dockerfile
FROM ampersandtarski/prototype-framework:v3.2.0

# The script content
COPY model /usr/local/project/

# Custom HTML templates (see below); leave this line out if you have none
COPY model/templates/ /var/www/frontend/src/app/generated/.templates/

# Generate the frontend (Angular source code)
RUN ampersand proto --frontend-version Angular --no-backend /usr/local/project/script.adl \
  --proto-dir /var/www/frontend/src/app/generated \
  --verbose

# Generate the backend (model files in /var/www/backend/generics)
RUN ampersand proto --no-frontend /usr/local/project/script.adl \
  --proto-dir /var/www/backend \
  --verbose

# Build the frontend and put it where Apache serves it
WORKDIR /var/www/frontend
RUN npx ng build
RUN cp -r /var/www/frontend/dist/prototype-frontend/* /var/www/html/
```

For a complete example and template folder for your project take a look at the [project-template repository](https://github.com/AmpersandTarski/project-template)

#### Adding custom HTML templates
If you are using your own `VIEW` definitions and custom `BOX` specifications with custom HTML templates in your Ampersand script files, you need to copy them into the folder `.templates` inside the `--proto-dir` of the frontend call BEFORE running the compiler. In the image that folder is `/var/www/frontend/src/app/generated/.templates`, which already holds the [built-in templates](https://github.com/AmpersandTarski/prototype/tree/main/frontend/src/app/generated/.templates). The compiler reads templates from that folder only, and a template with the same name as a built-in one replaces it.

You can add the following line to your Docker file:
```Dockerfile
# Copy custom templates to where the Ampersand compiler reads them
COPY model/templates/ /var/www/frontend/src/app/generated/.templates/
```

The compiler also copies a folder `templates/` into `.templates` by itself, but it looks for that folder in its working directory instead of next to the script ([Ampersand#1799](https://github.com/AmpersandTarski/Ampersand/issues/1799)). The image's working directory is `/var/www/frontend`, so a copy to `/var/www/templates` is not picked up. The explicit `COPY` above works whatever the working directory is.

#### Build with custom Ampersand compiler
For developers that work on the Ampersand compiler itself it may be convenient to copy a locally build Ampersand compiler into the prototype-framework. You can do this by
a) injecting the custom Ampersand compiler in a specific prototype project directly or b) locally building a new prototype-framework image.

#### Option A: inject custom compiler in prototype image
The file `backend/generics/compiler-version.txt` contains the semantic version constraint that describes which Ampersand compiler versions are compatible with this framework release. Check whether the constraint is still correct for the compiler version that ships in the `Dockerfile`.

The `Dockerfile` contains this construction:
```dockerfile
ARG COMPILER_IMAGE=ampersandtarski/ampersand:v6.10.1
FROM --platform=linux/amd64 ${COMPILER_IMAGE} AS compiler

<...>

COPY --from=compiler /bin/ampersand /usr/local/bin
```

This allows us to update the tag `20260617` in one place only, to ensure building uses one Ampersand compiler consistently throughout.

Occasionally, you you want to break this consistency temporarily.
For instance, when you want to try out a compiler version of your own or if you want to stick to an older version for a while.
Achieve this by injecting a custom Ampersand compiler directly in your prototype image by changing the line `COPY --from=compiler /bin/ampersand /usr/local/bin` into (three examples):

Custom compiler from specific (local) Docker image
```Dockerfile
# Line to add specific compiler version from some (local) Docker image
COPY --from=ampersandtarski/ampersand:local /bin/ampersand /usr/local/bin
```

Custom compiler from Github:
```Dockerfile
# Lines to add specific compiler version (from Github releases)
ADD https://github.com/AmpersandTarski/Ampersand/releases/download/Ampersand-v4.1.0/ampersand /usr/local/bin/ampersand
RUN chmod +x /usr/local/bin/ampersand
```

Custom compiler from local binary
```Dockerfile
COPY /path/to/bin/ampersand /usr/local/bin
```

#### Option B: locally build prototype-framework image
For option A: replace the following line in the [Docker file](https://github.com/AmpersandTarski/prototype/tree/main/Dockerfile) of this repo:
> `COPY --from=ampersandtarski/ampersand:v4.6 /bin/ampersand /usr/local/bin`

Copy the compiler from a locally build Ampersand image ór from local bin directly instead of the `ampersandtarski/ampersand` image.


