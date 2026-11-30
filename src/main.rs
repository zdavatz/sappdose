//! sappdose: Wirkstoffübersicht der SAPP (XLSX) → SQLite.
//!
//!   sappdose import <datei.xlsx> [--db sappdose.sqlite] [--kommentar ..]
//!   sappdose diff   [--db ..] [ALT NEU]      Änderungen zwischen zwei Versionen
//!   sappdose suche  <wörter> [--db ..]       Suche wie auf der Webseite
//!   sappdose json   [--db ..] [-o datei]     aktuelle Version als JSON
//!   sappdose versionen [--db ..]

mod db;
mod xlsx;

use anyhow::{Context, Result, bail};
use clap::{Parser, Subcommand};
use sha2::{Digest, Sha256};
use std::path::PathBuf;

#[derive(Parser)]
#[command(version, about = "SAPPdose: Wirkstoffübersicht (XLSX) → SQLite")]
struct Cli {
    /// SQLite-Datenbank
    #[arg(long, global = true, default_value = "sappdose.sqlite")]
    db: PathBuf,
    #[command(subcommand)]
    befehl: Befehl,
}

#[derive(Subcommand)]
enum Befehl {
    /// XLSX-Datei als neue Version importieren
    Import {
        datei: PathBuf,
        #[arg(long)]
        kommentar: Option<String>,
        /// wer importiert (Audit Trail)
        #[arg(long)]
        von: Option<String>,
        /// auch importieren, wenn dieselbe Datei schon importiert wurde
        #[arg(long)]
        erzwingen: bool,
        /// nur prüfen und berichten, nichts schreiben
        #[arg(long)]
        pruefen: bool,
    },
    /// Änderungen zwischen zwei Versionen (Standard: die beiden letzten)
    Diff { alt: Option<i64>, neu: Option<i64> },
    /// In der aktuellen Version suchen
    Suche {
        #[arg(required = true)]
        woerter: Vec<String>,
        #[arg(long, default_value_t = 20)]
        limit: usize,
    },
    /// Aktuelle Version als JSON ausgeben (für das WordPress-Plugin)
    Json {
        #[arg(short, long)]
        o: Option<PathBuf>,
    },
    /// Importierte Versionen auflisten
    Versionen,
}

fn main() -> Result<()> {
    let cli = Cli::parse();
    match cli.befehl {
        Befehl::Import { datei, kommentar, von, erzwingen, pruefen } => {
            let bytes = std::fs::read(&datei).with_context(|| format!("{} lesen", datei.display()))?;
            let sha256 = hex(&Sha256::digest(&bytes));
            let t = xlsx::lies(&datei)?;
            bericht(&t);
            if pruefen {
                return Ok(());
            }
            let mut con = db::oeffne(&cli.db)?;
            let info = db::ImportInfo {
                dateiname: datei.file_name().map(|s| s.to_string_lossy().into_owned()).unwrap_or_default(),
                sha256,
                von,
                kommentar,
            };
            let (id, n) = db::importiere(&mut con, &t, &info, erzwingen)?;
            println!("Version {id}: {n} Einträge nach {} geschrieben", cli.db.display());
        }
        Befehl::Diff { alt, neu } => {
            let con = db::oeffne(&cli.db)?;
            let (alt, neu) = match (alt, neu) {
                (Some(a), Some(n)) => (a, n),
                (None, None) => {
                    let l = db::letzte_imports(&con, 2)?;
                    if l.len() < 2 {
                        bail!("für einen Vergleich braucht es mindestens zwei Versionen");
                    }
                    (l[1].0, l[0].0)
                }
                _ => bail!("entweder keine oder beide Versionen angeben"),
            };
            diff(&con, alt, neu)?;
        }
        Befehl::Suche { woerter, limit } => {
            let con = db::oeffne(&cli.db)?;
            for (id, w, atc, ind, appl) in db::suche(&con, &woerter.join(" "), limit)? {
                println!(
                    "{id:>5}  {w}  [{}]  {}  ({})",
                    atc.unwrap_or_default(),
                    ind.unwrap_or_default().replace('\n', " "),
                    appl.unwrap_or_default()
                );
            }
        }
        Befehl::Json { o } => {
            let con = db::oeffne(&cli.db)?;
            let l = db::letzte_imports(&con, 1)?;
            let Some((id, datei, am)) = l.into_iter().next() else { bail!("noch nichts importiert") };
            let eintraege: Vec<serde_json::Value> = db::eintraege(&con, id)?
                .into_iter()
                .map(|(eid, zeile, m)| {
                    let mut o = serde_json::Map::new();
                    o.insert("id".into(), eid.into());
                    o.insert("zeile".into(), zeile.into());
                    for f in xlsx::Feld::ALLE.iter().map(|f| f.spalte()).chain(["offene_punkte", "stand"]) {
                        o.insert(f.into(), m[f].clone().map(Into::into).unwrap_or(serde_json::Value::Null));
                    }
                    serde_json::Value::Object(o)
                })
                .collect();
            let doc = serde_json::json!({
                "version": id, "datei": datei, "importiert_am": am, "eintraege": eintraege
            });
            let s = serde_json::to_string_pretty(&doc)?;
            match o {
                Some(p) => std::fs::write(&p, s)?,
                None => println!("{s}"),
            }
        }
        Befehl::Versionen => {
            let con = db::oeffne(&cli.db)?;
            let mut st = con.prepare(
                "SELECT id, importiert_am, dateiname, anzahl, coalesce(importiert_von,''), coalesce(kommentar,''),
                        (SELECT count(*) FROM eintrag e WHERE e.import_id = import.id AND offene_punkte IS NOT NULL)
                 FROM import ORDER BY id",
            )?;
            let mut rows = st.query([])?;
            while let Some(r) = rows.next()? {
                println!(
                    "{:>3}  {}  {}  {} Einträge, {} mit offenen Punkten  {} {}",
                    r.get::<_, i64>(0)?,
                    r.get::<_, String>(1)?,
                    r.get::<_, String>(2)?,
                    r.get::<_, i64>(3)?,
                    r.get::<_, i64>(6)?,
                    r.get::<_, String>(4)?,
                    r.get::<_, String>(5)?
                );
            }
        }
    }
    Ok(())
}

