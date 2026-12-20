use encoding_rs::WINDOWS_1252;
use libxml::{
    parser::{Parser, ParserOptions},
    tree::{Node, NodeType},
};
use regex::Regex;
use rusqlite::{params, Connection, Transaction};
use std::{
    collections::{HashMap, HashSet},
    env, fs,
    path::{Path, PathBuf},
    sync::LazyLock,
    time::Instant,
};
use structure_analysis::{analyze_words, StructureAnalysis};

static BRACKET_RE: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"(?s)\[[^\]]*\]").unwrap());
static PAREN_RE: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"^\s*\([^)]*\)\s*").unwrap());
static CREDIT_LINE_RE: LazyLock<Regex> = LazyLock::new(|| {
    Regex::new(r"(?i)^\s*(?:Written by|Transcribed by|Additional transcribing by|Note)\s*:.*$")
        .unwrap()
});
static SPEAKER_HTML_RE: LazyLock<Regex> =
    LazyLock::new(|| Regex::new(r"^\s*[A-Za-z][A-Za-z0-9 .’'\-]*:\s*").unwrap());
static CREDIT_PREFIX_RE: LazyLock<Regex> = LazyLock::new(|| {
    Regex::new(r"(?i)^(?:Written by|Transcribed by|Additional transcribing by|Teleplay by|Story by|Directed by|Note)\b").unwrap()
});
static TITLE_LINE_RE: LazyLock<Regex> =
    LazyLock::new(|| Regex::new(r"(?i)^(?:OPENING TITLES|CLOSING CREDITS|END)$").unwrap());
static SPEAKER_TEXT_RE: LazyLock<Regex> =
    LazyLock::new(|| Regex::new(r"^[A-Za-z][A-Za-z0-9 .’'\-]*(?:\s+\[[^\]]+\])?:\s{1,}").unwrap());
static TOKEN_RE: LazyLock<Regex> =
    LazyLock::new(|| Regex::new(r"(?i)[a-z]+(?:['’][a-z]+)?").unwrap());
static LINE_BREAK_RE: LazyLock<Regex> =
    LazyLock::new(|| Regex::new(r"\r\n|[\n\r\x0B\x0C\x85\u{2028}\u{2029}]").unwrap());

