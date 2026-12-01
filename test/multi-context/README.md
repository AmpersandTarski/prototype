# Systems of contexts

An Ampersand script can describe a system of several contexts with the statement `CONTEXT A INCLUDES B`.
Every context lands on a database, on one database server.
A context has a database of its own, unless the statement `NAMED` puts several contexts on one database.
Every database has one application.
The scenarios in this directory run such a system and check what it does.

**Guards:** an application reads and writes the tables of the contexts it reaches in the databases of their owners, and leaves the tables of another database alone when it deletes an atom; a classification that relates concepts of two contexts is restored; two contexts on one database share its tables; a system that `ampersand deploy` generates builds and runs on the framework image, and every front-end serves the interfaces of its roles and passes the API on to its back-end in one session.

## Running

```bash
AMPERSAND=/path/to/ampersand test/multi-context/run.sh diamond
AMPERSAND=/path/to/ampersand test/multi-context/run.sh all
```

The runner asks the compiler which contexts the system has (`ampersand deploy`),
compiles the context that installs each database (`ampersand proto --context`),
starts one application per database on the framework in this working copy,
and runs the file `checks.sh` of the scenario.
The compiler runs on your machine, so that a compiler under development can be tried without building an image of it.
It has to know the command `deploy`.
`KEEP=1` leaves the stack running after the checks.

```bash
AMPERSAND=/path/to/ampersand test/multi-context/run-deployment.sh frontends
AMPERSAND=/path/to/ampersand test/multi-context/run-deployment.sh all
```

`run-deployment.sh` uses what `ampersand deploy` generates, and nothing else:
it builds the image of every back-end and every front-end on the framework image that `FRAMEWORK_IMAGE` names
(default `ampersandtarski/prototype-framework:local`), starts the compose file, and installs with the generated `install.sh`.
The database server gives every back-end the user and the rights of the generated `db-init/01-grants.sh`.
The runner checks that every application answers and has its database,
and that every front-end serves its index on every route and passes `/api/` on to its back-end, keeping one session over two requests.
A scenario adds checks of its own in `deployment-checks.sh`, which can use `expect`, `port_of <service>`, `compose` and `bundle <front-end>` (the JavaScript of a front-end).
The generated Dockerfiles compile inside the image, so its compiler has to be Ampersand 6.1.1 or later.

## Scenarios

| Scenario | The system | What it checks |
| --- | --- | --- |
| `diamond` | City includes Registry and Shops, and both include Towns. | Towns is one context with one database. A rule of City composes relations of Shops and Registry over the towns of Towns. A change in one database is seen by every context that reaches it. |
| `migration` | The migration of *Data Migration under a Changing Schema in Ampersand* (RAMiCS 2024): a migration context includes two versions of the context Kurk. | The two versions get two databases. The classification brings the atoms of the existing system to the database of the desired system, and an enforced rule copies the pairs. Traffic in the existing system keeps arriving. A user's deletion in the desired system leaves the existing system as it is, and the database refuses the migration application a write there. The migration context relaxes the new invariant of the desired system with a role, and the compiler makes it harden: an atom that satisfies the rule cannot lose its pair, and once the last violation is repaired that holds for every atom. At the moment of completion the desired system starts with its blocking invariant on the database as it is. |
| `shared-database` | Town includes School, and School includes Library; `NAMED Campus` puts School and Library on one database. | School and Library have one application, which installs the database Campus. A relation of School on a member of Library is a column in the table of the members. Town reads Campus through views. A user of School deletes a person who is a member of Library, and the member leaves the table of Library on Campus. |
| `frontends` | Office includes Registry. `ROLE Clerk, Manager ISA Staff`; the front-end Desk talks to Registry for clerks, the front-end Board to Office for managers. | Office reads the persons of Registry through views. Under `run-deployment.sh`: Desk contains the interfaces of Registry for a clerk, including the one for Staff, and Board those of Office for a manager. The user of Office reads Registry and cannot write it, and the user of Registry cannot read Office. |

## Writing a scenario

A scenario is a directory under `scenarios/` with the scripts of a system, of which `main.adl` is the root, and a file `checks.sh`.
`checks.sh` is a shell fragment that the runner reads after the stack has started. It can use:

- `install_all`: installs every application, a context after every context it includes;
- `install <service>`: installs one application;
- `api <service> <path>`: a GET on the API of an application;
- `api_delete <service> <path>`: a DELETE on the API of an application, as a user in a session;
- `api_patch <service> <path> <json patch>`: a PATCH on the API of an application, as a user in a session;
- `sql <service> <query>`: a query on the database of a context;
- `sql_as <user> <service> <query>`: the same as a database user of an application; it prints `refused` if the server refuses the query;
- `recompile <service> <script>`: gives an application the model of another script, as a new release would;
- `expect <what> <expected> <actual>`: one check.

The service of a database is its name in lower case, without underscores: the database `Kurk_1` has the service `kurk1`.

A scenario with a file `grants.sql` gives every application a database user of its own, named after its service, with the password `ampersand`.
The runner executes `grants.sql` as the administrator of the database server before it installs the applications.
Without that file, all applications share one user with all rights.
The scenario `migration` has one: its users have the rights that follow from what each context reads and writes.

`run-deployment.sh` expects every application to start without a violated invariant.
A scenario with a file `deployment-expectations.tsv` names the applications for which that differs, one per line: the service, a tab, and `invariants violated`.
The scenario `migration` has one, for the desired system: the migration brings the data of the existing system into its database,
and that data violates its new invariant until users have repaired it. Until then the desired system is deployed and not in use.
