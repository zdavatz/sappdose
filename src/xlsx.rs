//! Liest die Wirkstoffübersicht (XLSX). Die Zellwerte kommen über calamine;
//! Markierungen (gelb hinterlegte Zellen = offene Punkte) und Hyperlinks liest
//! calamine nicht, dafür werden styles.xml und das Tabellenblatt selbst gelesen.

use anyhow::{Context, Result, anyhow, bail};
use calamine::{Data, Reader, Xlsx, open_workbook};
use quick_xml::Reader as XmlReader;
use quick_xml::events::{BytesStart, Event};
use std::collections::{HashMap, HashSet};
use std::io::Read;
use std::path::Path;

/// Die fachlichen Felder einer Zeile. Die Reihenfolge der Spalten in der
/// XLSX-Datei ist egal, zugeordnet wird über die Spaltenüberschrift.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash)]
pub enum Feld {
    Wirkstoff,
    AtcCode,
    EmpfehlungMonographie,
    Kurzempfehlung,
    Indikation,
    Applikationsart,
    TdTrim1,
    TdTrim2,
    TdTrim3,
    Stillzeit,
    Peripartal,
    Bemerkung,
    MonographieLink,
    StabileId,
    TitelMonographie,
    LetztesUpdate,
}

impl Feld {
    pub const ALLE: [Feld; 16] = [
        Feld::Wirkstoff,
        Feld::AtcCode,
        Feld::EmpfehlungMonographie,
        Feld::Kurzempfehlung,
        Feld::Indikation,
        Feld::Applikationsart,
        Feld::TdTrim1,
        Feld::TdTrim2,
        Feld::TdTrim3,
        Feld::Stillzeit,
        Feld::Peripartal,
        Feld::Bemerkung,
        Feld::MonographieLink,
        Feld::StabileId,
        Feld::TitelMonographie,
        Feld::LetztesUpdate,
    ];

    /// Spaltenname in der SQLite-Datenbank.
    pub fn spalte(self) -> &'static str {
        match self {
            Feld::Wirkstoff => "wirkstoff",
            Feld::AtcCode => "atc_code",
            Feld::EmpfehlungMonographie => "empfehlung_monographie",
            Feld::Kurzempfehlung => "kurzempfehlung",
            Feld::Indikation => "indikation",
            Feld::Applikationsart => "applikationsart",
            Feld::TdTrim1 => "td_trim1",
            Feld::TdTrim2 => "td_trim2",
            Feld::TdTrim3 => "td_trim3",
            Feld::Stillzeit => "stillzeit",
            Feld::Peripartal => "peripartal",
            Feld::Bemerkung => "bemerkung",
            Feld::MonographieLink => "monographie_link",
            Feld::StabileId => "stabile_id",
            Feld::TitelMonographie => "titel_monographie",
            Feld::LetztesUpdate => "letztes_update",
        }
    }

    /// Ordnet eine Spaltenüberschrift einem Feld zu. Erkannt werden die
    /// Überschriften der Datei vom 24.11.2026 und die für die
    /// künftige Datei angekündigten (z.B. «Tagesdosis 1. Trimenon»,
    /// «SAPP-Kurzempfehlung», «Monographielink»).
    pub fn aus_ueberschrift(text: &str) -> Option<Feld> {
        let t = normalisiere(text);
        let hat = |s: &str| t.contains(s);
        let trim = hat("trim");
        Some(if hat("link") {
            Feld::MonographieLink
        } else if t.starts_with("stabile id") || t == "id" {
            Feld::StabileId
        } else if hat("titel") && hat("monographie") {
            Feld::TitelMonographie
        } else if hat("update") {
            Feld::LetztesUpdate
        } else if t.starts_with("atc") {
            Feld::AtcCode
        } else if hat("kurzempfehlung") || (hat("empfehlung") && hat("sappdose")) {
            Feld::Kurzempfehlung
        } else if hat("empfehlung") && hat("monographie") {
            Feld::EmpfehlungMonographie
        } else if t.starts_with("indikation") {
            Feld::Indikation
        } else if hat("applikation") {
            Feld::Applikationsart
        } else if trim && hat("1") {
            Feld::TdTrim1
        } else if trim && hat("2") {
            Feld::TdTrim2
        } else if trim && hat("3") {
            Feld::TdTrim3
        } else if hat("stillzeit") {
            Feld::Stillzeit
        } else if hat("peripartal") {
            Feld::Peripartal
        } else if t.starts_with("bemerkung") {
            Feld::Bemerkung
        } else if t == "wirkstoff" || t.starts_with("wirkstoff") {
            Feld::Wirkstoff
        } else {
            return None;
        })
    }
}

