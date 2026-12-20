-- Hard English corpus schema (MySQL 5.5+)
-- All objects are namespaced to avoid modifying WordPress tables.

CREATE TABLE IF NOT EXISTS he_snapshot (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  series VARCHAR(35) CHARACTER SET utf8 COLLATE utf8_general_ci NOT NULL,
  structure VARCHAR(215) CHARACTER SET utf8 COLLATE utf8_general_ci NOT NULL,
  occurrences BIGINT UNSIGNED NOT NULL DEFAULT 0,
  family TINYINT UNSIGNED NOT NULL,
  phonetic_cc_identical TINYINT(1) NOT NULL DEFAULT 0,
  phonetic_cc_same_sound TINYINT(1) NOT NULL DEFAULT 0,
  phonetic_cc_similar TINYINT(1) NOT NULL DEFAULT 0,
  phonetic_affricate_exception TINYINT(1) NOT NULL DEFAULT 0,
  phonetic_consonant_vowel TINYINT(1) NOT NULL DEFAULT 0,
  phonetic_vowel_vowel TINYINT(1) NOT NULL DEFAULT 0,
  phonetics TINYINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_snapshot_series_structure (series, structure),
  KEY idx_snapshot_series_family_occurrences (series, family, occurrences),
  KEY idx_snapshot_series_occurrences (series, occurrences),
  KEY idx_snapshot_series_phonetics (series, phonetics),
  KEY idx_snapshot_series_phonetics_occurrences (series, phonetics, occurrences),
  KEY idx_snapshot_structure (structure)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS he_corpus_sources (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  series VARCHAR(35) CHARACTER SET utf8 COLLATE utf8_general_ci NOT NULL,
  source VARCHAR(220) CHARACTER SET utf8 COLLATE utf8_general_ci NOT NULL,
  format VARCHAR(12) NOT NULL,
  dialogue_units INT UNSIGNED NOT NULL DEFAULT 0,
  tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,
  windows BIGINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_corpus_source_series_source (series, source)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- Materialized cross-series aggregate. Rebuilt after all source files are processed.
CREATE TABLE IF NOT EXISTS he_snapshot_global (
  structure VARCHAR(215) CHARACTER SET utf8 COLLATE utf8_general_ci NOT NULL,
  family TINYINT UNSIGNED NOT NULL,
  occurrences BIGINT UNSIGNED NOT NULL DEFAULT 0,
  phonetic_cc_identical TINYINT(1) NOT NULL DEFAULT 0,
  phonetic_cc_same_sound TINYINT(1) NOT NULL DEFAULT 0,
  phonetic_cc_similar TINYINT(1) NOT NULL DEFAULT 0,
  phonetic_affricate_exception TINYINT(1) NOT NULL DEFAULT 0,
  phonetic_consonant_vowel TINYINT(1) NOT NULL DEFAULT 0,
  phonetic_vowel_vowel TINYINT(1) NOT NULL DEFAULT 0,
  phonetics TINYINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (structure),
  KEY idx_global_occurrences (occurrences),
  KEY idx_global_phonetics_occurrences (phonetics, occurrences),
  KEY idx_global_family_occurrences (family, occurrences)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
