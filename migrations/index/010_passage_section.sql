-- Books in the library (2026-11-30, owner-approved schema change): each passage carries the
-- heading path in force where it starts (Support\SourcePassages, "Book > Chapter > Section"),
-- matched by BM25 with more weight than the text, so a question finds the right section of a
-- large book even when the passage itself never names its subject. FTS5 cannot add a column:
-- the table is made again, empty. The sources that had passages are marked drifted (body_sha
-- blanked) so index:verify, or index:rebuild, indexes them again. Disposable (invariant 1).
UPDATE pages SET body_sha = '' WHERE pid IN (SELECT DISTINCT pid FROM passage_fts);
DROP TABLE passage_fts;
CREATE VIRTUAL TABLE passage_fts USING fts5(
  text,
  section,
  pid UNINDEXED,
  n UNINDEXED,
  page UNINDEXED,
  tokenize = "unicode61 remove_diacritics 2"
);
