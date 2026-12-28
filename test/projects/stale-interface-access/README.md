# stale-interface-access — regression vehicle

**Guards:** a cleanup and install of the meta population, without a full reset, removes the access an earlier model granted to an interface that still exists (a role in `ifcRoles`, the property `isPublic`), and keeps the access the model defines; an install of the meta population alone grants that access.

**Origin:** prototype#599 (Werkplaats#350) and prototype#625.
The Artefactenkaart moved a running prototype to a model that narrowed an interface from `Any` to one role, through `admin/installer/metapopulation/cleanup`, `metapopulation/install` and `admin/import` of `populations.json`.
A session without that role could still use the interface, because the import adds pairs and removes none.
The cleanup that removed such a pair then removed every pair of `ifcRoles`, `isPublic` and `isAPI`, also those of the model, so that every interface answered 403 until the import (prototype#625).

**Run:** `test/run-regression.sh stale-interface-access`.

**Green means:** with the stale pairs in the database, a session with active role `Reader` opens `Decisions` (the defect of #599 is present).
After the cleanup alone, the stale pairs are gone, the pairs of the model that were in the database are still there, and the public interface `Agenda` opens.
After the install alone, `ifcRoles`, `isPublic` and `isAPI` hold exactly the pairs of the model, the same session gets 403 on `Decisions`, and it opens `Overview`.
A second cleanup, the import of `populations.json` and a regeneration of all atom ids each leave those three relations as they are.
An install with `defaultPop=false` succeeds and grants the same access.
