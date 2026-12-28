# reader-during-write — regression vehicle

**Guards:** a request that reads answers while another transaction that adds an atom of a specialisation with a table of its own is open, in a session that exists and in a new session; and a classification is still restored for an atom that another application committed.

**Origin:** prototype#621.
On the design ledger of LightBrain a transaction that made one new artefact took over a minute, and every GET in that time answered HTTP 500 after 50 s.
Every request restores the classifications between concepts with tables of their own when it sets up its session, and it did so with an `INSERT … SELECT`, which waits for the locks of the writer.

**How:** `Memo ISA Doc` with `REPRESENT Doc TYPE MULTITABLE`.
The spec (`e2e/reader.mjs`) plays the writer on a second database connection in the database container of the stack: it adds a memo to the tables of Memo and Doc and keeps the transaction open for 40 s.
Both readers have to answer 200 within 15 s; a reader that is late names the statement that waited for a lock.
The spec then commits a memo in the table of Memo alone, as an application of another context would, and requires that the next request stores it in the table of Doc.

**Run:** `test/run-regression.sh reader-during-write`.
