//! Biblioteca de análise de sequências de palavras do Hard English.
//!
//! A API recebe palavras já tokenizadas. Nesta versão, cada fronteira é
//! analisada usando somente a última letra/palavra anterior e a primeira
//! letra/palavra seguinte, com heurísticas ortográficas provisórias.
//! A correspondência entre grafia e fonema permanece encapsulada aqui para
//! poder ser substituída por uma análise fonética mais rigorosa.

#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct StructureAnalysis {
    pub cc_identical: i64,
    pub cc_same_sound: i64,
    pub cc_similar: i64,
    pub affricate: i64,
    pub consonant_vowel: i64,
    pub vowel_vowel: i64,
}

impl StructureAnalysis {
    /// Quantidade de categorias distintas identificadas (não é uma nota).
    pub fn count(self) -> i64 {
        self.cc_identical
            + self.cc_same_sound
            + self.cc_similar
            + self.affricate
            + self.consonant_vowel
            + self.vowel_vowel
    }

    /// Une resultados mantendo a presença/ausência de cada categoria.
    pub fn merge(&mut self, other: StructureAnalysis) {
        self.cc_identical = self.cc_identical.max(other.cc_identical);
        self.cc_same_sound = self.cc_same_sound.max(other.cc_same_sound);
        self.cc_similar = self.cc_similar.max(other.cc_similar);
        self.affricate = self.affricate.max(other.affricate);
        self.consonant_vowel = self.consonant_vowel.max(other.consonant_vowel);
        self.vowel_vowel = self.vowel_vowel.max(other.vowel_vowel);
    }
}

/// Analisa as fronteiras entre palavras de uma sequência.
///
/// Recebe palavras normalizadas/tokenizadas pelo chamador. Cada par adjacente
/// é avaliado isoladamente. A análise atual usa aproximações ortográficas;
/// não representa uma transcrição fonética nem confirma a realização no áudio.
pub fn analyze_words(words: &[String]) -> StructureAnalysis {
    let mut result = StructureAnalysis::default();

    for pair in words.windows(2) {
        let (ending, beginning) = (final_sound(&pair[0]), initial_sound(&pair[1]));

        if matches!(ending, Some("ch" | "j")) && ending == beginning {
            result.affricate = 1;
            continue;
        }

        if let (Some(a), Some(b)) = (ending, beginning) {
            if a == b {
                if pair[0].chars().last() == pair[1].chars().next() {
                    result.cc_identical = 1;
                } else {
                    result.cc_same_sound = 1;
                }
            } else if similar(a, b) {
                result.cc_similar = 1;
            }
        }

        if !ends_vowel(&pair[0]) && starts_vowel(&pair[1]) {
            result.consonant_vowel = 1;
        } else if ends_vowel(&pair[0]) && starts_vowel(&pair[1]) {
            result.vowel_vowel = 1;
        }
    }

    result
}

fn starts_vowel(word: &str) -> bool {
    if [
        "one",
        "once",
        "ones",
        "university",
        "universal",
        "unique",
        "unit",
        "user",
        "usual",
        "europe",
        "european",
        "eulogy",
        "ewe",
    ]
    .contains(&word)
    {
        return false;
    }
    if ["hour", "honest", "honor", "heir"]
        .iter()
        .any(|prefix| word.starts_with(prefix))
    {
        return true;
    }
    word.chars()
        .next()
        .map(|c| "aeiou".contains(c))
        .unwrap_or(false)
}

fn ends_vowel(word: &str) -> bool {
    if [
        "a", "the", "he", "she", "we", "me", "be", "do", "go", "no", "so", "to", "too", "two",
        "you", "who", "my", "by", "why", "try", "say", "day", "play", "way", "boy", "toy", "now",
        "how", "new", "few", "blue", "true", "see", "free", "tree", "three", "key", "hi", "though",
        "through", "although", "dough",
    ]
    .contains(&word)
    {
        return true;
    }
    if ["ee", "oo", "ai", "ay", "oy", "oi", "ow", "ew", "ue", "ie"]
        .iter()
        .any(|ending| word.ends_with(ending))
    {
        return true;
    }
    if word.ends_with('e') {
        return false;
    }
    word.chars()
        .last()
        .map(|c| "aiouy".contains(c))
        .unwrap_or(false)
}