fn normalisiere(s: &str) -> String {
    s.to_lowercase().split_whitespace().collect::<Vec<_>>().join(" ")
}

/// Eine Datenzeile der Tabelle.
#[derive(Debug, Default, Clone)]
pub struct Zeile {
    /// Zeilennummer wie in Excel (1 = Überschrift).
    pub nr: u32,
    pub werte: HashMap<Feld, String>,
    /// Felder, deren Zelle gelb markiert ist (offene Punkte).
    pub markiert: Vec<Feld>,
    /// Hyperlinks in Zellen, je Feld.
    pub links: Vec<(Feld, String)>,
    /// Spalten mit unbekannter Überschrift: (Überschrift, Wert).
    pub zusatz: Vec<(String, String)>,
}

pub struct Tabelle {
    pub blatt: String,
    pub ueberschriften: Vec<(String, Option<Feld>)>,
    pub zeilen: Vec<Zeile>,
}

pub fn lies(pfad: &Path) -> Result<Tabelle> {
    let mut wb: Xlsx<_> = open_workbook(pfad).with_context(|| format!("{} öffnen", pfad.display()))?;
    let blatt = wb.sheet_names().first().cloned().ok_or_else(|| anyhow!("keine Tabellenblätter"))?;
    let range = wb.worksheet_range(&blatt).context("Tabellenblatt lesen")?;
    let (r0, c0) = range.start().ok_or_else(|| anyhow!("Tabellenblatt ist leer"))?;
    let extra = lies_markierungen(pfad)?;

    let mut zeilen_iter = range.rows();
    let kopf = zeilen_iter.next().ok_or_else(|| anyhow!("keine Überschriftszeile"))?;
    let ueberschriften: Vec<(String, Option<Feld>)> = kopf
        .iter()
        .map(|d| {
            let t = text(d);
            let f = Feld::aus_ueberschrift(&t);
            (t, f)
        })
        .collect();
    let mut gesehen = HashSet::new();
    for (t, f) in &ueberschriften {
        if let Some(f) = f {
            if !gesehen.insert(*f) {
                bail!("Spalte «{t}» ist doppelt einem Feld ({}) zugeordnet", f.spalte());
            }
        }
    }
    if !gesehen.contains(&Feld::Wirkstoff) {
        bail!("keine Spalte «Wirkstoff» gefunden");
    }

    let mut zeilen = Vec::new();
    for (i, reihe) in zeilen_iter.enumerate() {
        let zeile_abs = r0 + 1 + i as u32; // 0-basiert
        let mut z = Zeile { nr: zeile_abs + 1, ..Default::default() };
        for (j, d) in reihe.iter().enumerate() {
            let col_abs = c0 + j as u32;
            let wert = text(d);
            let (ueberschrift, feld) = match ueberschriften.get(j) {
                Some(u) => u,
                None => continue,
            };
            let pos = (zeile_abs, col_abs);
            match feld {
                Some(f) => {
                    if extra.markiert.contains(&pos) {
                        z.markiert.push(*f);
                    }
                    if let Some(url) = extra.links.get(&pos) {
                        z.links.push((*f, url.clone()));
                    }
                    if !wert.is_empty() {
                        z.werte.insert(*f, wert);
                    }
                }
                None if !wert.is_empty() => z.zusatz.push((ueberschrift.clone(), wert)),
                None => {}
            }
        }
        if z.werte.is_empty() && z.zusatz.is_empty() {
            continue; // leere Zeile
        }
        zeilen.push(z);
    }
    Ok(Tabelle { blatt, ueberschriften, zeilen })
}

fn text(d: &Data) -> String {
    let s = match d {
        Data::Empty => String::new(),
        Data::String(s) => s.clone(),
        other => other.to_string(),
    };
    // Excel-Zeilenumbrüche vereinheitlichen, Ränder abschneiden.
    s.replace("\r\n", "\n").trim().to_string()
}

#[derive(Default)]
struct Markierungen {
    markiert: HashSet<(u32, u32)>,
    links: HashMap<(u32, u32), String>,
}

fn zip_text(zip: &mut zip::ZipArchive<std::fs::File>, name: &str) -> Result<Option<String>> {
    let mut f = match zip.by_name(name) {
        Ok(f) => f,
        Err(zip::result::ZipError::FileNotFound) => return Ok(None),
        Err(e) => return Err(e.into()),
    };
    let mut s = String::new();
    f.read_to_string(&mut s)?;
    Ok(Some(s))
}

