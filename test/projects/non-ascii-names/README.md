# non-ascii-names

**Guards:** the image has a UTF-8 locale, so the compiler in it writes a message with a non-ASCII character, such as its warning about the rule name "Eén regel", and finishes instead of stopping with `hPutChar: invalid argument` (Ampersand#1747), so the model compiles; the rule keeps its é in the generated `rules.json`, as `Eénregel`.

**Origin:** v3.0.1. FC5 met the crash in `RUN ampersand proto` of a Dockerfile on the framework image.

**Run:** `test/run-regression.sh non-ascii-names`.
