//! SQLite-Datenbank. Jeder Import einer XLSX-Datei wird als eigene Version
//! abgelegt (Tabelle `import`), die Einträge früherer Versionen bleiben
//! erhalten. So ist nachvollziehbar, was sich zwischen zwei Versionen geändert
//! hat (URS 6 «Versionierung», 10 «Audit Trail»). Die Sicht `aktuell` zeigt die
//! jüngste Version.

use crate::xlsx::{Feld, Tabelle};
use anyhow::{Result, bail};
use rusqlite::{Connection, OptionalExtension, params};
use std::collections::HashMap;

pub const SCHEMA: &str = r#"
PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS import (
    id            INTEGER PRIMARY KEY,
    dateiname     TEXT NOT NULL,
    sha256        TEXT NOT NULL,
    blatt         TEXT NOT NULL,
    importiert_am TEXT NOT NULL,          -- RFC 3339, UTC
    importiert_von TEXT,
    kommentar     TEXT,
    anzahl        INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS eintrag (
    id                     INTEGER PRIMARY KEY,
    import_id              INTEGER NOT NULL REFERENCES import(id) ON DELETE CASCADE,
    zeile                  INTEGER NOT NULL, -- Zeilennummer in der XLSX-Datei
    wirkstoff              TEXT NOT NULL,
    atc_code               TEXT,
    empfehlung_monographie TEXT,             -- «Empfehlung gemäss SAPP-Monographie»
    kurzempfehlung         TEXT,             -- «Empfehlung für SAPPdose» / «SAPP-Kurzempfehlung»
    indikation             TEXT,
    applikationsart        TEXT,
    td_trim1               TEXT,             -- Tagesdosis 1. Trimenon (max.)
    td_trim2               TEXT,
    td_trim3               TEXT,
    stillzeit              TEXT,
    peripartal             TEXT,
    bemerkung              TEXT,
    monographie_link       TEXT,
    stabile_id             TEXT,             -- «Stabile ID» (ab Datei vom 05.12.2026)
    titel_monographie      TEXT,
    letztes_update         TEXT,             -- «letztes Update [Monat/Jahr]», z.B. «9.2025»
    offene_punkte          TEXT,             -- gelb markierte Felder, kommagetrennt
    stand                  TEXT              -- Datum der fachlichen Prüfung (JJJJ-MM), aus «… 12.2025» am Textende
);
CREATE INDEX IF NOT EXISTS eintrag_import ON eintrag(import_id);
CREATE INDEX IF NOT EXISTS eintrag_atc ON eintrag(atc_code);

-- Eine Zelle «ATC Code» enthält oft mehrere Codes («N02BE01, N02BE51»)
CREATE TABLE IF NOT EXISTS atc (
    eintrag_id INTEGER NOT NULL REFERENCES eintrag(id) ON DELETE CASCADE,
    code       TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS atc_code ON atc(code);

-- Hyperlinks aus den Zellen (z.B. ATC-Code → pharmavista.ch)
CREATE TABLE IF NOT EXISTS link (
    eintrag_id INTEGER NOT NULL REFERENCES eintrag(id) ON DELETE CASCADE,
    feld       TEXT NOT NULL,
    url        TEXT NOT NULL
);

-- Spalten, deren Überschrift keinem Feld zugeordnet werden konnte
CREATE TABLE IF NOT EXISTS zusatz (
    eintrag_id INTEGER NOT NULL REFERENCES eintrag(id) ON DELETE CASCADE,
    spalte     TEXT NOT NULL,
    wert       TEXT NOT NULL
);

-- Volltextsuche mit Präfixen für Suchvorschläge (URS 3); Umlaute und
-- Akzente werden ignoriert («Paracetamol», «paracétamol»).
CREATE VIRTUAL TABLE IF NOT EXISTS suche USING fts5(
    wirkstoff, atc_code, indikation, applikationsart, kurzempfehlung,
    content = 'eintrag', content_rowid = 'id',
    tokenize = "unicode61 remove_diacritics 2 tokenchars '-.'",
    prefix = '1 2 3'
);

CREATE VIEW IF NOT EXISTS aktuell AS
    SELECT * FROM eintrag WHERE import_id = (SELECT max(id) FROM import);
"#;

pub fn oeffne(pfad: &std::path::Path) -> Result<Connection> {
    let db = Connection::open(pfad)?;
    db.execute_batch(SCHEMA)?;
    // Ältere Datenbanken: neue Spalten nachtragen (bestehende Versionen bleiben unverändert).
    let vorhanden: Vec<String> = db
        .prepare("SELECT name FROM pragma_table_info('eintrag')")?
        .query_map([], |r| r.get(0))?
        .collect::<rusqlite::Result<_>>()?;
    for s in ["stabile_id", "titel_monographie", "letztes_update"] {
        if !vorhanden.iter().any(|v| v == s) {
            db.execute_batch(&format!("ALTER TABLE eintrag ADD COLUMN {s} TEXT"))?;
        }
    }
    Ok(db)
}

pub struct ImportInfo {
    pub dateiname: String,
    pub sha256: String,
    pub von: Option<String>,
    pub kommentar: Option<String>,
}

/// Legt eine neue Version an. Gibt (import_id, anzahl) zurück.
pub fn importiere(db: &mut Connection, t: &Tabelle, info: &ImportInfo, erzwingen: bool) -> Result<(i64, usize)> {
    if !erzwingen {
        let vorhanden: Option<i64> = db
            .query_row("SELECT id FROM import WHERE sha256 = ?1 ORDER BY id DESC LIMIT 1", [&info.sha256], |r| r.get(0))
            .optional()?;
        if let Some(id) = vorhanden {
            bail!("diese Datei ist bereits als Version {id} importiert (mit --erzwingen trotzdem importieren)");
        }
    }
    let tx = db.transaction()?;
    tx.execute(
        "INSERT INTO import (dateiname, sha256, blatt, importiert_am, importiert_von, kommentar, anzahl)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6, 0)",
        params![
            info.dateiname,
            info.sha256,
            t.blatt,
            chrono::Utc::now().to_rfc3339_opts(chrono::SecondsFormat::Secs, true),
            info.von,
            info.kommentar
        ],
    )?;
    let import_id = tx.last_insert_rowid();
    let spalten: Vec<&str> = Feld::ALLE.iter().map(|f| f.spalte()).collect();
    let sql = format!(
        "INSERT INTO eintrag (import_id, zeile, {}, offene_punkte) VALUES (?1, ?2, {}, ?{})",
        spalten.join(", "),
        (0..spalten.len()).map(|i| format!("?{}", i + 3)).collect::<Vec<_>>().join(", "),
        spalten.len() + 3
    );
    let mut anzahl = 0;
    {
        let mut ins = tx.prepare(&sql)?;
        let mut ins_link = tx.prepare("INSERT INTO link (eintrag_id, feld, url) VALUES (?1, ?2, ?3)")?;
        let mut ins_zusatz = tx.prepare("INSERT INTO zusatz (eintrag_id, spalte, wert) VALUES (?1, ?2, ?3)")?;
        let mut ins_atc = tx.prepare("INSERT INTO atc (eintrag_id, code) VALUES (?1, ?2)")?;
        let mut upd_stand = tx.prepare("UPDATE eintrag SET stand = ?1 WHERE id = ?2")?;
        let mut ins_fts = tx.prepare(
            "INSERT INTO suche (rowid, wirkstoff, atc_code, indikation, applikationsart, kurzempfehlung)
             VALUES (?1, ?2, ?3, ?4, ?5, ?6)",
        )?;
        for z in &t.zeilen {
            if !z.werte.contains_key(&Feld::Wirkstoff) {
                eprintln!("Zeile {}: kein Wirkstoff, übersprungen", z.nr);
                continue;
            }
            let mut werte: Vec<Option<&str>> = Feld::ALLE.iter().map(|f| z.werte.get(f).map(String::as_str)).collect();
            // Steht in der Link-Spalte nur Text, aber die Zelle ist verlinkt: den Link nehmen.
            let mono_link = z.links.iter().find(|(f, _)| *f == Feld::MonographieLink).map(|(_, u)| u.as_str());
            let idx_link = Feld::ALLE.iter().position(|f| *f == Feld::MonographieLink).unwrap();
            if let Some(u) = mono_link {
                werte[idx_link] = Some(u);
            }
            let offen = z.markiert.iter().map(|f| f.spalte()).collect::<Vec<_>>().join(",");
            let mut p: Vec<&dyn rusqlite::ToSql> = vec![&import_id, &z.nr];
            for w in &werte {
                p.push(w);
            }
            let offen_opt = (!offen.is_empty()).then_some(offen.as_str());
            p.push(&offen_opt);
            ins.execute(p.as_slice())?;
            let id = tx.last_insert_rowid();
            for (f, url) in &z.links {
                ins_link.execute(params![id, f.spalte(), url])?;
            }
            for (s, w) in &z.zusatz {
                ins_zusatz.execute(params![id, s, w])?;
            }
            let g = |f: Feld| z.werte.get(&f).map(String::as_str);
            ins_fts.execute(params![
                id,
                g(Feld::Wirkstoff),
                g(Feld::AtcCode),
                g(Feld::Indikation),
                g(Feld::Applikationsart),
                g(Feld::Kurzempfehlung)
            ])?;
            if let Some(atc) = z.werte.get(&Feld::AtcCode) {
                for code in atc_codes(atc) {
                    ins_atc.execute(params![id, code])?;
                }
            }
            let stand = z.werte.get(&Feld::LetztesUpdate).and_then(|t| monat_jahr(t)).or_else(|| {
                [Feld::Kurzempfehlung, Feld::EmpfehlungMonographie]
                    .iter()
                    .find_map(|f| z.werte.get(f).and_then(|t| stand_am_ende(t)))
            });
            if let Some(st) = stand {
                upd_stand.execute(params![st, id])?;
            }
            anzahl += 1;
        }
    }
    tx.execute("UPDATE import SET anzahl = ?1 WHERE id = ?2", params![anzahl as i64, import_id])?;
    tx.commit()?;
    Ok((import_id, anzahl))
}

/// «N02BE01, N02BE51; N02AJ13» → einzelne Codes, gross geschrieben.
pub fn atc_codes(s: &str) -> Vec<String> {
    s.split(|c: char| c == ',' || c == ';' || c == '/' || c.is_whitespace())
        .map(|c| c.trim().to_uppercase())
        .filter(|c| ist_atc(c))
        .collect()
}

/// ATC-Code einer Ebene 1–5: A, A01, A01A, A01AB, A01AB09.
fn ist_atc(c: &str) -> bool {
    let b = c.as_bytes();
    let muster: &[fn(u8) -> bool] = &[
        |x| x.is_ascii_uppercase(),
        |x| x.is_ascii_digit(),
        |x| x.is_ascii_digit(),
        |x| x.is_ascii_uppercase(),
        |x| x.is_ascii_uppercase(),
        |x| x.is_ascii_digit(),
        |x| x.is_ascii_digit(),
    ];
    matches!(b.len(), 1 | 3 | 4 | 5 | 7) && b.iter().zip(muster).all(|(x, f)| f(*x))
}

/// Sucht ein Prüfdatum «MM.JJJJ» am Ende eines Textes → «JJJJ-MM».
/// «9.2025» oder «09.2025» (Spalte «letztes Update») → «2025-09».
pub fn monat_jahr(t: &str) -> Option<String> {
    let (mm, jjjj) = t.trim().split_once('.')?;
    let m: u32 = mm.trim().parse().ok()?;
    let j: u32 = jjjj.trim().parse().ok()?;
    ((1..=12).contains(&m) && jjjj.trim().len() == 4 && (2000..2100).contains(&j)).then(|| format!("{j:04}-{m:02}"))
}

pub fn stand_am_ende(t: &str) -> Option<String> {
    let t = t.trim_end().trim_end_matches(|c: char| c == ')' || c == '.' || c.is_whitespace());
    let n = t.len();
    if n < 7 || !t.is_char_boundary(n - 7) {
        return None;
    }
    let (mm, jjjj) = t[n - 7..].split_once('.')?;
    let m: u32 = mm.parse().ok()?;
    let j: u32 = jjjj.parse().ok()?;
    let davor_ok = t[..n - 7].chars().next_back().is_none_or(|c| !c.is_ascii_digit());
    ((1..=12).contains(&m) && (2000..2100).contains(&j) && davor_ok).then(|| format!("{j:04}-{m:02}"))
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn atc() {
        assert_eq!(atc_codes("N02BE01, N02BE51,N02AJ13"), ["N02BE01", "N02BE51", "N02AJ13"]);
        assert_eq!(atc_codes("A04A"), ["A04A"]);
        assert!(atc_codes("prüfen: kein eindeutiger Treffer in Amiko").is_empty());
    }
    #[test]
    fn update() {
        assert_eq!(monat_jahr("9.2025").as_deref(), Some("2025-09"));
        assert_eq!(monat_jahr("12.2024").as_deref(), Some("2024-12"));
        assert_eq!(monat_jahr("10.202"), None);
        assert_eq!(monat_jahr("13.2024"), None);
    }
    #[test]
    fn stand() {
        assert_eq!(stand_am_ende("… bleiben.12.2025").as_deref(), Some("2025-12"));
        assert_eq!(stand_am_ende("nicht zu empfehlen. 09.2025\n").as_deref(), Some("2025-09"));
        assert_eq!(stand_am_ende("max. 4000 mg"), None);
        assert_eq!(stand_am_ende("Dosis 112.2025"), None);
    }
}

pub type Datensatz = HashMap<&'static str, Option<String>>;

pub fn eintraege(db: &Connection, import_id: i64) -> Result<Vec<(i64, i64, Datensatz)>> {
    let spalten: Vec<&'static str> = Feld::ALLE.iter().map(|f| f.spalte()).chain(["offene_punkte", "stand"]).collect();
    let mut st = db.prepare(&format!(
        "SELECT id, zeile, {} FROM eintrag WHERE import_id = ?1 ORDER BY zeile",
        spalten.join(", ")
    ))?;
    let rows = st.query_map([import_id], |r| {
        let mut m = HashMap::new();
        for (i, s) in spalten.iter().enumerate() {
            m.insert(*s, r.get::<_, Option<String>>(i + 2)?);
        }
        Ok((r.get(0)?, r.get(1)?, m))
    })?;
    Ok(rows.collect::<rusqlite::Result<_>>()?)
}

pub fn letzte_imports(db: &Connection, n: usize) -> Result<Vec<(i64, String, String)>> {
    let mut st = db.prepare("SELECT id, dateiname, importiert_am FROM import ORDER BY id DESC LIMIT ?1")?;
    let rows = st.query_map([n as i64], |r| Ok((r.get(0)?, r.get(1)?, r.get(2)?)))?;
    Ok(rows.collect::<rusqlite::Result<_>>()?)
}

/// Suche über Wirkstoff, ATC-Code, Indikation (nur aktuelle Version).
/// Jedes Wort wird als Präfix gesucht, damit schon «parac» trifft.
pub fn suche(db: &Connection, anfrage: &str, limit: usize) -> Result<Vec<(i64, String, Option<String>, Option<String>, Option<String>)>> {
    let woerter: Vec<String> = anfrage
        .split(|c: char| c.is_whitespace() || c == '"' || c == '*')
        .filter(|w| !w.is_empty())
        .map(|w| format!("\"{}\"*", w.replace('"', "")))
        .collect();
    if woerter.is_empty() {
        return Ok(vec![]);
    }
    let mut st = db.prepare(
        "SELECT e.id, e.wirkstoff, e.atc_code, e.indikation, e.applikationsart
         FROM suche JOIN aktuell e ON e.id = suche.rowid
         WHERE suche MATCH ?1
         ORDER BY bm25(suche, 10.0, 5.0, 2.0, 1.0, 0.5), e.wirkstoff
         LIMIT ?2",
    )?;
    let rows = st.query_map(params![woerter.join(" "), limit as i64], |r| {
        Ok((r.get(0)?, r.get(1)?, r.get(2)?, r.get(3)?, r.get(4)?))
    })?;
    Ok(rows.collect::<rusqlite::Result<_>>()?)
}
