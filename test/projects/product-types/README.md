# product-types — regression vehicle

**Guards:** product types (OK-46, prototype#631, Ampersand 7.0.0): a product type shows its atoms by their components, an atom with its components is made in one request, and a write that gives an atom the components of another, through an interface or an import, is refused with the message of the identity rule while the database keeps its rows.

**Origin:** prototype#631. Until then the unique index over the components gave the error of the database (HTTP 500).

**Run:** `test/run-regression.sh product-types`. The script needs a compiler from v7.0.0 on.
The model follows `testing/Travis/testcases/ProductTypes/shouldSucceed/Shortage.adl` of the compiler, with an interface that makes and changes shortages.

**Green means:**

- `concepts.json` names the components of `Shortage` and its identity rule.
- The interface `Shortages` shows `(o1, bolts)` and `(o1, nuts)`, and a shortage `(o1, washers)` is made in one request.
- A third shortage `(o1, bolts)` is refused with HTTP 200, `isCommitted: false` and the message "Another Shortage has the same order and product.", and three rows remain.
- A shortage whose product changes into that of another is refused in the same way, and keeps its product.
- An import with two shortages with the same components is refused with that message (HTTP 400, as for any import that does not commit), and nothing of it is imported; an import with one such shortage is imported.
