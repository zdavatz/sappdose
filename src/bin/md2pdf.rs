//! md2pdf: einfaches Markdown (Überschriften, Absätze, Listen, Aufgaben,
//! Tabellen, fett/kursiv, Links) als A4-PDF, mit Liberation Sans.
//! `<!-- seitenumbruch -->` erzwingt eine neue Seite.
//!
//!   md2pdf VORSCHLAG.md VORSCHLAG.pdf [--schriften /usr/share/fonts/liberation-fonts]

use anyhow::{Context, Result, anyhow};
use genpdf::elements::{Break, CellDecorator, OrderedList, PageBreak, Paragraph, TableLayout, UnorderedList};
use genpdf::style::{Color, Style};
use genpdf::{Alignment, Element, Mm, Position, render};
use pulldown_cmark::{Event, HeadingLevel, Options, Parser, Tag, TagEnd};

const BLAU: Color = Color::Rgb(0x1f, 0x4e, 0x78);

fn main() -> Result<()> {
    let args: Vec<String> = std::env::args().skip(1).collect();
    let mut pos = vec![];
    let mut schriften = "/usr/share/fonts/liberation-fonts".to_string();
    let mut it = args.into_iter();
    while let Some(a) = it.next() {
        match a.strip_prefix("--schriften") {
            Some("") => schriften = it.next().ok_or_else(|| anyhow!("--schriften braucht einen Ordner"))?,
            Some(v) => schriften = v.trim_start_matches('=').to_string(),
            None => pos.push(a),
        }
    }
    let [ein, aus] = pos.as_slice() else {
        return Err(anyhow!("Aufruf: md2pdf <ein.md> <aus.pdf> [--schriften <ordner>]"));
    };
    let md = std::fs::read_to_string(ein).with_context(|| format!("{ein} lesen"))?;
    let familie = genpdf::fonts::from_files(&schriften, "LiberationSans", None)
        .with_context(|| format!("Schrift LiberationSans in {schriften}"))?;

    let mut doc = genpdf::Document::new(familie);
    doc.set_font_size(10);
    doc.set_line_spacing(1.25);
    let mut deko = genpdf::SimplePageDecorator::new();
    deko.set_margins(18);
    deko.set_header(|seite| {
        let mut p = Paragraph::default();
        if seite > 1 {
            p.push_styled(format!("{seite}"), Style::new().with_font_size(8).with_color(Color::Greyscale(120)));
        }
        p.aligned(Alignment::Right)
    });
    doc.set_page_decorator(deko);

    let mut titel = None;
    for b in bloecke(&md) {
        match b {
            Block::Ueberschrift(1, t) => {
                let text: String = t.iter().map(|(s, _)| s.as_str()).collect();
                titel.get_or_insert(text);
                doc.push(absatz(&t, Style::new().bold().with_font_size(20).with_color(BLAU)));
                doc.push(Break::new(0.6));
            }
            Block::Ueberschrift(_, t) => {
                doc.push(Break::new(0.8));
                doc.push(absatz(&t, Style::new().bold().with_font_size(14).with_color(BLAU)));
                doc.push(Break::new(0.3));
            }
            Block::Absatz(t) => {
                doc.push(absatz(&t, Style::new()));
                doc.push(Break::new(0.5));
            }
            Block::Liste { start, punkte } => {
                match start {
                    Some(_) => {
                        let mut l = OrderedList::new();
                        for p in punkte {
                            l.push(absatz(&p, Style::new()).padded((0, 0, 1, 0)));
                        }
                        doc.push(l);
                    }
                    None => {
                        let mut l = UnorderedList::new();
                        for p in punkte {
                            l.push(absatz(&p, Style::new()).padded((0, 0, 1, 0)));
                        }
                        doc.push(l);
                    }
                }
                doc.push(Break::new(0.4));
            }
            Block::Seitenumbruch => doc.push(PageBreak::new()),
            Block::Tabelle(zeilen) => {
                doc.push(tabelle(zeilen)?);
                doc.push(Break::new(0.5));
            }
        }
    }
    if let Some(t) = titel {
        doc.set_title(t.replace(['–', '—'], "-"));
    }
    doc.render_to_file(aus).map_err(|e| anyhow!("PDF schreiben: {e}"))?;
    eprintln!("{aus} geschrieben");
    Ok(())
}