fn final_sound(word: &str) -> Option<&'static str> {
    let sound = match word {
        "cheese" | "please" | "these" | "those" => "z",
        "breathe" | "clothe" | "with" => "th_voiced",
        "enough" | "rough" | "tough" | "laugh" | "cough" => "f",
        "each" | "which" | "much" => "ch",
        "orange" | "large" => "j",
        _ => "",
    };
    if !sound.is_empty() {
        return Some(sound);
    }
    if word.ends_with("tch") || word.ends_with("ch") {
        return Some("ch");
    }
    if word.ends_with("dge") || word.ends_with("ge") {
        return Some("j");
    }
    if word.ends_with("ck") || word.ends_with('k') {
        return Some("k");
    }
    if word.ends_with("ph") {
        return Some("f");
    }
    if word.ends_with("sh") {
        return Some("sh");
    }
    if word.ends_with("th") {
        return Some(if ["with", "breathe", "clothe"].contains(&word) {
            "th_voiced"
        } else {
            "th_voiceless"
        });
    }
    if word.ends_with("ng") {
        return Some("ng");
    }
    if word.ends_with("ce") {
        return Some("s");
    }
    if word.ends_with("te") {
        return Some("t");
    }
    match word.chars().last()? {
        'b' => "b",
        'c' => "c",
        'd' => "d",
        'f' => "f",
        'g' => "g",
        'k' => "k",
        'l' => "l",
        'm' => "m",
        'n' => "n",
        'p' => "p",
        'r' => "r",
        's' => "s",
        't' => "t",
        'v' => "v",
        'z' => "z",
        _ => return None,
    }
    .into()
}

fn initial_sound(word: &str) -> Option<&'static str> {
    if ["hour", "honest", "honor", "heir"]
        .iter()
        .any(|prefix| word.starts_with(prefix))
    {
        return None;
    }
    if ["one", "once", "university", "unique", "user", "european"].contains(&word) {
        return Some("y_or_w");
    }
    if word.starts_with("ch") {
        return Some("ch");
    }
    if word.starts_with("sh") {
        return Some("sh");
    }
    if word.starts_with("th") {
        return Some(
            if [
                "the", "this", "that", "these", "those", "they", "them", "there", "then", "though",
                "than",
            ]
            .contains(&word)
            {
                "th_voiced"
            } else {
                "th_voiceless"
            },
        );
    }
    if word.starts_with("ph") {
        return Some("f");
    }
    if ["ce", "ci", "cy"]
        .iter()
        .any(|prefix| word.starts_with(prefix))
    {
        return Some("s");
    }
    if word.starts_with('c') {
        return Some("k");
    }
    if ["ge", "gi", "gy"]
        .iter()
        .any(|prefix| word.starts_with(prefix))
    {
        return Some("j");
    }
    if word.starts_with('g') {
        return Some("g");
    }
    if word.starts_with('k') {
        return Some("k");
    }
    match word.chars().next()? {
        'b' => "b",
        'c' => "c",
        'd' => "d",
        'f' => "f",
        'g' => "g",
        'h' => "h",
        'j' => "j",
        'k' => "k",
        'l' => "l",
        'm' => "m",
        'n' => "n",
        'p' => "p",
        'q' => "q",
        'r' => "r",
        's' => "s",
        't' => "t",
        'v' => "v",
        'w' => "w",
        'x' => "x",
        'z' => "z",
        _ => return None,
    }
    .into()
}

fn similar(a: &str, b: &str) -> bool {
    [
        ("s", "z"),
        ("th_voiced", "th_voiceless"),
        ("d", "t"),
        ("k", "g"),
        ("p", "b"),
        ("f", "v"),
    ]
    .iter()
    .any(|(x, y)| (a == *x && b == *y) || (a == *y && b == *x))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn words(text: &str) -> Vec<String> {
        text.split_whitespace()
            .map(str::to_ascii_lowercase)
            .collect()
    }

    #[test]
    fn analyzes_identical_consonant_contact() {
        assert_eq!(analyze_words(&words("best time")).cc_identical, 1);
    }

    #[test]
    fn analyzes_same_sound_with_different_spelling() {
        assert_eq!(analyze_words(&words("laugh funny")).cc_same_sound, 1);
    }

    #[test]
    fn analyzes_similar_consonants() {
        assert_eq!(analyze_words(&words("used to")).cc_similar, 1);
    }

    #[test]
    fn analyzes_affricate_contact() {
        assert_eq!(analyze_words(&words("watch Charlie")).affricate, 1);
    }

    #[test]
    fn analyzes_consonant_vowel_contact() {
        assert_eq!(analyze_words(&words("take it")).consonant_vowel, 1);
    }

    #[test]
    fn analyzes_vowel_vowel_contact() {
        assert_eq!(analyze_words(&words("go out")).vowel_vowel, 1);
    }

    #[test]
    fn analyzes_all_adjacent_word_boundaries() {
        let result = analyze_words(&words("best time go out"));
        assert_eq!(result.cc_identical, 1);
        assert_eq!(result.vowel_vowel, 1);
    }

    #[test]
    fn one_word_has_no_boundaries() {
        assert_eq!(analyze_words(&words("hello")), StructureAnalysis::default());
    }

    #[test]
    fn empty_input_has_no_boundaries() {
        assert_eq!(analyze_words(&[]), StructureAnalysis::default());
    }

    #[test]
    fn merges_categories_without_double_counting() {
        let mut a = StructureAnalysis {
            cc_identical: 1,
            ..Default::default()
        };
        a.merge(StructureAnalysis {
            cc_identical: 1,
            vowel_vowel: 1,
            ..Default::default()
        });
        assert_eq!(a.count(), 2);
    }
}
