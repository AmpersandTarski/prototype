# search-most-specific — regression vehicle

**Guards:** that a full-text search result offers only the interfaces on the most specific concepts that can open it: no button for an interface on a generalisation when an interface on a specialisation is in the list, all interfaces on the same concept, and the nearest generalisation's interfaces for a concept without one of its own.

**Origin:** [prototype#578](https://github.com/AmpersandTarski/prototype/issues/578) / v3.2.0.
Until then a result of concept `B` with `CLASSIFY B ISA A` offered the interface on `A` next to the one on `B`; both open the same atom.

**Run:** `test/run-regression.sh search-most-specific`

**Green means:** every check in `e2e/test.mjs` passes, as in this table.

| search term | result concept | interfaces offered |
| --- | --- | --- |
| `Betaword` | `B` | `Bs`, `BsCompact` |
| `Gammaword` | `C` | `Bs`, `BsCompact` |
| `Alphaword` | `A` | `As` |

## Model

The classification is `C ISA B ISA A`.
Interface `As` opens `A`, interfaces `Bs` and `BsCompact` open `B`, and `C` has no interface of its own; all three are `FOR Reader`, and the spec activates that role.
Each note relation is non-univalent, so the compiler stores it in its own binary table, which the search module reads.
A result's concept is the concept on which the matching relation is declared, so `bNote` is declared on `B` and `cNote` on `C`.