/// Text mit Auszeichnung: (Text, fett, kursiv) zusammengefasst als Style-Flags.
type Lauf = (String, (bool, bool));

enum Block {
    Ueberschrift(u8, Vec<Lauf>),
    Absatz(Vec<Lauf>),
    Liste { start: Option<u64>, punkte: Vec<Vec<Lauf>> },
    Tabelle(Vec<Vec<Vec<Lauf>>>),
    Seitenumbruch,
}

fn absatz(laeufe: &[Lauf], basis: Style) -> Paragraph {
    let mut p = Paragraph::default();
    for (t, (fett, kursiv)) in laeufe {
        let mut s = basis;
        if *fett {
            s = s.bold();
        }
        if *kursiv {
            s = s.italic();
        }
        p.push_styled(t.clone(), s);
    }
    p
}

fn tabelle(zeilen: Vec<Vec<Vec<Lauf>>>) -> Result<TableLayout> {
    let spalten = zeilen.iter().map(Vec::len).max().unwrap_or(1);
    // Spaltenbreite nach mittlerer Textlänge, mindestens 1.
    let breiten: Vec<usize> = (0..spalten)
        .map(|c| {
            let summe: usize = zeilen
                .iter()
                .filter_map(|z| z.get(c))
                .map(|zelle| zelle.iter().map(|(t, _)| t.chars().count()).sum::<usize>())
                .sum();
            // längstes Wort muss in die Spalte passen (Überschriften wie «Phase»)
            let wort = zeilen
                .iter()
                .filter_map(|z| z.get(c))
                .flat_map(|zelle| zelle.iter().flat_map(|(t, _)| t.split_whitespace().map(|w| w.chars().count())))
                .max()
                .unwrap_or(1);
            (summe / zeilen.len().max(1) / 4).max(wort.div_ceil(2) + 1).clamp(2, 20)
        })
        .collect();
    let mut t = TableLayout::new(breiten);
    t.set_cell_decorator(Rahmen);
    for (i, z) in zeilen.iter().enumerate() {
        let mut row = t.row();
        for c in 0..spalten {
            let leer = vec![];
            let zelle = z.get(c).unwrap_or(&leer);
            let stil = if i == 0 { Style::new().bold().with_font_size(8) } else { Style::new().with_font_size(8) };
            row.push_element(absatz(zelle, stil).padded((0.6, 1.2, 0.6, 1.2)));
        }
        row.push().map_err(|e| anyhow!("Tabellenzeile: {e}"))?;
    }
    Ok(t)
}

/// Rahmen um jede Zelle, auch am Seitenumbruch geschlossen. genpdfs
/// FrameCellDecorator beginnt eine Zeile, die nicht mehr auf die Seite passt,
/// trotzdem unten auf der Seite (nur Seitenlinien, «Stummel») und lässt auf der
/// nächsten Seite die obere Linie weg.
struct Rahmen;

impl CellDecorator for Rahmen {
    fn decorate_cell(&mut self, _spalte: usize, _zeile: usize, has_more: bool, area: render::Area<'_>, _stil: Style) {
        let g = area.size();
        // Zeile ohne Inhalt auf dieser Seite (nur Polsterung): nichts zeichnen.
        if has_more && g.height < Mm::from(4) {
            return;
        }
        let linie = Style::new().with_color(Color::Greyscale(110));
        area.draw_line(
            vec![
                Position::new(0, 0),
                Position::new(g.width, 0),
                Position::new(g.width, g.height),
                Position::new(0, g.height),
                Position::new(0, 0),
            ],
            linie,
        );
    }
}

