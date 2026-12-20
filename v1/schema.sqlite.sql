CREATE TABLE snapshot (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    series TEXT NOT NULL,
    structure TEXT NOT NULL,
    occurrences INTEGER NOT NULL DEFAULT 0,
    family INTEGER NOT NULL CHECK (family BETWEEN 3 AND 5),
    phonetic_cc_identical INTEGER NOT NULL DEFAULT 0,
    phonetic_cc_same_sound INTEGER NOT NULL DEFAULT 0,
    phonetic_cc_similar INTEGER NOT NULL DEFAULT 0,
    phonetic_affricate_exception INTEGER NOT NULL DEFAULT 0,
    phonetic_consonant_vowel INTEGER NOT NULL DEFAULT 0,
    phonetic_vowel_vowel INTEGER NOT NULL DEFAULT 0,
    phonetics INTEGER NOT NULL DEFAULT 0,
    UNIQUE (series, structure)
);

CREATE INDEX idx_snapshot_series_family_occurrences
    ON snapshot(series, family, occurrences DESC);
CREATE INDEX idx_snapshot_series_phonetics
    ON snapshot(series, phonetics DESC);
CREATE INDEX idx_snapshot_structure
    ON snapshot(structure);

CREATE TABLE corpus_sources (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    series TEXT NOT NULL,
    source TEXT NOT NULL,
    format TEXT NOT NULL,
    dialogue_units INTEGER NOT NULL DEFAULT 0,
    tokens INTEGER NOT NULL DEFAULT 0,
    windows INTEGER NOT NULL DEFAULT 0,
    UNIQUE (series, source)
);

CREATE VIEW snapshot_global AS
SELECT
    structure,
    SUM(occurrences) AS occurrences,
    MAX(family) AS family,
    MAX(phonetic_cc_identical) AS phonetic_cc_identical,
    MAX(phonetic_cc_same_sound) AS phonetic_cc_same_sound,
    MAX(phonetic_cc_similar) AS phonetic_cc_similar,
    MAX(phonetic_affricate_exception) AS phonetic_affricate_exception,
    MAX(phonetic_consonant_vowel) AS phonetic_consonant_vowel,
    MAX(phonetic_vowel_vowel) AS phonetic_vowel_vowel,
    MAX(phonetic_cc_identical) +
    MAX(phonetic_cc_same_sound) +
    MAX(phonetic_cc_similar) +
    MAX(phonetic_affricate_exception) +
    MAX(phonetic_consonant_vowel) +
    MAX(phonetic_vowel_vowel) AS phonetics
FROM snapshot
GROUP BY structure;
