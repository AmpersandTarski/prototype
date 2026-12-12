# search-most-specific — regression vehicle

**Guards:** that a full-text search result gets the most specific concept that holds its atom, also when the matching relation is declared on a generalisation, and offers only the interfaces on the most specific concepts that can open it: no button for an interface on a generalisation when an interface on a specialisation is in the list, all interfaces on the same concept, the nearest generalisation's interfaces for a concept without one of its own, and no result for an atom that no interface opens.

**Origin:** [prototype#578](https://github.com/AmpersandTarski/prototype/issues/578) / v3.2.0.
Until then a result of concept `B` with `CLASSIFY B ISA A` offered the interface on `A` next to the one on `B`; both open the same atom.
[prototype#597](https://github.com/AmpersandTarski/prototype/issues/597) / v3.3.2: until then a result got the concept on which the matching relation is declared, so an atom of `B` found through `aNote[A*Note]` was a result of `A` with only the interface `As`.
A relation on a concept without any interface, such as `gNote[G*Note]`, was not searched at all, even when a specialisation had one.

**Run:** `test/run-regression.sh search-most-specific`

**Green means:** every check in `e2e/test.mjs` passes, as in this table.

| search term | result concept | interfaces offered |
| --- | --- | --- |
| `Betaword` | `B` | `Bs`, `BsCompact` |
| `Gammaword` | `C` | `Bs`, `BsCompact` |
| `Alphaword` | `A` | `As` |
| `Deltaword` | `B` (atom `b2`) and `D` (atom `d1`) | `Bs`, `BsCompact` and `Ds` |
| `Epsilonword` | `C` (atom `c2`) | `Bs`, `BsCompact` |
| `Zetaword` | `H` (atom `h1`); `g1`, which only `G` holds, is left out | `Hs` |

## Model

The classification is `C ISA B ISA A` and `D ISA A`, and separately `H ISA G`.
Interface `As` opens `A`, interfaces `Bs` and `BsCompact` open `B`, `Ds` opens `D` and `Hs` opens `H`; `C` and `G` have no interface of their own. All are `FOR Reader`, and the spec activates that role.
Each note relation is non-univalent, so the compiler stores it in its own binary table, which the search module reads.
`aNote` is declared on `A` and holds atoms of `A`, `B`, `C` and `D`; `gNote` is declared on `G` and holds an atom of `H` and one that only `G` holds.