fn attr(e: &BytesStart, name: &[u8]) -> Option<String> {
    e.attributes().with_checks(false).flatten().find(|a| a.key.as_ref() == name).map(|a| {
        String::from_utf8_lossy(&a.value)
            .replace("&lt;", "<")
            .replace("&gt;", ">")
            .replace("&quot;", "\"")
            .replace("&apos;", "'")
            .replace("&amp;", "&")
    })
}

/// Liefert alle Start-/Leer-Elemente eines XML-Dokuments der Reihe nach,
/// zusammen mit dem Hinweis, ob ein Element endet.
fn xml_elemente(xml: &str, mut f: impl FnMut(XmlEreignis)) -> Result<()> {
    let mut r = XmlReader::from_str(xml);
    loop {
        match r.read_event()? {
            Event::Start(e) => f(XmlEreignis::Start(&e)),
            Event::Empty(e) => {
                f(XmlEreignis::Start(&e));
                f(XmlEreignis::Ende(e.local_name().as_ref().to_vec()));
            }
            Event::End(e) => f(XmlEreignis::Ende(e.local_name().as_ref().to_vec())),
            Event::Eof => break,
            _ => {}
        }
    }
    Ok(())
}

enum XmlEreignis<'a> {
    Start(&'a BytesStart<'a>),
    Ende(Vec<u8>),
}

fn ist_gelb(fg: &BytesStart) -> bool {
    if let Some(rgb) = attr(fg, b"rgb") {
        return rgb.to_uppercase().ends_with("FFFF00");
    }
    // Index 5 und 13 sind in der Standardpalette Gelb.
    matches!(attr(fg, b"indexed").as_deref(), Some("5") | Some("13"))
}

/// Pfad des ersten Tabellenblatts im Archiv (über workbook.xml und dessen rels).
fn erstes_blatt(zip: &mut zip::ZipArchive<std::fs::File>) -> Result<String> {
    let wb = zip_text(zip, "xl/workbook.xml")?.ok_or_else(|| anyhow!("xl/workbook.xml fehlt"))?;
    let mut rid = None;
    xml_elemente(&wb, |ev| {
        if let XmlEreignis::Start(e) = ev {
            if rid.is_none() && e.local_name().as_ref() == b"sheet" {
                rid = attr(e, b"r:id");
            }
        }
    })?;
    let rid = rid.ok_or_else(|| anyhow!("kein Tabellenblatt in workbook.xml"))?;
    let rels = zip_text(zip, "xl/_rels/workbook.xml.rels")?.unwrap_or_default();
    let ziele = rels_ziele(&rels)?;
    let ziel = ziele.get(&rid).ok_or_else(|| anyhow!("Beziehung {rid} fehlt"))?;
    Ok(match ziel.strip_prefix('/') {
        Some(abs) => abs.to_string(),
        None => format!("xl/{ziel}"),
    })
}

fn rels_ziele(xml: &str) -> Result<HashMap<String, String>> {
    let mut m = HashMap::new();
    xml_elemente(xml, |ev| {
        if let XmlEreignis::Start(e) = ev {
            if e.local_name().as_ref() == b"Relationship" {
                if let (Some(id), Some(t)) = (attr(e, b"Id"), attr(e, b"Target")) {
                    m.insert(id, t);
                }
            }
        }
    })?;
    Ok(m)
}

/// "B196" → (195, 1), 0-basiert.
pub fn zellbezug(r: &str) -> Option<(u32, u32)> {
    let r = r.split(':').next()?;
    let buchst: String = r.chars().take_while(|c| c.is_ascii_alphabetic()).collect();
    let zahl: u32 = r[buchst.len()..].parse().ok()?;
    if buchst.is_empty() || zahl == 0 {
        return None;
    }
    let col = buchst.to_ascii_uppercase().bytes().fold(0u32, |a, b| a * 26 + (b - b'A' + 1) as u32);
    Some((zahl - 1, col - 1))
}

