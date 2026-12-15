# datetime-time — regression vehicle

**Guards:** a DATETIME keeps its time of day: a spreadsheet cell with a time imports as that moment, and the input field shows, accepts and keeps the time of an atom.

**Origin:** prototype#602. The importer cast the Excel serial to an integer, which removed the time;
the input field offered only a day, and read the atom's text without its time.

**Run:** `test/run-regression.sh datetime-time`

Green means:

- an `.xlsx` cell with 2026-12-21 10:45 becomes the atom `2026-12-21T10:45:00Z`;
- the field of a UNI DATETIME shows `2026-12-21 11:45:30` for `2026-12-21T10:45:30Z` in a browser in Europe/Amsterdam;
- a typed date and time is stored as that moment, and picking another day keeps the time;
- the field for new values of a non-UNI DATETIME adds nothing on the click on a day, and one value, with the day and time shown in the field, once its panel closes.

The spec sets the moments over the API, because the initial population is written by the compiler.
