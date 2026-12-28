# stale-interface-access — regression vehicle

**Guards:** a cleanup and install of the meta population, without a full reset, removes the access an earlier model granted to an interface that still exists: a role in `ifcRoles` and the property `isPublic`.

**Origin:** prototype#599 (Werkplaats#350). The Artefactenkaart moved a running prototype to a model that narrowed an interface from `Any` to one role, through `admin/installer/metapopulation/cleanup`, `metapopulation/install` and `admin/import` of `populations.json`. A session without that role could still use the interface, because the import adds pairs and removes none.

**Run:** `test/run-regression.sh stale-interface-access`.

**Green means:** with the stale pairs in the database, a session with active role `Reader` opens `Decisions` (the defect is present). After the cleanup alone, the stale pairs are gone. After install and import, `ifcRoles` holds exactly the pairs of the model, `isPublic` is empty, the same session gets 403 on `Decisions`, and it still opens `Overview`.