fn lies_markierungen(pfad: &Path) -> Result<Markierungen> {
    let mut zip = zip::ZipArchive::new(std::fs::File::open(pfad)?)?;

    // styles.xml: welche Füllungen gelb sind, und welche Zellformate (xf) sie benutzen.
    let styles = zip_text(&mut zip, "xl/styles.xml")?.unwrap_or_default();
    let mut gelbe_fills: Vec<bool> = Vec::new();
    let mut xf_gelb: Vec<bool> = Vec::new();
    let (mut in_fills, mut in_cellxfs, mut solid) = (false, false, false);
    xml_elemente(&styles, |ev| match ev {
        XmlEreignis::Start(e) => match e.local_name().as_ref() {
            b"fills" => in_fills = true,
            b"cellXfs" => in_cellxfs = true,
            b"fill" if in_fills => gelbe_fills.push(false),
            b"patternFill" if in_fills => solid = attr(e, b"patternType").as_deref() == Some("solid"),
            b"fgColor" if in_fills && solid => {
                if let Some(last) = gelbe_fills.last_mut() {
                    *last = ist_gelb(e);
                }
            }
            b"xf" if in_cellxfs => {
                let fill: usize = attr(e, b"fillId").and_then(|s| s.parse().ok()).unwrap_or(0);
                xf_gelb.push(gelbe_fills.get(fill).copied().unwrap_or(false));
            }
            _ => {}
        },
        XmlEreignis::Ende(n) => match n.as_slice() {
            b"fills" => in_fills = false,
            b"cellXfs" => in_cellxfs = false,
            b"patternFill" => solid = false,
            _ => {}
        },
    })?;

    let blatt = erstes_blatt(&mut zip)?;
    let xml = zip_text(&mut zip, &blatt)?.ok_or_else(|| anyhow!("{blatt} fehlt"))?;
    let rels_pfad = match blatt.rsplit_once('/') {
        Some((dir, datei)) => format!("{dir}/_rels/{datei}.rels"),
        None => format!("_rels/{blatt}.rels"),
    };
    let ziele = rels_ziele(&zip_text(&mut zip, &rels_pfad)?.unwrap_or_default())?;

    let mut m = Markierungen::default();
    xml_elemente(&xml, |ev| {
        if let XmlEreignis::Start(e) = ev {
            match e.local_name().as_ref() {
                b"c" => {
                    let s: usize = attr(e, b"s").and_then(|s| s.parse().ok()).unwrap_or(0);
                    if xf_gelb.get(s).copied().unwrap_or(false) {
                        if let Some(pos) = attr(e, b"r").as_deref().and_then(zellbezug) {
                            m.markiert.insert(pos);
                        }
                    }
                }
                b"hyperlink" => {
                    let pos = attr(e, b"ref").as_deref().and_then(zellbezug);
                    let url = attr(e, b"r:id").and_then(|id| ziele.get(&id).cloned()).or_else(|| attr(e, b"location"));
                    if let (Some(pos), Some(url)) = (pos, url) {
                        m.links.insert(pos, url);
                    }
                }
                _ => {}
            }
        }
    })?;
    Ok(m)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn zellbezuege() {
        assert_eq!(zellbezug("A1"), Some((0, 0)));
        assert_eq!(zellbezug("B196"), Some((195, 1)));
        assert_eq!(zellbezug("AA10:AB12"), Some((9, 26)));
        assert_eq!(zellbezug("1"), None);
    }

    #[test]
    fn ueberschriften() {
        use Feld::*;
        let f = Feld::aus_ueberschrift;
        // Datei vom 24.11.2026
        assert_eq!(f("Wirkstoff"), Some(Wirkstoff));
        assert_eq!(f("ATC-Code"), Some(AtcCode));
        assert_eq!(f("Empfehlung gemäss SAPP-Monographie"), Some(EmpfehlungMonographie));
        assert_eq!(f("Empfehlung für SAPPdose"), Some(Kurzempfehlung));
        assert_eq!(f("TD. 1. Trim. (max.)"), Some(TdTrim1));
        assert_eq!(f("TD. 3. Trim. (max.)"), Some(TdTrim3));
        assert_eq!(f("Stillzeit (SZ)"), Some(Stillzeit));
        assert_eq!(f("Peripartal"), Some(Peripartal));
        // für die künftige Datei angekündigt
        assert_eq!(f("Indikation in Schwangerschaft/Stillzeit"), Some(Indikation));
        assert_eq!(f("Tagesdosis 2. Trimenon"), Some(TdTrim2));
        assert_eq!(f("Tagesdosis Stillzeit"), Some(Stillzeit));
        assert_eq!(f("Peripartale Dosierung"), Some(Peripartal));
        assert_eq!(f("SAPP-Kurzempfehlung"), Some(Kurzempfehlung));
        assert_eq!(f("Monographielink"), Some(MonographieLink));
        assert_eq!(f("Bemerkungen"), Some(Bemerkung));
        // Datei vom 05.12.2026
        assert_eq!(f("Stabile ID"), Some(StabileId));
        assert_eq!(f("Titel Monographie"), Some(TitelMonographie));
        assert_eq!(f("letztes Update [Monat/Jahr]"), Some(LetztesUpdate));
        assert_eq!(f("Handelsname"), None);
    }
}