fn hex(b: &[u8]) -> String {
    b.iter().map(|x| format!("{x:02x}")).collect()
}

fn bericht(t: &xlsx::Tabelle) {
    eprintln!("Blatt «{}», {} Datenzeilen", t.blatt, t.zeilen.len());
    for (u, f) in &t.ueberschriften {
        match f {
            Some(f) => eprintln!("  {:<45} → {}", u.replace('\n', " "), f.spalte()),
            None if u.is_empty() => {}
            None => eprintln!("  {:<45} → (unbekannt, in Tabelle zusatz)", u.replace('\n', " ")),
        }
    }
    let gefunden: Vec<_> = t.ueberschriften.iter().filter_map(|(_, f)| *f).collect();
    let fehlen: Vec<_> = xlsx::Feld::ALLE.iter().filter(|f| !gefunden.contains(f)).map(|f| f.spalte()).collect();
    if !fehlen.is_empty() {
        eprintln!("  fehlende Spalten: {}", fehlen.join(", "));
    }
    let markiert = t.zeilen.iter().filter(|z| !z.markiert.is_empty()).count();
    let ohne = t.zeilen.iter().filter(|z| !z.werte.contains_key(&xlsx::Feld::Wirkstoff)).count();
    eprintln!("  {markiert} Zeilen mit gelb markierten Zellen (offene Punkte), {ohne} Zeilen ohne Wirkstoff");
}

/// Schlüssel eines Eintrags über Versionen hinweg: Wirkstoff, Indikation,
/// Applikationsart (ohne Gross/Klein), bei Gleichheit fortlaufend nummeriert.
fn schluessel(m: &db::Datensatz) -> String {
    let g = |k: &str| m[k].clone().unwrap_or_default().to_lowercase().split_whitespace().collect::<Vec<_>>().join(" ");
    format!("{} | {} | {}", g("wirkstoff"), g("indikation"), g("applikationsart"))
}

fn nach_schluessel(v: Vec<(i64, i64, db::Datensatz)>) -> Vec<(String, db::Datensatz)> {
    let mut zaehler = std::collections::HashMap::<String, usize>::new();
    v.into_iter()
        .map(|(_, _, m)| {
            let k = schluessel(&m);
            let n = zaehler.entry(k.clone()).or_default();
            *n += 1;
            (if *n > 1 { format!("{k} #{n}") } else { k }, m)
        })
        .collect()
}

fn diff(con: &rusqlite::Connection, alt: i64, neu: i64) -> Result<()> {
    let a = nach_schluessel(db::eintraege(con, alt)?);
    let n = nach_schluessel(db::eintraege(con, neu)?);
    let am: std::collections::HashMap<_, _> = a.iter().map(|(k, m)| (k.as_str(), m)).collect();
    let nm: std::collections::HashMap<_, _> = n.iter().map(|(k, m)| (k.as_str(), m)).collect();
    println!("Version {alt} → {neu}");
    let (mut neu_n, mut weg_n, mut geaendert_n) = (0, 0, 0);
    for (k, m) in &n {
        match am.get(k.as_str()) {
            None => {
                neu_n += 1;
                println!("+ {k}");
            }
            Some(alt_m) => {
                let mut zeilen = vec![];
                for f in xlsx::Feld::ALLE.iter().map(|f| f.spalte()).chain(["offene_punkte", "stand"]) {
                    if alt_m[f] != m[f] {
                        zeilen.push(format!(
                            "    {f}: «{}» → «{}»",
                            alt_m[f].as_deref().unwrap_or(""),
                            m[f].as_deref().unwrap_or("")
                        ));
                    }
                }
                if !zeilen.is_empty() {
                    geaendert_n += 1;
                    println!("~ {k}");
                    for z in zeilen {
                        println!("{z}");
                    }
                }
            }
        }
    }
    for (k, _) in &a {
        if !nm.contains_key(k.as_str()) {
            weg_n += 1;
            println!("- {k}");
        }
    }
    println!("{neu_n} neu, {weg_n} entfernt, {geaendert_n} geändert");
    Ok(())
}