#[derive(Clone)]
struct Source {
    series: String,
    name: String,
    format: String,
    path: PathBuf,
}
#[derive(Default)]
struct Aggregate {
    occurrences: i64,
    family: i64,
    analysis: StructureAnalysis,
}
fn normalize(b: &[u8]) -> String {
    let b = if b.starts_with(&[0xef, 0xbb, 0xbf]) {
        &b[3..]
    } else {
        b
    };
    match std::str::from_utf8(b) {
        Ok(s) => s.replace('\r', ""),
        Err(_) => WINDOWS_1252.decode(b).0.replace('\r', ""),
    }
}
fn find_body(node: Node) -> Option<Node> {
    if node.get_type() == Some(NodeType::ElementNode)
        && node.get_name().eq_ignore_ascii_case("body")
    {
        return Some(node);
    }
    for child in node.get_child_nodes() {
        if let Some(found) = find_body(child) {
            return Some(found);
        }
    }
    None
}
fn node_text_with_breaks(node: &Node, out: &mut String) {
    for child in node.get_child_nodes() {
        match child.get_type() {
            Some(NodeType::TextNode) | Some(NodeType::CDataSectionNode) => {
                out.push_str(&child.get_content())
            }
            Some(NodeType::ElementNode) => {
                let tag = child.get_name().to_ascii_lowercase();
                if tag == "br" {
                    out.push('\n');
                } else if ["p", "div", "li", "blockquote", "h1", "h2", "h3", "hr"]
                    .contains(&tag.as_str())
                {
                    out.push('\n');
                    node_text_with_breaks(&child, out);
                    out.push('\n');
                } else {
                    node_text_with_breaks(&child, out);
                }
            }
            _ => {}
        }
    }
}
fn html_units(s: &str) -> Vec<String> {
    let parser = Parser::default_html();
    let html = format!("<?xml encoding=\"UTF-8\">{}", s);
    let options = ParserOptions {
        no_net: true,
        ..Default::default()
    };
    let Ok(document) = parser.parse_string_with_options(html, options) else {
        return Vec::new();
    };
    let Some(root) = document.get_root_element() else {
        return Vec::new();
    };
    let Some(body) = find_body(root) else {
        return Vec::new();
    };
    let mut raw = String::new();
    node_text_with_breaks(&body, &mut raw);
    let mut out = Vec::new();
    for line in BRACKET_RE.replace_all(&raw, " ").split('\n') {
        let mut t = line
            .trim()
            .replace("&ndash;", "–")
            .replace("&mdash;", "—")
            .to_string();
        t = BRACKET_RE.replace_all(&t, " ").to_string();
        t = PAREN_RE.replace(&t, "").to_string();
        t = CREDIT_LINE_RE.replace(&t, "").to_string();
        t = SPEAKER_HTML_RE.replace(&t, "").to_string();
        t = t.split_whitespace().collect::<Vec<_>>().join(" ");
        if t.is_empty() || !t.chars().any(|c| c.is_ascii_alphabetic()) {
            continue;
        }
        if CREDIT_PREFIX_RE.is_match(&t) || TITLE_LINE_RE.is_match(&t) {
            continue;
        }
        out.push(t);
    }
    out
}
fn text_units(s: &str) -> Vec<String> {
    let mut out = Vec::new();
    for line in LINE_BREAK_RE.split(s) {
        let mut t = line.trim().to_string();
        if t.is_empty() || t.starts_with('*') || t.starts_with('#') {
            continue;
        }
        t = SPEAKER_TEXT_RE.replace(&t, "").to_string();
        t = BRACKET_RE.replace_all(&t, " ").to_string();
        t = t.split_whitespace().collect::<Vec<_>>().join(" ");
        if !t.is_empty() && t.chars().any(|c| c.is_ascii_alphabetic()) {
            out.push(t);
        }
    }
    out
}
fn tokenize(s: &str) -> Vec<String> {
    let s = s.to_lowercase().replace('’', "'");
    TOKEN_RE
        .find_iter(&s)
        .map(|m| m.as_str().to_string())
        .collect()
}
fn sources(root: &Path) -> Result<Vec<Source>, String> {
    let fd = root.join("v0/series/friends");
    let hd = root.join("v0/series/how");
    if !fd.is_dir() || !hd.is_dir() {
        return Err("Pastas friends/ e how/ não encontradas".into());
    }
    let canon = Regex::new(r"(?i)^\d{4}(?:-\d{4})?\.html$").unwrap();
    let mut out = Vec::new();
    let mut fsx = fs::read_dir(fd)
        .map_err(|e| e.to_string())?
        .filter_map(Result::ok)
        .map(|e| e.path())
        .filter(|p| {
            p.extension()
                .and_then(|x| x.to_str())
                .map(|x| x.eq_ignore_ascii_case("html"))
                .unwrap_or(false)
        })
        .collect::<Vec<_>>();
    fsx.sort();
    for p in fsx {
        let n = p.file_name().unwrap().to_string_lossy().to_string();
        if canon.is_match(&n) {
            out.push(Source {
                series: "Friends".into(),
                name: n,
                format: "html".into(),
                path: p,
            });
        }
    }
    let mut hs = fs::read_dir(hd)
        .map_err(|e| e.to_string())?
        .filter_map(Result::ok)
        .map(|e| e.path())
        .filter(|p| {
            p.file_name()
                .and_then(|x| x.to_str())
                .map(|x| x.ends_with("-annotated.txt"))
                .unwrap_or(false)
        })
        .collect::<Vec<_>>();
    hs.sort();
    for p in hs {
        let n = p.file_name().unwrap().to_string_lossy().to_string();
        out.push(Source {
            series: "How I Met Your Mother".into(),
            name: n,
            format: "txt".into(),
            path: p,
        });
    }
    Ok(out)
}
fn process(tx: &Transaction<'_>, s: &Source) -> Result<(usize, i64, i64), String> {
    let bytes = fs::read(&s.path).map_err(|e| e.to_string())?;
    let content = normalize(&bytes);
    let units = if s.format == "html" {
        html_units(&content)
    } else {
        text_units(&content)
    };
    let (mut tokens, mut windows) = (0i64, 0i64);
    let mut map: HashMap<String, Aggregate> = HashMap::new();
    for u in &units {
        let words = tokenize(u);
        tokens += words.len() as i64;
        for n in 3..=5 {
            if words.len() >= n {
                for w in words.windows(n) {
                    windows += 1;
                    let a = map.entry(w.join(" ")).or_insert_with(|| Aggregate {
                        family: n as i64,
                        ..Default::default()
                    });
                    a.occurrences += 1;
                    a.analysis.merge(analyze_words(w));
                }
            }
        }
    }
    let mut st=tx.prepare_cached("INSERT INTO snapshot(series,structure,occurrences,family,phonetic_cc_identical,phonetic_cc_same_sound,phonetic_cc_similar,phonetic_affricate_exception,phonetic_consonant_vowel,phonetic_vowel_vowel,phonetics) VALUES(?1,?2,?3,?4,?5,?6,?7,?8,?9,?10,?11) ON CONFLICT(series,structure) DO UPDATE SET occurrences=snapshot.occurrences+excluded.occurrences,phonetic_cc_identical=MAX(snapshot.phonetic_cc_identical,excluded.phonetic_cc_identical),phonetic_cc_same_sound=MAX(snapshot.phonetic_cc_same_sound,excluded.phonetic_cc_same_sound),phonetic_cc_similar=MAX(snapshot.phonetic_cc_similar,excluded.phonetic_cc_similar),phonetic_affricate_exception=MAX(snapshot.phonetic_affricate_exception,excluded.phonetic_affricate_exception),phonetic_consonant_vowel=MAX(snapshot.phonetic_consonant_vowel,excluded.phonetic_consonant_vowel),phonetic_vowel_vowel=MAX(snapshot.phonetic_vowel_vowel,excluded.phonetic_vowel_vowel),phonetics=MAX(snapshot.phonetic_cc_identical,excluded.phonetic_cc_identical)+MAX(snapshot.phonetic_cc_same_sound,excluded.phonetic_cc_same_sound)+MAX(snapshot.phonetic_cc_similar,excluded.phonetic_cc_similar)+MAX(snapshot.phonetic_affricate_exception,excluded.phonetic_affricate_exception)+MAX(snapshot.phonetic_consonant_vowel,excluded.phonetic_consonant_vowel)+MAX(snapshot.phonetic_vowel_vowel,excluded.phonetic_vowel_vowel)").map_err(|e|e.to_string())?;
    for (k, a) in &map {
        let f = a.analysis;
        st.execute(params![
            s.series,
            k,
            a.occurrences,
            a.family,
            f.cc_identical,
            f.cc_same_sound,
            f.cc_similar,
            f.affricate,
            f.consonant_vowel,
            f.vowel_vowel,
            f.count()
        ])
        .map_err(|e| e.to_string())?;
    }
    tx.execute("INSERT INTO corpus_sources(series,source,format,dialogue_units,tokens,windows)VALUES(?1,?2,?3,?4,?5,?6)",params![s.series,s.name,s.format,units.len() as i64,tokens,windows]).map_err(|e|e.to_string())?;
    Ok((units.len(), tokens, windows))
}
fn setup(c: &Connection) -> rusqlite::Result<()> {
    let has_view: bool = c.query_row(
        "SELECT EXISTS(SELECT 1 FROM sqlite_master WHERE type='view' AND name='snapshot_global')",
        [],
        |r| r.get(0),
    )?;
    if has_view {
        c.execute_batch("DROP VIEW snapshot_global;")?;
    }
    c.execute_batch("PRAGMA journal_mode=WAL;PRAGMA synchronous=NORMAL;PRAGMA temp_store=MEMORY;PRAGMA cache_size=-262144;PRAGMA mmap_size=536870912;PRAGMA wal_autocheckpoint=0;
CREATE TABLE IF NOT EXISTS snapshot(id INTEGER PRIMARY KEY,series TEXT NOT NULL,structure TEXT NOT NULL,occurrences INTEGER NOT NULL,family INTEGER NOT NULL CHECK(family BETWEEN 3 AND 5),phonetic_cc_identical INTEGER NOT NULL DEFAULT 0,phonetic_cc_same_sound INTEGER NOT NULL DEFAULT 0,phonetic_cc_similar INTEGER NOT NULL DEFAULT 0,phonetic_affricate_exception INTEGER NOT NULL DEFAULT 0,phonetic_consonant_vowel INTEGER NOT NULL DEFAULT 0,phonetic_vowel_vowel INTEGER NOT NULL DEFAULT 0,phonetics INTEGER NOT NULL DEFAULT 0,UNIQUE(series,structure));
DROP INDEX IF EXISTS idx_snapshot_series_family_occurrences;
DROP INDEX IF EXISTS idx_snapshot_series_phonetics;
DROP INDEX IF EXISTS idx_snapshot_structure;
DROP INDEX IF EXISTS idx_global_occurrences;
DROP INDEX IF EXISTS idx_global_phonetics_occurrences;
CREATE TABLE IF NOT EXISTS corpus_sources(id INTEGER PRIMARY KEY,series TEXT NOT NULL,source TEXT NOT NULL,format TEXT NOT NULL,dialogue_units INTEGER NOT NULL DEFAULT 0,tokens INTEGER NOT NULL DEFAULT 0,windows INTEGER NOT NULL DEFAULT 0,UNIQUE(series,source));
CREATE TABLE IF NOT EXISTS snapshot_global(structure TEXT PRIMARY KEY,occurrences INTEGER NOT NULL,family INTEGER NOT NULL,phonetic_cc_identical INTEGER NOT NULL,phonetic_cc_same_sound INTEGER NOT NULL,phonetic_cc_similar INTEGER NOT NULL,phonetic_affricate_exception INTEGER NOT NULL,phonetic_consonant_vowel INTEGER NOT NULL,phonetic_vowel_vowel INTEGER NOT NULL,phonetics INTEGER NOT NULL);")?;
    Ok(())
}
fn main() -> Result<(), Box<dyn std::error::Error>> {
    let root = Path::new(env!("CARGO_MANIFEST_DIR")).parent().unwrap();
    let dir = Path::new(env!("CARGO_MANIFEST_DIR")).join("data");
    fs::create_dir_all(&dir)?;
    let db = dir.join("series.sqlite");
    let mut c = Connection::open(&db)?;
    setup(&c)?;
    let args: Vec<String> = env::args().collect();
    if args.iter().any(|x| x == "--reset") {
        let tx = c.transaction()?;
        tx.execute(
            "DELETE FROM snapshot WHERE series IN('Friends','How I Met Your Mother')",
            [],
        )?;
        tx.execute(
            "DELETE FROM corpus_sources WHERE series IN('Friends','How I Met Your Mother')",
            [],
        )?;
        tx.execute("DELETE FROM snapshot_global", [])?;
        tx.commit()?;
        let _ = fs::remove_file(dir.join("processing.ok"));
    }
    let all = sources(root).map_err(|e| format!("Descoberta das fontes: {e}"))?;
    if args.iter().any(|x| x == "--audit") {
        println!("series\tsource\tunits\ttokens\twindows");
        for source in &all {
            let bytes = fs::read(&source.path)?;
            let content = normalize(&bytes);
            let units = if source.format == "html" {
                html_units(&content)
            } else {
                text_units(&content)
            };
            let mut tokens = 0i64;
            let mut windows = 0i64;
            for unit in &units {
                let count = tokenize(unit).len();
                tokens += count as i64;
                for size in 3..=5 {
                    if count >= size {
                        windows += (count - size + 1) as i64;
                    }
                }
            }
            println!(
                "{}\t{}\t{}\t{}\t{}",
                source.series,
                source.name,
                units.len(),
                tokens,
                windows
            );
        }
        return Ok(());
    }
    let expected_sources = all.len();
    let done: HashSet<(String, String)> = c
        .prepare("SELECT series,source FROM corpus_sources")?
        .query_map([], |r| Ok((r.get(0)?, r.get(1)?)))?
        .collect::<Result<_, _>>()?;
    let limit = args
        .iter()
        .find_map(|x| {
            x.strip_prefix("--limit=")
                .and_then(|n| n.parse::<usize>().ok())
        })
        .unwrap_or(0);
    let pending: Vec<_> = all
        .into_iter()
        .filter(|s| !done.contains(&(s.series.clone(), s.name.clone())))
        .take(if limit == 0 { usize::MAX } else { limit })
        .collect();
    println!(
        "HARD ENGLISH — RUST / SQLITE\nDatabase: {}\nRegistered sources: {}; pending: {}",
        db.display(),
        done.len(),
        pending.len()
    );
    let start = Instant::now();
    for (i, s) in pending.iter().enumerate() {
        let tx = c.transaction()?;
        match process(&tx, s) {
            Ok((u, t, w)) => {
                tx.commit()?;
                println!(
                    "[{}/{}] {} / {} units={} tokens={} windows={} elapsed={:.1}s",
                    i + 1,
                    pending.len(),
                    s.series,
                    s.name,
                    u,
                    t,
                    w,
                    start.elapsed().as_secs_f64()
                );
            }
            Err(e) => {
                let _ = tx.rollback();
                return Err(format!("{}: {}", s.name, e).into());
            }
        }
    }
    let completed: i64 = c.query_row(
        "SELECT COUNT(*) FROM corpus_sources WHERE series IN('Friends','How I Met Your Mother')",
        [],
        |r| r.get(0),
    )?;
    if completed == expected_sources as i64 {
        {
            let tx = c.transaction()?;
            tx.execute("DELETE FROM snapshot_global", [])?;
            tx.execute_batch("INSERT INTO snapshot_global(structure,occurrences,family,phonetic_cc_identical,phonetic_cc_same_sound,phonetic_cc_similar,phonetic_affricate_exception,phonetic_consonant_vowel,phonetic_vowel_vowel,phonetics) SELECT structure,SUM(occurrences),MAX(family),MAX(phonetic_cc_identical),MAX(phonetic_cc_same_sound),MAX(phonetic_cc_similar),MAX(phonetic_affricate_exception),MAX(phonetic_consonant_vowel),MAX(phonetic_vowel_vowel),MAX(phonetic_cc_identical)+MAX(phonetic_cc_same_sound)+MAX(phonetic_cc_similar)+MAX(phonetic_affricate_exception)+MAX(phonetic_consonant_vowel)+MAX(phonetic_vowel_vowel) FROM snapshot GROUP BY structure;")?;
            tx.commit()?;
        }
        c.execute_batch("CREATE INDEX IF NOT EXISTS idx_snapshot_series_family_occurrences ON snapshot(series,family,occurrences DESC);CREATE INDEX IF NOT EXISTS idx_snapshot_series_phonetics ON snapshot(series,phonetics DESC);CREATE INDEX IF NOT EXISTS idx_snapshot_structure ON snapshot(structure);CREATE INDEX IF NOT EXISTS idx_global_occurrences ON snapshot_global(occurrences DESC);CREATE INDEX IF NOT EXISTS idx_global_phonetics_occurrences ON snapshot_global(phonetics DESC,occurrences DESC);PRAGMA optimize;PRAGMA wal_checkpoint(TRUNCATE);")?;
        let(u,t,w):(i64,i64,i64)=c.query_row("SELECT COALESCE(SUM(dialogue_units),0),COALESCE(SUM(tokens),0),COALESCE(SUM(windows),0) FROM corpus_sources",[],|r|Ok((r.get(0)?,r.get(1)?,r.get(2)?)))?;
        fs::write(
            dir.join("processing.ok"),
            format!(
                "sources={}\nunits={}\ntokens={}\nwindows={}\n",
                completed, u, t, w
            ),
        )?;
        println!(
            "PROCESSING COMPLETE: sources={} units={} tokens={} windows={} elapsed={:.1}s",
            completed,
            u,
            t,
            w,
            start.elapsed().as_secs_f64()
        );
    } else {
        println!(
            "BATCH COMPLETE: {} / {} sources.",
            completed, expected_sources
        );
    }
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;

    fn words(text: &str) -> Vec<String> {
        tokenize(text)
    }

    #[test]
    fn tokenizes_english_apostrophes() {
        assert_eq!(words("We'll see you"), vec!["we'll", "see", "you"]);
    }

    #[test]
    fn html_parser_extracts_dialogue_from_body() {
        let units = html_units("<html><body><p><b>Rachel</b>: Hello<br>there</p></body></html>");
        assert_eq!(units, vec!["Hello", "there"]);
    }

    #[test]
    fn text_parser_splits_unicode_line_breaks() {
        let units = text_units("Ted: First line\u{2028}Robin: Second line");
        assert_eq!(units, vec!["First line", "Second line"]);
    }
}