fn bloecke(md: &str) -> Vec<Block> {
    let mut opt = Options::empty();
    opt.insert(Options::ENABLE_TABLES);
    opt.insert(Options::ENABLE_TASKLISTS);
    let mut aus = vec![];
    let mut puffer: Vec<Lauf> = vec![];
    let (mut fett, mut kursiv) = (false, false);
    let mut link: Option<String> = None;
    let mut link_text = String::new();
    let mut liste: Option<(Option<u64>, Vec<Vec<Lauf>>)> = None;
    let mut in_punkt = false;
    let mut tab: Option<Vec<Vec<Vec<Lauf>>>> = None;
    let mut zeile: Vec<Vec<Lauf>> = vec![];

    let text = |puffer: &mut Vec<Lauf>, t: &str, f: bool, k: bool| {
        let t = t.replace('\u{2423}', "(Leerzeile)");
        match puffer.last_mut() {
            Some((s, st)) if *st == (f, k) => s.push_str(&t),
            _ => puffer.push((t, (f, k))),
        }
    };

    for ev in Parser::new_ext(md, opt) {
        match ev {
            Event::Start(Tag::Strong) => fett = true,
            Event::End(TagEnd::Strong) => fett = false,
            Event::Start(Tag::Emphasis) => kursiv = true,
            Event::End(TagEnd::Emphasis) => kursiv = false,
            Event::Start(Tag::Link { dest_url, .. }) => {
                link = Some(dest_url.to_string());
                link_text.clear();
            }
            Event::End(TagEnd::Link) => {
                if let Some(url) = link.take() {
                    let ohne = url.trim_start_matches("https://").trim_start_matches("http://");
                    if link_text != url && link_text != ohne && !ohne.ends_with(&link_text) {
                        text(&mut puffer, &format!(" ({ohne})"), fett, kursiv);
                    }
                }
            }
            Event::Text(t) | Event::Code(t) => {
                if link.is_some() {
                    link_text.push_str(&t);
                }
                text(&mut puffer, &t, fett, kursiv);
            }
            Event::SoftBreak | Event::HardBreak => text(&mut puffer, " ", fett, kursiv),
            Event::TaskListMarker(erledigt) => text(&mut puffer, if erledigt { "[x] " } else { "[  ] " }, false, false),
            Event::End(TagEnd::Heading(l)) => {
                let n = match l {
                    HeadingLevel::H1 => 1,
                    HeadingLevel::H2 => 2,
                    _ => 3,
                };
                aus.push(Block::Ueberschrift(n, std::mem::take(&mut puffer)));
            }
            Event::End(TagEnd::Paragraph) if !in_punkt => aus.push(Block::Absatz(std::mem::take(&mut puffer))),
            Event::End(TagEnd::Paragraph) => text(&mut puffer, " ", false, false),
            Event::Start(Tag::List(start)) => liste = Some((start, vec![])),
            Event::Start(Tag::Item) => in_punkt = true,
            Event::End(TagEnd::Item) => {
                in_punkt = false;
                let mut p = std::mem::take(&mut puffer);
                if let Some((s, _)) = p.last_mut() {
                    *s = s.trim_end().to_string();
                }
                if let Some((_, punkte)) = liste.as_mut() {
                    punkte.push(p);
                }
            }
            Event::End(TagEnd::List(_)) => {
                if let Some((start, punkte)) = liste.take() {
                    aus.push(Block::Liste { start, punkte });
                }
            }
            Event::Start(Tag::Table(_)) => tab = Some(vec![]),
            Event::End(TagEnd::TableCell) => zeile.push(std::mem::take(&mut puffer)),
            Event::End(TagEnd::TableHead) | Event::End(TagEnd::TableRow) => {
                if let Some(t) = tab.as_mut() {
                    t.push(std::mem::take(&mut zeile));
                }
            }
            Event::End(TagEnd::Table) => {
                if let Some(t) = tab.take() {
                    aus.push(Block::Tabelle(t));
                }
            }
            // <!-- seitenumbruch --> erzwingt eine neue Seite
            Event::Html(h) | Event::InlineHtml(h) if h.to_lowercase().contains("seitenumbruch") => {
                aus.push(Block::Seitenumbruch)
            }
            Event::End(TagEnd::CodeBlock) => aus.push(Block::Absatz(std::mem::take(&mut puffer))),
            _ => {}
        }
    }
    aus
}
